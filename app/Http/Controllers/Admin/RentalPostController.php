<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\RentalPost;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RentalPostController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->role === 'admin', 403);

        $query = $request->string('q')->trim()->toString();
        $status = $request->string('status')->toString();
        $posts = RentalPost::with('room')->withCount('openReports')
            ->when($query !== '', fn ($posts) => $posts->where(fn ($matches) => $matches
                ->where('title', 'like', "%{$query}%")
                ->orWhere('description', 'like', "%{$query}%")
                ->orWhereHas('room', fn ($rooms) => $rooms
                    ->where('name', 'like', "%{$query}%")
                    ->orWhere('room_code', 'like', "%{$query}%"))))
            ->when($status === 'review', fn ($posts) => $posts
                ->where('status', 'hidden')
                ->where('moderation_state', RentalPost::AWAITING_REVIEW)
                ->orderBy('moderation_hidden_at'))
            ->when($status !== '' && $status !== 'review', fn ($posts) => $posts->where('status', $status))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('admin.rental-posts', compact('posts', 'query', 'status'));
    }

    public function show(Request $request, RentalPost $post): View
    {
        abort_unless($request->user()->role === 'admin', 403);
        $post->load(['room.property.owner', 'room.amenities', 'images'])->loadCount('openReports');

        return view('admin.rental-post-detail', compact('post'));
    }

    public function updateStatus(Request $request, RentalPost $post): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $request->mergeIfMissing(['reason' => $request->input('rejection_reason')]);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['published', 'rejected', 'hidden', 'restore', 'violation'])],
            'reason' => ['required_if:status,rejected,hidden,violation', 'nullable', 'string', 'max:500'],
        ], ['reason.required_if' => 'Vui lòng nhập lý do.']);

        $action = $validated['status'];
        $reason = $validated['reason'] ?? null;

        DB::transaction(function () use ($post, $action, $reason) {
            $room = Room::with('property.owner')->lockForUpdate()->findOrFail($post->room_id);
            $post = RentalPost::lockForUpdate()->findOrFail($post->id);

            if ($post->room_id !== $room->id || !isset($post->moderationActions()[$action])) {
                throw ValidationException::withMessages(['status' => 'Thao tác không phù hợp với trạng thái hiện tại của tin.']);
            }

            if (in_array($action, ['published', 'restore'], true)) {
                $this->validatePublication($post, $room);
            }

            if ($action === 'violation' && $post->openReports()->exists()) {
                throw ValidationException::withMessages(['status' => 'Hãy xác nhận vi phạm trong phần Báo cáo vi phạm.']);
            }

            $post->update(match ($action) {
                'hidden' => [
                    'status' => 'hidden', 'moderation_state' => RentalPost::AWAITING_REVIEW,
                    'moderation_reason' => $reason, 'moderation_hidden_at' => now(),
                    'published_at' => $post->published_at ?? now(),
                ],
                'violation' => ['moderation_state' => RentalPost::CONFIRMED_VIOLATION, 'moderation_reason' => $reason],
                'rejected' => ['status' => 'rejected', 'rejection_reason' => $reason],
                'published', 'restore' => [
                    'status' => 'published', 'rejection_reason' => null,
                    'published_at' => $action === 'restore' ? ($post->published_at ?? now()) : now(),
                    'publication_cycle' => $post->publication_cycle + ($action === 'published' ? 1 : 0),
                    'moderation_state' => null, 'moderation_reason' => null, 'moderation_hidden_at' => null,
                ],
            });

            $this->notifyOwner($room->property->owner_id, $post, $action, $reason);
        }, 3);

        return back()->with('success', 'Đã cập nhật trạng thái tin đăng.');
    }

    private function validatePublication(RentalPost $post, Room $room): void
    {
        if ($post->status === 'hidden' && !$post->published_at) {
            throw ValidationException::withMessages(['status' => 'Chỉ khôi phục trực tiếp tin đã từng được đăng.']);
        }

        if ($post->openReports()->exists()) {
            throw ValidationException::withMessages(['status' => 'Hãy xử lý các báo cáo đang chờ hoặc đang xác minh trước khi đăng tin.']);
        }

        if ($room->status !== 'available' || $room->property->status !== 'active'
            || $room->property->owner?->status !== 'active' || $post->expired_at?->lte(now())) {
            throw ValidationException::withMessages(['status' => 'Phòng, khu trọ, tài khoản chủ trọ hoặc thời hạn tin hiện không đủ điều kiện đăng.']);
        }

        if ($room->rentalPosts()->whereKeyNot($post->id)->whereIn('status', ['pending', 'published'])->exists()) {
            throw ValidationException::withMessages(['status' => 'Phòng đã có tin khác đang đăng hoặc chờ duyệt.']);
        }
    }

    private function notifyOwner(int $ownerId, RentalPost $post, string $action, ?string $reason): void
    {
        [$title, $message] = match ($action) {
            'hidden' => ['Tin đăng tạm ẩn chờ xác minh', "Tin đăng \"{$post->title}\" đã được tạm ẩn. Lý do: {$reason}. Vui lòng theo dõi kết quả xác minh."],
            'restore' => ['Tin đăng đã được khôi phục', "Tin đăng \"{$post->title}\" đã được xác minh và hiển thị trở lại."],
            'violation' => ['Tin đăng được xác nhận có vi phạm', "Tin đăng \"{$post->title}\" tiếp tục bị ẩn. Lý do: {$reason}. Bạn có thể chỉnh sửa nội dung hoặc ảnh rồi gửi duyệt lại."],
            'rejected' => ['Tin đăng bị từ chối phê duyệt', "Tin đăng \"{$post->title}\" đã bị từ chối. Lý do: {$reason}"],
            'published' => ['Tin đăng đã được duyệt', "Tin đăng \"{$post->title}\" đã được duyệt và hiển thị công khai."],
        };

        Notification::notify($ownerId, $title, $message, 'rental_post', 'rental_post', $post->id);
    }
}
