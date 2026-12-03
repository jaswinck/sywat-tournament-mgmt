/**
 * SYWAT Archery - Roles & Permissions Manager Client Controller
 * Path: assets/js/sywat-roles.js
 * Description: Manages live matrix search filtering, per-role column All/None toggles, WordPress Navigation Menu restriction row toggles, and delegated form confirmation prompts for [sywat_manage_roles].
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, class-based visibility (.sywat-hidden), delegated event listeners, namespaced under window.SYWAT.roles.
 * Author: SYWAT Archery
 * Version: 1.0.1
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    /**
     * Filter capability or menu matrix rows by search text and hide empty group headers.
     *
     * @param {string} tableId Target table DOM ID.
     * @param {string} query   Raw search string.
     * @return {void}
     */
    function filterMatrixTable(tableId, query) {
        if (!tableId) {
            return;
        }
        const table = document.getElementById(tableId);
        if (!table) {
            return;
        }

        const needle = (query || '').trim().toLowerCase();
        const rows = table.querySelectorAll('tbody tr');
        let currentGroupRow = null;
        let currentGroupVisibleCount = 0;

        function finalizeGroup() {
            if (!currentGroupRow) {
                return;
            }
            if (needle !== '' && currentGroupVisibleCount === 0) {
                currentGroupRow.classList.add('sywat-hidden');
            } else {
                currentGroupRow.classList.remove('sywat-hidden');
            }
        }

        rows.forEach(function(row) {
            if (row.classList.contains('sywat-roles-group-row')) {
                finalizeGroup();
                currentGroupRow = row;
                currentGroupVisibleCount = 0;
                return;
            }

            if (!row.classList.contains('sywat-roles-matrix-row')) {
                return;
            }

            const haystack = (row.getAttribute('data-search') || row.textContent || '').toLowerCase();
            const isMatch = (needle === '' || haystack.indexOf(needle) !== -1);

            if (isMatch) {
                row.classList.remove('sywat-hidden');
                currentGroupVisibleCount++;
            } else {
                row.classList.add('sywat-hidden');
            }
        });

        finalizeGroup();
    }

    /**
     * Toggle all enabled checkboxes in a specific role column (All / None).
     * If all visible checkboxes in the column are checked, unchecks them; otherwise checks all.
     *
     * @param {string} tableId  Target table DOM ID.
     * @param {string} roleSlug Target role slug matching data-role-col.
     * @return {void}
     */
    function toggleRoleColumn(tableId, roleSlug) {
        if (!tableId || !roleSlug) {
            return;
        }
        const table = document.getElementById(tableId);
        if (!table) {
            return;
        }

        const checkboxes = Array.prototype.slice.call(
            table.querySelectorAll('tbody input[type="checkbox"][data-role-col="' + CSS.escape(roleSlug) + '"]')
        ).filter(function(cb) {
            if (cb.disabled) {
                return false;
            }
            const row = cb.closest('tr');
            return !row || !row.classList.contains('sywat-hidden');
        });

        if (checkboxes.length === 0) {
            return;
        }

        const allChecked = checkboxes.every(function(cb) {
            return cb.checked;
        });

        const nextState = !allChecked;
        checkboxes.forEach(function(cb) {
            cb.checked = nextState;
        });
    }

    /**
     * Enable or disable per-role checkboxes on a WordPress Navigation Menu row
     * when its "Restrict" checkbox is toggled.
     *
     * @param {HTMLInputElement} restrictCheckbox The Restrict checkbox element.
     * @return {void}
     */
    function toggleWpNavRestrictRow(restrictCheckbox) {
        if (!restrictCheckbox) {
            return;
        }
        const itemId = restrictCheckbox.getAttribute('data-item-id');
        if (!itemId) {
            return;
        }

        const isRestricted = !!restrictCheckbox.checked;
        const roleBoxes = document.querySelectorAll('input[type="checkbox"][data-wp-nav-role="' + CSS.escape(itemId) + '"]');

        roleBoxes.forEach(function(cb) {
            const isAdminBox = cb.getAttribute('data-wp-nav-admin') === '1';
            if (isAdminBox) {
                cb.checked = true;
                cb.disabled = true;
                return;
            }

            if (isRestricted) {
                cb.disabled = false;
            } else {
                cb.checked = true;
                cb.disabled = true;
            }
        });
    }

    /**
     * Bind delegated event listeners scoped to #sywat_roles_manager_app.
     *
     * @return {void}
     */
    function init() {
        const app = document.getElementById('sywat_roles_manager_app');
        if (!app || app.getAttribute('data-sywat-roles-init') === '1') {
            return;
        }
        app.setAttribute('data-sywat-roles-init', '1');

        // Live search input
        app.addEventListener('input', function(event) {
            const target = event.target.closest('[data-sywat-action="filter-roles-matrix"]');
            if (!target) {
                return;
            }
            filterMatrixTable(target.getAttribute('data-target-table'), target.value);
        });

        // Prevent Enter key inside matrix search inputs from submitting the form
        app.addEventListener('keydown', function(event) {
            if (event.key !== 'Enter') {
                return;
            }
            const target = event.target.closest('[data-sywat-action="filter-roles-matrix"]');
            if (target) {
                event.preventDefault();
            }
        });

        // Click actions: Clear search & Toggle role column
        app.addEventListener('click', function(event) {
            const clearBtn = event.target.closest('[data-sywat-action="clear-roles-search"]');
            if (clearBtn) {
                const inputId = clearBtn.getAttribute('data-target-input');
                const tableId = clearBtn.getAttribute('data-target-table');
                const inputEl = inputId ? document.getElementById(inputId) : null;
                if (inputEl) {
                    inputEl.value = '';
                    inputEl.focus();
                }
                filterMatrixTable(tableId, '');
                return;
            }

            const toggleBtn = event.target.closest('[data-sywat-action="toggle-role-column"]');
            if (toggleBtn) {
                toggleRoleColumn(
                    toggleBtn.getAttribute('data-target-table'),
                    toggleBtn.getAttribute('data-role-slug')
                );
            }
        });

        // Change actions: WordPress Nav Menu "Restrict" row toggles
        app.addEventListener('change', function(event) {
            const restrictBox = event.target.closest('[data-sywat-action="toggle-wp-nav-restrict"]');
            if (restrictBox) {
                toggleWpNavRestrictRow(restrictBox);
            }
        });

        // Delegated form confirmation dialogs (stopPropagation prevents duplicate document-level confirm)
        app.addEventListener('submit', function(event) {
            const form = event.target.closest('form[data-sywat-confirm]');
            if (!form) {
                return;
            }
            const message = form.getAttribute('data-sywat-confirm');
            event.stopPropagation();
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    }

    window.SYWAT.roles = {
        init: init,
        filterMatrixTable: filterMatrixTable,
        toggleRoleColumn: toggleRoleColumn,
        toggleWpNavRestrictRow: toggleWpNavRestrictRow
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
