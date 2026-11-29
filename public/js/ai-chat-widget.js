(() => {
    const widget = document.querySelector('.ai-widget');
    if (!widget) return;
    const panel = widget.querySelector('.ai-widget-panel');
    const launch = widget.querySelector('.ai-widget-launch');
    const form = widget.querySelector('form');
    const input = form.querySelector('input');
    const send = form.querySelector('button');
    const messages = widget.querySelector('.ai-widget-messages');
    const status = widget.querySelector('.ai-widget-status');
    const append = (role, content) => {
        const item = document.createElement('div');
        item.className = `ai-widget-message ${role}`;
        item.textContent = content;
        messages.appendChild(item);
        messages.scrollTop = messages.scrollHeight;
    };
    const history = () => { try { return JSON.parse(localStorage.getItem(widget.dataset.storage) || '[]'); } catch (_) { return []; } };
    const save = (role, content) => { try { const items = history(); items.push({role, content, time: new Date().toLocaleTimeString('vi-VN', {hour: '2-digit', minute: '2-digit'})}); localStorage.setItem(widget.dataset.storage, JSON.stringify(items)); } catch (_) {} };
    history().forEach(item => { if ((item.role === 'user' || item.role === 'bot') && typeof item.content === 'string') append(item.role, item.content); });
    let closeTimer;
    const toggle = (open) => {
        clearTimeout(closeTimer);
        launch.setAttribute('aria-expanded', String(open));
        if (open) {
            panel.hidden = false;
            requestAnimationFrame(() => panel.classList.add('is-open'));
            input.focus();
        } else {
            panel.classList.remove('is-open');
            closeTimer = setTimeout(() => { panel.hidden = true; }, 220);
        }
    };
    launch.addEventListener('click', () => toggle(panel.hidden));
    widget.querySelector('.ai-widget-close').addEventListener('click', () => { toggle(false); launch.focus(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const message = input.value.trim();
        if (!message) return;
        input.value = ''; append('user', message); save('user', message);
        input.disabled = send.disabled = true; status.hidden = false;
        try {
            const response = await fetch(widget.dataset.url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''}, body: JSON.stringify({message})});
            const data = await response.json();
            const reply = data.success && data.reply ? data.reply : (data.message || 'Không thể trả lời lúc này. Vui lòng thử lại.');
            append('bot', reply); save('bot', reply);
        } catch (_) { append('bot', 'Không thể kết nối. Vui lòng thử lại sau.'); }
        finally { status.hidden = true; input.disabled = send.disabled = false; if (!panel.hidden) input.focus(); }
    });
})();
