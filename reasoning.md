# Landing A/B Test — reasoning & handover notes

Context dump for the next person (or AI) picking up this codebase.
Current version: **2.0.1** — refactored and feature-complete, not yet
submitted to the WordPress.org plugin directory.

Read §5 (frozen identifiers) and §6 (deliberate tradeoffs) **before**
changing anything. They explain things that look like bugs but aren't.

---
## Planed Task

This UX improvement plan

- **Dashboard** A intro page where use see at glacé what is running, all the status. So besides the Setting page and Analytics page, here will Dashboard page added for this.

- **UX Improvement:** The setting page UX and UI need major improvement, that includes the save and active toggle button and the title border need to be removed. Need to update the media, like cover, logo and screenshots of the plugin.

---

## 1. What this plugin does

A single-landing-page A/B testing tool for WordPress. Admin picks:

- One **Original** page.
- Two **Variant** pages (A and B).
- A **redirection method**: Random (sticky 50/50 via cookie) or
  Geo Location (country, resolved by bundled MaxMind GeoLite2).

Visitors to Original get a 302 to A or B. Analytics event rows are
written to a custom table; conversions are tracked via the
`[landing_ab_conversion]` shortcode on a thank-you page.

Admin UI lives at **wp-admin → Landing A/B Test** with two submenus:
Settings and Analytics.

---

## 2. Starting state (pre-refactor, v1.2.0)

Everything lived in a single ~640-line `landing-ab-test.php`:

- One class `Landing_AB_Test_Plugin` doing menus, options, sanitize,
  save handlers, render HTML, template_redirect, cookies, geo lookup,
  country data — all mixed together.
- ~60-country hardcoded array inside the class.
- No analytics. (A plugin called "A/B Test" with no stats.)
- Silent failures: `campaign_active` could flip back to 0 with no notice.
- Trusted every proxy header unconditionally → IP spoofing via
  `X-Forwarded-For`.
- Version drift: plugin header said 1.1.0, readme Stable tag said 1.2.0.
- No `Text Domain`, no `Requires PHP`, no i18n.
- Dead files (`index.js`, `package.json`), `.idea/` tracked in git.
- `assets/css/admin.css` enqueued but never actually created.

See the Phase 0 audit in the chat log (if available) for the full
20-point list.

---

## 3. Current structure

```
landing-ab-test.php             bootstrap: constants, autoload, requires, boot
uninstall.php                   DROP TABLE + delete_option on Delete
LICENSE                         GPLv2 full text
readme.txt                      Stable tag 2.0.1
.wordpress-org/README.txt       Required graphic-asset checklist
.gitignore                      Ignores .idea/.vscode/.claude/node_modules/
includes/
  class-labt-plugin.php         Orchestrator — wires each class's hooks
  class-labt-settings.php       Admin menu, options, save/toggle/reset handlers,
                                render callbacks, enqueues
  class-labt-redirector.php     template_redirect + variant picker + cookies
                                + admin preview short-circuits
  class-labt-geo.php            IP detection + MaxMind lookup (static-cached)
  class-labt-activator.php      dbDelta installer + schema version tracking
  class-labt-analytics.php      Event recording, stats, CSV export,
                                conversion shortcode, clear handler
  countries.php                 Full ISO 3166-1 list + labt_country_list filter
views/admin/
  settings-page.php             Main settings form
  partial-variant-card.php      Reusable A/B card (included twice)
  partial-config-summary.php    "Current configuration" card
  partial-variant-stat-card.php Analytics stat card (A/B)
  analytics-page.php            Analytics dashboard
assets/
  css/admin.css                 All admin CSS (settings + analytics + tools)
  js/admin.js                   Vanilla JS: country picker, live chip,
                                duplicate warning, preview link builders
vendor/                         Composer: geoip2/geoip2 + GeoLite2 DB
languages/                      Empty; ready for a .pot file
```

### Class responsibilities at a glance

