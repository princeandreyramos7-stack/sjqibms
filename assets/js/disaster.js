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

    // Record form: Hazard and Alert level for incidents and drills; Venue for preparedness and mitigation; Incident
    // Details for incidents only. The Status list follows the type (Incident: Monitoring / Ongoing / Recovery / Closed,
    // default Ongoing; others: Planned / Ongoing / Completed / Cancelled, default Planned). "Whole barangay" renames the
    // purok list to "Most affected puroks". The End cannot be before the Start. The server checks all of it again.
    const recordForm = document.querySelector('[data-drr-record-form]');
    if (recordForm) {
        const type = recordForm.querySelector('[data-drr-type]');
        const incident = recordForm.querySelector('[data-drr-incident]');
        const status = recordForm.querySelector('[data-drr-status]');
        const statusHelp = recordForm.querySelector('[data-drr-status-help]');
        const typeBlocks = [...recordForm.querySelectorAll('[data-drr-hazard-block], [data-drr-alert-block], [data-drr-venue-block]')];
        const parse = (value) => { try { return JSON.parse(value || '{}'); } catch (error) { return {}; } };
        const statusSets = parse(status?.dataset.statuses);
        const statusDefaults = parse(status?.dataset.defaults);
        let statusGroup = type.value === 'incident' ? 'incident' : '';
        const showBlock = (block, shown) => {
            block.hidden = !shown;
            block.querySelectorAll('input, select, textarea').forEach((input) => { input.disabled = !shown; });
        };
        const fillStatuses = () => {
            if (!status) return;
            const group = type.value === 'incident' ? 'incident' : '';
            if (group === statusGroup && status.options.length) return;
            statusGroup = group;
            const options = statusSets[group] || {};
            status.querySelectorAll('option').forEach((option) => option.remove());
            Object.entries(options).forEach(([value, label]) => status.add(new Option(label, value)));
            status.value = statusDefaults[group] || Object.keys(options)[0] || '';
            if (statusHelp) statusHelp.textContent = group === 'incident' ? 'Incident: Monitoring → Ongoing → Recovery → Closed.' : 'Activity: Planned → Ongoing → Completed or Cancelled.';
        };
        // Incident: "What happened" + "Actions taken". Activity: "Description / Purpose", and "Actions taken / Results"
        // only while Ongoing or Completed. The hidden field stays enabled, so a text already written is kept on save.
        const description = recordForm.querySelector('[data-drr-description]');
        const actionsField = recordForm.querySelector('[data-drr-actions-field]');
        const relabel = (block, kind) => {
            if (!block) return;
            const label = block.querySelector('label');
            const box = block.querySelector('textarea');
            if (label) label.textContent = label.dataset['label' + kind];
            if (box) box.placeholder = box.dataset['placeholder' + kind];
        };
        const syncText = () => {
            const isIncident = type.value === 'incident';
            const kind = isIncident ? 'Incident' : 'Activity';
            relabel(description, kind);
            relabel(actionsField, kind);
            if (actionsField) actionsField.hidden = !(isIncident || ['ongoing', 'completed'].includes(status?.value));
        };
        const sync = () => {
            if (incident) showBlock(incident, type.value === 'incident');
            typeBlocks.forEach((block) => showBlock(block, (block.dataset.types || '').split(',').includes(type.value)));
        };
        type.addEventListener('change', () => { sync(); fillStatuses(); syncText(); });
        status?.addEventListener('change', syncText);
        sync();
        syncText();

        const start = recordForm.querySelector('[data-drr-start]');
        const end = recordForm.querySelector('[data-drr-end]');
        if (start && end) {
            const limitEnd = () => { end.min = start.value || ''; };
            start.addEventListener('change', limitEnd);
            limitEnd();
        }

        const areas = recordForm.querySelector('[data-drr-areas]');
        if (areas) {
            const whole = areas.querySelector('[data-drr-whole]');
            const label = areas.querySelector('[data-drr-purok-label]');
            const puroks = [...areas.querySelectorAll('input[name="area_ids[]"]')];
            const summary = areas.querySelector('[data-drr-areas-summary]');
            const update = () => {
                const ticked = puroks.filter((box) => box.checked).map((box) => box.dataset.areaLabel);
                if (label) label.textContent = whole?.checked ? label.dataset.labelWhole : label.dataset.labelPuroks;
                summary.value = whole?.checked ? 'Whole barangay' + (ticked.length ? ' · Most affected: ' + ticked.join(', ') : '') : (ticked.join(', ') || areas.dataset.emptySummary || '');
            };
            areas.addEventListener('change', update);
            update();
        }

        // Venue: typed, with suggestions from the buildings in Manage Areas (filtered while typing). A new name is added
        // as a Building when the record is saved. × removes a building from the suggestions (deactivated, never
        // deleted) after the usual confirmation, without leaving the form.
        const venueBox = recordForm.querySelector('[data-drr-venue]');
        if (venueBox) {
            const input = venueBox.querySelector('[data-drr-venue-input]');
            const list = venueBox.querySelector('[data-drr-venue-list]');
            const help = recordForm.querySelector('[data-drr-venue-help]');
            const helpText = help ? help.textContent : '';
            const csrf = recordForm.querySelector('input[name="csrf_token"]');
            let venues = parse(venueBox.dataset.venues);
            if (!Array.isArray(venues)) venues = [];
            const norm = (text) => text.replace(/\s+/g, ' ').trim().toLowerCase();
            const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); };
            const render = () => {
                const typed = norm(input.value);
                const shown = venues.filter((venue) => typed === '' || norm(venue.name).includes(typed)).slice(0, 30);
                list.replaceChildren();
                shown.forEach((venue) => {
                    const row = document.createElement('div');
                    row.className = 'drr-venue-row';
                    const pick = document.createElement('button');
                    pick.type = 'button';
                    pick.className = 'case-lookup-option';
                    pick.setAttribute('role', 'option');
                    pick.textContent = venue.name;
                    pick.addEventListener('click', () => { input.value = venue.name; close(); input.dispatchEvent(new Event('input', { bubbles: true })); input.focus(); close(); });
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'drr-venue-remove';
                    remove.textContent = '×';
                    remove.title = 'Remove ' + venue.name + ' from the suggestions';
                    remove.setAttribute('aria-label', remove.title);
                    remove.dataset.formConfirm = 'custom';
                    remove.dataset.dialogEvent = '';
                    remove.dataset.dialogHeading = 'Remove ' + venue.name + ' from the suggestions?';
                    remove.dataset.dialogMessage = 'It will no longer be suggested as a venue. Nothing is deleted: records that use it keep it, and it can be turned back on in Manage Areas or by typing its name again.';
                    remove.dataset.dialogConfirm = 'Remove';
                    remove.dataset.dialogDismiss = 'Cancel';
                    remove.dataset.dialogDanger = 'true';
                    remove.dataset.venueId = String(venue.id);
                    remove.dataset.venueName = venue.name;
                    row.append(pick, remove);
                    list.append(row);
                });
                if (input.value.trim() !== '' && !venues.some((venue) => norm(venue.name) === typed)) {
                    const note = document.createElement('p');
                    note.className = 'drr-venue-new';
                    note.textContent = '“' + input.value.replace(/\s+/g, ' ').trim() + '” will be added as a new venue when you save.';
                    list.append(note);
                }
                list.hidden = list.childElementCount === 0;
                input.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
            };
            input.addEventListener('focus', render);
            input.addEventListener('input', render);
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') close();
                if (event.key === 'ArrowDown') { const first = list.querySelector('.case-lookup-option'); if (first) { event.preventDefault(); first.focus(); } }
            });
            list.addEventListener('keydown', (event) => {
                const options = [...list.querySelectorAll('.case-lookup-option')];
                const index = options.indexOf(document.activeElement);
                if (event.key === 'Escape') { close(); input.focus(); }
                if (index < 0) return;
                if (event.key === 'ArrowDown' && options[index + 1]) { event.preventDefault(); options[index + 1].focus(); }
                if (event.key === 'ArrowUp') { event.preventDefault(); (options[index - 1] || input).focus(); }
            });
            // Clicks inside the list keep it open; a click anywhere else closes it.
            document.addEventListener('click', (event) => { if (!venueBox.contains(event.target) && !event.target.closest('dialog')) close(); });
            list.addEventListener('form-dialog-confirmed', async (event) => {
                const button = event.target.closest('.drr-venue-remove');
                if (!button) return;
                const body = new FormData();
                body.append('csrf_token', csrf ? csrf.value : '');
                body.append('id', button.dataset.venueId);
                let reply = {};
                try {
                    const response = await fetch(venueBox.dataset.action, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    reply = await response.json();
                    if (!response.ok) throw new Error(reply.error || 'The venue could not be removed.');
                } catch (error) {
                    if (help) { help.textContent = error.message || 'The venue could not be removed. No changes were made.'; help.classList.add('text-danger'); }
                    return;
                }
                venues = venues.filter((venue) => String(venue.id) !== button.dataset.venueId);
                if (help) { help.textContent = reply.message || helpText; help.classList.remove('text-danger'); }
                render();
                input.focus();
            });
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

        // Areas: each area has Low / Medium / High buttons (radios). Clicking a level includes the area with that level;
        // clicking the chosen level again removes it. An area that already has the chosen hazard is marked and locked
        // (edit that entry instead). Edit form (data-single): one area only, so choosing one clears the others.
        // "+ Add area" adds a typed area as a new row; it is added to Areas when the form is saved.
        // A level on All Puroks shows on every Purok ("Same as All Puroks"); clicking another level on a Purok changes
        // only that Purok, and clicking that level again puts it back to the All Puroks level. Only Puroks with a
        // different level are saved as their own entry (the server leaves out the ones with the same level).
        const pick = hazardForm.querySelector('[data-drr-area-pick]');
        if (pick) {
            const single = pick.dataset.single === '1';
            let recorded = {};
            try { recorded = JSON.parse(pick.dataset.recorded || '{}') || {}; } catch (error) { recorded = {}; }
            const levels = { low: 'Low', medium: 'Medium', high: 'High' };
            const summary = hazardForm.querySelector('[data-drr-area-summary]');
            const newRows = pick.querySelector('[data-drr-area-new-rows]');
            const rows = () => [...pick.querySelectorAll('[data-drr-area-row]')];
            const radios = () => [...pick.querySelectorAll('input[type="radio"]')];
            const allRow = single ? null : pick.querySelector('[data-drr-area-row][data-all]');
            const levelOf = (row) => { const checked = row.querySelector('input[type="radio"]:checked'); return checked ? checked.value : ''; };
            const setLevel = (row, level) => row.querySelectorAll('input[type="radio"]').forEach((input) => { input.checked = input.value === level; });
            const syncAll = () => {
                if (!allRow) return;
                const allLevel = allRow.classList.contains('is-taken') ? '' : levelOf(allRow);
                pick.querySelectorAll('[data-drr-area-row][data-purok]').forEach((row) => {
                    const note = row.querySelector('[data-drr-area-note]');
                    if (row.classList.contains('is-taken')) { row.dataset.inherited = ''; row.classList.remove('is-inherited'); return; }
                    const own = levelOf(row);
                    const was = row.dataset.inherited === '1';
                    // Still following All Puroks unless the user picked a different level on this Purok.
                    let follow = was ? (own === '' || own === row.dataset.shown) : (own === '' || own === allLevel);
                    if (allLevel === '') {
                        if (was && own === row.dataset.shown) setLevel(row, '');
                        follow = false;
                    } else if (follow) setLevel(row, allLevel);
                    row.dataset.inherited = follow ? '1' : '';
                    row.dataset.shown = follow ? allLevel : '';
                    row.classList.toggle('is-inherited', follow);
                    if (note) note.textContent = follow ? 'Same as All Puroks' : (note.dataset.kind || '');
                });
            };
            const syncSummary = () => {
                const parts = rows().map((row) => {
                    if (row.dataset.inherited === '1') return '';
                    const checked = row.querySelector('input[type="radio"]:checked');
                    return checked ? `${row.dataset.name} (${levels[checked.value] || checked.value})` : '';
                }).filter(Boolean);
                if (summary) summary.value = parts.join(', ');
                radios().forEach((input) => { input.dataset.was = input.checked ? '1' : ''; });
            };
            const syncRecorded = () => {
                const taken = recorded[hazardType.value] || {};
                rows().forEach((row) => {
                    if (row.hasAttribute('data-new')) return;
                    const level = taken[row.dataset.area];
                    const note = row.querySelector('[data-drr-area-note]');
                    row.classList.toggle('is-taken', Boolean(level));
                    row.querySelectorAll('input[type="radio"]').forEach((input) => {
                        input.disabled = Boolean(level);
                        if (level) input.checked = false;
                    });
                    if (note) note.textContent = level ? `Recorded: ${levels[level] || level}` : (note.dataset.kind || '');
                });
                syncAll();
                syncSummary();
            };
            pick.addEventListener('click', (event) => {
                const input = event.target.closest('input[type="radio"]');
                if (!input || input.disabled) return;
                // A second click on the chosen level clears it (radios cannot be unticked by themselves).
                if (input.dataset.was === '1') input.checked = false;
                else if (single) radios().forEach((other) => { if (other.name !== input.name) other.checked = false; });
                syncAll();
                syncSummary();
                input.dispatchEvent(new Event('input', { bubbles: true }));
            });
            pick.addEventListener('keyup', (event) => { if (event.target.matches('input[type="radio"]')) { syncAll(); syncSummary(); } });
            pick.addEventListener('click', (event) => {
                const remove = event.target.closest('[data-drr-area-remove]');
                if (!remove) return;
                remove.closest('[data-drr-area-row]').remove();
                syncSummary();
            });
            hazardType.addEventListener('change', syncRecorded);
            syncRecorded();

            const newName = hazardForm.querySelector('[data-drr-area-new]');
            const addButton = hazardForm.querySelector('[data-drr-area-add]');
            const addHelp = hazardForm.querySelector('[data-drr-area-add-help]');
            const addHelpText = addHelp ? addHelp.textContent : '';
            let counter = rows().length + 1000;
            const say = (text, bad) => { if (addHelp) { addHelp.textContent = text || addHelpText; addHelp.classList.toggle('text-danger', Boolean(bad)); } };
            const addArea = () => {
                let name = newName.value.replace(/\s+/g, ' ').trim();
                if (name === '') { say('Type the name of the area first.', true); newName.focus(); return; }
                // Buildings only: a Purok comes from the Purok list in Residents, so it is pointed to (or explained).
                const purok = name.match(/^(?:purok\s*)?(\d{1,2})$/i);
                if (purok) {
                    name = `Purok ${Number(purok[1])}`;
                    if (!rows().some((row) => row.dataset.name.toLowerCase() === name.toLowerCase())) { say(`${name} is not in the Purok list. Puroks come from Residents (Manage Puroks); one added there appears here automatically.`, true); newName.focus(); return; }
                } else if (name.length < 2 || name.length > 120 || !/^[\p{L}\p{N}][\p{L}\p{N}\s&.,'()/\-]*$/u.test(name)) { say('Use 2 to 120 letters, numbers, spaces and & . , \' ( ) / -.', true); newName.focus(); return; }
                const same = rows().find((row) => row.dataset.name.toLowerCase() === name.toLowerCase());
                if (same) {
                    say(`${same.dataset.name} is already in the list: click its risk level.`, false);
                    same.classList.add('is-flash');
                    setTimeout(() => same.classList.remove('is-flash'), 1200);
                    (same.querySelector('input[type="radio"]:not(:disabled)') || newName).focus();
                    newName.value = '';
                    return;
                }
                counter += 1;
                const row = document.createElement('div');
                row.className = 'drr-area-row';
                row.setAttribute('data-drr-area-row', '');
                row.setAttribute('data-new', '');
                row.dataset.name = name;
                const label = document.createElement('div');
                label.className = 'drr-area-name';
                const strong = document.createElement('strong');
                strong.textContent = name;
                const small = document.createElement('small');
                small.textContent = 'New building';
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = `new_area[${counter}]`;
                hidden.value = name;
                label.append(strong, small, hidden);
                const actions = document.createElement('div');
                actions.className = 'drr-area-new-actions';
                const group = document.createElement('div');
                group.className = 'drr-risk-pick';
                group.setAttribute('role', 'radiogroup');
                group.setAttribute('aria-label', `Risk level for ${name}`);
                Object.entries(levels).forEach(([value, text]) => {
                    const option = document.createElement('label');
                    option.className = `drr-risk-option drr-risk-option-${value}`;
                    const input = document.createElement('input');
                    input.type = 'radio';
                    input.name = `new_risk[${counter}]`;
                    input.value = value;
                    const span = document.createElement('span');
                    span.textContent = text;
                    option.append(input, span);
                    group.append(option);
                });
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn doc-action-btn is-view drr-area-remove';
                remove.setAttribute('data-drr-area-remove', '');
                remove.setAttribute('aria-label', `Remove ${name}`);
                remove.textContent = '×';
                actions.append(group, remove);
                row.append(label, actions);
                newRows.append(row);
                newName.value = '';
                say(`${name} was added below the list. Click its risk level.`, false);
                group.querySelector('input').focus();
                syncSummary();
            };
            if (newName && addButton && newRows) {
                addButton.addEventListener('click', addArea);
                newName.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); addArea(); } });
            }
        }
    }

    // Evacuees tab: a center card sets the Center filter (the list reloads in place through Live Search, app.js); the
    // chosen card again clears it. Without JavaScript the card is a plain link to the filtered page.
    document.addEventListener('click', (event) => {
        const card = event.target.closest('a[data-drr-center-filter]');
        const select = document.querySelector('#evac-center');
        if (!card || !select || !select.form || select.form.dataset.liveSearchReady !== 'true' || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        select.value = card.dataset.drrCenterFilter;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });

    // Family picker (check-in and relief): choose the Purok, then any member of the family from a compact dropdown served
    // by disaster_family_lookup.php. Picking fills the number of family members when the form has that field.
    // Check-in (data-multiple): the search stays open and each family picked is added as a card to [data-drr-family-list]
    // (its members listed and ticked, its own remarks, a Remove button), so several families are checked in at once.
    const picker = document.querySelector('[data-drr-family-picker]');
    if (picker) {
        const multiple = picker.dataset.multiple === '1';
        const familyList = multiple ? document.querySelector('[data-drr-family-list]') : null;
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

        // ── Check-in list of families ──
        const trackMembers = familyList ? familyList.dataset.trackMembers === '1' : false;
        const familyCount = document.querySelector('[data-drr-family-count]');
        const familyEmpty = document.querySelector('[data-drr-family-empty]');
        const familySummary = document.querySelector('[data-drr-family-summary]');
        const familyTotal = document.querySelector('[data-drr-family-total]');
        const spaceHint = document.querySelector('[data-drr-space-hint]');
        const spaceText = spaceHint ? spaceHint.textContent : '';
        const center = document.querySelector('[data-drr-checkin-center]');
        const cards = () => (familyList ? [...familyList.querySelectorAll('[data-drr-family-card]')] : []);
        const isAdded = (key) => Boolean(key) && cards().some((card) => card.dataset.family === key);
        const personsOf = (card) => (trackMembers ? card.querySelectorAll('input[type="checkbox"]:checked').length : (parseInt(card.querySelector('input[type="number"]')?.value || '', 10) || 0));
        const syncFamilies = () => {
            if (!familyList) return;
            const all = cards();
            let sum = 0;
            const parts = all.map((card) => {
                const persons = personsOf(card);
                sum += persons;
                const tally = card.querySelector('[data-drr-card-count]');
                if (tally) tally.textContent = trackMembers ? `${persons} of ${card.dataset.total} coming` : '';
                return `${card.dataset.name} (${persons})`;
            });
            if (familyCount) familyCount.textContent = all.length === 0 ? 'None yet' : `${all.length} ${all.length === 1 ? 'family' : 'families'} · ${sum} ${sum === 1 ? 'person' : 'persons'}`;
            if (familyEmpty) familyEmpty.hidden = all.length > 0;
            if (familySummary) familySummary.value = parts.join(', ');
            if (familyTotal) familyTotal.value = all.length > 0 ? String(sum) : '';
            // The center's free spaces (the server checks again when saving).
            const option = center && center.value !== '' ? center.selectedOptions[0] : null;
            const space = option && option.dataset.space !== undefined ? Number(option.dataset.space) : null;
            if (spaceHint) {
                const over = space !== null && sum > space;
                spaceHint.textContent = space === null ? spaceText : (over ? `${option.dataset.name} has space for only ${space} more. Remove a family or untick members, and check in the rest at another center.` : `${spaceText} ${option.dataset.name} has ${space} ${space === 1 ? 'space' : 'spaces'} left.`);
                spaceHint.classList.toggle('text-danger', over);
            }
        };
        const memberCheck = (residentId, member) => {
            const label = document.createElement('label');
            label.className = 'form-check drr-member-check';
            const box = document.createElement('input');
            box.className = 'form-check-input';
            box.type = 'checkbox';
            box.name = `member_ids[${residentId}][]`;
            box.value = String(member.id);
            box.checked = member.checked !== false;
            const text = document.createElement('span');
            const name = document.createElement('strong');
            name.textContent = member.name;
            const age = document.createElement('span');
            age.className = 'drr-muted';
            age.textContent = member.age ? ` ${member.age}` : '';
            text.append(name, age);
            (Array.isArray(member.groups) ? member.groups : []).forEach((tag) => {
                const badge = document.createElement('span');
                badge.className = `drr-group drr-group-${tag.key}`;
                badge.textContent = tag.label;
                text.append(' ', badge);
            });
            label.append(box, ' ', text);
            return label;
        };
        const addFamily = async (item, fresh) => {
            if (!familyList || isAdded(item.family)) return;
            const id = String(item.id);
            const card = document.createElement('div');
            card.className = 'drr-family-card';
            card.setAttribute('data-drr-family-card', '');
            card.dataset.family = item.family || `x${id}`;
            card.dataset.name = item.name;
            card.dataset.total = String(item.members || 1);
            card.classList.toggle('is-invalid', Boolean(item.error));
            card.classList.toggle('is-warning', Boolean(item.checked_in) && !item.error);
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'families[]';
            hidden.value = id;
            const head = document.createElement('div');
            head.className = 'drr-family-card-head';
            const who = document.createElement('div');
            const name = document.createElement('strong');
            name.textContent = item.name;
            const meta = document.createElement('span');
            meta.textContent = item.checked_in ? `${item.meta} · ${item.checked_in}` : item.meta;
            who.append(name, meta);
            const actions = document.createElement('div');
            actions.className = 'drr-family-card-actions';
            const tally = document.createElement('span');
            tally.className = 'drr-muted';
            tally.setAttribute('data-drr-card-count', '');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-outline-secondary';
            remove.setAttribute('data-drr-family-remove', '');
            remove.setAttribute('aria-label', `Remove ${item.name}'s family`);
            remove.textContent = 'Remove';
            remove.title = 'Remove this family from the list';
            actions.append(tally, remove);
            head.append(who, actions);
            const body = document.createElement('div');
            if (trackMembers) {
                body.className = 'drr-member-checks';
                body.setAttribute('role', 'group');
                body.setAttribute('aria-label', `Members of ${item.name}'s family who came`);
            } else {
                const number = document.createElement('input');
                number.className = 'form-control';
                number.type = 'number';
                number.name = `family_members[${id}]`;
                number.min = '1';
                number.max = '50';
                number.step = '1';
                number.inputMode = 'numeric';
                number.required = true;
                number.value = item.count || String(item.members || 1);
                number.setAttribute('aria-label', `Persons of ${item.name}'s family checked in`);
                body.append(number);
            }
            // Remarks: hidden behind "+ Remarks" until needed (shown when the family already has some).
            const foot = document.createElement('div');
            foot.className = 'drr-family-card-foot';
            const remarks = document.createElement('input');
            remarks.className = 'form-control drr-family-remarks';
            remarks.name = `family_remarks[${id}]`;
            remarks.maxLength = 500;
            remarks.value = item.remarks || '';
            remarks.placeholder = 'Remarks, e.g. with a senior citizen needing a wheelchair';
            remarks.setAttribute('aria-label', `Remarks for ${item.name}'s family`);
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'drr-remarks-toggle';
            toggle.textContent = '+ Remarks';
            toggle.setAttribute('aria-label', `Add remarks for ${item.name}'s family`);
            const hasRemarks = remarks.value !== '';
            remarks.hidden = !hasRemarks;
            toggle.hidden = hasRemarks;
            toggle.addEventListener('click', () => { toggle.hidden = true; remarks.hidden = false; remarks.focus(); });
            foot.append(toggle, remarks);
            card.append(hidden, head, body, foot);
            if (item.error) {
                const error = document.createElement('div');
                error.className = 'invalid-feedback d-block';
                error.textContent = item.error;
                card.append(error);
            }
            if (fresh) familyList.prepend(card); else familyList.append(card);
            syncFamilies();
            if (fresh) {
                card.classList.add('is-flash');
                window.setTimeout(() => card.classList.remove('is-flash'), 1200);
                // Ready for the next family: the list is closed (so it does not cover the cards) and refreshed on the same
                // Purok with this family marked as added; one click on the box opens it again.
                query.value = '';
                load('').then(() => {
                    query.focus();
                    close();
                    hint.textContent = `${item.name}'s family was added below. Click the Resident box to add another family.`;
                });
            }
            if (!trackMembers) return;
            if (Array.isArray(item.list)) { body.append(...item.list.map((member) => memberCheck(id, member))); syncFamilies(); return; }
            const loading = document.createElement('p');
            loading.className = 'drr-hint';
            loading.textContent = 'Loading the family members…';
            body.append(loading);
            try {
                const response = await fetch(`disaster_family_lookup.php?members=${encodeURIComponent(id)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                const data = response.ok ? await response.json() : { members: [] };
                const list = Array.isArray(data.members) ? data.members : [];
                if (list.length === 0) loading.textContent = 'No active members were found for this family.';
                else body.replaceChildren(...list.map((member) => memberCheck(id, member)));
            } catch (error) {
                loading.textContent = 'The family members could not be loaded. Remove this family and add it again.';
            }
            syncFamilies();
        };
        if (familyList) {
            familyList.addEventListener('change', syncFamilies);
            familyList.addEventListener('input', syncFamilies);
            familyList.addEventListener('click', (event) => {
                const remove = event.target.closest('[data-drr-family-remove]');
                if (!remove) return;
                remove.closest('[data-drr-family-card]').remove();
                syncFamilies();
                if (purok.value !== '' && !results.hidden) load(query.value.trim().replace(/\s+/g, '').length >= 2 ? query.value.trim() : '');
                query.focus();
            });
            center?.addEventListener('change', syncFamilies);
            let saved = [];
            try { saved = JSON.parse(familyList.dataset.families || '[]') || []; } catch (error) { saved = []; }
            saved.forEach((item) => addFamily(item, false));
            syncFamilies();
        }
        let timer = 0;
        let sequence = 0;
        const open = () => { if (purok.value !== '') { results.hidden = false; query.setAttribute('aria-expanded', 'true'); } };
        const close = () => { results.hidden = true; query.setAttribute('aria-expanded', 'false'); };
        const note = (text) => { const line = document.createElement('p'); line.className = 'case-lookup-empty'; line.textContent = text; return line; };
        const choose = (item) => {
            if (familyList) { addFamily(item, true); return; }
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
                    // Check-in list: a family already on the list, or already at a center, cannot be added again.
                    if (familyList && (isAdded(item.family) || item.checked_in)) {
                        button.disabled = true;
                        if (isAdded(item.family)) meta.textContent = `${item.meta} · Added to the list`;
                    }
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
        document.addEventListener('click', (event) => { if (!picker.contains(event.target) && event.target.isConnected) close(); });
        if (change) change.addEventListener('click', () => {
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
            // A member's name is letters only; an office / hotline name may have numbers (e.g. BFP Station 2).
            const nameField = contactForm.querySelector('#name');
            if (nameField) { if (member) nameField.dataset.inputFilter = 'name'; else delete nameField.dataset.inputFilter; }
        };
        contactType.addEventListener('change', sync);
        sync();

        // Member's name: typing it also searches Residents / Officials (disaster_member_lookup.php). Picking one links
        // the record and fills the name (read-only while linked) and an empty contact number. Unlink allows a typed name;
        // a name not in the list is simply saved as typed. Hotlines have no link and no search.
        const memberPicker = contactForm.querySelector('[data-drr-member-picker]');
        if (memberPicker) {
            const nameInput = contactForm.querySelector('[data-drr-contact-name]');
            const numberInput = contactForm.querySelector('#contact_number');
            const residentId = memberPicker.querySelector('[data-drr-pick-resident]');
            const personnelId = memberPicker.querySelector('[data-drr-pick-personnel]');
            const pickResults = memberPicker.querySelector('[data-drr-pick-results]');
            const pickSelected = memberPicker.querySelector('[data-drr-pick-selected]');
            const pickHint = memberPicker.querySelector('[data-drr-pick-hint]');
            const isMember = () => contactType.value === 'member';
            const isLinked = () => residentId.value !== '' || personnelId.value !== '';
            let pickTimer = 0;
            let pickSequence = 0;
            const pickClose = () => { pickResults.hidden = true; nameInput.setAttribute('aria-expanded', 'false'); };
            const pickNote = (text) => { const line = document.createElement('p'); line.className = 'case-lookup-empty'; line.textContent = text; return line; };
            const syncLink = () => {
                const linked = isMember() && isLinked();
                pickSelected.hidden = !linked;
                pickHint.hidden = !isMember() || linked;
                nameInput.readOnly = linked;
            };
            const pick = (item) => {
                residentId.value = item.kind === 'resident' ? String(item.id) : '';
                personnelId.value = item.kind === 'personnel' ? String(item.id) : '';
                pickSelected.querySelector('[data-drr-pick-meta]').textContent = item.kind === 'resident' ? 'Linked to Residents' : 'Linked to Officials';
                nameInput.value = item.name;
                if (numberInput && numberInput.value.trim() === '' && item.contact) numberInput.value = item.contact;
                pickResults.replaceChildren();
                pickClose();
                syncLink();
            };
            const pickLoad = async (term) => {
                const current = ++pickSequence;
                if (term.replace(/\s+/g, '').length < 2) { pickResults.replaceChildren(); pickClose(); return; }
                try {
                    const response = await fetch(`disaster_member_lookup.php?q=${encodeURIComponent(term)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    const data = response.ok ? await response.json() : { results: [] };
                    if (current !== pickSequence || !isMember() || isLinked()) return;
                    const items = Array.isArray(data.results) ? data.results : [];
                    // Nothing found: no list; the typed name is kept as it is.
                    if (items.length === 0) { pickResults.replaceChildren(); pickClose(); return; }
                    pickResults.hidden = false;
                    nameInput.setAttribute('aria-expanded', 'true');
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
                    if (current === pickSequence) { pickResults.hidden = false; pickResults.replaceChildren(pickNote('The list could not be loaded. You can still type the name.')); }
                }
            };
            nameInput.addEventListener('input', () => {
                window.clearTimeout(pickTimer);
                if (!isMember() || isLinked()) { pickClose(); return; }
                const term = nameInput.value.trim();
                pickTimer = window.setTimeout(() => pickLoad(term), 250);
            });
            memberPicker.querySelector('[data-drr-pick-clear]').addEventListener('click', () => {
                residentId.value = '';
                personnelId.value = '';
                syncLink();
                nameInput.focus();
                nameInput.select();
            });
            memberPicker.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !pickResults.hidden) { pickClose(); nameInput.focus(); }
                if (event.key === 'ArrowDown' && event.target === nameInput) { const first = pickResults.querySelector('.case-lookup-option'); if (first && !pickResults.hidden) { event.preventDefault(); first.focus(); } }
            });
            document.addEventListener('click', (event) => { if (!memberPicker.contains(event.target)) pickClose(); });
            contactType.addEventListener('change', () => { pickClose(); syncLink(); });
            syncLink();
        }
    }
})();
