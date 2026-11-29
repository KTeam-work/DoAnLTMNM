@extends($user->role === 'owner' ? 'Layout.landlord' : 'Layout.tenant')
@section('title', 'Tin nhắn | Trọ Ơi')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/chat.css') }}?v={{ filemtime(public_path('css/chat.css')) }}">
@endpush

@section('content')
    @php
        $contactFor = fn ($thread) => $user->id === $thread->tenant_id ? $thread->owner : $thread->tenant;
        $initialsFor = function (string $name): string {
            $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);

            return mb_strtoupper(mb_substr($words[0] ?? '?', 0, 1)
                . (count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
        };
    @endphp

    <div class="chat-page">
        <h1 class="chat-title">Tin nhắn</h1>
        <div id="chat-notice" class="chat-notice" role="status" hidden></div>

        <div @class(['chat-shell', 'chat-shell-open' => $conversation])>
            <aside class="chat-list" aria-labelledby="chat-list-title">
                <div class="chat-list-header">
                    <h2 id="chat-list-title">Cuộc trò chuyện</h2>
                </div>

                <div class="chat-threads">
                    @forelse ($conversations as $item)
                        @php
                            $contactName = $contactFor($item)?->name ?? 'Người dùng';
                            $latestMessage = $item->latestMessage;
                            $isCurrent = $conversation?->id === $item->id;
                        @endphp
                        <a @class(['chat-thread', 'chat-thread-active' => $isCurrent, 'chat-thread-unread' => $item->unread_count])
                            href="{{ route('chat.show', $item) }}" data-no-ajax="true"
                            @if ($isCurrent) aria-current="page" @endif>
                            <span class="chat-avatar" data-tone="{{ $item->id % 4 }}" aria-hidden="true">{{ $initialsFor($contactName) }}</span>
                            <span class="chat-thread-info">
                                <strong class="chat-thread-name">{{ $contactName }}</strong>
                                <span class="chat-thread-room">{{ $item->room?->name ?? 'Phòng trọ' }}</span>
                                <span class="chat-thread-preview">
                                    @if ($latestMessage)
                                        @if ($latestMessage->sender_id === $user->id)Bạn: @endif{{ $latestMessage->body }}
                                    @else
                                        Chưa có tin nhắn
                                    @endif
                                </span>
                            </span>
                            <span class="chat-thread-meta">
                                @if ($latestMessage)
                                    <time datetime="{{ $latestMessage->created_at->toISOString() }}">
                                        {{ $latestMessage->created_at->isToday() ? $latestMessage->created_at->format('H:i') : $latestMessage->created_at->format('d/m') }}
                                    </time>
                                @else
                                    <time hidden></time>
                                @endif
                                @if ($item->unread_count)
                                    <span class="chat-badge" aria-label="{{ $item->unread_count }} tin chưa đọc">{{ $item->unread_count }}</span>
                                @endif
                            </span>
                        </a>
                    @empty
                        <p class="chat-list-empty">Chưa có cuộc trò chuyện nào.</p>
                    @endforelse
                </div>
            </aside>

            <section @class(['chat-main', 'chat-main-has-threads' => $conversations->isNotEmpty()]) aria-labelledby="chat-panel-title">
                @if ($conversation)
                    @php $contactName = $contactFor($conversation)?->name ?? 'Người dùng'; @endphp

                    <header class="chat-panel-header">
                        <a class="chat-back" href="{{ route('chat.index') }}" data-no-ajax="true">Danh sách</a>
                        <span class="chat-avatar" data-tone="{{ $conversation->id % 4 }}" aria-hidden="true">{{ $initialsFor($contactName) }}</span>
                        <div class="chat-panel-contact">
                            <h2 id="chat-panel-title">{{ $contactName }}</h2>
                            <p>{{ $conversation->room?->name ?? 'Phòng trọ' }}</p>
                        </div>
                    </header>

                    <div class="chat-messages" id="chat-messages" role="log" aria-label="Lịch sử tin nhắn" tabindex="0">
                        @forelse ($messages as $message)
                            <div @class(['chat-message', 'chat-message-mine' => $message->sender_id === $user->id]) data-id="{{ $message->id }}">
                                <span class="chat-message-text">{{ $message->body }}</span>
                                <time datetime="{{ $message->created_at->toISOString() }}">{{ $message->created_at->format('H:i d/m/Y') }}</time>
                            </div>
                        @empty
                            <div class="chat-empty" id="chat-history-empty">
                                <span class="chat-empty-icon" aria-hidden="true"></span>
                                <p>Gửi tin nhắn đầu tiên để bắt đầu trò chuyện.</p>
                            </div>
                        @endforelse
                    </div>

                    <div class="chat-composer">
                        <form class="chat-form" id="chat-form" data-no-ajax="true">
                            <input id="chat-input" maxlength="2000" autocomplete="off" placeholder="Nhập tin nhắn…" aria-label="Nội dung tin nhắn" required>
                            <button type="submit">Gửi</button>
                        </form>
                        <div class="chat-status" id="chat-status" role="status">Đang kết nối…</div>
                    </div>
                @else
                    <div class="chat-empty">
                        <span class="chat-empty-icon" aria-hidden="true"></span>
                        <h2 id="chat-panel-title">{{ $conversations->isEmpty() ? 'Chưa có tin nhắn' : 'Chọn một cuộc trò chuyện' }}</h2>
                        @if ($conversations->isEmpty() && $user->role === 'tenant')
                            <p>Mở một phòng bạn quan tâm để nhắn tin cho chủ trọ.</p>
                            <a class="chat-empty-link" href="{{ route('rooms.index') }}">Tìm phòng</a>
                        @elseif ($conversations->isEmpty())
                            <p>Tin nhắn từ người thuê sẽ xuất hiện ở đây.</p>
                        @else
                            <p>Chọn tên trong danh sách để đọc và trả lời tin nhắn.</p>
                        @endif
                    </div>
                @endif
            </section>
        </div>
    </div>
@endsection

@push('scripts')
    @php
        $chatConfig = [
            'userId' => $user->id,
            'conversationId' => $conversation?->id,
            'sendUrl' => $conversation ? route('chat.send', $conversation) : null,
            'readUrl' => $conversation ? route('chat.read', $conversation) : null,
            'key' => config('broadcasting.connections.reverb.key'),
            'host' => config('broadcasting.connections.reverb.options.host'),
            'port' => config('broadcasting.connections.reverb.options.port'),
            'scheme' => config('broadcasting.connections.reverb.options.scheme'),
        ];
    @endphp
    <script>window.chatConfig = @json($chatConfig);</script>
    @vite('resources/js/chat.js')
@endpush