- `LABT_Plugin::boot()` — the only call in the bootstrap. Registers
  i18n `init` hook, then each feature class registers its own hooks.
- `LABT_Settings` — everything wp-admin (menus, options, save,
  toggle, reset-cookies, render callbacks, enqueues).
- `LABT_Redirector` — everything frontend (template_redirect dispatch,
  random/geo selection, cookie I/O, admin preview short-circuits).
- `LABT_Geo` — IP resolution + MaxMind lookup. **Stateless, no hooks.**
- `LABT_Activator` — table create/upgrade (dbDelta). Called from
  `register_activation_hook` AND `admin_init` (safety net).
- `LABT_Analytics` — event insert, stats query, CSV export, shortcode,
  clear-stats handler, analytics page renderer.

Hooks registration is distributed: each class owns a `register_hooks()`
static method. `LABT_Plugin::boot()` just calls them in order.

### DB schema

Single custom table: `{prefix}landing_ab_events`.

```sql
id                BIGINT UNSIGNED auto-increment PK
event_type        VARCHAR(20)     'assignment' or 'conversion'
variant           CHAR(1)         'a' or 'b'
original_page_id  BIGINT UNSIGNED campaign scope
visitor_hash      CHAR(40)        sha1(ip + ua + wp_salt('auth'))
country           CHAR(2) NULL    ISO code (geo mode only)
created_at        DATETIME        UTC

KEY campaign_event   (original_page_id, event_type, variant)
KEY created_at       (created_at)
KEY visitor_campaign (visitor_hash, original_page_id)
```

Schema version is stored in `landing_ab_test_schema_version` option
(`LABT_Activator::SCHEMA_VERSION`, currently `'1.0'`). Bump that when
the table shape changes — dbDelta picks it up on the next admin pageview.

---

## 4. Phase-by-phase log

The refactor was delivered in seven phases. Each is a shippable unit.

### Phase 1 — Refactor + hygiene (no behavior change)

Split the monolith; added `Text Domain`, `Requires PHP`; wrapped every
user-facing string in `__()`/`esc_html__()`; `wp_unslash()` on every
superglobal; `defined('ABSPATH')` guard in every PHP file;
`filemtime()` cache-busting; deleted `index.js` / `package.json`.

**Key decisions**:

- **`LABT_` prefix over PHP namespaces.** Namespaces complicate WP hook
  callbacks (need fully-qualified strings) and are overkill for a
  single-feature plugin. The prefix keeps file layout flat and
  callbacks simple.
- **One class per concern.** `LABT_Settings` for admin, `LABT_Redirector`
  for frontend, `LABT_Geo` for IP/country, `LABT_Activator` for schema.
- **Views as dumb PHP partials.** No logic in templates beyond
  `esc_html(…)`. Data is assembled in the class method, then
  `require` loads the view with the variables in scope.
- **Each class registers its own hooks** (`register_hooks()` static).
  Makes it obvious what each class reacts to; one place to turn
  a feature off for debugging.

### Phase 2 — Full ISO country list

Replaced the 60-entry subset with ~249 ISO 3166-1 alpha-2 codes,
grouped by UN subregion, alphabetised within each subregion.
Added `labt_country_list` filter.

**Key decisions**:

- **Kosovo (XK) omitted.** Not official ISO. Docblock tells
  maintainers how to add it via the filter if needed.
- **Grouping by region, not strictly alphabetical.** A flat 249-item
  dropdown is hostile; region grouping is scannable.
- **Phase 2 doesn't touch anything but data.** Keeps the blast radius
  small.

### Phase 3 — UX pass

Vanilla JS country picker (searchable, chip-style, "+N more" collapse);
pure-CSS `:has()` to hide country fields in Random mode; live
permalink chip; inline duplicate warning; Method dropdown moved
**above** the variant cards.

**Key decisions**:

- **Vanilla JS, no library.** Directory guideline #8 forbids CDN
  loading; shipping Select2 locally was ~25 kB for a UX delta we could
  get with ~400 lines of our own JS, and we keep the "no dependencies"
  story clean.
