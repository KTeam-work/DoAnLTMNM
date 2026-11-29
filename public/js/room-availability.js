(function () {
    let requestVersion = 0;

    function selectedRoomId() {
        const path = location.pathname.replace(/\/+$/, '');
        const detail = path.match(/^\/rooms\/(\d+)$/);
        if (detail) return detail[1];
        if (path === '/appointments/create') return document.querySelector('#room_id')?.value || '';
        return '';
    }

    async function checkRoom() {
        const id = selectedRoomId();
        const version = ++requestVersion;
        const oldNotice = document.getElementById('room-availability-notice');
        if (!id) { oldNotice?.remove(); return; }
        try {
            const response = await fetch('/rooms/' + encodeURIComponent(id) + '/availability', {
                headers: { 'Accept': 'application/json' }, cache: 'no-store',
            });
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) return;
            const result = await response.json();
            if (version !== requestVersion || id !== selectedRoomId()) return;
            if (result.available) { oldNotice?.remove(); return; }
            if (document.getElementById('room-availability-notice')) return;
            const notice = document.createElement('div');
            notice.id = 'room-availability-notice';
            notice.className = 'alert alert-warning m-3';
            notice.setAttribute('role', 'alert');
            notice.textContent = 'Phòng này hiện không còn được đăng cho thuê. Bạn không thể đặt lịch; vui lòng chọn phòng khác.';
            const link = document.createElement('a');
            link.href = '/rooms';
            link.className = 'alert-link ms-2';
            link.textContent = 'Xem phòng khác';
            notice.appendChild(link);
            document.querySelector('main')?.prepend(notice);
        } catch (_) {
            // Không kết luận phòng đã bị ẩn khi chỉ mất kết nối.
        }
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') checkRoom();
    });
    document.addEventListener('change', function (event) {
        if (event.target.id === 'room_id' && location.pathname.replace(/\/+$/, '') === '/appointments/create') checkRoom();
    });
})();
