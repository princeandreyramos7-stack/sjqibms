// Relief & Assistance form (assistance_form.php). The server validates everything again; without JavaScript every field
// stays visible and usable except the beneficiary search.
//   * Record as: Given now (date cannot be in the future, "Received by" required) or Scheduled.
//   * Beneficiary: All residents, All households, PWD, Solo Parent or Senior Citizens (everyone in the group, shown as a
//     list — they become one payout of Scheduled records to claim), or One resident / Household (search the whole barangay; the Purok is an optional filter). The lists are served by
//     assistance_beneficiary_lookup.php. Picking one fills "Received by".
//   * Form of assistance: Cash shows the amount; In-kind shows the Inventory item lines. The disbursement link is shown for
//     cash from the Barangay Fund; "Source details" for the source Other.
//   * Amount: numbers only (digits, commas, one decimal point, up to two decimals).
(() => {
    const form = document.querySelector('[data-ast-form]');
    if (!form) return;
    const limited = form.dataset.astLimited === '1';
    const $ = (selector) => form.querySelector(selector);
    const $$ = (selector) => [...form.querySelectorAll(selector)];
    const show = (block, shown) => {
        if (!block) return;
        block.hidden = !shown;
        block.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
    };

    // Amount: numbers only.
    const amount = $('[data-ast-amount]');
    if (amount) {
        const clean = (value) => {
            let text = value.replace(/[^\d.,]/g, '');
            const dot = text.indexOf('.');
            if (dot !== -1) text = text.slice(0, dot + 1) + text.slice(dot + 1).replace(/[.,]/g, '').slice(0, 2);
            return text;
        };
        amount.addEventListener('input', () => {
            const cleaned = clean(amount.value);
            if (cleaned === amount.value) return;
            const caret = Math.max(0, (amount.selectionStart ?? amount.value.length) - (amount.value.length - cleaned.length));
            amount.value = cleaned;
            try { amount.setSelectionRange(caret, caret); } catch (error) { /* no caret */ }
        });
    }

    // Record as (new records only).
    const recordAs = () => ($$('[data-ast-record-as]').find((radio) => radio.checked) || { value: limited ? 'given' : 'scheduled' }).value;
    const date = $('[data-ast-date]');
    const received = $('[data-ast-received]');
    const syncRecordAs = () => {
        const given = recordAs() === 'given';
        if (date) {
            if (given) date.max = date.dataset.today; else date.removeAttribute('max');
            const label = $('[data-ast-date-label]');
            if (label) label.firstChild.textContent = given ? 'Date given ' : 'Scheduled date ';
        }
        if (received) received.required = given;
        const star = $('[data-ast-received-required]');
        if (star) star.hidden = !given;
        const note = $('[data-ast-stock-note]');
        if (note) note.textContent = given ? 'When Given, the quantity cannot be more than the stock on hand.' : 'Scheduled: nothing is deducted now; the stock is checked when it is marked as Given.';
        syncQuantities();
    };

    // Form of assistance, source and disbursement link.
    const formChoice = () => { const fixed = $('[data-ast-form-fixed]'); if (fixed) return fixed.value; const radio = $$('[data-ast-form-choice]').find((r) => r.checked); return radio ? radio.value : ''; };
    // In-kind always comes from Barangay Inventory; cash from the Source chosen.
    const sourceValue = () => { const fixed = $('[data-ast-source-fixed]'); if (fixed) return fixed.value; if (formChoice() === 'in_kind') return 'barangay_inventory'; const select = $('[data-ast-source]'); return select ? select.value : ''; };
    // Cash from the Barangay Fund with no disbursement (DV) chosen: a reminder only (it can be linked later).
    const financeSelect = $('#finance_transaction_id');
    const dvHint = $('[data-ast-dv-hint]');
    const syncDvHint = () => {
        if (!dvHint || !financeSelect) return;
        dvHint.hidden = !(formChoice() === 'cash' && sourceValue() === 'barangay_fund' && !financeSelect.disabled && financeSelect.value === '');
    };
    if (financeSelect) financeSelect.addEventListener('change', syncDvHint);
    // Category vs form (the server refuses the other pairs too): Financial is cash only, so it is not offered for an
    // Inventory item; Food and Hygiene are goods, so they are not offered for Cash. A category already chosen that no
    // longer fits is cleared, with a note; choosing Financial selects Cash, choosing Food or Hygiene selects Inventory
    // item. An edit keeps the category its record already has (data-ast-keep="category|form").
    const category = $('[data-ast-category]');
    const categoryHint = $('[data-ast-category-hint]');
    const categoryGuide = $('[data-ast-category-guide]');
    const cashOnly = ['financial', 'cash'];
    const goodsOnly = ['food', 'rice', 'hygiene'];
    const [keptCategory, keptForm] = (category && category.dataset.astKeep ? category.dataset.astKeep : '|').split('|');
    // The Treasurer and the Secretary are not offered Medical (health information stays with the Health Workers), so
    // their guides leave it out.
    const medical = Boolean(category && category.querySelector('option[value="medical"]'));
    const guides = medical ? {
        cash: 'Hospital bills or medicine: Medical. School expenses: Educational. General cash aid: Financial.',
        in_kind: 'Rice and groceries: Food. Medicine: Medical. School supplies: Educational. Hygiene kits: Hygiene.',
        '': 'Cash: Financial, Medical, Educational or Other. Inventory items: Food, Educational, Medical, Hygiene or Other.',
    } : {
        cash: 'School expenses: Educational. General cash aid: Financial.',
        in_kind: 'Rice and groceries: Food. School supplies: Educational. Hygiene kits: Hygiene.',
        '': 'Cash: Financial, Educational or Other. Inventory items: Food, Educational, Hygiene or Other.',
    };
    const cashChoices = medical ? 'Financial, Medical, Educational or Other' : 'Financial, Educational or Other';
    // In-kind items: a tick box and a quantity for each supply, so several items are chosen at once. The list follows
    // the category (Inventory's "Used for Relief & Assistance"): the supplies marked for it first, then the ones not yet
    // classified; supplies marked for another category or "Not for assistance" are left out unless already ticked.
    const itemsBlock = $('[data-ast-items-block]');
    const useReady = Boolean(itemsBlock && itemsBlock.dataset.astUses === '1');
    const useNote = $('[data-ast-use-note]');
    const itemList = $('[data-ast-item-list]');
    const itemRows = itemList ? [...itemList.querySelectorAll('[data-ast-item-row]')] : [];
    const itemSearch = $('[data-ast-item-search]');
    const itemEmpty = $('[data-ast-item-empty]');
    const itemCount = $('[data-ast-item-count]');
    const olderCategory = { rice: 'food', medicine: 'medical', cash: 'financial' };
    const ticked = (row) => row.querySelector('[data-ast-item]').checked;
    const syncItemOptions = () => {
        if (!itemList) return;
        const wanted = useReady && category ? (olderCategory[category.value] || category.value) : '';
        const name = category && category.selectedOptions[0] ? category.selectedOptions[0].textContent.replace(/ \(no longer offered\)$/, '') : '';
        const term = itemSearch ? itemSearch.value.trim().toLowerCase() : '';
        const match = [];
        const open = [];
        const kept = [];
        itemRows.forEach((row) => {
            const use = row.dataset.use || '';
            if (wanted === '') { if (use !== 'none' || ticked(row)) open.push(row); }
            else if (use === wanted) match.push(row);
            else if (use === '') open.push(row);
            else if (ticked(row)) kept.push(row);
        });
        // The search narrows the list; ticked items always stay in view.
        const shown = (rows) => rows.filter((row) => term === '' || row.dataset.name.includes(term) || ticked(row));
        const heading = (text) => Object.assign(document.createElement('li'), { className: 'ast-item-heading', textContent: text });
        const [m, o, k] = [shown(match), shown(open), shown(kept)];
        if (wanted === '') itemList.replaceChildren(...o);
        else itemList.replaceChildren(...(m.length ? [heading(`${name} items`), ...m] : []), ...(o.length ? [heading('Not yet classified in Inventory'), ...o] : []), ...(k.length ? [heading('Ticked, but marked for another category'), ...k] : []));
        if (itemEmpty) {
            itemEmpty.hidden = itemList.children.length > 0;
            itemEmpty.textContent = term !== '' ? 'No item matches the search.' : `No supplies for ${name} in Inventory.`;
        }
        if (useNote) {
            useNote.hidden = wanted === '' || match.length > 0;
            useNote.textContent = useNote.hidden ? '' : `No supplies are marked for ${name} in Inventory yet. Mark them in Inventory (Edit item, then "Used for Relief & Assistance"); until then, choose from the items not yet classified.`;
        }
    };
    const syncCategoryHint = () => {
        if (!category || !categoryHint) return;
        const kind = formChoice();
        const inKind = kind === 'in_kind';
        const cash = kind === 'cash';
        const kept = (value) => value !== '' && value === keptCategory && kind === keptForm;
        const off = (value) => !kept(value) && ((inKind && cashOnly.includes(value)) || (cash && goodsOnly.includes(value)));
        let text = '';
        category.querySelectorAll('option').forEach((option) => { if (option.value !== '') { option.hidden = off(option.value); option.disabled = off(option.value); } });
        if (off(category.value)) {
            const was = category.selectedOptions[0] ? category.selectedOptions[0].textContent.split(' (')[0] : '';
            category.value = '';
            text = inKind
                ? 'Financial Assistance is given as Cash only, so the category was cleared. Choose another category for Inventory items (e.g. Food).'
                : `${was} is given as Inventory items, so the category was cleared. For cash, choose ${cashChoices}.`;
        }
        if (categoryGuide) categoryGuide.textContent = guides[kind] ?? guides[''];
        categoryHint.textContent = text;
        categoryHint.hidden = text === '';
        syncItemOptions();
    };
    if (category) category.addEventListener('change', () => {
        const radio = (value) => $$('[data-ast-form-choice]').find((choice) => choice.value === value);
        const want = cashOnly.includes(category.value) ? radio('cash') : goodsOnly.includes(category.value) ? radio('in_kind') : null;
        if (want && !want.checked) {
            want.checked = true;
            want.dispatchEvent(new Event('change', { bubbles: true }));
        }
        syncCategoryHint();
    });
    const details = $('[data-ast-source-details]');
    const detailsInput = details ? details.querySelector('input') : null;
    const syncForm = () => {
        const kind = formChoice();
        show($('[data-ast-cash-block]'), kind === 'cash');
        show($('[data-ast-items-block]'), kind === 'in_kind');
        show($('[data-ast-source-cash]'), kind !== 'in_kind');
        show($('[data-ast-source-inkind]'), kind === 'in_kind');
        syncQuantities();   // show() enables every field: only ticked items keep their quantity enabled
        show($('[data-ast-finance-block]'), kind === 'cash' && sourceValue() === 'barangay_fund');
        syncDvHint();
        if (details) {
            const other = ['donation', 'ngo', 'other'].includes(sourceValue());   // donor / NGO / other giver required
            details.hidden = !(other || (detailsInput && detailsInput.value.trim() !== ''));
            if (detailsInput) detailsInput.required = other;
            const star = $('[data-ast-details-required]');
            if (star) star.hidden = !other;
        }
        if (amount) amount.required = kind === 'cash' && !amount.disabled;
        syncCategoryHint();
    };
    $$('[data-ast-form-choice]').forEach((radio) => radio.addEventListener('change', syncForm));
    const sourceSelect = $('[data-ast-source]');
    if (sourceSelect) sourceSelect.addEventListener('change', syncForm);

    // Ticked items: the quantity is enabled (required) only for a ticked item; when Given it cannot exceed the stock.
    const syncQuantities = () => {
        if (itemsBlock && itemsBlock.hidden) return;   // Cash: every item field stays disabled
        let count = 0;
        itemRows.forEach((row) => {
            const box = row.querySelector('[data-ast-item]');
            const qty = row.querySelector('[data-ast-qty]');
            qty.disabled = !box.checked;
            qty.required = box.checked;
            if (box.checked) count += 1;
            if (box.checked && recordAs() === 'given') qty.max = box.dataset.stock; else qty.removeAttribute('max');
        });
        if (itemCount) itemCount.textContent = count === 0 ? 'Tick each item given, then enter its quantity.' : `${count} item${count === 1 ? '' : 's'} ticked.`;
    };
    itemRows.forEach((row) => {
        const box = row.querySelector('[data-ast-item]');
        const qty = row.querySelector('[data-ast-qty]');
        // A ticked item starts at a quantity of 1, selected, so typing another number replaces it.
        box.addEventListener('change', () => {
            if (!box.checked) qty.value = '';
            else if (qty.value === '') qty.value = '1';
            syncQuantities();
            if (box.checked) { qty.focus(); qty.select(); }
            qty.dispatchEvent(new Event('input', { bubbles: true }));
        });
        // The whole card ticks (or unticks) the item, the grey quantity box included; the tick box and its name already
        // do it themselves (a label), and a click in the quantity box once ticked only types the quantity.
        row.addEventListener('click', (event) => {
            if (event.target.closest('label') || event.target === qty) return;
            box.click();
        });
    });
    if (itemSearch) {
        itemSearch.addEventListener('input', syncItemOptions);
        itemSearch.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
    }

    // Received by and relationship.
    const relationship = $('[data-ast-relationship]');
    const syncRelationship = () => {
        if (!relationship || !received || relationship.querySelector('input').disabled) return;
        const beneficiary = (received.dataset.beneficiary || '').trim().toLowerCase();
        const name = received.value.trim().toLowerCase();
        relationship.hidden = !(name !== '' && beneficiary !== '' && name !== beneficiary) && relationship.querySelector('input').value.trim() === '';
    };
    if (received) received.addEventListener('input', syncRelationship);

    // Beneficiary picker.
    const picker = $('[data-ast-picker]');
    if (picker) {
        const ids = { resident: picker.querySelector('[data-ast-id="resident"]'), household: picker.querySelector('[data-ast-id="household"]') };
        const selected = picker.querySelector('[data-ast-selected]');
        const search = picker.querySelector('[data-ast-search]');
        const purok = picker.querySelector('[data-ast-purok]');
        const query = picker.querySelector('[data-ast-query]');
        const results = picker.querySelector('[data-ast-results]');
        const hint = picker.querySelector('[data-ast-hint]');
        const change = picker.querySelector('[data-ast-change]');
        const queryLabel = form.querySelector('[data-ast-query-label]');
        const defaultHint = 'Choose who receives it, then pick the name from the list.';
        // Beneficiary: Household, One resident (a link for one resident) or Group; for a group, which one is chosen from
        // the Group list (All residents, All households, PWD, Solo Parent, Senior Citizens or a sector such as 4P's).
        const groupField = picker.querySelector('[data-ast-group-field]');
        const groupSelect = picker.querySelector('[data-ast-group-select]');
        const mode = () => ($$('[data-ast-type]').find((radio) => radio.checked) || { value: 'household' }).value;
        const choice = () => (mode() === 'group' ? (groupSelect ? groupSelect.value : '') : mode());
        const type = () => (['household', 'households'].includes(choice()) ? 'household' : 'resident');
        // Groups (everyone receives it). The lookup narrows by PWD / Solo Parent / Senior Citizen or an added sector
        // such as 4P's (sector_<id>, named in the Group list).
        const isGroup = () => mode() === 'group';
        const isSector = () => choice().startsWith('sector_');
        const sectorName = () => (groupSelect && groupSelect.selectedOptions[0] ? groupSelect.selectedOptions[0].textContent.trim() : '');
        // Household / One resident: the Sector beside the Purok narrows the list (a household with a member in it).
        const sectorField = picker.querySelector('[data-ast-sector-field]');
        const sectorSelect = picker.querySelector('[data-ast-sector]');
        const group = { get value() {
            if (!isGroup()) return sectorSelect ? sectorSelect.value : '';
            return ['pwd', 'solo_parent', 'senior'].includes(choice()) || isSector() ? choice() : '';
        } };
        const labels = { all: 'Resident ', resident: 'Resident ', pwd: 'PWD ', solo_parent: 'Solo Parent ', senior: 'Senior Citizen ', household: 'Household ', households: 'Household ' };
        const groupNouns = { all: 'residents', households: 'households', pwd: 'PWD', solo_parent: 'Solo Parent', senior: 'Senior Citizens' };
        // PWD / Solo Parent: everyone in the group receives it — no name to pick; the list of recipients is shown instead,
        // and each person is recorded as the receiver of their own record.
        const searchBox = picker.querySelector('[data-ast-search-box]');
        const bulk = picker.querySelector('[data-ast-bulk]');
        const bulkCount = picker.querySelector('[data-ast-bulk-count]');
        const bulkNames = picker.querySelector('[data-ast-bulk-names]');
        const bulkCheck = picker.querySelector('[data-ast-bulk-check]');
        const bulkTools = picker.querySelector('[data-ast-bulk-tools]');
        const bulkToggle = picker.querySelector('[data-ast-bulk-toggle]');
        const bulkSearch = picker.querySelector('[data-ast-bulk-search]');
        const bulkList = picker.querySelector('[data-ast-bulk-list]');
        // The names of a group are hidden until "Show the list"; the search box then finds a name in the whole group.
        const showList = (on) => {
            bulkList.hidden = !on;
            bulkSearch.hidden = !on;
            bulkToggle.setAttribute('aria-expanded', String(on));
            bulkToggle.textContent = on ? 'Hide the list' : 'Show the list';
        };
        const checkBadge = () => Object.assign(document.createElement('span'), { className: 'ast-check-birth', textContent: 'Check birth date' });
        // Group → Only the names I select: the ticked names (id → name), kept while searching the list; sent as
        // selected_ids[]. Cleared when the group or Purok changes.
        const pickRadios = $$('[data-ast-pick]');
        const isPick = () => isGroup() && (pickRadios.find((radio) => radio.checked) || { value: 'everyone' }).value === 'selected';
        const pickAll = picker.querySelector('[data-ast-pick-all]');
        const pickClear = picker.querySelector('[data-ast-pick-clear]');
        const pickedView = picker.querySelector('[data-ast-picked-view]');
        const pickedCount = picker.querySelector('[data-ast-picked-count]');
        const pickedList = picker.querySelector('[data-ast-picked-list]');
        const pickedInputs = picker.querySelector('[data-ast-picked-inputs]');
        const picked = new Map([...pickedInputs.querySelectorAll('input')].map((input) => [input.value, input.dataset.name || '']));
        let renderPicked = () => {};
        // Household or Individual on a new record: tick one or more households or residents (from any Purok), kept in
        // the same map and sent as selected_ids[]. One ticked is a usual record (household_id / resident_id, Given now
        // or Scheduled, "Received by" from the members or the resident); two or more are one payout of Scheduled records.
        const multi = picker.dataset.astMulti === '1';
        const isTicking = () => multi && ['household', 'resident'].includes(mode());
        const tickNoun = (count) => `${mode() === 'resident' ? 'resident' : 'household'}${count === 1 ? '' : 's'}`;
        const hhTools = picker.querySelector('[data-ast-hh-tools]');
        const hhView = picker.querySelector('[data-ast-hh-picked]');
        const hhCount = picker.querySelector('[data-ast-hh-count]');
        const hhList = picker.querySelector('[data-ast-hh-list]');
        const hhNote = picker.querySelector('[data-ast-hh-note]');
        const known = new Map();   // household id → its entry in the list (members, for "Received by")
        if (multi && picker.dataset.astInitial) {
            try {
                const first = JSON.parse(picker.dataset.astInitial);
                known.set(String(first.id), first);
                if (isTicking() && !picked.has(String(first.id))) picked.set(String(first.id), first.name);
            } catch (error) { /* no household chosen yet */ }
        }
        const receiverField = form.querySelector('[data-ast-receiver-field]');
        const bulkReceiver = form.querySelector('[data-ast-bulk-receiver]');
        let bulkText = '';
        let bulkTotal = 0;
        const peso = (cents) => `₱${(cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        const renderCount = () => {
            const cents = amount && !amount.disabled ? Math.round(Number(amount.value.replace(/,/g, '')) * 100) : 0;
            if (isTicking() && hhNote) {
                const many = picked.size;
                hhNote.textContent = many > 1 ? `They are recorded as one payout (Scheduled), with a record for each ${tickNoun(1)}.${cents > 0 ? ` Total cash: ${peso(cents * many)} (${peso(cents)} each).` : ''}` : '';
                hhNote.hidden = hhNote.textContent === '';
                return;
            }
            if (!isGroup()) return;
            const count = isPick() ? picked.size : bulkTotal;
            bulkCount.textContent = bulkText + (isPick() && bulkTotal > 0 ? ` Selected: ${picked.size}.` : '') + (count > 0 && cents > 0 ? ` Total cash: ${peso(cents * count)} (${peso(cents)} each).` : '');
        };
        const groupNote = form.querySelector('[data-ast-group-note]');
        const givenRadio = form.querySelector('[data-ast-record-as][value="given"]');
        const scheduledRadio = form.querySelector('[data-ast-record-as][value="scheduled"]');
        const groupNoteText = groupNote ? groupNote.textContent : '';
        let wasGiven = null;   // Given now before two or more households were ticked (restored when back to one)
        const syncGroupMode = () => {
            const on = isGroup();
            const many = on || (isTicking() && picked.size > 1);
            // A group (or two or more households) is always a payout list (Scheduled); each one is marked as Given on
            // the Claim List.
            if (givenRadio && scheduledRadio) {
                if (on) wasGiven = null;
                else if (many && wasGiven === null) wasGiven = givenRadio.checked;
                if (many) scheduledRadio.checked = true;
                givenRadio.disabled = many;
                if (!many && wasGiven !== null) { if (wasGiven) givenRadio.checked = true; wasGiven = null; }
                if (groupNote) {
                    groupNote.hidden = !many;
                    groupNote.textContent = on ? groupNoteText : `${picked.size} ${tickNoun(2)} are recorded as Scheduled: one payout with a record for each ${tickNoun(1)}. Mark each one as Given on the Claim List when they claim it.`;
                }
                syncRecordAs();
            }
            selected.hidden = on || isTicking();   // the ticked households are shown as a list instead
            searchBox.hidden = on;
            bulk.hidden = !on;
            if (groupField) groupField.hidden = !on;
            if (sectorField) sectorField.hidden = on;   // a group is chosen from the Group list instead
            if (on) hint.hidden = true;   // the Household / resident hint does not apply to a group
            if (bulkReceiver) bulkReceiver.hidden = !many;
            show(receiverField, !many);
            if (relationship) {
                if (many) show(relationship, false);
                else { relationship.querySelectorAll('input').forEach((input) => { input.disabled = false; }); syncRelationship(); }
            }
        };
        // Household / Individual: one ticked fills household_id (or resident_id) and "Received by"; none or several
        // clear them.
        const hhTitle = picker.querySelector('[data-ast-hh-title]');
        const syncHouseholds = () => {
            if (!multi) return;
            const on = isTicking();
            if (hhView) hhView.hidden = !on || picked.size === 0;
            if (hhCount) hhCount.textContent = String(picked.size);
            if (hhTitle) hhTitle.textContent = `Selected ${tickNoun(2)}`;
            if (hhTools) hhTools.hidden = !on || !results.querySelector('[data-pick-id]');
            if (!on) return;
            const idField = mode() === 'resident' ? ids.resident : ids.household;
            if (picked.size === 1) {
                const [id] = picked.keys();
                if (idField.value !== id) {
                    idField.value = id;
                    const item = known.get(id);
                    if (received) {
                        if (mode() === 'resident') {
                            // The resident receives it (or a representative, with the relationship).
                            usePick(null);
                            received.value = item ? item.receiver || '' : (picked.get(id) || '');
                            received.dataset.beneficiary = received.value;
                            syncRelationship();
                        } else {
                            received.value = '';
                            usePick(item && Array.isArray(item.members) ? item.members : null, item ? item.receiver || '' : '');
                            if (!item) received.dataset.beneficiary = '';
                        }
                    }
                }
            } else if (idField.value !== '') {
                idField.value = '';
                if (received) { usePick(null); received.value = ''; received.dataset.beneficiary = ''; }
            }
            syncGroupMode();
        };
        if (amount) amount.addEventListener('input', renderCount);
        $$('[data-ast-form-choice]').forEach((radio) => radio.addEventListener('change', renderCount));
        let timer = 0;
        let sequence = 0;
        // Household / One resident: the list of the Purok stays open under the search box (no dropdown to open).
        const open = () => { if (purok.value !== '') results.hidden = false; };
        const close = () => {};
        const note = (text) => { const line = document.createElement('p'); line.className = 'case-lookup-empty'; line.textContent = text; return line; };
        const badges = (groups) => (Array.isArray(groups) ? groups : []).map((tag) => {
            const badge = document.createElement('span');
            badge.className = `drr-group drr-group-${tag.key} drr-option-tag`;
            badge.textContent = tag.label;
            return badge;
        });
        const general = () => { const badge = document.createElement('span'); badge.className = 'drr-group ast-group-general drr-option-tag'; badge.textContent = 'All residents'; return badge; };
        // Household: "Received by" is picked from the current members, or "Other (representative)" to type a name.
        const pick = form.querySelector('[data-ast-receiver-pick]');
        const usePick = (members, preferred) => {
            if (!pick || !received) return;
            if (!Array.isArray(members)) { pick.hidden = true; pick.replaceChildren(); received.hidden = false; return; }
            const options = members.map((member) => Object.assign(document.createElement('option'), { value: member, textContent: member }));
            options.push(Object.assign(document.createElement('option'), { value: '', textContent: 'Other (representative)' }));
            pick.replaceChildren(...options);
            pick.hidden = false;
            pick.value = members.includes(preferred) ? preferred : (members[0] || '');
            pick.dispatchEvent(new Event('change'));
        };
        if (pick && received) {
            pick.addEventListener('change', () => {
                if (pick.value !== '') { received.value = pick.value; received.dataset.beneficiary = pick.value; received.hidden = true; }
                else { if (received.hidden) received.value = ''; received.dataset.beneficiary = '\u0000'; received.hidden = false; received.focus(); }
                syncRelationship();
            });
            if (!pick.hidden) {
                if (pick.value !== '') { received.hidden = true; received.dataset.beneficiary = pick.value; } else received.dataset.beneficiary = '\u0000';
            }
        }
        const clear = () => {
            usePick(null);
            if (received) received.dataset.beneficiary = '';
            ids.resident.value = '';
            ids.household.value = '';
            selected.querySelector('[data-ast-name]').textContent = 'No beneficiary selected';
            selected.querySelector('[data-ast-meta]').textContent = defaultHint;
            selected.querySelector('[data-ast-tags]').replaceChildren();
            selected.classList.add('is-empty');
            change.hidden = true;
            search.hidden = false;
        };
        const choose = (item) => {
            ids.resident.value = type() === 'resident' ? String(item.id) : '';
            ids.household.value = type() === 'household' ? String(item.id) : '';
            selected.querySelector('[data-ast-name]').textContent = item.name;
            selected.querySelector('[data-ast-meta]').textContent = item.claimed ? `${item.meta} · ${item.claimed}` : item.meta;
            const tags = badges(item.groups);
            selected.querySelector('[data-ast-tags]').replaceChildren(...(tags.length ? tags : [general()]));
            selected.classList.remove('is-empty');
            change.hidden = false;
            search.hidden = true;
            results.replaceChildren();
            close();
            query.value = '';
            if (received) {
                if (type() === 'household') {
                    received.value = '';
                    usePick(Array.isArray(item.members) ? item.members : [], item.receiver || '');
                } else {
                    usePick(null);
                    const previous = (received.dataset.beneficiary || '').trim();
                    if (received.value.trim() === '' || received.value.trim() === previous) received.value = item.receiver || '';
                    received.dataset.beneficiary = item.receiver || '';
                    syncRelationship();
                }
            }
        };
        let areas = [];   // Puroks affected by the incident chosen ([] = any Purok); see syncIncident()
        const lookupUrl = (term, extra) => {
            const incidentField = form.querySelector('#incident_id');
            return `assistance_beneficiary_lookup.php?type=${encodeURIComponent(type())}&purok=${encodeURIComponent(purok.value)}&group=${encodeURIComponent(group.value)}&q=${encodeURIComponent(term)}&areas=${encodeURIComponent(purok.value === 'all' ? areas.join(',') : '')}&full=${isGroup() ? '0' : '1'}&incident=${encodeURIComponent(incidentField ? incidentField.value : '')}${extra}`;
        };
        const load = async (term) => {
            if (purok.value === '') { results.replaceChildren(); close(); return; }
            if (isGroup() && choice() === '') {
                bulkTotal = 0;
                bulkText = 'Select the group that receives it to see who is in it.';
                renderCount();
                bulkCheck.hidden = true;
                bulkTools.hidden = true;
                bulkNames.replaceChildren();
                return;
            }
            const current = ++sequence;
            try {
                const response = await fetch(lookupUrl(term, ''), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : { results: [] };
                if (current !== sequence) return;
                const items = Array.isArray(data.results) ? data.results : [];
                const total = Number(data.total) || items.length;
                const place = data.purok || 'this Purok';
                const who = data.group ? ` (${data.group})` : '';
                const noun = type() === 'household' ? 'household' : 'resident';
                if (isGroup()) {
                    const label = groupNouns[choice()] || (isSector() ? sectorName() : 'residents');
                    // One name in the list: with a tick box when only the names selected receive it.
                    const nameItem = (item) => {
                        const li = document.createElement('li');
                        const parts = [Object.assign(document.createElement('strong'), { textContent: item.name }), Object.assign(document.createElement('span'), { textContent: item.meta }), ...(item.check ? [checkBadge()] : [])];
                        if (!isPick()) { li.append(...parts); return li; }
                        const id = String(item.id);
                        const box = Object.assign(document.createElement('input'), { type: 'checkbox', className: 'form-check-input', checked: picked.has(id) });
                        box.dataset.pickId = id;
                        box.dataset.summarySkip = '';
                        box.addEventListener('change', () => { if (box.checked) picked.set(id, item.name); else picked.delete(id); renderPicked(); });
                        const text = document.createElement('span');
                        text.className = 'ast-pick-text';
                        text.append(...parts);
                        const row = document.createElement('label');
                        row.className = 'ast-pick-item';
                        row.append(box, text);
                        li.append(row);
                        return li;
                    };
                    const line = (text) => Object.assign(document.createElement('li'), { textContent: text });
                    // A search inside the list only changes the names shown; the count is of the whole group.
                    if (term !== '') {
                        bulkNames.replaceChildren(...items.map(nameItem), ...(items.length === 0 ? [line('No matching name in this group.')] : []), ...(total > items.length ? [line(`and ${total - items.length} more; type more of the name`)] : []));
                        return;
                    }
                    bulkTotal = total;
                    const odd = Number(data.birth_check) || 0;
                    bulkCheck.hidden = odd === 0;
                    bulkCheck.textContent = odd === 0 ? '' : `${odd} of them ${odd === 1 ? 'has' : 'have'} a birth date to check (age 120 or above, or no birth date). They are marked "Check birth date" in the list; correct it on the resident profile.`;
                    bulkTools.hidden = total === 0;
                    const minors = choice() === 'all' ? (Number(data.minors) || 0) : 0;
                    const none = {
                        all: `There are no active residents in ${place}.`,
                        households: `There are no open households with active members in ${place}.`,
                        senior: `No active residents aged 60 or above are recorded in ${place}. Check the birth dates on the resident profiles.`,
                    }[choice()] || `No residents are recorded as ${label} in ${place}. Tick ${label} under Sector on the resident profiles first.`;
                    bulkText = total === 0 ? none : isPick() ? `Tick the names that receive it: ${total} ${label} in ${place}.` : `Will receive: all ${total} ${label} in ${place}.${minors > 0 ? ` This includes ${minors} below 18 years old (children); you will be asked to confirm.` : ''}${choice() === 'households' ? ' Households that already received it for the same incident or purpose are left out when saved.' : ''}`;
                    renderCount();
                    bulkNames.replaceChildren(...items.map(nameItem), ...(total > items.length ? [line(`and ${total - items.length} more (search a name to find them)`)] : []));
                    hint.hidden = true;
                    results.replaceChildren();
                    close();
                    return;
                }
                const ticking = isTicking();
                hint.textContent = data.searching ? `${total} matching ${noun}${total === 1 ? '' : 's'}${who} in ${place}.` : `${total} ${noun}${total === 1 ? '' : 's'}${who} in ${place}. ${ticking ? 'Tick each one that receives it' : 'Click one to choose it'}, or search.`;
                hint.hidden = false;
                open();
                results.setAttribute('role', ticking ? 'group' : 'listbox');
                if (items.length === 0) { results.replaceChildren(note(data.searching ? `No matching ${noun}${who} in ${place}.` : `No ${noun}s${who} in ${place}.`)); syncHouseholds(); return; }
                // Household on a new record: a tick box on each household (the ticked ones stay ticked while searching).
                const tickRow = (item) => {
                    const id = String(item.id);
                    known.set(id, item);
                    const box = Object.assign(document.createElement('input'), { type: 'checkbox', className: 'form-check-input', checked: picked.has(id) });
                    box.dataset.pickId = id;
                    box.dataset.pickName = item.name;
                    box.dataset.summarySkip = '';
                    box.addEventListener('change', () => { if (box.checked) picked.set(id, item.name); else picked.delete(id); renderPicked(); });
                    const name = Object.assign(document.createElement('strong'), { textContent: item.name });
                    name.append(...badges(item.groups));
                    const text = document.createElement('span');
                    text.className = 'ast-pick-text';
                    text.append(name, Object.assign(document.createElement('span'), { textContent: item.meta }));
                    if (item.check) text.append(checkBadge());
                    if (item.claimed) text.append(Object.assign(document.createElement('span'), { className: 'ast-claimed', textContent: item.claimed }));
                    const row = document.createElement('label');
                    row.className = 'case-lookup-option ast-hh-option';
                    row.append(box, text);
                    return row;
                };
                if (ticking) {
                    results.replaceChildren(...items.map(tickRow), ...(total > items.length ? [note(`Showing the first ${items.length} of ${total}. Search to find the others.`)] : []));
                    syncHouseholds();
                    return;
                }
                results.replaceChildren(...items.map((item) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'case-lookup-option';
                    button.setAttribute('role', 'option');
                    const name = document.createElement('strong');
                    name.textContent = item.name;
                    name.append(...badges(item.groups));
                    const meta = document.createElement('span');
                    meta.textContent = item.meta;
                    button.append(name, meta);
                    if (item.check) button.append(checkBadge());
                    // Household already served for the chosen incident: shown in the list (the server refuses a second claim).
                    if (item.claimed) { const claimed = document.createElement('span'); claimed.className = 'ast-claimed'; claimed.textContent = item.claimed; button.append(claimed); }
                    button.addEventListener('click', () => choose(item));
                    return button;
                }), ...(total > items.length ? [note(`Showing the first ${items.length} of ${total}. Search to find the others.`)] : []));
            } catch (error) {
                if (current === sequence) results.replaceChildren(note('The list could not be loaded. Check the connection and try again.'));
            }
        };
        const onPurok = () => {
            query.value = '';
            query.disabled = purok.value === '';
            query.placeholder = type() === 'household' ? 'Search household no., head or member name' : 'Search a name';
            if (purok.value === '') { hint.textContent = defaultHint; hint.hidden = false; load(''); return; }
            load('');   // the list opens when the box is used
        };
        // Selected names: the chips (with Remove), the hidden selected_ids[] and the tick boxes shown.
        renderPicked = () => {
            pickedInputs.replaceChildren(...[...picked].map(([id, name]) => Object.assign(document.createElement('input'), { type: 'hidden', name: 'selected_ids[]', value: id })));
            const chipsIn = isTicking() && hhList ? hhList : pickedList;
            if (chipsIn !== pickedList) pickedList.replaceChildren();
            else if (hhList) hhList.replaceChildren();
            chipsIn.replaceChildren(...[...picked].map(([id, name]) => {
                const chip = document.createElement('li');
                const remove = Object.assign(document.createElement('button'), { type: 'button', textContent: '×' });
                remove.setAttribute('aria-label', `Remove ${name}`);
                remove.addEventListener('click', () => { picked.delete(id); renderPicked(); });
                chip.append(Object.assign(document.createElement('span'), { textContent: name }), remove);
                return chip;
            }));
            pickedCount.textContent = String(picked.size);
            pickedView.hidden = !isPick() || picked.size === 0;
            [...picker.querySelectorAll('[data-pick-id]')].forEach((box) => { box.checked = picked.has(box.dataset.pickId); });
            renderCount();
            syncHouseholds();
        };
        const syncPick = () => {
            const on = isPick();
            bulkToggle.hidden = on;
            pickAll.hidden = !on;
            pickClear.hidden = !on;
            showList(on);
            renderPicked();
        };
        const resetPicked = () => { picked.clear(); renderPicked(); };
        pickRadios.forEach((radio) => radio.addEventListener('change', () => { bulkSearch.value = ''; syncPick(); load(''); }));
        pickAll.addEventListener('click', () => {
            [...bulkNames.querySelectorAll('[data-pick-id]')].forEach((box) => { const item = box.closest('label'); picked.set(box.dataset.pickId, item ? item.querySelector('strong').textContent : ''); });
            renderPicked();
        });
        pickClear.addEventListener('click', resetPicked);
        // Household / Individual: the ticks are kept when the Purok or Sector changes (a fire can reach the next Purok).
        purok.addEventListener('change', () => { if (!isTicking()) resetPicked(); onPurok(); });
        if (hhTools) {
            // Select all: everyone in the list as filtered (Purok, Sector, search), not only the rows shown — e.g. every
            // PWD in the barangay. The server sends their ids and names (up to the most that can be ticked).
            const allButton = hhTools.querySelector('[data-ast-hh-all]');
            allButton.addEventListener('click', async () => {
                allButton.disabled = true;
                try {
                    const term = query.value.trim();
                    const data = await (await fetch(lookupUrl(term.replace(/\s+/g, '').length >= 2 ? term : '', '&pick=1'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json();
                    (Array.isArray(data.results) ? data.results : []).forEach((item) => {
                        const id = String(item.id);
                        picked.set(id, item.name);
                        if (!known.has(id)) known.set(id, { id: item.id, name: item.name, purok: item.purok, receiver: mode() === 'resident' ? item.name : '' });
                    });
                } catch (error) {
                    [...results.querySelectorAll('[data-pick-id]')].forEach((box) => { picked.set(box.dataset.pickId, box.dataset.pickName || ''); });
                } finally {
                    allButton.disabled = false;
                    renderPicked();
                }
            });
            hhTools.querySelector('[data-ast-hh-clear]').addEventListener('click', resetPicked);
        }
        // A group: every Purok at once (the Purok can still narrow it); Household: pick from the list.
        const onType = () => {
            clear();
            if (queryLabel) queryLabel.firstChild.textContent = labels[choice()] || (isSector() ? `${sectorName()} ` : 'Resident ');
            if (purok.value === '') purok.value = 'all';
            bulkSearch.value = '';
            picked.clear();
            syncGroupMode();
            syncPick();
            onPurok();
        };
        $$('[data-ast-type]').forEach((radio) => radio.addEventListener('change', onType));
        if (groupSelect) groupSelect.addEventListener('change', onType);
        bulkToggle.addEventListener('click', () => {
            const on = bulkList.hidden;
            showList(on);
            if (on) bulkSearch.focus();
            else if (bulkSearch.value !== '') { bulkSearch.value = ''; load(''); }
        });
        let bulkTimer = 0;
        bulkSearch.addEventListener('input', () => {
            window.clearTimeout(bulkTimer);
            const term = bulkSearch.value.trim();
            bulkTimer = window.setTimeout(() => load(term.replace(/\s+/g, '').length >= 2 ? term : ''), 250);
        });
        bulkSearch.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
        // Related incident (optional): only the Puroks it affected can be chosen — the other Puroks are disabled, and
        // several affected Puroks are listed together as "All affected Puroks". The whole barangay, an incident at a
        // place only, or None leave every Purok open. Ticked households outside the area are unticked; the server
        // checks it again on save. The list is loaded again, so the households that already received it are marked.
        const incident = form.querySelector('[data-ast-incident]');
        const incidentArea = form.querySelector('[data-ast-incident-area]');
        const allOption = purok.querySelector('[data-ast-all-puroks]');
        const allText = allOption ? allOption.textContent : 'All Puroks';
        const purokLabel = (value) => { const option = [...purok.options].find((o) => o.value === value); return option ? option.textContent.trim() : ''; };
        const syncIncident = (move) => {
            if (!incident || !incidentArea) return;
            const option = incident.selectedOptions[0];
            const affected = (incident.value !== '' && option ? option.dataset.astPuroks || '' : '').split(',').filter((value) => value === 'all' || (value !== '' && [...purok.options].some((o) => o.value === value)));
            const whole = affected.includes('all');
            areas = whole ? [] : affected;
            const names = areas.map(purokLabel).join(', ');
            [...purok.options].forEach((o) => {
                if (o.value === '') return;
                if (o.value === 'all') {
                    o.disabled = areas.length === 1;
                    o.textContent = areas.length > 1 ? `All affected Puroks (${names})` : allText;
                } else o.disabled = areas.length > 0 && !areas.includes(o.value);
            });
            let text = '';
            if (whole) text = 'Affected area: the whole barangay.';
            else if (areas.length > 0) {
                text = `Affected area: ${names}. Only ${areas.length === 1 ? 'its' : 'their'} households and residents can be chosen; to give to another Purok, change the incident or choose None.`;
                const target = areas.length > 1 ? 'all' : areas[0];
                const allowed = areas.includes(purok.value) || (purok.value === 'all' && areas.length > 1);
                if (move || !allowed) purok.value = target;
                // Ticked households outside the area are unticked.
                if (isTicking()) {
                    let removed = 0;
                    [...picked.keys()].forEach((id) => { const item = known.get(id); if (item && item.purok && !areas.includes(String(item.purok))) { picked.delete(id); removed += 1; } });
                    if (removed > 0) { text += ` ${removed} ticked ${tickNoun(removed)} ${removed === 1 ? 'was' : 'were'} outside the area and ${removed === 1 ? 'was' : 'were'} unticked.`; renderPicked(); }
                }
            }
            // None (or no Purok recorded on the incident): every Purok is open again; the Purok chosen stays.
            incidentArea.textContent = text;
            incidentArea.hidden = text === '';
        };
        if (incident) incident.addEventListener('change', () => {
            const before = purok.value;
            if (isPick()) resetPicked();   // Group, only the names selected: the names are ticked again for the new area
            syncIncident(true);
            if (purok.value !== before) purok.dispatchEvent(new Event('change'));
            else if (isGroup() || !search.hidden) onPurok();
        });
        if (sectorSelect) sectorSelect.addEventListener('change', () => { if (!search.hidden) onPurok(); });
        syncIncident(false);
        if (purok.value === '') purok.value = 'all';
        if (isTicking()) search.hidden = false;   // the list stays open; the ticked households are listed above it
        syncGroupMode();
        syncPick();
        if (isGroup() || !search.hidden) onPurok();   // the list of the Purok is shown right away
        query.addEventListener('focus', open);
        query.addEventListener('click', open);
        query.addEventListener('input', () => {
            window.clearTimeout(timer);
            const term = query.value.trim();
            open();
            timer = window.setTimeout(() => load(term.replace(/\s+/g, '').length >= 2 ? term : ''), 250);
        });
        picker.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') { close(); query.focus(); }
            if (event.key === 'ArrowDown' && event.target === query) { const first = results.querySelector('button.case-lookup-option, .ast-hh-option input'); if (first) { event.preventDefault(); open(); first.focus(); } }
        });
        document.addEventListener('click', (event) => { if (!picker.contains(event.target)) close(); });
        change.addEventListener('click', () => {
            clear();
            if (purok.value !== '') load('');
            (purok.value !== '' ? query : purok).focus();
        });
    }

    $$('[data-ast-record-as]').forEach((radio) => radio.addEventListener('change', syncRecordAs));
    syncForm();
    syncRecordAs();
    syncRelationship();
})();