- **Progressive enhancement.** The native `<select multiple>` stays
  in the DOM, visually hidden. If JS fails, the listbox still works
  and the form still submits.
- **CSS `:has()` for conditional reveal.** Supported everywhere since
  2023; eliminates a JS roundtrip for a pure display concern.
- **Duplicate warning is client-side only.** Server still validates
  on save (Phase 4); this is a courtesy to catch it earlier.

### Phase 4 — Security + correctness

Trusted-proxy admin setting (default `'direct'`); Original page now
validated same as A/B; silent `campaign_active = 0` failures replaced
with `add_settings_error()` notices; overlap A ∩ B warning; static
Reader cache in `LABT_Geo`.

**Key decisions — important**:

- **Default to `'direct'` for trusted proxy.** This is a **BREAKING
  CHANGE** for existing installs behind Cloudflare / nginx / LB that
  relied on auto-detection. Called out prominently in the changelog
  and the 2.0.0 Upgrade Notice. The fix for a real security issue
  outweighs the upgrade friction.
- **"A wins ties" for country overlap.** The admin UI warns at save;
  runtime behaviour is deterministic (`in_array` checks A first). A
  more complex "equal split" would need per-visitor tiebreaking that
  doesn't produce value.
- **Settings errors persisted via `set_transient('settings_errors')`.**
  Our forms post to `admin-post.php`, not `options.php`, so the
  built-in Settings API transient persistence doesn't kick in.
  `persist_admin_notices()` wraps the pattern.

### Phase 5 — Analytics

Custom table via `dbDelta`; `record_assignment()` on first bucketing;
`[landing_ab_conversion]` shortcode; new Analytics submenu with 7/30/
all-time filter and per-variant visits/conversions/CR; CSV export.

**Key decisions**:

- **No raw IPs stored.** Visitor identity = SHA-1 of IP + UA + wp_salt.
  Opaque, per-site, non-reversible even with a DB dump.
- **Dedup is per-visitor per-campaign.** The `visitor_campaign` index
  on the events table keeps the pre-insert SELECT fast. A 1-hour
  dedup cookie avoids even the SELECT on refreshes.
- **UTC timestamps.** `current_time('mysql', true)`. Admin page formats
  in local time if we ever want to; the DB is unambiguous.
- **Conversion is a shortcode, not a REST endpoint.** Admins who can
  edit pages can already use shortcodes; REST would add surface area
  for no gain (no mobile client, no SPA).
- **Fail-silent philosophy.** Any analytics error drops the row and
  returns — redirects and shortcode output never depend on DB success.

### Phase 6 — Admin tools

`?lab_preview_variant=a|b` and `?lab_preview_country=XX` query args
(admin-only, no cookies, no analytics); "Reset my cookies" button;
"Clear stats for this campaign" danger-zone button.

**Key decisions**:

- **Preview args gated on `current_user_can('manage_options')`.**
  Non-admins passing the query param is silently ignored. Preview
  requests never set cookies and never record events.
- **Clear stats scoped to current `original_page_id`.** We NEVER
  TRUNCATE the whole table from here. Admins can switch Original and
  their old stats are still intact.
- **Three protection layers on clear-stats.** Capability + nonce + JS
  confirm. The JS confirm is UX; the two server checks are the real
  defence.

### Phase 7 — Submission prep

`uninstall.php`; LICENSE bundled; readme polished; version → 2.0.0;
`.wordpress-org/` folder with graphic-asset checklist.

---

## 5. Frozen identifiers — DO NOT rename

Changing any of these breaks existing installs on upgrade. If a rename
is truly needed, write an upgrade routine that copies the old key /
cookie into the new one on `maybe_install()`.

