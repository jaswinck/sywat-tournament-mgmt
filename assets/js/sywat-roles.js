/**
 * SYWAT Archery - Roles & Permissions Manager Client Controller
 * Path: assets/js/sywat-roles.js
 * Description: Manages single-role picker navigation, section Select All / Clear All toggles, WordPress Navigation Menu restriction row toggles, and delegated form confirmation prompts (with stopPropagation to prevent duplicate global prompts) for [sywat_manage_roles].
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, class-based visibility (.sywat-hidden), delegated event listeners, namespaced under window.SYWAT.roles.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    /**
     * Navigate to the selected role inside the Pick-a-Role editor.
     *
     * @param {HTMLSelectElement} selectEl The role picker select element.
     * @param {HTMLElement}       appEl    The root #sywat_roles_manager_app container.
     * @return {void}
     */
    function switchSelectedRole(selectEl, appEl) {
        if (!selectEl || !appEl) {
            return;
        }
        const roleSlug = (selectEl.value || '').trim();
        const baseUrl = appEl.getAttribute('data-permissions-base-url') || window.location.href;
        if (!roleSlug) {
            return;
        }

        try {
            const url = new URL(baseUrl, window.location.origin);
            url.searchParams.set('roles_tab', 'permissions');
            url.searchParams.set('edit_role', roleSlug);
            window.location.href = url.toString();
        } catch (err) {
            const sep = baseUrl.indexOf('?') === -1 ? '?' : '&';
            window.location.href = baseUrl + sep + 'edit_role=' + encodeURIComponent(roleSlug);
        }
    }

    /**
     * Check or uncheck all enabled checkboxes within a given section container.
     *
     * @param {string}  scopeId     DOM ID of the target section container.
     * @param {boolean} targetState True to check all, false to clear all.
     * @return {void}
     */
    function setScopeCheckboxes(scopeId, targetState) {
        if (!scopeId) {
            return;
        }
        const scope = document.getElementById(scopeId);
        if (!scope) {
            return;
        }

        const checkboxes = scope.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(function(cb) {
            if (!cb.disabled) {
                cb.checked = !!targetState;
            }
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

        // Click actions: Single-role section Select All / Clear All
        app.addEventListener('click', function(event) {
            const checkAllBtn = event.target.closest('[data-sywat-action="single-role-check-all"]');
            if (checkAllBtn) {
                setScopeCheckboxes(checkAllBtn.getAttribute('data-target-scope'), true);
                return;
            }

            const uncheckAllBtn = event.target.closest('[data-sywat-action="single-role-uncheck-all"]');
            if (uncheckAllBtn) {
                setScopeCheckboxes(uncheckAllBtn.getAttribute('data-target-scope'), false);
            }
        });

        // Change actions: Role picker dropdown & WordPress Nav Menu "Restrict" toggles
        app.addEventListener('change', function(event) {
            const rolePicker = event.target.closest('[data-sywat-action="switch-selected-role"]');
            if (rolePicker) {
                switchSelectedRole(rolePicker, app);
                return;
            }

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
        switchSelectedRole: switchSelectedRole,
        setScopeCheckboxes: setScopeCheckboxes,
        toggleWpNavRestrictRow: toggleWpNavRestrictRow
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
