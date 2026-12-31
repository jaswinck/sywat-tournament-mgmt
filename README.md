# SYWAT Archery Tournament Management Plugin

An enterprise-grade, multi-tenant, theme-neutral WordPress plugin built for the Texas Field Archery Association (TFAA) and SYWAT Archery to manage indoor and outdoor archery tournaments, shooter intake, line capacities, waitlist queues, score tracking, season standings leaderboards, shop directory management, roles & permissions, dynamic pricing/promos, shooting styles & divisions, member & board administration, public season schedules, member online self-registration, historical TFAA imports, and financial accounting across any WordPress theme (Astra App mode and Divi Theme mode).

---

## 🛠️ Key System Features & Architecture

- **Theme-Neutral Integration & Dual Layout Modes:** Runs cleanly under Astra (App mode) and Divi (Theme mode with `--tfaa-*` child theme tokens) via `includes/core/class-sywat-frontend.php`, with conditional asset loading, optimizer opt-outs (WP Rocket / Cloudflare / LiteSpeed), page-builder placeholders, `SYWAT_PLUGIN_VERSION` asset cache-busting, `390px` responsive mobile card layouts, and `Cache-Control: no-cache` headers on operational screens.
- **Atomic InnoDB Registration & Live-Ops Store (`includes/reg-store/`):** High-concurrency custom InnoDB table storage with indexed shop/tournament lookups, optimistic locking (`version`), set-based batch queries, and strict post-commit side-effects engineered for 25–30+ simultaneous tournament staff across multiple host shops.
- **Roles & Permissions Manager (`includes/roles/`, `[sywat_manage_roles]`):** Visual capability and menu-routing matrix allowing administrators to configure custom TFAA/SYWAT role permissions, self-registering module buckets, and login redirect targets without code edits.
- **Dynamic Shooting Styles & Divisions Engine (`includes/shooting-styles/`, `[sywat_shooting_styles]`):** Centralized management of active/retired NFAA shooting styles, sort weights, and age divisions used consistently across registration, check-in, scoring, and public results.
- **Dynamic Pricing, Round Formats & Promoter Engine (`includes/pricing/`, `[sywat_pricing]`):** Configurable pricing profiles (Indoor, Field, Field 50, etc.), division rate overrides, per-line or tournament-wide Household Family Caps, and First-Time/Lapsed Shooter promotional rules.
- **Unified Archer Identity & Highest-Category Division Engine (`includes/common/sywat-archer-identity-helpers.php`):** Single-source-of-truth shooter lookup combining the Member Directory, 18-Month TFAA Standings, and Shop Registration History with bidirectional `"First Last"` / `"Last, First"` normalization, given-name nickname/stem equivalence, highest-category division selection (`max(History, DOB)`), and a `>= 2` established-style qualification threshold in `sywat_get_historical_shooters()` so one-off experiments or single-entry typos do not trigger multi-style prompts at Check-In.
- **Public Season Schedule & Role-Gated Navigation:** Live chronological schedule board (`[sywat_schedule]`) with List View and Monthly Calendar View, real-time district/shop filtering, automated event statuses, and synchronized **Register Online** (`[sywat_member_register]`), **Opens [Date]** lead-time badges, or **View Results** action buttons across both views.
- **Public Online Registration Gatekeeper & Member Self-Registration (`[sywat_member_register]`):** Shop-level default online registration settings (`public_reg_default`, `public_reg_days_before`) inherited by new tournaments with per-event overrides (`sywat_get_public_registration_status()`). Logged-in TFAA members can self-register themselves and linked household family members with automatic tournament-date NFAA age division & distance detection (`20yd` vs. `Cub`), live line availability counts, automatic Waitlist placement (`$0.00` due) when full, First-Time/Lapsed Shooter promos, and Household Family Caps.
- **Multi-Tenant Shop Directory & Role-Aware Quick Access (`includes/shops/`):** Isolate shooting lines, rosters, and financial reports by range host/location. The public directory (`[sywat_public_shops]`) automatically surfaces a contextual **Edit My Shop** button for assigned shop managers and **Manage Locations** for statewide admins/board members while keeping the public listing clean.
- **Phone & Group Registration Intake (`includes/registration/`):** Multi-archer intake form featuring a per-archer multi-line checkbox matrix (zero pre-checked line defaults), simplified 3-tier Category / Rate selection (`Cub`, `Youth`, `Adult`), dynamic Round Format selection, unified Member Directory + 18-Month TFAA autocomplete on both Caller and Archer fields, automatic blank-row pruning on submit, dirty-guarded **Clear Form** reset, 8-column `.xlsx`/`.xls`/`.csv` bulk spreadsheet imports, and direct line roster/waitlist management links.
- **AJAX Check-In Desk & Household Balance Verification (`includes/checkin/`):** Modular AJAX check-in desk with live delta refresh, household-wide unpaid family balance verification (`⚠️ OWE: FAMILY`), and 18-month historical auto-fill for Style, Division, and Gender.
- **Dedicated Waitlist Queue & Family Cap Engine (`includes/waitlist/`):** Centralized FIFO family-clustered waitlist management with on-demand `#sywat_waitlist_modal` promotion, top-bar multi-select line moves, split-family reconciliation, and per-line Family Cap recalculation.
- **Waitlist-Aware Roster Sub-System (`includes/roster/`):** Unified roster management interface with deep-linked line filtering, Pre-Reg/Waitlist status switching, real-time waitlist badging, line purges, profile editing, and apostrophe-safe registration removal.
- **Member & Board Directory Sub-System (`includes/members/`):** Unified member management interface featuring household sub-profiles, unassigned archer pools, chunked AJAX spreadsheet imports, multi-role capabilities, shop assignments, password policy validation, and automated TFAA Board role synchronization.
- **Live Scoring, Historical Importer & Leaderboard Engine (`includes/scores/`, `includes/results/`, `includes/history/`):** Background AJAX score auto-save, CSV exports, multi-day round breakdowns, Inside-Out (`I/Os`) tie-breakers, toggleable Historical TFAA Importer (`[sywat_history_import]`), and public Season Standings / Tournament Results leaderboards.
- **Financial & Host Fee Accounting (`includes/class-sywat-accounting.php`):** Automatic 50/50 host fee splits, family cap adjustments, embedded Base64 Zelle QR code generation, and printable invoice renderers.

