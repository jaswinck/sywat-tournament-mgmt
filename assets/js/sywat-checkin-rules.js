/**
 * SYWAT Archery - Check-In Desk Pricing, Balance & Style Rule Engine
 * Path: assets/js/sywat-checkin-rules.js
 * Description: Isolates Check-In Desk age-division and shooting-style configuration lookups, individual entry fee calculations, live unpaid balance display synchronization (#edit_balance_due and #checkin_unpaid_amount_disp), First-Time / Lapsed Shooter promo eligibility evaluation, and NFAA/TFAA division vs. shooting-style restriction/force rule enforcement under window.SYWAT.checkinRules.
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, zero bare window.* function exports, zero inline onclick/onchange attributes, zero document-level keydown listeners.
 * Version: 7.8.8
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    /**
     * Retrieve localized database age divisions.
     *
     * @return {Array<Object>} List of division configuration objects.
     */
    function getCheckinConfig() {
        return (window.SYWAT && window.SYWAT.checkinConfig && typeof window.SYWAT.checkinConfig === 'object')
            ? window.SYWAT.checkinConfig
            : {};
    }

    function getDivisions() {
        const cfg = getCheckinConfig();
        return Array.isArray(cfg.divisions) ? cfg.divisions : [];
    }

    /**
     * Retrieve localized active tournament pricing and promoter rules.
     *
     * @return {Object} Pricing bundle object.
     */
    function getPricing() {
        const cfg = getCheckinConfig();
        return (cfg.pricing && typeof cfg.pricing === 'object')
            ? cfg.pricing
            : {};
    }

    /**
     * Resolve currently selected Walk-In round / pricing profile slug.
     *
     * @return {string} Active pricing profile slug.
     */
    function getActiveWalkinRoundSlug() {
        const roundEl = document.getElementById('walkin_pricing_profile');
        if (roundEl && roundEl.value) {
            return String(roundEl.value).trim();
        }
        const pricing = getPricing();
        if (pricing.defaultProfile) {
            return String(pricing.defaultProfile).trim();
        }
        const keys = Object.keys(pricing.profiles || {});
        return keys.length > 0 ? keys[0] : 'indoor';
    }

    /**
     * Evaluate First-Time / Lapsed Shooter promo eligibility for Walk-In intake.
     *
     * @param {string} typedName Raw typed archer name.
     * @param {string} roundSlug Optional round/pricing profile slug.
     * @return {{eligible: boolean, label: string}|null} Promo descriptor when eligible, otherwise null.
     */
    function isWalkinPromoEligible(typedName, roundSlug) {
        const matcher   = window.SYWAT.checkinMatcher;
        const cleanName = (matcher && typeof matcher.cleanName === 'function')
            ? matcher.cleanName(typedName)
            : String(typedName || '').replace(/[\s\u00a0]+/g, ' ').trim().toLowerCase();

        if (!cleanName || cleanName.length < 2) {
            return null;
        }

        const courtesyCb = document.querySelector('#sywat_walkin_form input[name="walkin_is_courtesy"]');
        if (courtesyCb && courtesyCb.checked) {
            return null;
        }

        const pricing = getPricing();
        const rules   = pricing.promoRules || {};
        const slug    = String(roundSlug || getActiveWalkinRoundSlug()).trim();
        const rule    = rules[slug];

        if (!rule || !rule.active) {
            return null;
        }

        const qKeys = (matcher && typeof matcher.buildNameMatchKeys === 'function')
            ? matcher.buildNameMatchKeys(typedName)
            : { exact: cleanName };

        if (rule.ineligible && (
            Object.prototype.hasOwnProperty.call(rule.ineligible, cleanName) ||
            (qKeys.exact && Object.prototype.hasOwnProperty.call(rule.ineligible, qKeys.exact))
        )) {
            return null;
        }

        return {
            eligible: true,
            label: rule.label || 'Promo (Free)'
        };
    }

    /**
     * Lookup division config record by label, code, or alias.
     *
     * @param {string} divValue Raw division string.
     * @return {Object|null} Matching division config object or null.
     */
    function findDivisionConfig(divValue) {
        if (!divValue) return null;
        const needle = String(divValue).trim().toLowerCase();
        if (!needle) return null;

        const divisions = getDivisions();
        for (let i = 0; i < divisions.length; i++) {
            const d = divisions[i];
            if ((d.label || '').trim().toLowerCase() === needle || (d.code || '').trim().toLowerCase() === needle) {
                return d;
            }
            if (Array.isArray(d.aliases)) {
                for (let j = 0; j < d.aliases.length; j++) {
                    if (String(d.aliases[j] || '').trim().toLowerCase() === needle) {
                        return d;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Lookup shooting style config record via shared Shooting Styles engine.
     *
     * @param {string} styleValue Raw style string.
     * @return {Object|null} Matching style config object or null.
     */
    function findStyleConfig(styleValue) {
        if (!styleValue) return null;
        if (window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.findStyle === 'function') {
            return window.SYWAT.shootingStyles.findStyle(styleValue);
        }
        return null;
    }

    /**
     * Calculate exact individual entry fee for Check-In or Edit modals based on
     * active Round Format, Division, Distance, Style, and Paid Option.
     *
     * @param {string} prefix Modal prefix ('checkin' or 'edit').
     * @return {number} Resolved numeric fee amount.
     */
    function calculateModalFee(prefix) {
        const divisionEl = document.getElementById(prefix + '_division');
        const styleEl    = document.getElementById(prefix + '_style');
        const roundEl    = document.getElementById(prefix + '_pricing_profile');
        const payEl      = document.getElementById(prefix + '_pay_option');
        const tournEl    = document.getElementById('sywat_selected_tournament');

        if (!divisionEl) return 0;

        const payVal = payEl ? String(payEl.value || 'Individual').trim() : 'Individual';
        if (payVal === 'Promo (Free)') {
            return 0;
        }

        const divVal = String(divisionEl.value || '').trim();
        if (!divVal || divVal === 'No Show') {
            return 0;
        }

        const divCfg  = findDivisionConfig(divVal);
        const distVal = (divCfg && (divCfg.distance === 'Cub' || divCfg.distance === '20yd'))
            ? divCfg.distance
            : (divVal.toLowerCase().indexOf('cub') !== -1 ? 'Cub' : '20yd');

        const styleVal  = styleEl ? String(styleEl.value || '').trim() : '';
        const pricing   = getPricing();
        const roundSlug = (roundEl && roundEl.value)
            ? String(roundEl.value).trim()
            : (pricing.defaultProfile ? String(pricing.defaultProfile).trim() : 'indoor');
        const tournName = tournEl ? String(tournEl.value || '').trim() : '';

        if (window.SYWAT.pricing && typeof window.SYWAT.pricing.calculateIndividualFee === 'function') {
            return window.SYWAT.pricing.calculateIndividualFee({
                tournamentName: tournName,
                division: divVal,
                distance: distVal,
                style: styleVal,
                roundSlug: roundSlug,
                paidStatus: (payVal === 'Field Governor') ? 'Field Governor' : ''
            });
        }

        const profiles = pricing.profiles || {};
        const prof     = profiles[roundSlug] || profiles[pricing.defaultProfile || 'indoor'] || null;

        if (payVal === 'Field Governor') {
            return prof && typeof prof.field_governor_rate !== 'undefined'
                ? (parseFloat(prof.field_governor_rate) || 0)
                : 0;
        }

        const isYouth = (distVal === 'Cub')
            || Boolean(divCfg && divCfg.rate_tier === 'Youth')
            || /cub|youth|young adult/i.test(divVal);

        if (prof) {
            if (divCfg && divCfg.slug && prof.division_overrides && typeof prof.division_overrides[divCfg.slug] !== 'undefined' && prof.division_overrides[divCfg.slug] !== '') {
                const ovFee = parseFloat(prof.division_overrides[divCfg.slug]);
                if (!Number.isNaN(ovFee)) return ovFee;
            }
            if (styleVal && prof.pro_rate !== '' && prof.pro_rate !== null && typeof prof.pro_rate !== 'undefined') {
                if (styleVal.toLowerCase().indexOf('pro') !== -1 || divVal.toLowerCase().indexOf('pro') !== -1) {
                    const proFee = parseFloat(prof.pro_rate);
                    if (!Number.isNaN(proFee)) return proFee;
                }
            }
            const tierFee = isYouth ? parseFloat(prof.youth_rate) : parseFloat(prof.adult_rate);
            if (!Number.isNaN(tierFee)) return tierFee;
        }

        return isYouth ? 25 : 30;
    }

    /**
     * Synchronize #edit_balance_due or #checkin_unpaid_amount_disp live when Division,
     * Style, Round Format, or Paid Option changes on the Check-In Desk modals.
     *
     * @param {string} prefix Modal prefix ('edit' or 'checkin').
     */
    function syncBalanceDisplay(prefix) {
        if (prefix === 'edit') {
            const balanceEl = document.getElementById('edit_balance_due');
            if (!balanceEl) return;

            const payEl  = document.getElementById('edit_pay_option');
            const payVal = payEl ? String(payEl.value || 'Individual').trim() : 'Individual';

            if (payVal === 'Promo (Free)' || payVal === 'Field Governor') {
                balanceEl.value = '0.00';
                return;
            }

            if (balanceEl.dataset.manualOverride === '1') {
                return;
            }

            const origDue = parseFloat(balanceEl.dataset.origDue || '0');
            if (Number.isNaN(origDue) || origDue <= 0 || payVal === 'Family') {
                return;
            }

            balanceEl.value = calculateModalFee('edit').toFixed(2);
            return;
        }

        if (prefix === 'checkin') {
            const banner   = document.getElementById('sywat_unpaid_warning_banner');
            const amountEl = document.getElementById('checkin_unpaid_amount_disp');
            if (!banner || !amountEl) return;

            const payEl           = document.getElementById('checkin_pay_option');
            const payVal          = payEl ? String(payEl.value || 'Individual').trim() : 'Individual';
            const isFamilyBalance = banner.getAttribute('data-is-family-balance') === '1';

            if (payVal === 'Promo (Free)' || payVal === 'Field Governor') {
                amountEl.textContent = '0.00';
                return;
            }

            if (isFamilyBalance || payVal === 'Family') {
                const origFamilyDue = parseFloat(banner.getAttribute('data-orig-due') || '0');
                if (!Number.isNaN(origFamilyDue)) {
                    amountEl.textContent = origFamilyDue.toFixed(2);
                }
                return;
            }

            amountEl.textContent = calculateModalFee('checkin').toFixed(2);
        }
    }

    /**
     * Enforce Division vs. Shooting Style Restrictions (Database-Driven with Legacy Fallback).
     *
     * @param {string}  type            Modal prefix ('checkin', 'walkin', or 'edit').
     * @param {boolean} skipBalanceSync Whether to skip recalculating displayed unpaid balance.
     */
    function handleStyleRestrictions(type, skipBalanceSync) {
        const divisionEl = document.getElementById(type + '_division');
        const styleEl    = document.getElementById(type + '_style');
        if (!divisionEl || !styleEl) return;

        const currentDiv = divisionEl.value;

        if (!currentDiv || currentDiv === 'No Show') {
            for (let i = 0; i < styleEl.options.length; i++) {
                styleEl.options[i].disabled = false;
            }
            if (!skipBalanceSync && (type === 'edit' || type === 'checkin')) {
                syncBalanceDisplay(type);
            }
            return;
        }

        if (window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.applyStyleRules === 'function') {
            window.SYWAT.shootingStyles.applyStyleRules(styleEl, divisionEl, { trigger: 'division' });
            for (let i = 0; i < styleEl.options.length; i++) {
                if (styleEl.options[i].value === 'No Show') {
                    styleEl.options[i].disabled = false;
                }
            }
            if (!skipBalanceSync && (type === 'edit' || type === 'checkin')) {
                syncBalanceDisplay(type);
            }
            return;
        }

        const adultSeniorDivisions = [
            'Adult (18 - 49)',
            'Senior (50 - 59)',
            'Silver Senior (60 - 69)',
            'Master Senior (70+)'
        ];

        for (let i = 0; i < styleEl.options.length; i++) {
            const opt        = styleEl.options[i];
            const val        = opt.value;
            let isDisabled   = false;

            if (val.indexOf('Genesis') !== -1 && currentDiv !== 'Cub (8 - 11)') {
                isDisabled = true;
            }

            const isFSPro = val.indexOf('FS Pro') !== -1;
            const isFSL   = val.indexOf('FSL \u2013') !== -1;
            const isTRAD  = val.indexOf('TRAD') !== -1 || val.toLowerCase().indexOf('traditional') !== -1;

            if ((isFSPro || isFSL || isTRAD) && adultSeniorDivisions.indexOf(currentDiv) === -1) {
                isDisabled = true;
            }

            const isLB = val.indexOf('LB') !== -1 || val.toLowerCase().indexOf('longbow') !== -1;
            if (isLB && currentDiv !== 'Adult (18 - 49)') {
                isDisabled = true;
            }

            if (val === 'No Show') {
                isDisabled = false;
            }

            opt.disabled = isDisabled;
            if (isDisabled && styleEl.value === val) {
                styleEl.value = 'FS \u2013 Freestyle';
            }
        }

        if (!skipBalanceSync && (type === 'edit' || type === 'checkin')) {
            syncBalanceDisplay(type);
        }
    }

    /**
     * Style change event handler applying force-division rules and re-evaluating allowed styles.
     *
     * @param {string} type Modal prefix ('checkin', 'walkin', or 'edit').
     */
    function handleStyleChange(type) {
        const divisionEl = document.getElementById(type + '_division');
        const styleEl    = document.getElementById(type + '_style');
        if (!divisionEl || !styleEl) return;

        const val = styleEl.value || '';
        if (!val || val === 'No Show') return;

        const prevDiv = divisionEl.value;

        if (window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.applyStyleRules === 'function') {
            window.SYWAT.shootingStyles.applyStyleRules(styleEl, divisionEl, { trigger: 'style' });
        } else {
            if (val.indexOf('Genesis') !== -1) {
                divisionEl.value = 'Cub (8 - 11)';
            } else if (val.indexOf('LB') !== -1 || val.toLowerCase().indexOf('longbow') !== -1) {
                divisionEl.value = 'Adult (18 - 49)';
            }
        }

        if (divisionEl.value !== prevDiv) {
            handleStyleRestrictions(type, false);
        } else if (type === 'edit' || type === 'checkin') {
            syncBalanceDisplay(type);
        }
    }

    // Expose namespaced Check-In Rules & Pricing API (Zero bare window.* function globals)
    window.SYWAT.checkinRules = {
        getDivisions: getDivisions,
        getPricing: getPricing,
        getActiveWalkinRoundSlug: getActiveWalkinRoundSlug,
        isWalkinPromoEligible: isWalkinPromoEligible,
        findDivisionConfig: findDivisionConfig,
        findStyleConfig: findStyleConfig,
        calculateModalFee: calculateModalFee,
        syncBalanceDisplay: syncBalanceDisplay,
        handleStyleRestrictions: handleStyleRestrictions,
        handleStyleChange: handleStyleChange
    };

})();
