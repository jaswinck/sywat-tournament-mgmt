/**
 * SYWAT Archery - Public Results & Season Standings Controller
 * Path: assets/js/sywat-results.js
 * Description: External vanilla JS controller for the [sywat_results] portal. Handles live Tournament Directory filtering, Single-Tournament Leaderboard filtering, Season Standings filtering, Season selector form submission, and Staff Quick Edit modal open/close/submit-lock lifecycle via delegated data-sywat-action attributes.
 * Compliance: Pure vanilla JS (zero jQuery), namespaced under window.SYWAT.results (zero bare window.* globals), delegated data-sywat-action listeners, zero document-level keydown listeners (handled by sywat-modal-manager.js), zero element.style.* mutations (strictly .sywat-hidden and .active class toggling).
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

(function (window, document) {
    'use strict';

    window.SYWAT = window.SYWAT || {};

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
     * Populate and open the Staff Quick Edit modal for a single archer record.
     *
     * @param {Object} payload
     */
    function openEditModal(payload) {
        var data = payload || {};
        var regIdInput = document.getElementById('edit_modal_reg_id');
        var nameInput  = document.getElementById('edit_modal_name');
        var verInput   = document.getElementById('edit_modal_expected_version');
        var genSelect  = document.getElementById('edit_modal_gender');
        var scoreInput = document.getElementById('edit_modal_score');
        var xInput     = document.getElementById('edit_modal_x_count');
        var ioInput    = document.getElementById('edit_modal_io_count');

        if (regIdInput) {
            regIdInput.value = data.regId || '';
        }
        if (nameInput) {
            nameInput.value = data.name || '';
        }
        if (verInput) {
            verInput.value = parseInt(data.rowVersion, 10) || 0;
        }

        setSelectValueWithFallback(document.getElementById('edit_modal_division'), data.division || '');

        if (genSelect) {
            var genderStr = String(data.gender || '').toLowerCase();
            genSelect.value = (genderStr.indexOf('female') !== -1) ? 'Female' : 'Male';
        }

        setSelectValueWithFallback(document.getElementById('edit_modal_style'), data.style || '');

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
     * Close the Staff Quick Edit modal and clear any temporary fallback options.
     */
    function closeEditModal() {
        var modal = document.getElementById('sywat_results_edit_modal');
        if (!modal) {
            return;
        }
        modal.classList.remove('active');
        modal.querySelectorAll('option[data-temp-opt="1"]').forEach(function (opt) {
            opt.remove();
        });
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

    // Delegated change listener for dropdown filters and season selectors
    document.addEventListener('change', function (e) {
        var target = e.target && e.target.closest ? e.target.closest('[data-sywat-action]') : null;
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

    // Double-submit lock on Quick Edit form
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.closest || !form.closest('#sywat_results_edit_modal')) {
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
