if (!window.vndInputBound) {
    window.vndInputBound = true;
    document.addEventListener('input', event => {
        const input = event.target;
        if (!input.matches('[data-vnd-input]')) return;
        const digits = input.value.replace(/\D/g, '');
        input.value = digits ? digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.') : '';
    });
}
