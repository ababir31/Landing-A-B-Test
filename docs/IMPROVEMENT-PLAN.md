# Landing A/B Test — Improvement Plan

Created 2026-12-14 from two audits (code + UX). Nothing below is implemented yet.
Tick items off as they land.

## Scope we are keeping (by design)

- Redirects only to WordPress pages (no external URLs).
- Exactly two variants, A and B.
- Geo targeting by country only.
- Redirect fires only on the Original page.
- A country in both lists goes to Variant A.

## Phase overview

| Phase | Theme | Size | Depends on |
|---|---|---|---|
| 0 | Safety net (git, test harness) | S | — |
| 1 | Critical redirect fixes | S | 0 |
| 2 | Accurate analytics | M | 1 |
| 3 | Campaigns foundation (data model + migration) | L | 2 |
| 4 | Test history | M | 3 |
| 5 | Dashboard | L | 3 (4 for "recent tests") |
| 6 | Settings & everyday UX polish | M | 3 |
| 7 | SEO, GeoIP maintenance, release ✅ | M | 1–6 |
| 8 | Open country data (DB-IP Lite) ✅ | S | 7 |
| 9 | Analytics: answer the question ✅ | M | 8 |
| 10 | Analytics: detail (trend, countries) ✅ v2.8.0: get_trend / get_countries, partial-verdict/trend/countries on Analytics + History; unit 167, e2e 56, mutations 8/8 | M | 9 |
| 11 | Analytics: polish ✅ v2.9.0 | S | 9 |
| 12 | Fix and standards ✅ v2.9.1 | S | audit |
| 13 | Readability ✅ v2.9.2 | M | 12 |
| 14 | Performance and footprint ✅ v2.10.0 | M | 12 |

Each phase ends in a working, shippable plugin. Bump the version at the end of each phase.

---

## Phase 0 — Safety net ✅ (done 2026-12-14)

Goal: be able to change code confidently and undo mistakes.

- [x] `git init` the plugin folder; baseline committed on `main` (vendor/ is tracked by design). Each phase gets its own branch.
- [x] `tests/run.sh` — unit tests: the REAL redirector + geo classes (and the real MaxMind DB) with WordPress stubbed out. 31 tests covering random split / stickiness / tampering, geo lists / overlap / caching / proxy modes / admin preview, and which pages redirect.
- [x] `tests/e2e.sh` — smoke test over real HTTP against a running site via WP-CLI + curl. Backs up the plugin settings first, restores them and removes its analytics rows afterwards. Geo countries simulated with `CF-Connecting-IP`.
- [x] `.distignore` keeps tests/docs out of the release zip.

Known bugs are encoded as **XFAIL** tests (expected to fail, tagged with their plan item). When a fix lands they report **XPASS** and the run fails until the marker is removed — so every fix is proven by a test.

Baseline result: unit 27 pass / 4 xfail (1.1, 1.2, 1.3, 1.4); e2e 13 pass / 3 xfail (1.1, 1.2, 1.3).

Running e2e on this machine's Local site:

```
WP="'$HOME/Library/Application Support/Local/lightning-services/php-8.2.10+1/bin/darwin-arm64/bin/php' \
    -d 'mysqli.default_socket=$HOME/Library/Application Support/Local/run/54OrwfO1O/mysql/mysqld.sock' \
    /usr/local/bin/wp" tests/e2e.sh
```

Notes found while building the harness:
- Bundled GeoLite2 database is dated 2025-12-30 (≈ 1 year old) → Phase 7.3.
- `1.1.1.1` has no country in the database; unknown-country handling works (visitor stays on Original).

---

## Phase 1 — Critical redirect fixes ✅ (done 2026-12-14, v2.0.2)

Goal: the redirect is correct and safe on a real, cached, ad-driven site.

| # | Change | Status |
|---|---|---|
| 1.1 | **Home Page bug**: `is_page( 0 )` is true on every page → `$original_id > 0 ? is_page( $original_id ) : is_front_page()`. | ✅ |
| 1.2 | **Keep the query string** on redirect (`build_target_url()`): raw QUERY_STRING passed through with original encoding; drops `lab_preview_*` and any key the variant permalink already has (prevents a `?page_id=` loop with plain permalinks). Applies to admin preview too. | ✅ |
| 1.3 | **Bypass page caching** (`prevent_caching()`): `DONOTCACHEPAGE` + `nocache_headers()` whenever the Original is served or redirected during an active campaign. Other pages, and the Original while inactive, stay cacheable. | ✅ |
| 1.4 | Country cookie must match `^[A-Z]{2}$`, otherwise re-resolved from the IP. | ✅ |
| 1.5 | Removed the `wp_logout` hook that reset the A/B cookie. | ✅ |

