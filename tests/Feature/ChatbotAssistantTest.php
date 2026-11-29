<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Invoice;
use App\Models\MaintenanceRequest;
use App\Models\Payment;
use App\Models\PostReport;
use App\Models\Property;
use App\Models\RentalPost;
use App\Models\Room;
use App\Models\User;
use App\Services\ChatbotService;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ChatbotAssistantTest extends TestCase
{
    use RefreshDatabase;

    private function room(Property $property, string $name, string $status = 'available'): Room
    {
        return Room::create([
            'property_id' => $property->id,
            'name' => $name,
            'area' => 20,
            'price' => 1500000,
            'deposit' => 500000,
            'max_people' => 2,
            'status' => $status,
        ]);
    }

    private function property(User $owner, string $name = 'Nhà trọ'): Property
    {
        return Property::create([
            'owner_id' => $owner->id,
            'name' => $name,
            'type' => 'rooming_house',
            'address' => 'Đường A',
            'ward' => 'P1',
            'district' => 'Q1',
            'status' => 'active',
        ]);
    }

    private function capturePrompt(User $user, string $message = 'Kiểm tra giúp tôi'): string
    {
        $prompt = '';
        $gemini = Mockery::mock(GeminiService::class);
        $gemini->shouldReceive('chat')
            ->once()
            ->withArgs(function ($sentMessage, $systemPrompt) use ($message, &$prompt) {
                $prompt = $systemPrompt;
                return $sentMessage === $message;
            })
            ->andReturn('Đây là câu trả lời thử nghiệm.');

        (new ChatbotService($gemini))->answer($user, $message);

        return $prompt;
    }

    public function test_tenant_assistant_only_receives_public_available_rooms(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = $this->property($owner);

        $publicRoom = $this->room($property, 'Phòng Đang Đăng');
        RentalPost::create([
            'room_id' => $publicRoom->id,
            'title' => 'Tin công khai',
            'description' => 'Thông tin phòng',
            'status' => 'published',
        ]);

        $unavailableRoom = $this->room($property, 'Phòng Đang Sửa', 'maintenance');
        RentalPost::create([
            'room_id' => $unavailableRoom->id,
            'title' => 'Tin phòng bảo trì',
            'description' => 'Không công khai như phòng trống',
            'status' => 'published',
        ]);

        $draftRoom = $this->room($property, 'Phòng Tin Nháp');
        RentalPost::create([
            'room_id' => $draftRoom->id,
            'title' => 'Tin nháp',
            'description' => 'Chưa được duyệt',
            'status' => 'draft',
        ]);

        $prompt = $this->capturePrompt($tenant);

        $this->assertStringContainsString('Phòng Đang Đăng', $prompt);
        $this->assertStringNotContainsString('Phòng Đang Sửa', $prompt);
        $this->assertStringNotContainsString('Phòng Tin Nháp', $prompt);
        $this->assertStringContainsString('báo cáo tin đăng', $prompt);
    }

    public function test_owner_assistant_reports_all_open_repairs_and_actual_monthly_payments(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $otherOwner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $property = $this->property($owner);
        $room = $this->room($property, 'Phòng A', 'rented');

        for ($i = 1; $i <= 6; $i++) {
            MaintenanceRequest::create([
                'room_id' => $room->id,
                'tenant_id' => $tenant->id,
                'title' => "Sự cố {$i}",
                'description' => 'Cần kiểm tra',
                'status' => 'processing',
            ]);
        }

        $otherProperty = $this->property($otherOwner, 'Nhà khác');
        $otherRoom = $this->room($otherProperty, 'Phòng B', 'rented');
        MaintenanceRequest::create([
            'room_id' => $otherRoom->id,
            'tenant_id' => $tenant->id,
            'title' => 'Sự cố của chủ khác',
            'description' => 'Không thuộc khu trọ này',
            'status' => 'processing',
        ]);

        $contract = Contract::create([
            'contract_code' => 'CTR-CHATBOT',
            'room_id' => $room->id,
            'owner_id' => $owner->id,
            'tenant_id' => $tenant->id,
            'start_date' => now()->subMonth(),
            'end_date' => now()->addMonths(6),
            'rent' => 1500000,
            'deposit' => 500000,
            'status' => 'active',
        ]);
        $invoice = Invoice::create([
            'invoice_code' => 'INV-CHATBOT',
            'contract_id' => $contract->id,
            'billing_month' => now()->subMonth()->startOfMonth(),
            'issue_date' => now()->subMonth()->startOfMonth(),
            'due_date' => now()->subMonth()->endOfMonth(),
            'subtotal' => 1250000,
            'discount' => 0,
            'total' => 1250000,
            'status' => 'paid',
        ]);
        Payment::create([
            'payment_code' => 'PAY-CHATBOT',
            'invoice_id' => $invoice->id,
            'payer_id' => $tenant->id,
            'amount' => 1250000,
            'method' => 'qr',
            'paid_at' => now(),
            'status' => 'success',
        ]);

        $prompt = $this->capturePrompt($owner);

        $this->assertStringContainsString('"su_co_can_xu_ly": 6', $prompt);
        $this->assertStringContainsString('"doanh_thu_thang_nay": "1.250.000 VNĐ"', $prompt);
        $this->assertStringNotContainsString('Sự cố của chủ khác', $prompt);
        $this->assertStringContainsString('điện nước', $prompt);
    }

    public function test_admin_assistant_counts_reports_waiting_and_under_investigation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $reporter = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $property = $this->property($owner);
        $room = $this->room($property, 'Phòng Bị Báo Cáo');
        $post = RentalPost::create([
            'room_id' => $room->id,
            'title' => 'Tin bị báo cáo',
            'description' => 'Thông tin tin đăng',
            'status' => 'published',
        ]);

        foreach (['pending', 'investigating'] as $index => $status) {
            PostReport::create([
                'report_code' => 'RP-CHATBOT-' . $index,
                'rental_post_id' => $post->id,
                'reporter_id' => $reporter->id,
                'reason' => 'other',
                'description' => 'Nội dung cần kiểm tra',
                'status' => $status,
            ]);
        }

        $prompt = $this->capturePrompt($admin);

        $this->assertStringContainsString('"bao_cao_vi_pham_cho_xu_ly": 2', $prompt);
        $this->assertStringContainsString('"bao_cao_vi_pham_dang_xu_ly": 1', $prompt);
        $this->assertStringContainsString('chỉ Admin mới được hỏi số liệu toàn hệ thống', $prompt);
    }

    public function test_chatbot_page_shows_role_specific_welcome_and_questions(): void
    {
        $tenant = User::factory()->create(['role' => 'tenant', 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'owner', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $this->actingAs($tenant)->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Hóa đơn gần nhất của tôi')
            ->assertSee('tìm phòng công khai');

        $this->actingAs($owner)->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Tỷ lệ lấp đầy và số phòng trống')
            ->assertSee('điện nước');

        $this->actingAs($admin)->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('yêu cầu mở khóa đang chờ')
            ->assertSee('thống kê toàn hệ thống');
    }
}
