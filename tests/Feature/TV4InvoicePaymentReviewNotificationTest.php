<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use App\Models\UtilityReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TV4InvoicePaymentReviewNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sepay_webhook_processes_cash_fee_securely_and_idempotently(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create(['invoice_code' => 'INV-FEE-WEBHOOK', 'contract_id' => $contract->id, 'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01', 'due_date' => '2026-09-05', 'subtotal' => 4000000, 'total' => 4000000, 'status' => 'paid']);
        $payment = \App\Models\Payment::create(['payment_code' => 'PAY-FEE-WEBHOOK', 'invoice_id' => $invoice->id, 'payer_id' => $tenant->id, 'amount' => 4000000, 'method' => 'cash', 'status' => 'success', 'paid_at' => now()]);
        $payload = ['id' => 'SEPAY-FEE-001', 'content' => 'FEE'.$payment->id, 'accountNumber' => '123456', 'transferType' => 'in', 'transferAmount' => 200000];
        config(['services.sepay.webhook_token' => null, 'services.sepay.bank_account' => '123456']);
        config(['services.sepay.webhook_token' => 'test-key']);
        $this->postJson('/api/sepay/webhook', $payload)->assertUnauthorized();
        $headers = ['Authorization' => 'Apikey test-key'];
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', array_merge($payload, ['accountNumber' => '999']))->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', array_merge($payload, ['transferAmount' => 199999]))->assertUnprocessable();
        $this->assertSame('pending', $payment->fresh()->fee_payment_status);
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', $payload)->assertOk();
        $this->assertSame('paid', $payment->fresh()->fee_payment_status);
        $this->assertSame('sepay', $payment->fresh()->fee_payment_source);
        $this->assertSame('SEPAY-FEE-001', $payment->fresh()->fee_transaction_code);
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', $payload)->assertOk();
        $this->assertDatabaseCount('sepay_receipts', 1);
        $this->assertSame(1, \App\Models\Notification::where('user_id', $owner->id)->where('title', 'Đã nộp phí nền tảng')->count());
        $qrPayment = \App\Models\Payment::create(['payment_code' => 'TROOITEST123', 'invoice_id' => $invoice->id, 'payer_id' => $tenant->id, 'amount' => 200000, 'method' => 'qr', 'status' => 'pending']);
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', array_merge($payload, ['content' => $qrPayment->payment_code]))->assertOk();
        $this->assertSame('pending', $qrPayment->fresh()->status);
        $this->withHeaders($headers)->postJson('/api/sepay/webhook', array_merge($payload, ['id' => 'SEPAY-FEE-002']))->assertStatus(409);
        $this->actingAs($other)->getJson(route('owner.platform-fees.status', $payment))->assertNotFound();
        $this->actingAs($owner)->getJson(route('owner.platform-fees.status', $payment))->assertOk()->assertJsonPath('status', 'paid');
    }

    public function test_local_sepay_test_webhook_records_cash_fee_without_token(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create(['invoice_code' => 'INV-LOCAL-FEE', 'contract_id' => $contract->id, 'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01', 'due_date' => '2026-09-05', 'subtotal' => 250000, 'total' => 250000, 'status' => 'paid']);
        $payment = Payment::create(['payment_code' => 'PAY-LOCAL-FEE', 'invoice_id' => $invoice->id, 'payer_id' => $tenant->id, 'amount' => 250000, 'method' => 'cash', 'status' => 'success', 'paid_at' => now()]);
        config(['services.sepay.webhook_token' => null, 'services.sepay.bank_account' => '123456']);
        $payload = ['id' => 'LOCAL-FEE-001', 'content' => 'FEE'.$payment->id, 'accountNumber' => '123456', 'transferType' => 'in', 'transferAmount' => 12500];

        $this->postJson('/api/sepay/webhook', array_merge($payload, ['accountNumber' => 'wrong']))->assertUnprocessable();
        $this->postJson('/api/sepay/webhook', $payload)->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame('paid', $payment->fresh()->fee_payment_status);
        $this->assertSame('demo', $payment->fresh()->fee_payment_source);
        $this->postJson('/api/sepay/webhook', $payload)->assertOk();
        $this->assertDatabaseCount('sepay_receipts', 1);
    }

    public function test_qr_payment_counts_fee_only_after_success_and_direct_transfer_is_rejected(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create(['invoice_code' => 'INV-QR-FEE', 'contract_id' => $contract->id, 'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01', 'due_date' => '2026-09-05', 'subtotal' => 4000000, 'total' => 4000000, 'status' => 'unpaid']);
        $this->actingAs($tenant)->postJson(route('tenant.payment.store'), ['invoice_id' => $invoice->id, 'method' => 'bank_transfer'])->assertUnprocessable();
        $this->postJson(route('tenant.invoices.pay_qr', $invoice))->assertOk();
        $payment = $invoice->payments()->firstOrFail();
        $this->assertNull($payment->fee_payment_status);
        $this->actingAs($owner)->putJson(route('owner.payments.confirm', $payment))->assertUnprocessable();
        $this->actingAs($tenant)->postJson(route('tenant.invoices.simulate_sepay', $invoice))->assertOk();
        $this->assertSame('paid', $payment->fresh()->fee_payment_status);
        $this->assertSame('200000.00', $payment->fresh()->platform_fee);
        $this->actingAs($admin)->get(route('admin.statistics'))->assertOk()->assertSee('Phí đã nhận: <strong>200,000 đ', false);
    }

    public function test_successful_payment_records_five_percent_split_once(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create(['invoice_code' => 'INV-SPLIT', 'contract_id' => $contract->id, 'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01', 'due_date' => '2026-09-05', 'subtotal' => 4000000, 'total' => 4000000, 'status' => 'unpaid']);
        $payment = \App\Models\Payment::create(['payment_code' => 'PAY-SPLIT', 'invoice_id' => $invoice->id, 'payer_id' => $tenant->id, 'amount' => 4000000, 'method' => 'cash', 'status' => 'pending']);
        $this->assertNull($payment->platform_fee);
        $this->actingAs($owner)->put("/owner/payments/{$payment->id}/confirm")->assertRedirect();
        $payment->refresh();
        $this->assertSame('200000.00', $payment->platform_fee);
        $this->assertSame('3800000.00', $payment->owner_amount);
        $this->assertSame('pending', $payment->fee_payment_status);
        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id, 'reference_type' => 'platform_fee', 'reference_id' => $payment->id, 'title' => 'Phí nền tảng cần nộp']);
        $this->get(route('owner.notifications.index'))->assertOk()->assertSee('Phí nền tảng cần nộp')->assertSee(route('owner.platform-fees.index'), false);
        $this->put("/owner/payments/{$payment->id}/confirm")->assertSessionHasErrors('payment');
        $this->assertSame('200000.00', $payment->fresh()->platform_fee);
        $this->get(route('owner.invoices.show', $invoice))->assertOk()->assertDontSee('Chờ chuyển');
        $this->get(route('owner.platform-fees.index'))->assertOk()->assertSee('200.000')->assertSee('Cần nộp');
        $other = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $this->actingAs($other)->post(route('owner.platform-fees.simulate', $payment))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.statistics'))->assertOk()->assertSee('Phí đã nhận: <strong>0 đ', false)->assertSee('200,000')->assertSee('Chờ chủ trọ nộp');
        $this->actingAs($owner)->post(route('owner.platform-fees.simulate', $payment), ['amount' => 1])->assertRedirect();
        $this->assertSame('paid', $payment->fresh()->fee_payment_status);
        $this->post(route('owner.platform-fees.simulate', $payment))->assertRedirect();
        $this->assertSame(1, \App\Models\Notification::where('user_id', $owner->id)->where('reference_type', 'platform_fee')->where('title', 'Đã nộp phí nền tảng')->count());
        $this->actingAs($admin)->get(route('admin.statistics'))->assertOk()->assertSee('Phí đã nhận: <strong>200,000 đ', false)->assertSee('PAY-SPLIT')->assertSee('Đã ghi nhận');
    }

    public function test_owner_receives_fee_notification_when_recording_cash_directly(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create(['invoice_code' => 'INV-CASH-NOTICE', 'contract_id' => $contract->id, 'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01', 'due_date' => '2026-09-05', 'subtotal' => 4000000, 'total' => 4000000, 'status' => 'unpaid']);
        $this->actingAs($owner)->post(route('owner.invoices.record-cash', $invoice))->assertRedirect();
        $payment = $invoice->payments()->firstOrFail();
        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id, 'reference_type' => 'platform_fee', 'reference_id' => $payment->id, 'title' => 'Phí nền tảng cần nộp']);
        $this->post(route('owner.invoices.record-cash', $invoice))->assertRedirect();
        $this->assertSame(1, \App\Models\Notification::where('user_id', $owner->id)->where('reference_type', 'platform_fee')->count());
    }

    private function makeOwner(string $suffix = 'A'): array
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = Property::query()->create([
            'owner_id' => $owner->id, 'name' => 'Nha tro ' . $suffix, 'type' => 'rooming_house',
            'address' => '1 Duong A', 'district' => 'Quan 1', 'ward' => 'Phuong 1',
        ]);
        $room = Room::query()->create([
            'property_id' => $property->id, 'name' => 'Phong 101',
            'area' => 25, 'price' => 3000000, 'deposit' => 3000000, 'max_people' => 2,
        ]);

        return [$owner, $property, $room];
    }

    private function makeContract(User $owner, User $tenant, Room $room): Contract
    {
        return Contract::query()->create([
            'contract_code' => 'HD-' . $room->id . '-' . $tenant->id,
            'room_id' => $room->id, 'owner_id' => $owner->id, 'tenant_id' => $tenant->id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'rent' => 3000000, 'deposit' => 3000000, 'payment_cycle' => 'monthly',
            'status' => 'active', 'signed_at' => now(),
            'initial_electricity_reading' => 0, 'initial_water_reading' => 0,
        ]);
    }

    private function makeReading(Room $room, string $month = '2026-09-01'): UtilityReading
    {
        return UtilityReading::query()->create([
            'room_id' => $room->id, 'month' => $month,
            'electricity_old' => 10, 'electricity_new' => 60, 'electricity_price' => 3500,
            'water_old' => 2, 'water_new' => 7, 'water_price' => 15000,
        ]);
    }

    public function test_owner_generates_invoice_and_no_duplicates(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $this->makeReading($room);
        $service = $owner->services()->create(['name' => 'Internet', 'unit' => 'tháng', 'price' => 100000, 'status' => 'active']);
        $contract->services()->attach($service->id, [
            'quantity' => 1,
            'unit_price' => 100000,
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        // Tạo hóa đơn tháng: 3000000 + 50*3500 + 5*15000 + 100000 = 3350000.
        $this->postJson('/owner/invoices', ['month' => '2026-09-01'])
            ->assertCreated()
            ->assertJsonPath('data.0.total', '3350000.00');
        $invoice = Invoice::query()->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(4, $invoice->items()->count());
        $this->assertNotNull($invoice->utility_reading_id);

        // Tạo lại cùng kỳ -> báo không tạo được (không trùng).
        $this->postJson('/owner/invoices', ['month' => '2026-09-01'])->assertStatus(422);
        $this->assertEquals(1, Invoice::query()->count());

        // Tenant nhận thông báo hóa đơn mới.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $tenant->id, 'type' => 'invoice', 'reference_id' => $invoice->id,
        ]);
    }

    public function test_new_monthly_invoice_is_due_five_days_after_issue(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-09-30 23:30:00', 'Asia/Ho_Chi_Minh'));
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->makeContract($owner, $tenant, $room);
        $this->makeReading($room);

        $this->actingAs($owner)->postJson('/owner/invoices', [
            'month' => '2026-09-01', 'due_date' => '2099-01-01',
        ])->assertCreated();

        $invoice = Invoice::query()->firstOrFail();
        $this->assertSame('2026-09-30', $invoice->issue_date->format('Y-m-d'));
        $this->assertSame('2026-10-05', $invoice->due_date->format('Y-m-d'));
        $this->travelBack();
    }

    public function test_tenant_payment_flow_and_owner_confirm(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $reading = $this->makeReading($room);
        $this->actingAs($owner);
        $invoiceId = $this->postJson('/owner/invoices', ['month' => '2026-09-01'])->json('data.0.id');

        // Tenant khác không thanh toán hộ được.
        $other = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->actingAs($other)->post('/tenant/payment', [
            'invoice_id' => $invoiceId, 'method' => 'cash',
        ])->assertSessionHasErrors('invoice_id');

        // Tenant tạo thanh toán: số tiền lấy từ hóa đơn.
        $this->actingAs($tenant)->post('/tenant/payment', [
            'invoice_id' => $invoiceId, 'method' => 'cash',
            'amount' => 1, // số tiền fake từ form phải bị bỏ qua
        ])->assertRedirect(route('tenant.invoices.show', $invoiceId));
        $payment = \App\Models\Payment::query()->first();
        $this->assertEquals((float) Invoice::find($invoiceId)->total, (float) $payment->amount);
        $this->assertEquals('pending', $payment->status);

        // Không tạo trùng khi đã có pending.
        $this->actingAs($tenant)->post('/tenant/payment', [
            'invoice_id' => $invoiceId, 'method' => 'cash',
        ])->assertSessionHasErrors('invoice_id');

        // Owner xác nhận -> paid + thông báo tenant.
        $this->actingAs($owner)->put("/owner/payments/{$payment->id}/confirm")
            ->assertRedirect();
        $this->assertEquals('paid', Invoice::find($invoiceId)->status);
        $this->assertEquals('success', $payment->fresh()->status);
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'payment']);

        // Xác nhận lại -> lỗi, không đổi trạng thái.
        $this->actingAs($owner)->put("/owner/payments/{$payment->id}/confirm")
            ->assertSessionHasErrors('payment');

        // Hóa đơn đã paid không thanh toán tiếp được.
        $this->actingAs($tenant)->post('/tenant/payment', [
            'invoice_id' => $invoiceId, 'method' => 'cash',
        ])->assertSessionHasErrors('invoice_id');
    }

    public function test_invoice_page_distinguishes_pending_qr_from_cash(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create([
            'invoice_code' => 'INV-QR-TEST', 'contract_id' => $contract->id,
            'billing_month' => '2026-09-01', 'issue_date' => '2026-09-01',
            'due_date' => '2026-09-30', 'subtotal' => 3000000, 'discount' => 0,
            'total' => 3000000, 'status' => 'unpaid',
        ]);

        $this->actingAs($tenant)->postJson("/tenant/invoices/{$invoice->id}/pay-qr")->assertOk();
        $payment = $invoice->payments()->firstOrFail();
        $this->assertSame('qr', $payment->method);
        $this->get(route('tenant.invoices.show', $invoice->id))
            ->assertOk()->assertSee('Giao dịch QR đang chờ thanh toán')
            ->assertSee('Mở lại mã QR')->assertDontSee('Đã gửi báo nộp tiền mặt');

        $payment->update(['method' => 'cash']);
        $this->get(route('tenant.invoices.show', $invoice->id))
            ->assertOk()->assertSee('Đã gửi báo nộp tiền mặt')
            ->assertDontSee('Giao dịch QR đang chờ thanh toán');

        $invoice->update(['status' => 'paid']);
        $this->get(route('tenant.invoices.show', $invoice->id))
            ->assertOk()->assertSee('Hóa đơn đã được thanh toán thành công')
            ->assertDontSee('Đã gửi báo nộp tiền mặt');
    }

    public function test_pending_payment_locks_due_date_changes_and_invoice_cancellation(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $invoice = Invoice::create([
            'invoice_code' => 'INV-PENDING-LOCK',
            'contract_id' => $contract->id,
            'billing_month' => '2026-09-01',
            'issue_date' => '2026-09-01',
            'due_date' => '2026-09-05',
            'subtotal' => 3000000,
            'discount' => 0,
            'total' => 3000000,
            'status' => 'pending',
        ]);
        $payment = Payment::create([
            'payment_code' => 'PAY-PENDING-LOCK',
            'invoice_id' => $invoice->id,
            'payer_id' => $tenant->id,
            'amount' => 3000000,
            'method' => 'cash',
            'status' => 'pending',
        ]);

        $this->actingAs($owner)
            ->get(route('owner.invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Xác nhận đã nhận tiền')
            ->assertDontSee('Đổi hạn thanh toán')
            ->assertDontSee('Hủy hóa đơn')
            ->assertDontSee('Thu tiền mặt (3,000,000 đ)');

        $this->put(route('owner.invoices.update-due-date', $invoice), ['due_date' => '2026-09-20'])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->delete(route('owner.invoices.destroy', $invoice))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('2026-09-05', $invoice->fresh()->due_date->toDateString());
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_payment_callback_idempotent(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->makeContract($owner, $tenant, $room);
        $this->makeReading($room);
        $this->actingAs($owner);
        $invoiceId = $this->postJson('/owner/invoices', ['month' => '2026-09-01'])->json('data.0.id');
        $total = (float) Invoice::find($invoiceId)->total;
        $payment = \App\Models\Payment::create(['payment_code' => 'PAY-LEGACY', 'invoice_id' => $invoiceId, 'payer_id' => $tenant->id, 'amount' => $total, 'method' => 'online', 'status' => 'pending']);

        // Callback thành công lần 1 -> paid.
        $this->postJson('/tenant/payment/callback', [
            'payment_code' => $payment->payment_code, 'status' => 'success', 'amount' => $total,
        ])->assertOk();
        $this->assertEquals('paid', Invoice::find($invoiceId)->status);

        // Callback trùng -> không ghi 2 lần, vẫn 200.
        $this->postJson('/tenant/payment/callback', [
            'payment_code' => $payment->payment_code, 'status' => 'success', 'amount' => $total,
        ])->assertOk()->assertJsonPath('message', 'Already processed.');
        $this->assertEquals(1, \App\Models\Payment::query()->count());

        // Sai số tiền -> 422, không đổi trạng thái paid.
        $this->postJson('/tenant/payment/callback', [
            'payment_code' => $payment->payment_code, 'status' => 'failed', 'amount' => $total + 1,
        ])->assertStatus(422);
        $this->assertEquals('paid', Invoice::find($invoiceId)->status);
    }

    public function test_tenant_reviews_and_owner_manages(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->makeContract($owner, $tenant, $room);
        $otherRoom = Room::query()->create([
            'property_id' => $room->property_id, 'name' => 'Phong 102',
            'area' => 20, 'price' => 2000000, 'deposit' => 2000000, 'max_people' => 2,
        ]);

        // Không đánh giá phòng chưa thuê.
        $this->actingAs($tenant)->post('/tenant/reviews/store', [
            'room_id' => $otherRoom->id, 'rating' => 5,
        ])->assertSessionHasErrors('room_id');

        // Đánh giá hợp lệ -> lưu DB.
        $this->actingAs($tenant)->post('/tenant/reviews/store', [
            'room_id' => $room->id, 'rating' => 5, 'comment' => 'Rất tốt',
        ])->assertRedirect(route('tenant.reviews.index'));
        $this->assertDatabaseHas('reviews', ['room_id' => $room->id, 'tenant_id' => $tenant->id, 'rating' => 5]);

        // Gửi lại -> cập nhật (không trùng).
        $this->actingAs($tenant)->post('/tenant/reviews/store', [
            'room_id' => $room->id, 'rating' => 4, 'comment' => 'Tạm ổn',
        ])->assertRedirect(route('tenant.reviews.index'));
        $this->assertEquals(1, \App\Models\Review::query()->count());
        $this->assertEquals(4, \App\Models\Review::query()->value('rating'));

        // Rating vượt 1-5 -> lỗi.
        $this->actingAs($tenant)->post('/tenant/reviews/store', [
            'room_id' => $room->id, 'rating' => 9,
        ])->assertSessionHasErrors('rating');

        // Owner xem thống kê + ẩn/hiện.
        $this->actingAs($owner)->get('/owner/reviews')->assertSuccessful()->assertSee('1 lượt đánh giá');
        $reviewId = \App\Models\Review::query()->value('id');
        $this->actingAs($owner)->put("/owner/reviews/{$reviewId}/visibility")->assertRedirect();
        $this->assertEquals('hidden', \App\Models\Review::find($reviewId)->status);

        // Owner khác không thấy review này.
        [$ownerB] = $this->makeOwner('B');
        $this->actingAs($ownerB)->getJson('/owner/reviews')->assertJsonCount(0, 'data.data');
    }

    public function test_owner_maintenance_status_flow_and_notifications(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);

        $this->actingAs($tenant)->post('/tenant/maintenance/store', [
            'contract_id' => $contract->id, 'title' => 'Hỏng đèn', 'description' => 'Đèn không sáng', 'priority' => 'low',
        ]);
        $ticket = \App\Models\MaintenanceRequest::query()->first();

        // Owner thấy ticket của mình.
        $this->actingAs($owner)->get('/owner/maintenance')->assertSuccessful()->assertSee('Hỏng đèn');
        $this->actingAs($owner)->get("/owner/maintenance/{$ticket->id}")->assertSuccessful();

        // Sai luồng pending -> completed thẳng -> 422.
        $this->actingAs($owner)->put("/owner/maintenance/{$ticket->id}/status", [
            'status' => 'completed',
        ])->assertSessionHasErrors('status');

        // Đúng luồng + ghi chú + thông báo tenant.
        $this->actingAs($owner)->put("/owner/maintenance/{$ticket->id}/status", [
            'status' => 'processing', 'owner_note' => 'Thợ qua chiều nay',
        ])->assertRedirect();
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'maintenance']);
        $this->actingAs($owner)->put("/owner/maintenance/{$ticket->id}/status", [
            'status' => 'completed',
        ])->assertRedirect();
        $ticket->refresh();
        $this->assertEquals('completed', $ticket->status);
        $this->assertNotNull($ticket->completed_at);

        // Owner khác không thấy/không sửa được.
        [$ownerB] = $this->makeOwner('B');
        $this->actingAs($ownerB)->get("/owner/maintenance/{$ticket->id}")->assertNotFound();
        $this->actingAs($ownerB)->put("/owner/maintenance/{$ticket->id}/status", [
            'status' => 'rejected',
        ])->assertNotFound();
    }

    public function test_owner_rejection_requires_reason_and_shows_it_to_tenant(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $ticket = \App\Models\MaintenanceRequest::query()->create([
            'contract_id' => $contract->id,
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'title' => 'Vòi nước hỏng',
            'description' => 'Vòi bị rò nước',
            'priority' => 'medium',
            'status' => 'pending',
        ]);

        $this->actingAs($owner)
            ->get(route('owner.maintenance.index'))
            ->assertOk()
            ->assertSee('rejectRepairReason')
            ->assertSee('Lý do từ chối');

        $this->put(route('owner.maintenance.status', $ticket->id), [
            'status' => 'rejected',
        ])->assertSessionHasErrors('owner_note');
        $this->assertSame('pending', $ticket->fresh()->status);

        $reason = 'Sự cố này không thuộc hạng mục sửa chữa của chủ trọ.';
        $this->put(route('owner.maintenance.status', $ticket->id), [
            'status' => 'rejected',
            'owner_note' => $reason,
        ])->assertRedirect();

        $this->assertDatabaseHas('maintenance_requests', [
            'id' => $ticket->id,
            'status' => 'rejected',
            'owner_note' => $reason,
        ]);
        $notification = \App\Models\Notification::query()
            ->where('user_id', $tenant->id)
            ->where('reference_id', $ticket->id)
            ->firstOrFail();
        $this->assertStringContainsString($reason, $notification->message);

        $this->actingAs($tenant)
            ->get(route('tenant.maintenance.show', $ticket->id))
            ->assertOk()
            ->assertSee('Lý do từ chối')
            ->assertSee($reason);
    }

    public function test_owner_maintenance_notification_links_to_owner_detail(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);
        $ticket = \App\Models\MaintenanceRequest::query()->create([
            'contract_id' => $contract->id,
            'room_id' => $room->id,
            'tenant_id' => $tenant->id,
            'title' => 'Điều hòa hư',
            'description' => 'Không làm mát',
            'priority' => 'high',
            'status' => 'pending',
        ]);
        \App\Models\Notification::notify(
            $owner->id,
            'Yêu cầu sửa chữa mới',
            'Khách thuê vừa báo cáo sự cố.',
            'maintenance',
            'maintenance',
            $ticket->id
        );

        $this->actingAs($owner)
            ->get(route('owner.notifications.index'))
            ->assertOk()
            ->assertSee(route('owner.maintenance.show', $ticket->id), false)
            ->assertDontSee(route('tenant.maintenance.show', $ticket->id), false);

        $this->get(route('owner.maintenance.show', $ticket->id))
            ->assertOk()
            ->assertSee('Điều hòa hư');
    }

    public function test_owner_can_start_a_tenant_maintenance_request(): void
    {
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $contract = $this->makeContract($owner, $tenant, $room);

        $this->actingAs($tenant)->post('/tenant/maintenance/store', [
            'contract_id' => $contract->id, 'title' => 'Hỏng đèn',
            'description' => 'Đèn không sáng', 'priority' => 'low',
        ])->assertRedirect();
        $ticket = \App\Models\MaintenanceRequest::query()->firstOrFail();

        $this->actingAs($owner)->get('/owner/maintenance')->assertOk()->assertSee('btn-start-repair');
        $this->put(route('owner.maintenance.status', $ticket->id), ['status' => 'processing'])->assertRedirect();
        $this->assertSame('processing', $ticket->fresh()->status);
        $this->assertDatabaseHas('notifications', ['user_id' => $tenant->id, 'type' => 'maintenance']);
    }

    public function test_tenant_notifications_read_flow(): void
    {
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        \App\Models\Notification::notify($tenant->id, 'Test 1', 'Nội dung 1', 'invoice', 'invoice', 999);
        \App\Models\Notification::notify($tenant->id, 'Test 2', 'Nội dung 2', 'general');

        $this->actingAs($tenant)->get('/tenant/notifications')->assertSuccessful()->assertSee('Test 1');
        // Tham chiếu đã xóa (id 999) không gây lỗi.
        $this->actingAs($tenant)->get('/tenant/notifications')->assertSuccessful();

        $first = \App\Models\Notification::query()->where('user_id', $tenant->id)->orderBy('id')->first();
        // Đánh dấu từng cái -> redirect về target hoặc back.
        $this->actingAs($tenant)->put("/tenant/notifications/{$first->id}/read")->assertRedirect();
        $this->assertNotNull($first->fresh()->read_at);

        // Tenant khác không đánh dấu hộ được.
        $other = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $second = \App\Models\Notification::query()->where('user_id', $tenant->id)->orderByDesc('id')->first();
        $this->actingAs($other)->put("/tenant/notifications/{$second->id}/read")->assertNotFound();

        // Đánh dấu tất cả.
        $this->actingAs($tenant)->post('/tenant/notifications/mark-read')->assertRedirect();
        $this->assertEquals(0, \App\Models\Notification::query()->where('user_id', $tenant->id)->whereNull('read_at')->count());
    }

    public function test_tenant_invoice_scoping_and_views(): void
    {
        config()->set('app.demo_guest', true);
        [$owner, , $room] = $this->makeOwner();
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $this->makeContract($owner, $tenant, $room);
        $this->makeReading($room);
        $this->actingAs($owner);
        $invoiceId = $this->postJson('/owner/invoices', ['month' => '2026-09-01'])->json('data.0.id');

        $this->actingAs($tenant)->get('/tenant/invoices/index')->assertSuccessful()->assertSee('INV-');
        $this->actingAs($tenant)->get("/tenant/invoices/{$invoiceId}")->assertSuccessful()->assertSee('3,250,000');
        $this->actingAs($other)->get("/tenant/invoices/{$invoiceId}")->assertNotFound();
        $this->actingAs($other)->getJson("/tenant/invoices/{$invoiceId}")->assertNotFound();
    }
}

