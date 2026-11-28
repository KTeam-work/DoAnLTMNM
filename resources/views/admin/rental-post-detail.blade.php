@extends('Layout.admin')

@section('title', $post->title . ' | Kiểm duyệt tin')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/tv1/rental-posts.css') }}?v={{ filemtime(public_path('css/tv1/rental-posts.css')) }}">
@endpush

@section('content')
@php
    $room = $post->room;
    $property = $room?->property;
    $owner = $property?->owner;
    $images = $post->images->sortByDesc('is_thumbnail')->values();
    $statusLabel = match ($post->status) {
        'pending' => 'Chờ duyệt',
        'published' => 'Đã đăng',
        'rejected' => 'Từ chối',
        'hidden' => match ($post->moderation_state) {
            \App\Models\RentalPost::AWAITING_REVIEW => 'Tạm ẩn chờ xác minh',
            \App\Models\RentalPost::CONFIRMED_VIOLATION => 'Đã xác nhận vi phạm',
            default => 'Đang ẩn',
        },
        default => 'Bản nháp',
    };
@endphp

<a href="{{ route('admin.rental-posts', $post->moderation_state === \App\Models\RentalPost::AWAITING_REVIEW ? ['status' => 'review'] : []) }}" class="rp-btn rp-btn-light mb-3">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Danh sách kiểm duyệt
</a>

@if (session('success'))
    <div class="rp-alert success" role="status">{{ session('success') }}</div>