---

## 📂 Sub-System Architecture & Module Reference

### 1. Core Plugin Loader & Integration Layer (`/` & `includes/core/`)
- **`sywat-archery-manager.php` (v7.9.4)** — Master WordPress plugin entry point. Initializes constants (`SYWAT_PLUGIN_DIR`, `SYWAT_PLUGIN_URL`, `SYWAT_PLUGIN_VERSION = 7.9.4`, `SYWAT_ENABLE_HISTORY_IMPORTER`), registers activation hooks (`sywat_register_custom_roles()`, `sywat_reg_store_activate()`), and bootstraps all modular sub-systems in dependency order.
- **`includes/core/class-sywat-permissions.php`** — Central roles, capabilities, and board position synchronization engine (`sywat_can_manage_tournaments()`, `sywat_can_edit_scores()`, `sywat_can_access_desk()`, `sywat_can_create_members()`, `sywat_can_manage_board()`, `sywat_can_manage_shops()`).
- **`includes/core/class-sywat-frontend.php`** — Central theme-neutral integration layer handling shortcode page detection (`sywat_shortcode_tags()`), conditional CSS/JS enqueueing (never site-wide or in `wp-admin`), optimizer opt-out attributes, Divi Visual Builder placeholders, `sywat_page_url()` routing, and *Settings > SYWAT Display* Layout mode.

