/**
 * SYWAT Archery - Public Results & Season Standings Controller
 * Path: assets/js/sywat-results.js
 * Description: External vanilla JS controller for the [sywat_results] portal. Handles live Tournament Directory filtering, Single-Tournament Leaderboard filtering, Season Standings filtering, Season selector form submission, and zero-reload AJAX Staff Quick Edit modal open/close/save/re-rank lifecycle via delegated data-sywat-action attributes.
 * Compliance: Pure vanilla JS (zero jQuery), namespaced under window.SYWAT.results reading window.SYWAT.resultsConfig (zero bare window.* globals), zero hardcoded admin-ajax.php paths, delegated data-sywat-action listeners, zero document-level keydown listeners (handled by sywat-modal-manager.js), zero element.style.* mutations (strictly .sywat-hidden and .active class toggling).
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

(function (window, document) {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    var inFlightQuickEdit = false;

    /**
     * Resolve localized AJAX endpoint URL from window.SYWAT.resultsConfig.
     *
     * @return {string}
     */
    function getResultsAjaxEndpoint() {
        if (window.SYWAT && window.SYWAT.resultsConfig && window.SYWAT.resultsConfig.ajaxUrl) {
            return String(window.SYWAT.resultsConfig.ajaxUrl);
        }
        return '';
    }

    /**
     * Filter the public Tournament Directory rows by host shop and search text.
     */
    function applyDirectoryFilters() {
        var shopSelect   = document.getElementById('sywat_dir_shop_filter');
        var searchInput  = document.getElementById('sywat_dir_search_input');
        var shopFilter   = shopSelect ? shopSelect.value.toLowerCase().trim() : 'all';
        var searchFilter = searchInput ? searchInput.value.toLowerCase().trim() : '';
        var rows         = document.querySelectorAll('.sywat-dir-row');

        rows.forEach(function (row) {
            var name        = (row.getAttribute('data-name') || '').toLowerCase();
            var shop        = (row.getAttribute('data-shop') || '').toLowerCase();
            var shopMatch   = (shopFilter === 'all' || shop === shopFilter);
            var searchMatch = (!searchFilter || name.indexOf(searchFilter) !== -1 || shop.indexOf(searchFilter) !== -1);

            row.classList.toggle('sywat-hidden', !(shopMatch && searchMatch));
        });
    }

    /**
     * Reset all Tournament Directory filters and re-apply.
     */
    function resetDirectoryFilters() {
        var shopSelect  = document.getElementById('sywat_dir_shop_filter');
        var searchInput = document.getElementById('sywat_dir_search_input');
        if (shopSelect) {
            shopSelect.value = 'all';
        }
        if (searchInput) {
            searchInput.value = '';
        }
        applyDirectoryFilters();
    }

    /**
     * Match a select element to targetVal (case-insensitive) or append a temporary fallback option.
     *
     * @param {HTMLSelectElement|null} selectEl
     * @param {string} targetVal
     */
    function setSelectValueWithFallback(selectEl, targetVal) {
        if (!selectEl) {
            return;
        }
        selectEl.querySelectorAll('option[data-temp-opt="1"]').forEach(function (opt) {
            opt.remove();
        });

        var cleanTarget = String(targetVal || '').trim();
        if (!cleanTarget) {
            return;
        }

        for (var i = 0; i < selectEl.options.length; i++) {
            if (selectEl.options[i].value.trim().toLowerCase() === cleanTarget.toLowerCase()) {
                selectEl.value = selectEl.options[i].value;
                return;
            }
        }

        var tempOpt = document.createElement('option');
        tempOpt.value = cleanTarget;
        tempOpt.textContent = cleanTarget;
        tempOpt.setAttribute('data-temp-opt', '1');
        selectEl.appendChild(tempOpt);
        selectEl.value = cleanTarget;
    }

    /**
     * Clear any inline error notice inside #sywat_results_edit_modal.
     */
    function clearModalError() {
        var modal = document.getElementById('sywat_results_edit_modal');
        if (!modal) {
            return;
        }
        var alertEl = modal.querySelector('#sywat_results_modal_error');
        if (alertEl) {
            alertEl.textContent = '';
            alertEl.classList.add('sywat-hidden');
        }
    }

    /**
     * Display an inline error banner inside #sywat_results_edit_modal.
     *
     * @param {string} message
     */
    function showModalError(message) {
        var modal = document.getElementById('sywat_results_edit_modal');
        if (!modal) {
            return;
        }
        var body = modal.querySelector('.sywat-modal-body');
        if (!body) {
            return;
        }
        var alertEl = modal.querySelector('#sywat_results_modal_error');
        if (!alertEl) {
            alertEl = document.createElement('div');
            alertEl.id = 'sywat_results_modal_error';
            alertEl.className = 'sywat-alert sywat-alert-danger';
            alertEl.setAttribute('role', 'alert');
            body.insertBefore(alertEl, body.firstChild);
        }
        alertEl.textContent = String(message || 'Unable to save Quick Edit changes.');
        alertEl.classList.remove('sywat-hidden');
    }

    /**
     * Render or update a top-of-card status notice banner on [sywat_results].
     *
     * @param {string} message
     * @param {string} type    'success' | 'danger'
     */
    function showResultsNotice(message, type) {
        var card = document.querySelector('.sywat-public-card');
        if (!card) {
            return;
        }
        var noticeEl = document.getElementById('sywat-notice');
        if (!noticeEl) {
            noticeEl = document.createElement('div');
            noticeEl.id = 'sywat-notice';
            card.insertBefore(noticeEl, card.firstChild);
        }
        noticeEl.className = 'sywat-alert ' + (type === 'danger' ? 'sywat-alert-danger' : 'sywat-alert-success');
        noticeEl.setAttribute('role', 'status');
        noticeEl.textContent = String(message || '');
    }

    /**
     * Populate and open the Staff Quick Edit modal for a single archer record.
     *
     * @param {Object} payload
     */
    function openEditModal(payload) {
        var data       = payload || {};
        var regIdInput = document.getElementById('edit_modal_reg_id');
        var nameInput  = document.getElementById('edit_modal_name');
        var verInput   = document.getElementById('edit_modal_expected_version');
        var divSelect  = document.getElementById('edit_modal_division');
        var genSelect  = document.getElementById('edit_modal_gender');
        var stySelect  = document.getElementById('edit_modal_style');
        var scoreInput = document.getElementById('edit_modal_score');
        var xInput     = document.getElementById('edit_modal_x_count');
        var ioInput    = document.getElementById('edit_modal_io_count');

        clearModalError();

        if (regIdInput) {
            regIdInput.value = data.regId || '';
        }
        if (nameInput) {
            nameInput.value = data.name || '';
        }
        if (verInput) {
            verInput.value = parseInt(data.rowVersion, 10) || 0;
        }

        setSelectValueWithFallback(divSelect, data.division || '');

        if (genSelect) {
            var genderStr = String(data.gender || '').toLowerCase();
            genSelect.value = (genderStr.indexOf('female') !== -1) ? 'Female' : 'Male';
        }

        setSelectValueWithFallback(stySelect, data.style || '');

        if (divSelect && stySelect && window.SYWAT && window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.applyStyleRules === 'function') {
            window.SYWAT.shootingStyles.applyStyleRules(stySelect, divSelect, { trigger: 'division' });
        }

        if (scoreInput) {
            scoreInput.value = data.score != null ? data.score : 0;
        }
        if (xInput) {
            xInput.value = data.xCount != null ? data.xCount : 0;
        }
        if (ioInput) {
            ioInput.value = data.ioCount != null ? data.ioCount : 0;
        }

        var modal = document.getElementById('sywat_results_edit_modal');
        if (modal) {
            var submitBtn = modal.querySelector('button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = false;
                if (submitBtn.getAttribute('data-orig-label')) {
                    submitBtn.textContent = submitBtn.getAttribute('data-orig-label');
                }
            }
            modal.classList.add('active');
        }
    }

    /**
     * Close the Staff Quick Edit modal and clear any temporary fallback options or error banners.
     */
    function closeEditModal() {
        var modal = document.getElementById('sywat_results_edit_modal');
        if (!modal) {
            return;
        }
        clearModalError();
        modal.classList.remove('active');
        modal.querySelectorAll('option[data-temp-opt="1"]').forEach(function (opt) {
            opt.remove();
        });
    }

    /**
     * Re-sort rows inside a single style block's <tbody> by (score DESC, x_count DESC, io_count DESC, display_name ASC)
     * and recalculate tie-aware place numbers (1, 2, 2, 4...) in place.
     *
     * @param {HTMLTableSectionElement|null} tbody
     */
    function resortAndRankStyleTbody(tbody) {
        if (!tbody) {
            return;
        }
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr.sywat-tourn-row'));
        if (rows.length === 0) {
            return;
        }

        function readRowMetric(row, attr, fallbackSelector) {
            var btn = row.querySelector('[data-sywat-action="results-open-edit-modal"]');
            if (btn && btn.hasAttribute(attr)) {
                return parseInt(btn.getAttribute(attr), 10) || 0;
            }
            if (fallbackSelector) {
                var cell = row.querySelector(fallbackSelector);
                if (cell) {
                    var m = (cell.textContent || '').match(/\d+/);
                    return m ? (parseInt(m[0], 10) || 0) : 0;
                }
            }
            return 0;
        }

        function readRowDisplayName(row) {
            var nameStrong = row.querySelector('.sywat-archer-cell-content strong');
            return nameStrong ? String(nameStrong.textContent || '').trim() : '';
        }

        rows.sort(function (a, b) {
            var sA = readRowMetric(a, 'data-score', '.sywat-score-cell');
            var sB = readRowMetric(b, 'data-score', '.sywat-score-cell');
            if (sA !== sB) {
                return sB - sA;
            }
            var xA = readRowMetric(a, 'data-x-count', null);
            var xB = readRowMetric(b, 'data-x-count', null);
            if (xA !== xB) {
                return xB - xA;
            }
            var ioA = readRowMetric(a, 'data-io-count', null);
            var ioB = readRowMetric(b, 'data-io-count', null);
            if (ioA !== ioB) {
                return ioB - ioA;
            }
            return readRowDisplayName(a).localeCompare(readRowDisplayName(b), undefined, { sensitivity: 'base' });
        });

        var currentRank = 1;
        var prevScore   = null;
        var prevX       = null;

        rows.forEach(function (row, idx) {
            tbody.appendChild(row);
            var sVal = readRowMetric(row, 'data-score', '.sywat-score-cell');
            var xVal = readRowMetric(row, 'data-x-count', null);

            if (prevScore === null || sVal !== prevScore || xVal !== prevX) {
                currentRank = idx + 1;
            }
            prevScore = sVal;
            prevX     = xVal;

            var placeStrong = row.querySelector('td:first-child strong');
            if (placeStrong) {
                placeStrong.textContent = String(currentRank);
            }
        });
    }

    /**
     * Apply a successful Quick Edit AJAX payload directly to the leaderboard DOM row.
     *
     * @param {Object} data
     * @return {boolean} True if updated in place without requiring a category-card rebuild.
     */
    function applyQuickEditRowUpdate(data) {
        if (!data || !data.reg_id || data.category_changed) {
            return false;
        }

        var editBtns = document.querySelectorAll('[data-sywat-action="results-open-edit-modal"]');
        var targetBtn = null;
        for (var i = 0; i < editBtns.length; i++) {
            if (editBtns[i].getAttribute('data-reg-id') === String(data.reg_id)) {
                targetBtn = editBtns[i];
                break;
            }
        }
        if (!targetBtn) {
            return false;
        }

        var row = targetBtn.closest('tr.sywat-tourn-row');
        if (!row) {
            return false;
        }

        var scoreVal = parseInt(data.score, 10) || 0;
        var xVal     = parseInt(data.x_count, 10) || 0;
        var ioVal    = parseInt(data.io_count, 10) || 0;
        var verVal   = parseInt(data.row_version, 10) || 0;
        var dispName = String(data.display_name || data.name || '');
        var rawName  = String(data.name || dispName);

        targetBtn.setAttribute('data-name', rawName);
        targetBtn.setAttribute('data-division', String(data.division || ''));
        targetBtn.setAttribute('data-gender', String(data.gender || ''));
        targetBtn.setAttribute('data-style', String(data.style || ''));
        targetBtn.setAttribute('data-score', String(scoreVal));
        targetBtn.setAttribute('data-x-count', String(xVal));
        targetBtn.setAttribute('data-io-count', String(ioVal));
        targetBtn.setAttribute('data-row-version', String(verVal));

        row.setAttribute('data-name', (dispName + ' ' + rawName).toLowerCase().trim());

        var nameStrong = row.querySelector('.sywat-archer-cell-content strong');
        if (nameStrong) {
            nameStrong.textContent = dispName;
        }

        var scoreCell = row.querySelector('.sywat-score-cell strong');
        if (scoreCell) {
            scoreCell.textContent = scoreVal + ' / ' + xVal + 'X';
        }

        // Update optional trailing I/Os cell when present on the table
        var table = row.closest('table');
        var ths   = table ? table.querySelectorAll('thead th') : [];
        if (ths.length > 0 && String(ths[ths.length - 1].textContent || '').trim().toUpperCase() === 'I/OS') {
            var lastTd = row.lastElementChild;
            if (lastTd && !lastTd.classList.contains('sywat-score-cell')) {
                if (scoreVal <= 0 && xVal <= 0 && ioVal <= 0) {
                    lastTd.innerHTML = '<span class="sywat-score-null">&mdash;</span>';
                } else {
                    lastTd.innerHTML = '';
                    var ioStrong = document.createElement('strong');
                    ioStrong.textContent = String(ioVal);
                    lastTd.appendChild(ioStrong);
                }
            }
        }

        resortAndRankStyleTbody(row.parentElement);
        applyTournFilters();
        return true;
    }

    /**
     * Submit Quick Edit form via zero-reload fetch() against wp_ajax_sywat_results_quick_edit.
     *
     * @param {HTMLFormElement} form
     */
    function submitQuickEditAjax(form) {
        var ajaxUrl = getResultsAjaxEndpoint();
        if (!ajaxUrl || typeof window.fetch !== 'function') {
            return false;
        }

        if (inFlightQuickEdit) {
            return true;
        }

        clearModalError();

        var submitBtn = form.querySelector('button[type="submit"]');
        var origLabel = 'Save Changes';
        if (submitBtn) {
            origLabel = submitBtn.getAttribute('data-orig-label') || submitBtn.textContent || 'Save Changes';
            submitBtn.setAttribute('data-orig-label', origLabel);
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving...';
        }

        var formData = new FormData(form);
        formData.set('action', 'sywat_results_quick_edit');
        if (!formData.get('sywat_nonce') && window.SYWAT.resultsConfig && window.SYWAT.resultsConfig.nonce) {
            formData.set('sywat_nonce', String(window.SYWAT.resultsConfig.nonce));
        }

        inFlightQuickEdit = true;

        window.fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
            .then(function (response) {
                return response.json().then(function (json) {
                    return { ok: response.ok, status: response.status, json: json };
                });
            })
            .then(function (res) {
                var payload = res.json || {};
                if (!res.ok || !payload.success) {
                    var errData = payload.data || {};
                    var errMsg  = errData.message || 'Unable to save Quick Edit changes. Please try again.';
                    showModalError(errMsg);
                    return;
                }

                var data = payload.data || {};
                var updatedInPlace = applyQuickEditRowUpdate(data);
                if (!updatedInPlace) {
                    // Archer moved to a different Division/Gender/Style card — refresh view once save is persisted
                    window.location.reload();
                    return;
                }

                closeEditModal();
                showResultsNotice(data.message || 'Archer record updated.', 'success');
            })
            .catch(function () {
                showModalError('Network error while saving changes. Please check your connection and try again.');
            })
            .finally(function () {
                inFlightQuickEdit = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = origLabel;
                }
            });

        return true;
    }

    /**
     * Filter the Single-Tournament Leaderboard cards, style blocks, and rows.
     */
    function applyTournFilters() {
        var divEl    = document.getElementById('sywat_tourn_filter_div');
        var genEl    = document.getElementById('sywat_tourn_filter_gen');
        var styleEl  = document.getElementById('sywat_tourn_filter_style');
        var searchEl = document.getElementById('sywat_tourn_search');

        if (!divEl && !genEl && !styleEl && !searchEl) {
            return;
        }

        var divFilter    = divEl ? divEl.value.toLowerCase().trim() : 'all';
        var genFilter    = genEl ? genEl.value.toLowerCase().trim() : 'all';
        var styleFilter  = styleEl ? styleEl.value.toLowerCase().trim() : 'all';
        var searchFilter = searchEl ? searchEl.value.toLowerCase().trim() : '';

        var cards        = document.querySelectorAll('.sywat-div-gen-card');
        var totalCount   = 0;
        var visibleCount = 0;

        cards.forEach(function (card) {
            var cardDiv  = (card.getAttribute('data-division') || '').toLowerCase().trim();
            var cardGen  = (card.getAttribute('data-gender') || '').toLowerCase().trim();
            var divMatch = (divFilter === 'all' || cardDiv === divFilter);
            var genMatch = (genFilter === 'all' || cardGen === genFilter);

            var cardHasVisibleBlock = false;
            var styleBlocks = card.querySelectorAll('.sywat-style-block');

            styleBlocks.forEach(function (block) {
                var blockStyle = (block.getAttribute('data-style') || '').toLowerCase().trim();
                var styleMatch = (styleFilter === 'all' || blockStyle === styleFilter);

                var blockHasVisibleRow = false;
                var rows = block.querySelectorAll('.sywat-tourn-row');

                rows.forEach(function (row) {
                    var name        = (row.getAttribute('data-name') || '').toLowerCase();
                    var searchMatch = (!searchFilter || name.indexOf(searchFilter) !== -1);
                    var isVisible   = (divMatch && genMatch && styleMatch && searchMatch);

                    totalCount++;
                    row.classList.toggle('sywat-hidden', !isVisible);
                    if (isVisible) {
                        blockHasVisibleRow = true;
                        visibleCount++;
                    }
                });

                block.classList.toggle('sywat-hidden', !blockHasVisibleRow);
                if (blockHasVisibleRow) {
                    cardHasVisibleBlock = true;
                }
            });

            card.classList.toggle('sywat-hidden', !cardHasVisibleBlock);
        });

        var counterEl = document.getElementById('sywat_tourn_counter');
        if (counterEl) {
            var isFiltered = (divFilter !== 'all' || genFilter !== 'all' || styleFilter !== 'all' || searchFilter !== '');
            if (!isFiltered || visibleCount === totalCount) {
                counterEl.classList.remove('is-filtered');
                counterEl.innerHTML = 'Total Tournament Shooters: <strong>' + totalCount + '</strong>';
            } else {
                counterEl.classList.add('is-filtered');
                counterEl.innerHTML = 'Displaying <strong>' + visibleCount + '</strong> of <strong>' + totalCount + '</strong> Archers';
            }
        }
    }

    /**
     * Reset all Single-Tournament Leaderboard filters and re-apply.
     */
    function resetTournFilters() {
        var divEl    = document.getElementById('sywat_tourn_filter_div');
        var genEl    = document.getElementById('sywat_tourn_filter_gen');
        var styleEl  = document.getElementById('sywat_tourn_filter_style');
        var searchEl = document.getElementById('sywat_tourn_search');

        if (divEl) {
            divEl.value = 'all';
        }
        if (genEl) {
            genEl.value = 'all';
        }
        if (styleEl) {
            styleEl.value = 'all';
        }
        if (searchEl) {
            searchEl.value = '';
        }
        applyTournFilters();
    }

    /**
     * Filter the Season Standings cards, style blocks, and rows.
     */
    function applyStandingsFilters() {
        var divEl    = document.getElementById('sywat_standings_filter_div');
        var genEl    = document.getElementById('sywat_standings_filter_gen');
        var styleEl  = document.getElementById('sywat_standings_filter_style');
        var searchEl = document.getElementById('sywat_standings_search');

        if (!divEl && !genEl && !styleEl && !searchEl) {
            return;
        }

        var divFilter    = divEl ? divEl.value.toLowerCase().trim() : 'all';
        var genFilter    = genEl ? genEl.value.toLowerCase().trim() : 'all';
        var styleFilter  = styleEl ? styleEl.value.toLowerCase().trim() : 'all';
        var searchFilter = searchEl ? searchEl.value.toLowerCase().trim() : '';

        var cards        = document.querySelectorAll('.sywat-div-gen-card');
        var totalCount   = 0;
        var visibleCount = 0;

        cards.forEach(function (card) {
            var cardDiv  = (card.getAttribute('data-division') || '').toLowerCase().trim();
            var cardGen  = (card.getAttribute('data-gender') || '').toLowerCase().trim();
            var divMatch = (divFilter === 'all' || cardDiv === divFilter);
            var genMatch = (genFilter === 'all' || cardGen === genFilter);

            var cardHasVisibleBlock = false;
            var styleBlocks = card.querySelectorAll('.sywat-style-block');

            styleBlocks.forEach(function (block) {
                var blockStyle = (block.getAttribute('data-style') || '').toLowerCase().trim();
                var styleMatch = (styleFilter === 'all' || blockStyle === styleFilter);

                var blockHasVisibleRow = false;
                var rows = block.querySelectorAll('.sywat-standings-row');

                rows.forEach(function (row) {
                    var name         = (row.getAttribute('data-name') || '').toLowerCase();
                    var searchMatch  = (!searchFilter || name.indexOf(searchFilter) !== -1);
                    var isRowVisible = (divMatch && genMatch && styleMatch && searchMatch);

                    totalCount++;
                    row.classList.toggle('sywat-hidden', !isRowVisible);
                    if (isRowVisible) {
                        blockHasVisibleRow = true;
                        visibleCount++;
                    }
                });

                block.classList.toggle('sywat-hidden', !blockHasVisibleRow);
                if (blockHasVisibleRow) {
                    cardHasVisibleBlock = true;
                }
            });

            card.classList.toggle('sywat-hidden', !cardHasVisibleBlock);
        });

        var counterEl = document.getElementById('sywat_standings_counter');
        if (counterEl) {
            var isFiltered = (divFilter !== 'all' || genFilter !== 'all' || styleFilter !== 'all' || searchFilter !== '');
            if (!isFiltered || visibleCount === totalCount) {
                counterEl.classList.remove('is-filtered');
                counterEl.innerHTML = 'Total Season Shooters: <strong>' + totalCount + '</strong>';
            } else {
                counterEl.classList.add('is-filtered');
                counterEl.innerHTML = 'Displaying <strong>' + visibleCount + '</strong> of <strong>' + totalCount + '</strong> Season Shooters';
            }
        }
    }

    /**
     * Reset all Season Standings filters and re-apply.
     */
    function resetStandingsFilters() {
        var divEl    = document.getElementById('sywat_standings_filter_div');
        var genEl    = document.getElementById('sywat_standings_filter_gen');
        var styleEl  = document.getElementById('sywat_standings_filter_style');
        var searchEl = document.getElementById('sywat_standings_search');

        if (divEl) {
            divEl.value = 'all';
        }
        if (genEl) {
            genEl.value = 'all';
        }
        if (styleEl) {
            styleEl.value = 'all';
        }
        if (searchEl) {
            searchEl.value = '';
        }
        applyStandingsFilters();
    }

    // Delegated click listener for buttons and modal triggers
    document.addEventListener('click', function (e) {
        var target = e.target && e.target.closest ? e.target.closest('[data-sywat-action]') : null;
        if (!target) {
            return;
        }
        var action = target.getAttribute('data-sywat-action');
        if (action === 'results-dir-reset') {
            resetDirectoryFilters();
        } else if (action === 'results-tourn-reset') {
            resetTournFilters();
        } else if (action === 'results-standings-reset') {
            resetStandingsFilters();
        } else if (action === 'results-open-edit-modal') {
            openEditModal({
                regId:      target.getAttribute('data-reg-id') || '',
                name:       target.getAttribute('data-name') || '',
                division:   target.getAttribute('data-division') || '',
                gender:     target.getAttribute('data-gender') || '',
                style:      target.getAttribute('data-style') || '',
                score:      target.getAttribute('data-score') || 0,
                xCount:     target.getAttribute('data-x-count') || 0,
                ioCount:    target.getAttribute('data-io-count') || 0,
                rowVersion: target.getAttribute('data-row-version') || 0
            });
        } else if (action === 'results-close-edit-modal') {
            closeEditModal();
        }
    });

    // Delegated change listener for dropdown filters, season selectors, and Quick Edit style/division rules
    document.addEventListener('change', function (e) {
        var rawTarget = e.target;
        if (rawTarget && (rawTarget.id === 'edit_modal_division' || rawTarget.id === 'edit_modal_style')) {
            var divSelect = document.getElementById('edit_modal_division');
            var stySelect = document.getElementById('edit_modal_style');
            if (divSelect && stySelect && window.SYWAT && window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.applyStyleRules === 'function') {
                window.SYWAT.shootingStyles.applyStyleRules(
                    stySelect,
                    divSelect,
                    { trigger: rawTarget.id === 'edit_modal_division' ? 'division' : 'style' }
                );
            }
            return;
        }

        var target = rawTarget && rawTarget.closest ? rawTarget.closest('[data-sywat-action]') : null;
        if (!target) {
            return;
        }
        var action = target.getAttribute('data-sywat-action');
        if (action === 'results-submit-form' && target.form) {
            target.form.submit();
        } else if (action === 'results-dir-filter') {
            applyDirectoryFilters();
        } else if (action === 'results-tourn-filter') {
            applyTournFilters();
        } else if (action === 'results-standings-filter') {
            applyStandingsFilters();
        }
    });

    // Delegated input listener for live search inputs
    document.addEventListener('input', function (e) {
        var target = e.target && e.target.closest ? e.target.closest('[data-sywat-action]') : null;
        if (!target) {
            return;
        }
        var action = target.getAttribute('data-sywat-action');
        if (action === 'results-dir-filter') {
            applyDirectoryFilters();
        } else if (action === 'results-tourn-filter') {
            applyTournFilters();
        } else if (action === 'results-standings-filter') {
            applyStandingsFilters();
        }
    });

    // Zero-reload AJAX Quick Edit submission (with fallback double-submit lock if fetch is unavailable)
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.closest || !form.closest('#sywat_results_edit_modal')) {
            return;
        }

        if (submitQuickEditAjax(form)) {
            e.preventDefault();
            return;
        }

        var submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn && !submitBtn.disabled) {
            if (!submitBtn.getAttribute('data-orig-label')) {
                submitBtn.setAttribute('data-orig-label', submitBtn.textContent);
            }
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving...';
        }
    });

    window.SYWAT.results = {
        applyDirectoryFilters: applyDirectoryFilters,
        resetDirectoryFilters: resetDirectoryFilters,
        applyTournFilters:     applyTournFilters,
        resetTournFilters:     resetTournFilters,
        applyStandingsFilters: applyStandingsFilters,
        resetStandingsFilters: resetStandingsFilters,
        openEditModal:         openEditModal,
        closeEditModal:        closeEditModal
    };
})(window, document);