| Kind | Name | Why frozen |
|---|---|---|
| Option | `landing_ab_test_options` | Stored settings |
| Option | `landing_ab_test_schema_version` | Install marker |
| Nonce | `landing_ab_test_nonce_action` | Save + toggle + reset forms |
| Nonce | `landing_ab_test_clear_stats` | Clear stats form |
| Nonce | `landing_ab_test_export_csv` | Export link |
| Admin post | `landing_ab_test_save` | Form `action` field |
| Admin post | `landing_ab_test_toggle` | Form `action` field |
| Admin post | `landing_ab_test_reset_my_cookies` | Form `action` field |
| Admin post | `landing_ab_test_clear_stats` | Form `action` field |
| Admin post | `landing_ab_test_export_csv` | Link query arg |
| Cookie | `landing_ab_assign_<id>` | Sticky A/B assignment (30d) |
| Cookie | `landing_ab_country_<id>` | Cached country (6h) |
| Cookie | `landing_ab_converted_<id>` | Conversion dedup (1h) |
| Table | `{prefix}landing_ab_events` | Analytics storage |
| Shortcode | `[landing_ab_conversion]` | Admin has it pasted on live pages |
| Page slug | `landing-ab-test-settings` | Bookmarks, URL muscle memory |
| Page slug | `landing-ab-test-analytics` | Bookmarks |

---

## 6. Deliberate tradeoffs — NOT bugs

Things that look like oversights but are intentional. Don't "fix" them
without discussing.

- **Trusted-proxy default is `'direct'`.** Breaks geo targeting on
  proxy-fronted sites until admin configures it. Security over
  convenience.
- **`A` wins when a country is in both lists.** Warned at save; runtime
  is deterministic by design.
- **Preview mode never records analytics.** Testing traffic ≠ real
  traffic.
- **Random mode records on first bucketing; geo mode records on first
  country resolution per 6h window.** `visitor_hash` dedup in the
  `record_event()` method prevents double-counting across cookie
  expiries.
