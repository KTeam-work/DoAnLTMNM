@php
    $currentUser = $user ?? auth()->user();
    $currentRole = $currentUser?->role ?? 'tenant';

    $layout = match($currentRole) {
        'owner' => 'Layout.landlord',
        'admin' => 'Layout.admin',
        default => 'Layout.tenant',
    };

    $roleLabel = match($currentRole) {
        'owner' => 'Chủ trọ',
        'admin' => 'Quản trị viên',
        default => 'Người thuê / Tìm phòng',
    };

    $roleIcon = match($currentRole) {
        'owner' => 'fa-building-user',
        'admin' => 'fa-shield-halved',
        default => 'fa-house-user',
    };

    $roleBadgeClass = match($currentRole) {
        'owner' => 'owner',
        'admin' => 'admin',
        default => 'tenant',
    };

    $dashboardRoute = match($currentRole) {
        'owner' => route('landlord.dashboard'),
        'admin' => route('admin.dashboard'),
        default => route('tenant.dashboard'),
    };

    // Danh sách câu hỏi gợi ý nhanh theo vai trò
    $suggestions = match($currentRole) {
        'owner' => [
            'Tháng này tôi đã thu được bao nhiêu tiền?',
            'Có bao nhiêu hóa đơn chưa thu và tổng tiền?',
            'Lịch xem phòng hoặc yêu cầu sửa chữa nào đang chờ?',
            'Hợp đồng nào sắp hết hạn trong 30 ngày?',
            'Tỷ lệ lấp đầy và số phòng trống hiện tại?',
        ],
        'admin' => [
            'Tổng quan người dùng, phòng và hợp đồng toàn hệ thống?',
            'Có bao nhiêu yêu cầu mở khóa đang chờ?',
            'Có bao nhiêu tin đăng chờ duyệt và báo cáo cần xử lý?',
            'Phí nền tảng đã thu và đang chờ thu là bao nhiêu?',
            'Tổng giá trị giao dịch thành công?',
        ],
        default => [
            'Tìm phòng đang đăng công khai giá dưới 3 triệu',
            'Hóa đơn gần nhất của tôi bao nhiêu và hạn thanh toán khi nào?',
            'Lịch xem phòng và hợp đồng của tôi hiện thế nào?',
            'Yêu cầu sửa chữa của tôi đang được xử lý đến đâu?',
            'Hướng dẫn so sánh phòng, thanh toán QR hoặc báo cáo tin đăng',
        ]
    };

    $welcomeDescription = match($currentRole) {
        'owner' => 'Tôi có thể tra cứu số liệu khu trọ của bạn và hướng dẫn quản lý phòng, khách thuê, hợp đồng, điện nước, hóa đơn, lịch hẹn và sửa chữa.',
        'admin' => 'Tôi có thể tra cứu thống kê toàn hệ thống và hướng dẫn quản lý tài khoản, duyệt tin đăng, xử lý báo cáo vi phạm.',
        default => 'Tôi có thể giúp tìm phòng công khai và tra cứu lịch hẹn, hợp đồng, hóa đơn, thanh toán, sửa chữa của bạn.',
    };
@endphp

@extends($layout)

@section('title', 'Trợ lý AI Trọ Ơi | Hỗ trợ 24/7')

@push('styles')
    {{-- FontAwesome Icons --}}
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    {{-- CSS riêng của Chatbot --}}
    <link rel="stylesheet" href="{{ asset('css/chatbot.css') }}">
@endpush

