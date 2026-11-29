<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\ContractMember;
use App\Models\ContractTermination;
use App\Models\Notification;
use App\Models\Room;
use App\Models\Service;
use App\Models\User;
use App\Models\UtilityReading;
use App\Models\Invoice;
use App\Services\ResendService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OwnerContractController extends Controller{
    public function index(Request $request)
    {
        // Production (flag tắt): guest web bị chuyển về login, không lộ dữ liệu demo.
        $owner = $request->user() && $request->user()->role === 'owner'
            ? $request->user()
            : (config('app.demo_guest')
                ? User::query()->where('role', 'owner')->orderBy('id')->first()
                : $this->owner($request));

        if ($owner) {
            // Tự động đồng bộ phòng đã có hợp đồng (active hoặc draft) sang trạng thái đã thuê
            \App\Models\Room::query()
                ->whereIn('id', Contract::where('owner_id', $owner->id)->whereIn('status', ['active', 'draft'])->pluck('room_id'))
                ->where('status', 'available')
                ->update(['status' => 'rented']);
        }

        $contracts = $owner
            ? Contract::query()
                ->where('owner_id', $owner->id)
                ->with(['room.property', 'tenant:id,name,email,phone,identity_card', 'members', 'termination'])
                ->latest('start_date')
                ->get()
            : collect();

        if (! $request->expectsJson()) {
            return view('owner.contracts.index', compact('contracts'));
        }

        $this->owner($request);

        return response()->json(['data' => $contracts]);
    }

    public function create(Request $request)
    {
        // Chưa đăng nhập: demo mode (flag bật) dùng owner đầu tiên để xem trước form.
        // (Submit vẫn yêu cầu đăng nhập owner ở bước store khi flag tắt.)
        $owner = $request->user() && $request->user()->role === 'owner'
            ? $request->user()
            : (config('app.demo_guest')
                ? User::query()->where('role', 'owner')->orderBy('id')->first()
                : $this->owner($request));

        if (! $owner) {
            return view('owner.contracts.create');
        }

        if ($request->user()) {
            $this->owner($request);
        }

        $rooms = Room::query()
            ->whereHas('property', fn ($query) => $query->where('owner_id', $owner->id)->where('status', 'active'))
            ->where('status', 'available')
            ->whereDoesntHave('contracts', fn ($query) => $query->whereIn('status', ['draft', 'active']))
            ->with('property:id,name')
            ->orderBy('name')
            ->get();
        // Chỉ lấy lịch hẹn chưa dùng để lập hợp đồng cho các phòng còn trống.
        $appointments = $this->unusedContractAppointments($owner)
            ->join('users as u', 'u.id', '=', 'va.tenant_id')
            ->join('rooms as r', 'r.id', '=', 'va.room_id')
            ->join('properties as p', 'p.id', '=', 'r.property_id')
            ->whereIn('va.room_id', $rooms->modelKeys())
            ->orderByDesc('va.created_at')
            ->select([
                'va.id',
                'va.tenant_id',
                'u.name as tenant_name',
                'u.phone as tenant_phone',
                'u.email as tenant_email',
                'r.id as room_id',
                'r.name as room_name',
                'r.price as room_price',
                'p.name as property_name',
                'va.appointment_date',
                'va.status as appointment_status',
                'va.status',
                'va.message',
            ])
            ->get();

        $selectedAppointment = $appointments->firstWhere('id', $request->integer('viewing_appointment_id'));
        if ($request->filled('viewing_appointment_id') && ! $selectedAppointment) {
            return redirect()->route('owner.contracts.create')
                ->withErrors(['viewing_appointment_id' => 'Yêu cầu này không còn dùng được để tạo hợp đồng.']);
        }

        $selectedRoomId = $selectedAppointment?->room_id ?? old('room_id', $request->input('room_id'));
        $selectedRoom = $rooms->firstWhere('id', $selectedRoomId);
        $selectedPropertyId = $selectedRoom?->property_id;
        $roomTerminations = $this->roomTerminations($owner)->whereIn('c.room_id', $rooms->modelKeys())
            ->get()->unique('room_id')
            ->filter(fn ($termination) => isset($termination->electricity_new, $termination->water_new))
            ->keyBy('room_id');

        // Nhóm lịch hẹn theo từng phòng (độc nhất theo tenant_id)
        $appointmentsByRoom = [];
        foreach ($appointments as $appt) {
            $roomId = (string) $appt->room_id;
            if (! isset($appointmentsByRoom[$roomId])) {
                $appointmentsByRoom[$roomId] = [];
            }
            $exists = false;
            foreach ($appointmentsByRoom[$roomId] as $item) {
                if ((string)$item['tenant_id'] === (string)$appt->tenant_id) {
                    $exists = true;
                    break;
                }
            }
            if (! $exists) {
                $appointmentsByRoom[$roomId][] = [
                    'tenant_id' => $appt->tenant_id,
                    'tenant_name' => $appt->tenant_name,
                    'tenant_phone' => $appt->tenant_phone ?? '',
                    'tenant_email' => $appt->tenant_email ?? '',
                    'appointment_date' => $appt->appointment_date ? \Carbon\Carbon::parse($appt->appointment_date)->format('d/m/Y') : '',
                    'room_id' => $appt->room_id,
                    'room_name' => $appt->room_name,
                    'property_name' => $appt->property_name,
                ];
            }
        }

        $appointedTenantIds = $appointments->pluck('tenant_id')->unique()->filter()->values();

        $tenants = User::query()
            ->where('role', 'tenant')
            ->where('status', 'active')
            ->whereIn('id', $appointedTenantIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone', 'identity_card']);

        // Gắn thông tin lịch hẹn xem phòng tương ứng của người thuê với chủ trọ này
        $apptByTenant = $appointments->groupBy('tenant_id');
        foreach ($tenants as $t) {
            $t->latest_appointment = $apptByTenant->get($t->id)?->first();
        }

        $services = Service::query()
            ->join('property_services as ps', 'ps.service_id', '=', 'services.id')
            ->join('properties as p', 'p.id', '=', 'ps.property_id')
            ->where('services.owner_id', $owner->id)
            ->where('services.status', 'active')
            ->where('ps.status', 'active')
            ->where('p.owner_id', $owner->id)
            ->where('p.status', 'active')
            ->whereIn('ps.property_id', $rooms->pluck('property_id')->unique())
            // Điện và nước đã được tính theo chỉ số, không phải dịch vụ cố định của hợp đồng.
            ->whereNotIn('services.unit', ['kWh', 'm³'])
            ->orderBy('ps.property_id')
            ->orderBy('services.name')
            ->get([
                'services.id',
                'services.name',
                'services.unit',
                'ps.price as price',
                'ps.property_id',
            ]);

        // Yêu cầu thuê (lịch xem phòng) mà người thuê gửi tới các phòng của chủ trọ.
        // Dùng để chọn nhanh người thuê + phòng khi tạo hợp đồng.
        $requests = $appointments->take(20);

        return view('owner.contracts.create-form', compact('rooms', 'tenants', 'services', 'requests', 'appointmentsByRoom', 'selectedPropertyId', 'selectedRoomId', 'selectedRoom', 'selectedAppointment', 'roomTerminations'));
    }

    private function roomTerminations(User $owner): Builder
    {
        return DB::table('contract_terminations as ct')
            ->join('contracts as c', 'c.id', '=', 'ct.contract_id')
            ->where('c.owner_id', $owner->id)
            ->where('c.status', 'terminated')
            ->orderByDesc('ct.return_date')
            ->orderByDesc('ct.id')
            ->select('c.room_id', 'ct.electricity_new', 'ct.water_new');
    }

    private function unusedContractAppointments(User $owner): Builder
    {
        return DB::table('viewing_appointments as va')
            ->whereIn('va.status', ['pending', 'confirmed'])
            ->whereNotExists(function (Builder $query) use ($owner) {
                $query->selectRaw('1')->from('contracts as c')
                    ->where('c.owner_id', $owner->id)
                    ->where(function (Builder $query) {
                        $query->whereColumn('c.viewing_appointment_id', 'va.id')
                            ->orWhere(function (Builder $query) {
                                // Hợp đồng cũ có thể chưa lưu ID lịch hẹn.
                                $query->whereNull('c.viewing_appointment_id')
                                    ->whereColumn('c.room_id', 'va.room_id')
                                    ->whereColumn('c.tenant_id', 'va.tenant_id')
                                    ->whereColumn('c.created_at', '>=', 'va.created_at');
                            });
                    });
            });
    }

    public function show(Request $request, Contract $contract)
    {
        if (! $request->user() && ! config('app.demo_guest')) {
            $this->owner($request); // chuyển về login, không lộ dữ liệu demo
        }

        if (! $request->user()) {
            $contract->load(['room.property', 'tenant:id,name,email,phone,identity_card', 'members', 'termination', 'services']);

            $finalReading = $this->finalUtilityBaseline($contract);
            return view('owner.contracts.detail', compact('contract', 'finalReading'));
        }

        $this->ownedContract($request, $contract);
        $contract->load(['room.property', 'tenant:id,name,email,phone,identity_card', 'members', 'termination', 'services']);

        $finalReading = $this->finalUtilityBaseline($contract);
        return view('owner.contracts.detail', compact('contract', 'finalReading'));
    }

    private function finalUtilityBaseline(Contract $contract): array
    {
        $reading = UtilityReading::query()->where('room_id', $contract->room_id)
            ->where('contract_id', $contract->id)->orderByDesc('month')->first();
        $legacy = UtilityReading::query()->where('room_id', $contract->room_id)->whereNull('contract_id')
            ->whereDate('month', '>=', \Carbon\Carbon::parse($contract->start_date)->startOfMonth())
            ->when($reading, fn ($query) => $query->whereDate('month', '>', $reading->month))
            ->exists();
        $prices = $contract->room ? app(OwnerUtilitiesController::class)->getPreviousReadingInfo($contract->room, now('Asia/Ho_Chi_Minh')->toDateString()) : [];
        return [
            'reading' => $reading,
            'electricity' => (float) ($reading?->electricity_new ?? $contract->initial_electricity_reading),
            'water' => (float) ($reading?->water_new ?? $contract->initial_water_reading),
            'uncertain' => $legacy || ($reading && (! $reading->period_end || ! $reading->reading_date_confirmed)),
            'electricity_price' => round((float) ($reading?->electricity_price ?? ($prices['electricity_price'] ?? 3500))),
            'water_price' => round((float) ($reading?->water_price ?? ($prices['water_price'] ?? 20000))),
        ];
    }

    public function store(Request $request)
    {
        $owner = $this->actingOwner($request);
        $tenantMode = $request->input('tenant_mode', 'existing');

        if ($tenantMode === 'walkin' && $request->filled('viewing_appointment_id')) {
            throw ValidationException::withMessages([
                'tenant_mode' => 'Hợp đồng tạo từ yêu cầu thuê chỉ dùng chế độ khách đã đặt lịch hẹn.',
            ]);
        }

        if ($request->filled('walkin_phone')) {
            $cleanPhone = preg_replace('/[^\d]/', '', (string) $request->input('walkin_phone'));
            $request->merge(['walkin_phone' => $cleanPhone]);
        }

        $rules = [
            'tenant_mode' => ['nullable', 'in:existing,walkin'],
            'room_id' => ['required', 'integer', 'exists:rooms,id'],
            'viewing_appointment_id' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'payment_cycle' => ['nullable', 'in:monthly,quarterly'],
            'terms' => ['nullable', 'string'],
            'status' => ['nullable', 'in:draft,active'],
            'service_ids' => ['nullable', 'array'],
            'service_ids.*' => ['integer', 'distinct'],
            'service_quantities' => ['nullable', 'array'],
            'service_quantities.*' => ['nullable', 'numeric', 'min:0.01'],
        ];

        if ($tenantMode === 'walkin') {
            $rules['walkin_name'] = ['required', 'string', 'min:2', 'max:100'];
            $rules['walkin_phone'] = ['required', 'string', 'regex:/^(0[35789])[0-9]{8}$/'];
            $rules['walkin_email'] = ['required', 'email', 'max:150'];
            $rules['walkin_identity_card'] = ['required', 'string', 'regex:/^[0-9]{12}$/'];
        } else {
            $rules['tenant_id'] = ['required', 'integer', 'exists:users,id'];
        }

        $messages = [
            'room_id.required' => 'Vui lòng chọn phòng trống cần lập hợp đồng.',
            'room_id.exists' => 'Phòng được chọn không tồn tại trên hệ thống.',
            'start_date.required' => 'Vui lòng chọn ngày bắt đầu hợp đồng.',
            'start_date.date' => 'Ngày bắt đầu hợp đồng không hợp lệ.',
            'start_date.after_or_equal' => 'Ngày bắt đầu hợp đồng không được trước ngày hôm nay.',
            'end_date.required' => 'Vui lòng chọn ngày kết thúc hợp đồng.',
            'end_date.date' => 'Ngày kết thúc hợp đồng không hợp lệ.',
            'end_date.after' => 'Ngày kết thúc hợp đồng phải sau ngày bắt đầu.',
            'walkin_name.required' => 'Vui lòng nhập họ và tên khách thuê.',
            'walkin_name.min' => 'Họ và tên khách thuê phải có ít nhất 2 ký tự.',
            'walkin_name.max' => 'Họ và tên khách thuê không được vượt quá 100 ký tự.',
            'walkin_phone.required' => 'Vui lòng nhập số điện thoại khách thuê.',
            'walkin_phone.regex' => 'Số điện thoại không hợp lệ (phải gồm 10 chữ số, bắt đầu bằng 03, 05, 07, 08 hoặc 09).',
            'walkin_email.required' => 'Vui lòng nhập địa chỉ email của khách thuê.',
            'walkin_email.email' => 'Địa chỉ email của khách thuê không đúng định dạng.',
            'walkin_identity_card.required' => 'Vui lòng nhập số CCCD của khách thuê.',
            'walkin_identity_card.regex' => 'Số CCCD phải gồm đúng 12 chữ số.',
            'tenant_id.required' => 'Vui lòng chọn người thuê đã đặt lịch hẹn trong danh sách.',
            'tenant_id.exists' => 'Tài khoản người thuê đã chọn không tồn tại.',
        ];

        $data = $request->validate($rules, $messages);

        // Kiểm tra ràng buộc người thuê: Chỉ người đã đặt lịch hẹn với chủ trọ mới được chọn
        if ($tenantMode !== 'walkin') {
            $hasAppointment = DB::table('viewing_appointments as va')
                ->join('rooms as r', 'r.id', '=', 'va.room_id')
                ->join('properties as p', 'p.id', '=', 'r.property_id')
                ->where('p.owner_id', $owner->id)
                ->where('va.tenant_id', $data['tenant_id'])
                ->exists();

            if (! $hasAppointment) {
                return back()
                    ->withErrors(['tenant_id' => 'Người thuê này chưa từng đặt lịch hẹn xem phòng với khu trọ của bạn. Vui lòng chọn khách đã đặt lịch hẹn hoặc chuyển sang Chế độ 2: Khách vãng lai.'])
                    ->withInput();
            }
        }

        $room = Room::query()->with('property')->findOrFail($data['room_id']);
        if ($room->property->owner_id !== $owner->id) {
            return back()->withErrors(['room_id' => 'Phòng này không thuộc quyền quản lý của bạn.'])->withInput();
        }
        if ($room->property->status !== 'active') {
            return back()->withErrors(['room_id' => 'Nhà trọ đang tạm ngưng, không thể lập hợp đồng mới.'])->withInput();
        }

        $appointment = null;
        if (isset($data['viewing_appointment_id'])) {
            $appointment = $this->unusedContractAppointments($owner)
                ->where('va.id', $data['viewing_appointment_id'])
                ->where('va.room_id', $room->id)
                ->first(['va.id', 'va.tenant_id']);

            if (! $appointment) {
                throw ValidationException::withMessages([
                    'room_id' => 'Phòng phải đúng với yêu cầu thuê đã chọn và yêu cầu phải còn dùng được.',
                ]);
            }
        }

        if (Contract::query()->where('room_id', $room->id)->where('status', 'active')->exists()) {
            $message = 'Phòng này hiện đã có hợp đồng đang hoạt động.';
            if ($request->expectsJson()) {
                abort(422, $message);
            }

            return back()->withErrors(['room_id' => $message])->withInput();
        }

        $lastTermination = $this->roomTerminations($owner)->where('c.room_id', $room->id)->first();
        $handoverReadings = isset($lastTermination->electricity_new, $lastTermination->water_new)
            ? [
                'initial_electricity_reading' => $lastTermination->electricity_new,
                'initial_water_reading' => $lastTermination->water_new,
            ]
            : $request->validate([
                'initial_electricity_reading' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
                'initial_water_reading' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            ], [
                'initial_electricity_reading.required' => 'Vui lòng nhập chỉ số điện lúc bàn giao.',
                'initial_water_reading.required' => 'Vui lòng nhập chỉ số nước lúc bàn giao.',
                'initial_electricity_reading.*' => 'Chỉ số điện bàn giao phải từ 0 đến 99.999.999,99 và có tối đa 2 chữ số thập phân.',
                'initial_water_reading.*' => 'Chỉ số nước bàn giao phải từ 0 đến 99.999.999,99 và có tối đa 2 chữ số thập phân.',
            ]);

        [$contract, $tenant, $defaultPassword, $isNewAccount] = DB::transaction(function () use ($data, $handoverReadings, $owner, $room, $appointment, $tenantMode) {
            $room = Room::query()->lockForUpdate()->findOrFail($room->id);
            if ($room->status === 'maintenance') {
                throw ValidationException::withMessages(['room_id' => 'Phòng đang bảo trì, không thể lập hợp đồng.']);
            }

            if ($room->status !== 'available' || $room->contracts()->whereIn('status', ['draft', 'active'])->exists()) {
                throw ValidationException::withMessages(['room_id' => 'Phòng đã chọn hiện không còn trống.']);
            }

            $isNewAccount = false;
            $defaultPassword = '';

            if ($tenantMode === 'walkin') {
                $email = trim(strtolower($data['walkin_email']));
                $phone = trim($data['walkin_phone']);
                $name = trim($data['walkin_name']);
                $idCard = !empty($data['walkin_identity_card']) ? trim($data['walkin_identity_card']) : null;

                // Kiểm tra: Tìm tài khoản dựa CHÍNH XÁC theo Email khách thuê nhập vào
                $tenant = User::query()
                    ->where('email', $email)
                    ->first();

                if ($tenant) {
                    // Đã có tài khoản mang email này: cập nhật thêm phone hoặc CCCD nếu chưa có
                    $updates = [];
                    if (empty($tenant->phone) && !empty($phone)) {
                        $updates['phone'] = $phone;
                    }
                    if (empty($tenant->identity_card) && !empty($idCard)) {
                        $updates['identity_card'] = $idCard;
                    }
                    if (!empty($updates)) {
                        $tenant->update($updates);
                    }
                    $isNewAccount = false;
                    $defaultPassword = $tenant->initial_password ?? 'Mật khẩu tài khoản đã đăng ký của khách';
                } else {
                    // Hệ thống tự động tạo mật khẩu ngẫu nhiên cho khách vãng lai (ví dụ: TroOi@4829)
                    $generatedPassword = 'TroOi@' . random_int(1000, 9999);
                    $defaultPassword = $generatedPassword;

                    $tenant = User::create([
                        'name' => $name,
                        'email' => $email,
                        'phone' => $phone,
                        'identity_card' => $idCard,
                        'role' => 'tenant',
                        'status' => 'active',
                        'password' => Hash::make($generatedPassword),
                        'initial_password' => $generatedPassword,
                    ]);
                    $isNewAccount = true;
                }

                $data['tenant_id'] = $tenant->id;
            } else {
                $tenant = User::query()->findOrFail($data['tenant_id']);
                $defaultPassword = $tenant->initial_password ?? 'Mật khẩu tài khoản đã đăng ký của khách';
            }

            abort_unless($tenant->role === 'tenant' && $tenant->status === 'active', 422, 'Tài khoản người thuê không hợp lệ hoặc đang bị khóa.');

            $selectedServiceIds = collect($data['service_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
            $services = Service::query()
                ->join('property_services as ps', 'ps.service_id', '=', 'services.id')
                ->join('properties as p', 'p.id', '=', 'ps.property_id')
                ->where('services.owner_id', $owner->id)
                ->where('services.status', 'active')
                ->where('ps.status', 'active')
                ->where('p.owner_id', $owner->id)
                ->where('p.status', 'active')
                ->where('ps.property_id', $room->property_id)
                ->whereNotIn('services.unit', ['kWh', 'm³'])
                ->whereIn('services.id', $selectedServiceIds)
                ->get(['services.id', 'ps.price as price']);
            abort_unless($services->count() === $selectedServiceIds->count(), 422, 'Một hoặc nhiều dịch vụ không hợp lệ.');

            $status = $data['status'] ?? 'draft';
            $contractData = Arr::except($data, [
                'tenant_mode',
                'walkin_name',
                'walkin_phone',
                'walkin_email',
                'walkin_identity_card',
                'service_ids',
                'service_quantities',
                'viewing_appointment_id',
            ]);

            $contract = Contract::query()->create([
                ...$contractData,
                ...$handoverReadings,
                'rent' => $room->price,
                'deposit' => $room->deposit,
                'viewing_appointment_id' => $appointment && (int) $appointment->tenant_id === (int) $data['tenant_id'] ? $appointment->id : null,
                'contract_code' => $this->contractCode(),
                'owner_id' => $owner->id,
                'payment_cycle' => $data['payment_cycle'] ?? 'monthly',
                'status' => $status,
                'signed_at' => $status === 'active' ? now() : null,
            ]);

            $quantities = $data['service_quantities'] ?? [];
            foreach ($services as $service) {
                DB::table('contract_services')->insert([
                    'contract_id' => $contract->id,
                    'service_id' => $service->id,
                    'quantity' => $quantities[$service->id] ?? 1,
                    'unit_price' => $service->price,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Khi tạo hợp đồng (kể cả bản nháp), phòng đều chuyển sang trạng thái đã thuê để ẩn khỏi web
            $room->update(['status' => 'rented']);

            return [$contract, $tenant, $defaultPassword, $isNewAccount];
        });

        $contract->load(['room.property', 'tenant:id,name,email,phone,identity_card']);

        // Gửi email tự động qua Resend API (bọc try-catch an toàn tuyệt đối)
        try {
            if (!empty($tenant->email)) {
                /** @var ResendService $resendService */
                $resendService = app(ResendService::class);
                $resendService->sendWalkInContractEmail(
                    toEmail: $tenant->email,
                    tenantName: $tenant->name,
                    roomName: $room->name,
                    propertyName: $room->property->name ?? 'Khu trọ',
                    contractCode: $contract->contract_code,
                    defaultPassword: $defaultPassword,
                    isNewAccount: $isNewAccount
                );
            }
        } catch (\Throwable $e) {
            Log::error('Lỗi gửi email hợp đồng qua Resend API: ' . $e->getMessage(), [
                'contract_id' => $contract->id,
                'email' => $tenant->email ?? null,
            ]);
        }

        // Bắn thông báo chuông cho người thuê khi có hợp đồng mới
        Notification::notify(
            $tenant->id,
            'Hợp đồng thuê phòng mới #' . $contract->contract_code,
            "Chủ trọ vừa tạo hợp đồng thuê phòng {$room->name} ({$contract->contract_code}) cho bạn. Thời hạn từ " . \Carbon\Carbon::parse($contract->start_date)->format('d/m/Y') . " đến " . \Carbon\Carbon::parse($contract->end_date)->format('d/m/Y') . ".",
            'contract',
            'contract',
            $contract->id
        );

        $successMsg = $isNewAccount
            ? "Tạo hợp đồng thành công! Đã tự động tạo tài khoản người thuê và gửi mật khẩu đăng nhập ({$defaultPassword}) tới Gmail: {$tenant->email}."
            : "Tạo hợp đồng thành công! Đã gán hợp đồng và gửi email thông báo tới {$tenant->email}.";

        if (! $request->expectsJson()) {
            return redirect()->route('owner.contracts.index')->with('success', $successMsg);
        }

        return response()->json(['message' => $successMsg, 'data' => $contract], 201);
    }

    public function manageMembers(Request $request, Contract $contract)
    {
        $this->ownedContract($request, $contract);
        if ($contract->status === 'terminated') {
            if (! $request->expectsJson()) {
                return back()->withErrors(['member' => 'Hợp đồng đã thanh lý, không thể thay đổi người ở cùng.']);
            }
            abort(422, 'Cannot change members on a terminated contract.');
        }
        $action = $request->validate(['action' => ['nullable', 'in:add,remove']])['action'] ?? 'add';

        if ($action === 'remove') {
            $data = $request->validate(['member_id' => ['required', 'integer']]);
            $member = $contract->members()->findOrFail($data['member_id']);
            $member->delete();

            if (! $request->expectsJson()) {
                return redirect()->route('owner.contracts.show', $contract)->with('success', 'Đã xóa người ở cùng.');
            }

            return response()->json(['message' => 'Contract member removed.']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .\'-][\p{L}\p{M}]+)*$/u'],
            'identity_card' => ['required', 'regex:/^(?:[0-9]{9}|[0-9]{12})$/'],
            'phone' => ['required', 'regex:/^0[0-9]{9}$/'],
            'relationship' => ['required', 'string', 'max:50', Rule::in(['Bạn', 'Vợ/Chồng', 'Anh/Chị/Em', 'Người thân', 'Khác'])],
        ], [
            'name.required' => 'Vui lòng nhập họ và tên người ở cùng.',
            'name.min' => 'Họ và tên phải có ít nhất 2 ký tự.',
            'name.regex' => 'Họ và tên chỉ gồm chữ cái, khoảng trắng, dấu chấm, dấu nháy hoặc dấu gạch nối.',
            'identity_card.required' => 'Vui lòng nhập số CCCD.',
            'identity_card.regex' => 'Số CCCD phải gồm đúng 12 chữ số (hoặc CMND 9 chữ số), không được là số âm hay chứa chữ cái.',
            'phone.required' => 'Vui lòng nhập số điện thoại người ở cùng.',
            'phone.regex' => 'Số điện thoại phải gồm đúng 10 chữ số, không được là số âm và phải bắt đầu bằng số 0.',
            'relationship.required' => 'Vui lòng chọn mối quan hệ với người thuê chính.',
            'relationship.in' => 'Mối quan hệ đã chọn không hợp lệ.',
        ]);
        $member = DB::transaction(function () use ($contract, $data) {
            $locked = Contract::query()->lockForUpdate()->findOrFail($contract->id);
            if ($locked->status === 'terminated') {
                throw ValidationException::withMessages(['member' => 'Hợp đồng đã thanh lý, không thể thay đổi người ở cùng.']);
            }
            $room = Room::query()->lockForUpdate()->findOrFail($locked->room_id);
            if (1 + $locked->members()->count() >= $room->max_people) {
                throw ValidationException::withMessages(['member' => 'Phòng đã đủ số người tối đa (' . $room->max_people . ' người).']);
            }
            if (($locked->tenant?->identity_card && $locked->tenant->identity_card === $data['identity_card']) ||
                $locked->members()->where('identity_card', $data['identity_card'])->exists()) {
                throw ValidationException::withMessages(['identity_card' => 'CCCD/CMND này đã được sử dụng bởi người trong hợp đồng.']);
            }
            $phone = $data['phone'];
            if (($locked->tenant?->phone && $locked->tenant->phone === $phone) ||
                $locked->members()->where('phone', $phone)->exists()) {
                throw ValidationException::withMessages(['phone' => 'Số điện thoại này đã được sử dụng bởi người trong hợp đồng.']);
            }
            return $locked->members()->create($data);
        });

        if (! $request->expectsJson()) {
            return back()->with('success', 'Đã thêm người ở cùng thành công.');
        }

        return response()->json(['message' => 'Contract member added.', 'data' => $member], 201);
    }

    public function setInitialUtilities(Request $request, Contract $contract)
    {
        $this->ownedContract($request, $contract);
        abort_if($contract->status === 'terminated', 422, 'Cannot change readings on a terminated contract.');
        $data = $request->validate([
            'initial_electricity_reading' => ['required', 'numeric', 'min:0'],
            'initial_water_reading' => ['required', 'numeric', 'min:0'],
        ]);
        $contract->update($data);

        return response()->json(['message' => 'Initial utility readings updated.', 'data' => $contract->fresh()]);
    }

    public function activate(Request $request, Contract $contract)
    {
        $this->ownedContract($request, $contract);
        abort_unless($contract->status === 'draft', 422, 'Hợp đồng này không ở trạng thái nháp.');
        if ($contract->room?->property?->status !== 'active') {
            if (! $request->expectsJson()) return back()->withErrors(['contract' => 'Nhà trọ đang tạm ngưng, không thể kích hoạt hợp đồng mới.']);
            return response()->json(['message' => 'Nhà trọ đang tạm ngưng, không thể kích hoạt hợp đồng mới.'], 422);
        }

        DB::transaction(function () use ($contract) {
            $contract->update([
                'status' => 'active',
                'signed_at' => now(),
            ]);
            $contract->room->update(['status' => 'rented']);
        });

        // Bắn thông báo chuông cho người thuê khi hợp đồng được kích hoạt
        if ($contract->tenant_id) {
            $roomName = $contract->room?->name ?? 'phòng trọ';
            Notification::notify(
                $contract->tenant_id,
                'Hợp đồng thuê phòng đã được kích hoạt',
                "Hợp đồng thuê {$roomName} (#{$contract->contract_code}) của bạn đã được kích hoạt và bắt đầu có hiệu lực.",
                'contract',
                'contract',
                $contract->id
            );
        }

        if (! $request->expectsJson()) {
            return redirect()
                ->route('owner.contracts.show', $contract)
                ->with('success', 'Đã kích hoạt hợp đồng thành công! Phòng đã chuyển sang trạng thái đang thuê.');
        }

        return response()->json(['message' => 'Hợp đồng đã được kích hoạt thành công.', 'data' => $contract->fresh()]);
    }

    public function terminate(Request $request, Contract $contract)
    {
        $owner = $this->actingOwner($request);
        abort_unless($contract->owner_id === $owner->id, 404);

        $terminationType = $request->input('termination_type', 'normal');

        $isExpiredOrDue = $contract->status === 'expired' || now()->startOfDay()->gte(\Carbon\Carbon::parse($contract->end_date)->startOfDay());
        if ($terminationType === 'normal' && ! $isExpiredOrDue) {
            $msg = 'Hợp đồng chưa đến ngày kết thúc (' . \Carbon\Carbon::parse($contract->end_date)->format('d/m/Y') . '). Nếu người thuê muốn chuyển đi trước hạn, vui lòng chọn hình thức "Bỏ phòng / Chấm dứt trước hạn (Không hoàn cọc)".';
            if (! $request->expectsJson()) {
                return back()->withErrors(['terminate' => $msg])->withInput();
            }
            abort(422, $msg);
        }

        $data = $request->validate([
            'termination_type' => ['nullable', 'in:normal,early'],
            'deduction_amount' => ['nullable', 'numeric', 'min:0'],
            'deduction_reason' => ['nullable', 'string'],
            'damage_amount' => ['nullable', 'integer', 'min:0', 'max:9999999999999'],
            'damage_description' => ['nullable', 'string', 'max:500'],
            'return_date' => ['nullable', 'date'],
            'electricity_new' => ['required', 'numeric', 'min:0'],
            'electricity_price' => ['required', 'numeric', 'min:0'],
            'water_new' => ['required', 'numeric', 'min:0'],
            'water_price' => ['required', 'numeric', 'min:0'],
            'note' => ['nullable', 'string'],
            'evidence_files' => ['nullable', 'array', 'max:5'],
            'evidence_files.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ], [
            'return_date.required' => 'Vui lòng chọn ngày kết thúc / trả phòng thực tế.',
            'deduction_amount.numeric' => 'Số tiền khấu trừ phải là một số hợp lệ.',
            'deduction_amount.min' => 'Số tiền khấu trừ không được nhỏ hơn 0.',
            'damage_amount.integer' => 'Tiền bồi thường phải là số nguyên theo đơn vị đồng.',
            'damage_amount.min' => 'Tiền bồi thường không được nhỏ hơn 0.',
            'damage_amount.max' => 'Tiền bồi thường vượt quá giới hạn cho phép.',
            'damage_description.max' => 'Mô tả hư hỏng không được vượt quá 500 ký tự.',
            'evidence_files.max' => 'Chỉ được tải lên tối đa 5 tệp minh chứng.',
            'evidence_files.*.file' => 'Tệp minh chứng không hợp lệ.',
            'evidence_files.*.mimes' => 'Minh chứng chỉ hỗ trợ ảnh JPG, PNG, WEBP hoặc PDF.',
            'evidence_files.*.max' => 'Mỗi tệp minh chứng không được vượt quá 10MB.',
        ]);

        $data['return_date'] = $data['return_date'] ?? now('Asia/Ho_Chi_Minh')->toDateString();

        $damageAmount = (int) ($data['damage_amount'] ?? 0);
        $damageDescription = trim((string) ($data['damage_description'] ?? ''));
        if ($damageAmount > 0 && $damageDescription === '') {
            throw ValidationException::withMessages([
                'damage_description' => 'Vui lòng mô tả hư hỏng khi có khoản bồi thường.',
            ]);
        }

        $uploadedEvidence = $data['evidence_files'] ?? [];
        unset($data['evidence_files']);
        $storedEvidence = [];

        try {
            $termination = DB::transaction(function () use ($contract, $data, $terminationType, $uploadedEvidence, $damageAmount, $damageDescription, &$storedEvidence) {
            $contract = Contract::query()->lockForUpdate()->with('room')->findOrFail($contract->id);
            abort_if($contract->status === 'terminated' || $contract->termination()->exists(), 422, 'Hợp đồng này đã được thanh lý trước đó.');

            $createdDate = $contract->created_at->copy()->setTimezone('Asia/Ho_Chi_Minh')->startOfDay();
            $earliestTermination = $createdDate->copy()->addDay();
            $returnDate = \Carbon\Carbon::parse($data['return_date'], 'Asia/Ho_Chi_Minh')->startOfDay();
            if (now('Asia/Ho_Chi_Minh')->startOfDay()->lt($earliestTermination) || $returnDate->lt($earliestTermination)) {
                throw ValidationException::withMessages(['return_date' => 'Không thể thanh lý trong ngày tạo hợp đồng (' . $createdDate->format('d/m/Y') . '). Có thể thanh lý từ ngày ' . $earliestTermination->format('d/m/Y') . '.']);
            }

            $baseline = $this->finalUtilityBaseline($contract);
            if ($baseline['uncertain']) {
                throw ValidationException::withMessages(['electricity_new' => 'Có chỉ số kỳ cũ chưa xác nhận ngày hoặc chưa gắn hợp đồng. Hãy kiểm tra và xác nhận dữ liệu điện nước trước khi thanh lý.']);
            }
            $baselineDate = $baseline['reading']?->period_end ?? $contract->start_date;
            if ($returnDate->lt(\Carbon\Carbon::parse($baselineDate)->startOfDay())) {
                $dateLabel = $baseline['reading'] ? 'ngày ghi chỉ số gần nhất' : 'ngày bắt đầu hợp đồng';
                throw ValidationException::withMessages(['return_date' => 'Ngày trả phòng ' . $returnDate->format('d/m/Y') . ' không được trước ' . $dateLabel . ' (' . \Carbon\Carbon::parse($baselineDate)->format('d/m/Y') . '). Vui lòng kiểm tra lại ngày trên hợp đồng và chỉ số điện nước.']);
            }
            if ($data['electricity_new'] < $baseline['electricity'] || $data['water_new'] < $baseline['water']) {
                throw ValidationException::withMessages(['electricity_new' => 'Chỉ số điện và nước khi trả phòng không được nhỏ hơn chỉ số cũ.']);
            }
            $utilityTotal = round(($data['electricity_new'] - $baseline['electricity']) * $data['electricity_price'] + ($data['water_new'] - $baseline['water']) * $data['water_price'], 2);

            foreach ($uploadedEvidence as $file) {
                $path = $file->store('contract-terminations/' . $contract->id, 'local');
                if ($path === false) {
                    throw new \RuntimeException('Không thể lưu tệp minh chứng thanh lý.');
                }
                $storedEvidence[] = [
                    'path' => $path,
                    'name' => $file->getClientOriginalName(),
                ];
            }

            $deposit = (float) $contract->deposit;

            // Nếu là trường hợp 1: Chấm dứt trước hạn / Khách bỏ phòng -> Không hoàn tiền cọc (khấu trừ toàn bộ)
            if ($terminationType === 'early') {
                $deduction = $deposit;
                $reasonPrefix = 'Khách đơn phương chấm dứt hợp đồng trước hạn (không hoàn cọc)';
                $deductionReason = !empty($data['deduction_reason'])
                    ? $reasonPrefix . ' - ' . $data['deduction_reason']
                    : $reasonPrefix;
                $refund = 0;
            } else {
                // Trường hợp 2: Hết hạn hợp đồng / Đúng hạn -> Khấu trừ theo thực tế và hoàn phần còn lại
                $deduction = (float) ($data['deduction_amount'] ?? 0);
                abort_if($deduction > $deposit, 422, 'Số tiền khấu trừ không thể vượt quá tiền đặt cọc.');
                $deductionReason = $data['deduction_reason'] ?? 'Thanh lý hợp đồng theo thỏa thuận';
                $refund = round(max(0, $deposit - $deduction), 2);
            }

            $termination = ContractTermination::query()->create([
                'contract_id' => $contract->id,
                'deposit_amount' => $deposit,
                'deduction_amount' => $deduction,
                'deduction_reason' => $deductionReason,
                'refund_amount' => $refund,
                'damage_amount' => $damageAmount,
                'damage_description' => $damageDescription ?: null,
                'return_date' => $data['return_date'],
                'note' => $data['note'] ?? null,
                'utility_reading_id' => $baseline['reading']?->id,
                'electricity_old' => $baseline['electricity'],
                'electricity_new' => $data['electricity_new'],
                'electricity_price' => $data['electricity_price'],
                'water_old' => $baseline['water'],
                'water_new' => $data['water_new'],
                'water_price' => $data['water_price'],
                'utility_total' => $utilityTotal,
                'evidence_files' => $storedEvidence ?: null,
            ]);

            if ($utilityTotal > 0) {
                $issueDate = now('Asia/Ho_Chi_Minh')->startOfDay();
                $invoice = Invoice::query()->create([
                    'invoice_code' => 'INV-TL-' . $termination->id . '-' . strtoupper(Str::random(8)),
                    'contract_id' => $contract->id,
                    'billing_month' => $returnDate->copy()->startOfMonth(),
                    'issue_date' => $issueDate->toDateString(),
                    'due_date' => $issueDate->copy()->addDays(5)->toDateString(),
                    'subtotal' => $utilityTotal,
                    'discount' => 0,
                    'total' => $utilityTotal,
                    'status' => 'unpaid',
                ]);
                $invoice->items()->createMany([
                    ['type' => 'electricity', 'description' => 'Điện phát sinh đến ngày trả phòng (' . $baseline['electricity'] . ' → ' . $data['electricity_new'] . ' kWh)', 'quantity' => $data['electricity_new'] - $baseline['electricity'], 'unit_price' => $data['electricity_price'], 'amount' => round(($data['electricity_new'] - $baseline['electricity']) * $data['electricity_price'], 2)],
                    ['type' => 'water', 'description' => 'Nước phát sinh đến ngày trả phòng (' . $baseline['water'] . ' → ' . $data['water_new'] . ' m³)', 'quantity' => $data['water_new'] - $baseline['water'], 'unit_price' => $data['water_price'], 'amount' => round(($data['water_new'] - $baseline['water']) * $data['water_price'], 2)],
                ]);
                $termination->update(['utility_invoice_id' => $invoice->id]);
                if ($contract->tenant_id) {
                    Notification::notify($contract->tenant_id, 'Hóa đơn điện nước khi trả phòng',
                        'Hóa đơn ' . $invoice->invoice_code . ': ' . number_format($utilityTotal) . ' đ. Vui lòng mở hóa đơn để thanh toán; hạn thanh toán ' . $issueDate->copy()->addDays(5)->format('d/m/Y') . '.',
                        'invoice', 'invoice', $invoice->id);
                }
            }

            if ($damageAmount > 0) {
                $issueDate = now('Asia/Ho_Chi_Minh')->startOfDay();
                $damageInvoice = Invoice::query()->create([
                    'invoice_code' => 'INV-DAM-' . $termination->id . '-' . strtoupper(Str::random(8)),
                    'contract_id' => $contract->id,
                    'billing_month' => $returnDate->copy()->startOfMonth(),
                    'issue_date' => $issueDate->toDateString(),
                    'due_date' => $issueDate->copy()->addDays(5)->toDateString(),
                    'subtotal' => $damageAmount,
                    'discount' => 0,
                    'total' => $damageAmount,
                    'status' => 'unpaid',
                ]);
                $damageInvoice->items()->create([
                    'type' => 'other',
                    'description' => 'Bồi thường hư hỏng: ' . $damageDescription,
                    'quantity' => 1,
                    'unit_price' => $damageAmount,
                    'amount' => $damageAmount,
                ]);
                $termination->update(['damage_invoice_id' => $damageInvoice->id]);

                if ($contract->tenant_id) {
                    Notification::notify(
                        $contract->tenant_id,
                        'Hóa đơn bồi thường hư hỏng',
                        'Hóa đơn ' . $damageInvoice->invoice_code . ': ' . number_format($damageAmount, 0, ',', '.') . ' đ. Nội dung: ' . $damageDescription . '. Vui lòng thanh toán trước ngày ' . $issueDate->copy()->addDays(5)->format('d/m/Y') . '.',
                        'invoice',
                        'invoice',
                        $damageInvoice->id
                    );
                }
            }

            $contract->update(['status' => 'terminated', 'terminated_at' => now()]);
            if ($contract->room) {
                $contract->room->update(['status' => 'available']);
            }

            return $termination;
            });
        } catch (\Throwable $e) {
            foreach ($storedEvidence as $evidence) {
                Storage::disk('local')->delete($evidence['path']);
            }
            throw $e;
        }

        // Bắn thông báo chuông cho người thuê khi thanh lý / chấm dứt hợp đồng
        if ($contract->tenant_id) {
            $roomName = $contract->room?->name ?? 'phòng trọ';
            $reviewSuffix = " Bạn có thể vào mục 'Đánh giá' để chia sẻ trải nghiệm thực tế về phòng trọ cho các bạn thuê sau tham khảo nhé!";
            $msgNotice = $terminationType === 'early'
                ? "Hợp đồng thuê {$roomName} (#{$contract->contract_code}) đã được thanh lý do chấm dứt trước hạn vào ngày " . \Carbon\Carbon::parse($data['return_date'])->format('d/m/Y') . ". Tiền cọc được giữ lại theo điều khoản hợp đồng.{$reviewSuffix}"
                : "Hợp đồng thuê {$roomName} (#{$contract->contract_code}) đã được thanh lý vào ngày " . \Carbon\Carbon::parse($data['return_date'])->format('d/m/Y') . ". Tiền hoàn cọc: " . number_format($termination->refund_amount) . " đ.{$reviewSuffix}";

            Notification::notify(
                $contract->tenant_id,
                'Hợp đồng thuê phòng đã được thanh lý',
                $msgNotice,
                'contract',
                'contract',
                $contract->id
            );
        }

        if (! $request->expectsJson()) {
            return redirect()
                ->route('owner.contracts.show', $contract)
                ->with('success', 'Thanh lý hợp đồng thành công! Trạng thái hợp đồng đã chuyển sang "Đã thanh lý", toàn bộ hồ sơ và biên bản thanh lý được lưu trữ đầy đủ để theo dõi lịch sử. Phòng ' . ($contract->room?->name ?? '') . ' đã chuyển về trạng thái Còn trống.');
        }

        return response()->json(['message' => 'Contract terminated and deposit settled.', 'data' => $termination]);
    }

    public function terminationEvidence(Request $request, Contract $contract, int $index)
    {
        $this->ownedContract($request, $contract);
        $evidenceFiles = $contract->termination?->evidence_files ?? [];
        abort_unless(isset($evidenceFiles[$index - 1]), 404);

        $evidence = $evidenceFiles[$index - 1];
        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence['path']), 404);

        $extension = strtolower(pathinfo($evidence['path'], PATHINFO_EXTENSION));
        if ($extension === 'pdf') {
            return $disk->download($evidence['path'], $evidence['name']);
        }

        return response()->file($disk->path($evidence['path']), [
            'Content-Type' => $disk->mimeType($evidence['path']) ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Gia hạn thời hạn hợp đồng thuê phòng.
     */
    public function extend(Request $request, Contract $contract)
    {
        $owner = $this->actingOwner($request);
        abort_unless($contract->owner_id === $owner->id, 404);
        abort_if($contract->status === 'terminated', 422, 'Không thể gia hạn hợp đồng đã thanh lý.');

        $isExpiredOrDue = $contract->status === 'expired' || now()->startOfDay()->gte(\Carbon\Carbon::parse($contract->end_date)->startOfDay());
        if (! $isExpiredOrDue) {
            $msg = 'Hợp đồng vẫn đang còn thời hạn, chỉ có thể gia hạn khi hợp đồng đã hết hiệu lực hoặc tới ngày kết thúc.';
            if (! $request->expectsJson()) {
                return back()->withErrors(['extend' => $msg])->withInput();
            }
            abort(422, $msg);
        }

        // Chuẩn hóa giá thuê mới nếu có nhập
        if ($request->filled('new_rent')) {
            $cleanRent = preg_replace('/[^\d]/', '', (string) $request->input('new_rent'));
            $request->merge(['new_rent' => $cleanRent !== '' ? $cleanRent : null]);
        }

        $data = $request->validate([
            'new_end_date' => ['required', 'date', 'after:' . $contract->end_date],
            'new_rent' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string'],
        ], [
            'new_end_date.required' => 'Vui lòng chọn ngày kết thúc mới cho hợp đồng.',
            'new_end_date.after' => 'Ngày kết thúc mới phải sau ngày kết thúc hiện tại (' . \Carbon\Carbon::parse($contract->end_date)->format('d/m/Y') . ').',
            'new_rent.numeric' => 'Giá thuê mới phải là một số hợp lệ.',
            'new_rent.min' => 'Giá thuê không được nhỏ hơn 0.',
        ]);

        $updates = [
            'end_date' => $data['new_end_date'],
            'status' => 'active',
        ];

        if (!empty($data['new_rent'])) {
            $updates['rent'] = (float) $data['new_rent'];
        }

        $contract->update($updates);

        if ($contract->room) {
            $roomUpdates = ['status' => 'rented'];
            if (!empty($data['new_rent'])) {
                $roomUpdates['price'] = (float) $data['new_rent'];
            }
            $contract->room->update($roomUpdates);
        }

        // Bắn thông báo chuông cho người thuê
        if ($contract->tenant_id) {
            $roomName = $contract->room?->name ?? 'phòng trọ';
            $formattedDate = \Carbon\Carbon::parse($data['new_end_date'])->format('d/m/Y');
            Notification::notify(
                $contract->tenant_id,
                'Hợp đồng thuê phòng đã được gia hạn',
                "Hợp đồng thuê {$roomName} (#{$contract->contract_code}) đã được gia hạn thành công đến ngày {$formattedDate}." . (!empty($data['new_rent']) ? " Giá thuê: " . number_format((float)$data['new_rent']) . " đ/tháng." : ""),
                'contract',
                'contract',
                $contract->id
            );
        }

        if (! $request->expectsJson()) {
            return redirect()
                ->route('owner.contracts.show', $contract)
                ->with('success', 'Gia hạn hợp đồng thành công đến ngày ' . \Carbon\Carbon::parse($data['new_end_date'])->format('d/m/Y') . '.');
        }

        return response()->json(['message' => 'Contract extended successfully.', 'data' => $contract]);
    }

    private function owner(Request $request): User
    {
        $user = $request->user();
        if (! $user) {
            if (! $request->expectsJson()) {
                throw new AuthenticationException('Authentication is required.', ['web'], route('login'));
            }

            abort(401, 'Authentication is required.');
        }
        abort_unless($user->role === 'owner', 403, 'Only owners can manage contracts.');

        return $user;
    }

    /**
     * DEMO MODE: web (trình duyệt) chưa đăng nhập thì dùng owner đầu tiên
     * để test luồng tạo HĐ/thêm người ở cùng. JSON API vẫn bắt buộc đăng nhập.
     * Muốn bật lại login: thay actingOwner() bằng owner() ở store/terminate/ownedContract.
     */
    private function actingOwner(Request $request): User
    {
        $user = $request->user();
        if ($user) {
            abort_unless($user->role === 'owner', 403, 'Only owners can manage contracts.');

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

    private function ownedContract(Request $request, Contract $contract): Contract
    {
        $owner = $this->actingOwner($request);
        abort_unless($contract->owner_id === $owner->id, 404);

        return $contract;
    }

    private function contractCode(): string
    {
        do {
            $code = 'CTR-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
        } while (Contract::query()->where('contract_code', $code)->exists());

        return $code;
    }
}
