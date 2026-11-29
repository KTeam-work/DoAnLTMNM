<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalPost;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_room_can_have_only_one_upcoming_booking_per_tenant(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(9));
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $room = $this->publishedRoom();
        $booking = $this->booking($room);

        $this->actingAs($tenant)->post(route('appointments.store'), $booking)
            ->assertRedirect(route('appointments.index'))->assertSessionHas('success');
        $appointment = $tenant->viewingAppointments()->sole();

        foreach (['pending', 'confirmed', 'rescheduled'] as $status) {
            $appointment->update(['status' => $status]);

            $this->post(route('appointments.store'), [...$booking, 'appointment_time' => '13:00'])
                ->assertRedirect(route('appointments.index'));
            $this->get(route('appointments.index'))->assertSee('Bạn đã có lịch xem phòng này.');
        }

        $this->assertDatabaseCount('viewing_appointments', 1);
        $this->assertDatabaseCount('notifications', 2);

        $this->post(route('appointments.store'), $this->booking($this->publishedRoom()))
            ->assertRedirect(route('appointments.index'))->assertSessionHas('success');
        $otherTenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->actingAs($otherTenant)->post(route('appointments.store'), $booking)
            ->assertRedirect(route('appointments.index'))->assertSessionHas('success');

        $this->travel(4)->hours();
        $this->actingAs($tenant)->post(route('appointments.store'), $booking)
            ->assertSessionHasErrors('appointment_time');
        $this->post(route('appointments.store'), [...$booking, 'appointment_time' => '14:00'])
            ->assertRedirect(route('appointments.index'))->assertSessionHas('success');
    }

    public function test_cancelled_bookings_count_towards_the_short_term_limit(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(9));
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $booking = $this->booking($this->publishedRoom());

        $this->actingAs($tenant);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('appointments.store'), $booking)
                ->assertRedirect(route('appointments.index'))->assertSessionHas('success');
            $appointment = $tenant->viewingAppointments()->where('status', 'pending')->sole();
            $this->from(route('appointments.index'))->delete(route('appointments.destroy', $appointment))
                ->assertRedirect(route('appointments.index'));
        }

        $this->from(route('appointments.create'))->post(route('appointments.store'), $booking)
            ->assertRedirect(route('appointments.create'))->assertSessionHasErrors('room_id');
        $this->assertDatabaseCount('viewing_appointments', 5);

        $this->travel(10)->minutes();
        $this->post(route('appointments.store'), $booking)
            ->assertRedirect(route('appointments.index'))->assertSessionHas('success');
        $this->assertDatabaseCount('viewing_appointments', 6);
    }

    private function publishedRoom(): Room
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = Property::create(['owner_id' => $owner->id, 'name' => 'Nhà A', 'type' => 'rooming_house', 'address' => 'Đường A', 'ward' => 'P1', 'district' => 'Q1', 'status' => 'active']);
        $room = Room::create(['property_id' => $property->id, 'name' => 'Phòng A1', 'area' => 20, 'price' => 1000000, 'deposit' => 500000, 'max_people' => 2, 'status' => 'available']);
        RentalPost::create(['room_id' => $room->id, 'title' => 'Phòng A1', 'description' => 'Mô tả', 'status' => 'published']);

        return $room;
    }

    private function booking(Room $room): array
    {
        return [
            'room_id' => $room->id,
            'appointment_date' => now()->toDateString(),
            'appointment_time' => '12:00',
            'phone' => '0901234567',
        ];
    }
}