### 2. Assets & Styling (`assets/`)
- **`assets/css/sywat-core.css` (v7.7.2)** — Central `:root` design tokens (`--sywat-*: var(--tfaa-*, <default>)`), scoped input rules (`:is(.sywat-wrap, .sywat-app, .sywat-scope, .sywat-modal-backdrop)`), card containers (`.sywat-card`), card-docked tab tracks (`.sywat-nav-tabs`), spacing utilities, and alert banners.
- **`assets/css/sywat-tables.css` (v7.8.0)** — Responsive table layout engine (`.sywat-table-responsive`, `.sywat-table`), column width modifiers, multi-line intake matrix rules (`#sywat_archer_intake_table`) with full-width stacked mobile card `<select>` layouts at `390px`, isolated action wrappers, and vertical action stacks.
- **`assets/css/sywat-modals.css` (v6.9.3)** — Tokenized modal stacking variables (`--sywat-z-modal*`), modal backdrops, dialog dimensions (`.sywat-modal-sm` through `.sywat-modal-xl`), scrollable bodies, pinned headers/footers, and right-aligned `.sywat-modal-form-actions` for both `.sywat-modal-body` and `.sywat-card` forms.
- **`assets/css/sywat-buttons.css` (v6.8.4)** — Themeable action buttons (`.sywat-btn`, `.sywat-btn-primary`, `.sywat-btn-secondary`, `.sywat-btn-success`, `.sywat-btn-danger`, `.sywat-btn-warning`), icon pseudo-elements, and status pills.
- **`assets/css/sywat-toolbar.css` (v7.1.2)** — Sticky authentication header bar (`.sywat-auth-bar`), card header toolbars (`.sywat-card-header-bar`), table control headers (`.sywat-table-header-bar`), search input groups, and TFAA sync pills.
- **`assets/css/sywat-public.css` (v1.3.0)** — Public leaderboard displays, monthly schedule calendar grid, division cards (`.sywat-div-gen-card`), and participation stat banners.
- **`assets/js/`** — Vanilla JS, jQuery-free, optimizer-safe client controllers (`window.SYWAT.<module>` + delegated `data-sywat-action` listeners):
  - `sywat-modal-manager.js` (v1.1.0): Relocates top-level `.sywat-modal-backdrop` elements to `<body>` (escaping Divi transforms/fixed headers), manages dialog ARIA roles, focus trapping, Escape-to-close, scroll lock, delegated `print-window` / `submit-parent-form` modal actions, and print isolation.
  - `sywat-nav.js`: Responsive top navigation bar dropdowns and mobile drawer/tab-bar toggles.
  - `sywat-checkin.js`, `sywat-checkin-ajax.js`, `sywat-checkin-matcher.js`, `sywat-checkin-rules.js`: Modular Check-In Desk controller, AJAX row updates/delta sync, 18-month historical shooter matching & multi-style pills, and family/balance rules.
  - `sywat-registration.js` (v7.5.5): Multi-archer dynamic row insertion, per-archer multi-line checkbox matrix, 3-tier Category / Rate selection, unified Member Directory + 18-Month TFAA autocomplete, automatic blank-row pruning on submit, dirty-guarded `clearIntakeForm()` reset, `#sywat_import_modal` controller, and live group balance / Family Cap calculation.
  - `sywat-schedule.js`: Live filtering, List/Calendar view switching, month navigation, jump-to-weekend scrolling, and event details modals.
  - `sywat-waitlist.js`: `#sywat_waitlist_modal` lifecycle, line filter navigation, live search filtering, and family/member checkbox synchronization.
  - `sywat-roster.js`: Delegated roster modal controls, confirmation dialogs, line-scoped family group dropdown updates, and live search filtering.
  - `sywat-members.js` & `sywat-tfaa-reconcile.js`: Household/board modals, chunked AJAX import/purge progress streams, live autocomplete filtering, and TFAA reconciliation modal.
  - `sywat-scores.js`: Batch score entry, offline draft caching, and background AJAX auto-save.
  - `sywat-tournaments.js`: Tournament line template repeaters, season modal handlers, and async TFAA sync progress tracking.
  - `sywat-shops.js` (v6.12.0): Shop location editing tabs, contact/line repeaters, `#sywat_add_shop_modal` / `#sywat_import_shops_modal` controllers, and CSV/Excel import file preview handlers (strictly namespaced under `window.SYWAT.shops`).
  - `sywat-results.js` (v1.1.0): Live Tournament Directory, Single-Tournament Leaderboard, and Season Standings filters plus zero-reload AJAX Staff Quick Edit (`wp_ajax_sywat_results_quick_edit`) with live tie-aware re-ranking.
  - `sywat-roles.js`: Roles & Permissions Manager matrix UI interactions.
  - `sywat-pricing.js`: Pricing profiles, round format overrides, and promotional rule controls.
  - `sywat-shooting-styles.js`: Shooting Styles & Divisions configuration UI controls.
  - `sywat-history-import.js`: Chunked historical TFAA results import progress and review modal controller.