- **Country picker is bespoke vanilla JS, not Select2/Choices.** No CDN
  (guideline #8), no bundled library weight (keeps the plugin small).
- **No statistical-significance indicator.** Out of 2.0.0 scope.
- **`[landing_ab_conversion]` renders empty.** The admin wants it
  invisible — it's a tracking beacon, not a UI element.
- **`LABT_Redirector::set_cookie()` is `public`.** `LABT_Analytics`
  needs it for the conversion dedup cookie; duplicating 20 lines of
  secure-cookie flags across two classes was a worse tradeoff.
- **Country list grouped by region, not alphabetised globally.**
  Scannability > strict ordering.

---

## 7. Still to do

Nothing in this list blocks a submission *attempt*, but completing each
makes the listing look more professional.

- [ ] **Graphic assets** in `.wordpress-org/` — icon-128x128.png,
      icon-256x256.png, banner-772x250.png, banner-1544x500.png,
      screenshot-1..4.png. Spec in `.wordpress-org/README.txt`.
- [ ] **.pot file** in `languages/` — `wp i18n make-pot . languages/landing-ab-test.pot`
      from the plugin root (requires WP-CLI).
- [ ] **Final Plugin URI** in the plugin header — currently points at
      `https://github.com/ababir/Landing-A-B-Test` as a placeholder.
- [ ] **Plugin slug check** — confirm `landing-ab-test` is available
      on wordpress.org/plugins.
- [ ] **Git housekeeping** — `.idea/.gitignore` was staged at session
      start; run `git rm --cached -r .idea/` to stop tracking it.
- [ ] **Statistical significance** on the Analytics page — χ² test or
      similar. Explicitly deferred.
- [ ] **Multi-campaign** — currently one Original + two Variants at a
      time. A real multi-campaign model would need a `campaigns` table
      and UI rework.

---

## 8. Points of extension

For integrators who don't want to fork:

| Hook | Purpose |
|---|---|
| Filter `labt_country_list` | Add/remove countries in the admin picker. See `includes/countries.php`. |
| Shortcode `[landing_ab_conversion]` | Place on a thank-you page to record conversions. |
| Query args `?lab_preview_variant=a\|b`, `?lab_preview_country=XX` | Logged-in admin-only preview. |

Natural extension points inside the code:

- Add a weight slider for Random mode → `LABT_Settings::sanitize_options()`
  + new `weight_a` option + modify the `wp_rand` call in
  `LABT_Redirector::choose_variant_by_random()`.
- Add significance calculation → new method in `LABT_Analytics`,
  surfaced in `views/admin/analytics-page.php`.
- Add REST endpoint for conversions → new `LABT_Analytics::register_hooks()`
  entry, hook `rest_api_init`.

---

## 9. If something seems wrong

Common gotchas before you assume a real bug:

- **Analytics table missing.** `admin_init` should recreate it via
  `LABT_Activator::maybe_install()`. Check `landing_ab_test_schema_version`
  option — if it matches `LABT_Activator::SCHEMA_VERSION`, the check
  short-circuits. Force-reinstall by deleting that option.

- **Admin notices disappear through a redirect.** The handler needs to
  call `self::persist_admin_notices()` before `wp_safe_redirect`.
  Both save and toggle handlers already do this.

- **Geo targeting resolves everyone to the proxy's country.** Admin
  hasn't picked the right **Trusted proxy header** in Settings. Default
  is `'direct'` as of 2.0.0.

- **Preview URL opens a 404 or wrong page.** `data-original-url` is
  only populated when an Original page is saved. If the admin hasn't
  configured Original, the admin-tools section's preview blocks hide
  themselves via the `if ( $original_url && ... )` guard in
  `views/admin/settings-page.php`.

- **CSS changes don't appear.** CSS is enqueued with `filemtime()`
  version. Hard-refresh (Ctrl+F5) to bypass browser cache the first
  time — subsequent edits auto-bust.

- **New hook not firing.** Make sure the feature class's
  `register_hooks()` is called from `LABT_Plugin::boot()` in
  `includes/class-labt-plugin.php`.

---

## 10. Smoke-test sequence (end-to-end)

Takes ~5 minutes in a fresh install:

1. **Activate** → verify `{prefix}landing_ab_events` exists in the DB.
2. **Settings** → pick Original + Variant A + Variant B (three distinct
   published pages). Set method to Random. Tick Active. Save.
3. **Incognito window** → visit Original page. You're redirected to A
   or B. DB has one row with `event_type='assignment'`.
4. **Same window, same page** → no redirect loop, no new DB row.
5. **Clear cookies in that window** → visit again. Dedup by
   `visitor_hash` means no new row.
6. **Add shortcode** `[landing_ab_conversion]` to a success page, visit
   it → DB gets a `conversion` row.
7. **Refresh success page** → no duplicate conversion.
8. **Analytics page** → numbers reflect what you did. CSV export
   downloads a UTF-8 BOM'd file with your events.
9. **Flip method to Geo**, add your country to Variant A's list, use
   **Admin tools → Preview as a country → <your country>** → opens
   Original in new tab; you're redirected to A. NO analytics row
   (preview mode).
10. **Danger zone → Clear stats** → confirm → analytics now zero for
    the current campaign; events for other `original_page_id` values
    (if you had any) survive.
11. **Deactivate** → table still exists, settings still saved.
12. **Delete** → `uninstall.php` drops the table and removes options.

---

## 11. Version bump policy

The `LABT_VERSION` constant, the plugin-header `Version:` field, and
the readme `Stable tag:` line must all match (WP directory guideline
#15). When bumping, update all three plus the readme Changelog and
Upgrade Notice sections.

Recent history:

- `1.0.0` — initial release (pre-session).
- `1.1.0` — geo targeting added (pre-session).
- `1.2.0` — home URL as Original supported (pre-session).
- `2.0.0` — this refactor + analytics + security.
- `2.0.1` — settings-save, admin layout and geo-conversion bug fixes (current).

Semver note: `2.0.0` is a major bump because the Phase 4 trusted-proxy
default change is a breaking change for proxy-fronted sites.
