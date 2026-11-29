<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    

    // webhook nhận thông báo biến động số dư từ SePay.
    // xác minh giao dịch, kiểm tra số tiền và cập nhật trạng thái hóa đơn.

    public function webhook(Request $request)
    {
        Log::info('SePay Webhook Received:', $request->all());

        //xác thực Webhook 
        $configuredToken = config('services.sepay.webhook_token');
        if (!empty($configuredToken)) {
            $authHeader = $request->header('Authorization', '');
            $apiKeyHeader = $request->header('x-api-key', '');

            $providedToken = null;
            if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', $authHeader, $matches)) {
                $providedToken = trim($matches[1]);
            } elseif (!empty($apiKeyHeader)) {
                $providedToken = trim($apiKeyHeader);
            }

            if (!$providedToken || !hash_equals(trim($configuredToken), trim($providedToken))) {
                Log::warning('SePay Webhook: Unauthorized attempt - Token mismatch', [
                    'ip' => $request->ip(),
                    'provided_token_length' => strlen((string)$providedToken),
                    'configured_token_length' => strlen(trim($configuredToken)),
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized: Token mismatch'
                ], 401);
            }
        } elseif (app()->isProduction()) {
            //môi trường Production bắt buộc phải cấu hình webhook token
            Log::critical('SePay Webhook: Rejected in production because SEPAY_WEBHOOK_TOKEN is not configured');
            return response()->json([
                'success' => false,
                'message' => 'Webhook security token not configured in production'
            ], 401);
        }

        //chỉ xử lý giao dịch tiền vào (transferType === "in")
        $transferType = strtolower((string) $request->input('transferType', ''));
        if ($transferType !== 'in') {
            Log::info('SePay Webhook: Ignored non-incoming transfer', ['transferType' => $transferType]);
            return response()->json([
                'success' => true,
                'message' => 'Ignored: not an incoming transfer'
            ], 200);
        }

        //kiểm tra mã giao dịch SePay (ID / referenceCode) để chống webhook lặp
        $sepayId = trim((string) ($request->input('id') ?? $request->input('referenceCode') ?? ''));
        if ($sepayId === '' || strlen($sepayId) > 100) {
            Log::warning('SePay Webhook: Missing SePay transaction ID', $request->all());
            return response()->json([
                'success' => false,
                'message' => 'Missing SePay transaction ID'
            ], 400);
        }

        //kiểm tra xem ID giao dịch SePay này đã được áp dụng cho thanh toán nào chưa
        $alreadyProcessed = Payment::query()
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('transaction_code', $sepayId)->where('status', 'success'))->orWhere('fee_transaction_code', $sepayId))
            ->first();

        if ($alreadyProcessed) {
            Log::info('SePay Webhook: Transaction already processed (idempotent response)', [
                'sepay_id' => $sepayId,
                'payment_code' => $alreadyProcessed->payment_code
            ]);
            return response()->json([
                'success' => true,
                'message' => 'Transaction already processed',
                'payment_code' => $alreadyProcessed->payment_code
            ], 200);
        }

        //trích xuất chính xác payment_code từ content / description
        $content = (string) ($request->input('content') ?? $request->input('description') ?? '');
        if (preg_match('/(?<![A-Z0-9])FEE([0-9]{1,18})(?![A-Z0-9])/i', $content, $feeMatch)) {
            $internalDemo = $request->attributes->get('local_fee_demo') === true && app()->environment(['local', 'testing']);
            $isDemo = $internalDemo || (empty($configuredToken) && app()->environment(['local', 'testing']));
            if (empty($configuredToken) && ! $isDemo) {
                return response()->json(['success' => false, 'message' => 'Webhook token required for platform fee'], 401);
            }
            return $this->processPlatformFee($request, (int) $feeMatch[1], $sepayId, $isDemo, $internalDemo);
        }
        $paymentCode = $this->extractPaymentCode($content);

        if (!$paymentCode) {
            Log::warning('SePay Webhook: Could not extract valid payment_code from content', [
                'content' => $content,
                'sepay_id' => $sepayId
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Payment code not found in content'
            ], 422);
        }

        //kiểm tra số tiền chuyển
        $transferAmount = $request->input('transferAmount');
        if ($transferAmount === null || !is_numeric($transferAmount)) {
            Log::warning('SePay Webhook: Invalid transferAmount', ['transferAmount' => $transferAmount]);
            return response()->json([
                'success' => false,
                'message' => 'Invalid or missing transferAmount'
            ], 422);
        }

        $paidAmount = round((float) $transferAmount, 2);

        //xử lý cập nhật DB bằng Transaction và lockForUpdate
        return DB::transaction(function () use ($paymentCode, $paidAmount, $sepayId, $request) {
            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->where('payment_code', $paymentCode)
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                Log::warning('SePay Webhook: Payment not found for code', ['code' => $paymentCode]);
                return response()->json([
                    'success' => false,
                    'message' => 'Payment not found'
                ], 404);
            }

            if ($payment->method !== 'qr') {
                return response()->json(['success' => false, 'message' => 'Payment is not a QR payment'], 422);
            }


            // nếu payment đã thành công trước đó (idempotent)
            if ($payment->status === 'success') {
                Log::info('SePay Webhook: Payment is already marked as success', ['payment_code' => $paymentCode]);
                return response()->json([
                    'success' => true,
                    'message' => 'Payment already succeeded',
                    'payment_code' => $paymentCode
                ], 200);
            }

            //không xử lý payment đã failed hoặc cancelled
            if (in_array($payment->status, ['failed', 'cancelled'], true)) {
                Log::warning("SePay Webhook: Payment {$paymentCode} is in terminal status: {$payment->status}");
                return response()->json([
                    'success' => false,
                    'message' => "Payment is already {$payment->status}"
                ], 422);
            }


            //so sánh số tiền (tránh lỗi làm tròn float)
            $expectedAmount = round((float) $payment->amount, 2);
            if ($paidAmount < $expectedAmount) {
                Log::warning('SePay Webhook: Insufficient transfer amount', [
                    'payment_code' => $paymentCode,
                    'expected' => $expectedAmount,
                    'received' => $paidAmount,
                ]);
                return response()->json([
                    'success' => false,
                    'message' => "Insufficient amount. Expected: {$expectedAmount}, Received: {$paidAmount}"
                ], 422);
            }

            $claimed = DB::table('sepay_receipts')->insertOrIgnore(['transaction_code' => $sepayId, 'payment_id' => $payment->id, 'purpose' => 'invoice', 'created_at' => now(), 'updated_at' => now()]);
            if (! $claimed) return response()->json(['success' => true, 'message' => 'Transaction already processed'], 200);


            //thời gian thanh toán
            $txDate = $request->input('transactionDate');
            $paidAt = null;
            if ($txDate) {
                try {
                    $paidAt = Carbon::parse($txDate);
                } catch (\Throwable $e) {
                    $paidAt = now();
                }
            } else {
                $paidAt = now();
            }


            // cập nhật Payment: status = 'success', method = 'qr'
            $payment->update([
                'status' => 'success',
                'method' => 'qr',
                'transaction_code' => $sepayId,
                'paid_at' => $paidAt,
            ]);


            //cập nhật Invoice: status = 'paid'

            /** @var Invoice|null $invoice */
            $invoice = $payment->invoice()->lockForUpdate()->first();
            if ($invoice && $invoice->status !== 'cancelled') {
                $invoice->update([
                    'status' => 'paid',
                ]);
            }


            //gửi thông báo hệ thống nếu có Notification model

            if ($invoice && $invoice->contract) {
                try {
                    Notification::notify(
                        $invoice->contract->tenant_id,
                        'Thanh toán thành công',
                        "Hóa đơn #{$invoice->invoice_code} đã được thanh toán thành công qua SePay QR.",
                        'payment',
                        'invoice',
                        $invoice->id
                    );
                    Notification::notify(
                        $invoice->contract->owner_id,
                        'Khách đã thanh toán hóa đơn',
                        "Phòng {$invoice->contract->room?->name} đã thanh toán hóa đơn #{$invoice->invoice_code} qua SePay QR.",
                        'payment',
                        'invoice',
                        $invoice->id
                    );
                } catch (\Throwable $e) {
                    Log::error('SePay Webhook: Error sending notification: ' . $e->getMessage());
                }
            }

            Log::info('SePay Webhook: Payment and Invoice updated successfully', [
                'payment_code' => $paymentCode,
                'sepay_id' => $sepayId,
                'amount' => $paidAmount,
                'invoice_id' => $invoice?->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Payment processed successfully',
                'payment_code' => $paymentCode,
                'status' => 'success'
            ], 200);
        });
    }

    private function processPlatformFee(Request $request, int $paymentId, string $sepayId, bool $isDemo, bool $internalDemo)
    {
        if (! $internalDemo) {
            $configuredAccount = trim((string) config('services.sepay.bank_account'));
            $receivedAccount = trim((string) $request->input('accountNumber', ''));
            if ($configuredAccount === '' || $receivedAccount === '' || ! hash_equals($configuredAccount, $receivedAccount)) {
                return response()->json(['success' => false, 'message' => 'Account number mismatch'], 422);
            }
        }
        $amount = $request->input('transferAmount');
        if (! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount <= 0) {
            return response()->json(['success' => false, 'message' => 'Invalid transferAmount'], 422);
        }
        return DB::transaction(function () use ($request, $paymentId, $sepayId, $isDemo, $amount) {
            $payment = Payment::query()->with('invoice.contract')->lockForUpdate()->find($paymentId);
            if (! $payment || $payment->status !== 'success' || $payment->method !== 'cash' || $payment->platform_fee === null) {
                return response()->json(['success' => false, 'message' => 'Platform fee not found'], 404);
            }
            if ($payment->fee_payment_status === 'paid') {
                Log::warning('SePay: additional transfer for paid platform fee', ['payment_id' => $payment->id, 'sepay_id' => $sepayId]);
                return response()->json(['success' => false, 'message' => 'Platform fee already paid; additional transfer requires review'], 409);
            }
            if ($payment->fee_payment_status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Platform fee unavailable'], 422);
            }
            if ((float) $amount < (float) $payment->platform_fee) {
                return response()->json(['success' => false, 'message' => 'Insufficient amount'], 422);
            }
            $claimed = DB::table('sepay_receipts')->insertOrIgnore(['transaction_code' => $sepayId, 'payment_id' => $payment->id, 'purpose' => 'platform_fee', 'created_at' => now(), 'updated_at' => now()]);
            if (! $claimed) return response()->json(['success' => true, 'message' => 'Transaction already processed'], 200);
            $payment->update(['fee_payment_status' => 'paid', 'fee_paid_at' => now(), 'fee_transaction_code' => $sepayId, 'fee_payment_source' => $isDemo ? 'demo' : 'sepay']);
            if ($payment->invoice?->contract?->owner_id) {
                Notification::notify($payment->invoice->contract->owner_id, 'Đã nộp phí nền tảng', 'Đã ghi nhận phí ' . number_format((float) $payment->platform_fee, 0, ',', '.') . ' đ cho giao dịch ' . $payment->payment_code . ($isDemo ? ' (mô phỏng).' : ' qua SePay.'), 'payment', 'platform_fee', $payment->id);
            }
            return response()->json(['success' => true, 'message' => 'Platform fee processed', 'status' => 'paid'], 200);
        });
    }

    /**
     * Trích xuất chính xác payment_code từ nội dung chuyển khoản SePay.
     * Hỗ trợ TROOI... và PAY-...
     */
    private function extractPaymentCode(string $content): ?string
    {
        $clean = trim($content);
        if ($clean === '') {
            return null;
        }

        // 1. Tìm mã định dạng TROOI + 4-20 ký tự chữ hoa/số (ví dụ TROOI123456, TROOITEST001)
        if (preg_match('/(TROOI[A-Z0-9]{4,20})/i', $clean, $matches)) {
            return strtoupper($matches[1]);
        }

        // 2. Tìm mã định dạng PAY-YYYYMMDD-XXXXXX
        if (preg_match('/(PAY-[0-9]{8}-[A-Z0-9]{6})/i', $clean, $matches)) {
            return strtoupper($matches[1]);
        }

        // 3. Khớp chính xác toàn bộ nội dung
        $exact = strtoupper($clean);
        if (Payment::query()->where('payment_code', $exact)->exists()) {
            return $exact;
        }

        // 4. Tìm từng từ có trong bảng payments
        $words = preg_split('/[\s\-\_,\.\:\;]+/', $clean);
        foreach ($words as $word) {
            $w = strtoupper(trim($word));
            if (strlen($w) >= 6 && Payment::query()->where('payment_code', $w)->exists()) {
                return $w;
            }
        }

        return null;
    }
}