### 3. Atomic InnoDB Registration Store (`includes/reg-store/`)
- **`class-sywat-reg-store.php`** — Controller shell lazy-loading `reg-store-install.php` only when schema provisioning or migration is pending.
- **`reg-store-install.php`** — On-demand `dbDelta()` table creation, composite indexes, and chunked one-time data backfills.
- **`reg-store-data.php`** — Pure transactional InnoDB data access layer with set-based batch reads/upserts, optimistic locking (`version`), and shop/tournament-scoped queries.
- **`reg-store-helpers.php`** — Pure row hydrators, slug normalizers, and record serialization helpers.

### 4. Roles & Permissions Manager (`includes/roles/`)
- **`class-sywat-roles.php`** — Controller shell binding `[sywat_manage_roles]` and conditionally enqueueing `sywat-roles.js`.
- **`roles-data.php`** — Capability registry, menu registry, redirect option registry, and `autoload = false` matrix persistence.
- **`roles-actions.php`** — Nonce-verified POST handlers for saving role capabilities and custom role definitions.
- **`roles-views.php`** — Pure HTML renderer for the Roles & Permissions Manager matrix UI.

### 5. Shooting Styles & Divisions (`includes/shooting-styles/`)
- **`class-sywat-shooting-styles.php`** — Controller shell binding `[sywat_shooting_styles]` and conditionally enqueueing `sywat-shooting-styles.js`.
- **`shooting-styles-data.php`** — Runtime option storage and active/retired style & division getters.
- **`shooting-styles-helpers.php`** & **`division-helpers.php`** — Pure label/code normalizers, sort weights, and NFAA age-division resolvers.
- **`shooting-styles-actions.php`** — Nonce-verified CRUD and sort-order action handlers.
- **`shooting-styles-views.php`** — Pure HTML renderer for Shooting Styles & Divisions management.

### 6. Dynamic Pricing, Round Formats & Promos (`includes/pricing/`)
- **`class-sywat-pricing.php`** — Controller shell binding `[sywat_pricing]` and conditionally enqueueing `sywat-pricing.js`.
- **`pricing-data.php`** — Runtime pricing profile and promotional rule storage (`autoload = false`).
- **`pricing-helpers.php`** — Pure fee calculation, division override, Family Cap, and promo eligibility helpers.
- **`pricing-actions.php`** — Nonce-verified CRUD handlers for pricing profiles and promo rules.
- **`pricing-views.php`** — Pure HTML renderer for Pricing & Promos administration.

### 7. Authentication & Access Control (`includes/auth/`)
- **`sywat-auth-actions.php`** — Authentication form handlers, login/logout routing, and session security checks.
- **`sywat-auth-views.php`** — Role-restricted administrative wrappers, sticky top navigation header (`.sywat-auth-bar`), Head of Household profile dropdown, and permission-derived navigation menus.

