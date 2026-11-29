<?php

namespace Tests\Feature;

use App\Models\{Property, Room, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalkinIdentityValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_walkin_identity_is_required_and_accepts_only_twelve_digits(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = Property::create(['owner_id' => $owner->id, 'name' => 'Nhà trọ', 'type' => 'rooming_house', 'address' => 'Đường A', 'district' => 'Q1', 'ward' => 'P1', 'status' => 'active']);
        $room = Room::create(['property_id' => $property->id, 'name' => 'Phòng 1', 'area' => 20, 'price' => 1000000, 'deposit' => 1000000, 'max_people' => 2, 'status' => 'available']);
        $base = ['tenant_mode' => 'walkin', 'room_id' => $room->id, 'start_date' => now()->toDateString(), 'end_date' => now()->addYear()->toDateString(), 'walkin_name' => 'Nguyễn Văn A', 'walkin_phone' => '0901234567', 'walkin_email' => 'tenant@example.com'];
        foreach (['', '12345678', '012345678', '1234567890', '-123456789', '12345678a', '1234567890123'] as $invalid) {
            $this->actingAs($owner)->post(route('owner.contracts.store'), $base + ['walkin_identity_card' => $invalid])->assertSessionHasErrors('walkin_identity_card');
        }
        foreach (['012345678901', '123456789012'] as $valid) {
            // Missing handover readings deliberately stop creation after identity validation.
            $this->actingAs($owner)->post(route('owner.contracts.store'), $base + ['walkin_identity_card' => $valid])->assertSessionDoesntHaveErrors('walkin_identity_card')->assertSessionHasErrors('initial_electricity_reading');
        }
    }
}
