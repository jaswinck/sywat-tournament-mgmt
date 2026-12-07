/**
 * SYWAT Archery - Check-In Desk Shooter Matching, Autocomplete & Validation Engine
 * Path: assets/js/sywat-checkin-matcher.js
 * Description: Isolates bidirectional ("First Last" and "Last, First") archer name normalization, 18-month rolling-window date validation, unified Member Directory + TFAA historical shooter indexing, ranked exact/First+Last/fuzzy matching, database-driven <select> option matching, live autocomplete dropdown rendering, and TFAA status badge/pill generation under window.SYWAT.checkinMatcher.
 * Compliance: Vanilla JS only (zero jQuery), zero element.style.* mutations, zero bare window.* function exports, zero inline onclick/onchange attributes, delegated data-sywat-action triggers, zero document-level keydown listeners.
 * Version: 7.7.0
 */

(function() {
    'use strict';

    window.SYWAT = window.SYWAT || {};

    let cachedUnifiedShooters = null;

    /**
     * Escape special HTML characters for safe interpolation inside badges and dropdowns.
     *
     * @param {string} str Raw input string.
     * @return {string} Escaped string.
     */
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /**
     * Collapse whitespace/NBSP and lowercase a name string for case-insensitive comparisons.
     *
     * @param {string} str Raw name string.
     * @return {string} Cleaned lowercase name string.
     */
    function cleanName(str) {
        if (!str) return '';
        return String(str).replace(/[\s\u00a0]+/g, ' ').trim().toLowerCase();
    }

    /**
     * Resolve division config via window.SYWAT.checkinRules (when loaded) or window.sywatDeskDivisions fallback.
     *
     * @param {string} divValue Raw division string.
     * @return {Object|null} Matching division config object or null.
     */
    function resolveDivisionConfig(divValue) {
        if (!divValue) return null;
        if (window.SYWAT.checkinRules && typeof window.SYWAT.checkinRules.findDivisionConfig === 'function') {
            return window.SYWAT.checkinRules.findDivisionConfig(divValue);
        }

        const needle = String(divValue).trim().toLowerCase();
        if (!needle) return null;

        const divisions = Array.isArray(window.sywatDeskDivisions) ? window.sywatDeskDivisions : [];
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
     * Resolve shooting style config via window.SYWAT.checkinRules or window.SYWAT.shootingStyles.
     *
     * @param {string} styleValue Raw style string.
     * @return {Object|null} Matching style config object or null.
     */
    function resolveStyleConfig(styleValue) {
        if (!styleValue) return null;
        if (window.SYWAT.checkinRules && typeof window.SYWAT.checkinRules.findStyleConfig === 'function') {
            return window.SYWAT.checkinRules.findStyleConfig(styleValue);
        }
        if (window.SYWAT.shootingStyles && typeof window.SYWAT.shootingStyles.findStyle === 'function') {
            return window.SYWAT.shootingStyles.findStyle(styleValue);
        }
        return null;
    }

    /**
     * Delegate style restriction enforcement to window.SYWAT.checkinRules (or window.SYWAT.checkin fallback).
     *
     * @param {string}  prefix          Modal prefix ('checkin', 'walkin', 'edit').
     * @param {boolean} skipBalanceSync Whether to skip live balance recalculation.
     */
    function invokeStyleRestrictions(prefix, skipBalanceSync) {
        if (window.SYWAT.checkinRules && typeof window.SYWAT.checkinRules.handleStyleRestrictions === 'function') {
            window.SYWAT.checkinRules.handleStyleRestrictions(prefix, skipBalanceSync);
        } else if (window.SYWAT.checkin && typeof window.SYWAT.checkin.handleStyleRestrictions === 'function') {
            window.SYWAT.checkin.handleStyleRestrictions(prefix, skipBalanceSync);
        }
    }

    /**
     * Query walk-in promo eligibility via window.SYWAT.checkinRules (or window.SYWAT.checkin fallback).
     *
     * @param {string} typedName Raw typed archer name.
     * @return {Object|null} Promo eligibility descriptor or null.
     */
    function resolveWalkinPromoInfo(typedName) {
        if (window.SYWAT.checkinRules && typeof window.SYWAT.checkinRules.isWalkinPromoEligible === 'function') {
            const slug = (typeof window.SYWAT.checkinRules.getActiveWalkinRoundSlug === 'function')
                ? window.SYWAT.checkinRules.getActiveWalkinRoundSlug()
                : '';
            return window.SYWAT.checkinRules.isWalkinPromoEligible(typedName, slug);
        }
        if (window.SYWAT.checkin && typeof window.SYWAT.checkin.isWalkinPromoEligible === 'function') {
            return window.SYWAT.checkin.isWalkinPromoEligible(typedName);
        }
        return null;
    }

    /**
     * Build normalized exact, First+Last, and individual token keys for smart archer name matching.
     * Supports BOTH "First [Middle] Last [Suffix]" and "Last [Suffix], First [Middle]" inputs,
     * folds middle initials/names (e.g., "Mark E. Tanner" -> "mark___tanner"), and preserves
     * generational suffixes (Jr, Sr, II, III, IV, V) so parent and child records never collide.
     *
     * @param {string} rawName Raw archer name string.
     * @return {{exact: string, fl: string, first: string, last: string, suffix: string, tokenCount: number, lastTokenLen: number}}
     */
    function buildNameMatchKeys(rawName) {
        if (!rawName) {
            return { exact: '', fl: '', first: '', last: '', suffix: '', tokenCount: 0, lastTokenLen: 0 };
        }

        const suffixes = ['jr', 'sr', 'ii', 'iii', 'iv', 'v', '2nd', '3rd', '4th'];
        let working    = String(rawName).replace(/\[.*?\]|\(.*?\)/g, '');

        // Bidirectional comma support: convert "Last [Suffix], First [Middle]" -> "First [Middle] Last [Suffix]"
        if (working.indexOf(',') !== -1) {
            const commaIdx  = working.indexOf(',');
            const leftPart  = working.substring(0, commaIdx).replace(/[."\u00a0]/g, ' ').trim();
            const rightPart = working.substring(commaIdx + 1).replace(/[."\u00a0]/g, ' ').trim();

            if (leftPart && rightPart) {
                const rightNorm = rightPart.replace(/\s+/g, ' ').toLowerCase();
                if (suffixes.indexOf(rightNorm) !== -1) {
                    working = leftPart + ' ' + rightPart;
                } else {
                    working = rightPart + ' ' + leftPart;
                }
            }
        }

        const cleaned = working
            .replace(/[.,"\u00a0]/g, ' ')
            .replace(/[^a-zA-Z0-9\s'-]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();

        if (!cleaned) {
            return { exact: '', fl: '', first: '', last: '', suffix: '', tokenCount: 0, lastTokenLen: 0 };
        }

        const tokens = cleaned.split(' ');
        let suffix   = '';

        if (tokens.length > 2 && suffixes.indexOf(tokens[tokens.length - 1]) !== -1) {
            suffix = tokens.pop();
        }

        const coreExact = tokens.join(' ');
        const exactKey  = suffix ? (coreExact + ' ' + suffix) : coreExact;
        const firstTok  = tokens.length > 0 ? tokens[0] : '';
        const lastTok   = tokens.length > 1 ? tokens[tokens.length - 1] : firstTok;
        let flKey       = (tokens.length >= 2) ? (firstTok + '___' + lastTok) : coreExact;

        if (suffix && flKey) {
            flKey += '___' + suffix;
        }

        return {
            exact: exactKey,
            fl: flKey,
            first: firstTok,
            last: lastTok,
            suffix: suffix,
            tokenCount: tokens.length,
            lastTokenLen: lastTok.length
        };
    }

    /**
     * Evaluate whether a historical shooter record falls within the 18-month rolling window
     * when timestamp metadata is present, retaining undated summary rows pre-filtered by PHP.
     *
     * @param {Object} item Historical shooter record.
     * @return {boolean} True when within 18 months or undated.
     */
    function isWithin18Months(item) {
        if (!item || typeof item !== 'object') return false;

        const rawDate   = item.last_shot || item.created_at || item.updated_at || item.saved_at || item.date || '';
        const cleanDate = String(rawDate || '').trim();

        if (!cleanDate || cleanDate.indexOf('0000-00-00') === 0) {
            return true;
        }

        const isoReady = cleanDate.indexOf(' ') !== -1 && cleanDate.indexOf('T') === -1
            ? cleanDate.replace(' ', 'T')
            : cleanDate;
        const parsedMs = Date.parse(isoReady);

        if (Number.isNaN(parsedMs)) {
            return true;
        }

        const cutoff = new Date();
        cutoff.setMonth(cutoff.getMonth() - 18);
        return parsedMs >= cutoff.getTime();
    }

    /**
     * Reset the cached unified shooter index when datasets are refreshed dynamically.
     */
    function invalidateCache() {
        cachedUnifiedShooters = null;
    }

    /**
     * Build and cache a unified shooter array combining Member Database records
     * (window.sywatDeskMembers) and 18-month TFAA historical standings (window.sywatDeskTfaaShooters).
     *
     * @return {Array<Object>} Unified shooter profile list.
     */
    function getUnifiedShooterIndex() {
        if (Array.isArray(cachedUnifiedShooters)) {
            return cachedUnifiedShooters;
        }

        const tfaaRaw = [];
        if (Array.isArray(window.sywatDeskTfaaShooters)) {
            tfaaRaw.push.apply(tfaaRaw, window.sywatDeskTfaaShooters);
        }
        if (Array.isArray(window.sywatTfaaShooters)) {
            tfaaRaw.push.apply(tfaaRaw, window.sywatTfaaShooters);
        }
        if (window.sywatRegData && Array.isArray(window.sywatRegData.tfaaShooters)) {
            tfaaRaw.push.apply(tfaaRaw, window.sywatRegData.tfaaShooters);
        }
        if (window.sywatDeskData && Array.isArray(window.sywatDeskData.tfaaShooters)) {
            tfaaRaw.push.apply(tfaaRaw, window.sywatDeskData.tfaaShooters);
        }

        const memberRaw   = Array.isArray(window.sywatDeskMembers) ? window.sywatDeskMembers : [];
        const tfaaByExact = Object.create(null);
        const tfaaByFl    = Object.create(null);

        for (let i = 0; i < tfaaRaw.length; i++) {
            const t = tfaaRaw[i];
            if (!t || !isWithin18Months(t)) continue;

            const tName = (t.full_name || t.name || '').trim();
            if (!tName) continue;

            const tKeys = buildNameMatchKeys(tName);
            if (tKeys.exact) {
                if (!tfaaByExact[tKeys.exact]) tfaaByExact[tKeys.exact] = [];
                tfaaByExact[tKeys.exact].push(t);
            }
            if (tKeys.fl) {
                if (!tfaaByFl[tKeys.fl]) tfaaByFl[tKeys.fl] = [];
                tfaaByFl[tKeys.fl].push(t);
            }
        }

        const unified = [];
        const seen    = new Set();

        // 1. Add Member Directory profiles first (authoritative official names, enriched with 18-month TFAA history)
        for (let i = 0; i < memberRaw.length; i++) {
            const m = memberRaw[i];
            if (!m) continue;

            const mName = (m.full_name || m.name || '').trim();
            if (!mName) continue;

            const mKeys    = buildNameMatchKeys(mName);
            const tfaaHits = (mKeys.exact && tfaaByExact[mKeys.exact])
                ? tfaaByExact[mKeys.exact]
                : ((mKeys.fl && tfaaByFl[mKeys.fl]) ? tfaaByFl[mKeys.fl] : []);

            if (tfaaHits.length > 0) {
                for (let j = 0; j < tfaaHits.length; j++) {
                    const th     = tfaaHits[j];
                    const divStr = (th.division || m.division || '').trim();
                    const genStr = (th.gender || m.gender || '').trim();
                    const styStr = (th.style || m.style || '').trim();

                    if (styStr.toLowerCase() === 'no show' || divStr.toLowerCase() === 'no show') {
                        continue;
                    }

                    const dedup = (mKeys.exact + '___' + divStr + '___' + styStr + '___' + genStr).toLowerCase();
                    if (!seen.has(dedup)) {
                        seen.add(dedup);
                        unified.push({
                            name: mName,
                            full_name: mName,
                            division: divStr,
                            gender: genStr,
                            style: styStr,
                            phone: m.phone || th.phone || '',
                            source: 'member_db',
                            keys: mKeys
                        });
                    }
                }
            } else {
                const divStr = (m.division || '').trim();
                const genStr = (m.gender || '').trim();
                const dedup  = (mKeys.exact + '___' + divStr + '______' + genStr).toLowerCase();

                if (!seen.has(dedup)) {
                    seen.add(dedup);
                    unified.push({
                        name: mName,
                        full_name: mName,
                        division: divStr,
                        gender: genStr,
                        style: '',
                        phone: m.phone || '',
                        source: 'member_db',
                        keys: mKeys
                    });
                }
            }
        }

        // 2. Add remaining 18-month TFAA historical shooter profiles
        for (let i = 0; i < tfaaRaw.length; i++) {
            const s = tfaaRaw[i];
            if (!s || !isWithin18Months(s)) continue;

            const sName  = (s.full_name || s.name || '').trim();
            const divStr = (s.division || '').trim();
            const styStr = (s.style || '').trim();
            const genStr = (s.gender || '').trim();

            if (!sName || !styStr || styStr.toLowerCase() === 'no show' || !divStr || divStr.toLowerCase() === 'no show') {
                continue;
            }

            const sKeys = buildNameMatchKeys(sName);
            const dedup = (sKeys.exact + '___' + divStr + '___' + styStr + '___' + genStr).toLowerCase();

            if (!seen.has(dedup)) {
                seen.add(dedup);
                unified.push({
                    name: sName,
                    full_name: sName,
                    division: divStr,
                    gender: genStr,
                    style: styStr,
                    phone: s.phone || s.phone_number || '',
                    source: 'tfaa_history',
                    keys: sKeys
                });
            }
        }

        cachedUnifiedShooters = unified;
        return unified;
    }

    /**
     * Query BOTH the Member Database and 18-Month TFAA History for ranked shooter matches.
     *
     * @param {string}  typedName    Raw typed archer name.
     * @param {boolean} allowPartial Whether to include substring partial matches (used for autocomplete).
     * @return {Array<Object>} Sorted candidate match list.
     */
    function getAllMatches(typedName, allowPartial) {
        if (!typedName) return [];
        const clean = cleanName(typedName);
        if (!clean || clean.length < 2) return [];

        const qKeys        = buildNameMatchKeys(typedName);
        const unifiedIndex = getUnifiedShooterIndex();
        const matches      = [];

        for (let i = 0; i < unifiedIndex.length; i++) {
            const s     = unifiedIndex[i];
            const sName = cleanName(s.name);
            const sKeys = s.keys || buildNameMatchKeys(s.name);

            const isExactMatch = Boolean(qKeys.exact && sKeys.exact === qKeys.exact);
            const isFlMatch    = Boolean(qKeys.tokenCount >= 2 && qKeys.lastTokenLen >= 2 && qKeys.fl && sKeys.fl === qKeys.fl);
            const isPartial    = Boolean(allowPartial && (sName.includes(clean) || clean.includes(sName) || (qKeys.exact && sKeys.exact.includes(qKeys.exact))));

            let isFuzzyMatch = false;
            if (!isExactMatch && !isFlMatch && qKeys.tokenCount >= 2 && sKeys.tokenCount >= 2) {
                if (qKeys.last === sKeys.last && qKeys.suffix === sKeys.suffix) {
                    const qFirst = qKeys.first;
                    const sFirst = sKeys.first;
                    if (qFirst.length >= 3 && sFirst.length >= 3) {
                        if (qFirst.startsWith(sFirst) || sFirst.startsWith(qFirst)) {
                            isFuzzyMatch = true;
                        }
                    }
                }
            }

            if (isExactMatch || isFlMatch || isFuzzyMatch || isPartial) {
                matches.push({
                    name: s.name,
                    full_name: s.name,
                    division: s.division || '',
                    gender: s.gender || '',
                    style: s.style || '',
                    phone: s.phone || '',
                    source: s.source || 'tfaa_history',
                    matchRank: isExactMatch ? 4 : (isFlMatch ? 3 : (isFuzzyMatch ? 2 : 1))
                });
            }
        }

        matches.sort(function(a, b) {
            if (a.matchRank !== b.matchRank) return b.matchRank - a.matchRank;

            const aMember = (a.source === 'member_db') ? 1 : 0;
            const bMember = (b.source === 'member_db') ? 1 : 0;
            if (aMember !== bMember) return bMember - aMember;

            const aCfg = resolveStyleConfig(a.style);
            const bCfg = resolveStyleConfig(b.style);
            const aPro = (aCfg ? Boolean(aCfg.is_pro) : Boolean(a.style && a.style.indexOf('FS Pro') !== -1)) ? 1 : 0;
            const bPro = (bCfg ? Boolean(bCfg.is_pro) : Boolean(b.style && b.style.indexOf('FS Pro') !== -1)) ? 1 : 0;
            return bPro - aPro;
        });

        return matches;
    }

    /**
     * Find strict (non-partial) matches for an archer name.
     *
     * @param {string} typedName Raw typed archer name.
     * @return {Array<Object>|null} Array of matches or null when unmatched.
     */
    function findMatch(typedName) {
        const matches = getAllMatches(typedName, false);
        return matches.length > 0 ? matches : null;
    }

    /**
     * Lookup fallback shop registration history from window.sywatHistory.
     *
     * @param {string} typedName Raw typed archer name.
     * @return {Object|null} Shop history record or null.
     */
    function findShopHistoryMatch(typedName) {
        if (!typedName || !window.sywatHistory || !window.sywatHistory.exact) return null;
        const clean = cleanName(typedName);
        if (!clean) return null;

        if (window.sywatHistory.exact[clean]) {
            return window.sywatHistory.exact[clean];
        }

        const qKeys = buildNameMatchKeys(typedName);
        if (qKeys.exact && window.sywatHistory.exact[qKeys.exact]) {
            return window.sywatHistory.exact[qKeys.exact];
        }
        if (qKeys.tokenCount >= 2 && qKeys.fl && window.sywatHistory.fl && window.sywatHistory.fl[qKeys.fl]) {
            return window.sywatHistory.fl[qKeys.fl];
        }
        return null;
    }

    /**
     * Smart <select> option matcher translating database style codes/aliases, division aliases,
     * and gender letters to active dropdown option values.
     *
     * @param {string}            value    Raw division, style, or gender value.
     * @param {HTMLSelectElement} selectEl Target <select> element.
     */
    function matchSelect(value, selectEl) {
        if (typeof value !== 'string' || !selectEl || !selectEl.options) return;
        const clean = value.trim().toLowerCase();
        if (!clean) return;

        // 1. Database-Driven Shooting Style Match
        const styleCfg = resolveStyleConfig(value);
        if (styleCfg && styleCfg.label) {
            const targetLabel = styleCfg.label.trim().toLowerCase();
            for (let i = 0; i < selectEl.options.length; i++) {
                const opt = selectEl.options[i];
                if (opt.value && opt.value.trim().toLowerCase() === targetLabel) {
                    selectEl.value = opt.value;
                    return;
                }
            }
        }

        // 2. Database-Driven Age Division Match
        const divCfg = resolveDivisionConfig(value);
        if (divCfg && divCfg.label) {
            const targetDiv = divCfg.label.trim().toLowerCase();
            for (let i = 0; i < selectEl.options.length; i++) {
                const opt = selectEl.options[i];
                if (opt.value && opt.value.trim().toLowerCase() === targetDiv) {
                    selectEl.value = opt.value;
                    return;
                }
            }
        }

        // 3. Legacy Fallback Style Map
        const legacyStyleMap = {
            'fs': 'fs \u2013 freestyle',
            'freestyle': 'fs \u2013 freestyle',
            'fs pro': 'fs pro \u2013 freestyle pro',
            'freestyle pro': 'fs pro \u2013 freestyle pro',
            'fsl': 'fsl \u2013 freestyle limited',
            'freestyle limited': 'fsl \u2013 freestyle limited',
            'fsl-r': 'fsl-r \u2013 freestyle limited recurve',
            'fslr': 'fsl-r \u2013 freestyle limited recurve',
            'olympic recurve': 'fsl-r \u2013 freestyle limited recurve',
            'bhfs': 'bhfs \u2013 bowhunter freestyle',
            'bowhunter freestyle': 'bhfs \u2013 bowhunter freestyle',
            'mbh': 'mbh \u2013 modern bowhunter',
            'modern bowhunter': 'mbh \u2013 modern bowhunter',
            'bb': 'bbr \u2013 barebow recurve',
            'barebow': 'bbr \u2013 barebow recurve',
            'bbc': 'bbc \u2013 barebow compound',
            'barebow compound': 'bbc \u2013 barebow compound',
            'bbr': 'bbr \u2013 barebow recurve',
            'barebow recurve': 'bbr \u2013 barebow recurve',
            'trad': 'trad \u2013 traditional',
            'traditional': 'trad \u2013 traditional',
            'lb': 'lb \u2013 longbow',
            'longbow': 'lb \u2013 longbow',
            'genesis': 'genesis'
        };

        const cleanBase    = clean.split(/\s+[\u2013\u2014-]\s+/)[0].trim();
        const mappedTarget = legacyStyleMap[clean] || legacyStyleMap[cleanBase] || '';
        const mappedPrefix = mappedTarget ? mappedTarget.split(/\s+[\u2013\u2014-]\s+/)[0].trim() : '';

        for (let i = 0; i < selectEl.options.length; i++) {
            const opt = selectEl.options[i];
            if (!opt.value) continue;
            const optLower  = opt.value.trim().toLowerCase();
            const optPrefix = optLower.split(/\s+[\u2013\u2014-]\s+/)[0].trim();

            if (optLower === clean || (mappedPrefix && optPrefix === mappedPrefix)) {
                selectEl.value = opt.value;
                return;
            }
        }

        // 4. Gender resolution ("M" / "Male", "F" / "Female")
        if (clean === 'm' || clean === 'male' || clean === 'f' || clean === 'female') {
            const genderPrefix = (clean.charAt(0) === 'f') ? 'female' : 'male';
            for (let i = 0; i < selectEl.options.length; i++) {
                const opt = selectEl.options[i];
                if (opt.value && opt.value.toLowerCase().startsWith(genderPrefix)) {
                    selectEl.value = opt.value;
                    return;
                }
            }
        }

        // 5. Fallback alphanumeric prefix match (strict prefix equality before substring fallback)
        const cleanSanitized = cleanBase.replace(/[^a-z0-9]/gi, '');
        for (let i = 0; i < selectEl.options.length; i++) {
            const opt = selectEl.options[i];
            if (!opt.value) continue;
            const optLower     = opt.value.trim().toLowerCase();
            const optSanitized = optLower.split(/\s+[\u2013\u2014-]\s+/)[0].replace(/[^a-z0-9]/gi, '');

            if (cleanSanitized && optSanitized && cleanSanitized === optSanitized) {
                selectEl.value = opt.value;
                return;
            }
        }
    }

    /**
     * Remove any open autocomplete dropdowns on the Check-In Desk.
     */
    function closeAllAutocompletes() {
        document.querySelectorAll('.sywat-desk-tfaa-dropdown').forEach(function(el) {
            el.remove();
        });
    }

    /**
     * Render live autocomplete dropdown suggestions beneath an archer name input.
     *
     * @param {HTMLInputElement} input Active text input element.
     */
    function handleAutocomplete(input) {
        if (!input) return;
        const query = cleanName(input.value);
        closeAllAutocompletes();

        if (query.length < 2) return;

        const matches = getAllMatches(input.value, true).slice(0, 8);
        if (matches.length === 0) return;

        const parent = input.parentElement;
        if (parent && getComputedStyle(parent).position === 'static') {
            parent.classList.add('sywat-field-relative');
        }

        const dropdown = document.createElement('div');
        dropdown.className = 'sywat-desk-tfaa-dropdown';

        matches.forEach(function(m) {
            const item = document.createElement('div');
            item.className = 'sywat-desk-tfaa-item';

            let badgeText = m.division || '';
            if (m.style) {
                const styleCfg = resolveStyleConfig(m.style);
                const shortSty = (styleCfg && styleCfg.code) ? styleCfg.code : m.style.split(/\s+[\u2013\u2014-]\s+/)[0];
                badgeText += badgeText ? ' (' + shortSty + ')' : shortSty;
            } else if (m.source === 'member_db') {
                badgeText += badgeText ? ' (Member)' : 'Member';
            }

            item.innerHTML = '<strong>' + escapeHtml(m.name) + '</strong> <span class="sywat-tfaa-item-badge">' + escapeHtml(badgeText) + '</span>';

            item.addEventListener('mousedown', function(e) {
                e.preventDefault();
                const isPrimaryContact = (input.id === 'walkin_group_name' || input.name === 'walkin_group_name');
                const prevVal          = input.getAttribute('data-prev-val') || input.value;

                input.value = m.name;
                input.setAttribute('data-prev-val', m.name);
                delete input.dataset.normalizedFrom;
                closeAllAutocompletes();

                const form = input.closest('form');
                let prefix = 'walkin';
                if (input.id === 'checkin_archer_name' || input.name === 'checkin_name') {
                    prefix = 'checkin';
                } else if (input.id === 'edit_archer_name' || input.name === 'edit_name') {
                    prefix = 'edit';
                }

                if (isPrimaryContact) {
                    const phoneEl      = form ? form.querySelector('#walkin_group_phone, input[name="walkin_group_phone"]') : null;
                    const archerNameEl = form ? form.querySelector('#walkin_name_input, input[name="walkin_name"]') : null;

                    if (phoneEl && (m.phone || m.phone_number)) {
                        phoneEl.value = m.phone || m.phone_number;
                    } else if (phoneEl) {
                        const shopMatch = findShopHistoryMatch(m.name);
                        if (shopMatch && shopMatch.phone) {
                            phoneEl.value = shopMatch.phone;
                        }
                    }

                    if (archerNameEl && (!archerNameEl.value || archerNameEl.value === prevVal || archerNameEl.value === input.value)) {
                        archerNameEl.value = m.name;
                    }

                    const divEl   = form ? form.querySelector('select[name="walkin_division"]') : null;
                    const genEl   = form ? form.querySelector('select[name="walkin_gender"]') : null;
                    const styleEl = form ? form.querySelector('select[name="walkin_style"]') : null;

                    if (divEl && m.division) matchSelect(m.division, divEl);
                    if (genEl && m.gender) matchSelect(m.gender, genEl);
                    invokeStyleRestrictions('walkin', false);
                    if (styleEl && m.style) matchSelect(m.style, styleEl);

                    invokeStyleRestrictions('walkin', false);
                    evaluateStatus('walkin');
                } else {
                    if (form) {
                        const divEl   = form.querySelector('select[name="walkin_division"], select[name="checkin_division"], select[name="edit_division"]');
                        const genEl   = form.querySelector('select[name="walkin_gender"], select[name="checkin_gender"], select[name="edit_gender"]');
                        const styleEl = form.querySelector('select[name="walkin_style"], select[name="checkin_style"], select[name="edit_style"]');

                        if (divEl && m.division) matchSelect(m.division, divEl);
                        if (genEl && m.gender) matchSelect(m.gender, genEl);
                        invokeStyleRestrictions(prefix, false);
                        if (styleEl && m.style) matchSelect(m.style, styleEl);
                    }

                    invokeStyleRestrictions(prefix, false);
                    evaluateStatus(prefix);
                }
            });

            dropdown.appendChild(item);
        });

        if (parent) {
            parent.appendChild(dropdown);
        }
    }

    /**
     * Load a specific shooter profile pill's division, gender, style, and official name into modal fields.
     *
     * @param {string} prefix       Modal prefix ('checkin' or 'walkin').
     * @param {string} divVal       Division label.
     * @param {string} genVal       Gender label.
     * @param {string} styleVal     Shooting style label.
     * @param {string} officialName Canonical archer name.
     */
    function loadCategory(prefix, divVal, genVal, styleVal, officialName) {
        const nameInput = (prefix === 'walkin')
            ? document.getElementById('walkin_name_input')
            : document.getElementById('checkin_archer_name');

        if (nameInput && officialName) {
            nameInput.value = officialName;
            delete nameInput.dataset.normalizedFrom;
        }

        const divEl   = document.getElementById(prefix + '_division');
        const genEl   = document.getElementById(prefix + '_gender');
        const styleEl = document.getElementById(prefix + '_style');

        if (divEl && divVal) matchSelect(divVal, divEl);
        if (genEl && genVal) matchSelect(genVal, genEl);
        invokeStyleRestrictions(prefix, false);
        if (styleEl && styleVal) matchSelect(styleVal, styleEl);

        invokeStyleRestrictions(prefix, false);
        evaluateStatus(prefix);
    }

    /**
     * Apply the official Member Directory name to the active modal input and re-sync fields.
     *
     * @param {string} prefix       Modal prefix ('checkin' or 'walkin').
     * @param {string} officialName Canonical member name.
     */
    function updateNameToOfficial(prefix, officialName) {
        const nameInput = (prefix === 'walkin')
            ? document.getElementById('walkin_name_input')
            : document.getElementById('checkin_archer_name');

        if (nameInput && officialName) {
            nameInput.value = officialName;
            autoFillOnNameChange(prefix, false, false);
        }
    }

    /**
     * Evaluate TFAA / Member Directory validation status and render verification badges
     * and delegated profile-load pills inside #<prefix>_tfaa_badge and #<prefix>_tfaa_pills.
     *
     * @param {string} prefix Modal prefix ('checkin' or 'walkin').
     */
    function evaluateStatus(prefix) {
        const nameInput = (prefix === 'walkin')
            ? document.getElementById('walkin_name_input')
            : document.getElementById('checkin_archer_name');
        const badgeEl = document.getElementById(prefix + '_tfaa_badge');
        const pillsEl = document.getElementById(prefix + '_tfaa_pills');

        if (!nameInput || !badgeEl || !pillsEl) return;

        const typedName   = nameInput.value.trim();
        const cleanTyped  = cleanName(typedName);
        const tfaaMatches = findMatch(typedName);

        const promoInfo       = (prefix === 'walkin' && cleanTyped.length >= 2) ? resolveWalkinPromoInfo(typedName) : null;
        const promoBannerHtml = promoInfo
            ? '<div class="sywat-badge-verified sywat-modal-row-spacing"><strong>First-Time / Lapsed Promo Eligible ($0.00)</strong> &mdash; ' + escapeHtml(promoInfo.label) + '</div>'
            : '';

        pillsEl.innerHTML = '';

        if (!tfaaMatches || !Array.isArray(tfaaMatches) || tfaaMatches.length === 0) {
            badgeEl.className = 'sywat-badge-none';
            badgeEl.innerHTML = 'No History Found (Member DB / 18-Mo Window)' + promoBannerHtml;
            return;
        }

        const currDivEl   = document.getElementById(prefix + '_division');
        const currGenEl   = document.getElementById(prefix + '_gender');
        const currStyleEl = document.getElementById(prefix + '_style');

        const currDiv   = currDivEl ? currDivEl.value : '';
        const currGen   = currGenEl ? currGenEl.value : '';
        const currStyle = currStyleEl ? currStyleEl.value : '';

        const uDivCfg = resolveDivisionConfig(currDiv);
        const uStyCfg = resolveStyleConfig(currStyle);

        let isCategoryMatch      = false;
        let isStyleOnlyMatch     = false;
        const knownStyles        = [];
        const hasMultipleMatches = tfaaMatches.length > 1;
        const typedKeys          = buildNameMatchKeys(typedName);

        const buttonContainer = document.createElement('div');
        buttonContainer.className = 'sywat-pill-box';

        tfaaMatches.forEach(function(cat) {
            const catName = cat.full_name || cat.name || '';
            const catKeys = buildNameMatchKeys(catName);
            const cStyCfg = resolveStyleConfig(cat.style);
            const cDivCfg = resolveDivisionConfig(cat.division);

            if (cat.style) {
                const shortSty = (cStyCfg && cStyCfg.code) ? cStyCfg.code : cat.style.split(/\s+[\u2013\u2014-]\s+/)[0];
                if (knownStyles.indexOf(shortSty) === -1) {
                    knownStyles.push(shortSty);
                }
            }

            const cDiv = (cat.division || '').toLowerCase();
            const cGen = (cat.gender || '').toLowerCase();
            const cSty = (cat.style || '').toLowerCase();

            const uDiv = currDiv.toLowerCase();
            const uGen = currGen.toLowerCase();
            const uSty = currStyle.toLowerCase();

            const divMatch = !cDiv
                || (cDivCfg && uDivCfg && cDivCfg.label === uDivCfg.label)
                || (cDiv === uDiv)
                || Boolean(cDiv && uDiv && (cDiv.includes(uDiv.split(/\s*\(/)[0].trim()) || uDiv.includes(cDiv.split(/\s*\(/)[0].trim())));

            const genMatch = !cGen
                || (cGen === uGen)
                || Boolean(cGen && uGen && cGen.charAt(0) === uGen.charAt(0));

            const cStylePrefix = cSty.split(/\s+[\u2013\u2014-]\s+/)[0].trim();
            const uStylePrefix = uSty.split(/\s+[\u2013\u2014-]\s+/)[0].trim();
            const cStyleClean  = cStylePrefix.replace(/[^a-z0-9]/g, '');
            const uStyleClean  = uStylePrefix.replace(/[^a-z0-9]/g, '');
            const styleMatch   = (cStyCfg && uStyCfg && cStyCfg.label === uStyCfg.label)
                || (cSty === uSty)
                || (cStyleClean.length >= 2 && cStyleClean === uStyleClean);

            const isSameIdentity = (cleanName(catName) === cleanTyped) || Boolean(typedKeys.exact && catKeys.exact === typedKeys.exact);

            if (styleMatch && (!hasMultipleMatches || isSameIdentity)) {
                isStyleOnlyMatch = true;
            }

            if (divMatch && genMatch && (styleMatch || !cSty)) {
                if (!hasMultipleMatches || isSameIdentity) {
                    isCategoryMatch = true;
                }
            }

            if (cat.style || cat.division) {
                const divShort = (cDivCfg && cDivCfg.code) ? cDivCfg.code : (cat.division ? cat.division.split(' ')[0] : '');
                const genShort = cat.gender ? (cat.gender.toLowerCase().startsWith('f') ? 'F' : 'M') : '';
                const styShort = (cStyCfg && cStyCfg.code) ? cStyCfg.code : (cat.style ? cat.style.split(/\s+[\u2013\u2014-]\s+/)[0] : 'Member');

                const pillBtn = document.createElement('button');
                pillBtn.type      = 'button';
                pillBtn.className = 'sywat-btn-pill';
                pillBtn.setAttribute('data-sywat-action', 'load-desk-tfaa-category');
                pillBtn.setAttribute('data-prefix', prefix);
                pillBtn.setAttribute('data-division', cat.division || '');
                pillBtn.setAttribute('data-gender', cat.gender || '');
                pillBtn.setAttribute('data-style', cat.style || '');
                pillBtn.setAttribute('data-official-name', catName);

                pillBtn.innerHTML = (hasMultipleMatches && catName)
                    ? 'Load: <strong>' + escapeHtml(catName) + '</strong> (' + escapeHtml((styShort + ' ' + divShort + ' ' + genShort).trim()) + ')'
                    : 'Load: <strong>' + escapeHtml(styShort) + '</strong> (' + escapeHtml((divShort + ' ' + genShort).trim()) + ')';

                buttonContainer.appendChild(pillBtn);
            }
        });

        if (hasMultipleMatches && buttonContainer.children.length > 0) {
            const alertBox = document.createElement('div');
            alertBox.className = 'sywat-multi-style-alert';

            const alertTitle = document.createElement('div');
            alertTitle.className = 'sywat-multi-style-title';
            alertTitle.innerHTML = '<strong>Multiple shooter profiles found. Select a profile to load:</strong>';

            alertBox.appendChild(alertTitle);
            alertBox.appendChild(buttonContainer);
            pillsEl.appendChild(alertBox);
        }

        const exactNameMatchRecord = tfaaMatches.find(function(m) {
            const mName = m.full_name || m.name || '';
            return cleanName(mName) === cleanTyped || (typedKeys.exact && buildNameMatchKeys(mName).exact === typedKeys.exact);
        });
        const officialName   = exactNameMatchRecord
            ? (exactNameMatchRecord.full_name || exactNameMatchRecord.name)
            : (tfaaMatches[0].full_name || tfaaMatches[0].name || '');
        const cleanOfficial  = cleanName(officialName);
        const isNameMatch    = (cleanTyped === cleanOfficial);
        const hasMemberSrc   = tfaaMatches.some(function(m) { return m.source === 'member_db'; });
        const normalizedFrom = nameInput.dataset.normalizedFrom || '';

        let badgeText = '';
        if (isNameMatch && knownStyles.length > 0 && isCategoryMatch) {
            badgeEl.className = 'sywat-badge-verified';
            badgeText = 'TFAA Validated: ' + escapeHtml(knownStyles.join(', '));
        } else if (isNameMatch && hasMemberSrc && knownStyles.length === 0) {
            badgeEl.className = 'sywat-badge-verified';
            badgeText = 'Official Member Record: <strong>' + escapeHtml(officialName) + '</strong>';
        } else if (!isNameMatch && officialName !== '') {
            badgeEl.className = 'sywat-badge-known';
            const styleSummary = knownStyles.length > 0 ? ' (Known Styles: ' + escapeHtml(knownStyles.join(', ')) + ')' : '';
            badgeText = 'Name Mismatch' + styleSummary;
        } else if (!currStyle || currStyle.toLowerCase() === 'no show') {
            badgeEl.className = 'sywat-badge-known';
            badgeText = 'Member Profile Available (Known Styles: ' + escapeHtml(knownStyles.join(', ')) + ')';
        } else if (isStyleOnlyMatch) {
            badgeEl.className = 'sywat-badge-known';
            badgeText = 'Division / Gender Mismatch (Known Styles: ' + escapeHtml(knownStyles.join(', ')) + ')';
        } else {
            badgeEl.className = 'sywat-badge-known';
            badgeText = 'Style Mismatch (Known Styles: ' + escapeHtml(knownStyles.join(', ')) + ')';
        }

        if (isNameMatch && normalizedFrom && cleanName(normalizedFrom) !== cleanTyped) {
            badgeText += '<br><span class="sywat-badge-subtext">Standardized from &ldquo;<strong>' + escapeHtml(normalizedFrom) + '</strong>&rdquo;</span>';
        } else if (!isNameMatch && officialName !== '') {
            badgeText += '<br><span class="sywat-badge-subtext">Official Member Name: <strong>' + escapeHtml(officialName) + '</strong></span>';
            badgeText += '<button type="button" class="sywat-btn-use-official" data-sywat-action="use-official-desk-name" data-prefix="' + escapeHtml(prefix) + '" data-official-name="' + escapeHtml(officialName) + '">Use Official Name</button>';
        }

        badgeEl.innerHTML = badgeText + promoBannerHtml;
    }

    /**
     * Normalize unambiguous single-identity names and auto-fill missing Division/Gender/Style
     * fields when an archer's name changes inside Check-In or Walk-In modals.
     *
     * @param {string}  prefix           Modal prefix ('checkin' or 'walkin').
     * @param {boolean} preserveExisting Whether to keep non-empty existing field selections.
     * @param {boolean} skipBalanceSync  Whether to skip live unpaid balance recalculation.
     */
    function autoFillOnNameChange(prefix, preserveExisting, skipBalanceSync) {
        const nameInput = (prefix === 'walkin')
            ? document.getElementById('walkin_name_input')
            : document.getElementById('checkin_archer_name');
        if (!nameInput) return;

        const typedName = nameInput.value.trim();
        if (!typedName) {
            delete nameInput.dataset.normalizedFrom;
            if (prefix === 'walkin') {
                const divEl   = document.getElementById('walkin_division');
                const genEl   = document.getElementById('walkin_gender');
                const styleEl = document.getElementById('walkin_style');
                if (divEl) divEl.value = '';
                if (genEl) genEl.value = '';
                if (styleEl) styleEl.value = '';
                invokeStyleRestrictions('walkin', skipBalanceSync);
            }
            evaluateStatus(prefix);
            return;
        }

        const tfaaMatches       = findMatch(typedName);
        let distinctStylesCount = 0;

        if (tfaaMatches && tfaaMatches.length > 0) {
            const distinctNames = new Set();
            const styleCodes    = new Set();

            tfaaMatches.forEach(function(m) {
                const cName = (m.full_name || m.name || '').trim();
                if (cName) {
                    const mKeys = buildNameMatchKeys(cName);
                    distinctNames.add(mKeys.exact || cleanName(cName));
                }

                if (m.style) {
                    const sCfg = resolveStyleConfig(m.style);
                    const code = (sCfg && sCfg.code) ? sCfg.code : m.style.split(/\s+[\u2013\u2014-]\s+/)[0].trim();
                    styleCodes.add(code.replace(/[^a-z0-9]/gi, '').toLowerCase());
                }
            });

            distinctStylesCount = styleCodes.size;

            if (distinctNames.size === 1) {
                const canonicalOfficial = (tfaaMatches[0].full_name || tfaaMatches[0].name || '').trim();
                if (canonicalOfficial && cleanName(canonicalOfficial) !== cleanName(typedName)) {
                    nameInput.dataset.normalizedFrom = typedName;
                    nameInput.value                  = canonicalOfficial;
                    preserveExisting                 = false;
                }
            }
        }

        const effectiveTyped = nameInput.value.trim();
        const historyRecord  = (tfaaMatches && tfaaMatches.length > 0)
            ? tfaaMatches[0]
            : findShopHistoryMatch(effectiveTyped);

        if (historyRecord) {
            const divEl   = document.getElementById(prefix + '_division');
            const genEl   = document.getElementById(prefix + '_gender');
            const styleEl = document.getElementById(prefix + '_style');

            const canSetDiv   = Boolean(divEl && historyRecord.division && (!preserveExisting || !divEl.value || divEl.value === 'No Show'));
            const canSetGen   = Boolean(genEl && historyRecord.gender && (!preserveExisting || !genEl.value || genEl.value === 'No Show'));
            const canSetStyle = Boolean(styleEl && historyRecord.style && (distinctStylesCount <= 1) && (!preserveExisting || !styleEl.value || styleEl.value === 'No Show'));

            if (canSetDiv) matchSelect(historyRecord.division, divEl);
            if (canSetGen) matchSelect(historyRecord.gender, genEl);

            invokeStyleRestrictions(prefix, skipBalanceSync);

            if (canSetStyle) matchSelect(historyRecord.style, styleEl);
        }

        invokeStyleRestrictions(prefix, skipBalanceSync);
        evaluateStatus(prefix);
    }

    // Expose namespaced Check-In Matcher API (Zero bare window.* function globals)
    window.SYWAT.checkinMatcher = {
        escapeHtml: escapeHtml,
        cleanName: cleanName,
        buildNameMatchKeys: buildNameMatchKeys,
        isWithin18Months: isWithin18Months,
        invalidateCache: invalidateCache,
        getUnifiedShooterIndex: getUnifiedShooterIndex,
        getAllMatches: getAllMatches,
        findMatch: findMatch,
        findShopHistoryMatch: findShopHistoryMatch,
        matchSelect: matchSelect,
        closeAllAutocompletes: closeAllAutocompletes,
        handleAutocomplete: handleAutocomplete,
        loadCategory: loadCategory,
        updateNameToOfficial: updateNameToOfficial,
        evaluateStatus: evaluateStatus,
        autoFillOnNameChange: autoFillOnNameChange
    };

})();
