// Add / Edit Household (household_form.php). The server checks everything again; this script only helps:
//   * Choosing a Purok fills in the next household number (P3-0012) while the number has not been typed by hand
//     (a new household only; an existing number is never replaced).
//   * The household number is checked for duplicates as it is typed ("This household number is already in use.").
//   * Housing type "Other" shows the "Please specify" box.
//   * Required fields are checked on Save with red messages under the fields (no browser tooltips); the page scrolls
//     to and focuses the first field with a problem, also after a server-side error.
(() => {
    const form = document.querySelector('[data-household-form]');
    if (!form) return;
    const purok = form.querySelector('#purok');
    const number = form.querySelector('#household_no');
    const isEdit = form.dataset.edit === '1';
    let autoValue = number.dataset.auto === '1' ? number.value : '';
    let checkTimer = 0;

    const slot = (field) => form.querySelector(`[data-error-for="${field.name}"]`);
    const showError = (field, text) => {
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        const box = slot(field);
        if (box) { box.textContent = text; box.hidden = false; }
    };
    const clearError = (field) => {
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        const box = slot(field);
        if (box) { box.textContent = ''; box.hidden = true; }
    };
    const focusFirstError = () => {
        const first = form.querySelector('.is-invalid');
        if (!first) return;
        first.scrollIntoView({ behavior: 'smooth', block: 'center' });
        first.focus({ preventScroll: true });
    };

    const lookup = async (params) => {
        try {
            const response = await fetch(`${form.dataset.nextUrl}?${new URLSearchParams(params)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            return response.ok ? await response.json() : null;
        } catch (error) {
            return null;
        }
    };
    const checkNumber = async () => {
        const value = number.value.trim();
        if (value === '') return;
        const result = await lookup({ number: value, exclude: form.dataset.exclude || '' });
        if (result && result.taken && number.value.trim() === value) showError(number, 'This household number is already in use.');
    };

    purok.addEventListener('change', async () => {
        clearError(purok);
        if (isEdit || purok.value === '') return;
        // Replace the number only while it is empty or still the one filled in automatically.
        if (number.value.trim() !== '' && number.value !== autoValue) return;
        const result = await lookup({ purok: purok.value });
        if (result && result.next) {
            number.value = result.next;
            autoValue = result.next;
            clearError(number);
        }
    });
    number.addEventListener('input', () => {
        clearError(number);
        window.clearTimeout(checkTimer);
        checkTimer = window.setTimeout(checkNumber, 400);
    });

    // Housing type "Other" → Please specify
    form.querySelectorAll('[data-other-toggle]').forEach((select) => {
        const box = document.getElementById(select.dataset.otherToggle);
        const sync = () => {
            box.hidden = select.value !== 'Other';
            if (box.hidden) box.querySelectorAll('input').forEach(clearError);
        };
        select.addEventListener('change', sync);
        sync();
    });

    form.addEventListener('input', (event) => { if (event.target !== number && event.target.name) clearError(event.target); });
    form.addEventListener('change', (event) => { if (event.target !== number && event.target !== purok && event.target.name) clearError(event.target); });

    form.addEventListener('submit', (event) => {
        let ok = true;
        form.querySelectorAll('[data-required]').forEach((field) => {
            const condition = field.dataset.requiredWhen;
            if (condition) {
                const [name, value] = condition.split('=');
                if (form.querySelector(`[name="${name}"]`).value !== value) return;
            }
            if (field.value.trim() === '') { showError(field, field.dataset.required); ok = false; }
        });
        if (form.querySelector('.is-invalid')) ok = false;
        if (!ok) { event.preventDefault(); focusFirstError(); }
    });

    focusFirstError();
})();

// Add Household: "Household Head and Members". Residents are searched by name (household_member_lookup.php) and added
// to the list with their relationship; one Active member is chosen as head. The rows post member_ids[],
// member_relationship[id] and head_id; the server checks every one again on save.
(() => {
    const box = document.querySelector('[data-hh-members]');
    if (!box) return;
    const query = box.querySelector('[data-hh-member-query]');
    const results = box.querySelector('[data-hh-member-results]');
    const list = box.querySelector('[data-hh-member-list]');
    const empty = box.querySelector('[data-hh-member-empty]');
    const parse = (value, fallback) => { try { return JSON.parse(value || ''); } catch (error) { return fallback; } };
    // Relationship choices by the member's sex ({ male, female, other }).
    const relationships = parse(box.dataset.relationships, {});
    const choicesFor = (sex) => relationships[sex === 'male' || sex === 'female' ? sex : 'other'] || [];
    // The head's spouse: offered only to a member of the other sex than the head, and to one member only.
    const spouseValues = ['Spouse', 'Husband', 'Wife'];
    const valueOf = (select) => select.dataset.pending ?? select.value;
    // "Relationship to head" is only the prompt shown while nothing is chosen: it is not in the list and cannot be picked.
    const placeholder = () => {
        const option = new Option('Relationship to head', '');
        option.disabled = true;
        option.hidden = true;
        return option;
    };
    const fillRelationships = (row, headSex, spouseRow) => {
        const select = row.querySelector('select');
        const sex = row.dataset.sex;
        const current = valueOf(select);
        delete select.dataset.pending;
        delete select.dataset.isHead;
        const noSpouse = (spouseRow && spouseRow !== row) || (headSex && (sex === 'male' || sex === 'female') && sex === headSex);
        const choices = choicesFor(sex).filter((value) => !(noSpouse && spouseValues.includes(value)));
        // A relationship saved before (for example "Spouse") stays listed so it is not lost.
        const saved = select.dataset.saved;
        if (saved && !choices.includes(saved)) choices.push(saved);
        const value = choices.includes(current) ? current : '';
        const prompt = placeholder();
        select.replaceChildren(prompt);
        choices.forEach((choice) => select.add(new Option(choice, choice, false, choice === value)));
        prompt.selected = value === '';
    };
    // Current members of the household being edited: removing one always needs a reason, even after re-adding.
    const existingIds = new Set(parse(box.dataset.chosen, []).filter((person) => person.existing).map((person) => String(person.id)));
    let timer = 0;
    let sequence = 0;

    const chosenIds = () => [...list.querySelectorAll('input[name="member_ids[]"]')].map((input) => input.value);
    const refresh = () => {
        empty.hidden = list.children.length > 0;
        // With one Active member and no head chosen yet, that member becomes the head.
        const heads = [...list.querySelectorAll('input[name="head_id"]:not(:disabled)')];
        if (heads.length > 0 && !heads.some((radio) => radio.checked)) heads[0].checked = true;
        const rows = [...list.querySelectorAll('li')];
        const headRow = rows.find((row) => row.querySelector('input[name="head_id"]')?.checked);
        const headSex = headRow && (headRow.dataset.sex === 'male' || headRow.dataset.sex === 'female') ? headRow.dataset.sex : '';
        const spouseRow = rows.find((row) => row !== headRow && (!headSex || row.dataset.sex !== headSex || row.querySelector('select').dataset.saved === valueOf(row.querySelector('select'))) && spouseValues.includes(valueOf(row.querySelector('select'))));
        rows.forEach((row) => {
            const isHead = row === headRow;
            const select = row.querySelector('select');
            select.disabled = isHead;
            if (!isHead) fillRelationships(row, headSex, spouseRow);
            else {
                // The head has no relationship to choose: the box just says "Household Head" (disabled, so nothing is
                // posted). The relationship it had is kept and comes back if another member becomes the head.
                if (select.dataset.isHead !== '1') {
                    select.dataset.pending = valueOf(select);
                    select.dataset.isHead = '1';
                    select.replaceChildren(new Option('Household Head', '', true, true));
                }
            }
            row.querySelector('[data-hh-head-label]').hidden = !isHead;
        });
    };
    const addRow = (person, relationship = '', head = false) => {
        if (chosenIds().includes(String(person.id))) return;
        person.existing = person.existing || existingIds.has(String(person.id));
        box.querySelectorAll(`input[name="member_remove_reason[${person.id}]"]`).forEach((input) => input.remove());   // added back: no longer removed
        const row = document.createElement('li');
        row.dataset.sex = person.sex || '';
        const info = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = person.name;
        const meta = document.createElement('span');
        meta.textContent = person.meta;
        const headLabel = document.createElement('span');
        headLabel.dataset.hhHeadLabel = '';
        headLabel.textContent = 'Household Head';
        headLabel.className = 'resident-status resident-status-active';
        info.append(name, meta, headLabel);
        const controls = document.createElement('div');
        controls.className = 'household-new-member-controls';
        const id = document.createElement('input');
        Object.assign(id, { type: 'hidden', name: 'member_ids[]', value: String(person.id) });
        const radioLabel = document.createElement('label');
        radioLabel.className = 'form-check';
        const radio = document.createElement('input');
        Object.assign(radio, { type: 'radio', name: 'head_id', value: String(person.id), className: 'form-check-input', checked: head, disabled: !person.active });
        radioLabel.append(radio, document.createTextNode(person.active ? ' Head' : ' Head (Active only)'));
        const select = document.createElement('select');
        select.className = 'form-select form-select-sm';
        select.name = `member_relationship[${person.id}]`;
        select.setAttribute('aria-label', `Relationship of ${person.name} to the head`);
        select.add(placeholder());
        // The options are filled by refresh(), which knows the head and whether the spouse is already chosen.
        select.dataset.pending = relationship;
        if (person.existing && relationship) select.dataset.saved = relationship;
        select.addEventListener('change', refresh);
        const remove = document.createElement('button');
        Object.assign(remove, { type: 'button', className: 'btn btn-sm btn-outline-secondary', textContent: 'Remove' });
        remove.setAttribute('aria-label', `Remove ${person.name}`);
        const drop = () => { row.remove(); refresh(); query.focus(); };
        if (person.existing) {
            // A current member (Edit Household): a reason is required (kept in the history and the audit log for the
            // System Administrator); the membership ends when the household is saved.
            Object.assign(remove.dataset, { formConfirm: 'custom', dialogEvent: '', dialogHeading: `Remove ${person.name} from this household?`, dialogMessage: 'When you save, their membership ends today and is kept as history with your reason. Their resident profile is not changed.', dialogReason: 'Reason for removing (for example: moved out, married, deceased)', dialogConfirm: 'Remove', dialogDismiss: 'Cancel', dialogDanger: 'true' });
            remove.addEventListener('form-dialog-confirmed', (event) => {
                const reason = document.createElement('input');
                Object.assign(reason, { type: 'hidden', name: `member_remove_reason[${person.id}]`, value: event.detail?.reason || '' });
                box.append(reason);
                drop();
            });
        } else {
            remove.addEventListener('click', drop);
        }
        radio.addEventListener('change', refresh);
        controls.append(id, radioLabel, select, remove);
        row.append(info, controls);
        list.append(row);
        refresh();
    };
    const close = () => { results.hidden = true; results.replaceChildren(); };
    const search = async () => {
        const term = query.value.trim();
        if (term.replace(/\s+/g, '').length < 2) { close(); return; }
        const current = ++sequence;
        let data = { results: [] };
        try {
            const response = await fetch(`${box.dataset.lookupUrl}?q=${encodeURIComponent(term)}&household=${encodeURIComponent(box.dataset.household || '')}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            data = response.ok ? await response.json() : data;
        } catch (error) { data = { results: [] }; }
        if (current !== sequence) return;
        results.replaceChildren();
        const items = Array.isArray(data.results) ? data.results : [];
        if (items.length === 0) {
            const note = document.createElement('p');
            note.className = 'resident-static';
            note.textContent = 'No matching residents. Someone not yet recorded must be added in Residents first.';
            results.append(note);
        }
        items.forEach((person) => {
            const added = chosenIds().includes(String(person.id));
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'case-lookup-option';
            option.disabled = Boolean(person.blocked) || added;
            const name = document.createElement('strong');
            name.textContent = person.name;
            const meta = document.createElement('span');
            meta.textContent = person.blocked ? `${person.meta} · ${person.blocked}` : (added ? `${person.meta} · Already added` : person.meta);
            option.append(name, meta);
            option.addEventListener('click', () => { addRow(person); query.value = ''; close(); query.focus(); });
            results.append(option);
        });
        results.hidden = false;
    };
    query.addEventListener('input', () => { window.clearTimeout(timer); timer = window.setTimeout(search, 250); });
    query.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); search(); } if (event.key === 'Escape') close(); });
    document.addEventListener('click', (event) => { if (!box.contains(event.target)) close(); });

    // After a server-side error, the residents chosen before are shown again.
    const head = box.dataset.head || '';
    parse(box.dataset.chosen, []).forEach((person) => addRow(person, person.relationship || '', String(person.id) === head));
    refresh();
})();
