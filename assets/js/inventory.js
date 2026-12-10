// Inventory list: keeps the filter form in step with the tab, summary card and sort that were chosen inside the results.
// Tabs, cards, sort headers and pagination are links loaded in place by Live Search (app.js, data-live-page); after each
// update the results report their state in [data-inventory-state], which is copied into the form's fields here, so typing
// a search or changing a filter keeps the chosen tab, card and sort. Without JavaScript every link is a normal page load.
(() => {
    const form = document.querySelector('[data-inventory-form]');
    if (!form) return;
    const field = (name) => form.querySelector(`[data-inventory-field="${name}"]`);

    const sync = (scope) => {
        const source = scope.querySelector('[data-inventory-state]');
        if (!source) return;
        let state;
        try { state = JSON.parse(source.dataset.inventoryState); } catch (error) { return; }
        ['type', 'expiring', 'sort', 'dir', 'status'].forEach((name) => {
            const input = field(name);
            if (input && typeof state[name] === 'string') input.value = state[name];
        });
    };

    document.addEventListener('live-search:updated', (event) => sync(event.target));

    // Reset clears the hidden tab/card/sort fields too (app.js clears only the visible fields); runs before app.js's handler.
    form.addEventListener('click', (event) => {
        if (!event.target.closest('[data-live-reset]')) return;
        ['type', 'expiring', 'sort', 'dir'].forEach((name) => { const input = field(name); if (input) input.value = ''; });
    }, true);
})();

// Physical Count (inventory_count.php): shows the difference as soon as a counted quantity is typed and marks rows that
// differ; Enter moves to the next item's Counted box instead of submitting the form (Save Progress stays a click).
(() => {
    const form = document.querySelector('[data-count-form]');
    if (!form) return;
    const inputs = Array.from(form.querySelectorAll('[data-count-input]'));
    const update = (input) => {
        const row = input.closest('[data-count-line]');
        const cell = row && row.querySelector('[data-count-diff]');
        if (!cell) return;
        const value = input.value.trim();
        const system = Number(row.dataset.system || 0);
        const difference = /^\d+$/.test(value) ? Number(value) - system : null;
        cell.textContent = difference === null ? '—' : (difference === 0 ? '0' : `${difference > 0 ? '+' : '−'}${Math.abs(difference).toLocaleString()}`);
        cell.classList.toggle('is-up', difference !== null && difference > 0);
        cell.classList.toggle('is-down', difference !== null && difference < 0);
        row.classList.toggle('inventory-row-attention', difference !== null && difference !== 0);
    };
    inputs.forEach((input, index) => {
        input.addEventListener('input', () => update(input));
        input.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            const next = inputs[index + 1];
            if (next) { next.focus(); next.select(); }
        });
    });
})();

// Borrower's Slip (inventory_slip_form.php): choosing an item fills in its usual condition and limits the quantity to
// the pieces on hand. Delegated, so rows added with "+ Add another item" work too. The server checks everything again.
(() => {
    document.addEventListener('change', (event) => {
        const select = event.target.closest('[data-slip-item]');
        if (!select) return;
        const row = select.closest('[data-repeat-row]');
        const option = select.selectedOptions[0];
        if (!row || !option || option.value === '') return;
        const condition = row.querySelector('[data-slip-condition]');
        if (condition && option.dataset.condition) condition.value = option.dataset.condition;
        const quantity = row.querySelector('[data-slip-quantity]');
        if (quantity && option.dataset.available) quantity.max = option.dataset.available;
    });
})();
