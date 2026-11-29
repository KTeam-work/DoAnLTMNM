<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use App\Models\ViewingAppointment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_cannot_cancel_confirmed_appointment_but_can_cancel_pending_one(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = Property::create([
            'owner_id' => $owner->id,
            'name' => 'Nhà A',
            'type' => 'rooming_house',
            'address' => 'Đường A',
            'ward' => 'P1',
            'district' => 'Q1',
            'status' => 'active',
        ]);
        $room = Room::create([
            'property_id' => $property->id,
            'name' => 'Phòng A1',
            'area' => 20,
            'price' => 1500000,
            'deposit' => 500000,
            'max_people' => 2,
            'status' => 'available',
        ]);
        $confirmed = ViewingAppointment::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '10:00',
            'phone' => '0901234567',
            'status' => 'confirmed',
        ]);

        $this->actingAs($tenant)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee('—')
            ->assertDontSee('Hủy lịch');

        $this->from(route('appointments.index'))
            ->delete(route('appointments.destroy', $confirmed->id))
            ->assertRedirect(route('appointments.index'))
            ->assertSessionHas('error', 'Chủ trọ đã xác nhận lịch này nên bạn không thể hủy.');
        $this->assertSame('confirmed', $confirmed->fresh()->status);

        $pending = ViewingAppointment::create([
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'appointment_date' => now()->addDays(2)->toDateString(),
            'appointment_time' => '11:00',
            'phone' => '0901234567',
            'status' => 'pending',
        ]);

        $this->from(route('appointments.index'))
            ->delete(route('appointments.destroy', $pending->id))
            ->assertRedirect(route('appointments.index'))
            ->assertSessionHas('success', 'Đã hủy lịch xem phòng thành công.');
        $this->assertSame('cancelled', $pending->fresh()->status);
    }
}
