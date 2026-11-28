@foreach ($post->moderationActions() as $action => $label)
    @if (in_array($action, ['published', 'restore', 'violation'], true) && $post->open_reports_count > 0)
        @if ($action !== 'violation')
            <a href="{{ route('admin.reports.index', ['q' => $post->title]) }}" class="small">Xử lý báo cáo đang mở trước khi {{ mb_strtolower($label) }}</a>
        @endif
    @else
        @php($requiresReason = in_array($action, ['hidden', 'rejected', 'violation'], true))
        <form method="POST" action="{{ route('admin.rental-posts.update-status', $post) }}"
              data-moderation-action="{{ $label }}" data-post-title="{{ $post->title }}"
              @if ($requiresReason) data-requires-reason @endif>
            @csrf
            @method('PATCH')
            <input type="hidden" name="status" value="{{ $action }}">
            @if ($requiresReason)
                <input type="hidden" name="reason">
            @endif
            <button type="submit" class="rp-btn {{ $requiresReason ? 'rp-btn-danger' : 'rp-btn-primary' }}">{{ $label }}</button>
        </form>
    @endif
@endforeach
