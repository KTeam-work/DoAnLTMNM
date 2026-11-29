<?php


namespace App\Http\Controllers\Owner;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Normalizer;

class OwnerServiceController extends Controller
{
    public function index(Request $request)
    {
        // Production (flag tắt): guest web bị chuyển về login, không lộ dữ liệu demo.
        $owner = $request->user() && $request->user()->role === 'owner'
            ? $request->user()
            : (config('app.demo_guest')
                ? User::query()->where('role', 'owner')->orderBy('id')->first()
                : $this->owner($request));

        $properties = $owner ? $owner->properties()->orderBy('id')->get() : collect();
        $selectedPropertyId = $request->input('property_id');
        $selectedProperty = $selectedPropertyId
            ? $properties->firstWhere('id', $selectedPropertyId)
            : $properties->first();

        // Lọc dịch vụ chỉ theo nhà trọ đang chọn
        $services = collect();
        if ($owner) {
            if ($selectedProperty) {
                // Chỉ lấy các dịch vụ áp dụng cho nhà trọ đang chọn
                $services = Service::query()
                    ->where('owner_id', $owner->id)
                    ->whereIn('id', function ($query) use ($selectedProperty) {
                        $query->select('service_id')
                            ->from('property_services')
                            ->where('property_id', $selectedProperty->id);
                    })
                    ->orderBy('id')
                    ->get();

                $propServices = DB::table('property_services')
                    ->where('property_id', $selectedProperty->id)
                    ->get()
                    ->keyBy('service_id');

                foreach ($services as $service) {
                    if (isset($propServices[$service->id])) {
                        $service->price = $propServices[$service->id]->price;
                        if (! empty($propServices[$service->id]->status)) {
                            $service->status = $propServices[$service->id]->status;
                        }
                    }
                }
            } else {
                $services = Service::query()
                    ->where('owner_id', $owner->id)
                    ->orderBy('id')
                    ->get();
            }
        }

        if (! $request->expectsJson()) {
            return view('owner.services.index', compact('services', 'properties', 'selectedProperty'));
        }

        $this->owner($request);

        return response()->json(['data' => $services]);
    }

    public function create(Request $request)
    {
        $owner = $request->user() && $request->user()->role === 'owner'
            ? $request->user()
            : (config('app.demo_guest')
                ? User::query()->where('role', 'owner')->orderBy('id')->first()
                : $this->owner($request));

        $properties = $owner ? $owner->properties()->orderBy('id')->get() : collect();
        $selectedPropertyId = $request->input('property_id');
        $selectedProperty = $selectedPropertyId
            ? $properties->firstWhere('id', $selectedPropertyId)
            : $properties->first();

        $service = new Service([
            'name' => '',
            'description' => '',
            'unit' => 'tháng',
            'status' => 'active',
        ]);

        return view('owner.services.edit', [
            'service' => $service,
            'mode' => 'create',
            'properties' => $properties,
            'selectedProperty' => $selectedProperty,
        ]);
    }

    public function edit(Request $request, int $id)
    {
        $owner = $request->user() && $request->user()->role === 'owner'
            ? $request->user()
            : (config('app.demo_guest')
                ? User::query()->where('role', 'owner')->orderBy('id')->first()
                : $this->owner($request));

        $service = $owner
            ? Service::query()->where('owner_id', $owner->id)->find($id)
            : null;

        $properties = $owner ? $owner->properties()->orderBy('id')->get() : collect();

        // Kiểm tra xem dịch vụ này đang gán cho nhà trọ nào
        $propServiceRecord = $service ? DB::table('property_services')->where('service_id', $service->id)->first() : null;

        $selectedPropertyId = $request->input('property_id', $propServiceRecord?->property_id);
        $selectedProperty = $selectedPropertyId
            ? $properties->firstWhere('id', $selectedPropertyId)
            : $properties->first();

        // Nếu có giá riêng cho nhà trọ đó, nạp giá riêng
        if ($propServiceRecord && $service) {
            $service->price = $propServiceRecord->price;
        }

        // Fallback để trang không 500 khi demo/id lạ: dựng object tạm để form vẫn render.
        $service ??= new Service([
            'id' => $id,
            'name' => '',
            'description' => '',
            'unit' => 'tháng',
            'price' => 0,
            'status' => 'active',
        ]);
        $service->id = $id;

        return view('owner.services.edit', [
            'service' => $service,
            'mode' => 'edit',
            'properties' => $properties,
            'selectedProperty' => $selectedProperty,
        ]);
    }

