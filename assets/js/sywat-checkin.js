/**
 * SYWAT Archery - Check-In Desk Modal, Filter & Event Coordinator
 * Path: assets/js/sywat-checkin.js
 * Description: Coordinates instantaneous zero-reload Check-In, Edit & Walk-In modal lifecycles, per-line family-group dropdown population, client-side line / Needs Check-In / search filtering (with per-tournament sessionStorage persistence and smooth viewport orientation), and single-listener delegated data-sywat-action event routing across window.SYWAT.checkinMatcher and window.SYWAT.checkinRules.
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, zero bare window.* function exports, class-based visibility (.sywat-hidden / .active / .sywat-btn-filter-active / .sywat-btn-secondary), delegated data-sywat-action listeners, zero document-level keydown listeners.
 * Version: 7.8.8
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    let needsCheckinOnly = false;

    /**
     * Access Check-In Matcher sub-module safely.
     *
     * @return {Object} Matcher API or empty object fallback.
     */
    function getMatcher() {
        return window.SYWAT.checkinMatcher || {};
    }

    /**
     * Access Check-In Rules & Pricing sub-module safely.
     *
     * @return {Object} Rules API or empty object fallback.
     */
    function getRules() {
        return window.SYWAT.checkinRules || {};
    }

    /**
     * Format a 10-digit US phone number input in place (XXX-XXX-XXXX).
     *
     * @param {HTMLInputElement} input Phone text input element.
     */
    function formatDeskPhoneNumber(input) {
        if (!input) return;
        let digits = String(input.value || '').replace(/\D/g, '');
        if (digits.length > 10) {
            digits = digits.substring(0, 10);
        }

        if (digits.length > 6) {
            input.value = digits.substring(0, 3) + '-' + digits.substring(3, 6) + '-' + digits.substring(6);
        } else if (digits.length > 3) {
            input.value = digits.substring(0, 3) + '-' + digits.substring(3);
        } else {
            input.value = digits;
        }
    }

    /**
     * Populate a <select> element cleanly, adding a temporary retired/archived option
     * if the record holds a legacy value not present in the active list.
     *
     * @param {HTMLSelectElement} selectEl          Target <select> element.
     * @param {string}            val               Target option value.
     * @param {boolean}           showRetiredSuffix Whether to append ' (Retired)' on fallback options.
     */
    function setDeskSelectValueWithFallback(selectEl, val, showRetiredSuffix) {
        if (!selectEl) return;

        selectEl.querySelectorAll('option[data-temp-retired="1"]').forEach(function(opt) {
            opt.remove();
        });

        const cleanVal = (val === null || val === undefined) ? '' : String(val).trim();
        if (!cleanVal) {
            selectEl.value = '';
            return;
        }

        let found = false;
        for (let i = 0; i < selectEl.options.length; i++) {
            if (selectEl.options[i].value === cleanVal) {
                found = true;
                break;
            }
        }

        if (!found) {
            const tempOpt = document.createElement('option');
            tempOpt.value       = cleanVal;
            tempOpt.textContent = (showRetiredSuffix && cleanVal !== 'No Show') ? (cleanVal + ' (Retired)') : cleanVal;
            tempOpt.setAttribute('data-temp-retired', '1');
            selectEl.appendChild(tempOpt);
        }

        selectEl.value = cleanVal;
    }

    /**
     * Shared family group dropdown builder across Check-In, Edit, and Walk-In modals.
     *
     * @param {string}  selectId         Target <select> ID.
     * @param {string}  lineIdx          Shooting line index.
     * @param {string}  defaultLabel     Placeholder option label.
     * @param {string}  selectedFamId    Optional pre-selected family ID.
     * @param {boolean} allowFallbackOpt Whether to preserve an unlisted assigned family ID.
     */
    function populateDeskFamilyOptions(selectId, lineIdx, defaultLabel, selectedFamId, allowFallbackOpt) {
        const famSelect = document.getElementById(selectId);
        if (!famSelect) return;

        const targetVal = (selectedFamId !== undefined) ? String(selectedFamId || '') : famSelect.value;
        famSelect.innerHTML = '';

        const defaultOpt = document.createElement('option');
        defaultOpt.value       = '';
        defaultOpt.textContent = defaultLabel;
        famSelect.appendChild(defaultOpt);

        const famMap = (window.SYWAT && window.SYWAT.checkinConfig && window.SYWAT.checkinConfig.existingFamiliesByLine)
            ? window.SYWAT.checkinConfig.existingFamiliesByLine
            : {};
        const fams = (famMap && famMap[lineIdx]) ? famMap[lineIdx] : {};

        Object.keys(fams).forEach(function(fid) {
            const opt = document.createElement('option');
            opt.value       = fid;
            opt.textContent = fams[fid];
            if (fid === targetVal) {
                opt.selected = true;
            }
            famSelect.appendChild(opt);
        });

        if (allowFallbackOpt && targetVal && !Object.prototype.hasOwnProperty.call(fams, targetVal)) {
            const tempOpt = document.createElement('option');
            tempOpt.value       = targetVal;
            tempOpt.textContent = 'Assigned Family Group';
            tempOpt.selected    = true;
            famSelect.appendChild(tempOpt);
        }
    }

    /**
     * Refresh family group options inside #sywat_checkin_modal.
     *
     * @param {string} lineIdx       Shooting line index.
     * @param {string} selectedFamId Selected family group ID.
     */
    function updateCheckinFamilyOptions(lineIdx, selectedFamId) {
        populateDeskFamilyOptions('checkin_family_group_id', lineIdx, '[ + Start New Family Group for This Line ]', selectedFamId, true);
    }

    /**
     * Refresh family group options inside #walkinModal.
     *
     * @param {string} lineIdx Shooting line index.
     */
    function updateWalkinFamilyOptions(lineIdx) {
        populateDeskFamilyOptions('walkin_family_group_id', lineIdx, '[ Auto-Create Group for Primary Contact ]', undefined, false);
    }

    /**
     * Refresh family group options inside #sywat_desk_edit_modal.
     *
     * @param {string} lineIdx       Shooting line index.
     * @param {string} selectedFamId Optional selected family group ID.
     */
    function updateEditFamilyOptions(lineIdx, selectedFamId) {
        populateDeskFamilyOptions('edit_family_group_id', lineIdx, '[ + Start New Family Group for This Line ]', selectedFamId !== undefined ? selectedFamId : '', true);
    }

    /**
     * Show or hide the unpaid warning banner when payment verification checkbox toggles.
     *
     * @param {boolean} isChecked Whether payment verification is checked.
     */
    function toggleUnpaidBanner(isChecked) {
        const banner = document.getElementById('sywat_unpaid_warning_banner');
        if (banner) {
            banner.classList.toggle('sywat-hidden', Boolean(isChecked));
        }
    }

    /**
     * Clear any inline modal error alerts left from a prior AJAX attempt.
     *
     * @param {HTMLElement} modal Modal backdrop element.
     */
    function clearModalAlerts(modal) {
        if (!modal) return;
        modal.querySelectorAll('.sywat-modal-inline-error, .sywat-ajax-modal-error').forEach(function(el) {
            el.remove();
        });
    }

    /**
     * Toggle family group selector visibility and optionally trigger live balance sync.
     *
     * @param {string}  type            Modal prefix ('checkin', 'edit', or 'walkin').
     * @param {boolean} skipBalanceSync Whether to skip live unpaid balance recalculation.
     */
    function toggleFamilyBox(type, skipBalanceSync) {
        const paySelect = document.getElementById(type + '_pay_option');
        const box       = document.getElementById(type + '_family_box');
        if (box) {
            if (!paySelect || paySelect.value === 'Family') {
                box.classList.remove('sywat-hidden');
            } else {
                box.classList.add('sywat-hidden');
            }
        }

        const rules = getRules();
        if (!skipBalanceSync && (type === 'edit' || type === 'checkin') && typeof rules.syncBalanceDisplay === 'function') {
            rules.syncBalanceDisplay(type);
        }
    }

    /**
     * Populate and open #sywat_checkin_modal instantaneously from row JSON payload.
     *
     * @param {Object} archer Hydrated archer row payload.
     */
    function openDeskCheckinModal(archer) {
        if (!archer || typeof archer !== 'object') return;
        const modal = document.getElementById('sywat_checkin_modal');
        if (!modal) return;

        const matcher = getMatcher();
        const rules   = getRules();

        if (typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }
        clearModalAlerts(modal);

        const regIdEl = document.getElementById('checkin_reg_id');
        if (regIdEl) regIdEl.value = archer.id || '';

        const versionEl = document.getElementById('checkin_row_version');
        if (versionEl && typeof archer.version !== 'undefined') {
            versionEl.value = String(archer.version);
        }

        const nameInput = document.getElementById('checkin_archer_name');
        if (nameInput) {
            nameInput.value = archer.name || '';
            delete nameInput.dataset.normalizedFrom;
        }

        const pricing   = (typeof rules.getPricing === 'function') ? rules.getPricing() : {};
        const roundSlug = archer.pricing_profile || pricing.defaultProfile || 'indoor';
        const roundEl   = document.getElementById('checkin_pricing_profile');
        if (roundEl) {
            if (roundEl.tagName === 'SELECT') {
                setDeskSelectValueWithFallback(roundEl, roundSlug, false);
            } else {
                roundEl.value = roundSlug;
            }
        }

        // Unpaid balance warning banner & verification gate
        const effectiveDue  = parseFloat(archer.effective_due || 0);
        const displayDue    = parseFloat(archer.display_due || 0);
        const isFamilyBal   = Boolean(archer.is_family_balance);
        const banner        = document.getElementById('sywat_unpaid_warning_banner');
        const titleDisp     = document.getElementById('checkin_unpaid_title_disp');
        const subtextDisp   = document.getElementById('checkin_unpaid_subtext_disp');
        const verifiedGroup = document.getElementById('sywat_payment_verified_check_group');
        const verifiedCheck = document.getElementById('sywat_payment_verified_check');

        if (banner) {
            banner.setAttribute('data-orig-due', displayDue.toFixed(2));
            banner.setAttribute('data-is-family-balance', isFamilyBal ? '1' : '0');
        }
        if (titleDisp) {
            titleDisp.innerHTML = (isFamilyBal ? 'UNPAID FAMILY BALANCE' : 'UNPAID BALANCE') + ': $<span id="checkin_unpaid_amount_disp">' + displayDue.toFixed(2) + '</span>';
        }
        if (subtextDisp) {
            subtextDisp.textContent = isFamilyBal
                ? 'Family Cap Group Outstanding Balance. Collect Payment Onsite.'
                : 'Please See Event Staff for Payment';
        }
        if (verifiedCheck) {
            verifiedCheck.checked = false;
        }

        if (effectiveDue > 0) {
            if (banner) banner.classList.remove('sywat-hidden');
            if (verifiedGroup) verifiedGroup.classList.remove('sywat-hidden');
            if (verifiedCheck) verifiedCheck.required = true;
        } else {
            if (banner) banner.classList.add('sywat-hidden');
            if (verifiedGroup) verifiedGroup.classList.add('sywat-hidden');
            if (verifiedCheck) verifiedCheck.required = false;
        }

        // Division, Gender, Style (skip balance overwrite on initial open so exact DB balance is preserved)
        const divEl   = document.getElementById('checkin_division');
        const genEl   = document.getElementById('checkin_gender');
        const styleEl = document.getElementById('checkin_style');

        setDeskSelectValueWithFallback(divEl, archer.division || '', true);
        setDeskSelectValueWithFallback(genEl, archer.gender || '', false);
        if (typeof rules.handleStyleRestrictions === 'function') {
            rules.handleStyleRestrictions('checkin', true);
        }
        setDeskSelectValueWithFallback(styleEl, archer.style || '', true);

        // Rate & Line Family Group
        const payEl = document.getElementById('checkin_pay_option');
        if (payEl) {
            payEl.value = archer.pay_option || 'Individual';
        }
        updateCheckinFamilyOptions(String(archer.line_index || '0'), archer.family_id || '');
        toggleFamilyBox('checkin', true);

        // Auto-fill missing metadata from Member DB / TFAA history & render validation badges
        if (typeof matcher.autoFillOnNameChange === 'function') {
            matcher.autoFillOnNameChange('checkin', true, true);
        }

        modal.classList.add('active');
        if (nameInput) {
            nameInput.focus();
        }
    }

    /**
     * Close #sywat_checkin_modal and reset transient UI state cleanly.
     */
    function closeDeskCheckinModal() {
        const modal = document.getElementById('sywat_checkin_modal');
        if (modal) {
            modal.classList.remove('active');
            clearModalAlerts(modal);
        }
        const matcher = getMatcher();
        if (typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }
    }

    /**
     * Populate and open #sywat_desk_edit_modal instantaneously from row JSON payload.
     *
     * @param {Object} archer Hydrated archer row payload.
     */
    function openDeskEditModal(archer) {
        if (!archer || typeof archer !== 'object') return;
        const modal = document.getElementById('sywat_desk_edit_modal');
        if (!modal) return;

        const matcher = getMatcher();
        const rules   = getRules();

        if (typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }
        clearModalAlerts(modal);

        const regIdEl = document.getElementById('edit_reg_id');
        if (regIdEl) regIdEl.value = archer.id || '';

        const versionEl = document.getElementById('edit_row_version');
        if (versionEl && typeof archer.version !== 'undefined') {
            versionEl.value = String(archer.version);
        }

        const nameInput = document.getElementById('edit_archer_name');
        if (nameInput) {
            nameInput.value = archer.name || '';
            delete nameInput.dataset.normalizedFrom;
        }

        const pricing   = (typeof rules.getPricing === 'function') ? rules.getPricing() : {};
        const roundSlug = archer.pricing_profile || pricing.defaultProfile || 'indoor';
        const roundEl   = document.getElementById('edit_pricing_profile');
        if (roundEl) {
            if (roundEl.tagName === 'SELECT') {
                setDeskSelectValueWithFallback(roundEl, roundSlug, false);
            } else {
                roundEl.value = roundSlug;
            }
        }

        const lineIdxStr = String(archer.line_index || '0');
        const lineEl     = document.getElementById('edit_line_index');
        if (lineEl) {
            lineEl.value = lineIdxStr;
        }

        const divEl   = document.getElementById('edit_division');
        const genEl   = document.getElementById('edit_gender');
        const styleEl = document.getElementById('edit_style');

        setDeskSelectValueWithFallback(divEl, archer.division || '', true);
        setDeskSelectValueWithFallback(genEl, archer.gender || '', false);
        if (typeof rules.handleStyleRestrictions === 'function') {
            rules.handleStyleRestrictions('edit', true);
        }
        setDeskSelectValueWithFallback(styleEl, archer.style || '', true);

        const payEl = document.getElementById('edit_pay_option');
        if (payEl) {
            payEl.value = archer.pay_option || 'Individual';
        }
        updateEditFamilyOptions(lineIdxStr, archer.family_id || '');

        const balanceEl = document.getElementById('edit_balance_due');
        if (balanceEl) {
            const balDue             = parseFloat(archer.balance_due || 0);
            balanceEl.value          = balDue.toFixed(2);
            balanceEl.dataset.origDue = balDue.toFixed(2);
            delete balanceEl.dataset.manualOverride;
        }

        toggleFamilyBox('edit', true);

        modal.classList.add('active');
        if (nameInput) {
            nameInput.focus();
        }
    }

    /**
     * Close #sywat_desk_edit_modal and reset transient UI state cleanly.
     */
    function closeDeskEditModal() {
        const modal = document.getElementById('sywat_desk_edit_modal');
        if (modal) {
            modal.classList.remove('active');
            clearModalAlerts(modal);
        }
        const matcher = getMatcher();
        if (typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }
    }

    /**
     * Close #walkinModal and reset all walk-in form fields, badges, and autocomplete menus.
     */
    function closeWalkinModal() {
        const modal = document.getElementById('walkinModal');
        if (modal) {
            modal.classList.remove('active');
            clearModalAlerts(modal);
        }

        const contactInput = document.getElementById('walkin_group_name');
        if (contactInput) {
            contactInput.value = '';
            contactInput.setAttribute('data-prev-val', '');
        }

        const phoneInput = document.getElementById('walkin_group_phone');
        if (phoneInput) phoneInput.value = '';

        const nameInput = document.getElementById('walkin_name_input');
        if (nameInput) {
            nameInput.value = '';
            delete nameInput.dataset.normalizedFrom;
        }

        const roundSel = document.getElementById('walkin_pricing_profile');
        if (roundSel && roundSel.tagName === 'SELECT') {
            roundSel.selectedIndex = 0;
        }

        const divEl   = document.getElementById('walkin_division');
        const genEl   = document.getElementById('walkin_gender');
        const styleEl = document.getElementById('walkin_style');
        if (divEl) divEl.value = '';
        if (genEl) genEl.value = '';
        if (styleEl) styleEl.value = '';

        const jsonInput = document.querySelector('input[name="walkin_session_archers_json"]');
        if (jsonInput) jsonInput.value = '';

        const famSel = document.getElementById('walkin_family_group_id');
        if (famSel) famSel.value = '';

        const rules   = getRules();
        const matcher = getMatcher();

        if (typeof rules.handleStyleRestrictions === 'function') {
            rules.handleStyleRestrictions('walkin', false);
        }
        if (typeof matcher.evaluateStatus === 'function') {
            matcher.evaluateStatus('walkin');
        }
        if (typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }
    }

    /**
     * Open #walkinModal cleanly, defaulting the shooting line to the active Check-In Desk line filter.
     */
    function openWalkinModal() {
        closeWalkinModal();
        const modal = document.getElementById('walkinModal');
        if (modal) {
            modal.classList.add('active');
        }

        const deskLineSel = document.getElementById('sywat_selected_line_idx');
        const lineSel     = document.getElementById('walkin_line_index');
        if (lineSel) {
            const activeDeskLine = deskLineSel ? String(deskLineSel.value || 'all') : 'all';
            let matchedOpenOpt   = null;
            let firstOpenOpt     = null;

            for (let i = 0; i < lineSel.options.length; i++) {
                const opt = lineSel.options[i];
                if (!opt.disabled && opt.value !== '') {
                    if (!firstOpenOpt) {
                        firstOpenOpt = opt;
                    }
                    if (activeDeskLine !== 'all' && activeDeskLine !== '' && opt.value === activeDeskLine) {
                        matchedOpenOpt = opt;
                        break;
                    }
                }
            }

            if (matchedOpenOpt) {
                lineSel.value = matchedOpenOpt.value;
            } else if (firstOpenOpt) {
                lineSel.value = firstOpenOpt.value;
            }

            updateWalkinFamilyOptions(lineSel.value);
        }

        const contactInput = document.getElementById('walkin_group_name');
        if (contactInput) {
            contactInput.setAttribute('data-prev-val', contactInput.value || '');
        }

        const walkinNameInput = document.getElementById('walkin_name_input');
        if (walkinNameInput) {
            walkinNameInput.focus();
        }
    }

    /**
     * Reopen #walkinModal pre-bound to an existing family group and shooting line.
     *
     * @param {string} familyId Family group identifier.
     * @param {string} lineIdx  Shooting line index.
     */
    function continueFamilyLoop(familyId, lineIdx) {
        openWalkinModal();

        const lineSelect = document.getElementById('walkin_line_index');
        if (lineSelect && lineIdx !== undefined) {
            lineSelect.value = lineIdx;
            updateWalkinFamilyOptions(lineIdx);
        }

        const familySelect = document.getElementById('walkin_family_group_id');
        if (familySelect) {
            familySelect.value = familyId;
        }
    }

    /**
     * Mirror Primary Contact input into the Walk-In Archer Name field while untouched.
     *
     * @param {HTMLInputElement} input Primary contact input element.
     */
    function handleWalkinGroupInput(input) {
        if (!input) return;
        const archerNameInput = document.getElementById('walkin_name_input');
        const prevVal         = input.getAttribute('data-prev-val') || '';
        const matcher         = getMatcher();

        if (archerNameInput && (!archerNameInput.value || archerNameInput.value === prevVal)) {
            delete archerNameInput.dataset.normalizedFrom;
            archerNameInput.value = input.value;
            if (typeof matcher.autoFillOnNameChange === 'function') {
                matcher.autoFillOnNameChange('walkin', false, false);
            }
        }
        input.setAttribute('data-prev-val', input.value);
    }

    /**
     * Synchronize the single Needs Check-In / Show All view toggle button label, state class, and ARIA state.
     *
     * @param {number} needsCount Count of archers currently needing check-in on the selected line/search.
     */
    function syncNeedsCheckinButton(needsCount) {
        const btn = document.getElementById('sywat_desk_needs_checkin_btn');
        if (!btn) return;

        btn.textContent = needsCheckinOnly ? 'Show All' : ('Needs Check-In (' + needsCount + ')');
        btn.classList.toggle('sywat-btn-filter-active', needsCheckinOnly);
        btn.classList.toggle('sywat-btn-secondary', !needsCheckinOnly);
        btn.setAttribute('aria-pressed', needsCheckinOnly ? 'true' : 'false');
    }

    /**
     * Persist the active Shooting Line selection (including explicit "all") for the active tournament
     * so browser refreshes retain the user's line view while new sessions start on the first open lane.
     *
     * @param {string} selectedLine Selected shooting line index or 'all'.
     */
    function persistDeskLinePreference(selectedLine) {
        const tournSelect = document.getElementById('sywat_selected_tournament');
        const activeTourn = tournSelect ? String(tournSelect.value || '').trim() : '';
        const lineVal     = String(selectedLine || 'all');

        sessionStorage.setItem('sywat_checkin_selected_line_idx', lineVal);
        if (activeTourn) {
            sessionStorage.setItem('sywat_checkin_selected_line_tourn', activeTourn);
        }
    }

    /**
     * Orient the viewport cleanly to #sywat_desk_archers_section so the search input,
     * Needs Check-In toggle, and top rows of the roster are immediately visible.
     */
    function focusDeskArchersSection() {
        const sectionEl = document.getElementById('sywat_desk_archers_section') || document.getElementById('sywat_desk_archers_table');
        if (sectionEl) {
            const adminBar     = document.getElementById('wpadminbar');
            const topClearance = (adminBar ? adminBar.offsetHeight : 0) + 16;
            const targetTop    = Math.max(0, sectionEl.getBoundingClientRect().top + window.pageYOffset - topClearance);

            if (typeof window.scrollTo === 'function') {
                window.scrollTo({ top: targetTop, behavior: 'smooth' });
            } else if (typeof sectionEl.scrollIntoView === 'function') {
                sectionEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        const searchInput = document.getElementById('sywat_search_input');
        if (searchInput && typeof searchInput.focus === 'function') {
            try {
                searchInput.focus({ preventScroll: true });
            } catch (err) {
                searchInput.focus();
            }
        }
    }

    /**
     * Filter Registered Archers table rows by Line, Needs Check-In Status, and Search Query
     * instantaneously without a full-page reload, keeping hidden form inputs synchronized.
     */
    function applyDeskLineAndSearchFilter() {
        const lineSelect      = document.getElementById('sywat_selected_line_idx');
        const searchInput     = document.getElementById('sywat_search_input');
        const selectedLine    = lineSelect ? String(lineSelect.value || 'all') : 'all';
        const rawQuery        = searchInput ? String(searchInput.value || '') : '';
        const cleanQuery      = rawQuery.trim().toLowerCase();
        const rows            = document.querySelectorAll('#sywat_desk_archers_table .sywat-archer-row');
        const isLineFiltered  = Boolean(selectedLine && selectedLine !== 'all');
        const isQueryFiltered = cleanQuery.length > 0;

        let visibleCount      = 0;
        let needsCheckinCount = 0;

        rows.forEach(function(row) {
            const rowLine    = row.getAttribute('data-line-idx') || '';
            const archerName = row.getAttribute('data-name') || '';
            const needsFlag  = row.getAttribute('data-needs-checkin') === '1';
            const lineOk     = (!isLineFiltered || rowLine === selectedLine);
            const queryOk    = (!isQueryFiltered || archerName.includes(cleanQuery));

            if (lineOk && queryOk && needsFlag) {
                needsCheckinCount++;
            }

            const statusOk = (!needsCheckinOnly || needsFlag);

            if (lineOk && queryOk && statusOk) {
                row.classList.remove('sywat-hidden');
                visibleCount++;
            } else {
                row.classList.add('sywat-hidden');
            }
        });

        const countEl = document.getElementById('sywat_desk_visible_count');
        if (countEl) {
            countEl.textContent = String(visibleCount);
        }

        syncNeedsCheckinButton(needsCheckinCount);

        const emptyMsg = document.getElementById('sywat_desk_empty_filter_msg');
        if (emptyMsg) {
            emptyMsg.classList.toggle('sywat-hidden', visibleCount > 0);
        }

        document.querySelectorAll('.sywat-desk-hidden-line').forEach(function(hiddenLine) {
            hiddenLine.value = selectedLine || 'all';
        });

        document.querySelectorAll('.sywat-hidden-search').forEach(function(hiddenInput) {
            hiddenInput.value = rawQuery;
        });

        if (rawQuery) {
            sessionStorage.setItem('sywat_checkin_search_query', rawQuery);
        } else {
            sessionStorage.removeItem('sywat_checkin_search_query');
        }
    }

    /**
     * Toggle Needs Check-In filter state and re-filter the roster table.
     */
    function toggleDeskNeedsCheckinFilter() {
        needsCheckinOnly = !needsCheckinOnly;
        if (needsCheckinOnly) {
            sessionStorage.setItem('sywat_checkin_needs_only', '1');
        } else {
            sessionStorage.removeItem('sywat_checkin_needs_only');
        }
        applyDeskLineAndSearchFilter();
    }

    /**
     * Programmatically set the search input value and re-filter the roster table.
     *
     * @param {string} query Search query string.
     */
    function applyDeskSearchFilter(query) {
        const searchInput = document.getElementById('sywat_search_input');
        if (searchInput && query !== undefined) {
            searchInput.value = query;
        }
        applyDeskLineAndSearchFilter();
    }

    /**
     * Parse serialized archer JSON payload from a table row element.
     *
     * @param {HTMLElement} triggerEl Button or element inside .sywat-archer-row.
     * @return {Object|null} Parsed archer payload or null.
     */
    function parseRowArcherPayload(triggerEl) {
        if (!triggerEl) return null;
        const row = triggerEl.closest('.sywat-archer-row');
        if (!row) return null;
        const rawJson = row.getAttribute('data-archer');
        if (!rawJson) return null;
        try {
            return JSON.parse(rawJson);
        } catch (err) {
            return null;
        }
    }

    /**
     * Initialize Check-In Desk state restoration and field listeners.
     */
    function initSywatCheckin() {
        const matcher = getMatcher();
        const rules   = getRules();

        needsCheckinOnly = (sessionStorage.getItem('sywat_checkin_needs_only') === '1');

        const lineSelect  = document.getElementById('sywat_selected_line_idx');
        const tournSelect = document.getElementById('sywat_selected_tournament');
        if (lineSelect) {
            const savedLineIdx   = sessionStorage.getItem('sywat_checkin_selected_line_idx');
            const savedLineTourn = sessionStorage.getItem('sywat_checkin_selected_line_tourn') || '';
            const currTourn      = tournSelect ? String(tournSelect.value || '').trim() : '';

            if (savedLineIdx && (!savedLineTourn || !currTourn || savedLineTourn === currTourn)) {
                let hasMatchingOpt = false;
                for (let i = 0; i < lineSelect.options.length; i++) {
                    if (lineSelect.options[i].value === savedLineIdx) {
                        hasMatchingOpt = true;
                        break;
                    }
                }

                let isLineStillOpen = true;
                if (savedLineIdx !== 'all') {
                    const cardSelector = '.sywat-tracker-card[data-tracker-line-idx="' + String(savedLineIdx).replace(/"/g, '\\"') + '"]';
                    const trackerCard  = document.querySelector(cardSelector);
                    if (trackerCard && !trackerCard.querySelector('[data-sywat-action="select-desk-line"]')) {
                        isLineStillOpen = false;
                    }
                }

                if (hasMatchingOpt && isLineStillOpen) {
                    lineSelect.value = savedLineIdx;
                } else {
                    sessionStorage.removeItem('sywat_checkin_selected_line_idx');
                    sessionStorage.removeItem('sywat_checkin_selected_line_tourn');
                }
            } else if (savedLineTourn && currTourn && savedLineTourn !== currTourn) {
                sessionStorage.removeItem('sywat_checkin_selected_line_idx');
                sessionStorage.removeItem('sywat_checkin_selected_line_tourn');
            }
        }

        const editBalanceEl = document.getElementById('edit_balance_due');
        if (editBalanceEl && typeof editBalanceEl.dataset.origDue === 'undefined') {
            editBalanceEl.dataset.origDue = editBalanceEl.value || '0';
        }

        const walkinGroupName = document.getElementById('walkin_group_name');
        if (walkinGroupName) {
            walkinGroupName.setAttribute('data-prev-val', walkinGroupName.value || '');
            walkinGroupName.addEventListener('input', function() {
                handleWalkinGroupInput(this);
            });
        }

        const walkinInput = document.getElementById('walkin_name_input');
        if (walkinInput) {
            walkinInput.addEventListener('input', function() {
                delete this.dataset.normalizedFrom;
                if (typeof matcher.autoFillOnNameChange === 'function') {
                    matcher.autoFillOnNameChange('walkin', false, false);
                }
            });
        }

        const walkinCourtesyCb = document.querySelector('#sywat_walkin_form input[name="walkin_is_courtesy"]');
        if (walkinCourtesyCb) {
            walkinCourtesyCb.addEventListener('change', function() {
                if (typeof matcher.evaluateStatus === 'function') {
                    matcher.evaluateStatus('walkin');
                }
            });
        }

        const checkinArcherNameEl = document.getElementById('checkin_archer_name');
        if (checkinArcherNameEl) {
            checkinArcherNameEl.addEventListener('input', function() {
                delete this.dataset.normalizedFrom;
                if (typeof matcher.autoFillOnNameChange === 'function') {
                    matcher.autoFillOnNameChange('checkin', false, false);
                }
            });
            if (checkinArcherNameEl.value.trim() !== '') {
                if (typeof matcher.autoFillOnNameChange === 'function') {
                    matcher.autoFillOnNameChange('checkin', true, true);
                }
                toggleFamilyBox('checkin', true);
            }
        }

        const searchInput = document.getElementById('sywat_search_input');
        if (searchInput) {
            if (!searchInput.value) {
                const savedQuery = sessionStorage.getItem('sywat_checkin_search_query');
                if (savedQuery) {
                    searchInput.value = savedQuery;
                }
            }

            searchInput.addEventListener('input', function() {
                applyDeskLineAndSearchFilter();
            });
        }

        applyDeskLineAndSearchFilter();

        if (typeof rules.handleStyleRestrictions === 'function') {
            if (document.getElementById('walkin_division')) rules.handleStyleRestrictions('walkin', true);
            if (document.getElementById('checkin_division')) rules.handleStyleRestrictions('checkin', true);
            if (document.getElementById('edit_division')) rules.handleStyleRestrictions('edit', true);
        }

        // Auto-dismiss standard top-level notices after 4 seconds
        setTimeout(function() {
            const notices = document.querySelectorAll('.sywat-wrap .sywat-alert, .sywat-wrap .sywat-notice, .sywat-wrap .notice');
            notices.forEach(function(notice) {
                if (notice.closest('.sywat-modal-backdrop')) {
                    return;
                }
                notice.classList.add('sywat-dismissing');
                setTimeout(function() {
                    notice.classList.add('sywat-hidden');
                }, 500);
            });
        }, 4000);
    }

    // Namespaced Module Facade (delegates rule/matcher methods cleanly; zero bare window.* exports)
    window.SYWAT.checkin = {
        updateWalkinFamilyOptions: updateWalkinFamilyOptions,
        updateEditFamilyOptions: updateEditFamilyOptions,
        updateCheckinFamilyOptions: updateCheckinFamilyOptions,
        toggleUnpaidBanner: toggleUnpaidBanner,
        toggleFamilyBox: toggleFamilyBox,
        formatPhoneNumber: formatDeskPhoneNumber,
        syncDeskBalanceDisplay: function(prefix) {
            const rules = getRules();
            if (typeof rules.syncBalanceDisplay === 'function') rules.syncBalanceDisplay(prefix);
        },
        handleStyleRestrictions: function(type, skipBalanceSync) {
            const rules = getRules();
            if (typeof rules.handleStyleRestrictions === 'function') rules.handleStyleRestrictions(type, skipBalanceSync);
        },
        handleStyleChange: function(type) {
            const rules = getRules();
            if (typeof rules.handleStyleChange === 'function') rules.handleStyleChange(type);
        },
        evaluateTfaaStatus: function(prefix) {
            const matcher = getMatcher();
            if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus(prefix);
        },
        isWalkinPromoEligible: function(typedName, roundSlug) {
            const rules = getRules();
            return (typeof rules.isWalkinPromoEligible === 'function')
                ? rules.isWalkinPromoEligible(typedName, roundSlug)
                : null;
        },
        openCheckinModal: openDeskCheckinModal,
        closeCheckinModal: closeDeskCheckinModal,
        openEditModal: openDeskEditModal,
        closeEditModal: closeDeskEditModal,
        openWalkinModal: openWalkinModal,
        closeWalkinModal: closeWalkinModal,
        continueFamilyLoop: continueFamilyLoop,
        toggleNeedsCheckinFilter: toggleDeskNeedsCheckinFilter,
        applyLineAndSearchFilter: applyDeskLineAndSearchFilter,
        applySearchFilter: applyDeskSearchFilter
    };

    if (window.history && window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSywatCheckin);
    } else {
        initSywatCheckin();
    }

    // Single Delegated Click Listener for Optimizer-Safe Actions (Zero Inline onclick)
    document.addEventListener('click', function(e) {
        const matcher = getMatcher();
        if (!e.target.closest('.sywat-desk-tfaa-dropdown') && typeof matcher.closeAllAutocompletes === 'function') {
            matcher.closeAllAutocompletes();
        }

        const actionEl = e.target.closest('[data-sywat-action]');
        if (!actionEl) return;

        const action = actionEl.getAttribute('data-sywat-action');

        switch (action) {
            case 'toggle-desk-needs-checkin':
                e.preventDefault();
                toggleDeskNeedsCheckinFilter();
                break;
            case 'open-desk-checkin-modal': {
                e.preventDefault();
                const archer = parseRowArcherPayload(actionEl);
                if (archer) openDeskCheckinModal(archer);
                break;
            }
            case 'close-desk-checkin-modal':
                e.preventDefault();
                closeDeskCheckinModal();
                break;
            case 'open-desk-edit-modal': {
                e.preventDefault();
                const archer = parseRowArcherPayload(actionEl);
                if (archer) openDeskEditModal(archer);
                break;
            }
            case 'close-desk-edit-modal':
                e.preventDefault();
                closeDeskEditModal();
                break;
            case 'open-desk-walkin-modal':
                e.preventDefault();
                openWalkinModal();
                break;
            case 'close-desk-walkin-modal':
                e.preventDefault();
                closeWalkinModal();
                break;
            case 'select-desk-line': {
                e.preventDefault();
                const chosenLine = actionEl.getAttribute('data-line-idx') || 'all';
                const lineSelect = document.getElementById('sywat_selected_line_idx');
                if (lineSelect) {
                    lineSelect.value = chosenLine;
                }
                persistDeskLinePreference(chosenLine);
                applyDeskLineAndSearchFilter();
                focusDeskArchersSection();
                break;
            }
            case 'clear-desk-search':
                e.preventDefault();
                applyDeskSearchFilter('');
                break;
            case 'continue-family-loop':
                e.preventDefault();
                continueFamilyLoop(
                    actionEl.getAttribute('data-family-id') || '',
                    actionEl.getAttribute('data-line-idx') || '0'
                );
                break;
            case 'dismiss-family-banner': {
                e.preventDefault();
                const banner = actionEl.closest('.sywat-family-banner');
                if (banner) banner.remove();
                break;
            }
            case 'load-desk-tfaa-category':
                e.preventDefault();
                if (typeof matcher.loadCategory === 'function') {
                    matcher.loadCategory(
                        actionEl.getAttribute('data-prefix') || 'checkin',
                        actionEl.getAttribute('data-division') || '',
                        actionEl.getAttribute('data-gender') || '',
                        actionEl.getAttribute('data-style') || '',
                        actionEl.getAttribute('data-official-name') || ''
                    );
                }
                break;
            case 'use-official-desk-name':
                e.preventDefault();
                if (typeof matcher.updateNameToOfficial === 'function') {
                    matcher.updateNameToOfficial(
                        actionEl.getAttribute('data-prefix') || 'checkin',
                        actionEl.getAttribute('data-official-name') || ''
                    );
                }
                break;
            case 'confirm-delete-archer':
                if (!window.confirm('Are you sure you want to PERMANENTLY delete this archer?')) {
                    e.preventDefault();
                }
                break;
        }
    });

    // Single Delegated Change Listener for Selects & Checkboxes (Zero Inline onchange)
    document.addEventListener('change', function(e) {
        if (!e.target) return;
        const rules   = getRules();
        const matcher = getMatcher();
        const action  = e.target.getAttribute('data-sywat-action') || '';

        if (!action) {
            if (typeof rules.syncBalanceDisplay === 'function') {
                if (e.target.id === 'checkin_pricing_profile') rules.syncBalanceDisplay('checkin');
                else if (e.target.id === 'edit_pricing_profile') rules.syncBalanceDisplay('edit');
            }
            return;
        }

        switch (action) {
            case 'submit-desk-tournament': {
                sessionStorage.removeItem('sywat_checkin_selected_line_idx');
                sessionStorage.removeItem('sywat_checkin_selected_line_tourn');
                const filterForm = document.getElementById('sywat_filter_form');
                if (filterForm) filterForm.submit();
                break;
            }
            case 'filter-desk-line':
                persistDeskLinePreference(e.target.value);
                applyDeskLineAndSearchFilter();
                break;
            case 'toggle-unpaid-banner':
                toggleUnpaidBanner(Boolean(e.target.checked));
                break;
            case 'sync-checkin-balance':
                if (typeof rules.syncBalanceDisplay === 'function') rules.syncBalanceDisplay('checkin');
                break;
            case 'checkin-division-change':
                if (typeof rules.handleStyleRestrictions === 'function') rules.handleStyleRestrictions('checkin', false);
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('checkin');
                break;
            case 'checkin-gender-change':
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('checkin');
                break;
            case 'checkin-style-change':
                if (typeof rules.handleStyleChange === 'function') rules.handleStyleChange('checkin');
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('checkin');
                break;
            case 'checkin-pay-change':
                toggleFamilyBox('checkin', false);
                break;
            case 'sync-edit-balance':
                if (typeof rules.syncBalanceDisplay === 'function') rules.syncBalanceDisplay('edit');
                break;
            case 'edit-line-change':
                updateEditFamilyOptions(e.target.value);
                break;
            case 'edit-division-change':
                if (typeof rules.handleStyleRestrictions === 'function') rules.handleStyleRestrictions('edit', false);
                break;
            case 'edit-style-change':
                if (typeof rules.handleStyleChange === 'function') rules.handleStyleChange('edit');
                break;
            case 'edit-pay-change':
                toggleFamilyBox('edit', false);
                break;
            case 'walkin-line-change':
                updateWalkinFamilyOptions(e.target.value);
                break;
            case 'walkin-round-change':
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('walkin');
                break;
            case 'walkin-division-change':
                if (typeof rules.handleStyleRestrictions === 'function') rules.handleStyleRestrictions('walkin', false);
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('walkin');
                break;
            case 'walkin-gender-change':
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('walkin');
                break;
            case 'walkin-style-change':
                if (typeof rules.handleStyleChange === 'function') rules.handleStyleChange('walkin');
                if (typeof matcher.evaluateStatus === 'function') matcher.evaluateStatus('walkin');
                break;
        }
    });

    // Single Delegated Input Listener for Autocomplete, Phone Formatting & Balance Overrides
    document.addEventListener('input', function(e) {
        if (!e.target) return;

        if (e.target.id === 'edit_balance_due') {
            e.target.dataset.manualOverride = '1';
            return;
        }

        if (e.target.getAttribute('data-sywat-action') === 'format-desk-phone' || e.target.id === 'walkin_group_phone') {
            formatDeskPhoneNumber(e.target);
            return;
        }

        if (
            e.target.id === 'walkin_name_input' ||
            e.target.id === 'checkin_archer_name' ||
            e.target.id === 'edit_archer_name' ||
            e.target.name === 'edit_name' ||
            e.target.name === 'walkin_name' ||
            e.target.name === 'checkin_name' ||
            e.target.id === 'walkin_group_name' ||
            e.target.name === 'walkin_group_name'
        ) {
            const matcher = getMatcher();
            if (typeof matcher.handleAutocomplete === 'function') {
                matcher.handleAutocomplete(e.target);
            }
        }
    });

    // Single Delegated Submit Listener for Form Confirmations (Zero Inline onsubmit)
    document.addEventListener('submit', function(e) {
        const form = e.target && e.target.closest ? e.target.closest('form[data-sywat-action]') : null;
        if (!form) return;

        const action = form.getAttribute('data-sywat-action');
        if (action === 'confirm-close-line') {
            if (!window.confirm('Are you sure you want to close this line? All un-checked-in archers will be permanently marked as No Show.')) {
                e.preventDefault();
            }
        }
    });

})();
