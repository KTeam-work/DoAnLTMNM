(() => {
    const initializedForms = new WeakSet();

    function previewAmount(digits) {
        if (!digits) return '';

        const amount = Number(digits);
        const units = [[1e9, 'tỷ'], [1e6, 'triệu'], [1e3, 'nghìn']];
        const unit = units.find(([value]) => amount >= value);
        const [divisor, label] = unit ?? [1, ''];
        const value = (amount / divisor).toLocaleString('vi-VN', { maximumFractionDigits: 2 });
        return '≈ ' + [value, label, 'đồng'].filter(Boolean).join(' ');
    }

    function initRoomAmounts() {
        document.querySelectorAll('form[data-room-amounts]').forEach(form => {
            if (initializedForms.has(form)) return;
            initializedForms.add(form);

            const price = form.elements.namedItem('price');
            const deposit = form.elements.namedItem('deposit');
            if (price.readOnly) return;

            const pricePreview = form.querySelector('[data-price-preview]');
            const depositPreview = form.querySelector('[data-deposit-preview]');
            const syncAmounts = () => {
                const previous = price.value;
                const caret = price.selectionStart;
                const digits = previous.replace(/\D/g, '').replace(/^0+(?=\d)/, '');
                const formatted = digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                if (formatted !== previous) {
                    price.value = formatted;
                    if (document.activeElement === price && caret < previous.length) {
                        const followingDigits = previous.slice(caret).replace(/\D/g, '').length;
                        let position = formatted.length;
                        let remaining = followingDigits;
                        while (position > 0 && remaining > 0) {
                            if (formatted[--position] !== '.') remaining--;
                        }
                        price.setSelectionRange(position, position);
                    }
                }
                deposit.value = formatted;
                const preview = previewAmount(digits);
                pricePreview.textContent = preview;
                depositPreview.textContent = preview;
            };

            price.addEventListener('input', syncAmounts);
            syncAmounts();
        });
    }

    document.addEventListener('DOMContentLoaded', initRoomAmounts);
    if (document.readyState !== 'loading') initRoomAmounts();
})();