@section('content')
<div class="chatbot-page">
    <div class="chatbot-container">
        <div class="chatbot-card">

            {{-- =========================================================
                 CỘT TRÁI: SIDEBAR THÔNG TIN & GỢI Ý (DESKTOP)
            ========================================================== --}}
            <aside class="chatbot-sidebar">
                {{-- Thông tin Trợ lý AI --}}
                <div class="bot-brand">
                    <div class="bot-avatar-glow">
                        <div class="pulse-ring"></div>
                        <i class="fa-solid fa-robot"></i>
                    </div>
                    <div class="bot-brand-info">
                        <h4>Trọ Ơi AI <i class="fa-solid fa-sparkles" style="color: #f5c84b; font-size: 13px;"></i></h4>
                        <div class="bot-status-tag">
                            <span class="status-dot"></span> Đang trực tuyến
                        </div>
                    </div>
                </div>

                {{-- Thẻ danh tính người dùng --}}
                <div class="user-identity-card">
                    <div class="user-avatar-mini">
                        {{ strtoupper(mb_substr($currentUser?->name ?? 'U', 0, 1)) }}
                    </div>
                    <div class="user-identity-meta">
                        <div class="user-identity-name" title="{{ $currentUser?->name }}">
                            {{ $currentUser?->name ?? 'Người dùng' }}
                        </div>
                        <span class="role-badge {{ $roleBadgeClass }}">
                            <i class="fa-solid {{ $roleIcon }}"></i> {{ $roleLabel }}
                        </span>
                    </div>
                </div>

                {{-- Khối câu hỏi gợi ý thông minh --}}
                <div class="suggestions-box">
                    <div class="suggestions-title">
                        <i class="fa-regular fa-lightbulb"></i> Gợi ý câu hỏi nhanh
                    </div>
                    <div class="suggestion-list">
                        @foreach($suggestions as $item)
                            <button type="button" class="suggestion-btn" onclick="sendQuickPrompt('{{ addslashes($item) }}')">
                                <span>{{ $item }}</span>
                                <i class="fa-solid fa-chevron-right arrow"></i>
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Tiện ích chân sidebar --}}
                <div class="sidebar-footer">
                    <button type="button" class="btn-sidebar-action" id="sidebarClearBtn" onclick="confirmClearHistory()">
                        <i class="fa-regular fa-trash-can"></i> Xóa lịch sử trò chuyện
                    </button>
                    <a href="{{ $dashboardRoute }}" class="btn-sidebar-action">
                        <i class="fa-solid fa-arrow-left"></i> Quay lại trang chính
                    </a>
                </div>
            </aside>

            {{-- =========================================================
                 CỘT PHẢI: KHUNG TRÒ CHUYỆN CHÍNH
            ========================================================== --}}
            <section class="chatbot-main">
                {{-- Header của Khung Chat --}}
                <div class="chat-main-header">
                    <div class="chat-header-title">
                        <div>
                            <h3>Trợ lý Trọ Ơi AI</h3>
                            <p>Sẵn sàng giải đáp thắc mắc 24/7</p>
                        </div>
                    </div>
                    <div class="chat-header-actions">
                        <button type="button" class="btn-clear-chat" onclick="confirmClearHistory()" title="Bắt đầu cuộc trò chuyện mới">
                            <i class="fa-regular fa-trash-can"></i> Xóa đoạn chat
                        </button>
                    </div>
                </div>

                {{-- Khu vực hiển thị tin nhắn --}}
                <div class="chat-messages" id="chatBox">
                    {{-- Thẻ chào mừng mặc định --}}
                    <div class="welcome-card" id="welcomeCard">
                        <div class="welcome-header">
                            <div class="bot-avatar-glow" style="width: 42px; height: 42px; font-size: 20px;">
                                <i class="fa-solid fa-robot"></i>
                            </div>
                            <div>
                                <h5>Xin chào {{ $currentUser?->name ?? 'bạn' }}! 👋</h5>
                                <div style="font-size: 13px; color: var(--muted, #78837e);">
                                    {{ $welcomeDescription }}
                                </div>
                            </div>
                        </div>

                        <p style="font-size: 13.5px; color: #475569; margin: 0 0 10px;">
                            Hãy hỏi về chức năng hoặc số liệu liên quan đến vai trò của bạn. Tôi chỉ tư vấn và tra cứu dữ liệu được phép, không tự thực hiện thao tác thay bạn.
                        </p>

                        <div class="welcome-chips">
                            @foreach(array_slice($suggestions, 0, 4) as $chip)
                                <button type="button" class="welcome-chip-btn" onclick="sendQuickPrompt('{{ addslashes($chip) }}')">
                                    ✨ {{ $chip }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    {{-- Typing Indicator (Hiển thị khi AI đang suy nghĩ) --}}
                    <div class="chat-msg-row bot typing-indicator-row" id="typingIndicator">
                        <div class="msg-avatar">
                            <i class="fa-solid fa-robot"></i>
                        </div>
                        <div class="msg-content-wrap">
                            <div class="typing-bubble">
                                <div class="typing-dots">
                                    <span class="typing-dot"></span>
                                    <span class="typing-dot"></span>
                                    <span class="typing-dot"></span>
                                </div>
                                <span class="typing-text">Trọ Ơi AI đang soạn câu trả lời...</span>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Thanh cuộn ngang các câu hỏi gợi ý nhanh (Nổi ngay trên thanh nhập) --}}
                <div class="quick-chips-bar">
                    @foreach($suggestions as $chip)
                        <button type="button" class="chip-pill" onclick="sendQuickPrompt('{{ addslashes($chip) }}')">
                            💡 {{ $chip }}
                        </button>
                    @endforeach
                </div>

                {{-- Khung nhập tin nhắn --}}
                <div class="chat-input-area">
                    <form id="chatForm" class="chat-input-form" data-no-ajax="true" action="javascript:void(0)" onsubmit="handleFormSubmit(event)">
                        <textarea
                            id="messageInput"
                            class="chat-textarea"
                            placeholder="Nhập câu hỏi của bạn tại đây... (Nhấn Enter để gửi, Shift+Enter xuống dòng)"
                            rows="1"
                            required
                        ></textarea>

                        <button type="submit" id="sendBtn" class="btn-send-msg" title="Gửi tin nhắn">
                            <i class="fa-solid fa-paper-plane"></i>
                        </button>
                    </form>

                    <div class="chat-disclaimer">
                        <span><i class="fa-solid fa-shield-halved"></i> Phân quyền an toàn theo tài khoản</span>
                        <span>Nhấn <strong>Enter</strong> để gửi</span>
                    </div>
                </div>
            </section>

        </div>
    </div>
