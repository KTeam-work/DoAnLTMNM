<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\PostReport;
use App\Models\RentalPost;
use App\Models\User;
use App\Services\ResendService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PostReportController extends Controller
{
    /**
     * Danh sách báo cáo vi phạm tin đăng cho Admin.
     */
    public function index(Request $request)
    {
        abort_unless(Auth::check() && Auth::user()->role === 'admin', 403);

        $status = $request->input('status', '');
        $reason = $request->input('reason', '');
        $query = trim($request->input('q', ''));

        $reports = PostReport::query()
            ->with(['rentalPost.room.property.owner', 'reporter', 'handler'])
            ->when($status !== '', fn ($b) => $b->where('status', $status))
            ->when($reason !== '', fn ($b) => $b->where('reason', $reason))
            ->when($query !== '', function ($builder) use ($query) {
                $builder->where(function ($sub) use ($query) {
                    $sub->where('report_code', 'like', "%{$query}%")
                        ->orWhere('description', 'like', "%{$query}%")
                        ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$query}%")->orWhere('email', 'like', "%{$query}%"))
                        ->orWhereHas('rentalPost', fn ($p) => $p->where('title', 'like', "%{$query}%"))
                        ->orWhereHas('rentalPost.room.property.owner', fn ($o) => $o->where('name', 'like', "%{$query}%")->orWhere('email', 'like', "%{$query}%")->orWhere('phone', 'like', "%{$query}%"));
                });
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        // Thống kê lịch sử vi phạm cho từng chủ trọ xuất hiện trên trang hiện tại (tránh N+1)
        $ownerIds = $reports->pluck('rentalPost.room.property.owner.id')->filter()->unique();
        $ownerStats = [];
        if ($ownerIds->isNotEmpty()) {
            $ownerReports = PostReport::query()
                ->join('rental_posts', 'post_reports.rental_post_id', '=', 'rental_posts.id')
                ->join('rooms', 'rental_posts.room_id', '=', 'rooms.id')
                ->join('properties', 'rooms.property_id', '=', 'properties.id')
                ->whereIn('properties.owner_id', $ownerIds);
            $incidents = (clone $ownerReports)->where('post_reports.status', 'resolved')
                ->select('properties.owner_id', 'post_reports.rental_post_id', 'post_reports.publication_cycle')
                ->distinct();
            $resolvedCounts = DB::query()->fromSub($incidents, 'confirmed_incidents')
                ->selectRaw('owner_id, COUNT(*) as resolved_count')->groupBy('owner_id')
                ->pluck('resolved_count', 'owner_id');

            $ownerStats = $ownerReports
                ->selectRaw("properties.owner_id, COUNT(*) as total_reports,
                    SUM(CASE WHEN post_reports.status IN ('pending', 'investigating') THEN 1 ELSE 0 END) as pending_count")
                ->groupBy('properties.owner_id')->get()->keyBy('owner_id')
                ->map(fn ($stats, $ownerId) => [
                    'total_reports' => $stats->total_reports,
                    'pending_count' => $stats->pending_count,
                    'resolved_count' => $resolvedCounts[$ownerId] ?? 0,
                ])->all();
        }

        $sanctionedIncidents = PostReport::whereIn('rental_post_id', $reports->pluck('rental_post_id'))
            ->where('status', 'resolved')->where('action_taken', '!=', 'none')
            ->get(['rental_post_id', 'publication_cycle'])
            ->mapWithKeys(fn (PostReport $report) => [$report->rental_post_id . ':' . $report->publication_cycle => true]);

        $counts = [
            'all' => PostReport::count(),
            'pending' => PostReport::where('status', 'pending')->count(),
            'investigating' => PostReport::where('status', 'investigating')->count(),
            'resolved' => PostReport::where('status', 'resolved')->count(),
            'dismissed' => PostReport::where('status', 'dismissed')->count(),
        ];

        return view('admin.reports', compact('reports', 'counts', 'status', 'reason', 'query', 'ownerStats', 'sanctionedIncidents'));
    }

    /**
     * Xử lý báo cáo vi phạm.
     */
    public function update(Request $request, int $id)
    {
        abort_unless($request->user()->role === 'admin', 403);

        $report = PostReport::with('rentalPost.room.property')->findOrFail($id);
        $validated = $request->validate([
            'status' => ['required', 'in:investigating,resolved,dismissed'],
            'action_taken' => ['nullable', 'in:none,post_hidden,owner_warned,owner_banned'],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $nextStatus = $validated['status'];
        $action = $validated['action_taken'] ?? 'none';
        $note = trim($validated['admin_note'] ?? '');
        $ownerId = $report->rentalPost?->room?->property?->owner_id;

        [$autoBanned, $lockedOwner] = DB::transaction(function () use ($report, $ownerId, $nextStatus, $action, $note, $request) {
            $owner = $ownerId ? User::lockForUpdate()->findOrFail($ownerId) : null;
            $post = RentalPost::lockForUpdate()->findOrFail($report->rental_post_id);
            $report = PostReport::lockForUpdate()->findOrFail($report->id);
            $this->validateTransition($report, $nextStatus, $action, $note);

            $autoBanned = false;
            if ($nextStatus === 'resolved') {
                [$action, $autoBanned] = $this->resolveViolation($report, $post, $owner, $action, $note);
            } elseif ($nextStatus === 'investigating' && $action === 'post_hidden') {
                if ($post->status !== 'published' || $post->publication_cycle !== $report->publication_cycle) {
                    throw ValidationException::withMessages(['action_taken' => 'Chỉ tạm ẩn tin đang hiển thị của đợt đăng được báo cáo.']);
                }

                $this->hidePost($post, RentalPost::AWAITING_REVIEW, $note);
                if ($owner) {
                    Notification::notify(
                        $owner->id,
                        'Tin đăng tạm ẩn chờ xác minh',
                        "Tin đăng \"{$post->title}\" đã được tạm ẩn. Lý do: {$note}. Vui lòng theo dõi kết quả.",
                        'warning',
                        'rental_post',
                        $post->id
                    );
                }
            }

            $starting = $report->status === 'pending';
            $report->update([
                'status' => $nextStatus,
                'action_taken' => $action,
                'admin_note' => $note !== '' ? $note : null,
                'handler_id' => $request->user()->id,
                'resolved_at' => $nextStatus === 'investigating' ? null : now(),
            ]);

            if ($nextStatus === 'dismissed'
                && $post->status === 'hidden'
                && $post->moderation_state === RentalPost::AWAITING_REVIEW
                && $post->publication_cycle === $report->publication_cycle
                && !PostReport::where('rental_post_id', $post->id)
                    ->where('publication_cycle', $report->publication_cycle)
                    ->whereIn('status', ['pending', 'investigating', 'resolved'])->exists()) {
                $post->update([
                    'moderation_state' => null,
                    'moderation_reason' => null,
                    'moderation_hidden_at' => null,
                ]);
                if ($owner) {
                    Notification::notify($owner->id, 'Báo cáo tin đăng đã bị bác bỏ',
                        "Báo cáo về tin \"{$post->title}\" đã bị bác bỏ. Bạn có thể đăng lại tin trong mục quản lý tin đăng.",
                        'info', 'rental_post', $post->id);
                }
            }
            if ($starting || $report->isClosed()) {
                $this->notifyReporter($report, $post, $note);
            }

            return [$autoBanned, $action === 'owner_banned' ? $owner : null];
        }, 3);

        $message = "Đã cập nhật báo cáo #{$report->report_code}.";
        if ($autoBanned) {
            $message .= ' Chủ trọ đã bị khóa tài khoản do có ít nhất ba vụ vi phạm đã xác nhận.';
        } elseif ($lockedOwner) {
            $message .= ' Đã khóa tài khoản chủ trọ và ẩn các tin đang đăng.';
        }

        $response = back()->with('success', $message);
        if ($lockedOwner) {
            try {
                $unlockPath = route('account.unlock.show', ['token' => $lockedOwner->unlock_token], absolute: false);
                $unlockUrl = rtrim(config('app.url'), '/') . $unlockPath;
                $reason = $autoBanned ? "Đã xác nhận ít nhất ba vụ vi phạm. Lý do của vụ gần nhất: {$note}" : $note;
                app(ResendService::class)->sendAccountLockedEmail($lockedOwner->email, $lockedOwner->name, $unlockUrl, $reason);
                $response->with('success', $message . ' Đã gửi email thông báo cho chủ trọ.');
            } catch (\Throwable $exception) {
                Log::warning('Gửi email khóa tài khoản từ báo cáo thất bại.', [
                    'owner_id' => $lockedOwner->id, 'report_id' => $report->id, 'exception_class' => $exception::class,
                ]);
                $response->with('error', 'Chưa gửi được email thông báo khóa tài khoản cho chủ trọ.');
            }
        }

        return $response;
    }

    private function validateTransition(PostReport $report, string $nextStatus, string $action, string $note): void
    {
        if ($report->isClosed()) {
            throw ValidationException::withMessages(['status' => 'Báo cáo đã chốt kết quả.']);
        }

        if ($report->status === 'pending' && $nextStatus !== 'investigating') {
            throw ValidationException::withMessages(['status' => 'Hãy bắt đầu xác minh trước khi chốt kết quả.']);
        }

        $allowedActions = match (true) {
            $report->status === 'pending', $nextStatus === 'dismissed' => ['none'],
            $nextStatus === 'investigating' => ['post_hidden'],
            default => ['none', 'post_hidden', 'owner_warned', 'owner_banned'],
        };

        if (!in_array($action, $allowedActions, true)) {
            throw ValidationException::withMessages(['action_taken' => 'Chế tài không phù hợp với bước xử lý báo cáo.']);
        }

        if ($report->status === 'investigating' && $note === '') {
            throw ValidationException::withMessages(['admin_note' => 'Vui lòng nhập lý do xử lý.']);
        }
    }

    private function resolveViolation(PostReport $report, RentalPost $post, ?User $owner, string $action, string $note): array
    {
        $incident = PostReport::where('rental_post_id', $post->id)
            ->where('publication_cycle', $report->publication_cycle)->where('status', 'resolved');
        $alreadyConfirmed = $incident->exists();
        if ($action !== 'none' && $incident->where('action_taken', '!=', 'none')->exists()) {
            throw ValidationException::withMessages(['action_taken' => 'Vụ vi phạm này đã áp dụng chế tài. Hãy chọn Ghi nhận báo cáo bổ sung.']);
        }

        $currentPublication = $post->publication_cycle === $report->publication_cycle;
        if ($action === 'post_hidden' && !$currentPublication) {
            throw ValidationException::withMessages(['action_taken' => 'Tin đã được đăng lại sau báo cáo này.']);
        }

        if (($action === 'owner_banned' && $owner?->status !== 'active')
            || ($action === 'owner_warned' && !$owner)) {
            throw ValidationException::withMessages(['action_taken' => 'Tài khoản chủ trọ hiện không phù hợp với chế tài đã chọn.']);
        }

        $autoBanned = !$alreadyConfirmed && $owner?->status === 'active' && $this->confirmedIncidentCount($owner) >= 2;
        if ($autoBanned) {
            $action = 'owner_banned';
        }

        $postHidden = $currentPublication
            && ($post->moderation_state === RentalPost::AWAITING_REVIEW || in_array($action, ['post_hidden', 'owner_banned'], true));
        if ($postHidden) {
            $this->hidePost($post, RentalPost::CONFIRMED_VIOLATION, $note);
        }

        if ($action === 'owner_banned') {
            $owner->update([
                'status' => 'inactive',
                'unlock_token' => Str::random(48),
                'unlock_requested_at' => null,
                'unlock_reason' => null,
            ]);
            RentalPost::whereHas('room.property', fn ($property) => $property->where('owner_id', $owner->id))
                ->where('status', 'published')->update(['status' => 'hidden']);
        }

        if ($owner && (!$alreadyConfirmed || $action !== 'none' || $postHidden)) {
            $this->notifyOwnerOfViolation($owner, $post, $action, $note, $postHidden, $autoBanned);
        }

        return [$action, $autoBanned];
    }

    private function confirmedIncidentCount(User $owner): int
    {
        $incidents = PostReport::where('status', 'resolved')
            ->whereHas('rentalPost.room.property', fn ($property) => $property->where('owner_id', $owner->id))
            ->select('rental_post_id', 'publication_cycle')->distinct();

        return DB::query()->fromSub($incidents, 'confirmed_incidents')->count();
    }

    private function hidePost(RentalPost $post, string $moderationState, string $reason): void
    {
        $post->update([
            'status' => 'hidden',
            'moderation_state' => $moderationState,
            'moderation_hidden_at' => $post->moderation_hidden_at ?? now(),
            'moderation_reason' => $reason,
            'published_at' => $post->published_at ?? ($post->status === 'published' ? now() : null),
        ]);
    }

    private function notifyOwnerOfViolation(User $owner, RentalPost $post, string $action, string $note, bool $postHidden, bool $autoBanned): void
    {
        $title = match ($action) {
            'owner_banned' => 'Tài khoản chủ trọ đã bị khóa',
            'owner_warned' => 'Cảnh cáo vi phạm quy định đăng tin',
            default => $postHidden ? 'Tin đăng đã bị ẩn do vi phạm' : 'Tin đăng được xác nhận có vi phạm',
        };
        $message = "Ban quản trị đã xác nhận vi phạm liên quan đến tin \"{$post->title}\". Lý do: {$note}.";
        if ($action === 'owner_banned') {
            $message .= $autoBanned
                ? ' Tài khoản đã bị khóa do tích lũy ít nhất ba vụ vi phạm. Các tin đang đăng đã được ẩn.'
                : ' Tài khoản đã bị khóa và các tin đang đăng đã được ẩn.';
        } elseif ($postHidden) {
            $message .= ' Tin sẽ tiếp tục ẩn. Bạn có thể sửa nội dung hoặc ảnh rồi gửi duyệt lại.';
        }

        Notification::notify(
            $owner->id,
            $title,
            $message,
            $action === 'owner_banned' ? 'danger' : 'warning',
            $action === 'owner_banned' ? 'user' : 'rental_post',
            $action === 'owner_banned' ? $owner->id : $post->id
        );
    }

    private function notifyReporter(PostReport $report, RentalPost $post, string $note): void
    {
        [$title, $result, $type] = match ($report->status) {
            'investigating' => ['Báo cáo vi phạm đang được xác minh', 'đang được ban quản trị xác minh', 'info'],
            'resolved' => ['Báo cáo vi phạm đã được giải quyết', 'đã được xác nhận có vi phạm', 'success'],
            'dismissed' => ['Kết quả xác minh báo cáo vi phạm', 'đã được xem xét và bác bỏ', 'info'],
        };

        $message = "Báo cáo #{$report->report_code} về tin \"{$post->title}\" {$result}.";
        if ($note !== '') {
            $message .= " Phản hồi từ ban quản trị: {$note}";
        }

        Notification::notify($report->reporter_id, $title, $message, $type, 'report', $report->id);
    }
}