### 8. Archer Check-In Desk Sub-System (`includes/checkin/`)
- **`class-sywat-checkin.php`** — Sub-module controller for live desk intake (`[sywat_desk]`) and conditional enqueueing of modular check-in JS assets.
- **`checkin-install.php`** — On-demand schema/migration helper.
- **`checkin-data.php`** — Scoped DB queries retrieving active registrations, sticky user tournament preferences (`sywat_desk_selected_tournament`), payment balances, and check-in statuses.
- **`checkin-helpers.php`** — Pure row hydrators, badge formatters, and balance/status helpers.
- **`checkin-ajax.php`** — Targeted AJAX handlers for single-row check-in, balance clearance, and lightweight delta refresh.
- **`checkin-actions.php`** — Check-in toggles, household-wide unpaid family balance verification, delegated Waitlist modal actions, and roster modifications.
- **`checkin-modals.php`** — Check-In, Edit Archer, and Walk-In overlay modals enforcing household-wide unpaid family balance banners.
- **`checkin-views.php`** — Main Check-In Desk table view featuring sticky tournament tab carryover, clickable Waitlist badges, real-time search, and fast check-in controls.

### 9. Archer Registration Engine (`includes/registration/`)
- **`class-sywat-registration.php`** — Controller shell for staff intake (`[sywat_register]`) and public Member Online Registration (`[sywat_member_register]`).
- **`registration-actions.php`** — Phone intake processing, per-archer multi-line matrix registration, canonical shooter resolution, active-only per-line family cap logic, waitlist triage, and atomic persistence.
- **`registration-import.php`** — Standardized 8-column `.xlsx`/`.xls`/`.csv` bulk upload parser, `.xlsx` template generator, and household per-line Family Cap grouping.
- **`registration-views.php`** — Main registration layout container with sticky tournament selection and on-demand Waitlist and Bulk Import modal rendering.
- **`registration-modals.php`** — Renders the Line Capacity Tracker grid, Phone & Group Multi-Line Registration Matrix Form, and `#sywat_import_modal` Bulk Spreadsheet Upload dialog.
- **`registration-scripts.php`** — Localized script loader supplying unified Member Directory + 18-Month TFAA shooter index (`window.sywatRegData.tfaaShooters`), given-name alias maps, pricing profiles, and promo rules to `sywat-registration.js`.
- **`member-registration-data.php`**, **`member-registration-helpers.php`**, **`member-registration-actions.php`**, & **`views/view-member-registration.php`** — Modular Member Online Self-Registration engine (`[sywat_member_register]`).

### 10. Archer Roster Sub-System (`includes/roster/`)
- **`class-sywat-roster.php`** — Sub-module loader shell for archer roster management.
- **`roster-views.php`** — Registered Archer Roster management modal (`#sywat_roster_modal`) with line filtering, live search, waitlist modal trigger, and line purges.
- **`roster-modals.php`** — Nested modal overlay (`#sywat_edit_archer_modal`) for updating archer profiles, Pre-Reg/Waitlist status, line assignments, divisions, styles, and family groups.
- **`roster-actions.php`** — POST action handlers for saving archer edits, purging line rosters, and apostrophe-safe registration removal with Family Cap reconciliation.
- **`roster-scripts.php`** — Enqueues `assets/js/sywat-roster.js` and localizes line-scoped family group maps.

### 11. Waitlist Queue Management & Family Cap Engine (`includes/waitlist/`)
- **`class-sywat-waitlist.php`** — Central controller loader binding waitlist data, helpers, actions, views, and `sywat-waitlist.js`.
- **`waitlist-data.php`** — Pure read-only data layer computing per-line/distance open capacities and FIFO family-clustered waitlist queues.
- **`waitlist-helpers.php`** — Pure business-rule helpers for Youth/Adult rates, per-line Family Cap reconciliation, and household-wide unpaid balance evaluation.
- **`waitlist-actions.php`** — Single/group Waitlist-to-Pre-Reg promotions, multi-select moves, waitlist removal, and capacity guards.
- **`waitlist-views.php`** — Renders `#sywat_waitlist_modal` and reusable clickable waitlist badges/buttons.

