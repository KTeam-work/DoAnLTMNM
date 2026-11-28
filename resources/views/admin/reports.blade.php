@extends('Layout.admin')

@section('title', 'Quản lý báo cáo vi phạm | Trọ Ơi Admin')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tv1/rental-posts.css') }}">
    <style>
        .badge-report {
            display: inline-block;
            padding: 4px 9px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .badge-pending { background: #fff3cd; color: #856404; }
        .badge-investigating { background: #cff4fc; color: #055160; }
        .badge-resolved { background: #d1e7dd; color: #0f5132; }
        .badge-dismissed { background: #e2e3e5; color: #41464b; }
        .evidence-thumb {
            width: 48px;
            height: 48px;
            object-fit: cover;
            border-radius: 8px;
            border: 1px solid #ddd;
            cursor: pointer;
            transition: transform 0.2s;
        }
        .evidence-thumb:hover { transform: scale(1.1); }
        .btn-report-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.35;
            border-radius: 6px;
            border: 1px solid #b6d4fe;
            background-color: #f0f7ff;
            color: #0a58ca;
            cursor: pointer;
            transition: all 0.15s ease-in-out;
            white-space: nowrap;
            text-decoration: none;
        }
        .btn-report-action:hover {
            background-color: #0d6efd;
            border-color: #0d6efd;
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(13, 110, 253, 0.25);
        }
    </style>
@endpush

@section('content')

<div class="page-header">
    <div>
        <h2 class="page-title">Quản lý báo cáo vi phạm</h2>
        <div class="page-desc">Tiếp nhận khiếu nại, tố cáo tin đăng từ người tìm trọ và xử lý vi phạm.</div>
    </div>
</div>

{{-- BỘ LỌC DẠNG TAB PHÂN ĐOẠN --}}
<div class="segmented-filter-wrapper mb-4">
    <div class="segmented-filter-bar" role="tablist">
        <a href="{{ route('admin.reports.index') }}" class="segmented-tab {{ $status === '' ? 'active' : '' }}">
            <span class="tab-label">Tất cả</span>
            <span class="tab-count">{{ $counts['all'] }}</span>
        </a>
        <a href="{{ route('admin.reports.index', ['status' => 'pending']) }}" class="segmented-tab {{ $status === 'pending' ? 'active' : '' }}">
            <span class="tab-label">Chờ xử lý</span>
            <span class="tab-count">{{ $counts['pending'] }}</span>
        </a>
        <a href="{{ route('admin.reports.index', ['status' => 'investigating']) }}" class="segmented-tab {{ $status === 'investigating' ? 'active' : '' }}">
            <span class="tab-label">Xác minh</span>
            <span class="tab-count">{{ $counts['investigating'] }}</span>
        </a>
        <a href="{{ route('admin.reports.index', ['status' => 'resolved']) }}" class="segmented-tab {{ $status === 'resolved' ? 'active' : '' }}">
            <span class="tab-label">Đã xử lý</span>
            <span class="tab-count">{{ $counts['resolved'] }}</span>
        </a>
        <a href="{{ route('admin.reports.index', ['status' => 'dismissed']) }}" class="segmented-tab {{ $status === 'dismissed' ? 'active' : '' }}">
            <span class="tab-label">Bác bỏ</span>
            <span class="tab-count">{{ $counts['dismissed'] }}</span>
        </a>
    </div>
</div>

<div class="rp-panel">
    {{-- FORM LỌC & TÌM KIẾM --}}
    <form method="GET" action="{{ route('admin.reports.index') }}" class="rp-filters">
        <input
            type="search"
            name="q"
            value="{{ $query }}"
            placeholder="Tìm mã báo cáo, tên người gửi, tin đăng..."
            aria-label="Tìm báo cáo"
        >

        <select name="status" aria-label="Lọc trạng thái">
            <option value="">Tất cả trạng thái</option>
            <option value="pending" @selected($status === 'pending')>Chờ xử lý</option>
            <option value="investigating" @selected($status === 'investigating')>Đang xác minh</option>
            <option value="resolved" @selected($status === 'resolved')>Đã xử lý</option>
            <option value="dismissed" @selected($status === 'dismissed')>Đã bác bỏ</option>
        </select>

        <select name="reason" aria-label="Lọc lý do">
            <option value="">Tất cả lý do vi phạm</option>
            <option value="fake_info" @selected($reason === 'fake_info')>Tin giả / ảnh sai thực tế</option>
            <option value="price_mismatch" @selected($reason === 'price_mismatch')>Giá sai thực tế</option>
            <option value="fraud_scam" @selected($reason === 'fraud_scam')>Lừa đảo tiền cọc</option>
            <option value="contact_failed" @selected($reason === 'contact_failed')>Không liên hệ được</option>
            <option value="inappropriate" @selected($reason === 'inappropriate')>Nội dung phản cảm</option>
            <option value="other" @selected($reason === 'other')>Lý do khác</option>
        </select>

        <button type="submit" class="rp-btn rp-btn-primary">Lọc dữ liệu</button>
        <a href="{{ route('admin.reports.index') }}" class="rp-btn rp-btn-light">Đặt lại</a>
    </form>

    @if (session('success'))
        <div class="rp-alert success">{{ session('success') }}</div>
    @endif

    @if (session('error'))
        <div class="rp-alert error">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="rp-alert error" role="alert">{{ $errors->first() }}</div>
    @endif

    {{-- BẢNG DỮ LIỆU --}}
    <div class="table-responsive">
        <table class="rp-table">
            <thead>
                <tr>
                    <th>Mã BC</th>
                    <th>Tin đăng bị tố cáo</th>
                    <th>Người tố cáo</th>
                    <th>Lý do vi phạm</th>
                    <th>Bằng chứng</th>
                    <th>Trạng thái</th>
                    <th class="text-end">Thao tác</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($reports as $report)
                    @php
                        $post = $report->rentalPost;
                        $owner = $post?->room?->property?->owner;
                        $badgeClass = match($report->status) {
                            'pending' => 'badge-pending',
                            'investigating' => 'badge-investigating',
                            'resolved' => 'badge-resolved',
                            'dismissed' => 'badge-dismissed',
                            default => '',
                        };
                        $ownerId = $owner?->id;
                        $ownerStat = $ownerId && isset($ownerStats[$ownerId]) ? $ownerStats[$ownerId] : null;
                        $resolvedCount = (int) ($ownerStat['resolved_count'] ?? 0);
                        $pendingCount = (int) ($ownerStat['pending_count'] ?? 0);
                        $totalReports = (int) ($ownerStat['total_reports'] ?? 0);
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ $report->report_code }}</strong><br>
                            <small class="text-muted">{{ $report->created_at->format('d/m/Y H:i') }}</small>
                        </td>

                        <td style="max-width: 250px;">
                            @if($post)
                                <div class="fw-bold text-dark">{{ $post->title }}</div>
                                <small class="text-muted">Phòng: {{ $post->room->name ?? '—' }} ({{ $post->room->property->name ?? '' }})</small><br>
                                <small class="text-muted">Chủ trọ: <strong>{{ $owner->name ?? 'Chưa rõ' }}</strong> ({{ $owner->phone ?? '—' }})</small><br>
                                @if($resolvedCount >= 3)
                                    <span class="badge bg-danger text-white mt-1" title="Chủ trọ này đã có {{ $resolvedCount }} lần xác nhận vi phạm (Tái phạm nguy hiểm)">
                                        🚨 Tái phạm {{ $resolvedCount }} lần
                                    </span>
                                @elseif($resolvedCount >= 1)
                                    <span class="badge bg-warning text-dark mt-1" title="Chủ trọ này đã có {{ $resolvedCount }} lần xác nhận vi phạm">
                                        ⚠️ Vi phạm {{ $resolvedCount }} lần
                                    </span>
                                @endif
                                @if($owner && $owner->status === 'inactive')
                                    <span class="badge bg-dark text-white mt-1">🚫 Đã khóa TK</span>
                                @endif
                                <br>
                                <span class="badge bg-light text-dark border mt-1" style="font-size: 10px;">Trạng thái tin: {{ $post->status }}</span>
                            @else
                                <span class="text-danger small">Tin đăng đã bị xóa</span>
                            @endif
                        </td>

                        <td>
                            <strong>{{ $report->reporter->name ?? 'Khách' }}</strong><br>
                            <small class="text-muted">{{ $report->reporter->email ?? '—' }}</small><br>
                            <small class="text-muted">{{ $report->reporter->phone ?? '' }}</small>
                        </td>

                        <td style="max-width: 220px;">
                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle mb-1" style="font-size: 11px;">
                                {{ $report->reason_label }}
                            </span>
                            <div class="small text-secondary" style="line-height: 1.4;">
                                {{ \Illuminate\Support\Str::limit($report->description, 80) }}
                            </div>
                        </td>

                        <td class="text-center">
                            @if($report->evidence_image)
                                <a href="{{ asset('storage/' . $report->evidence_image) }}" target="_blank" title="Bấm xem ảnh gốc">
                                    <img src="{{ asset('storage/' . $report->evidence_image) }}" alt="Bằng chứng" class="evidence-thumb">
                                </a>
                            @else
                                <span class="text-muted small">Không có</span>
                            @endif
                        </td>

                        <td>
                            <span class="badge-report {{ $badgeClass }}">
                                {{ $report->status_label }}
                            </span>
                            @if($report->action_taken !== 'none')
                                <div class="small text-success mt-1 fw-bold" style="font-size: 11px;">
                                    {{ $report->action_taken_label }}
                                </div>
                            @endif
                            @if($report->handler)
                                <div class="small text-muted" style="font-size: 10px;">Duyệt bởi: {{ $report->handler->name }}</div>
                            @endif
                        </td>

                        <td class="text-end" style="vertical-align: middle;">
                            <button
                                type="button"
                                class="btn-report-action"
                                data-bs-toggle="modal"
                                data-bs-target="#modalReport{{ $report->id }}"
                            >
                                {{ $report->isClosed() ? 'Xem kết quả' : 'Xem và xử lý' }}
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center text-muted py-5">
                            Không tìm thấy báo cáo vi phạm nào phù hợp với bộ lọc.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- MODAL XỬ LÝ CHO TỪNG BÁO CÁO (ĐẶT NGOÀI TABLE ĐỂ ĐẢM BẢO HOẠT ĐỘNG FORM & CLICK EVENT) --}}
    @foreach ($reports as $report)
        @php
            $post = $report->rentalPost;
            $owner = $post?->room?->property?->owner;
            $ownerId = $owner?->id;
            $ownerStat = $ownerId && isset($ownerStats[$ownerId]) ? $ownerStats[$ownerId] : null;
            $resolvedCount = (int) ($ownerStat['resolved_count'] ?? 0);
            $pendingCount = (int) ($ownerStat['pending_count'] ?? 0);
            $totalReports = (int) ($ownerStat['total_reports'] ?? 0);
            $closed = $report->isClosed();
            $isCurrentPublication = $post && $post->publication_cycle === $report->publication_cycle;
            $canTemporarilyHide = $isCurrentPublication && $post->status === 'published';
            $alreadySanctioned = isset($sanctionedIncidents[$report->rental_post_id . ':' . $report->publication_cycle]);
            $returningToReport = $errors->any() && (string) old('report_id') === (string) $report->id;
        @endphp
        <div class="modal fade" id="modalReport{{ $report->id }}" tabindex="-1" aria-labelledby="modalReportLabel{{ $report->id }}" aria-hidden="true" @if ($returningToReport) data-report-reopen @endif>
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content" style="border-radius: 16px; border: none; box-shadow: 0 10px 30px rgba(0,0,0,0.15);">
                    <div class="modal-header bg-light" style="border-top-left-radius: 16px; border-top-right-radius: 16px;">
                        <h5 class="modal-title fw-bold fs-6" id="modalReportLabel{{ $report->id }}">
                            Báo cáo vi phạm #{{ $report->report_code }}
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                    </div>
                    @unless ($closed)
                        <form action="{{ route('admin.reports.update', $report->id) }}" method="POST" data-report-form>
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="report_id" value="{{ $report->id }}">
                    @endunless
                        <div class="modal-body p-4 text-start">
                            <div class="row g-3 mb-4">
                                <div class="col-md-6 border-end">
                                    <h6 class="fw-bold text-danger mb-2">Thông tin khiếu nại</h6>
                                    <p class="mb-1 small"><strong>Lý do:</strong> {{ $report->reason_label }}</p>
                                    <p class="mb-1 small"><strong>Người gửi:</strong> {{ $report->reporter->name ?? '—' }} ({{ $report->reporter->email ?? '' }} / {{ $report->reporter->phone ?? '' }})</p>
                                    <p class="mb-2 small"><strong>Thời gian:</strong> {{ $report->created_at->format('d/m/Y H:i:s') }}</p>
                                    <div class="p-2 bg-light rounded small border">
                                        <strong>Mô tả chi tiết từ khách:</strong><br>
                                        {{ $report->description }}
                                    </div>
                                    @if($report->evidence_image)
                                        <div class="mt-3">
                                            <strong class="small d-block mb-1">Ảnh bằng chứng đính kèm:</strong>
                                            <a href="{{ asset('storage/' . $report->evidence_image) }}" target="_blank">
                                                <img src="{{ asset('storage/' . $report->evidence_image) }}" alt="Ảnh bằng chứng" class="img-fluid rounded border" style="max-height: 180px;">
                                            </a>
                                        </div>
                                    @endif
                                </div>

                                <div class="col-md-6">
                                    <h6 class="fw-bold text-dark mb-2">Tin đăng bị khiếu nại</h6>
                                    @if($post)
                                        <p class="mb-1 small"><strong>Tiêu đề tin:</strong> {{ $post->title }}</p>
                                        <p class="mb-1 small"><strong>Phòng:</strong> {{ $post->room->name ?? '' }} · {{ $post->room->property->name ?? '' }}</p>
                                        <p class="mb-1 small">
                                            <strong>Chủ trọ:</strong> {{ $owner->name ?? 'Chưa rõ' }} ({{ $owner->phone ?? '—' }})
                                            @if($owner && $owner->status === 'inactive')
                                                <span class="badge bg-danger ms-1">Đã khóa tài khoản</span>
                                            @endif
                                        </p>
                                        <p class="mb-1 small"><strong>Trạng thái tin hiện tại:</strong> <span class="badge bg-secondary">{{ $post->status }}</span></p>

                                        <div class="mt-2 mb-3">
                                            <a href="{{ route('admin.rental-posts.show', $post) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info">
                                                Xem tin đăng
                                            </a>
                                        </div>

                                        {{-- THẺ THEO DÕI LỊCH SỬ VI PHẠM CỦA CHỦ TRỌ --}}
                                        <div class="card border {{ $resolvedCount >= 3 ? 'border-danger bg-danger-subtle' : ($resolvedCount >= 1 ? 'border-warning bg-warning-subtle' : 'border-light bg-light') }} p-2 rounded-3">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <strong class="small {{ $resolvedCount >= 3 ? 'text-danger' : ($resolvedCount >= 1 ? 'text-warning-emphasis' : 'text-secondary') }}">
                                                    📊 Lịch sử vi phạm của chủ trọ này
                                                </strong>
                                                @if($owner)
                                                    <a href="{{ route('admin.reports.index', ['q' => $owner->name]) }}" target="_blank" class="text-decoration-none small" style="font-size: 11px;">
                                                        Xem tất cả &rarr;
                                                    </a>
                                                @endif
                                            </div>
                                            <div class="row g-1 text-center small mb-2">
                                                <div class="col-4">
                                                    <div class="p-1 bg-white rounded border">
                                                        <div class="text-muted" style="font-size: 10px;">Tổng báo cáo</div>
                                                        <div class="fw-bold">{{ $totalReports }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-4">
                                                    <div class="p-1 bg-white rounded border">
                                                        <div class="text-muted" style="font-size: 10px;">Vụ đã xác nhận</div>
                                                        <div class="fw-bold text-danger">{{ $resolvedCount }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-4">
                                                    <div class="p-1 bg-white rounded border">
                                                        <div class="text-muted" style="font-size: 10px;">Đang mở</div>
                                                        <div class="fw-bold text-warning">{{ $pendingCount }}</div>
                                                    </div>
                                                </div>
                                            </div>

                                            @if ($resolvedCount >= 2 && $owner?->status === 'active')
                                                <div class="alert alert-warning py-1 px-2 mb-0 small border-warning" style="font-size: 11px; line-height: 1.4;">
                                                    Xác nhận thêm một vụ mới sẽ tự động khóa tài khoản và ẩn các tin đang đăng. Các báo cáo chung một đợt đăng chỉ tính một vụ.
                                                </div>
                                            @endif
                                        </div>
                                    @else
                                        <p class="text-danger small">Tin đăng này đã bị xóa khỏi hệ thống.</p>
                                    @endif
                                </div>
                            </div>

                            <hr>

                            @if ($closed)
                                <h6 class="fw-bold mb-2">Kết quả xác minh</h6>
                                <dl class="row small mb-0">
                                    <dt class="col-sm-4">Kết luận</dt>
                                    <dd class="col-sm-8">{{ $report->status_label }}</dd>
                                    <dt class="col-sm-4">Chế tài</dt>
                                    <dd class="col-sm-8">{{ $report->action_taken_label }}</dd>
                                    <dt class="col-sm-4">Lý do xử lý</dt>
                                    <dd class="col-sm-8">{{ $report->admin_note ?: '—' }}</dd>
                                    <dt class="col-sm-4">Thời điểm chốt</dt>
                                    <dd class="col-sm-8">{{ $report->resolved_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—' }}</dd>
                                </dl>
                            @elseif ($report->status === 'pending')
                                <input type="hidden" name="status" value="investigating">
                                <p class="small mb-0">Bắt đầu xác minh để đối chiếu báo cáo với nội dung tin đăng.</p>
                            @else
                                <h6 class="fw-bold mb-3">Xử lý báo cáo đang xác minh</h6>
                                @if ($returningToReport)
                                    <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
                                @endif
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="report-outcome-{{ $report->id }}" class="form-label">Bước tiếp theo</label>
                                        <select id="report-outcome-{{ $report->id }}" name="status" class="form-select" data-report-outcome required>
                                            <option value="">Chọn thao tác</option>
                                            @if ($canTemporarilyHide)
                                                <option value="investigating" @selected($returningToReport && old('status') === 'investigating')>Tạm ẩn tin để xác minh</option>
                                            @endif
                                            <option value="dismissed" @selected($returningToReport && old('status') === 'dismissed')>Bác bỏ báo cáo</option>
                                            <option value="resolved" @selected($returningToReport && old('status') === 'resolved')>Xác nhận vi phạm</option>
                                        </select>
                                        <input type="hidden" name="action_taken" value="post_hidden" data-report-temporary-action disabled>
                                    </div>
                                    <div class="col-md-6" data-report-sanctions hidden>
                                        <label for="report-sanction-{{ $report->id }}" class="form-label">Chế tài</label>
                                        <select id="report-sanction-{{ $report->id }}" name="action_taken" class="form-select" disabled>
                                            <option value="none">Ghi nhận</option>
                                            @unless ($alreadySanctioned)
                                                @if ($owner)
                                                    <option value="owner_warned" @selected($returningToReport && old('action_taken') === 'owner_warned')>Cảnh cáo chủ trọ</option>
                                                @endif
                                                @if ($isCurrentPublication)
                                                    <option value="post_hidden" @selected($returningToReport && old('action_taken') === 'post_hidden')>Ẩn tin do vi phạm</option>
                                                @endif
                                                @if ($owner?->status === 'active')
                                                    <option value="owner_banned" @selected($returningToReport && old('action_taken') === 'owner_banned')>Khóa tài khoản</option>
                                                @endif
                                            @endunless
                                        </select>
                                        @if ($alreadySanctioned)
                                            <p class="small text-muted mt-1 mb-0">Vụ này đã áp dụng chế tài. Báo cáo bổ sung chỉ được ghi nhận.</p>
                                        @endif
                                    </div>
                                    <div class="col-12">
                                        <label for="report-note-{{ $report->id }}" class="form-label">Lý do xử lý</label>
                                        <textarea id="report-note-{{ $report->id }}" name="admin_note" class="form-control" rows="3"
                                                  maxlength="1000" required>{{ $returningToReport ? old('admin_note') : '' }}</textarea>
                                        @if ($post?->moderation_state === \App\Models\RentalPost::AWAITING_REVIEW)
                                            <p class="small text-muted mt-2 mb-0">Nếu bác bỏ tất cả báo cáo đang mở, có thể khôi phục tin ở mục Kiểm duyệt tin.</p>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        </div>

                        <div class="modal-footer bg-light p-3" style="border-bottom-left-radius: 16px; border-bottom-right-radius: 16px;">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Đóng</button>
                            @unless ($closed)
                                <button type="submit" class="btn btn-sm btn-primary px-3">{{ $report->status === 'pending' ? 'Bắt đầu xác minh' : 'Xác nhận thao tác' }}</button>
                            @endunless
                        </div>
                    @unless ($closed)
                        </form>
                    @endunless
                </div>
            </div>
        </div>
    @endforeach

    {{-- PHÂN TRANG --}}
    @if ($reports->hasPages())
        <div class="mt-3">
            {{ $reports->links() }}
        </div>
    @endif
</div>

@endsection

@push('scripts')
    <script>
        document.querySelectorAll('[data-report-outcome]').forEach((outcome) => {
            const form = outcome.closest('[data-report-form]');
            const sanctions = form.querySelector('[data-report-sanctions]');
            const sanction = sanctions.querySelector('select');
            const temporaryAction = form.querySelector('[data-report-temporary-action]');

            const updateActions = () => {
                const confirmed = outcome.value === 'resolved';
                sanctions.hidden = !confirmed;
                sanction.disabled = !confirmed;
                temporaryAction.disabled = outcome.value !== 'investigating';
            };

            outcome.addEventListener('change', updateActions);
            updateActions();
        });

        const reportToReopen = document.querySelector('[data-report-reopen]');
        if (reportToReopen && window.bootstrap?.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(reportToReopen).show();
        }
    </script>
@endpush
