
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', 'Trọ Ơi')</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <link rel="stylesheet" href="{{ asset('css/styles.css') }}?v={{ file_exists(public_path('css/styles.css')) ? filemtime(public_path('css/styles.css')) : time() }}">

    @stack('styles')
</head>
<body>
    @include('layout.partials_tenant.navbar')

    <main>
        @yield('content')
    </main>

    @php $floatingCompareCount = count(session('compare_rooms', [])); @endphp
    @if($floatingCompareCount > 0 && !request()->routeIs('rooms.compare'))
        <div style="position: fixed; bottom: 24px; left: 24px; z-index: 1040;">
            <a href="{{ route('rooms.compare') }}" data-no-ajax="true"
               class="btn btn-primary shadow-lg d-inline-flex align-items-center gap-2 px-3 py-2 rounded-pill fw-semibold"
               style="background: #0c2340; border-color: #0284c7;">
                <span>⚖️ Đang chọn {{ $floatingCompareCount }}/3 phòng</span>
                <span class="badge bg-info text-dark">So sánh ngay →</span>
            </a>
        </div>
    @endif

    @include('Layout.partials.footer')
    @include('Layout.partials.ai-chat-widget')

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="{{ asset('js/app-ajax-nav.js') }}"></script>
    <script src="{{ asset('js/room-availability.js') }}?v={{ filemtime(public_path('js/room-availability.js')) }}" defer></script>
    <script>
        // Cập nhật danh sách phòng khi người thuê quay lại tab đang mở.
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState !== 'visible') return;
            const path = window.location.pathname.replace(/\/+$/, '') || '/';
            if (path === '/rooms' || path === '/tenant/dashboard') {
                window.location.reload();
            }
        });
    </script>

    @stack('scripts')
</body>
</html>
