<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use App\Models\UtilityReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class UtilityContractCycleTest extends TestCase
{
    use RefreshDatabase;

    private function setupContract(): array
    {
        Http::preventStrayRequests();
        Http::fake();
        config(['mail.default' => 'array', 'services.resend.key' => null]);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-27 12:00:00', 'Asia/Ho_Chi_Minh'));
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = Property::create(['owner_id' => $owner->id, 'name' => 'Nhà A', 'type' => 'rooming_house', 'address' => 'A', 'district' => 'Quận 1', 'ward' => 'P1']);
        $room = Room::create(['property_id' => $property->id, 'name' => 'A1', 'area' => 20, 'price' => 1000000, 'deposit' => 0, 'max_people' => 1]);
        $contract = Contract::create(['contract_code' => 'HD-CYCLE', 'room_id' => $room->id, 'owner_id' => $owner->id, 'tenant_id' => $tenant->id, 'start_date' => '2026-10-26', 'end_date' => '2028-12-31', 'rent' => 1000000, 'deposit' => 0, 'payment_cycle' => 'monthly', 'status' => 'active', 'initial_electricity_reading' => 100, 'initial_water_reading' => 20]);
        $contract->forceFill(['created_at' => \Carbon\Carbon::parse('2026-10-26 09:00:00', 'Asia/Ho_Chi_Minh')])->save();
        return [$owner, $room, $contract];
    }

    private function payload(Room $room, string $date, int $electric, int $water): array
    {
        return ['room_id' => $room->id, 'reading_date' => $date, 'electricity_old' => 0, 'electricity_new' => $electric, 'electricity_price' => 3500, 'water_old' => 0, 'water_new' => $water, 'water_price' => 20000];
    }

    public function test_contract_can_be_terminated_after_one_day_with_final_utilities(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $contract->forceFill(['start_date' => '2026-11-27', 'created_at' => now()])->save();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-28 12:00:00', 'Asia/Ho_Chi_Minh'));
        $payload = ['termination_type' => 'early', 'electricity_new' => 105, 'electricity_price' => 3500, 'water_new' => 21, 'water_price' => 20000];
        $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)->assertOk()->assertJsonPath('data.utility_total', 37500);
        $this->assertSame('terminated', $contract->fresh()->status);
        $this->assertSame('available', $room->fresh()->status);
        $this->assertEquals(37500, $contract->fresh()->termination->utilityInvoice->total);
        $this->assertSame('2026-11-28', $contract->fresh()->termination->return_date->format('Y-m-d'));
    }

    public function test_new_tenancy_bills_from_previous_termination_readings(): void
    {
        [$owner, $room, $oldContract] = $this->setupContract();
        $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $oldContract), [
            'termination_type' => 'early',
            'electricity_new' => 140, 'electricity_price' => 3500,
            'water_new' => 25, 'water_price' => 20000,
        ])->assertOk();

        $this->travelTo(\Carbon\Carbon::parse('2026-11-28 12:00:00', 'Asia/Ho_Chi_Minh'));
        $form = $this->get(route('owner.contracts.create', ['room_id' => $room->id]))
            ->assertOk()
            ->assertSee('Chỉ số được lấy từ lần thanh lý gần nhất của phòng.');
        $this->assertMatchesRegularExpression('/<input[^>]+id="initialElectricityReading"[^>]+value="140(?:\.00)?"[^>]+readonly/', $form->getContent());
        $this->assertMatchesRegularExpression('/<input[^>]+id="initialWaterReading"[^>]+value="25(?:\.00)?"[^>]+readonly/', $form->getContent());
        $contractData = [
            'room_id' => $room->id, 'tenant_mode' => 'walkin',
            'walkin_name' => 'Khách thuê mới', 'walkin_phone' => '0901234567', 'walkin_email' => 'khach-moi@example.com',
            'start_date' => '2026-11-28', 'end_date' => '2027-11-28', 'status' => 'active',
        ];
        $newContractId = $this->postJson(route('owner.contracts.store'), [
            ...$contractData, 'initial_electricity_reading' => '145.50', 'initial_water_reading' => '26.25',
        ])->assertCreated()
            ->assertJsonPath('data.initial_electricity_reading', '140.00')
            ->assertJsonPath('data.initial_water_reading', '25.00')
            ->json('data.id');

        $this->travelTo(\Carbon\Carbon::parse('2026-12-28 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-28', 170, 30))
            ->assertCreated()
            ->assertJsonPath('data.electricity_old', '140.00')
            ->assertJsonPath('data.water_old', '25.00');
        $this->postJson(route('owner.invoices.store'), ['month' => '2026-12'])->assertCreated();
        $invoice = Invoice::where('contract_id', $newContractId)->sole();
        $this->assertEquals(1205000, $invoice->total);
    }

    public function test_termination_evidence_is_saved_and_only_available_to_the_contract_owner(): void
    {
        [$owner, , $contract] = $this->setupContract();
        $contract->update(['deposit' => 4000000]);
        Storage::fake('local');

        $this->actingAs($owner)
            ->get(route('owner.contracts.show', $contract))
            ->assertOk()
            ->assertSee('value="4.000.000"', false)
            ->assertSee('id="damageAmountDisplay"', false);

        $this->actingAs($owner)->put(route('owner.contracts.terminate', $contract), [
            'termination_type' => 'early',
            'return_date' => '2026-11-27',
            'electricity_new' => 100,
            'electricity_price' => 3500,
            'water_new' => 20,
            'water_price' => 20000,
            'damage_amount' => 1500000,
            'damage_description' => 'Vỡ cửa kính phòng tắm',
            'evidence_files' => [
                UploadedFile::fake()->create('damage-report.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->createWithContent('damage-photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN8AAAAASUVORK5CYII=')),
            ],
        ])->assertRedirect(route('owner.contracts.show', $contract));

        $evidenceFiles = $contract->fresh()->termination->evidence_files;
        $termination = $contract->fresh()->termination;
        $damageInvoice = Invoice::query()->findOrFail($termination->damage_invoice_id);
        $this->assertSame('1500000.00', $termination->damage_amount);
        $this->assertSame('unpaid', $damageInvoice->status);
        $this->assertSame('1500000.00', $damageInvoice->total);
        $this->assertSame('Bồi thường hư hỏng: Vỡ cửa kính phòng tắm', $damageInvoice->items()->firstOrFail()->description);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $contract->tenant_id,
            'reference_type' => 'invoice',
            'reference_id' => $damageInvoice->id,
            'title' => 'Hóa đơn bồi thường hư hỏng',
        ]);
        Storage::disk('local')->assertExists($evidenceFiles[0]['path']);
        Storage::disk('local')->assertExists($evidenceFiles[1]['path']);
        $this->get(route('owner.contracts.termination-evidence', [$contract, 1]))->assertOk();
        $this->get(route('owner.contracts.termination-evidence', [$contract, 2]))
            ->assertOk()
            ->assertHeader('content-type', 'image/png');
        $this->get(route('owner.contracts.show', $contract))
            ->assertOk()
            ->assertSee('damage-report.pdf')
            ->assertSee('damage-photo.png')
            ->assertSee('Xem hóa đơn bồi thường');

        $this->actingAs(User::query()->findOrFail($contract->tenant_id))
            ->get(route('tenant.invoices.show', $damageInvoice))
            ->assertOk()
            ->assertSee('Bồi thường hư hỏng: Vỡ cửa kính phòng tắm');

        $otherOwner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $this->actingAs($otherOwner)
            ->get(route('owner.contracts.termination-evidence', [$contract, 1]))
            ->assertNotFound();
    }

    public function test_contract_cannot_be_terminated_on_the_day_it_is_created(): void
    {
        [$owner, , $contract] = $this->setupContract();
        $contract->forceFill(['created_at' => now()])->save();
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-27', 'electricity_new' => 105, 'electricity_price' => 3500, 'water_new' => 21, 'water_price' => 20000];
        $response = $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)->assertUnprocessable()->assertJsonValidationErrors('return_date');
        $this->assertStringContainsString('28/11/2026', $response->json('errors.return_date.0'));
        $this->assertSame('active', $contract->fresh()->status);
    }

    public function test_termination_explains_when_the_contract_start_date_is_in_the_future(): void
    {
        [$owner, , $contract] = $this->setupContract();
        $contract->update(['start_date' => '2026-12-27']);
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-28', 'electricity_new' => 105, 'electricity_price' => 3500, 'water_new' => 21, 'water_price' => 20000];
        $response = $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)->assertUnprocessable()->assertJsonValidationErrors('return_date');
        $this->assertStringContainsString('27/12/2026', $response->json('errors.return_date.0'));
        $this->assertSame('active', $contract->fresh()->status);
    }

    public function test_late_reading_keeps_invoice_month_and_becomes_the_next_baseline(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($owner)->get(route('owner.utilities.create', ['room_id' => $room->id]))
            ->assertOk()->assertSee('Hóa đơn tháng 11/2026')->assertSee('Chốt dự kiến 26/11/2026')
            ->assertSee('value="" data-today="2026-12-01"', false);
        $this->get(route('owner.utilities.create', ['room_id' => $room->id, 'reading_date' => '2026-12-01']))
            ->assertOk()->assertSee('Đọc công tơ ngày 01/12/2026');
        $this->getJson(route('owner.utilities.previous-reading', ['room_id' => $room->id, 'reading_date' => '2026-12-01']))
            ->assertOk()->assertJsonPath('period_start', '2026-10-26')->assertJsonPath('period_end', '2026-12-01')
            ->assertJsonPath('billing_month', '2026-11-01')->assertJsonPath('scheduled_date', '2026-11-26')
            ->assertJsonPath('electricity_old', 100);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-01', 140, 25))->assertCreated();
        $first = UtilityReading::where('room_id', $room->id)->firstOrFail();
        $this->assertSame('2026-12-01', $first->period_end->toDateString());
        $this->assertSame('2026-11-01', $first->month->toDateString());
        $this->assertEquals(100, $first->electricity_old);
        $this->postJson(route('owner.invoices.store'), ['month' => '2026-11'])->assertCreated();
        $invoice = Invoice::where('utility_reading_id', $first->id)->sole();
        $this->assertEquals($contract->id, $invoice->contract_id);
        $this->assertSame('2026-12-06', $invoice->due_date->toDateString());
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->getJson(route('owner.utilities.previous-reading', ['room_id' => $room->id, 'reading_date' => '2026-12-26']))
            ->assertOk()->assertJsonPath('period_start', '2026-12-01')->assertJsonPath('scheduled_date', '2026-12-26');
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-26', 180, 30))->assertCreated();
        $second = UtilityReading::where('room_id', $room->id)->whereDate('month', '2026-12-01')->firstOrFail();
        $this->assertSame('2026-12-01', $second->period_start->toDateString());
        $this->assertSame('2026-12-26', $second->period_end->toDateString());
        $this->assertEquals(140, $second->electricity_old);
        $this->deleteJson(route('owner.utilities.destroy', $first))->assertStatus(422);
    }

    public function test_saving_reading_returns_to_all_periods_without_hiding_other_records(): void
    {
        [$owner, $room] = $this->setupContract();
        $this->actingAs($owner)->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-24', 140, 25))->assertCreated();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 12:00:00', 'Asia/Ho_Chi_Minh'));
        $response = $this->post(route('owner.utilities.store'), $this->payload($room, '2026-12-26', 180, 30));
        $response->assertRedirect(route('owner.utilities.index', ['all' => 1]));
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('Tháng 11/2026')->assertSee('Tháng 12/2026')->assertSee('2 bản ghi');
        $this->get(route('owner.utilities.index', ['month' => '']))->assertOk()->assertSee('Tháng 11/2026')->assertSee('Tháng 12/2026');
    }

    public function test_legacy_reading_requires_confirmed_actual_date(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        UtilityReading::create(['room_id' => $room->id, 'month' => '2026-10-01', 'period_start' => '2026-09-26', 'period_end' => '2026-10-30', 'electricity_old' => 100, 'electricity_new' => 110, 'electricity_price' => 3500, 'water_old' => 20, 'water_new' => 21, 'water_price' => 20000]);
        $this->actingAs($owner)->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-24', 140, 25))->assertStatus(422);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-24', 140, 25) + ['previous_reading_date' => '2026-10-10'])->assertStatus(422);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-24', 140, 25) + ['previous_reading_date' => '2026-10-30'])->assertCreated();
        $reading = UtilityReading::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame('2026-10-30', $reading->period_start->toDateString());
        $this->assertEquals(110, $reading->electricity_old);
        $this->assertTrue($reading->reading_date_confirmed);
    }

    public function test_form_prefills_the_upcoming_due_date_from_the_contract(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $contract->update(['start_date' => '2026-12-27']);
        $this->actingAs($owner)->get(route('owner.utilities.create', ['room_id' => $room->id]))
            ->assertOk()->assertSee('Chốt dự kiến 27/01/2027')
            ->assertSee('value="2027-01-27" data-today="2026-11-27"', false)
            ->assertDontSee('Đọc công tơ ngày 27/01/2027');

        $form = $this->get(route('owner.utilities.create', [
            'room_id' => $room->id, 'reading_date' => '2027-01-26',
        ]))->assertOk()
            ->assertSee('value="2027-01-26" data-today="2026-11-27"', false)
            ->assertSee('Ngày đọc công tơ không được sau ngày hôm nay.');
        $this->assertDoesNotMatchRegularExpression('/id="input-reading-date"[^>]*\smax=/', $form->getContent());

        $this->travelTo(\Carbon\Carbon::parse('2027-01-25 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2027-01-25', 140, 25))->assertCreated();
        $this->get(route('owner.utilities.create', ['room_id' => $room->id]))
            ->assertOk()->assertSee('Chốt dự kiến 27/02/2027')
            ->assertSee('value="2027-02-27" data-today="2027-01-25"', false);
    }

    public function test_form_only_enables_meter_entry_and_saving_for_valid_dates(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $contract->update(['start_date' => '2026-11-29']);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-29 12:00:00', 'Asia/Ho_Chi_Minh'));

        $form = $this->actingAs($owner)->get(route('owner.utilities.create', [
            'room_id' => $room->id, 'reading_date' => '2026-11-28',
        ]))->assertOk()->assertSee('Ngày đọc công tơ phải sau ngày bắt đầu hợp đồng (29/11/2026).');

        $this->assertMatchesRegularExpression('/<button[^>]*id="btn-submit-reading-bottom"[^>]*\bdisabled\b/', $form->getContent());
        foreach (['electricity_new', 'water_new', 'scan-controls'] as $id) {
            $this->assertMatchesRegularExpression('/id="'.$id.'"[^>]*\bdisabled\b/', $form->getContent());
        }
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-28', 140, 25))
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->assertDatabaseCount('utility_readings', 0);

        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 12:00:00', 'Asia/Ho_Chi_Minh'));
        $earlyForm = $this->get(route('owner.utilities.create', [
            'room_id' => $room->id, 'reading_date' => '2026-12-25',
        ]))->assertOk()->assertSee('Ngày đọc công tơ không được trước 26/12/2026.');
        $this->assertMatchesRegularExpression('/id="electricity_new"[^>]*\bdisabled\b/', $earlyForm->getContent());

        foreach (['2026-12-26', '2026-12-29', '2026-12-30'] as $date) {
            $allowedForm = $this->get(route('owner.utilities.create', [
                'room_id' => $room->id, 'reading_date' => $date,
            ]))->assertOk();
            foreach (['electricity_new', 'water_new', 'scan-controls', 'btn-submit-reading-bottom'] as $id) {
                $this->assertDoesNotMatchRegularExpression('/id="'.$id.'"[^>]*\bdisabled\b/', $allowedForm->getContent());
            }
        }
    }

    public function test_reading_window_and_early_cross_month_billing(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $contract->update(['start_date' => '2026-10-02']);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-30 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($owner)->postJson(route('owner.utilities.store'), $this->payload($room, '2026-10-29', 140, 25))->assertStatus(422);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-10-30', 140, 25))->assertCreated();
        $reading = UtilityReading::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame('2026-11-01', $reading->month->toDateString());
        $this->assertSame('2026-10-30', $reading->period_end->toDateString());
        $this->postJson(route('owner.invoices.store'), ['month' => '2026-11'])->assertCreated();
        $this->assertDatabaseHas('invoices', ['contract_id' => $contract->id, 'utility_reading_id' => $reading->id]);
    }

    public function test_reading_can_be_three_days_early_or_late_but_cannot_be_in_the_future(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $this->actingAs($owner)->getJson(route('owner.utilities.previous-reading', ['room_id' => $room->id, 'reading_date' => '2026-11-22']))
            ->assertOk()->assertJsonPath('cycle_error', 'Ngày đọc công tơ không được trước 23/11/2026.');
        foreach (['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $date) {
            $this->getJson(route('owner.utilities.previous-reading', ['room_id' => $room->id, 'reading_date' => $date]))
                ->assertOk()->assertJsonPath('cycle_error', null);
        }
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-28', 140, 25))
            ->assertStatus(422)->assertJsonPath('message', 'Ngày đọc công tơ không được sau ngày hôm nay.');
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-22', 140, 25))->assertStatus(422);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-27', 140, 25))->assertCreated();
        $this->assertSame('active', $contract->fresh()->status);
    }

    public function test_missing_cycle_requires_a_prior_actual_reading_once_the_next_due_date_arrives(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $contract->update(['start_date' => '2026-10-31']);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 12:00:00', 'Asia/Ho_Chi_Minh'));
        $this->actingAs($owner)->get(route('owner.utilities.create', ['room_id' => $room->id]))
            ->assertOk()->assertSee('Kỳ tháng 11/2026 vẫn thiếu chỉ số và đã đến ngày chốt kỳ sau (31/12/2026).');
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-31', 170, 30))
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->assertDatabaseCount('utility_readings', 0);
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-30', 140, 25))->assertCreated();
        $this->postJson(route('owner.utilities.store'), $this->payload($room, '2026-12-31', 170, 30))->assertCreated();
    }

    public function test_termination_calculates_partial_utilities_from_initial_or_latest_reading(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-27', 'electricity_new' => 115, 'electricity_price' => 3500, 'water_new' => 22, 'water_price' => 20000];
        $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)
            ->assertOk()->assertJsonPath('data.utility_total', 92500);
        $this->assertEquals(100, $contract->fresh()->termination->electricity_old);
    }

    public function test_termination_uses_previous_reading_and_rejects_smaller_numbers(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $this->actingAs($owner)->postJson(route('owner.utilities.store'), $this->payload($room, '2026-11-24', 140, 25))->assertCreated();
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-27', 'electricity_new' => 139, 'electricity_price' => 3500, 'water_new' => 27, 'water_price' => 20000];
        $this->putJson(route('owner.contracts.terminate', $contract), $payload)->assertStatus(422);
        $payload['electricity_new'] = 150;
        $this->putJson(route('owner.contracts.terminate', $contract), $payload)->assertOk()->assertJsonPath('data.utility_total', 75000);
        $this->assertEquals(140, $contract->fresh()->termination->electricity_old);
    }

    public function test_termination_invoice_can_be_paid_using_existing_qr_flow(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $tenant = $contract->tenant;
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-27', 'electricity_new' => 115, 'electricity_price' => 3500, 'water_new' => 22, 'water_price' => 20000];
        $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)->assertOk();
        $invoice = $contract->fresh()->termination->utilityInvoice;
        $this->assertEquals(92500, $invoice->total);
        $this->assertSame('unpaid', $invoice->status);
        $this->assertSame(2, $invoice->items()->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'reference_type' => 'invoice', 'reference_id' => $invoice->id]);
        $this->actingAs($tenant)->get(route('tenant.invoices.show', $invoice))->assertOk();
        $qr = $this->postJson(route('tenant.invoices.pay_qr', $invoice))->assertOk()->assertJsonPath('data.amount', 92500)->json('data');
        $this->assertStringContainsString('amount=92500', $qr['qr_url']);
        $this->postJson(route('tenant.invoices.pay_qr', $invoice))->assertOk()->assertJsonPath('data.payment_id', $qr['payment_id']);
        $this->actingAs($tenant)->postJson(route('tenant.invoices.simulate_sepay', $invoice))->assertOk();
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->actingAs($owner);
        $this->putJson(route('owner.contracts.terminate', $contract), $payload)->assertStatus(422);
        $this->assertSame(1, Invoice::where('contract_id', $contract->id)->count());
    }

    public function test_zero_termination_utilities_do_not_create_invoice(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $payload = ['termination_type' => 'early', 'return_date' => '2026-11-27', 'electricity_new' => 100, 'electricity_price' => 3500, 'water_new' => 20, 'water_price' => 20000];
        $this->actingAs($owner)->putJson(route('owner.contracts.terminate', $contract), $payload)->assertOk();
        $this->assertNull($contract->fresh()->termination->utility_invoice_id);
        $this->assertSame(0, Invoice::where('contract_id', $contract->id)->count());
    }

    public function test_roommate_identity_and_phone_must_be_unique_within_contract(): void
    {
        [$owner, $room, $contract] = $this->setupContract();
        $room->update(['max_people' => 5]);
        $contract->tenant->update(['identity_card' => '012345678901', 'phone' => '0912345678']);
        $url = route('owner.contracts.members', $contract);
        $member = ['name' => 'Người ở cùng', 'identity_card' => '123456789012', 'phone' => '0987654321', 'relationship' => 'Bạn'];
        $this->actingAs($owner)->postJson($url, $member + ['action' => 'add'])->assertCreated();
        $this->postJson($url, array_replace($member, ['phone' => '0900000001']))->assertUnprocessable()->assertJsonValidationErrors('identity_card');
        $this->postJson($url, array_replace($member, ['identity_card' => '123456789013']))->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson($url, array_replace($member, ['identity_card' => '012345678901', 'phone' => '0900000001']))->assertUnprocessable()->assertJsonValidationErrors('identity_card');
        $this->postJson($url, array_replace($member, ['identity_card' => '123456789013', 'phone' => '0912345678']))->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson($url, [
            'name' => 'Người thứ ba',
            'identity_card' => '123456789014',
            'phone' => '0987654322',
            'relationship' => 'Anh/Chị/Em',
        ])->assertCreated();
        $this->assertSame(2, $contract->members()->count());
    }
}