Tests: unit 40 pass (13 new); e2e 19 pass (3 new). The new unit tests were also run against the pre-fix code: 9 fail there, confirming they catch the bugs.

Still on the admin (Phase 5 health check): a cache that serves the page *before* WordPress loads (e.g. Cloudflare "Cache Everything", Varnish) must exclude the Original manually.

---

## Phase 2 — Accurate analytics ✅ (done 2026-12-14, v2.1.0)

Goal: the numbers can be trusted.

| # | Change | Status |
|---|---|---|
| 2.1 | **Visitor ID**: assignment cookie is now `a.<16 hex>`; analytics hashes that ID with the site salt. Legacy `a`/`b` cookies keep the IP+UA identity until they expire, so old assignments and new conversions still match. Geo mode now writes the cookie *before* recording (it was the other way round). | ✅ |
| 2.2 | **Bot filter** (`LABT_Analytics::is_bot()`, filter `labt_is_bot`): crawlers, link previewers, monitors, scripts, headless browsers, empty UA. **Deviation from plan:** bots are still *redirected* (Google's A/B-testing guidance: show bots what users see; skipping them could look like cloaking) — they are only excluded from analytics. In-app browsers (LinkedIn, Facebook, Instagram, Pinterest) and the CUBOT phone brand count as humans. | ✅ |
| 2.3 | **Cohort stats**: visitors assigned in the window + how many of them converted (LEFT JOIN). Rate can no longer exceed 100%. | ✅ |
| 2.4 | Conversion requires a recorded assignment for the same visitor + campaign. | ✅ |

Tests: unit 75 pass (35 new; analytics now runs the REAL `LABT_Analytics` on an in-memory SQLite `$wpdb`). Against the pre-Phase-2 code, 21 of them fail. e2e 25 pass (6 new, incl. the cohort JOIN on real MySQL with a temporary thank-you page).

---

## Phase 3 — Campaigns foundation ✅ (done 2026-12-14, v2.2.0)

Goal: every test becomes a record with its own data. Unlocks history and the dashboard and stops stats mixing between runs.

### Data model (schema version 2.0) ✅

- `{prefix}landing_ab_campaigns`: id, name, status (draft | running | stopped | archived), the three page IDs, method, countries_a/b (JSON), **cookie_key**, started_at, ended_at, winner, notes, final_stats (JSON), created_at, updated_at.
- Events: `campaign_id` + indexes `campaign_stats (campaign_id, event_type, variant)` and `visitor_cmp (visitor_hash, campaign_id)`. Variant `o` = geo visitor left on the Original (unlisted or unlocated country).
- New class `LABT_Campaigns` (records, lifecycle, migration). The settings option stays the fast runtime mirror of the current campaign (`campaign_id`, `cookie_key`, `campaign_name`, `campaign_active`) so the front end never queries the campaigns table.

### Migration ✅

- [x] Current settings → campaign "Test on {page}": running if it was active, stopped (results frozen) if it has data, else draft. `started_at` = first event.
- [x] Other Original pages' events → archived "Legacy test — {page}" each.
- [x] Every event gets its `campaign_id`; nothing deleted; totals identical.
- [x] Idempotent; protected by an upgrade lock (stale after 5 min).
- [x] **Deviation:** runs on `init` (first request of any kind), not `admin_init`, so a running test keeps recording without waiting for an admin to log in.
- [x] **Addition:** the migrated campaign keeps `cookie_key` = Original page ID, so visitors of a running test keep their variant across the upgrade. New campaigns use `c{id}`.

### Behaviour ✅

- [x] Cookies keyed by campaign (`landing_ab_assign_c{id}` etc.).
- [x] Changing pages / method / (geo) countries of a running test: inline choice "start a new test (default)" or "keep collecting". Renaming alone doesn't count; country order doesn't count; countries don't count in random mode.
- [x] Stop freezes results; Start after Stop = new campaign; a stopped test is never edited except its name.
- [x] A running test whose page became unpublished is stopped on the next save.
- [x] Only a running test records conversions.
- [x] Analytics, CSV export and "Clear stats" are per campaign.
- [x] Settings: **Test name** field; header has status badge + Save + one Start/Stop control (the Active switch and the bottom button are gone). Stop asks for confirmation.
- [x] `uninstall.php` drops the campaigns table.

Tests:
- unit 102 pass (27 new), running the REAL Settings + Campaigns + Activator code on SQLite. Mutation check: 7 deliberate bugs (lifecycle, freezing, migration links/cookie key, lock, restart, dedup scope) each make tests fail.
- `tests/e2e-migration.sh` (new): backs up MySQL, recreates the true 2.1 schema with a running test + events on two pages, lets ONE anonymous front-end request upgrade it, checks 13 things (totals identical, no orphans, legacy cookie keeps its variant, re-run creates nothing, lock released), restores the backup.
- `tests/e2e.sh` 28 pass (3 new: start→change→stop round-trip on MySQL, Settings and Analytics screens render with no PHP notices). Now snapshots and restores campaign rows; site data verified identical before/after.

Not automated: the JavaScript that reveals the "new test / keep collecting" choice (syntax-checked only) — worth one manual look in the browser.

---

## Phase 4 — Test history ✅ (done 2026-12-14, v2.3.0)

Goal: see everything you have tested and what won.

- [x] New submenu **History**: Name (+ status, method, "on Settings" tag) · Pages · Dates (with length in days) · Visitors · CR A / CR B (winner starred) · Winner (+ notes excerpt). Running first, then newest. Empty state links to Settings.
- [x] Detail page: setup, A/B stat cards from `final_stats` once stopped (late events can't change them), live while running/draft; geo "stayed on the Original" count.
- [x] **Stop dialog** (`<dialog>`, falls back to confirm()): final numbers + winner (A / B / no clear winner / decide later) + optional note. Empty note never wipes notes written earlier.
- [x] Outcome form on the detail page: winner, notes, rename (renaming the current test updates Settings).
- [x] **Duplicate** → new draft with the same setup (own cookie key, no data) loaded into Settings. Refused while another test is running, since Settings can show only one test.
- [x] **Archive / Restore**, and **Delete this test** (test + its events only) on the detail page; both refused while running. Archiving or deleting the test shown on Settings detaches it (next Save starts a fresh draft). Page-wide "Clear stats" removed.
- [x] CSV export per test (`&campaign=<id>`, file name includes the ID).

Tests:
- unit 122 pass (20 new in `tests/test-history.php`). Mutation check: 7 deliberate bugs (results not frozen, delete while running, delete leaving events, no detach, winner dropped on stop, duplicate while running, wrong order) each caught.
- e2e 35 pass (7 new): the real admin-post handlers with nonces on MySQL (Stop form with winner, History save/duplicate/delete), Stop dialog present while running, History list + detail render without PHP notices, per-test export rows. The empty-notes rule, which unit tests can't reach, is caught by e2e (mutation-checked). Live data fingerprint identical before/after.

Not automated: how the screens look and the dialog opening in a real browser — worth one manual look.

---

## Phase 5 — Dashboard ✖ (dropped 2026-12-14)

Built partly, then removed at the owner's request before anything was committed. Analytics + History cover "what is running and how it did". The preview tools stay on Settings.

---

## Phase 6 — Settings & everyday UX polish ✅ (done 2026-12-14, v2.4.0)

Built on Phase 4 (Phase 5 dropped).

| # | Change | Result |
|---|---|---|
| 6.1 | Settings in 3 steps: **1. Pages → 2. Who sees which version → 3. Count conversions** | ✅ Countries moved from the variant cards into step 2 (`partial-variant-countries.php`). |
| 6.2 | Conversion box: shortcode + Copy + where it was found | ✅ `LABT_Settings::conversion_pages()` searches published content; says that widgets/templates can't be seen. Copy falls back to selecting the text on http:// admin. |
| 6.3 | Proxy under "Advanced", geo only, plain wording | ✅ `<details>`, opened automatically when a proxy is set. |
| 6.4 | Apply winner | ✅ `LABT_Winner`, own option `landing_ab_test_winner` (Settings saves can't touch it). Only while no test runs; 302; no cookies; nothing recorded; not cacheable. From the Stop dialog (checkbox) or History detail; starting any test or deleting that test switches it off. |
| 6.5 | Admin bar on test pages | ✅ `LABT_Admin_Bar`: version being viewed, Preview A/B, Results, Settings; winner mode shown on the winning page. "dashboard" link → Analytics (Phase 5 dropped). |
| 6.6 | Plain language + help tips | ✅ Settings, tools, summary, History, notices; `LABT_Settings::help_tip()` (hover/focus, accessible name). |
| 6.7 | Analytics defaults to whole test | ✅ Also the CSV default. |
| 6.8 | Searchable page picker | ✅ Filter box above dropdowns with ≥ 15 entries (keeps the selected page); page query skips meta/term caches. |

Also: header accent bar restyled (rotated) per owner's CSS.

Tests: unit 135 (13 new in `tests/test-polish.php`); mutation check: 9 deliberate bugs (winner kept on start, winner on every page, cacheable, apply without winner / while running, Stop ignores apply, delete keeps winner, admin bar `is_page(0)`, drafts counted as conversion page) all caught. e2e 41 (6 new: 3 steps + thank-you page detected, Analytics default, winner redirect with query string, winner page untouched, no cookie / nothing recorded, new test switches winner off); live data identical before/after.

Not automated: the look of the new layout, the help tips, Copy button and page filter in a real browser.

---

## Phase 7 — SEO, GeoIP maintenance, release ✅ (done 2026-12-14, v2.5.0)

| # | Change | Result |
|---|---|---|
| 7.1 | Canonical on variants → Original while a test runs | ✅ `LABT_SEO`: filters core `get_canonical_url` plus Yoast, Rank Math, AIOSEO and The SEO Framework (each outputs one tag, so we filter theirs rather than add a second). SEOPress not covered — its canonical filter could not be confirmed from documentation. Only changes the page actually being viewed; untouched when no test runs. |
| 7.2 | Cloudflare `CF-IPCountry` | ✅ `LABT_Geo::resolve_country()`: header used only when trusted proxy = Cloudflare; must be two letters A–Z; `XX` (unknown) and `T1` (Tor) ignored → falls back to the IP lookup. |
| 7.3 | Optional weekly GeoIP updates | ✅ `LABT_GeoIP_Updater`: opt-in (MaxMind account ID + licence key in step 2 → "Country database"); weekly WP-Cron `labt_geoip_update`; Basic auth on the permalink URL (no key in query strings); SHA-256 verified; unpacked with PharData; opened with the MaxMind reader and must be a *Country* DB that answers; atomic rename into `uploads/labt-geoip/` (with `index.php` + `.htaccess`). Any failure keeps the current DB; a broken downloaded file falls back to the bundled one. Key never printed back. Deactivation clears the cron event. **Licence: see below.** |
| 7.4 | Privacy | ✅ `wp_add_privacy_policy_content` text; readme cookie table (names, purpose, lifetime). |
| 7.5 | Readme | ✅ Tested up to 7.2; description, install, FAQ rewritten for the current screens; 2.5.0 changelog; upgrade notice mentions the 2.2 schema migration. |
| 7.6 | Final pass | ✅ PHPCompatibilityWP 7.3+: clean. WPCS: all security / SQL / i18n sniffs clean (remaining: comment punctuation & whitespace style only). Unit tests 149/149 on PHP 8.4 and 8.1; mutation checks 10/10; e2e 47/47 with live data unchanged; uninstall test; JS syntax. ⚠ Plugin Check **not run** (installing it on the Local site was not permitted in this session). |

**GeoLite2 licence — resolved in Phase 8:** the bundled database was switched to DB-IP Lite (CC BY 4.0), which allows redistribution with credit. The MaxMind-key updater described in 7.3 was replaced by DB-IP's monthly release (no key).

---

## Phase 8 — Open country data ✅ (done 2026-12-14, v2.6.0)

Replaces the MaxMind GeoLite2 database (redistribution restricted by its EULA) with DB-IP's free "IP to Country Lite".

| # | Change | Result |
|---|---|---|
| 8.1 | Bundled database | ✅ `vendor/dbip-country-lite.mmdb`, December 2026 release, unmodified; SHA-1 `4b021e5c…` matches DB-IP's published checksum. 8.4 MB (GeoLite2 was 9.6 MB). Same .mmdb format and GeoIP2 country layout, so `LABT_Geo` reads it with the existing library — only the path changed. Licence note in `vendor/dbip-country-lite-LICENSE.txt`. |
| 8.2 | Updater | ✅ `LABT_GeoIP_Updater` now fetches `https://download.db-ip.com/free/dbip-country-lite-YYYY-MM.mmdb.gz` (no account). One checkbox in step 2 → Country database, off by default. Weekly check; only downloads a release newer than the one in use (≤ 1 download a month); this month's 404 → last month's. gzip CRC + reader validation (Country type, two-letter answer for a known address); atomic swap; bundled fallback. MaxMind credential fields removed. |
| 8.3 | Attribution | ✅ "IP geolocation by DB-IP (CC BY 4.0)" on Test Setup (Country database section) and in the readme. |
| 8.4 | Tests | ✅ Unit 152/152 (PHP 8.4 + 8.1) incl. a tiny .mmdb builder for wrong-kind databases; mutation checks 10/11 caught (the survivor is the plugin's own Country-type check, which the reader library also enforces); e2e 48/48 with live data, update option and cron unchanged; a real download through WordPress's HTTP client on the Local site matched DB-IP's checksum and passed validation. |

Data note: IPv6 test address `2001:4860:4860::8888` (Google anycast DNS) is CA in DB-IP vs US in GeoLite2; tests now use `2001:200::1` (JP) and `2a01:4f8::1` (DE).

---

## Phase 9 — Analytics: answer the question ✅ (done 2026-12-14, v2.7.0)

From the Analytics audit (batch 1 of 3; batch 2 = Phase 10, batch 3 = Phase 11).

| # | Change | Result |
|---|---|---|
| 9.1 | Verdict | ✅ `LABT_Results::verdict()`: two-proportion z-test (pooled), confidence = (1 − p two-sided) × 100, winner at ≥ 95%; nothing called below 100 visitors per version or 10 conversions; relative lift; shown as "94%" / ">99%" (never rounds up). Panel states: too early / no difference / ahead, not certain / winning (won, when stopped). Leader card tagged "Ahead". |
| 9.2 | States | ✅ Not started (link to start), running with no visitors (link to Original), stopped before anyone visited, everyone stayed on the Original (with local-testing tip). "Running" follows the on/off switch the redirect obeys; the record tells draft from stopped. |
| 9.3 | Timeline | ✅ "Started … · running for …" / "Ran … to … (…)". |
| 9.4 | Stayed on the Original | ✅ Count + share, for country tests. |
| 9.5 | Shortcode warning | ✅ Same detection as Test Setup; `labt_conversion_shortcode_detected` filter for widget/template placements. |
| 9.6 | Uneven split | ✅ `LABT_Results::split_check()`: random tests, ≥ 200 visitors, flagged only at p < 0.001. |
| 9.7 | Stopped tests | ✅ Always whole test; range selector hidden. |
| also | Copy | ✅ No em/en dashes in any plugin copy or the readme (user request); empty values show "-". Stat-card top strips removed (user request). |

Tests: unit 161/161 (PHP 8.4 + 8.1; hand-worked z-test values); mutation checks 10/10; e2e 54/54 with synthetic events on throwaway tests, live data and pages unchanged.

---

## Phase 14 — Performance and footprint ✅ (done 2026-12-14, v2.10.0)

| # | Change | Result |
|---|---|---|
| 14.1 | Library: `geoip2/geoip2` → `maxmind-db/reader` only | ✅ Found while doing it: geoip2 3.3 (and web-service-common) require PHP 8.1, and Composer's `platform_check.php` made the whole site fatal on PHP 7.3 to 8.0 (reproduced on PHP 7.3.5) despite `Requires PHP: 7.3`. Now `maxmind-db/reader` 1.15 (PHP 7.2+); `composer.json` pins `platform.php` 7.3.0 and sets `platform-check: false` (WordPress gates PHP via the header). `LABT_Geo::country_in()` is the one lookup. 22,008 sample lookups byte-identical (old vs new, and on PHP 7.3), ~33% faster. Library code 570 KB → 180 KB (101 KB in the zip). |
| 14.2 | Events indexes 5 → 2 (schema 2.1) | ✅ `campaign_time (campaign_id, event_type, created_at)` + `visitor_cmp`. `LABT_Activator::drop_unused_indexes()` removes `campaign_stats`, `campaign_event`, `created_at`, `visitor_campaign` (dbDelta never drops). Benchmark, 300k rows MySQL 8: bulk load 8.1 → 4.1 s, 3,000 visits 0.60 → 0.46 s, delete a test 3.3 → 1.5 s, 7-day stats 0.21 → 0.14 s, 7-day CSV 0.17 → 0.07 s, whole-test stats/trend unchanged (table scan either way). |
| 14.3 | Release zip | ✅ `.distignore` drops the reader's C-extension sources, README, CHANGELOG, package.xml: 56 files. |
| 14.4 | Translations | ✅ `load_plugin_textdomain()`, `LABT_TEXT_DOMAIN` and the `Domain Path` header (no `languages/` folder) removed; language packs load just in time since WP 4.6. |

Tests: unit 177/177 (PHP 8.4 + 8.1; PHP 7.3: all 45 PHP files lint, lookups identical; Local's 7.3 has no pdo_sqlite for the harness); mutation checks 2/2; e2e 61/61 incl. the live 2.0 → 2.1 upgrade, events compared row by row; migration e2e 14/14 (1.x → 2.1, full backup and restore); admin HTML identical to Phase 13.

---

## Phase 13 — Readability ✅ (done 2026-12-14, v2.9.2)

No behaviour change: the rendered HTML of all four admin screens is byte-identical (whitespace-normalised) to Phase 12.

| # | Change | Result |
|---|---|---|
| 13.1 | Split `LABT_Settings` (1,093 lines) | ✅ Save / Start / Stop and Reset my cookies moved to `LABT_Setup_Form` (`class-labt-setup-form.php`); `LABT_Settings` keeps the menu, screen and option (766 lines). |
| 13.2 | `handle_save_settings` (111 lines) | ✅ `handle_save()` reads the form through `read_setup()`, `read_toggle()`, `read_change_mode()`, `read_stop_details()`, `apply_country_database()`. |
| 13.3 | `apply_campaign_changes` (76 lines, 23 branches) | ✅ `change_running_test()` (+ `stop_running_test()`), `change_idle_test()`, `save_as_current()`. |
| 13.4 | `sanitize_options` (131 lines, 29 branches) | ✅ `cast_options()` → `reset_unpublished_pages()` → `refuse_invalid_start()` → country filter → `warn_country_overlap()`. |
| 13.5 | `choose_variant_by_geo` (96 lines) | ✅ `cached_country()`, `variant_for_country()`, `remember_variant()`. |
| 13.6 | `LABT_History::perform` (80 lines) | ✅ Each case returns `result()`; `save_result()` extracted. |
| 13.7 | Duplication | ✅ `labt_verify_request()` (includes/functions.php) replaces 5 copies of the capability + nonce check; `uninstall.php` calls `LABT_GeoIP_Updater::delete_files()`; `label_for_page()` / `page_link()` share `page_target()`. |
| 13.8 | Dead code | ✅ Legacy `handle_toggle_campaign` (admin_post_landing_ab_test_toggle) removed: nothing posts to it and a saved form's nonce expires within a day. |
| 13.9 | Ruleset | ✅ `phpcs.xml.dist`: WordPress-Extra + Docs + PHPCompatibilityWP 7.3+, text domain, `labt_verify_request` as the nonce check. A plain `phpcs` is clean. |

Tests: unit 176/176 (PHP 8.4 + 8.1), 5 new (input rules, overlap warning, option repair, malformed preview country); 26 mutation checks on the moved code, all caught (6 gaps found and closed); e2e 59/59, live data unchanged.

---

## Phase 12 — Fix and standards ✅ (done 2026-12-14, v2.9.1)

From the code audit of 2026-12-14 (bug, standards, performance, readability; phases 12 to 14).

| # | Change | Result |
|---|---|---|
| 12.1 | Bug: monthly update lost after reactivation | ✅ `LABT_GeoIP_Updater::ensure_schedule()` runs on activation; the Test Setup save always applies the switch (also repairs a missing schedule). |
| 12.2 | Redirect hardening | ✅ One `LABT_Redirector::redirect()`: `wp_validate_redirect()` first (foreign host = no redirect, not wp-admin), then `wp_safe_redirect( …, 302, 'Landing A/B Test' )`. |
| 12.3 | WordPress Coding Standards | ✅ WordPress-Extra + WordPress-Docs: 348 → 0. phpcbf for spacing/alignment; class docblocks; comment punctuation; `$do`/`$class`/`$names` renamed; scoped `phpcs:disable … --` reasons for read-only admin GET params and the php://output CSV stream. |
| 12.4 | Templates | ✅ Export link built by `LABT_Analytics::export_url()` (was duplicated inline on two screens); mangled block comments rewritten; rendered HTML of all four screens byte-identical (whitespace-normalised) before and after. |
| 12.5 | Stale text | ✅ "Current configuration" → "Saved setup", dashboard references removed, CSS header updated. |
| 12.6 | CSS | ✅ Unused `.lab-toggle*` rules removed (76 lines); indentation unified to tabs. |

Run the standards check: `phpcs --standard=WordPress-Extra,WordPress-Docs --extensions=php landing-ab-test.php uninstall.php includes views`.

Tests: unit 171/171 (PHP 8.4 + 8.1); mutation checks 2/2 (schedule restore, host check); e2e 58/58 incl. the real activation hook, live data and schedule unchanged.

---

## Phase 11 — Analytics: polish ✅ (done 2026-12-14, v2.9.0)

| # | Change | Result |
|---|---|---|
| 11.1 | Variant B colour | ✅ `#d63638` (red, reads as "losing", clashes with error notices) → `#b35000` orange; 5.17:1 on white, same as A's blue. Red stays for errors and the danger zone only. |
| 11.2 | Time range | ✅ `select[data-lab-autosubmit]` in `admin.js`: submits on change and hides the form's button; without JS the button still works. |
| 11.3 | Page labels | ✅ `LABT_Settings::page_link()`: title linked, new tab, screen-reader note; replaces the spelled-out URL on Analytics and History cards. |
| 11.4 | Export label | ✅ "Export raw data (CSV)" on Analytics and History. |
| 11.5 | Headings | ✅ Analytics: h1 > h2 (result, results by version (screen-reader only), day by day, by country) > h3 cards. History nests the result panel under "Results" as h3 (`$lab_verdict_tag`). |

Tests: unit 168/168 (PHP 8.4 + 8.1); mutation checks 3/3; e2e 57/57, live data unchanged; auto-submit checked in headless Chrome; visual check of the new colour.

---

## Phase 10 — Analytics: detail ✅ (done 2026-12-14, v2.8.0)

| # | Change | Result |
|---|---|---|
| 10.1 | Trend | ✅ `LABT_Analytics::get_trend()`: cohort counting like `get_stats()`, rate so far per day (last row = overall rate), site-timezone days via UTC-hour buckets (portable SQL), gaps included, rows up to today while running, weekly (Monday) above 62 days. |
| 10.2 | Countries | ✅ `LABT_Analytics::get_countries()`: visitors, destinations (a/b/o, mixed when lists changed mid-test), conversions; most visitors first, "Not located" last. Original rows show "-" (they can't convert). |
| 10.3 | Shared templates | ✅ `partial-verdict.php`, `partial-trend.php`, `partial-countries.php` on Analytics and History detail (History gains the result panel and "Ahead" tag). |
| 10.4 | Dates | ✅ `wp_date()` / `wp_timezone()` → requires WordPress 5.3. |

Tests: unit 167/167 (PHP 8.4 + 8.1); mutation checks 8/8; e2e 56/56, live data unchanged; visual check via headless Chrome with WordPress admin CSS.

---

## Cross-reference to audit findings

| Audit item | Phase |
|---|---|
| Home Page redirects every page | 1.1 |
| Query string lost | 1.2 |
| Page caching | 1.3 |
| Visitors merged (IP+UA) | 2.1 |
| Bots counted | 2.2 |
| Restart / mode switch mixes data | 3 |
| No significance check | 5 ✖ (dropped — not built) |
| CR > 100% with date filter | 2.3 / 6.7 |
| Canonical on variants | 7.1 |
| Logout resets bucket | 1.5 |
| GeoIP staleness / licence | 7.2, 7.3, 8 (DB-IP Lite, CC BY 4.0) |
| Readme "Tested up to" | 7.5 |
| Country cookie validation | 1.4 |
| UX: two on/off controls | 3 |
| UX: conversion tracking hidden | 6.2 |
| UX: no test name | 3 |
| UX: proxy setting confusing | 6.3 |
| UX: country data unused | 5 ✖ (partly: History shows "stayed on the Original") |
| UX: unlisted visitors not counted | 3 |
| UX: no winner action | 4, 6.4 |
| UX: date filter | 6.7 |
| UX: no front-end indicator | 6.5 |
| UX: admin tools buried | 6.5 (admin-bar menu) |
| UX: technical copy | 6.6 |
| History of past tests | 4 |
| Dashboard | 5 ✖ (dropped) |
