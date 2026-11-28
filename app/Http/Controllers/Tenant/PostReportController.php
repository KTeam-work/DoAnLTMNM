<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\PostReport;
use App\Models\RentalPost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PostReportController extends Controller
{
    /**
     * Danh sách báo cáo vi phạm mà người thuê đã gửi.
     */
    public function index(Request $request)
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $status = $request->input('status', '');

        $reports = PostReport::query()
            ->with(['rentalPost.room.property.owner'])
            ->where('reporter_id', Auth::id())
            ->when($status !== '', fn ($b) => $b->where('status', $status))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $counts = [
            'all' => PostReport::where('reporter_id', Auth::id())->count(),
            'pending' => PostReport::where('reporter_id', Auth::id())->where('status', 'pending')->count(),
            'investigating' => PostReport::where('reporter_id', Auth::id())->where('status', 'investigating')->count(),
            'resolved' => PostReport::where('reporter_id', Auth::id())->where('status', 'resolved')->count(),
            'dismissed' => PostReport::where('reporter_id', Auth::id())->where('status', 'dismissed')->count(),
        ];

        return view('tenant.reports.index', compact('reports', 'counts', 'status'));
    }

    /**
     * Gửi báo cáo vi phạm tin đăng cho thuê.
     */
    public function store(Request $request, int $postId)
    {
        if (! Auth::check()) {
            return redirect()->route('login')
                ->with('error', 'Vui lòng đăng nhập để gửi báo cáo vi phạm.');
        }

        $validated = $request->validate([
            'reason' => [
                'required',
                'in:fake_info,price_mismatch,fraud_scam,contact_failed,inappropriate,other',
            ],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'evidence_image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'], // Max 5MB
        ], [
            'reason.required' => 'Vui lòng chọn lý do báo cáo vi phạm.',
            'reason.in' => 'Lý do báo cáo không hợp lệ.',
            'description.required' => 'Vui lòng nhập mô tả chi tiết vi phạm.',
            'description.min' => 'Nội dung mô tả phải có ít nhất 10 ký tự.',
            'evidence_image.image' => 'Tệp tải lên phải là hình ảnh hợp lệ.',
            'evidence_image.max' => 'Ảnh bằng chứng không được vượt quá 5MB.',
        ]);

        $imagePath = null;
        try {
            return DB::transaction(function () use ($request, $postId, $validated, &$imagePath) {
                $post = RentalPost::lockForUpdate()->findOrFail($postId);

                if ($post->openReports()->where('reporter_id', Auth::id())->exists()) {
                    return back()->with('error', 'Bạn đã gửi một báo cáo cho tin đăng này và đang được Quản trị viên xử lý.');
                }
                abort_unless($post->status === 'published', 404);

                if ($request->hasFile('evidence_image')) {
                    $imagePath = $request->file('evidence_image')->store('reports', 'public');
                }

                do {
                    $reportCode = 'BC-' . now()->format('ymd') . '-' . strtoupper(Str::random(4));
                } while (PostReport::where('report_code', $reportCode)->exists());

                $post->reports()->create([
                    'publication_cycle' => $post->publication_cycle,
                    'report_code' => $reportCode,
                    'reporter_id' => Auth::id(),
                    'reason' => $validated['reason'],
                    'description' => $validated['description'],
                    'evidence_image' => $imagePath,
                    'status' => 'pending',
                    'action_taken' => 'none',
                ]);

                $openReporters = $post->openReports()->where('publication_cycle', $post->publication_cycle)
                    ->distinct()->count('reporter_id');
                if ($openReporters < 3) {
                    return back()->with('success', "Báo cáo vi phạm (Mã: {$reportCode}) đã được gửi thành công. Quản trị viên sẽ sớm kiểm tra và xử lý!");
                }

                $post->update([
                    'status' => 'hidden',
                    'moderation_state' => RentalPost::AWAITING_REVIEW,
                    'moderation_reason' => "Tin nhận báo cáo đang mở từ {$openReporters} người.",
                    'moderation_hidden_at' => now(),
                    'published_at' => $post->published_at ?? now(),
                ]);

                $ownerId = $post->room?->property?->owner_id;
                if ($ownerId) {
                    Notification::notify(
                        $ownerId,
                        'Tin đăng bị tạm ẩn do nhận nhiều khiếu nại',
                        "Tin đăng \"{$post->title}\" đã nhận báo cáo từ {$openReporters} người và được tự động tạm ẩn chờ xác minh.",
                        'warning',
                        'rental_post',
                        $post->id
                    );
                }

                return back()->with('success', "Báo cáo vi phạm (Mã: {$reportCode}) đã được gửi. Tin đã được tạm ẩn để quản trị viên xác minh.");
            });
        } catch (\Throwable $exception) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }

            throw $exception;
        }
    }
}