@endif
@if ($errors->any())
    <div class="rp-alert error" role="alert">
        @foreach ($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<header class="rp-panel rp-detail-header mb-3">
    <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
        <span class="rp-status status-{{ $post->status }}">{{ $statusLabel }}</span>
        <span class="small text-secondary">Tin #{{ $post->id }}</span>
    </div>
    <h1 class="h3 mb-2">{{ $post->title }}</h1>
    <p class="mb-0 text-secondary">{{ $property ? implode(', ', array_filter([$property->address, $property->ward, $property->district])) : 'Chưa có địa chỉ' }}</p>
</header>

<div class="row g-3">
    <div class="col-lg-8 d-grid gap-3 align-content-start">
        <section class="rp-panel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Ảnh tin đăng</h2>
                <span class="text-secondary small">{{ $images->count() }} ảnh</span>
            </div>
            @if ($images->isEmpty())
                <div class="rp-detail-no-image">Tin này chưa có ảnh.</div>
            @else
                <div id="rentalPostGallery" class="carousel slide rp-detail-gallery">
                    <div class="carousel-inner rounded-3">
                        @foreach ($images as $image)
                            <div class="carousel-item {{ $loop->first ? 'active' : '' }}">
                                <a href="{{ asset('storage/' . $image->image_path) }}" target="_blank" rel="noopener">
                                    <img src="{{ asset('storage/' . $image->image_path) }}"
                                         alt="Ảnh {{ $loop->iteration }} của {{ $post->title }}" @if (!$loop->first) loading="lazy" @endif>
                                </a>
                            </div>
                        @endforeach
                    </div>
                    @if ($images->count() > 1)
                        <button class="carousel-control-prev" type="button" data-bs-target="#rentalPostGallery" data-bs-slide="prev">
                            <span class="carousel-control-prev-icon" aria-hidden="true"></span>
                            <span class="visually-hidden">Ảnh trước</span>
                        </button>
                        <button class="carousel-control-next" type="button" data-bs-target="#rentalPostGallery" data-bs-slide="next">
                            <span class="carousel-control-next-icon" aria-hidden="true"></span>
                            <span class="visually-hidden">Ảnh tiếp theo</span>
                        </button>
                    @endif
                </div>
                @if ($images->count() > 1)
                    <div class="d-flex gap-2 overflow-x-auto mt-2">
                        @foreach ($images as $image)
                            <button type="button" class="rp-detail-thumbnail" data-bs-target="#rentalPostGallery"
                                    data-bs-slide-to="{{ $loop->index }}" aria-label="Xem ảnh {{ $loop->iteration }}">
                                <img src="{{ asset('storage/' . $image->image_path) }}" alt="" loading="lazy">
                            </button>
                        @endforeach
                    </div>
                @endif
            @endif
        </section>

        <section class="rp-panel">
            <h2 class="h5 mb-3">Nội dung tin</h2>
            <p class="rp-detail-description mb-0">{{ $post->description }}</p>
            @if ($room && $room->amenities->isNotEmpty())
                <h3 class="h6 mt-4">Tiện nghi</h3>
                <ul class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                    @foreach ($room->amenities as $amenity)
                        <li class="badge rounded-pill text-bg-light border">{{ $amenity->name }}</li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <aside class="col-lg-4 d-grid gap-3 align-content-start">
        <section class="rp-panel">
            <h2 class="h5 mb-3">Kiểm duyệt</h2>
            <dl class="rp-detail-facts mb-0">
                <dt>Ngày tạo</dt><dd>{{ $post->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—' }}</dd>
                <dt>Ngày đăng</dt><dd>{{ $post->published_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') ?? '—' }}</dd>
                <dt>Hết hạn</dt><dd>{{ $post->expired_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y') ?? '—' }}</dd>
                @if ($post->moderation_hidden_at)
                    <dt>Tạm ẩn lúc</dt><dd>{{ $post->moderation_hidden_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</dd>
                @endif
            </dl>
            @if ($post->moderation_reason)
                <div class="rp-detail-reason mt-3">
                    <strong>{{ $post->moderation_state === \App\Models\RentalPost::CONFIRMED_VIOLATION ? 'Lý do vi phạm' : 'Lý do tạm ẩn' }}</strong>
                    <div>{{ $post->moderation_reason }}</div>
                </div>
            @endif
            @if ($post->rejection_reason)
                <div class="rp-alert error mt-3 mb-0"><strong>Lý do từ chối</strong><div>{{ $post->rejection_reason }}</div></div>
            @endif
            @if ($post->open_reports_count)
                <p class="mt-3 mb-0"><a href="{{ route('admin.reports.index', ['q' => $post->title]) }}">{{ $post->open_reports_count }} báo cáo đang mở</a></p>
            @endif
            <div class="rp-moderation-buttons mt-3">
                @include('admin.partials.rental-post-actions')
            </div>
        </section>

        <section class="rp-panel">
            <h2 class="h5 mb-3">Thông tin phòng</h2>
            @if ($room)
                <p class="h4 mb-3">{{ number_format((float) $room->price, 0, ',', '.') }} đ <span class="small text-secondary">/ tháng</span></p>
                <dl class="rp-detail-facts mb-0">
                    <dt>Phòng</dt><dd>{{ $room->name }} · {{ $room->room_code }}</dd>
                    <dt>Khu trọ</dt><dd>{{ $property?->name ?? '—' }}</dd>
                    <dt>Diện tích</dt><dd>{{ $room->area }} m²</dd>
                    <dt>Đặt cọc</dt><dd>{{ number_format((float) $room->deposit, 0, ',', '.') }} đ</dd>
                    <dt>Số người tối đa</dt><dd>{{ $room->max_people ?? '—' }}</dd>
                    <dt>Chủ trọ</dt><dd>{{ $owner?->name ?? '—' }}</dd>
                    <dt>Liên hệ</dt><dd>{{ $owner?->phone ?: ($owner?->email ?? '—') }}</dd>
                </dl>
            @else
                <p class="text-secondary mb-0">Phòng không còn tồn tại.</p>
            @endif
        </section>
    </aside>
</div>
@include('admin.partials.rental-post-confirmation')
@endsection

@push('scripts')
    <script src="{{ asset('js/tv1/rental-posts.js') }}?v={{ filemtime(public_path('js/tv1/rental-posts.js')) }}" defer></script>
@endpush
