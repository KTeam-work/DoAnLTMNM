document.addEventListener('input', (event) => {
    const input = event.target;
    if (!input.matches('input[data-service-price]') || event.isComposing) return;

    let value = input.value;
    if (event.inputType === 'insertFromPaste' && /^\d+\.\d{1,2}$/.test(value)) {
        value = value.replace('.', ',');
    }
    if (!/^[\d.]*(,\d{0,2})?$/.test(value)) return;

    const cursor = input.selectionStart;
    const digitsBeforeCursor = value.slice(0, cursor).replace(/\./g, '').length;
    const [whole, fraction] = value.split(',');
    const grouped = whole.replace(/\./g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    const formatted = fraction === undefined ? grouped : grouped + ',' + fraction;
    if (formatted === input.value) return;

    input.value = formatted;
    let position = 0;
    let remaining = digitsBeforeCursor;
    while (position < formatted.length && remaining > 0) {
        if (formatted[position] !== '.') remaining--;
        position++;
    }
    input.setSelectionRange(position, position);
});
