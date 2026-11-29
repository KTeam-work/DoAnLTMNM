@if(!request()->routeIs('chatbot.*'))
<link rel="stylesheet" href="{{ asset('css/ai-chat-widget.css') }}?v={{ filemtime(public_path('css/ai-chat-widget.css')) }}">
<div class="ai-widget" data-url="{{ route('chatbot.send') }}" data-storage="tro_oi_chat_history_{{ auth()->user()?->role ?? 'tenant' }}_{{ auth()->id() ?? 'guest' }}">
    <section class="ai-widget-panel" id="ai-widget-panel" aria-label="Trợ lý Trọ Ơi" hidden>
        <header class="ai-widget-header"><div><strong>Trợ lý Trọ Ơi</strong><span>Hỗ trợ bạn mỗi ngày</span></div><button type="button" class="ai-widget-close" aria-label="Đóng trò chuyện">×</button></header>
        <div class="ai-widget-messages" role="log" aria-live="polite"><div class="ai-widget-welcome">Xin chào! Bạn cần mình hỗ trợ gì hôm nay?</div></div>
        <div class="ai-widget-status" aria-live="polite" hidden><span>Trợ lý đang trả lời</span><span class="ai-widget-dots" aria-hidden="true"><i></i><i></i><i></i></span></div>
        <form class="ai-widget-form"><label class="visually-hidden" for="ai-widget-input">Tin nhắn</label><input id="ai-widget-input" type="text" maxlength="2000" placeholder="Nhập câu hỏi của bạn..." required><button type="submit" aria-label="Gửi tin nhắn"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 11.5 21 3l-5.5 18-3.6-7.2L3 11.5Zm8.9 2.3L21 3" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg></button></form>
    </section>
    <button class="ai-widget-launch" type="button" aria-label="Mở trợ lý AI" aria-expanded="false" aria-controls="ai-widget-panel"><span><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20.5 11.5c0 4.3-3.8 7.5-8.5 7.5-1 0-2-.1-2.9-.4L5 20l.9-3.7a7.1 7.1 0 0 1-2.4-4.8C3.5 7.2 7.3 4 12 4s8.5 3.2 8.5 7.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg></span></button>
</div>
<script src="{{ asset('js/ai-chat-widget.js') }}" defer></script>
@endif
