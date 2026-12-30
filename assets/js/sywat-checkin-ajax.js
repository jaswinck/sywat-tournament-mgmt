/**
 * SYWAT Archery - Check-In Desk AJAX Controller & Live Delta Sync
 * Path: assets/js/sywat-checkin-ajax.js
 * Description: Intercepts #sywat_desk_checkin_form (save_checkin), #sywat_desk_edit_form (save_edit), and .sywat-table-action-form (undo_checkin) submissions via fetch() against admin-ajax.php so check-ins complete in ~150-300ms without full-page reloads. Forwards expected_version from the target archer row for optimistic locking, handles HTTP 409 stale_write conflicts by refreshing the stale row in place, runs visibility-gated 15-second live delta polling against wp_ajax_sywat_desk_sync_delta so concurrent volunteers see check-ins and deletions in near real-time, and falls back gracefully to standard POST submission if fetch or AJAX config is unavailable.
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, class-based visibility (.sywat-hidden / .sywat-dismissing), namespaced under window.SYWAT.checkinAjax, delegated submit listener, zero document-level keydown listeners.
 * Version: 1.3.0
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    let inFlightRequest    = false;
    let inFlightDelta      = false;
    let noticeDismissTimer = null;
    let deltaPollTimer     = null;
    function getAjaxConfig() {
        return (window.SYWAT && window.SYWAT.checkinAjaxConfig && typeof window.SYWAT.checkinAjaxConfig === 'object')
            ? window.SYWAT.checkinAjaxConfig
            : {};
    }

    let lastSyncTimestamp  = getAjaxConfig().serverTimestamp
        ? String(getAjaxConfig().serverTimestamp)
        : '';

    const DELTA_POLL_INTERVAL_MS = 15000;

    function escapeHtmlAjax(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function getDeskAjaxEndpoint() {
        const cfg = getAjaxConfig();
        if (cfg.ajaxUrl) {
            return String(cfg.ajaxUrl);
        }
        if (typeof window.ajaxurl === 'string' && window.ajaxurl !== '') {
            return window.ajaxurl;
        }
        return '';
    }

    function getDeskNonce() {
        const cfg = getAjaxConfig();
        if (cfg.nonce) {
            return String(cfg.nonce);
        }
        const nonceInput = document.querySelector('#sywat_desk_checkin_form input[name="sywat_nonce"]');
        return nonceInput ? String(nonceInput.value || '') : '';
    }

    function getRowExpectedVersion(regId) {
        if (!regId) return '';
        const selector = '#sywat_desk_archers_table .sywat-archer-row[data-reg-id="' + String(regId).replace(/"/g, '\\"') + '"]';
        const row      = document.querySelector(selector);
        if (!row) return '';
        const ver = parseInt(row.getAttribute('data-version') || '', 10);
        return (!isNaN(ver) && ver > 0) ? String(ver) : '';
    }

    /**
     * Render a top-level or modal-scoped alert banner using standard SYWAT alert classes.
     */
    function showDeskAjaxNotice(message, type, targetContainer) {
        const container = targetContainer || document.getElementById('sywat_desk_ajax_notice');
        if (!container || !message) return;

        if (noticeDismissTimer && !targetContainer) {
            window.clearTimeout(noticeDismissTimer);
            noticeDismissTimer = null;
        }

        const alertClass = (type === 'error') ? 'sywat-alert sywat-alert-danger' : 'sywat-alert sywat-alert-success';
        const prefixIcon = (type === 'error') ? '⚠️ ' : '✅ ';

        container.innerHTML = '<div class="' + alertClass + '">' + prefixIcon + escapeHtmlAjax(message) + '</div>';
        container.classList.remove('sywat-hidden');

        if (type !== 'error' && !targetContainer) {
            noticeDismissTimer = window.setTimeout(function() {
                const alertEl = container.querySelector('.sywat-alert');
                if (alertEl) {
                    alertEl.classList.add('sywat-dismissing');
                    window.setTimeout(function() {
                        container.innerHTML = '';
                    }, 500);
                }
            }, 4000);
        }
    }

    function clearModalAjaxError() {
        const errBox = document.getElementById('sywat_checkin_modal_ajax_error');
        if (errBox) {
            errBox.innerHTML = '';
            errBox.classList.add('sywat-hidden');
        }
    }

    function showModalAjaxError(message) {
        const form = document.getElementById('sywat_desk_checkin_form');
        if (!form) {
            showDeskAjaxNotice(message, 'error');
            return;
        }

        let errBox = document.getElementById('sywat_checkin_modal_ajax_error');
        if (!errBox) {
            errBox = document.createElement('div');
            errBox.id = 'sywat_checkin_modal_ajax_error';
            form.insertBefore(errBox, form.firstChild);
        }

        showDeskAjaxNotice(message, 'error', errBox);
    }

    /**
     * Update a single archer row in #sywat_desk_archers_table from the server's enriched row payload.
     */
    function applyRowUpdate(rowData) {
        if (!rowData || !rowData.id) return;

        const selector = '#sywat_desk_archers_table .sywat-archer-row[data-reg-id="' + String(rowData.id).replace(/"/g, '\\"') + '"]';
        const row      = document.querySelector(selector);
        if (!row) return;

        const isCheckedIn  = !!rowData.is_checked_in;
        const isLineClosed = !!rowData.is_line_closed;
        const needsCheckin = !!rowData.needs_checkin;
        const tbl          = rowData.table_display || {};

        row.setAttribute('data-line-idx', String(rowData.resolved_line_idx || '0'));
        row.setAttribute('data-needs-checkin', needsCheckin ? '1' : '0');
        if (rowData.version) {
            row.setAttribute('data-version', String(rowData.version));
        }
        if (rowData.search_tokens) {
            row.setAttribute('data-name', String(rowData.search_tokens));
        }
        if (rowData.modal_payload) {
            row.setAttribute('data-archer', JSON.stringify(rowData.modal_payload));
        }

        const cells = row.querySelectorAll('td');
        if (cells.length < 9) return;

        // Cell 0: Name, optional Round badge, and OWE badge
        let cell0Html = '<div class="sywat-archer-name">' + escapeHtmlAjax(rowData.display_name || '');
        if (rowData.round_label) {
            cell0Html += ' <span class="sywat-badge sywat-badge-prereg">' + escapeHtmlAjax(rowData.round_label) + '</span>';
        }
        cell0Html += '</div>';
        if (rowData.owe_badge_text) {
            cell0Html += '<div class="sywat-owe-badge-wrap"><span class="sywat-badge sywat-badge-full">' + escapeHtmlAjax(rowData.owe_badge_text) + '</span></div>';
        }
        cells[0].innerHTML = cell0Html;

        // Cell 1: Type badge
        if (tbl.type) {
            const badgeCls = tbl.badge_class || 'sywat-badge-prereg';
            cells[1].innerHTML = '<span class="sywat-badge ' + escapeHtmlAjax(badgeCls) + '">' + escapeHtmlAjax(tbl.type) + '</span>';
        }

        // Cells 2..5: Line, Division, Gender, Style
        if (typeof tbl.line !== 'undefined') cells[2].textContent = tbl.line;
        if (typeof tbl.division !== 'undefined') cells[3].textContent = tbl.division;
        if (typeof tbl.gender !== 'undefined') cells[4].textContent = tbl.gender;
        if (typeof tbl.style !== 'undefined') cells[5].textContent = tbl.style;

        // Cell 6: Rate / Paid
        if (rowData.is_promo_free) {
            cells[6].innerHTML = '<span class="sywat-badge sywat-badge-open">Promo ($0.00)</span>';
        } else if (typeof tbl.paid !== 'undefined') {
            cells[6].textContent = tbl.paid;
        }

        // Cell 7: Distance
        if (typeof tbl.distance !== 'undefined') {
            cells[7].textContent = tbl.distance;
        }

        // Cell 8: Actions (Checked In / Check In Archer + Edit)
        const tournEl  = document.getElementById('sywat_selected_tournament');
        const lineEl   = document.getElementById('sywat_selected_line_idx');
        const searchEl = document.getElementById('sywat_search_input');
        const nonce    = getDeskNonce();
        const tournVal = tournEl ? String(tournEl.value || '') : '';
        const lineVal  = lineEl ? String(lineEl.value || 'all') : 'all';
        const queryVal = searchEl ? String(searchEl.value || '') : '';

        let primaryActionHtml = '';
        if (isLineClosed) {
            primaryActionHtml = isCheckedIn
                ? '<span class="sywat-badge sywat-badge-open">✓ Checked In</span>'
                : '<span class="sywat-badge sywat-badge-full">Line Closed</span>';
        } else if (isCheckedIn) {
            primaryActionHtml =
                '<form method="post" class="sywat-table-action-form">' +
                    '<input type="hidden" name="sywat_nonce" value="' + escapeHtmlAjax(nonce) + '">' +
                    '<input type="hidden" name="selected_tournament" value="' + escapeHtmlAjax(tournVal) + '">' +
                    '<input type="hidden" name="selected_line_idx" class="sywat-desk-hidden-line" value="' + escapeHtmlAjax(lineVal) + '">' +
                    '<input type="hidden" name="search_query" class="sywat-hidden-search" value="' + escapeHtmlAjax(queryVal) + '">' +
                    '<input type="hidden" name="sywat_action" value="undo_checkin">' +
                    '<input type="hidden" name="reg_id" value="' + escapeHtmlAjax(rowData.id) + '">' +
                    '<button type="submit" class="sywat-btn sywat-btn-checkedin sywat-btn-icon-checkedin">Checked In</button>' +
                '</form>';
        } else {
            primaryActionHtml =
                '<button type="button" class="sywat-btn sywat-btn-success-solid sywat-btn-icon-checkin" data-sywat-action="open-desk-checkin-modal">Check In Archer</button>';
        }

        cells[8].innerHTML =
            '<div class="sywat-table-actions-vertical">' +
                primaryActionHtml +
                '<button type="button" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit" data-sywat-action="open-desk-edit-modal">Edit</button>' +
            '</div>';
    }

    /**
     * Remove soft-deleted archer rows returned by live delta sync.
     */
    function applyDeletedRows(deletedIds) {
        if (!Array.isArray(deletedIds) || deletedIds.length === 0) return;

        deletedIds.forEach(function(regId) {
            if (!regId) return;
            const selector = '#sywat_desk_archers_table .sywat-archer-row[data-reg-id="' + String(regId).replace(/"/g, '\\"') + '"]';
            const row      = document.querySelector(selector);
            if (row) {
                row.remove();
            }
        });
    }

    /**
     * Update Line Capacity Tracker card badges and open-slot counts in place.
     */
    function applyLineStatsUpdate(lineStats) {
        if (!lineStats || typeof lineStats !== 'object') return;

        Object.keys(lineStats).forEach(function(lineIdx) {
            const card = document.querySelector('.sywat-tracker-card[data-tracker-line-idx="' + String(lineIdx).replace(/"/g, '\\"') + '"]');
            if (!card) return;

            const stats     = lineStats[lineIdx] || {};
            const checkedEl = card.querySelector('[data-tracker-checkedin]');
            const open20El  = card.querySelector('[data-tracker-20yd]');
            const openCubEl = card.querySelector('[data-tracker-cub]');

            if (checkedEl) {
                const cIn  = parseInt(stats.checked_in || 0, 10);
                const tReg = parseInt(stats.total_reg || 0, 10);
                checkedEl.textContent = cIn + ' / ' + tReg + ' Checked In';
            }

            if (open20El) {
                const o20 = parseInt(stats.open_20yd || 0, 10);
                open20El.innerHTML = (o20 === 0)
                    ? '<span class="sywat-badge sywat-badge-full">FULL</span>'
                    : (o20 + ' Open');
            }

            if (openCubEl) {
                const oCub = parseInt(stats.open_cub || 0, 10);
                openCubEl.innerHTML = (oCub === 0)
                    ? '<span class="sywat-badge sywat-badge-full">FULL</span>'
                    : (oCub + ' Open');
            }
        });
    }

    /**
     * Apply complete AJAX response or live delta sync payload to the Check-In Desk DOM.
     */
    function syncDeskFromAjaxPayload(payload) {
        if (!payload || typeof payload !== 'object') return;

        if (payload.server_timestamp) {
            lastSyncTimestamp = String(payload.server_timestamp);
        }

        if (payload.existing_families_by_line && typeof payload.existing_families_by_line === 'object') {
            window.SYWAT.checkinConfig = window.SYWAT.checkinConfig || {};
            window.SYWAT.checkinConfig.existingFamiliesByLine = payload.existing_families_by_line;
        }

        if (payload.updated_rows && typeof payload.updated_rows === 'object') {
            Object.keys(payload.updated_rows).forEach(function(regId) {
                applyRowUpdate(payload.updated_rows[regId]);
            });
        }

        if (Array.isArray(payload.deleted_ids) && payload.deleted_ids.length > 0) {
            applyDeletedRows(payload.deleted_ids);
        }

        if (payload.line_stats) {
            applyLineStatsUpdate(payload.line_stats);
        }

        if (window.SYWAT && window.SYWAT.checkin && typeof window.SYWAT.checkin.applyLineAndSearchFilter === 'function') {
            window.SYWAT.checkin.applyLineAndSearchFilter();
        }
    }

    /**
     * Lightweight live delta poll (wp_ajax_sywat_desk_sync_delta) for multi-volunteer sync.
     * Skips polling when tab is hidden, another request is in flight, or a modal is open.
     */
    function pollDeskDelta(forceNow) {
        const ajaxUrl = getDeskAjaxEndpoint();
        const nonce   = getDeskNonce();
        const tournEl = document.getElementById('sywat_selected_tournament');
        const tourn   = tournEl ? String(tournEl.value || '').trim() : '';

        if (!ajaxUrl || !nonce || !tourn || typeof window.fetch !== 'function') {
            return;
        }

        if (inFlightDelta || (!forceNow && inFlightRequest)) {
            return;
        }

        if (!forceNow) {
            if (document.visibilityState === 'hidden') return;
            if (document.querySelector('.sywat-modal-backdrop.active')) return;
        }

        inFlightDelta = true;

        const formData = new FormData();
        formData.append('action', 'sywat_desk_sync_delta');
        formData.append('sywat_nonce', nonce);
        formData.append('tournament', tourn);
        if (lastSyncTimestamp) {
            formData.append('since', lastSyncTimestamp);
        }

        window.fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
            .then(function(response) { return response.json(); })
            .then(function(payload) {
                if (!payload || !payload.success || !payload.data) return;
                if (payload.data.server_timestamp) {
                    lastSyncTimestamp = String(payload.data.server_timestamp);
                }
                if (payload.data.has_changes) {
                    syncDeskFromAjaxPayload(payload.data);
                }
            })
            .catch(function() {})
            .finally(function() {
                inFlightDelta = false;
            });
    }

    function startDeskDeltaPolling() {
        if (deltaPollTimer || !document.getElementById('sywat_desk_archers_table')) {
            return;
        }
        deltaPollTimer = window.setInterval(function() {
            pollDeskDelta(false);
        }, DELTA_POLL_INTERVAL_MS);
    }

    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'visible') {
            pollDeskDelta(false);
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startDeskDeltaPolling);
    } else {
        startDeskDeltaPolling();
    }

    /**
     * Send Check-In or Undo Check-In form data to admin-ajax.php with optimistic locking
     * (expected_version) and update UI in place.
     */
    function submitDeskAjaxForm(form, wpAction, submitBtn, loadingLabel) {
        const ajaxUrl = getDeskAjaxEndpoint();
        if (!ajaxUrl || typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
            form.submit();
            return;
        }

        if (inFlightRequest) {
            return;
        }

        inFlightRequest = true;
        clearModalAjaxError();

        const origBtnText = submitBtn ? submitBtn.textContent : '';
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = loadingLabel;
        }

        const formData = new FormData(form);
        formData.set('action', wpAction);

        if (!formData.get('sywat_nonce')) {
            const fallbackNonce = getDeskNonce();
            if (fallbackNonce) {
                formData.set('sywat_nonce', fallbackNonce);
            }
        }

        const targetRegId = formData.get('reg_id') ? String(formData.get('reg_id')) : '';
        if (targetRegId && !formData.get('expected_version')) {
            const expectedVer = getRowExpectedVersion(targetRegId);
            if (expectedVer) {
                formData.set('expected_version', expectedVer);
            }
        }

        window.fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
            .then(function(response) {
                return response.json().then(function(json) {
                    return { ok: response.ok, status: response.status, json: json };
                });
            })
            .then(function(result) {
                const payload = result && result.json ? result.json : null;
                if (!result.ok || !payload || !payload.success) {
                    const errData = (payload && payload.data && typeof payload.data === 'object') ? payload.data : {};
                    const errMsg  = errData.message
                        ? errData.message
                        : 'Unable to save check-in changes. Please try again.';

                    if (wpAction === 'sywat_desk_checkin') {
                        showModalAjaxError(errMsg);
                    } else {
                        showDeskAjaxNotice(errMsg, 'error');
                    }

                    if (result.status === 409 || errData.code === 'stale_write') {
                        pollDeskDelta(true);
                    }
                    return;
                }

                const data = payload.data || {};
                syncDeskFromAjaxPayload(data);

                if (wpAction === 'sywat_desk_checkin') {
                    if (window.SYWAT && window.SYWAT.checkin && typeof window.SYWAT.checkin.closeCheckinModal === 'function') {
                        window.SYWAT.checkin.closeCheckinModal();
                    } else {
                        const modal = document.getElementById('sywat_checkin_modal');
                        if (modal) modal.classList.remove('active');
                    }
                } else if (wpAction === 'sywat_desk_save_edit') {
                    if (window.SYWAT && window.SYWAT.checkin && typeof window.SYWAT.checkin.closeEditModal === 'function') {
                        window.SYWAT.checkin.closeEditModal();
                    } else {
                        const editModal = document.getElementById('sywat_edit_modal');
                        if (editModal) editModal.classList.remove('active');
                    }
                }

                if (data.message) {
                    showDeskAjaxNotice(data.message, 'success');
                }
            })
            .catch(function() {
                const netMsg = 'Network error while communicating with the server. Please check your connection and try again.';
                if (wpAction === 'sywat_desk_checkin') {
                    showModalAjaxError(netMsg);
                } else {
                    showDeskAjaxNotice(netMsg, 'error');
                }
            })
            .finally(function() {
                inFlightRequest = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = origBtnText;
                }
            });
    }

    // Delegated Submit Listener for Check-In Modal Form & Row Undo Check-In Forms
    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (!form || form.tagName !== 'FORM') return;

        // 1. Complete Check-In Modal Submission
        if (form.id === 'sywat_desk_checkin_form') {
            if (!getDeskAjaxEndpoint() || typeof window.fetch !== 'function') {
                return;
            }
            e.preventDefault();
            const submitBtn = form.querySelector('button[type="submit"][value="save_checkin"], button[type="submit"]');
            submitDeskAjaxForm(form, 'sywat_desk_checkin', submitBtn, 'Saving...');
            return;
        }

        // 2. Edit Archer Modal Submission (save_edit via AJAX; delete_archer stays standard POST)
        if (form.id === 'sywat_desk_edit_form') {
            if (e.submitter && e.submitter.value && e.submitter.value !== 'save_edit') {
                return;
            }
            if (!getDeskAjaxEndpoint() || typeof window.fetch !== 'function') {
                return;
            }
            e.preventDefault();
            const saveBtn = (e.submitter && e.submitter.value === 'save_edit')
                ? e.submitter
                : form.querySelector('button[type="submit"][value="save_edit"]');
            submitDeskAjaxForm(form, 'sywat_desk_save_edit', saveBtn, 'Saving...');
            return;
        }

        // 3. Row Undo Check-In Submission
        if (form.classList.contains('sywat-table-action-form')) {
            const actionInput = form.querySelector('input[name="sywat_action"]');
            if (actionInput && actionInput.value === 'undo_checkin') {
                if (!getDeskAjaxEndpoint() || typeof window.fetch !== 'function') {
                    return;
                }
                e.preventDefault();
                const undoBtn = form.querySelector('button[type="submit"]');
                submitDeskAjaxForm(form, 'sywat_desk_undo_checkin', undoBtn, 'Updating...');
            }
        }
    });

    window.SYWAT.checkinAjax = {
        syncDeskFromAjaxPayload: syncDeskFromAjaxPayload,
        pollDeskDelta: pollDeskDelta
    };
})();
