// Add / Edit Inventory Item: the Type follows the category (Supplies: Supply; Furniture, IT Equipment…: Equipment), so
// it is asked only for a category of both kinds (Medical) — or for every category before the migration
// 20261213_inventory_category_type. An item kept in its category keeps its own type. Fields for one kind only are
// shown for that kind: Supply shows Used for Relief & Assistance, Reorder level and Expiry date; Equipment shows the
// Custodian and Serial number. Hidden fields keep their values (the server ignores the supply ones for equipment).
(() => {
    const form = document.querySelector('[data-inv-item-form]');
    if (!form) return;
    const category = form.querySelector('[data-inv-category]');
    const type = form.querySelector('#item_type');
    const typeField = form.querySelector('[data-inv-type-field]');
    const note = form.querySelector('[data-inv-kind-note]');
    const status = form.querySelector('#status');
    const lowStock = status ? status.querySelector('option[value="low_stock"]') : null;
    if (!category || !type || !typeField) return;
    const ready = form.dataset.invReady === '1';
    const startCategory = form.dataset.invCategory || '';
    const startType = form.dataset.invType || '';
    const notes = {
        supply: 'Supply: used up and given out (e.g. rice, bond paper).',
        equipment: 'Equipment: kept, reused and can be borrowed (e.g. chairs, radios).',
    };

    const sync = (categoryChanged) => {
        const option = category.selectedOptions[0];
        const chosen = Boolean(option && option.value !== '');
        const kind = chosen ? (option.dataset.kind || '') : '';
        const kept = startCategory !== '' && category.value === startCategory && startType !== kind;
        let ask = !ready;
        if (ready && chosen) {
            if (kind !== '' && !kept) type.value = kind;
            else {
                ask = true;
                // A category of both kinds: choose again, unless this is the item's own category.
                if (categoryChanged) type.value = category.value === startCategory ? startType : '';
            }
        }
        if (ready && !chosen && categoryChanged) type.value = '';
        typeField.hidden = !ask;
        if (note) note.textContent = ready && chosen && !ask ? (notes[kind] || '') : '';

        const now = type.value;
        form.querySelectorAll('[data-inv-for]').forEach((field) => { field.hidden = field.dataset.invFor !== now; });
        if (lowStock) {
            lowStock.hidden = now === 'equipment';
            lowStock.disabled = now === 'equipment';
            if (now === 'equipment' && status.value === 'low_stock') status.value = 'available';
        }
    };
    category.addEventListener('change', () => sync(true));
    type.addEventListener('change', () => sync(false));
    sync(false);
})();
