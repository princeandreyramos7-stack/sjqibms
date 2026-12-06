// Disaster Management pages.
// List: sort headers and pagination are links loaded in place by Live Search (app.js, data-live-page); after each update
// the results report the chosen sort in [data-drr-state], which is copied into the filter form's hidden fields, so typing
// a search keeps the sort. Form: the Incident Details section is shown only when the type is Incident.
// Without JavaScript every link is a normal page load, and the server validates everything again on save.
(() => {
    const form = document.querySelector('[data-drr-form]');
    if (form) {
        const field = (name) => form.querySelector(`[data-drr-field="${name}"]`);
        document.addEventListener('live-search:updated', (event) => {
            const source = event.target.querySelector('[data-drr-state]');
            if (!source) return;
            let state;
            try { state = JSON.parse(source.dataset.drrState); } catch (error) { return; }
            ['sort', 'dir'].forEach((name) => { const input = field(name); if (input && typeof state[name] === 'string') input.value = state[name]; });
        });
        // Reset also clears the hidden sort fields (app.js clears only the visible fields); runs before app.js's handler.
        form.addEventListener('click', (event) => {
            if (!event.target.closest('[data-live-reset]')) return;
            ['sort', 'dir'].forEach((name) => { const input = field(name); if (input) input.value = ''; });
        }, true);
    }

    // Record form: Incident Details only for incidents; Hazard type for incidents and drills; the warning levels follow
    // the hazard (Typhoon → wind signals, Flood / landslide → rainfall warnings, others → Advisory); Whole barangay and
    // the single areas exclude each other. The server checks all of it again on save.
    const recordForm = document.querySelector('[data-drr-record-form]');
    if (recordForm) {
        const type = recordForm.querySelector('[data-drr-type]');
        const incident = recordForm.querySelector('[data-drr-incident]');
        const hazardBlock = recordForm.querySelector('[data-drr-hazard-block]');
        const hazard = recordForm.querySelector('[data-drr-record-hazard]');
        const warning = recordForm.querySelector('[data-drr-warning]');
        const hazardTypes = (hazardBlock?.dataset.types || '').split(',');
        let groups = {};
        try { groups = JSON.parse(warning?.dataset.warnings || '{}'); } catch (error) { groups = {}; }
        const fillWarnings = () => {
            if (!warning || !hazard) return;
            const options = groups[hazard.value] || groups[''] || {};
            const current = warning.value;
            warning.querySelectorAll('option').forEach((option) => { if (option.value !== '') option.remove(); });
            Object.entries(options).forEach(([value, label]) => warning.add(new Option(label, value)));
            warning.value = Object.prototype.hasOwnProperty.call(options, current) ? current : '';
        };
        const sync = () => {
            const shown = type.value === 'incident';
            incident.hidden = !shown;
            incident.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
            if (hazardBlock) {
                const needsHazard = hazardTypes.includes(type.value);
                hazardBlock.hidden = !needsHazard;
                hazard.disabled = !needsHazard;
            }
        };
        type.addEventListener('change', sync);
        if (hazard) hazard.addEventListener('change', fillWarnings);
        sync();

        const areas = recordForm.querySelector('[data-drr-areas]');
        if (areas) {
            const boxes = [...areas.querySelectorAll('input[type="checkbox"]')];
            const summary = areas.querySelector('[data-drr-areas-summary]');
            const update = () => { summary.value = boxes.filter((box) => box.checked).map((box) => box.dataset.areaLabel).join(', '); };
            areas.addEventListener('change', (event) => {
                const box = event.target.closest('input[type="checkbox"]');
                if (!box || !box.checked) { update(); return; }
                if (box.hasAttribute('data-drr-whole')) boxes.forEach((other) => { if (other !== box) other.checked = false; });
                else boxes.forEach((other) => { if (other.hasAttribute('data-drr-whole')) other.checked = false; });
                update();
            });
            update();
        }
    }

    // Shows a block only while a condition holds; hidden fields are disabled so they are not sent.
    const toggle = (block, shown) => {
        block.hidden = !shown;
        block.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
    };

    // Hazard form: "Describe the hazard" only for Other.
    const hazardForm = document.querySelector('[data-drr-hazard-form]');
    if (hazardForm) {
        const hazardType = hazardForm.querySelector('[data-drr-hazard-type]');
        const other = hazardForm.querySelector('[data-drr-hazard-other]');
        const sync = () => toggle(other, hazardType.value === 'other');
        hazardType.addEventListener('change', sync);
        sync();
    }

    // Family picker (check-in and relief): choose the Purok, then any member of the family from a compact dropdown served
    // by disaster_family_lookup.php. Picking fills the number of family members when the form has that field.
    const picker = document.querySelector('[data-drr-family-picker]');
    if (picker) {
        const hiddenId = picker.querySelector('[data-drr-family-id]');
        const selected = picker.querySelector('[data-drr-family-selected]');
        const search = picker.querySelector('[data-drr-family-search]');
        const purok = picker.querySelector('[data-drr-family-purok]');
        const query = picker.querySelector('[data-drr-family-query]');
        const results = picker.querySelector('[data-drr-family-results]');
        const hint = picker.querySelector('[data-drr-family-hint]');
        const change = picker.querySelector('[data-drr-family-change]');
        const members = document.querySelector('[data-drr-family-members]');
        const group = picker.querySelector('[data-drr-family-group]');
        const allPuroks = picker.querySelector('[data-drr-all-puroks]');
        // Check-in: the chosen family's members as a checklist (all ticked); the persons count follows the ticks.
        const checklist = document.querySelector('[data-drr-member-checks]');
        const memberHint = document.querySelector('[data-drr-member-hint]');
        const memberSummary = document.querySelector('[data-drr-member-summary]');
        const countTicked = () => {
            if (!checklist) return;
            const ticked = [...checklist.querySelectorAll('input[type="checkbox"]:checked')];
            if (members) members.value = ticked.length > 0 ? String(ticked.length) : '';
            if (memberSummary) memberSummary.value = ticked.map((box) => box.dataset.memberName).join(', ');
        };
        const loadMembers = async (residentId) => {
            checklist.replaceChildren();
            memberHint.textContent = 'Loading the family members…';
            try {
                const response = await fetch(`disaster_family_lookup.php?members=${encodeURIComponent(residentId)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : { members: [] };
                const list = Array.isArray(data.members) ? data.members : [];
                checklist.replaceChildren(...list.map((member) => {
                    const label = document.createElement('label');
                    label.className = 'form-check drr-member-check';
                    const box = document.createElement('input');
                    box.className = 'form-check-input';
                    box.type = 'checkbox';
                    box.name = 'member_ids[]';
                    box.value = String(member.id);
                    box.checked = true;
                    box.dataset.memberName = member.name;
                    const text = document.createElement('span');
                    const name = document.createElement('strong');
                    name.textContent = member.name;
                    const age = document.createElement('span');
                    age.className = 'drr-muted';
                    age.textContent = member.age ? ` ${member.age}` : '';
                    text.append(name, age);
                    (Array.isArray(member.groups) ? member.groups : []).forEach((group) => {
                        const badge = document.createElement('span');
                        badge.className = `drr-group drr-group-${group.key}`;
                        badge.textContent = group.label;
                        text.append(' ', badge);
                    });
                    label.append(box, ' ', text);
                    return label;
                }));
                memberHint.textContent = list.length === 0 ? 'No active members were found for this family.' : 'Untick anyone who did not come.';
            } catch (error) {
                memberHint.textContent = 'The family members could not be loaded. Check the connection and choose the family again.';
            }
            countTicked();
        };
        if (checklist) { checklist.addEventListener('change', countTicked); countTicked(); }
        let timer = 0;
        let sequence = 0;
        const open = () => { if (purok.value !== '') { results.hidden = false; query.setAttribute('aria-expanded', 'true'); } };
        const close = () => { results.hidden = true; query.setAttribute('aria-expanded', 'false'); };
        const note = (text) => { const line = document.createElement('p'); line.className = 'case-lookup-empty'; line.textContent = text; return line; };
        const choose = (item) => {
            hiddenId.value = String(item.id);
            selected.querySelector('[data-drr-family-name]').textContent = item.name;
            selected.querySelector('[data-drr-family-meta]').textContent = item.checked_in ? `${item.meta} · ${item.checked_in}` : item.meta;
            selected.classList.remove('is-empty');
            selected.classList.toggle('is-warning', Boolean(item.checked_in));
            change.hidden = false;
            search.hidden = true;
            results.replaceChildren();
            close();
            query.value = '';
            if (checklist) loadMembers(item.id);
            else if (members) members.value = String(item.members || 1);
        };
        const load = async (term) => {
            if (purok.value === '') { results.replaceChildren(); close(); return; }
            const current = ++sequence;
            try {
                const groupValue = group ? group.value : '';
                const response = await fetch(`disaster_family_lookup.php?purok=${encodeURIComponent(purok.value)}&group=${encodeURIComponent(groupValue)}&q=${encodeURIComponent(term)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : { results: [] };
                if (current !== sequence) return;
                const items = Array.isArray(data.results) ? data.results : [];
                const total = Number(data.total) || items.length;
                const place = data.purok || 'this Purok';
                const who = data.group ? ` (${data.group})` : '';
                hint.textContent = data.searching ? `${total} matching resident${total === 1 ? '' : 's'}${who} in ${place}.` : `${total} active resident${total === 1 ? '' : 's'}${who} in ${place}. Click the box to see the list, or type a name.`;
                if (items.length === 0) { results.replaceChildren(note(data.searching ? `No matching resident${who} in ${place}.` : (data.group ? `No active residents${who} in ${place}.` : 'No active residents are registered in this Purok.'))); return; }
                results.replaceChildren(...items.map((item) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'case-lookup-option';
                    button.setAttribute('role', 'option');
                    const name = document.createElement('strong');
                    name.textContent = item.name;
                    (Array.isArray(item.groups) ? item.groups : []).forEach((tag) => {
                        const badge = document.createElement('span');
                        badge.className = `drr-group drr-group-${tag.key} drr-option-tag`;
                        badge.textContent = tag.label;
                        name.append(badge);
                    });
                    const meta = document.createElement('span');
                    meta.textContent = item.checked_in ? `${item.meta} · ${item.checked_in}` : item.meta;
                    button.append(name, meta);
                    button.addEventListener('click', () => choose(item));
                    return button;
                }), ...(total > items.length ? [note(`Showing the first ${items.length} of ${total}. Type a name to find others.`)] : []));
            } catch (error) {
                if (current === sequence) results.replaceChildren(note('The resident list could not be loaded. Check the connection and try again.'));
            }
        };
        const onPurok = () => {
            query.value = '';
            query.disabled = purok.value === '';
            query.placeholder = purok.value === '' ? 'Select a Purok first' : 'Click to see the residents, or type a name';
            if (purok.value === '') { hint.textContent = 'Select the Purok, then pick any member of the family from the list.'; load(''); return; }
            load('').then(() => { open(); query.focus(); });
        };
        purok.addEventListener('change', onPurok);
        // Priority group: lists only Senior / Under 5 / PWD / Solo Parent residents; "All Puroks" needs a group.
        if (group && allPuroks) {
            group.addEventListener('change', () => {
                allPuroks.disabled = group.value === '';
                if (group.value === '' && purok.value === 'all') purok.value = '';
                onPurok();
            });
        }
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
            if (event.key === 'ArrowDown' && event.target === query) { const first = results.querySelector('.case-lookup-option'); if (first) { event.preventDefault(); open(); first.focus(); } }
        });
        document.addEventListener('click', (event) => { if (!picker.contains(event.target)) close(); });
        change.addEventListener('click', () => {
            hiddenId.value = '';
            selected.querySelector('[data-drr-family-name]').textContent = 'No family selected';
            selected.querySelector('[data-drr-family-meta]').textContent = 'Select the Purok, then choose any member of the family.';
            selected.classList.add('is-empty');
            selected.classList.remove('is-warning');
            change.hidden = true;
            search.hidden = false;
            if (purok.value !== '') load('');
            (purok.value !== '' ? query : purok).focus();
        });
    }

    // Contact form: role and position for members, category for hotlines.
    const contactForm = document.querySelector('[data-drr-contact-form]');
    if (contactForm) {
        const contactType = contactForm.querySelector('[data-drr-contact-type]');
        const sync = () => {
            const member = contactType.value === 'member';
            contactForm.querySelectorAll('[data-drr-member-only]').forEach((block) => toggle(block, member));
            contactForm.querySelectorAll('[data-drr-hotline-only]').forEach((block) => toggle(block, !member));
        };
        contactType.addEventListener('change', sync);
        sync();

        // Member picker: find the member in Residents / Officials (disaster_member_lookup.php). Picking links the
        // record and fills the name (read-only while linked) and an empty contact number. Unlink allows a typed name.
        const memberPicker = contactForm.querySelector('[data-drr-member-picker]');
        if (memberPicker) {
            const nameInput = contactForm.querySelector('[data-drr-contact-name]');
            const numberInput = contactForm.querySelector('#contact_number');
            const residentId = memberPicker.querySelector('[data-drr-pick-resident]');
            const personnelId = memberPicker.querySelector('[data-drr-pick-personnel]');
            const pickSearch = memberPicker.querySelector('[data-drr-pick-search]');
            const pickQuery = memberPicker.querySelector('[data-drr-pick-query]');
            const pickResults = memberPicker.querySelector('[data-drr-pick-results]');
            const pickSelected = memberPicker.querySelector('[data-drr-pick-selected]');
            let pickTimer = 0;
            let pickSequence = 0;
            const pickClose = () => { pickResults.hidden = true; pickQuery.setAttribute('aria-expanded', 'false'); };
            const pickNote = (text) => { const line = document.createElement('p'); line.className = 'case-lookup-empty'; line.textContent = text; return line; };
            const pick = (item) => {
                residentId.value = item.kind === 'resident' ? String(item.id) : '';
                personnelId.value = item.kind === 'personnel' ? String(item.id) : '';
                pickSelected.querySelector('[data-drr-pick-name]').textContent = item.name;
                pickSelected.querySelector('[data-drr-pick-meta]').textContent = item.detail;
                pickSelected.classList.remove('is-empty');
                pickSelected.hidden = false;
                pickSearch.hidden = true;
                nameInput.value = item.name;
                nameInput.readOnly = true;
                if (numberInput && numberInput.value.trim() === '' && item.contact) numberInput.value = item.contact;
                pickResults.replaceChildren();
                pickClose();
                pickQuery.value = '';
            };
            const pickLoad = async (term) => {
                const current = ++pickSequence;
                if (term.replace(/\s+/g, '').length < 2) { pickResults.replaceChildren(); pickClose(); return; }
                try {
                    const response = await fetch(`disaster_member_lookup.php?q=${encodeURIComponent(term)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    const data = response.ok ? await response.json() : { results: [] };
                    if (current !== pickSequence) return;
                    const items = Array.isArray(data.results) ? data.results : [];
                    pickResults.hidden = false;
                    pickQuery.setAttribute('aria-expanded', 'true');
                    if (items.length === 0) { pickResults.replaceChildren(pickNote('No matching resident or official. You can type the name below instead.')); return; }
                    pickResults.replaceChildren(...items.map((item) => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'case-lookup-option';
                        button.setAttribute('role', 'option');
                        const name = document.createElement('strong');
                        name.textContent = item.name;
                        const meta = document.createElement('span');
                        meta.textContent = item.detail;
                        button.append(name, meta);
                        button.addEventListener('click', () => pick(item));
                        return button;
                    }));
                } catch (error) {
                    if (current === pickSequence) { pickResults.hidden = false; pickResults.replaceChildren(pickNote('The list could not be loaded. Check the connection and try again.')); }
                }
            };
            pickQuery.addEventListener('input', () => {
                window.clearTimeout(pickTimer);
                const term = pickQuery.value.trim();
                pickTimer = window.setTimeout(() => pickLoad(term), 250);
            });
            memberPicker.querySelector('[data-drr-pick-clear]').addEventListener('click', () => {
                residentId.value = '';
                personnelId.value = '';
                pickSelected.hidden = true;
                pickSearch.hidden = false;
                nameInput.readOnly = false;
                nameInput.focus();
            });
            memberPicker.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') { pickClose(); pickQuery.focus(); }
                if (event.key === 'ArrowDown' && event.target === pickQuery) { const first = pickResults.querySelector('.case-lookup-option'); if (first) { event.preventDefault(); first.focus(); } }
            });
            document.addEventListener('click', (event) => { if (!memberPicker.contains(event.target)) pickClose(); });
            // Hotlines have no link: the toggle above disables the hidden ids, and the name must be editable.
            contactType.addEventListener('change', () => { if (contactType.value !== 'member') nameInput.readOnly = false; else if (residentId.value || personnelId.value) nameInput.readOnly = true; });
        }
    }
})();
