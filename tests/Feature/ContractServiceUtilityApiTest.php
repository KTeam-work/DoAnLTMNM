<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContractServiceUtilityApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_browser_menu_links_render_their_blade_pages(): void
    {
        config()->set('app.demo_guest', true); // cho phép guest xem demo
        $this->get('/tenant')->assertRedirect('/tenant/home');
        $this->get('/owner/tenants')->assertSuccessful();
        $this->get('/owner/contracts')->assertSuccessful();
        $owner = User::factory()->create(['role' => 'owner']);
        $tenant = User::factory()->create(['role' => 'tenant']);
        $property = Property::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Nha tro A',
            'type' => 'rooming_house',
            'address' => '1 Duong A',
            'district' => 'Quan 1',
            'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id,
            'name' => 'Phong 101',
            'area' => 25,
            'price' => 3000000,
            'deposit' => 3000000,
            'max_people' => 2,
        ]);
        $contract = \App\Models\Contract::query()->create([
            'contract_code' => 'HD-BROWSER-' . $tenant->id,
            'room_id' => $room->id,
            'owner_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'rent' => 3000000,
            'deposit' => 3000000,
            'payment_cycle' => 'monthly',
            'status' => 'active',
            'signed_at' => now(),
        ]);

        foreach ([
            '/tenant/contracts',
            '/owner/tenants',
            '/owner/tenants/create',
            "/owner/tenants/{$tenant->id}/edit",
            "/owner/tenants/{$tenant->id}",
            '/owner/contracts',
            '/owner/contracts/create',
            '/owner/services',
            '/owner/services/1',
            '/owner/utilities',
            '/owner/utilities/create',
        ] as $url) {
            $this->actingAs($owner)->get($url)->assertSuccessful();
        }
    }

    public function test_service_forms_accept_and_display_vietnamese_prices(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $property = Property::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Nha tro A',
            'type' => 'rooming_house',
            'address' => '1 Duong A',
            'district' => 'Quan 1',
            'ward' => 'Phuong 1',
        ]);

        $this->actingAs($owner)->get(route('owner.services.index', ['property_id' => $property->id]))
            ->assertOk()->assertSee('data-service-price', false)->assertSee('js/tv3/services/price.js')
            ->assertSee('Tìm dịch vụ theo tên hoặc mô tả')->assertSee('js/tv3/services/catalog-filters.js');
        $this->post(route('owner.services.store'), [
            'property_id' => $property->id, 'name' => 'Internet', 'unit' => 'tháng', 'price_vnd' => '5.000',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $service = $owner->services()->sole();
        $this->assertSame('5000.00', $service->price);
        $this->get(route('owner.services.edit', $service->id))->assertOk()->assertSee('value="5.000"', false);

        $this->put(route('owner.services.update', $service), [
            'property_id' => $property->id, 'status' => 'active', 'price_vnd' => '500,50',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('500.50', $service->fresh()->price);
        $this->assertDatabaseHas('property_services', ['service_id' => $service->id, 'price' => 500.50]);
        $this->deleteJson("/owner/services/{$service->id}")->assertStatus(405);
        $this->assertDatabaseHas('services', ['id' => $service->id]);
    }

    public function test_service_names_are_unique_per_owner_ignoring_case_and_extra_whitespace(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $otherOwner = User::factory()->create(['role' => 'owner']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà trọ A', 'type' => 'rooming_house',
            'address' => 'Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1',
        ]);
        $indexUrl = route('owner.services.index', ['property_id' => $property->id]);
        $payload = ['property_id' => $property->id, 'unit' => 'tháng', 'price_vnd' => '5.000'];
        $existing = $owner->services()->create(['name' => 'Giữ   xe', 'unit' => 'tháng', 'price' => 5000, 'status' => 'active']);
        $otherService = $owner->services()->create(['name' => 'Internet', 'unit' => 'tháng', 'price' => 5000, 'status' => 'active']);

        $this->actingAs($owner)->from($indexUrl)->post(
            route('owner.services.store'),
            $payload + ['name' => '  GIỮ XE  ']
        )->assertRedirect($indexUrl)->assertSessionHasErrors(['name' => 'Tên dịch vụ này đã tồn tại.']);
        $this->get($indexUrl)->assertOk()->assertSee('aria-describedby="modalServiceNameError"', false)
            ->assertSee('Tên dịch vụ này đã tồn tại.');

        $this->putJson(route('owner.services.update', $otherService), ['name' => "Giữ\t xe"])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Internet', $otherService->fresh()->name);
        $this->assertSame(2, $owner->services()->count());
        $this->putJson(route('owner.services.update', $existing), ['name' => 'GIỮ XE'])
            ->assertOk()->assertJsonPath('data.name', 'GIỮ XE');

        $this->actingAs($otherOwner)->postJson(route('owner.services.store'), [
            'name' => 'Giữ xe', 'unit' => 'tháng', 'price' => 5000,
        ])->assertCreated();
    }

    public function test_edit_service_form_rejects_an_existing_duplicate_name_until_it_is_changed(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $owner->services()->create(['name' => 'Giữ xe', 'unit' => 'tháng', 'price' => 5000, 'status' => 'active']);
        $service = $owner->services()->create(['name' => 'GIỮ   XE', 'unit' => 'tháng', 'price' => 5000, 'status' => 'active']);
        $editUrl = route('owner.services.edit', $service->id);
        $updateUrl = route('owner.services.update', $service);
        $form = ['_method' => 'PUT', 'unit' => 'tháng', 'price_vnd' => '6.000', 'status' => 'active'];

        $this->actingAs($owner)->get($editUrl)->assertOk()->assertSee('GIỮ   XE');
        $this->from($editUrl)->post($updateUrl, $form + ['name' => 'GIỮ   XE'])
            ->assertRedirect($editUrl)->assertSessionHasErrors(['name' => 'Tên dịch vụ này đã tồn tại.']);
        $this->get($editUrl)->assertOk()->assertSee('Tên dịch vụ này đã tồn tại.');
        $this->assertSame('5000.00', $service->fresh()->price);

        $this->from($editUrl)->post($updateUrl, $form + ['name' => 'Giữ xe máy'])
            ->assertRedirect(route('owner.services.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('services', [
            'id' => $service->id, 'name' => 'Giữ xe máy', 'price' => 6000,
        ]);
    }

    public function test_owner_and_tenant_can_use_the_assigned_contract_service_and_utility_endpoints(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2025-12-31 09:00:00'));

        $owner = User::factory()->create(['role' => 'owner']);
        $tenant = User::factory()->create(['role' => 'tenant']);
        $property = Property::query()->create([
            'owner_id' => $owner->id,
            'name' => 'Nha tro A',
            'type' => 'rooming_house',
            'address' => '1 Duong A',
            'district' => 'Quan 1',
            'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id,
            'name' => 'Phong 101',
            'area' => 25,
            'price' => 3000000,
            'deposit' => 3000000,
            'max_people' => 2,
        ]);
        \Illuminate\Support\Facades\DB::table('viewing_appointments')->insert([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'appointment_date' => '2026-01-01',
            'appointment_time' => '09:00:00',
            'phone' => '0900000000',
            'message' => 'Muon thue',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $contract = $this->actingAs($owner)->postJson('/owner/contracts', [
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'rent' => 3000000,
            'deposit' => 3000000,
            'initial_electricity_reading' => 0,
            'initial_water_reading' => 0,
            'status' => 'active',
        ])->assertCreated()->json('data');

        $this->putJson("/owner/contracts/{$contract['id']}/initial-utilities", [
            'initial_electricity_reading' => 10,
            'initial_water_reading' => 4,
        ])->assertOk()->assertJsonPath('data.initial_electricity_reading', '10.00');

        $member = $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'name' => 'Nguoi o cung',
            'identity_card' => '012345678901',
            'phone' => '0912345678',
            'relationship' => 'Bạn',
        ])->assertCreated()->json('data');
        $this->postJson("/owner/contracts/{$contract['id']}/members", [
            'action' => 'remove',
            'member_id' => $member['id'],
        ])->assertOk();

        $service = $this->postJson('/owner/services', [
            'name' => 'Internet',
            'unit' => 'thang',
            'price' => 100000,
            'property_id' => $property->id,
        ])->assertCreated()->json('data');
        $this->putJson('/owner/services', [
            'id' => $service['id'],
            'property_id' => $property->id,
            'price' => 120000,
        ])->assertOk();
        $this->getJson('/owner/services')->assertOk()->assertJsonCount(1, 'data');

        $this->travelTo(\Carbon\Carbon::parse('2026-02-01 09:00:00'));
        $reading = $this->postJson('/owner/utilities', [
            'room_id' => $room->id,
            'month' => '2026-02-01',
            'reading_date' => '2026-02-01',
            'electricity_new' => 25,
            'electricity_price' => 3500,
            'water_new' => 8,
            'water_price' => 15000,
        ])->assertCreated()->json('data');
        $this->assertSame('10.00', $reading['electricity_old']);
        $this->putJson('/owner/utilities', ['id' => $reading['id'], 'electricity_new' => 30])->assertOk();

        $this->getJson('/owner/tenants')->assertOk()->assertJsonPath('data.0.id', $tenant->id);
        $this->actingAs($tenant)->getJson('/tenant/contracts')->assertOk()->assertJsonPath('data.0.id', $contract['id']);
        $this->getJson("/tenant/contracts/{$contract['id']}")->assertOk();

        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 09:00:00'));
        $this->actingAs($owner)->putJson("/owner/contracts/{$contract['id']}/terminate", [
            'deduction_amount' => 500000,
            'return_date' => '2026-12-31',
            'electricity_new' => 30,
            'electricity_price' => 3500,
            'water_new' => 8,
            'water_price' => 15000,
        ])->assertOk()->assertJsonPath('data.refund_amount', '2500000.00');
    }

    public function test_room_preview_and_name_checks_work_in_both_room_forms(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà trọ A', 'type' => 'rooming_house',
            'address' => '1 Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1',
        ]);
        $payload = [
            'property_id' => $property->id, 'name' => 'phong a202',
            'area' => 20, 'price' => 1500000, 'deposit' => 1500000,
            'max_people' => 2, 'status' => 'available',
        ];
        Room::create(array_replace($payload, ['name' => 'Phòng A202', 'floor' => 2, 'room_code' => 'Q1-07']));
        $manage = route('owner.rooms.index');

        $this->actingAs($owner)->get($manage)->assertOk()->assertSee('data-room-code="Q1_08"', false);
        $this->get(route('owner.rooms.create'))->assertOk()->assertSee('data-room-code="Q1_08"', false);

        $this->from($manage)->post(route('owner.rooms.store'), $payload)->assertRedirect($manage)->assertSessionHasErrors('name');
        $this->get($manage)->assertOk()->assertSee('modalRoomNameError')->assertSee('value="Q1_08"', false);
        $this->post(route('owner.rooms.store'), $payload + ['floor' => 2])->assertSessionHasErrors('name');
        $this->post(route('owner.rooms.store'), $payload + ['floor' => 3])->assertRedirect($manage)->assertSessionHasNoErrors();

        $newRoom = Room::where('room_code', 'Q1_08')->sole();
        $this->put(route('owner.rooms.update', $newRoom), array_replace($payload, [
            'name' => 'PHÒNG A202', 'floor' => 2,
        ]))->assertSessionHasErrors('name');
        $this->put(route('owner.rooms.update', $newRoom), array_replace($payload, [
            'name' => 'PHÒNG A202', 'floor' => 3,
        ]))->assertRedirect($manage)->assertSessionHasNoErrors();
    }

    public function test_room_creation_and_editing_require_matching_rent_and_deposit(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà trọ A', 'type' => 'rooming_house',
            'address' => '1 Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1',
        ]);
        $payload = [
            'property_id' => $property->id, 'name' => 'A101', 'area' => 20,
            'max_people' => 2, 'status' => 'available', 'price' => '3.000',
        ];
        $this->actingAs($owner);
        foreach ([2000, 4000] as $deposit) {
            $this->postJson(route('owner.rooms.store'), $payload + ['deposit' => $deposit])
                ->assertUnprocessable()->assertJsonValidationErrors('deposit');
        }
        $this->assertDatabaseCount('rooms', 0);
        $this->post(route('owner.rooms.store'), $payload + ['deposit' => '3000'])
            ->assertRedirect(route('owner.rooms.index'))->assertSessionHasNoErrors();

        $room = Room::sole();
        $updateUrl = route('owner.rooms.update', $room);
        $payload['price'] = '4.000';
        foreach ([3000, 5000] as $deposit) {
            $this->putJson($updateUrl, $payload + ['deposit' => $deposit])
                ->assertUnprocessable()->assertJsonValidationErrors('deposit');
        }
        $this->assertSame('3000.00', $room->fresh()->price);
        $this->assertSame('3000.00', $room->fresh()->deposit);
        $this->put($updateUrl, $payload + ['deposit' => '4.000'])
            ->assertRedirect(route('owner.rooms.index'))->assertSessionHasNoErrors();
        $this->assertSame('4000.00', $room->fresh()->price);
        $this->assertSame('4000.00', $room->fresh()->deposit);

        $room->update(['status' => 'rented', 'deposit' => 2000]);
        $this->put($updateUrl, array_replace($payload, ['status' => 'rented', 'price' => '5.000', 'deposit' => '5.000']))
            ->assertRedirect(route('owner.rooms.index'))->assertSessionHasNoErrors();
        $this->assertSame('4000.00', $room->fresh()->price);
        $this->assertSame('2000.00', $room->fresh()->deposit);
    }

    public function test_occupied_room_capacity_cannot_drop_below_registered_occupants(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $tenant = User::factory()->create(['role' => 'tenant']);
        $property = Property::create([
            'owner_id' => $owner->id, 'name' => 'Nhà trọ A', 'type' => 'rooming_house',
            'address' => 'Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1',
        ]);
        $room = Room::create([
            'property_id' => $property->id, 'name' => 'A101', 'status' => 'rented',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 4,
        ]);
        $contract = Contract::create([
            'contract_code' => 'HD-CAPACITY', 'room_id' => $room->id, 'owner_id' => $owner->id,
            'tenant_id' => $tenant->id, 'status' => 'active', 'payment_cycle' => 'monthly',
            'start_date' => today()->toDateString(), 'end_date' => today()->addYear()->toDateString(),
            'rent' => 3000000, 'deposit' => 3000000,
        ]);
        $contract->members()->createMany([
            ['name' => 'Người ở cùng A', 'identity_card' => '012345678901'],
            ['name' => 'Người ở cùng B', 'identity_card' => '012345678902'],
        ]);
        $editUrl = route('owner.rooms.edit', $room);
        $updateUrl = route('owner.rooms.update', $room);
        $payload = ['name' => $room->name, 'status' => 'rented', 'area' => 25];
        $message = 'Phòng đang có 3 người đã đăng ký ở. Sức chứa phải từ 3 người trở lên.';

        $this->actingAs($owner)->get($editUrl)->assertOk()->assertSee('Đã đăng ký 3 người ở.');
        $this->from($editUrl)->put($updateUrl, $payload + ['max_people' => 2])
            ->assertRedirect($editUrl)->assertSessionHasErrors(['max_people' => $message]);
        $this->get($editUrl)->assertOk()->assertSee($message);
        $this->assertSame(4, $room->fresh()->max_people);
        foreach ([3, 5] as $capacity) {
            $this->put($updateUrl, $payload + ['max_people' => $capacity])
                ->assertRedirect(route('owner.rooms.index'))->assertSessionHasNoErrors();
            $this->assertSame($capacity, $room->fresh()->max_people);
        }
        $this->assertSame(2, $contract->members()->count());
    }

    public function test_owner_creates_a_room_for_own_property_and_returns_to_room_management(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $otherOwner = User::factory()->create(['role' => 'owner']);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Khu tro cua toi', 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $otherProperty = Property::query()->create([
            'owner_id' => $otherOwner->id, 'name' => 'Khu tro khac', 'type' => 'rooming_house',
            'address' => '2 Duong B', 'district' => 'Quan 2', 'ward' => 'Phuong 2',
        ]);
        Room::query()->create([
            'property_id' => $otherProperty->id, 'name' => 'Phong khong duoc xem',
            'area' => 20, 'price' => 2000000, 'deposit' => 2000000, 'max_people' => 2,
        ]);

        $this->actingAs($owner)->post('/owner/rooms', [
            'property_id' => $property->id, 'name' => 'Phong moi', 'room_code' => 'P-001',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ])->assertRedirect(route('owner.rooms.index'));

        $this->assertDatabaseHas('rooms', ['property_id' => $property->id, 'name' => 'Phong moi']);
        $this->get('/owner/rooms')->assertOk()->assertSee('Phong moi')->assertDontSee('Phong khong duoc xem');
    }
}