</div>

<script>
(function() {
    const STORAGE_KEY = 'tro_oi_chat_history_{{ $currentRole }}_{{ $currentUser?->id ?? "guest" }}';

    function getElements() {
        return {
            chatBox: document.getElementById('chatBox'),
            messageInput: document.getElementById('messageInput'),
            sendBtn: document.getElementById('sendBtn'),
            typingIndicator: document.getElementById('typingIndicator'),
            welcomeCard: document.getElementById('welcomeCard'),
            chatForm: document.getElementById('chatForm')
        };
    }

    function scrollToBottom() {
        const { chatBox } = getElements();
        if (!chatBox) return;
        setTimeout(() => {
            chatBox.scrollTop = chatBox.scrollHeight;
        }, 50);
    }

    function getCurrentTime() {
        const now = new Date();
        return now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0');
    }

    function formatMarkdown(rawText) {
        if (!rawText) return '';
        let text = rawText
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');

        text = text.replace(/^### (.*$)/gim, '<h6>$1</h6>');
        text = text.replace(/^## (.*$)/gim, '<h5>$1</h5>');
        text = text.replace(/^# (.*$)/gim, '<h4>$1</h4>');
        text = text.replace(/\*\*(.*?)\*\*/gim, '<strong>$1</strong>');
        text = text.replace(/\*(.*?)\*/gim, '<em>$1</em>');
        text = text.replace(/^---+$/gim, '<hr style="border:0; border-top:1px solid rgba(32,88,79,0.15); margin:12px 0;">');
        text = text.replace(/^\s*[\*\-]\s+(.*$)/gim, '<li>$1</li>');
        text = text.replace(/(<li>.*<\/li>)/gim, '<ul>$1</ul>');
        text = text.replace(/<\/ul>\s*<ul>/gim, '');
        text = text.replace(/\n/gim, '<br>');
        return text;
    }

    function appendMessage(role, content, time = null, save = true) {
        const { chatBox, typingIndicator, welcomeCard } = getElements();
        if (!chatBox) return;

        const timeStr = time || getCurrentTime();
        if (welcomeCard) welcomeCard.style.display = 'none';

        const row = document.createElement('div');
        row.className = `chat-msg-row ${role}`;
        const avatarIcon = role === 'user' ? '{{ strtoupper(mb_substr($currentUser?->name ?? "U", 0, 1)) }}' : '<i class="fa-solid fa-robot"></i>';
        const bubbleContent = role === 'bot' ? formatMarkdown(content) : document.createTextNode(content).textContent;

        row.innerHTML = `
            <div class="msg-avatar">${avatarIcon}</div>
            <div class="msg-content-wrap">
                <div class="msg-bubble">${bubbleContent}</div>
                <div class="msg-time">${timeStr}</div>
            </div>
        `;

        if (typingIndicator) {
            chatBox.insertBefore(row, typingIndicator);
        } else {
            chatBox.appendChild(row);
        }
        scrollToBottom();

        if (save) {
            saveMessageToHistory(role, content, timeStr);
        }
    }

    function saveMessageToHistory(role, content, time) {
        try {
            const history = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
            history.push({ role, content, time });
            localStorage.setItem(STORAGE_KEY, JSON.stringify(history));
        } catch (e) {
            console.error('Không thể lưu lịch sử chat:', e);
        }
    }

    function loadHistory() {
        try {
            const history = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
            if (history.length > 0) {
                const { welcomeCard } = getElements();
                if (welcomeCard) welcomeCard.style.display = 'none';
                history.forEach(item => {
                    appendMessage(item.role, item.content, item.time, false);
                });
            }
        } catch (e) {
            console.error('Không thể tải lịch sử chat:', e);
        }
    }

    window.confirmClearHistory = function() {
        if (confirm('Bạn có chắc chắn muốn xóa toàn bộ đoạn hội thoại này để bắt đầu lại không?')) {
            localStorage.removeItem(STORAGE_KEY);
            const rows = document.querySelectorAll('.chat-msg-row:not(.typing-indicator-row)');
            rows.forEach(r => r.remove());
            const { welcomeCard } = getElements();
            if (welcomeCard) welcomeCard.style.display = 'block';
            scrollToBottom();
        }
    };

    window.sendQuickPrompt = function(promptText) {
        if (!promptText) return;
        const { messageInput } = getElements();
        if (messageInput) {
            messageInput.value = '';
            messageInput.style.height = 'auto';
        }
        window.sendMessageToServer(promptText);
    };

    window.handleFormSubmit = function(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        const { messageInput } = getElements();
        if (!messageInput) return;

        const message = messageInput.value.trim();
        if (!message) return;

        messageInput.value = '';
        messageInput.style.height = 'auto';
        window.sendMessageToServer(message);
    };

    window.sendMessageToServer = async function(message) {
        if (!message) return;
        const { messageInput, sendBtn, typingIndicator } = getElements();

        appendMessage('user', message);

        if (messageInput) messageInput.disabled = true;
        if (sendBtn) {
            sendBtn.disabled = true;
            sendBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
        }
        if (typingIndicator) typingIndicator.style.display = 'flex';
        scrollToBottom();

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
                || '{{ csrf_token() }}';

            const response = await fetch("{{ route('chatbot.send') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ message: message })
            });

            const data = await response.json();

            if (typingIndicator) typingIndicator.style.display = 'none';

            if (data.success && data.reply) {
                appendMessage('bot', data.reply);
            } else {
                appendMessage('bot', data.message || '⚠️ Hệ thống hiện đang bảo trì hoặc gặp sự cố kết nối. Vui lòng thử lại sau.');
            }

        } catch (err) {
            console.error('Chatbot API Error:', err);
            if (typingIndicator) typingIndicator.style.display = 'none';
            appendMessage('bot', '⚠️ Không thể kết nối với máy chủ. Vui lòng kiểm tra lại kết nối mạng hoặc thử lại sau giây lát.');
        } finally {
            if (messageInput) {
                messageInput.disabled = false;
                messageInput.focus();
            }
            if (sendBtn) {
                sendBtn.disabled = false;
                sendBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i>';
            }
            scrollToBottom();
        }
    };

    function setupChatbot() {
        const { messageInput } = getElements();
        if (!messageInput) return;

        messageInput.oninput = function() {
            this.style.height = 'auto';
            this.style.height = (this.scrollHeight) + 'px';
            this.style.overflowY = this.scrollHeight > 120 ? 'auto' : 'hidden';
        };

        messageInput.onkeydown = function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                window.handleFormSubmit(e);
            }
        };

        loadHistory();
        messageInput.focus();
    }

    // Khởi chạy ngay lập tức và khi DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupChatbot);
    } else {
        setupChatbot();
    }
})();
</script>
@endsection