    public function store(Request $request)
    {
        $owner = $this->actingOwner($request);
        $data = $this->validatedService($request);
        $data['status'] ??= 'active';
        $propertyId = $data['property_id'] ?? $request->input('property_id');
        unset($data['property_id']);

        $service = DB::transaction(function () use ($owner, $data, $propertyId) {
            User::query()->lockForUpdate()->findOrFail($owner->id);
            $this->validateUniqueServiceName($owner->id, $data['name']);
            $service = $owner->services()->create($data);

            if ($propertyId) {
                DB::table('property_services')->updateOrInsert(
                    ['property_id' => $propertyId, 'service_id' => $service->id],
                    [
                        'price' => $data['price'],
                        'status' => $data['status'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
            }

            return $service;
        }, 3);

        if (! $request->expectsJson()) {
            return redirect()->route('owner.services.index', ['property_id' => $propertyId])->with('success', 'Thêm dịch vụ thành công.');
        }

        return response()->json(['message' => 'Service created.', 'data' => $service], 201);
    }

    public function update(Request $request, ?Service $service = null)
    {
        $service = $this->ownedService($request, $service);
        $data = $this->validatedService($request, true);
        // Checkbox trạng thái khi bỏ tick sẽ không gửi lên -> hiểu là inactive.
        if (! $request->expectsJson() && ! $request->has('status')) {
            $data['status'] = 'inactive';
        }
        abort_if($data === [], 422, 'Provide at least one service field to update.');

        $propertyId = $data['property_id'] ?? $request->input('property_id');
        unset($data['property_id']);

        DB::transaction(function () use ($service, $data, $propertyId) {
            User::query()->lockForUpdate()->findOrFail($service->owner_id);
            $current = Service::query()->findOrFail($service->id);
            if (isset($data['name'])) {
                $this->validateUniqueServiceName($current->owner_id, $data['name'], $current->id);
            }
            $current->update($data);

            // Lưu đơn giá và gán nhà trọ tương ứng trong property_services
            if ($propertyId) {
                DB::table('property_services')->updateOrInsert(
                    ['service_id' => $current->id],
                    [
                        'property_id' => $propertyId,
                        'price' => $data['price'] ?? $current->price,
                        'status' => $data['status'] ?? 'active',
                        'updated_at' => now(),
                    ]
                );
            }
        }, 3);

        if (! $request->expectsJson()) {
            return redirect()->route('owner.services.index', ['property_id' => $propertyId])->with('success', 'Cập nhật dịch vụ thành công.');
        }

        return response()->json(['message' => 'Service updated.', 'data' => $service->fresh()]);
    }

    private function validatedService(Request $request, bool $updating = false): array
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => Str::squish($request->input('name'))]);
        }

        $usesFormattedPrice = $request->has('price_vnd');
        if ($usesFormattedPrice) {
            $formattedPrice = $request->validate([
                'price_vnd' => ['required', 'string', 'regex:/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D'],
            ], ['price_vnd.regex' => 'Đơn giá không hợp lệ. Ví dụ: 5.000 hoặc 5.000,50.'])['price_vnd'];

            $request->merge(['price' => strtr($formattedPrice, ['.' => '', ',' => '.'])]);
        }

        $prefix = $updating ? 'sometimes' : 'required';
        $priceRules = [$prefix, 'numeric', 'min:0'];
        if ($usesFormattedPrice) {
            $priceRules[] = 'max:9999999999999.99';
        }

        $validated = $request->validate([
            'property_id' => ['nullable', 'integer', 'exists:properties,id'],
            'name' => [...($updating ? ['sometimes'] : []), 'required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'unit' => [$prefix, 'string', 'max:50'],
            'price' => $priceRules,
            'status' => ['sometimes', 'in:active,inactive'],
        ]);

        if (! $usesFormattedPrice && isset($validated['price']) && (float) $validated['price'] > 0 && (float) $validated['price'] < 1000) {
            $validated['price'] = (float) $validated['price'] * 1000;
        }

        return $validated;
    }

    private function validateUniqueServiceName(int $ownerId, string $name, ?int $currentId = null): void
    {
        $nameKey = $this->serviceNameKey($name);
        $exists = Service::query()
            ->where('owner_id', $ownerId)
            ->when($currentId !== null, fn ($query) => $query->whereKeyNot($currentId))
            ->pluck('name')
            ->contains(fn (string $existing) => $this->serviceNameKey($existing) === $nameKey);

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'Tên dịch vụ này đã tồn tại.']);
        }
    }

    private function serviceNameKey(string $name): string
    {
        $name = Str::squish($name);

        return Str::lower(Normalizer::normalize($name) ?: $name);
    }

    private function ownedService(Request $request, ?Service $service): Service
    {
        $owner = $this->actingOwner($request);
        $service ??= Service::query()->findOrFail($request->integer('id'));
        abort_unless($service->owner_id === $owner->id, 404);

        return $service;
    }

    private function owner(Request $request): User
    {
        $user = $request->user();
        if (! $user) {
            if (! $request->expectsJson()) {
                throw new AuthenticationException('Vui lòng đăng nhập để tiếp tục.', ['web'], route('login'));
            }

            abort(401, 'Authentication is required.');
        }
        abort_unless($user->role === 'owner', 403, 'Only owners can manage services.');

        return $user;
    }

    /**
     * DEMO MODE: web (trình duyệt) chưa đăng nhập thì dùng owner đầu tiên
     * để test luồng tạo/sửa. JSON API vẫn bắt buộc đăng nhập.
     * Muốn bật lại login: thay actingOwner() bằng owner() ở store/update/destroy.
     */
    private function actingOwner(Request $request): User
    {
        $user = $request->user();
        if ($user) {
            abort_unless($user->role === 'owner', 403, 'Only owners can manage services.');

            return $user;
        }
        if (! $request->expectsJson()) {
            // DEMO MODE tách rõ với production: chỉ khi bật flag mới cho guest thao tác.
            if (! config('app.demo_guest')) {
                throw new AuthenticationException('Vui lòng đăng nhập để tiếp tục.', ['web'], route('login'));
            }
            $demo = User::query()->where('role', 'owner')->orderBy('id')->first();
            abort_unless($demo, 401, 'Chưa có tài khoản chủ trọ, vui lòng đăng nhập.');

            return $demo;
        }
        abort(401, 'Authentication is required.');
    }
}
