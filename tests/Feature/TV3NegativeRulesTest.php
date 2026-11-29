<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use App\Models\ViewingAppointment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TV3NegativeRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_contract_creation_only_lists_unused_appointments_for_vacant_rooms(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà A', 'type' => 'rooming_house',
            'address' => 'Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1', 'status' => 'active',
        ]);
        $book = fn (Room $room, string $message) => ViewingAppointment::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'appointment_date' => now()->addDay()->toDateString(), 'appointment_time' => '09:00:00',
            'phone' => '0901234567', 'status' => 'confirmed', 'message' => $message,
        ]);

        foreach ([
            ['Phòng đã cho thuê', 'rented', null],
            ['Phòng có hợp đồng nháp', 'available', 'draft'],
            ['Phòng có hợp đồng hiệu lực', 'available', 'active'],
            ['Phòng đã trả có liên kết lịch hẹn', 'available', 'terminated'],
            ['Phòng đã trả có hợp đồng cũ', 'available', 'terminated'],
        ] as $index => [$roomName, $roomStatus, $contractStatus]) {
            $room = Room::create([
                'property_id' => $property->id, 'name' => $roomName, 'status' => $roomStatus,
                'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
            ]);
            $appointment = $book($room, 'Lịch cũ của '.$roomName);
            $appointment->forceFill(['created_at' => now()->subDays(3)])->save();

            if ($contractStatus) {
                Contract::create([
                    'contract_code' => 'HD-REQUEST-'.$index, 'room_id' => $room->id,
                    'owner_id' => $owner->id, 'tenant_id' => $tenant->id,
                    'viewing_appointment_id' => $index === 3 ? $appointment->id : null,
                    'start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->addMonth()->toDateString(),
                    'rent' => 3000000, 'deposit' => 3000000, 'status' => $contractStatus,
                    'created_at' => now()->subDays(2),
                ]);
            }
        }

        $newAppointment = $book($room, 'Yêu cầu mới sau khi phòng trống');

        $this->actingAs($owner)->get(route('owner.contracts.create'))
            ->assertOk()
            ->assertViewHas('requests', fn ($requests) => $requests->pluck('id')->all() === [$newAppointment->id])
            ->assertSee('Yêu cầu mới sau khi phòng trống')
            ->assertDontSee('Lịch cũ của')
            ->assertDontSee('Phòng đã cho thuê')
            ->assertDontSee('Phòng có hợp đồng nháp')
            ->assertDontSee('Phòng có hợp đồng hiệu lực');
    }

    public function test_tv3_negative_business_rules(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2025-12-31 09:00:00'));

        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create([
            'role' => 'tenant', 'status' => 'active', 'identity_card' => '079111111111', 'phone' => '0901234567',
        ]);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro A', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);
        \Illuminate\Support\Facades\DB::table('viewing_appointments')->insert([
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'appointment_date' => '2026-01-01', 'appointment_time' => '09:00:00',
            'phone' => '0900000000', 'message' => 'Muon thue', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner);

        $contract = $this->postJson('/owner/contracts', [
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'rent' => 3000000, 'deposit' => 3000000, 'status' => 'active',
            'initial_electricity_reading' => 100,
            'initial_water_reading' => 10,
        ])->assertCreated()->json('data');

        // Phòng đã có HĐ active -> tạo nữa phải 422
        $this->postJson('/owner/contracts', [
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-03-01', 'end_date' => '2026-12-31',
            'rent' => 3000000, 'deposit' => 3000000,
            'initial_electricity_reading' => 100, 'initial_water_reading' => 10,
        ])->assertStatus(422);

        // max_people = 2 -> chỉ thêm được 1 người ở cùng
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Mot', 'identity_card' => '012345678901',
            'phone' => '0911111111', 'relationship' => 'Bạn',
        ])->assertCreated();
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Hai', 'identity_card' => '012345678902',
            'phone' => '0911111112', 'relationship' => 'Bạn',
        ])->assertStatus(422);

        $room->update(['max_people' => 5]);

        // Trùng CCCD -> 422
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Mot Sao', 'identity_card' => '012345678901',
            'phone' => '0911111113', 'relationship' => 'Bạn',
        ])->assertUnprocessable()->assertJsonValidationErrors('identity_card');
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Ba', 'identity_card' => '012345678903',
            'phone' => '0911111111', 'relationship' => 'Bạn',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Bon', 'identity_card' => '079111111111',
            'phone' => '0911111114', 'relationship' => 'Bạn',
        ])->assertUnprocessable()->assertJsonValidationErrors('identity_card');
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi Nam', 'identity_card' => '012345678904',
            'phone' => '0901234567', 'relationship' => 'Bạn',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');

        // Chỉ số mới < cũ -> 422
        $this->travelTo(\Carbon\Carbon::parse('2026-02-01 09:00:00'));
        $this->postJson('/owner/utilities', [
            'room_id' => $room->id, 'month' => '2026-02-01', 'reading_date' => '2026-02-01',
            'electricity_old' => 100, 'electricity_new' => 50,
            'electricity_price' => 3500,
            'water_old' => 10, 'water_new' => 12, 'water_price' => 15000,
        ])->assertStatus(422);

        // Trùng room+month -> 422
        $this->postJson('/owner/utilities', [
            'room_id' => $room->id, 'month' => '2026-02-01', 'reading_date' => '2026-02-01',
            'electricity_new' => 120, 'electricity_price' => 3500,
            'water_new' => 15, 'water_price' => 15000,
        ])->assertCreated();
        $this->postJson('/owner/utilities', [
            'room_id' => $room->id, 'month' => '2026-02-01', 'reading_date' => '2026-02-01',
            'electricity_new' => 130, 'electricity_price' => 3500,
            'water_new' => 16, 'water_price' => 15000,
        ])->assertStatus(422);

        // Khấu trừ vượt cọc -> 422
        $this->putJson("/owner/contracts/{$contract['id']}/terminate", [
            'deduction_amount' => 99999999, 'return_date' => '2026-12-31',
        ])->assertStatus(422);
    }

    public function test_contract_start_date_must_be_today_or_later(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-27 09:00:00'));

        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro A', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);
        $this->actingAs($owner)
            ->get(route('owner.contracts.create'))
            ->assertOk()
            ->assertSee('min="2026-11-27"', false);

        $this->postJson(route('owner.contracts.store'), [
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'start_date' => '2026-11-26',
            'end_date' => '2027-11-26',
            'rent' => 3000000,
            'deposit' => 3000000,
            'initial_electricity_reading' => 0, 'initial_water_reading' => 0,
            'status' => 'active',
        ])->assertUnprocessable()->assertJsonValidationErrors('start_date');
    }

    public function test_direct_contract_rejects_a_room_that_entered_maintenance_after_form_opened(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà trọ A', 'type' => 'rooming_house',
            'address' => 'Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1', 'status' => 'active',
        ]);
        $room = Room::create([
            'property_id' => $property->id, 'name' => 'A101', 'status' => 'available',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);

        $createUrl = route('owner.contracts.create', ['room_id' => $room->id]);
        $this->actingAs($owner)->get($createUrl)->assertOk()->assertSee('A101');
        $room->update(['status' => 'maintenance']);

        $this->from($createUrl)->post(route('owner.contracts.store'), [
            'room_id' => $room->id,
            'tenant_mode' => 'walkin',
            'walkin_name' => 'Khách vãng lai',
            'walkin_phone' => '0901234567',
            'walkin_email' => 'maintenance-walkin@example.com',
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'initial_electricity_reading' => 0,
            'initial_water_reading' => 0,
        ])->assertRedirect($createUrl)->assertSessionHasErrors('room_id');

        $this->get($createUrl)->assertOk()->assertSee('Phòng đang bảo trì, không thể lập hợp đồng.');
        $this->assertSame('maintenance', $room->fresh()->status);
        $this->assertDatabaseMissing('contracts', ['room_id' => $room->id]);
        $this->assertDatabaseMissing('users', ['email' => 'maintenance-walkin@example.com']);
    }

    public function test_tv3_web_forms_create_and_update(): void
    {
        config()->set('app.demo_guest', true); // bật demo mode cho guest test
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro A', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);
        $demoTenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        Contract::query()->create([
            'contract_code' => 'HD-WEB-DEMO-' . $demoTenant->id, 'room_id' => $room->id,
            'owner_id' => $owner->id, 'tenant_id' => $demoTenant->id,
            'start_date' => '2026-08-01', 'end_date' => '2027-08-01',
            'rent' => 3000000, 'deposit' => 3000000, 'payment_cycle' => 'monthly',
            'status' => 'active', 'signed_at' => now(),
        ]);

        // DEMO MODE: chưa đăng nhập vẫn Lưu được trên web (dùng owner đầu tiên).
        $this->post('/owner/services', [
            'name' => 'Dịch vụ demo', 'unit' => 'tháng', 'price' => 10000,
        ])->assertRedirect(route('owner.services.index'));
        $this->assertDatabaseHas('services', ['owner_id' => $owner->id, 'name' => 'Dịch vụ demo']);
        $this->post('/owner/utilities', [
            'room_id' => $room->id, 'month' => '2026-09-01', 'reading_date' => '2026-09-01',
            'electricity_new' => 100, 'electricity_price' => 3500,
            'water_new' => 20, 'water_price' => 15000,
        ])->assertRedirect(route('owner.utilities.index', ['all' => 1]));
        $this->assertDatabaseHas('utility_readings', ['room_id' => $room->id]);

        // JSON không đăng nhập vẫn 401.
        $this->postJson('/owner/services', [
            'name' => 'X', 'unit' => 'tháng', 'price' => 1,
        ])->assertUnauthorized();

        // Login bằng form thật rồi Lưu phải thành công.
        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('landlord.dashboard'));
        $this->assertAuthenticatedAs($owner);

        // Trang Thêm dịch vụ mở được (trước đây route không tồn tại)
        $this->get('/owner/services/create')->assertSuccessful();

        // Submit form web tạo dịch vụ -> redirect về index
        $this->post('/owner/services', [
            'name' => 'Vệ sinh', 'unit' => 'tháng', 'price' => 50000,
        ])->assertRedirect(route('owner.services.index'));
        $this->assertDatabaseHas('services', ['owner_id' => $owner->id, 'name' => 'Vệ sinh']);
        $service = $owner->services()->where('name', 'Vệ sinh')->sole();

        // Trang Sửa load đúng dữ liệu
        $this->get("/owner/services/{$service->id}")->assertSuccessful()->assertSee('Vệ sinh');

        // Submit form web sửa dịch vụ -> redirect về index
        $this->put("/owner/services/{$service->id}", [
            'name' => 'Vệ sinh', 'unit' => 'tháng', 'price' => 60000, 'status' => 'active',
        ])->assertRedirect(route('owner.services.index'));

        // Trang ghi điện nước mở được với danh sách phòng
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro A', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);
        $webTenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        Contract::query()->create([
            'contract_code' => 'HD-WEB-FORM-' . $webTenant->id, 'room_id' => $room->id,
            'owner_id' => $owner->id, 'tenant_id' => $webTenant->id,
            'start_date' => '2026-08-01', 'end_date' => '2027-08-01',
            'rent' => 3000000, 'deposit' => 3000000, 'payment_cycle' => 'monthly',
            'status' => 'active', 'signed_at' => now(),
        ]);
        $this->get('/owner/utilities/create')->assertSuccessful()->assertSee('Phong 101');

        // Submit form web ghi chỉ số -> redirect về index
        $this->post('/owner/utilities', [
            'room_id' => $room->id, 'month' => '2026-09-01', 'reading_date' => '2026-09-01',
            'electricity_new' => 100, 'electricity_price' => 3500,
            'water_new' => 20, 'water_price' => 15000,
        ])->assertRedirect(route('owner.utilities.index', ['all' => 1]));
        $this->assertDatabaseHas('utility_readings', ['room_id' => $room->id]);
    }

    public function test_tv3_web_contract_store_and_members(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2025-12-31 09:00:00'));

        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro A', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 3,
        ]);
        $otherRoom = Room::create([
            'property_id' => $property->id, 'name' => 'Phòng 102',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 3,
        ]);
        $appointment = ViewingAppointment::create([
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'appointment_date' => '2026-09-20', 'appointment_time' => '09:00:00',
            'phone' => '0900000000', 'message' => 'Muon thue', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner);

        // Trang tạo HĐ hiện giá phòng + yêu cầu thuê từ DB.
        $this->get('/owner/contracts/create')
            ->assertSuccessful()
            ->assertSee('data-price=', false)
            ->assertSee('Muon thue')
            ->assertSee('viewing_appointment_id='.$appointment->id, false)
            ->assertDontSee('id="lockedRoomHelp"', false)
            ->assertSee('id="modeWalkin"', false)
            ->assertSee('Tổng quan');

        $createUrl = route('owner.contracts.create', [
            'viewing_appointment_id' => $appointment->id,
            'room_id' => $otherRoom->id,
        ]);
        $this->get($createUrl)
            ->assertOk()
            ->assertViewHas('selectedRoomId', $room->id)
            ->assertSee('disabled aria-describedby="lockedRoomHelp"', false)
            ->assertSee('type="hidden" name="room_id" value="'.$room->id.'"', false)
            ->assertSee('id="rentInput" value="3000000.00" class="form-control bg-light" readonly', false)
            ->assertSee('id="depositInput" value="3000000.00" class="form-control bg-light" readonly', false)
            ->assertSee('name="initial_electricity_reading"', false)
            ->assertSee('name="initial_water_reading"', false)
            ->assertDontSee('id="modeWalkin"', false)
            ->assertDontSee('id="walkinTenantSection"', false);

        $contractData = [
            'room_id' => $room->id, 'tenant_id' => $tenant->id,
            'viewing_appointment_id' => $appointment->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'rent' => 1000000, 'deposit' => 0, 'status' => 'active',
            'initial_electricity_reading' => 100.25, 'initial_water_reading' => 20.5,
        ];
        $this->post(route('owner.contracts.store'), [
            ...$contractData, 'room_id' => $otherRoom->id,
        ], ['referer' => $createUrl])->assertRedirect($createUrl)->assertSessionHasErrors('room_id');
        $this->assertDatabaseCount('contracts', 0);
        $this->get($createUrl)->assertOk()->assertViewHas('selectedRoomId', $room->id);

        $this->post(route('owner.contracts.store'), [
            ...$contractData,
            'tenant_mode' => 'walkin',
            'walkin_name' => 'Khách thuê trực tiếp',
            'walkin_phone' => '0901234567',
            'walkin_email' => 'walkin@example.com',
        ], ['referer' => $createUrl])->assertRedirect($createUrl)->assertSessionHasErrors('tenant_mode');
        $this->assertDatabaseCount('contracts', 0);
        $this->assertDatabaseMissing('users', ['email' => 'walkin@example.com']);
        $this->get($createUrl)->assertOk()
            ->assertSee('id="modeExisting" class="form-check-input" checked', false)
            ->assertDontSee('id="modeWalkin"', false);

        $this->post(route('owner.contracts.store'), $contractData)->assertRedirect(route('owner.contracts.index'));
        $contract = \App\Models\Contract::query()->where('room_id', $room->id)->first();
        $this->assertNotNull($contract);
        $this->assertEquals($appointment->id, $contract->viewing_appointment_id);
        $this->assertSame($room->price, $contract->rent);
        $this->assertSame($room->deposit, $contract->deposit);

        // Trang chi tiết có form thêm người ở cùng.
        $this->get("/owner/contracts/{$contract->id}")->assertSuccessful()->assertSee('Người ở cùng');

        $membersUrl = "/owner/contracts/{$contract->id}/members";
        $this->postJson($membersUrl, [
            'name' => 'Người Thử', 'identity_card' => '012345678901',
        ])->assertJsonValidationErrors(['phone', 'relationship']);
        $this->postJson($membersUrl, [
            'name' => 'Người 123', 'identity_card' => '012345678901',
            'phone' => '0911111111', 'relationship' => 'Bạn',
        ])->assertJsonValidationErrors('name');
        $this->postJson($membersUrl, [
            'name' => 'Người Thử', 'identity_card' => '012345678901',
            'phone' => '0911111111', 'relationship' => 'Bạn cùng phòng',
        ])->assertJsonValidationErrors('relationship');

        // Thêm người ở cùng qua web -> quay về chi tiết.
        $this->post($membersUrl, [
            'name' => 'Nguoi o cung', 'identity_card' => '012345678901',
            'phone' => '0911111111', 'relationship' => 'Bạn',
        ])->assertRedirect(route('owner.contracts.show', $contract));
        $this->assertDatabaseHas('contract_members', ['contract_id' => $contract->id, 'identity_card' => '012345678901']);
        $member = \App\Models\ContractMember::query()->where('contract_id', $contract->id)->first();

        // Vượt quá số người -> quay về kèm lỗi (không 500).
        $this->post($membersUrl, [
            'name' => 'Nguoi Hai', 'identity_card' => '012345678902',
            'phone' => '0911111112', 'relationship' => 'Bạn',
        ]);
        $this->post($membersUrl, [
            'name' => 'Nguoi Ba', 'identity_card' => '012345678903',
            'phone' => '0911111113', 'relationship' => 'Bạn',
        ])->assertSessionHasErrors('member');

        // Xóa người ở cùng qua web.
        $this->post($membersUrl, [
            'action' => 'remove', 'member_id' => $member->id,
        ])->assertRedirect(route('owner.contracts.show', $contract));
        $this->assertDatabaseMissing('contract_members', ['id' => $member->id]);

        // Trang "Thêm người ở cùng" liệt kê hợp đồng thật, form submit được.
        $this->get('/owner/tenants/create')
            ->assertSuccessful()
            ->assertSee('Thêm người ở cùng')
            ->assertSee($contract->contract_code)
            ->assertSee('Tổng quan');
        $this->post($membersUrl, [
            'contract_id' => $contract->id,
            'name' => 'Nguoi tu trang them', 'identity_card' => '012345678999',
            'phone' => '0911111114', 'relationship' => 'Khác',
        ])->assertRedirect('/owner/tenants/create');
        $this->assertDatabaseHas('contract_members', ['contract_id' => $contract->id, 'identity_card' => '012345678999']);
    }
}
