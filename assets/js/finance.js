// Financial Management pages.
// List: tabs, sort headers and pagination are links loaded in place by Live Search (app.js, data-live-page); after each
// update the results report the chosen tab and sort in [data-fin-state], which is copied into the filter form's hidden
// fields, so typing a search keeps them. Forms: the check number is shown only for Check payments, the OR number is
// hidden for allotments (NTA numbers are automatic), and a transaction can be linked to a resident found by name
// (in its own field; choosing a resident fills in the payor / payee name).
// Without JavaScript every link is a normal page load, and the server validates everything again on save.
(() => {
    const form = document.querySelector('[data-fin-form]');
    if (form) {
        const field = (name) => form.querySelector(`[data-fin-field="${name}"]`);
        document.addEventListener('live-search:updated', (event) => {
            const source = event.target.querySelector('[data-fin-state]');
            if (!source) return;
            let state;
            try { state = JSON.parse(source.dataset.finState); } catch (error) { return; }
            ['tab', 'sort', 'dir'].forEach((name) => { const input = field(name); if (input && typeof state[name] === 'string') input.value = state[name]; });
        });
        // Reset also clears the hidden tab and sort fields (app.js clears only the visible fields); runs before app.js's handler.
        form.addEventListener('click', (event) => {
            if (!event.target.closest('[data-live-reset]')) return;
            ['tab', 'sort', 'dir'].forEach((name) => { const input = field(name); if (input) input.value = ''; });
        }, true);
    }

    // Year / period pickers submit on change (the Show button remains for keyboard users and without JavaScript).
    document.querySelectorAll('[data-fin-autosubmit]').forEach((select) => {
        select.addEventListener('change', () => select.form.submit());
        const button = select.form.querySelector('[data-fin-autosubmit-button]');
        if (button) button.hidden = true;
    });

    // Shows a block only while a condition holds; hidden fields are disabled so they are not sent.
    const toggle = (block, shown) => {
        if (!block) return;
        block.hidden = !shown;
        block.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
    };

    // Check number only for Check payments (collection form and release form). data-fin-check-modes lists the modes that
    // show it (e.g. "check bank_transfer" for a check number or bank transfer reference); the default is Check only.
    document.querySelectorAll('[data-fin-mode]').forEach((mode) => {
        const scope = mode.closest('form');
        const check = scope.querySelector('[data-fin-check]');
        const modes = (check?.dataset.finCheckModes || 'check').split(' ');
        const sync = () => toggle(check, modes.includes(mode.value));
        mode.addEventListener('change', sync);
        sync();
    });

    // Amount fields accept numbers only: digits, commas, one decimal point and up to two decimals (letters and other
    // characters are removed as they are typed or pasted). data-fin-amount="signed" also allows a leading minus sign.
    document.querySelectorAll('[data-fin-amount]').forEach((input) => {
        const signed = input.dataset.finAmount === 'signed';
        const clean = (value) => {
            const negative = signed && value.trimStart().startsWith('-');
            let text = value.replace(/[^\d.,]/g, '');
            const dot = text.indexOf('.');
            if (dot !== -1) text = text.slice(0, dot + 1) + text.slice(dot + 1).replace(/[.,]/g, '').slice(0, 2);
            return (negative ? '-' : '') + text;
        };
        // data-fin-max (optional): the highest amount allowed; the browser blocks submitting a larger amount.
        const maxOf = () => (input.dataset.finMax ? Number(input.dataset.finMax) : null);
        const checkMax = (typing = true) => {
            const max = maxOf();
            const value = Number(input.value.replace(/,/g, ''));
            const over = max !== null && input.value !== '' && Number.isFinite(value) && value > max;
            input.setCustomValidity(over ? `A collection can be at most ₱${max.toLocaleString('en-PH', { minimumFractionDigits: 2 })}.` : '');
            if (over || typing) input.classList.toggle('is-invalid', over);   // on page load, keep the server's error styling
        };
        input.addEventListener('input', () => {
            const cleaned = clean(input.value);
            if (cleaned !== input.value) {
                const caret = Math.max(0, (input.selectionStart ?? input.value.length) - (input.value.length - cleaned.length));
                input.value = cleaned;
                try { input.setSelectionRange(caret, caret); } catch (error) { /* some input types have no caret */ }
            }
            checkMax();
            if (input.validationMessage) input.reportValidity();
        });
        if (input.value !== '') input.value = clean(input.value);
        if (maxOf() !== null && input.value !== '') checkMax(false);
    });

    const recordForm = document.querySelector('[data-fin-record-form]');
    if (!recordForm) return;

    // OR number for ordinary collections; allotments get an NTA number automatically.
    const category = recordForm.querySelector('[data-fin-category]');
    const orBlock = recordForm.querySelector('[data-fin-or]');
    const ntaBlock = recordForm.querySelector('[data-fin-nta]');
    // Allotments (the NTA share) are credited straight to the bank: choosing one selects "Direct bank deposit" unless the
    // Treasurer already chose how this collection was received (the value differs from the one set here last; after a
    // submitted form, data-fin-mode-chosen keeps the Treasurer's choice).
    const receivedMode = recordForm.querySelector('select[data-fin-mode]');
    let autoMode = receivedMode && !receivedMode.dataset.finModeChosen ? receivedMode.value : null;
    if (category && orBlock && ntaBlock) {
        const sync = (event) => {
            const allotment = category.selectedOptions[0]?.dataset.allotment === '1';
            toggle(orBlock, !allotment);
            ntaBlock.hidden = !allotment;
            if (event && receivedMode && autoMode !== null && receivedMode.value === autoMode && receivedMode.querySelector('option[value="bank_transfer"]')) {
                receivedMode.value = allotment ? 'bank_transfer' : 'cash';
                autoMode = receivedMode.value;
                receivedMode.dispatchEvent(new Event('change'));
            }
        };
        category.addEventListener('change', sync);
        sync();
    }

    // Collections of ₱10,000 or more (except allotments and donations, data-unlimited on the option) show an "I checked
    // it: ₱… is the correct amount" tick that must be ticked before posting, to catch typing errors such as an extra
    // zero. Changing the amount clears the tick, so the new amount is confirmed again. The server checks it too.
    const confirmBox = recordForm.querySelector('[data-fin-amount-confirm]');
    const confirmAmount = recordForm.querySelector('[data-fin-confirm-from]');
    if (category && confirmBox && confirmAmount) {
        const tick = confirmBox.querySelector('input[name="confirm_amount"]');
        const shown = confirmBox.querySelector('[data-fin-amount-confirm-value]');
        const from = Math.round(Number(confirmAmount.dataset.finConfirmFrom) * 100);
        const syncConfirm = (initial = false) => {
            const unlimited = category.selectedOptions[0]?.dataset.unlimited === '1';
            const value = Number(confirmAmount.value.replace(/,/g, ''));
            const cents = Number.isFinite(value) ? Math.round(value * 100) : 0;
            const show = !unlimited && cents > 0 && cents >= from;
            const text = show ? `₱${(cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : '';
            if (!initial && (!show || text !== shown.textContent)) tick.checked = false;   // a new amount is confirmed again
            shown.textContent = text;
            confirmBox.hidden = !show;
            tick.required = show;
        };
        confirmAmount.addEventListener('input', () => syncConfirm());
        category.addEventListener('change', () => syncConfirm());
        syncConfirm(true);
    }

    // Category: type to see matching categories and pick one. When nothing matches, the Treasurer can add what was typed
    // as a new category in one click ("+ Add "…" as a new category"; finance_category_add.php checks it again and returns
    // it); it is added and selected without leaving the form. The real <select> stays in the form (hidden) and is what is
    // submitted. Without JavaScript the ordinary dropdown is shown instead.
    const combo = recordForm.querySelector('[data-fin-category-combo]');
    if (category && combo) {
        const canAdd = combo.dataset.canAdd === '1';
        const label = recordForm.querySelector('label[for="category_id"]');
        const input = document.createElement('input');
        input.type = 'text';
        input.id = 'category_search';
        input.className = 'form-select fin-combo-input';
        input.autocomplete = 'off';
        input.maxLength = 80;
        input.placeholder = canAdd ? 'Type to search or add a category' : 'Type to search categories';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', 'category_suggestions');
        input.dataset.summarySkip = '';
        if (category.classList.contains('is-invalid')) input.classList.add('is-invalid');
        const list = document.createElement('div');
        list.id = 'category_suggestions';
        list.className = 'case-lookup-results fin-dropdown fin-combo-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        const error = document.createElement('div');
        error.className = 'invalid-feedback d-block';
        error.hidden = true;
        category.hidden = true;
        category.required = false;
        category.tabIndex = -1;
        combo.append(input, list, error);
        if (label) label.htmlFor = 'category_search';

        const clean = (text) => text.replace(/\s+/g, ' ').trim();
        const options = () => [...category.options].filter((option) => option.value !== '');
        const nameOf = (option) => clean(option.textContent);
        let active = -1;
        let busy = false;
        const showError = (text) => { error.textContent = text; error.hidden = !text; input.classList.toggle('is-invalid', Boolean(text)); };
        const validity = () => input.setCustomValidity(category.value !== '' ? '' : (clean(input.value) === '' ? 'Select a category.' : 'Choose a category from the suggestions' + (canAdd ? ', or add it as a new category.' : '.')));
        const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; };
        const items = () => [...list.querySelectorAll('.case-lookup-option')];
        const highlight = (index) => {
            const all = items();
            active = all.length ? (index + all.length) % all.length : -1;
            all.forEach((item, i) => { item.classList.toggle('is-active', i === active); item.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
            if (active >= 0) all[active].scrollIntoView({ block: 'nearest' });
        };
        const choose = (option) => {
            category.value = option.value;
            input.value = nameOf(option);
            showError('');
            validity();
            close();
            category.dispatchEvent(new Event('change', { bubbles: true }));
        };
        const addNew = async (name) => {
            if (busy) return;
            busy = true;
            showError('');
            try {
                const body = new FormData();
                body.append('csrf_token', recordForm.querySelector('input[name="csrf_token"]').value);
                body.append('type', combo.dataset.type);
                body.append('name', name);
                const response = await fetch(combo.dataset.addEndpoint, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = await response.json().catch(() => ({}));
                if (!response.ok || !data.id) { close(); showError(data.error || 'The category could not be added. Please try again.'); input.focus(); return; }
                let option = options().find((item) => item.value === String(data.id));
                if (!option) {
                    option = new Option(data.name, String(data.id));
                    option.dataset.allotment = String(data.allotment || 0);
                    category.add(option);
                }
                choose(option);
            } catch (exception) {
                close();
                showError('The category could not be added. Check the connection and try again.');
            } finally {
                busy = false;
            }
        };
        const option = (title, meta, onPick, extra) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.tabIndex = -1;
            button.className = 'case-lookup-option' + (extra ? ` ${extra}` : '');
            button.setAttribute('role', 'option');
            const strong = document.createElement('strong');
            strong.textContent = title;
            button.append(strong);
            if (meta) { const span = document.createElement('span'); span.textContent = meta; button.append(span); }
            button.addEventListener('pointerdown', (event) => event.preventDefault());   // keep the focus in the input
            button.addEventListener('click', onPick);
            return button;
        };
        const render = (showAll) => {
            const term = clean(input.value).toLowerCase();
            const all = options();
            const matches = showAll || term === '' ? all : all.filter((item) => nameOf(item).toLowerCase().includes(term));
            const exact = all.some((item) => nameOf(item).replace(/ \(inactive\)$/, '').toLowerCase() === term);
            const children = matches.map((item) => option(nameOf(item), '', () => choose(item)));
            const typed = clean(input.value);
            if (canAdd && typed.length >= 2 && !exact) {
                children.push(option(`+ Add "${typed}" as a new category`, combo.dataset.type === 'income' ? 'New collection (income) category' : 'New disbursement (expense) category', () => addNew(typed), 'fin-combo-add'));
            }
            if (children.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'case-lookup-empty';
                empty.textContent = typed.length < 2 && canAdd ? 'Type at least 2 letters to add a new category.' : 'No category matches.';
                children.push(empty);
            }
            list.replaceChildren(...children);
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            // Opening the list on a chosen category marks it; while typing, the first suggestion is ready for Enter.
            highlight(showAll && category.value !== '' ? matches.findIndex((item) => item.value === category.value) : (term === '' ? -1 : 0));
        };

        input.value = category.value !== '' && category.selectedOptions[0] ? nameOf(category.selectedOptions[0]) : '';
        validity();
        input.addEventListener('focus', () => render(category.value !== ''));
        input.addEventListener('click', () => { if (list.hidden) render(category.value !== ''); });
        input.addEventListener('input', () => {
            showError('');
            if (category.value !== '') { category.value = ''; category.dispatchEvent(new Event('change', { bubbles: true })); }
            validity();
            render(false);
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) render(false);
                highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
            } else if (event.key === 'Enter') {
                if (!list.hidden && active >= 0) { event.preventDefault(); items()[active].click(); }
                else if (category.value === '') event.preventDefault();   // never submit the record with no category chosen
            } else if (event.key === 'Escape') {
                close();
            }
        });
        // Leaving the field: an exact name is chosen for the user; anything else stays unselected (and is flagged on save).
        input.addEventListener('blur', () => {
            window.setTimeout(() => {
                if (busy) return;
                close();
                if (category.value === '') {
                    const typed = clean(input.value).toLowerCase();
                    const match = options().find((item) => nameOf(item).replace(/ \(inactive\)$/, '').toLowerCase() === typed);
                    if (match) choose(match);
                }
            }, 120);
        });
        input.addEventListener('invalid', () => { if (category.value === '') input.classList.add('is-invalid'); });
    }

    // Payee TIN (disbursements): digits only, dashes added every three digits (123-456-789-000), 9 to 12 digits.
    const tin = recordForm.querySelector('[data-fin-tin]');
    if (tin) {
        const message = 'Enter a TIN of 9 to 12 digits, for example 123-456-789-000, or leave it blank.';
        const format = () => {
            const digits = tin.value.replace(/\D/g, '').slice(0, 12);
            const formatted = digits.match(/\d{1,3}/g)?.join('-') ?? '';
            if (tin.value !== formatted) tin.value = formatted;
            tin.setCustomValidity(digits.length === 0 || digits.length >= 9 ? '' : message);
            if (digits.length === 0 || digits.length >= 9) tin.classList.remove('is-invalid');
        };
        tin.addEventListener('input', format);
        tin.addEventListener('invalid', () => tin.classList.add('is-invalid'));
        format();
    }

    // Available budget and cash while the amount is typed (disbursements). The budget of the chosen category for the
    // year of the date is read from the server (same figures as the budget warning on save); the cash available for new
    // disbursements comes with the page. Only information: the server still checks both when the form is submitted.
    const live = recordForm.querySelector('[data-fin-live-budget]');
    if (live) {
        const amountInput = recordForm.querySelector('[data-fin-amount]');
        const dateInput = recordForm.querySelector('#transaction_date');
        const cents = (value) => { const n = Number(String(value ?? '').replace(/,/g, '')); return Number.isFinite(n) ? Math.round(n * 100) : 0; };
        const peso = (c) => `${c < 0 ? '-' : ''}₱${(Math.abs(c) / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        const cashCents = cents(live.dataset.cash);
        const cache = new Map();
        let budget = null;   // null: no category yet or still loading
        let request = 0;
        const line = (text, tone = '') => {
            const p = document.createElement('p');
            p.className = `fin-live-line${tone ? ` is-${tone}` : ''}`;
            p.textContent = text;
            return p;
        };
        const render = () => {
            const amount = cents(amountInput.value);
            const lines = [];
            let tone = '';
            if (category.value === '') {
                lines.push(line('Choose a category to see how much of its budget is available.', 'muted'));
            } else if (budget && budget.tracked) {
                const available = cents(budget.available);
                if (!budget.has_budget) {
                    lines.push(line(`No ${budget.approved_label}budget is set for ${budget.category} in ${budget.year}.`, 'warning'));
                    if (amount > 0) tone = 'over';
                } else {
                    const head = line(`Available budget for ${budget.category} (${budget.year}): `);
                    const strong = document.createElement('strong');
                    strong.textContent = peso(available);
                    head.append(strong);
                    lines.push(head);
                    lines.push(line(`${budget.approved_label ? 'Approved' : 'Budget'} ${peso(cents(budget.appropriated))} · released ${peso(cents(budget.released))} · awaiting approval or release ${peso(cents(budget.awaiting))}`, 'muted'));
                    if (amount > 0 && amount <= available) lines.push(line(`After this disbursement: ${peso(available - amount)} left.`, 'ok'));
                    if (amount > available) { lines.push(line(`This exceeds the available budget by ${peso(amount - available)}. You can still submit it, with a confirmation.`, 'warning')); tone = 'over'; }
                }
            }
            const cashLine = line(`Cash available for new disbursements: ${peso(cashCents)}`, amount > cashCents ? 'danger' : 'muted');
            lines.push(cashLine);
            if (amount > cashCents) { lines.push(line(`Not enough cash: ${peso(amount - cashCents)} short. This disbursement cannot be saved.`, 'danger')); tone = 'blocked'; }
            live.replaceChildren(...lines);
            live.classList.toggle('is-over', tone === 'over');
            live.classList.toggle('is-blocked', tone === 'blocked');
            live.hidden = false;
        };
        const load = async () => {
            const year = (dateInput?.value || '').slice(0, 4);
            if (category.value === '' || !/^\d{4}$/.test(year)) { budget = null; render(); return; }
            const key = `${category.value}-${year}`;
            if (cache.has(key)) { budget = cache.get(key); render(); return; }
            const current = ++request;
            try {
                const response = await fetch(`${live.dataset.endpoint}?${new URLSearchParams({ category: category.value, year, exclude: live.dataset.exclude || '0' })}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : null;
                if (current !== request) return;
                if (data) cache.set(key, data);
                budget = data;
            } catch (error) {
                if (current !== request) return;
                budget = null;
            }
            render();
        };
        amountInput.addEventListener('input', render);
        category.addEventListener('change', load);
        if (dateInput) dateInput.addEventListener('change', load);
        load();
    }

    // Optional link to a resident: type 2+ letters, pick from the list. Choosing a resident fills in the payor / payee
    // with the resident's full name (it can still be edited); clearing the link leaves the name as typed.
    const box = recordForm.querySelector('[data-fin-resident]');
    if (!box) return;
    const hiddenId = box.querySelector('[data-fin-resident-id]');
    const selected = box.querySelector('[data-fin-resident-selected]');
    const nameLabel = box.querySelector('[data-fin-resident-name]');
    const search = box.querySelector('[data-fin-resident-search]');
    const query = box.querySelector('[data-fin-resident-query]');
    const results = box.querySelector('[data-fin-resident-results]');
    const payor = recordForm.querySelector('[data-fin-payor]');
    let timer = 0;
    let sequence = 0;
    const close = () => { results.hidden = true; };
    // Links a resident (from this field or from the payor / payee suggestions) and fills in the name.
    const linkResident = (item) => {
        hiddenId.value = String(item.id);
        nameLabel.textContent = `${item.name} · ${item.meta}`;
        selected.hidden = false;
        search.hidden = true;
        close();
        query.value = '';
        if (payor) { payor.value = item.name; payor.dispatchEvent(new Event('input', { bubbles: true })); }
    };
    const load = async (term) => {
        const current = ++sequence;
        if (term.replace(/\s+/g, '').length < 2) { results.replaceChildren(); close(); return; }
        try {
            const response = await fetch(`finance_resident_lookup.php?q=${encodeURIComponent(term)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = response.ok ? await response.json() : { results: [] };
            if (current !== sequence) return;
            const items = Array.isArray(data.results) ? data.results : [];
            if (items.length === 0) {
                const line = document.createElement('p');
                line.className = 'case-lookup-empty fin-not-registered';
                const title = document.createElement('strong');
                title.textContent = `"${term}" is not yet a registered resident.`;
                const note = document.createElement('span');
                note.textContent = 'You can still post this without a resident link.';
                line.append(title, note);
                results.replaceChildren(line);
            } else {
                results.replaceChildren(...items.map((item) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'case-lookup-option';
                    button.setAttribute('role', 'option');
                    const name = document.createElement('strong');
                    name.textContent = item.name;
                    const meta = document.createElement('span');
                    meta.textContent = item.meta;
                    button.append(name, meta);
                    button.addEventListener('click', () => linkResident(item));
                    return button;
                }));
            }
            results.hidden = false;
        } catch (error) {
            if (current === sequence) close();
        }
    };
    query.addEventListener('input', () => { window.clearTimeout(timer); timer = window.setTimeout(() => load(query.value.trim()), 250); });
    query.addEventListener('keydown', (event) => { if (event.key === 'Escape') close(); });
    document.addEventListener('click', (event) => { if (!box.contains(event.target)) close(); });

    // Suggestions under "Received from (source)" / "Payee (Pay to)" while typing: matching residents (choosing one also
    // links the resident) and names used before on this type of record. Nothing is shown when nothing matches, so a
    // supplier or agency is simply typed. Arrow keys move through the list, Enter picks, Escape closes.
    const payorCombo = recordForm.querySelector('[data-fin-payor-combo]');
    const payorList = payorCombo ? payorCombo.querySelector('[data-fin-payor-results]') : null;
    if (payor && payorList) {
        let payorTimer = 0;
        let payorSequence = 0;
        let active = -1;
        const options = () => Array.from(payorList.querySelectorAll('.case-lookup-option'));
        const closeList = () => { payorList.hidden = true; active = -1; payor.setAttribute('aria-expanded', 'false'); };
        const highlight = (index) => {
            const all = options();
            active = all.length ? (index + all.length) % all.length : -1;
            all.forEach((option, i) => option.classList.toggle('is-active', i === active));
            if (active >= 0) all[active].scrollIntoView({ block: 'nearest' });
        };
        const option = (title, meta, pick) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'case-lookup-option';
            button.setAttribute('role', 'option');
            button.tabIndex = -1;
            const strong = document.createElement('strong');
            strong.textContent = title;
            const small = document.createElement('span');
            small.textContent = meta;
            button.append(strong, small);
            button.addEventListener('mousedown', (event) => event.preventDefault());   // keep the focus in the field
            button.addEventListener('click', () => { pick(); closeList(); });
            return button;
        };
        const suggest = async (term) => {
            const current = ++payorSequence;
            if (term.replace(/\s+/g, '').length < 2) { payorList.replaceChildren(); closeList(); return; }
            try {
                const params = new URLSearchParams({ type: payorCombo.dataset.type || 'expense', q: term });
                const response = await fetch(`${payorCombo.dataset.endpoint}?${params}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : {};
                if (current !== payorSequence) return;
                const items = [
                    ...(Array.isArray(data.residents) ? data.residents : []).map((item) => option(item.name, `Resident · ${item.meta} (links the resident)`, () => linkResident(item))),
                    ...(Array.isArray(data.names) ? data.names : []).filter((item) => item.name.toLowerCase() !== term.toLowerCase()).map((item) => option(item.name, `Used before${item.uses > 1 ? ` · ${item.uses} times` : ''}`, () => { payor.value = item.name; payor.dispatchEvent(new Event('input', { bubbles: true })); })),
                ];
                if (items.length === 0) { payorList.replaceChildren(); closeList(); return; }
                payorList.replaceChildren(...items);
                payorList.hidden = false;
                active = -1;
                payor.setAttribute('aria-expanded', 'true');
            } catch (error) {
                if (current === payorSequence) closeList();
            }
        };
        payor.setAttribute('role', 'combobox');
        payor.setAttribute('aria-autocomplete', 'list');
        payor.setAttribute('aria-controls', payorList.id);
        payor.setAttribute('aria-expanded', 'false');
        payor.addEventListener('input', (event) => {
            if (!event.isTrusted) return;   // the name was just filled in from a suggestion or a resident
            window.clearTimeout(payorTimer);
            payorTimer = window.setTimeout(() => suggest(payor.value.trim()), 250);
        });
        payor.addEventListener('keydown', (event) => {
            if (payorList.hidden) return;
            if (event.key === 'ArrowDown') { event.preventDefault(); highlight(active + 1); }
            else if (event.key === 'ArrowUp') { event.preventDefault(); highlight(active - 1); }
            else if (event.key === 'Enter' && active >= 0) { event.preventDefault(); options()[active].click(); }
            else if (event.key === 'Escape') closeList();
        });
        payor.addEventListener('blur', () => window.setTimeout(closeList, 150));
    }
    box.querySelector('[data-fin-resident-clear]').addEventListener('click', () => {
        hiddenId.value = '';
        nameLabel.textContent = '';
        selected.hidden = true;
        search.hidden = false;
        query.focus();
    });
})();
