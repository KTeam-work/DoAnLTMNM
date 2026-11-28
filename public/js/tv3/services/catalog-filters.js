(() => {
    function normalize(text) {
        return text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/đ/g, 'd').trim();
    }

    function filterCatalog(catalog) {
        const query = normalize(catalog.querySelector('[data-catalog-search]').value);
        const status = catalog.querySelector('[data-catalog-status][aria-pressed="true"]').dataset.catalogStatus;
        const items = catalog.querySelectorAll('[data-catalog-item]');
        let found = false;

        items.forEach(item => {
            const statusMatches = !status || item.dataset.status === status;
            const textMatches = normalize(item.dataset.catalogItem).includes(query);
            item.hidden = !statusMatches || !textMatches;
            if (!item.hidden) found = true;
        });

        const empty = catalog.querySelector('[data-catalog-empty]');
        if (empty) empty.hidden = items.length === 0 || found;
    }

    document.addEventListener('input', event => {
        if (!event.target.matches('[data-catalog-search]')) return;

        filterCatalog(event.target.closest('[data-catalog-filter]'));
    });

    document.addEventListener('click', event => {
        const button = event.target.closest('[data-catalog-status]');
        if (!button) return;

        const catalog = button.closest('[data-catalog-filter]');
        catalog.querySelectorAll('[data-catalog-status]').forEach(tab => {
            tab.classList.toggle('active', tab === button);
            tab.setAttribute('aria-pressed', String(tab === button));
        });
        filterCatalog(catalog);
    });
})();