### 12. Member & Board Directory Sub-System (`includes/members/`)
- **`class-sywat-members.php`** — Sub-module loader binding `[sywat_members]` and enqueueing `sywat-members.js`.
- **`members-data.php`** — Centralized DB queries (`WP_User_Query`, `$wpdb`), O(1) hashtable indexes, unified flat archer datasets, and hierarchy-sorted board member retrieval.
- **`members-helpers.php`** — Pure payload formatters, System/NFAA ID resolvers, DOB age division calculators, and Board position builders.
- **`members-actions.php`** — Nonce-verified POST/AJAX processor for account creation, household dependent linking, profile edits (preserving active board officer roles), multi-role/shop assignments, and board synchronization.
- **`members-views.php`** & **`members-modals.php`** — Pure HTML renderers for Member Directory, Board Management, Household Roster, and Self-Service Household Profile Portal.
- **`import/archers-importer.php`** — 2-step audit preview and chunked AJAX batch spreadsheet ingestion engine.
- **`reconcile/tfaa-reconcile-engine.php`** & **`reconcile/modal-tfaa-reconcile.php`** — Temporary post-import TFAA Gender & Pro reconciliation utility.

### 13. Results & Leaderboards Sub-System (`includes/results/`)
- **`class-sywat-results.php`** — Sub-module loader shell and shortcode binding (`[sywat_results]`).
- **`results-data.php` (v1.5.2)** — Pure DB retrieval and aggregation layer for 18-month competition-date rolling-window historical shooter lookups (applying a per-archer `>= 2` established-style qualification threshold with automatic fallback for newer archers), single-tournament score queries via InnoDB, and multi-tournament Season Standings aggregation.
- **`results-helpers.php`** — Pure division/gender sort weights, style priority sorting, and formatting helpers.
- **`results-standings.php`** — Public Season Standings UI (`?view=standings`) with multi-variable filters and participation banners.
- **`results-tournaments.php`** — Public Tournament Results UI (`?view=tournaments` / `?view=tourn_results`) with multi-day round breakdowns, Inside-Out (`I/Os`) tie-breakers, and inline staff edit shortcuts.

### 14. Score Entry Sub-System (`includes/scores/`)
- **`class-sywat-scores.php`** — Sub-module loader shell and shortcode binding (`[sywat_scores]`).
- **`scores-data.php`** & **`scores-helpers.php`** — Pure InnoDB score retrieval/persistence and pure formatting/calculation helpers.
- **`scores-actions.php`** — Early JSON single-score AJAX auto-save and batch save/lock/reset action logic.
- **`scores-export.php`** — CSV score report export generator.
- **`scores-views.php`** — Score entry filter toolbar, visual Line Score Tracker progress cards, and Archer Scores table UI.

### 15. Archery Shops & Directory Sub-System (`includes/shops/`)
- **`class-sywat-shops.php` (v3.1.0)** — Sub-module controller loading shops layers in dependency order, conditionally enqueueing `sywat-shops.js` via `SYWAT_PLUGIN_URL` and `SYWAT_PLUGIN_VERSION`, and binding WP Admin User Profile shop-assignment hooks.
- **`shops-data.php` (v1.0.0)** — Pure runtime data layer managing `sywat_shops_list` (static per-request cache, `autoload = false`) and canonical user-to-shop resolution (`sywat_get_user_shop_id()`, `sywat_get_current_user_shop_id()`).
- **`shops-helpers.php` (v3.0.0)** — Pure phone, district, state, registration-link, and canonical shop-ID normalizers.
- **`shops-actions.php` (v5.4.1)** — Shop CRUD processing, Public Online Registration defaults, shooting line template chronological sorting, staff linking, and 2-step dry-run CSV/XLSX import preview.
- **`shops-views.php`** — Admin shortcode controller (`[sywat_manage_shops]`).
- **`shops-public-views.php` (v1.4.0)** — Public directory shortcode controller (`[sywat_public_shops]`) resolving directory data and role-aware CTA routing (**Edit My Shop** / **Manage Locations**).
- **`views/`** — Pure UI template partials (`view-shop-directory.php`, `view-shop-edit.php` v6.12.1, `view-shop-public.php` v6.9.0, and `view-shop-staff.php`).

