<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Property;
use App\Models\RentalPost;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminRentalPostModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $owner;
    private RentalPost $post;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'mail.default' => 'array',
            'services.resend.key' => 'test-key',
            'services.resend.from_email' => 'notices@example.test',
        ]);

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->owner = User::factory()->create(['role' => 'owner']);
        $property = Property::create([
            'owner_id' => $this->owner->id, 'name' => 'Khu trọ', 'type' => 'rooming_house',
            'address' => 'Đường A', 'district' => 'Quận 1', 'ward' => 'Phường 1',
        ]);
        $room = Room::create([
            'property_id' => $property->id, 'name' => 'Phòng A', 'room_code' => 'A-01',
            'area' => 20, 'price' => 1500000, 'deposit' => 1000000, 'max_people' => 2, 'status' => 'available',
        ]);
        $this->post = RentalPost::create([
            'room_id' => $room->id, 'title' => 'Tin phòng A', 'description' => 'Mô tả ban đầu',
            'status' => 'published', 'published_at' => now()->subDay(),
        ]);
        $this->post->images()->create(['image_path' => 'rental-posts/anh-phong.jpg', 'is_thumbnail' => true]);
    }

    public function test_admin_can_hide_and_restore_a_post_after_resolving_open_reports(): void
    {
        $statusUrl = route('admin.rental-posts.update-status', $this->post);
        $details = route('admin.rental-posts.show', $this->post);

        $this->actingAs($this->owner)->get($details)->assertForbidden();
        $this->actingAs($this->admin)->get($details)->assertOk()
            ->assertSee('Mô tả ban đầu')->assertSee('anh-phong.jpg')->assertSee('1.500.000')->assertSee('Ẩn tin')
            ->assertDontSee('name="status" value="rejected"', false);
        $this->get(route('admin.rental-posts'))->assertOk()
            ->assertSee('data-moderation-action="Ẩn tin"', false)
            ->assertSee('<dialog id="rentalPostConfirmation"', false)
            ->assertDontSee('<summary>Thao tác</summary>', false);
        $this->patchJson($statusUrl, ['status' => 'rejected', 'reason' => 'Lý do'])->assertJsonValidationErrors('status');
        $this->patchJson($statusUrl, ['status' => 'hidden', 'reason' => '   '])->assertJsonValidationErrors('reason');
        $this->patch($statusUrl, ['status' => 'hidden', 'reason' => 'Xác minh ảnh'])->assertSessionHasNoErrors();

        $this->assertSame('hidden', $this->post->fresh()->status);
        $this->assertNotNull($this->post->fresh()->moderation_hidden_at);
        $this->get(route('admin.rental-posts', ['status' => 'review']))->assertOk()
            ->assertSee('Tin phòng A')->assertSee('Ẩn lúc');
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->owner->id, 'reference_id' => $this->post->id, 'title' => 'Tin đăng tạm ẩn chờ xác minh',
        ]);

        $report = $this->post->reports()->create([
            'report_code' => 'TEST-REPORT', 'reporter_id' => User::factory()->create()->id,
            'description' => 'Cần xác minh ảnh', 'status' => 'investigating',
        ]);
        $this->patchJson($statusUrl, ['status' => 'restore'])->assertJsonValidationErrors('status');
        $this->put(route('admin.reports.update', $report->id), [
            'status' => 'dismissed', 'action_taken' => 'none', 'admin_note' => 'Ảnh đúng với phòng.',
        ])->assertSessionHasNoErrors();
        $this->patch($statusUrl, ['status' => 'restore'])->assertSessionHasNoErrors();
        $this->assertSame('published', $this->post->fresh()->status);
        $this->assertNull($this->post->fresh()->moderation_state);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->owner->id, 'reference_id' => $this->post->id, 'title' => 'Tin đăng đã được khôi phục',
        ]);
    }

    public function test_owner_must_correct_a_confirmed_violation_before_resubmitting(): void
    {
        $statusUrl = route('admin.rental-posts.update-status', $this->post);
        $resubmit = route('owner.rental-posts.resubmit', $this->post);
        $update = route('owner.rental-posts.update', $this->post);
        $payload = [
            'room_id' => $this->post->room_id, 'title' => $this->post->title,
            'description' => $this->post->description, 'status' => 'pending',
        ];

        $this->actingAs($this->admin)->patch($statusUrl, ['status' => 'hidden', 'reason' => 'Cần đối chiếu'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->postJson($resubmit)->assertJsonValidationErrors('status');

        $this->actingAs($this->admin)->patch($statusUrl, ['status' => 'violation', 'reason' => 'Mô tả sai giá'])
            ->assertSessionHasNoErrors();
        $this->patchJson($statusUrl, ['status' => 'restore'])->assertJsonValidationErrors('status');
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->owner->id, 'reference_id' => $this->post->id,
            'title' => 'Tin đăng được xác nhận có vi phạm',
        ]);

        $this->actingAs($this->owner)->get(route('owner.rental-posts.edit', $this->post))
            ->assertOk()->assertSee('Mô tả sai giá')->assertSee('name="title"', false)->assertSee('Gửi duyệt lại');
        $this->postJson($resubmit)->assertJsonValidationErrors('status');
        $this->putJson($update, $payload)->assertJsonValidationErrors('status');
        $this->put($update, array_replace($payload, ['description' => 'Đã sửa giá đúng theo phòng']))
            ->assertSessionHasNoErrors();
        $this->assertSame('pending', $this->post->fresh()->status);

        $this->actingAs($this->admin)->patch($statusUrl, ['status' => 'published'])->assertSessionHasNoErrors();
        $this->assertSame('published', $this->post->fresh()->status);
        $this->assertNull($this->post->fresh()->moderation_state);
    }

    public function test_owner_can_hide_a_published_post_but_cannot_hide_a_draft(): void
    {
        $draft = RentalPost::create([
            'room_id' => $this->post->room_id, 'title' => 'Bản nháp phòng A',
            'description' => 'Mô tả bản nháp', 'status' => 'draft',
        ]);
        $hideDraft = route('owner.rental-posts.destroy', $draft);
        $hidePost = route('owner.rental-posts.destroy', $this->post);

        $this->actingAs($this->owner)->get(route('owner.rental-posts.index'))->assertOk()
            ->assertSee('action="' . $hidePost . '"', false)
            ->assertDontSee('action="' . $hideDraft . '"', false);
        $this->get(route('owner.rental-posts.show', $draft))->assertOk()
            ->assertDontSee('action="' . $hideDraft . '"', false);
        $this->deleteJson($hideDraft)->assertJsonValidationErrors('status');
        $this->assertSame('draft', $draft->fresh()->status);

        $this->delete($hidePost)->assertRedirect(route('owner.rental-posts.index'));
        $this->assertSame('hidden', $this->post->fresh()->status);
    }

    public function test_owner_can_only_view_the_post_for_an_occupied_room(): void
    {
        $room = $this->post->room;
        $room->update(['status' => 'rented']);
        $this->post->images()->delete();
        $show = route('owner.rental-posts.show', $this->post);
        $edit = route('owner.rental-posts.edit', $this->post);
        $hide = route('owner.rental-posts.destroy', $this->post);
        $resubmit = route('owner.rental-posts.resubmit', $this->post);

        $this->actingAs($this->owner)->get(route('owner.rental-posts.index'))->assertOk()
            ->assertSee('PHÒNG ĐANG CHO THUÊ')->assertSee('href="' . $show . '"', false)
            ->assertDontSee('href="' . $edit . '"', false)->assertDontSee('action="' . $hide . '"', false);
        $this->get($show)->assertOk()->assertSee('Phòng đang cho thuê')
            ->assertDontSee('href="' . $edit . '"', false)->assertDontSee('action="' . $hide . '"', false);
        $this->get($edit)->assertRedirect($show)->assertSessionHasErrors('status');
        $this->putJson(route('owner.rental-posts.update', $this->post))->assertJsonValidationErrors('status');
        $this->deleteJson($hide)->assertJsonValidationErrors('status');
        $this->postJson($resubmit)->assertJsonValidationErrors('status');
        $this->assertSame('published', $this->post->fresh()->status);

        $room->update(['status' => 'available']);
        $contract = Contract::create([
            'contract_code' => 'TEST-OCCUPIED', 'room_id' => $room->id, 'owner_id' => $this->owner->id,
            'tenant_id' => User::factory()->create(['role' => 'tenant'])->id,
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
            'rent' => $room->price, 'deposit' => $room->deposit, 'payment_cycle' => 'monthly', 'status' => 'active',
        ]);
        $this->deleteJson($hide)->assertJsonValidationErrors('status');
        $this->get($show)->assertOk()->assertDontSee('href="' . $edit . '"', false);
        $this->actingAs($contract->tenant)->get(route('rooms.index'))->assertOk()
            ->assertDontSee('Tin phòng A');
        $this->get(route('rooms.show', $room))->assertNotFound();
        $this->get(route('tenant.dashboard'))->assertOk()->assertDontSee('Tin phòng A');
        $this->post(route('appointments.store'), [
            'room_id' => $room->id,
            'appointment_date' => now()->addDay()->toDateString(),
            'appointment_time' => '09:00',
            'phone' => '0901234567',
        ])->assertSessionHasErrors('room_id');

        $contract->update(['status' => 'terminated']);
        $this->actingAs($this->owner)->get($show)->assertOk()->assertSee('href="' . $edit . '"', false)
            ->assertSee('action="' . $hide . '"', false);
    }

    public function test_report_verdict_updates_the_temporary_hide_queue(): void
    {
        $reportUrl = route('tenant.reports.store', $this->post);
        $payload = ['reason' => 'fake_info', 'description' => 'Ảnh phòng cần được xác minh.'];

        foreach (User::factory()->count(3)->create(['role' => 'tenant']) as $reporter) {
            $this->actingAs($reporter)->post($reportUrl, $payload)->assertSessionHasNoErrors();
        }

        $this->assertSame(RentalPost::AWAITING_REVIEW, $this->post->fresh()->moderation_state);
        $this->assertSame(3, $this->post->openReports()->count());
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->owner->id, 'reference_id' => $this->post->id,
            'title' => 'Tin đăng bị tạm ẩn do nhận nhiều khiếu nại',
        ]);

        $reportUrl = route('admin.reports.update', $this->post->reports()->first()->id);
        $this->actingAs($this->admin)->put($reportUrl, ['status' => 'investigating'])->assertSessionHasNoErrors();
        $this->put($reportUrl, [
            'status' => 'resolved', 'action_taken' => 'post_hidden', 'admin_note' => 'Ảnh không đúng phòng.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(RentalPost::CONFIRMED_VIOLATION, $this->post->fresh()->moderation_state);
        $this->assertSame('Ảnh không đúng phòng.', $this->post->fresh()->moderation_reason);
        $this->get(route('admin.rental-posts', ['status' => 'review']))->assertOk()->assertDontSee('Tin phòng A');
    }

    public function test_report_steps_reject_premature_sanctions_and_closed_reports_are_read_only(): void
    {
        $reporter = User::factory()->create(['role' => 'tenant']);
        $report = $this->post->reports()->create([
            'reporter_id' => $reporter->id, 'report_code' => 'TEST-WORKFLOW', 'description' => 'Cần kiểm tra ảnh phòng.',
        ]);
        $reportUrl = route('admin.reports.update', $report->id);
        $listing = route('admin.reports.index');

        $this->actingAs($this->admin)->get($listing)->assertOk()->assertSee('Bắt đầu xác minh')
            ->assertDontSee('name="admin_note"', false);
        $this->putJson($reportUrl, ['status' => 'resolved', 'admin_note' => 'Kết luận sớm'])->assertJsonValidationErrors('status');
        $this->putJson($reportUrl, ['status' => 'investigating', 'action_taken' => 'owner_banned'])
            ->assertJsonValidationErrors('action_taken');
        $this->put($reportUrl, ['status' => 'investigating'])->assertSessionHasNoErrors();
        $this->get($listing)->assertOk()->assertSee('Tạm ẩn tin để xác minh')->assertSee('Bác bỏ báo cáo')
            ->assertSee('data-report-sanctions hidden', false);
        $this->putJson($reportUrl, ['status' => 'dismissed', 'action_taken' => 'owner_warned', 'admin_note' => 'Đã kiểm tra'])
            ->assertJsonValidationErrors('action_taken');
        $this->putJson($reportUrl, ['status' => 'investigating', 'action_taken' => 'post_hidden'])
            ->assertJsonValidationErrors('admin_note');

        $this->actingAs($reporter)->post(route('tenant.reports.store', $this->post), [
            'reason' => 'fake_info', 'description' => 'Báo cáo trùng về ảnh phòng.',
        ])->assertSessionHas('error');
        $this->assertSame(1, $this->post->reports()->count());

        $this->actingAs($this->admin)->put($reportUrl, [
            'status' => 'investigating', 'action_taken' => 'post_hidden', 'admin_note' => 'Cần đối chiếu ảnh với phòng.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(RentalPost::AWAITING_REVIEW, $this->post->fresh()->moderation_state);
        $this->put($reportUrl, ['status' => 'dismissed', 'admin_note' => 'Ảnh chính xác.'])->assertSessionHasNoErrors();
        $this->assertSame('hidden', $this->post->fresh()->status);
        $this->assertNull($this->post->fresh()->moderation_state);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->id, 'title' => 'Báo cáo tin đăng đã bị bác bỏ']);
        $this->putJson($reportUrl, ['status' => 'resolved', 'action_taken' => 'owner_banned', 'admin_note' => 'Thử sửa kết quả'])
            ->assertJsonValidationErrors('status');
        $this->assertSame('active', $this->owner->fresh()->status);
        $this->assertSame('dismissed', $report->fresh()->status);
        $this->get($listing)->assertOk()->assertSee('Xem kết quả')->assertSee('Ảnh chính xác.')
            ->assertDontSee('name="admin_note"', false);
    }

    public function test_three_confirmed_incidents_not_three_reports_trigger_an_account_ban(): void
    {
        Http::fake(['https://api.resend.com/emails' => Http::response(['id' => 'lock-email'], 200)]);
        $this->actingAs($this->admin);
        $reporter = User::factory()->create(['role' => 'tenant']);
        $nextCode = 0;
        $newReport = function (RentalPost $post) use ($reporter, &$nextCode) {
            return $post->reports()->create([
                'reporter_id' => $reporter->id, 'report_code' => 'TEST-CASE-' . ++$nextCode,
                'description' => 'Cần đối chiếu thông tin.', 'status' => 'investigating',
            ]);
        };
        $decision = ['status' => 'resolved', 'admin_note' => 'Đã đối chiếu thông tin.'];
        $warning = $decision + ['action_taken' => 'owner_warned'];

        $first = $newReport($this->post);
        $this->put(route('admin.reports.update', $first->id), $warning)->assertSessionHasNoErrors();
        $second = $newReport($this->post);
        $this->putJson(route('admin.reports.update', $second->id), $warning)->assertJsonValidationErrors('action_taken');
        $this->put(route('admin.reports.update', $second->id), $decision)->assertSessionHasNoErrors();
        $third = $newReport($this->post);
        $this->put(route('admin.reports.update', $third->id), $decision)->assertSessionHasNoErrors();
        $this->assertSame('active', $this->owner->fresh()->status);
        $this->get(route('admin.reports.index'))->assertViewHas('ownerStats', fn ($stats) => (int) $stats[$this->owner->id]['resolved_count'] === 1);

        foreach (['B', 'C'] as $code) {
            $room = $this->post->room->replicate();
            $room->room_code = $code . '-01';
            $room->save();
            $post = $this->post->replicate();
            $post->room_id = $room->id;
            $post->save();
            $report = $newReport($post);
            $this->put(route('admin.reports.update', $report->id), $decision)->assertSessionHasNoErrors();
            $this->assertSame($code === 'B' ? 'active' : 'inactive', $this->owner->fresh()->status);
        }

        $this->assertSame('owner_banned', $report->fresh()->action_taken);
        $this->assertSame('hidden', $this->post->fresh()->status);
        $this->assertSame(1, \App\Models\Notification::where('user_id', $this->owner->id)
            ->where('title', 'Tài khoản chủ trọ đã bị khóa')->count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === [$this->owner->email]
            && str_contains($request['html'], 'Đã xác nhận ít nhất ba vụ vi phạm.'));
    }

    public function test_manual_lock_emails_the_owner_once_with_the_reason_and_unlock_request_link(): void
    {
        config([
            'app.url' => 'https://tro-oi.example.test',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'array',
            'mail.mailers.smtp.username' => 'test-user',
            'mail.mailers.smtp.password' => 'test-password',
            'mail.mailers.smtp.url' => null,
        ]);
        $report = $this->post->reports()->create([
            'reporter_id' => User::factory()->create()->id, 'report_code' => 'TEST-LOCK-MAIL',
            'description' => 'Cần xác minh giá phòng.', 'status' => 'investigating',
        ]);
        $url = route('admin.reports.update', $report->id);
        $decision = ['status' => 'resolved', 'action_taken' => 'owner_banned', 'admin_note' => 'Giá < sai thông tin.'];

        $this->actingAs($this->admin)->put($url, $decision)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $owner = $this->owner->fresh();
        $this->assertSame('inactive', $owner->status);
        $this->assertNotEmpty($owner->unlock_token);
        $unlock = route('account.unlock.show', ['token' => $owner->unlock_token], absolute: false);

        $messages = Mail::mailer('smtp')->getSymfonyTransport()->messages();
        $email = $messages->sole()->getOriginalMessage();
        $this->assertSame($owner->email, $email->getTo()[0]->getAddress());
        $this->assertStringContainsString('Giá &lt; sai thông tin.', $email->getHtmlBody());
        $this->assertStringContainsString('https://tro-oi.example.test' . $unlock, $email->getHtmlBody());

        $this->putJson($url, $decision)->assertJsonValidationErrors('status');
        $this->assertCount(1, $messages);
        Http::assertNothingSent();
    }

    public function test_mail_failure_does_not_undo_the_lock_or_forward_the_email(): void
    {
        Http::fake(['https://api.resend.com/emails' => Http::response([
            'message' => 'You can only send testing emails to your own email address.',
        ], 403)]);
        $report = $this->post->reports()->create([
            'reporter_id' => User::factory()->create()->id, 'report_code' => 'TEST-LOCK-FALLBACK',
            'description' => 'Cần xác minh giá phòng.', 'status' => 'investigating',
        ]);

        $this->actingAs($this->admin)->put(route('admin.reports.update', $report->id), [
            'status' => 'resolved', 'action_taken' => 'owner_banned', 'admin_note' => 'Đã xác minh.',
        ])->assertSessionHas('error', 'Chưa gửi được email thông báo khóa tài khoản cho chủ trọ.');

        $this->assertSame('inactive', $this->owner->fresh()->status);
        $this->assertSame('resolved', $report->fresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === [$this->owner->email]);
    }
}