### 16. Tournaments Sub-System (`includes/tournaments/`)
- **`class-sywat-tournament-config.php`** — Sub-module loader shell and shortcode bindings (`[sywat_manage]`, `[sywat_admin]`, `[sywat_manage_tournaments]`, `[sywat_volunteer_hub]`).
- **`tournament-data.php`** — Pure read-only data bundle aggregation, live registration loading, and chronological re-sequencing.
- **`tournament-helpers.php`** — Line capacity math, date range formatting, line matchers, and centralized Public Online Registration gatekeeper (`sywat_get_public_registration_status()`).
- **`tournament-seasons.php`** — Season Management CRUD UI (`tab=seasons`).
- **`tournament-modals.php`** — Add/Edit Tournament, Bulk Import Schedule, Delegated Modal Router, and Async TFAA Sync Progress modals.
- **`tournament-actions.php`** — Early JSON sync interceptor and POST action handlers for tournament CRUD and re-sequencing.
- **`tournament-views.php`** & **`volunteer-hub.php`** — Master Admin Portal UI and Staff Volunteer Hub portal view.

### 17. Public Schedule Sub-System (`includes/schedule/`)
- **`class-sywat-schedule.php`** — Controller shell and shortcode binding (`[sywat_schedule]`).
- **`schedule-data.php`** — Pure read-only data layer retrieving seasons, tournaments, and shop metadata.
- **`schedule-helpers.php`** — Pure array formatter calculating event status and Public Online Registration gatekeeper metadata.
- **`views/view-schedule-public.php`** — Pure HTML renderer for List View and Calendar View.

### 18. Historical TFAA Importer Sub-System (`includes/history/`)
- **`class-sywat-history-importer.php`** — Toggleable controller shell (`SYWAT_ENABLE_HISTORY_IMPORTER`) binding `[sywat_history_import]` and enqueueing `sywat-history-import.js`.
- **`history-data.php`**, **`history-helpers.php`**, **`history-actions.php`**, & **`history-views.php`** — Modular historical TFAA results ingestion, normalization, and batch import UI.

### 19. Standalone Supporting Modules & Shared Helpers (`includes/`)
- **`class-sywat-accounting.php`** — Financial accounting engine, 50/50 host/TFAA fee split math, family cap calculations, embedded Base64 Zelle QR code rendering, and printable invoice/roster renderers.
- **`common/sywat-archer-identity-data.php`** & **`common/sywat-archer-identity-helpers.php`** — Unified archer identity cache reader, normalization, given-name alias/stem equivalence, highest-category NFAA division selector, and client autocomplete index builder.
- **`common/sywat-spreadsheet-helpers.php`** — Native `.xlsx` template builder and `.xlsx`/`.xls`/`.csv` spreadsheet parser helpers.
- **`common/sywat-tfaa-sync.php`** — TFAA membership verification, standings cache engine, standalone sync button (`[sywat_tfaa_sync_btn]`), and daily WP-Cron background sync.
- **`lib/SimpleXLSX.php`** — Lightweight PHP `.xlsx` parser library.

---

## 📜 Current Release Changelog Summary (`SYWAT_PLUGIN_VERSION` 7.9.2)

### Version 7.9.2
1. **Historical Shooter Established-Style Qualification (`includes/results/results-data.php` v1.5.2):**
   - Added a per-archer `>= 2` established-style threshold inside `sywat_get_historical_shooters()` (with automatic fallback to all styles for newer archers without 2+ entries in any style) so one-off experiments and single-entry typos no longer trigger multi-style pills at Check-In.
2. **Registration Intake Blank-Row Pruning (`assets/js/sywat-registration.js` v7.5.5):**
   - Added `isArcherRowCompletelyBlank()` and `syncBlankRowRequiredState()` to dynamically relax HTML5 `required` attributes on completely blank extra rows and prune them automatically before submission while still validating partially filled rows.
3. **Shop Edit Form Footer Alignment & Public Directory Role-Aware CTA (`includes/shops/views/view-shop-edit.php` v6.12.1, `assets/css/sywat-modals.css` v6.9.3, `includes/shops/shops-public-views.php` v1.4.0, `includes/shops/views/view-shop-public.php` v6.9.0):**
   - Extended `.sywat-modal-form-actions` styling to `.sywat-card` so **Back to List** and **Save Changes** right-align consistently across all Edit Location tabs.
   - Refactored `shops-public-views.php` to resolve directory data and permissions in the controller, removed the duplicate `'1.0.0'` script enqueue, and added a contextual **Edit My Shop** (assigned shop managers) / **Manage Locations** (admins & board) button to the `/shops-and-clubs/` card header bar.
4. **Plugin Version & Cache Busting (`sywat-archery-manager.php` v7.9.2):**
   - Bumped plugin header `Version` and `SYWAT_PLUGIN_VERSION` to `7.9.2`.

### Version 7.6.3
1. **Mobile `390px` Registration Intake `<select>` Overflow Fix (`assets/css/sywat-tables.css` v7.7.2):**
   - Updated `#sywat_archer_intake_table.sywat-table-mobile-cards tbody td:has(select)` to stack field labels above full-width `<select>` elements inside mobile intake cards.

### Version 7.6.2
1. **Phone & Group Registration Intake Clear Form Reset Control (`includes/registration/registration-modals.php` v7.4.5, `assets/js/sywat-registration.js` v7.5.4):**
   - Added a dirty-guarded **Clear Form** button (`SYWAT.registration.clearIntakeForm()`) resetting caller fields, amount paid, dynamic archer rows, and totals without reloading the page.

### Version 7.6.1
1. **Unified Member Directory + 18-Month TFAA Autocomplete & Highest-Category Division Resolution (`includes/common/sywat-archer-identity-helpers.php` v1.2.0, `assets/js/sywat-registration.js` v7.5.3):**
   - Implemented `sywat_select_highest_category_division()` (`max(History, DOB)`) across intake resolution and unified autocomplete so mid-season "shooting up" and birthday "aging up" both auto-select the proper Category / Rate.

### Version 7.6.0
1. **Multi-Line Phone Intake Matrix & 8-Column Bulk Spreadsheet Import (`includes/registration/`, `assets/js/sywat-registration.js`, `assets/css/sywat-tables.css`):**
   - Replaced single-line registration rows with a per-archer multi-line checkbox matrix (zero pre-checked defaults), 3-tier Category / Rate selection, and standardized 8-column `.xlsx`/`.xls`/`.csv` bulk uploads.

### Version 7.2.0
1. **Shop-Level Public Online Registration Defaults, Schedule Integration & Member Self-Registration (`[sywat_member_register]`):**
   - Added shop-level online registration defaults, centralized tournament registration window gatekeeping (`sywat_get_public_registration_status()`), synchronized List/Calendar schedule CTAs, and the modular Member Online Self-Registration engine.

### Version 7.1.0
1. **Public Season Schedule & Role-Gated Navigation (`includes/schedule/`, `includes/auth/sywat-auth-views.php`):**
   - Extracted the modular Public Season Schedule sub-system and consolidated the `Tournaments ▾` navigation dropdown.

### Version 6.8.1
1. **Archer Roster Removal Fix & Theme-Neutral Roster Modals (`includes/roster/`, `assets/js/sywat-roster.js`):**
   - Fixed apostrophe tournament name cleanup, migrated roster controls to `sywat_page_url()` and native `<button>` controls, and eliminated inline event handlers.

### Version 6.8.0
1. **Theme-Neutral Integration Layer (`includes/core/class-sywat-frontend.php`, `assets/css/sywat-core.css`, `assets/js/sywat-modal-manager.js`):**
   - Introduced conditional asset loading, optimizer opt-outs, `--tfaa-*` theme tokens, Layout mode (App vs. Theme), and top-level `<body>` modal relocation.

### Version 6.5.0
1. **Member Sub-Module Modular JS Extraction & Zero-Inline-Style Refactoring:**
   - Extracted embedded JS into `assets/js/sywat-members.js` and removed inline `style="..."` attributes across member views and modals.
