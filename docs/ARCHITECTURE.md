# Landing A/B Test: How the Plugin Works

Plugin version **2.0.1** · Requires WordPress 5.0+ and PHP 7.3+

This document has two parts:

- **Part 1: Plain-English guide.** It covers what the plugin does, what happens when someone
  visits your site, what happens when you change settings, and where information is kept. You
  don't need to read code for any of it.
- **Part 2: Technical reference.** It covers the diagrams, the file map and the list of every
  function. Each diagram or list starts with a short note on how to read it, so you can still
  follow along even if you never open the code.

Words in **bold** the first time they appear are explained in the [Glossary](#glossary) at the end
of Part 1.

---

# Part 1: Plain-English guide

## 1. What the plugin does, in one paragraph

You have one landing page, called the **Original**, and two alternative versions of it, called
**Variant A** and **Variant B**. When a visitor opens the Original page, the plugin quietly sends
them to A or B instead. It decides which one in one of two ways:

- **Random:** a coin flip. Half the visitors see A and half see B. Each visitor keeps seeing the
  same version for 30 days, so they don't flip back and forth.
- **Geo Location (by country):** the plugin works out which country the visitor is in and sends
  them to whichever variant you assigned that country to. Visitors from a country that isn't on
  either list simply see the Original page.

The plugin also counts how many people saw each version and how many of them **converted**
(reached your "thank you" page). It shows those numbers on an Analytics screen so you can tell
which version performs better.

## 2. A visitor's journey, step by step

Imagine a visitor named Sam clicks an ad that points at your Original page.

1. **Sam's browser asks your site for the Original page.**
2. **The plugin steps in before the page is shown.** It checks three things: whether a campaign is
   switched on, whether this is really the Original page, and whether both variants are set up. If
   any answer is no, Sam simply sees the Original page and nothing else happens.
3. **The plugin picks a variant.**
   - *Random mode:* the plugin checks Sam's browser for a small note (a **cookie**) saying "this
     person was given A" or "B". If the note is there, it reuses that choice. If not, it flips a
     coin, writes the note (valid for 30 days), and records "Sam was assigned to A" (or B) in the
     statistics.
   - *Geo mode:* the plugin looks up Sam's country from their internet address (**IP address**)
     using a country database that ships with the plugin, so no outside service is contacted. It
     remembers the country in a cookie for 6 hours so it doesn't have to look it up again on every
     click. If Sam's country is on Variant A's list, Sam goes to A. If it's on B's list, Sam goes
     to B. If it's on neither list, Sam stays on the Original page.
4. **Sam is sent to the chosen page.** This happens instantly using a **302 redirect**, which tells
   browsers and Google that the move is temporary. Your Original page's search ranking is
   therefore not harmed.
5. **Later, Sam completes the goal** (buys, signs up, and so on) and lands on your thank-you page.
   That page contains a small invisible tag, the **shortcode** `[landing_ab_conversion]`.
6. **The tag records a conversion.** It reads Sam's "A or B" note and records "a visitor from
   Variant A converted." It also writes a 1-hour note so that refreshing the thank-you page doesn't
   count Sam twice.

**Privacy:** the plugin never stores Sam's IP address. It stores a scrambled fingerprint (a
**hash**) made from the IP address, the browser type and a secret unique to your site. The
fingerprint is only used to avoid counting the same person twice. Nobody can turn it back into an
IP address.

## 3. What happens on the admin side (you, in wp-admin)

In the WordPress dashboard, the menu item **Landing A/B Test** has two screens.

**Settings screen.** This is where you:

- choose the Original page, Variant A and Variant B (from your published pages)
- choose the method (Random or Geo Location)
- for Geo mode, pick which countries go to A and which go to B (a searchable picker)
- choose the **Trusted proxy header**. This tells the plugin how your hosting passes on the
  visitor's real IP address. Leave it on "Direct" unless your site sits behind a service such as
  Cloudflare.
- switch the campaign on or off
- use the **Admin tools**:
  - "Preview as Variant A/B" and "Preview as a country" let you see what a visitor would see. These
    previews never affect your statistics.
  - "Reset my cookies" clears your own browser's notes so you can test again from scratch.

When you click **Save**, the plugin checks your choices before storing them:

- All three pages must still be published.
- All three must be different pages before the campaign can be switched on.
- The only countries accepted are real ones from its list.
- If a country is on both lists, you get a warning and Variant A wins for that country.

Any problem shows up as a message at the top of the screen.

**Analytics screen.** This screen shows, for each variant:

- **Visits:** how many people were assigned to it
- **Conversions:** how many of them reached the thank-you page
- **Conversion rate:** conversions divided by visits, as a percentage

You can view the last 7 days, the last 30 days or all time. You can also download the raw data as a
spreadsheet (CSV). Past tests, their winners and notes live on the **History** screen, where a
single test can also be duplicated, archived or deleted.

## 4. Where information is kept

| What | Where it lives | Plain explanation |
|---|---|---|
| Your settings | WordPress's built-in settings storage (`wp_options`) | The pages you chose, the method, the countries and on/off. |
| Visit and conversion records | A dedicated table in your site's database, `landing_ab_events` | One row per "visitor assigned" or "visitor converted" event, each tagged with the test it belongs to. |
| Test history | A second table, `landing_ab_campaigns` | One row per test run: name, pages, method, dates, status, and frozen results once stopped. |
| Each visitor's assigned version | A cookie in *their* browser, kept for 30 days | Makes sure they keep seeing the same version. |
| Each visitor's country | A cookie in *their* browser, kept for 6 hours | Saves looking up the country on every click. |
| "Already counted this conversion" | A cookie in *their* browser, kept for 1 hour | Stops refreshes from being double-counted. |
| Country database | The file `vendor/dbip-country-lite.mmdb` inside the plugin, or — if monthly updates are switched on — a newer copy in `wp-content/uploads/labt-geoip/` | DB-IP's free "IP to Country Lite" file (CC BY 4.0, credit shown on Test Setup) that maps internet addresses to countries. The downloaded copy is preferred; if it can't be opened, the bundled one is used. Behind Cloudflare, Cloudflare's country header is used first. |
| "Send everyone to the winner" | `wp_options` row `landing_ab_test_winner` | Which page wins, from which test, since when. |
| Monthly-update switch + status | `wp_options` row `landing_ab_test_geoip` (not autoloaded) | On/off, last check, last error, when and which release (YYYY-MM) was installed. |

**When you deactivate the plugin,** nothing is deleted, so your stats stay safe while you
troubleshoot.
**When you deactivate the plugin,** the weekly database download is also unscheduled.
**When you delete the plugin,** its settings, both tables, the weekly task and the downloaded
country database are permanently removed.

## 5. The plugin's building blocks, in plain words

The code is split into separate parts, each with one job. Think of them as departments in a small
company:

| Part (file) | Department analogy | What it does |
|---|---|---|
| `landing-ab-test.php` | **Reception** | The front door. WordPress loads it first, and it loads every other part in the right order. |
| `class-labt-plugin.php` | **Manager** | Tells each department to report for duty (registers it with WordPress). It does no real work itself. |
| `class-labt-settings.php` | **Admin office** | The menus, the Test Setup screen, and the settings themselves: defaults, reading them, checking your choices. |
| `class-labt-setup-form.php` | **Front desk** | What happens when you press Save, Start or Stop (the one place a test's status changes), and "Reset my cookies". |
| `functions.php` | **Door check** | `labt_verify_request()`: every form and download handler first checks you are an administrator with a valid security token. |
| `class-labt-redirector.php` | **Doorman** | Stands at the Original page and sends each visitor to A or B. Also manages the cookies. |
| `class-labt-geo.php` | **Passport check** | Works out the visitor's IP address and looks up their country. |
| `class-labt-analytics.php` | **Accountant** | Records visits and conversions, calculates the numbers, builds the Analytics screen and the CSV download. |
| `class-labt-activator.php` | **Builder** | Creates the statistics and test-history tables, updates them when a new version changes them, and moves older data into the new layout. |
| `class-labt-winner.php` | **Usher** | After a test: sends every visitor of the Original to the winning page (own option, only while no test runs). |
| `class-labt-admin-bar.php` | **Signpost** | Admin-bar menu on the test pages: which version you see, previews, results, settings. |
| `class-labt-history.php` | **Librarian** | The History screen: list of tests, one test's results, winner/notes, Duplicate, Archive, Delete. |
| `class-labt-results.php` | **Referee** | Reads the numbers: who is ahead, by how much, how sure we can be; and whether a 50/50 split really came out even. Pure statistics, no WordPress calls. |
| `class-labt-seo.php` | **Librarian's index card** | While a test runs, tells search engines that A and B are copies of the Original (canonical link), in core WordPress and the big SEO plugins. |
| `class-labt-geoip-updater.php` | **Map updater** | Optional (off by default): checks weekly for DB-IP's new monthly release, downloads it (no account), checks it, and swaps it in safely. |
| `class-labt-campaigns.php` | **Archivist** | Keeps one record per test run (draft → running → stopped) and freezes each test's results when it stops. |
| `countries.php` | **Atlas** | The list of about 249 countries shown in the country picker. |
| `uninstall.php` | **Cleaner** | Runs only when you *delete* the plugin. It removes its settings and statistics. |
| `views/admin/*.php` | **Printed forms** | The layout of the admin screens. They hold no logic; they only display what they're given. |
| `assets/js/admin.js` | **Helpful clerk** | Makes the Settings screen friendlier: a searchable country picker, warnings if you pick the same page twice, and live "View" links. |
| `assets/css/admin.css` | **Interior design** | Colours, spacing and layout of the admin screens. |
| `vendor/` | **Supplier** | Third-party code (MaxMind's open-source DB reader, `maxmind-db/reader`, Apache 2.0, PHP 7.2+) plus the DB-IP country database it reads. Nothing else: `composer.json` pins the platform to PHP 7.3 so an update can't pull a library newer than the plugin supports. |

## Glossary

- **A/B test:** showing different versions of a page to different visitors to see which one performs better.
- **Original / Variant A / Variant B:** the page people are sent to (Original) and the two alternatives they get redirected to.
- **Campaign:** one running test: one Original page plus its two variants.
- **Conversion:** a visitor completing your goal, detected when they reach the page with the conversion shortcode.
- **Conversion rate (CR):** conversions ÷ visits × 100.
- **Cookie:** a small note a website stores in the visitor's own browser, used here to remember which version they saw.
- **IP address:** the numeric internet address a visitor connects from, used to guess their country.
- **Proxy / trusted proxy header:** some sites sit behind a middleman service (such as Cloudflare). The middleman passes the visitor's real IP address in a labelled field called a "header". The setting tells the plugin which header to trust. If you trust the wrong one, visitors can fake their country.
- **302 redirect:** a "temporarily moved" signal. It sends the visitor elsewhere without telling Google the original page is gone.
- **Shortcode:** a tag in square brackets, such as `[landing_ab_conversion]`, that you paste into a WordPress page to trigger plugin behaviour.
- **Hash:** a one-way scramble of data. It's the same every time for the same input, but it can't be reversed.
- **Hook:** a point where WordPress says "anyone who wants to act now, go ahead." Plugins attach their code to hooks. (This term mostly appears in Part 2.)
- **Database table:** a spreadsheet-like store inside your site's database.
- **Nonce:** a one-time security token on admin forms. It proves a form was really submitted by you from your dashboard, not by a malicious link.
- **Capability (`manage_options`):** WordPress's way of saying "administrators only."
- **Function / method:** a named piece of code that does one task. In the tree in Part 2, each line ending in `()` is one.
- **Class:** a group of related functions under one name, such as `LABT_Redirector`. Each class roughly equals one "department" from the table above.

---

# Part 2: Technical reference

## 6. Layered view

> **How to read this:** read it top to bottom, like floors of a building. The top floor starts
> everything. The middle floor is split into the **admin side** (left: what you use) and the
> **visitor side** (right: what the public triggers). The bottom floors are shared helpers and
> storage. An arrow `─►` means "asks for help from".

```
┌──────────────────────────────────────────────────────────────────────┐
│ STARTUP        landing-ab-test.php  (loads everything)               │
│                └─ LABT_Plugin::boot()  → tells each part to sign up  │
├──────────────────────────────┬───────────────────────────────────────┤
│ ADMIN SIDE (wp-admin)        │ VISITOR SIDE (public website)         │
│  LABT_Settings               │  LABT_Redirector  (the doorman)       │
│   ├ menus / styles / scripts │   ├ random choice  ─┐                 │
│   ├ Save / On-Off / Reset    │   ├ country choice ─┼─► LABT_Geo      │
│   └ screen layouts (views)   │   └ cookies         │   (country      │
│  LABT_Analytics (admin half) │  LABT_Analytics (visitor half)  look- │
│   ├ Analytics screen / CSV   │   └ conversion shortcode        up)   │
│  LABT_History: History screen│                                       │
│  admin.js, admin.css         │                                       │
├──────────────────────────────┴───────────────────────────────────────┤
│ SHARED HELPERS                                                       │
│  LABT_Activator (builds table)  LABT_Geo (country)  countries.php    │
├──────────────────────────────────────────────────────────────────────┤
│ STORAGE                                                              │
│  Settings in wp_options · tables landing_ab_events + _campaigns      │
│  cookies in visitors' browsers · country database file               │
└──────────────────────────────────────────────────────────────────────┘
```

## 7. Startup sequence

> **How to read this:** each column is a participant. Arrows go from top to bottom in time order.
> In plain words: WordPress loads the main file, the main file loads all the parts, and then the
> "Manager" (`LABT_Plugin`) tells each department to register itself so WordPress knows when to
> call it.

```mermaid
sequenceDiagram
    participant WP as WordPress
    participant Main as landing-ab-test.php
    participant P as LABT_Plugin
    Main->>Main: set plugin constants (version, folder paths)
    Main->>Main: load the MaxMind DB reader library (if present)
    Main->>Main: load countries → geo → activator → analytics → redirector → settings → plugin
    Main->>WP: "on activation, run LABT_Activator::install (build table)"
    Main->>P: boot()
    P->>WP: on every admin page → check table is up to date
    P->>WP: Settings registers its menus and form handlers
    P->>WP: Redirector registers the visitor redirect
    P->>WP: Analytics registers the shortcode, CSV and clear-stats handlers
```

## 8. Hook map: "when X happens, run Y"

> **How to read this:** the left column is a moment WordPress announces (a **hook**). The middle
> column is the plugin function that runs at that moment. The "Plain meaning" column explains the
> row. `admin_post_…` rows are triggered when you click a specific button in wp-admin.

| When this happens (hook) | Run this | Plain meaning |
|---|---|---|
| Plugin activated | `LABT_Activator::install` | Build the statistics table. |
| `init` (every request, front end too) | `LABT_Activator::maybe_install` | Upgrade the tables and move old data, only once after the plugin was updated. |
| `admin_init` | `LABT_Settings::register_settings` | Tell WordPress about the plugin's settings. |
| `admin_menu` | `LABT_Settings::add_settings_page` | Add the "Landing A/B Test" menu. |
| `admin_enqueue_scripts` | `LABT_Settings::enqueue_admin_assets` | Load the plugin's styles and script on its own screens only. |
| You click **Save / Start test / Stop test** | `LABT_Setup_Form::handle_save` → `apply_campaign_changes()` | Save what's on screen and start or stop the test; creates a new test record when needed. |
| You click **Reset my cookies** | `LABT_Setup_Form::handle_reset_my_cookies` | Clear your own test cookies. |
| You click **Export CSV** | `LABT_Analytics::handle_csv_export` | Download the raw data. |
| You use **History** (save outcome / Duplicate / Archive / Delete) | `LABT_History::handle_action` → `perform()` | Change one past test. Delete removes that test and its numbers only. |
| `template_redirect` (just before a public page is shown) | `LABT_Redirector::maybe_redirect_to_variant` | The doorman decides whether to redirect. |
| Page contains `[landing_ab_conversion]` | `LABT_Analytics::render_conversion_shortcode` | Record a conversion. |
| `get_canonical_url`, `wpseo_canonical`, `rank_math/frontend/canonical`, `aioseo_canonical_url`, `the_seo_framework_rel_canonical_output` | `LABT_SEO::filter_core_canonical` / `filter_url` | On a variant of a running test, the canonical link points to the Original. |
| `labt_geoip_update` (WP-Cron, weekly, only when monthly updates are on) | `LABT_GeoIP_Updater::run_scheduled` | Download and install DB-IP's newest release if it is newer than the one in use. |
| `admin_init` | `LABT_Plugin::add_privacy_policy_content` | Suggested privacy-policy text (Settings → Privacy). |
| Plugin deactivated | closure in `landing-ab-test.php` | Unschedule the weekly database download. |
| Filter `labt_country_list` | used by `labt_get_country_list()` | Lets a developer add or remove countries without editing the plugin. |
| Filter `labt_geoip_database_paths` | used by `LABT_Geo::database_paths()` | Lets a developer point to another country database file. |

## 9. The redirect decision, as a flowchart

> **How to read this:** start at the top box and follow the arrows. A diamond `{ }` is a yes/no
> question. A rectangle `[ ]` is an action. **"Stop: show Original"** means the plugin does nothing
> and the visitor simply sees the Original page. **"Send to variant"** is the redirect. This is the
> same journey as Section 2, drawn as a diagram.

```mermaid
flowchart TD
    A[Visitor requests a page] --> B{Is this the admin area?}
    B -- yes --> X[Stop: show Original]
    B -- no --> C{Campaign on, and A and B both chosen?}
    C -- no --> X
    C -- yes --> D{Is this the Original page?}
    D -- no --> X
    D -- yes --> E{Admin using 'Preview as Variant'?}
    E -- yes --> R[Send to that variant<br/>no cookie, not counted]
    E -- no --> F{Which method?}
    F -- Random --> G{Visitor already has an A/B cookie?}
    G -- no --> H[Flip coin, save cookie 30 days,<br/>count as a visit]
    G -- yes --> I[Reuse saved choice]
    H --> T[Send to variant]
    I --> T
    F -- Geo --> J{Admin using 'Preview as country'?}
    J -- yes --> M{Which list is the country on?}
    J -- no --> K{Country cookie saved?}
    K -- no --> L[Look up country from IP,<br/>save cookie 6 hours]
    L -- country unknown --> X
    L --> M
    K -- yes --> M
    M -- Variant A list --> T
    M -- Variant B list --> T
    M -- neither --> X
```

### Conversion and counting, in brief

- **Conversion:** the thank-you page's shortcode reads the visitor's A/B cookie, makes sure they
  weren't already counted in the last hour, saves a "conversion" record, and shows nothing on the
  page.
- **Counting rules (duplicate protection):** before saving any record, the plugin checks whether
  this same visitor fingerprint already has the same kind of record for this campaign. If it does,
  nothing is saved, which keeps the numbers honest even if cookies are cleared.
- **Saving settings:** your form goes through the checks listed in Section 3, then the settings
  are saved and you're sent back to the Settings screen with any warnings shown.

## 10. Data details (for developers)

**Settings record `landing_ab_test_options`:**

| Setting | Possible values | Plain meaning |
|---|---|---|
| `campaign_id` | number | The current test (row in `landing_ab_campaigns`) |
| `cookie_key` | `c<id>`, or the Original page ID for a test from before 2.2 | Suffix of the visitor cookies for this test |
| `campaign_name` | text | The current test's name |
| `original_page_id` | page number; `0` = home page | Which page is the Original |
| `variant_a_page_id`, `variant_b_page_id` | page number; `0` = not chosen | The two variants |
| `campaign_active` | 0 or 1 | Copy of "is the current test running?" (changed only by Start / Stop) |
| `redirection_method` | `random` or `geo` | Coin flip or by country |
| `trusted_proxy_header` | `direct`, `cloudflare`, `x_real_ip`, `x_forwarded_for` | How to find the visitor's real IP address |
| `variant_a_countries`, `variant_b_countries` | lists of 2-letter country codes (US, GB, …) | Who goes where in Geo mode |

**Statistics table `{prefix}landing_ab_events`:** one row per event.

| Column | Plain meaning |
|---|---|
| `id` | Row number |
| `event_type` | `assignment` (a visit) or `conversion` |
| `variant` | `a` or `b`; `o` = Geo visitor who stayed on the Original |
| `campaign_id` | Which test this belongs to |
| `original_page_id` | The Original page at the time (reference) |
| `visitor_hash` | Scrambled visitor fingerprint (not reversible) |
| `country` | 2-letter code in Geo mode, empty in Random mode |
| `created_at` | When it happened (UTC time) |

**Cookies:** all are invisible to page scripts (HttpOnly), and they are sent over HTTPS only when
your site uses HTTPS.

| Cookie name | Holds | Lasts | Set by |
|---|---|---|---|
| `landing_ab_assign_<page>` | `a` or `b` | 30 days | Doorman, Random mode |
| `landing_ab_country_<page>` | Country code | 6 hours | Doorman, Geo mode |
| `landing_ab_converted_<page>` | `a` or `b` | 1 hour | Accountant, on the thank-you page |

## 11. Function → file map

> **How to read this tree:**
> - Each indented level is "inside" the line above it, like folders on your computer.
> - Lines ending in `.php`, `.js` or `.css` are **files**.
> - `class LABT_Something` is a **department** (see Section 5).
> - Lines ending in `()` are **functions**, meaning individual tasks that department can do. The
>   text after each one says what it does in plain words.
> - `private` means "only used inside its own department."
> - `const` lines are fixed values (names and durations) that never change while the plugin runs.
> - `← called by …` tells you who asks for this task.

```
Landing-A-B-Test-main/
│
├── landing-ab-test.php ─────────── RECEPTION: loads everything (no functions of its own)
│   ├── sets version number and folder locations
│   ├── loads the MaxMind DB reader library if it's installed
│   ├── "when activated → build the table"
│   └── LABT_Plugin::boot()  → starts the plugin
│
├── uninstall.php ──────────────── CLEANER: runs only when you DELETE the plugin
│   └── removes settings, leftover messages, and the statistics table
│
├── includes/   (the departments)
│   │
│   ├── class-labt-plugin.php ──── MANAGER  (class LABT_Plugin)
│   │   ├── boot()                      Signs every department up with WordPress
│   │
│   ├── class-labt-activator.php ── BUILDER  (class LABT_Activator)
│   │   ├── const SCHEMA_VERSION = '2.1'  Version of the table layout (2.1: events indexes 5 → 2)
│   │   ├── events_table()              Gives the full table name (e.g. wp_landing_ab_events)
│   │   ├── install()                   Creates/updates both tables; migrates pre-2.0 data
│   │   └── maybe_install()             Runs install() once after an update (with a lock)
│   │
│   ├── class-labt-campaigns.php ── ARCHIVIST  (class LABT_Campaigns)
│   │   ├── get() / current()           One test record (decoded)
│   │   ├── create() / update()         Write a test record
│   │   ├── start() / stop()            Lifecycle; stop() freezes the results
│   │   ├── setup_from_options() / setup_changed()  "Is this still the same test?"
│   │   ├── list_all() / results()      History list; frozen results once stopped
│   │   ├── set_result() / duplicate()  Winner + notes; copy setup into a new draft
│   │   ├── archive() / unarchive() / delete()  (refused while running)
│   │   └── migrate_from_v1()           Turns 2.1 data into test records
│   │
│   ├── class-labt-history.php ──── LIBRARIAN  (class LABT_History)
│   │   ├── render_page()               List, or one test with ?campaign=<id>
│   │   ├── handle_action()             admin-post: save_result / duplicate / archive / unarchive / delete
│   │   └── perform()                   The actions themselves (tested directly)
│   │
│   ├── class-labt-settings.php ─── ADMIN OFFICE  (class LABT_Settings)
│   │   ├── register_hooks()            Signs up menus and styles
│   │   ├── add_settings_page()         Adds the menu + Test Setup, Analytics and History screens
│   │   ├── register_settings()         Tells WordPress about the plugin's settings
│   │   ├── enqueue_admin_assets()      Loads styles/script only on the plugin's own screens
│   │   ├── get_default_options()       Starting values for a fresh install
│   │   ├── get_allowed_proxy_modes()   The 4 allowed proxy choices
│   │   ├── sanitize_options()          The rule checker, in 4 named steps:
│   │   │     cast_options → reset_unpublished_pages → refuse_invalid_start → warn_country_overlap
│   │   ├── get_options()               Reads current settings ← used by almost every department
│   │   ├── label_for_page() / page_link()  "Title (link)" for Saved setup / a linked title for cards
│   │   ├── render_settings_page()      Gathers the data and shows the Test Setup screen
│   │   └── private get_published_pages()    Lists your published pages for the dropdowns
│   │
│   ├── class-labt-setup-form.php ─ FRONT DESK  (class LABT_Setup_Form)
│   │   ├── handle_save()               ← Save / Start / Stop: read_setup(), read_toggle(), … then
│   │   ├── apply_campaign_changes()    The one place a test's status changes:
│   │   │     change_running_test (stop_running_test) / change_idle_test → save_as_current
│   │   └── handle_reset_my_cookies()   ← "Reset my cookies" button
│   │
│   ├── functions.php ──────────── DOOR CHECK
│   │   └── labt_verify_request()       Administrator + valid nonce, or stop
│   │
│   ├── class-labt-redirector.php ─ DOORMAN  (class LABT_Redirector)
│   │   ├── const cookie names and lifetimes (30 days, 6 hours)
│   │   ├── register_hooks()            Signs up "before page shows"
│   │   ├── get_admin_preview_variant() Reads ?lab_preview_variant=a|b (admins only)
│   │   ├── get_admin_preview_country() Reads ?lab_preview_country=XX (admins only)
│   │   ├── maybe_redirect_to_variant() THE MAIN DECISION (flowchart in Section 9)
│   │   ├── private choose_variant_by_random()  Coin flip + 30-day cookie + count visit
│   │   ├── private choose_variant_by_geo()     Country lookup + 6-hour cookie + match lists
│   │   ├── get_assignment() / parse_assignment()  Reads the 'a.<visitor id>' cookie
│   │   ├── private build_target_url()    Variant URL + visitor's query string (utm, gclid…)
│   │   ├── private prevent_caching()     DONOTCACHEPAGE + no-cache headers on the Original
│   │   ├── delete_assignment_cookie()    ← called by Admin office on Save/Stop
│   │   ├── delete_all_cookies_for_campaign()  ← called by "Reset my cookies"
│   │   ├── set_cookie()                  Writes a cookie safely ← also used by Accountant
│   │   └── private delete_cookie()       Removes a cookie
│   │
│   ├── class-labt-analytics.php ── ACCOUNTANT  (class LABT_Analytics)
│   │   ├── const shortcode name, conversion-cookie name, 1-hour lifetime
│   │   ├── register_hooks()            Signs up the shortcode and CSV export
│   │   ├── record_assignment()         Save "visitor got A/B" ← called by Doorman
│   │   ├── record_conversion()         Save "visitor converted" ← called by the shortcode
│   │   ├── private record_event()      Shared saver; skips duplicates
│   │   ├── render_conversion_shortcode()  The invisible thank-you-page tag
│   │   ├── get_stats()                 Counts visits/conversions, works out the rate %
│   │   ├── get_events_for_export()     Fetches raw rows for the CSV
│   │   ├── render_admin_page()         Shows the Analytics screen (7 / 30 days / all time)
│   │   ├── handle_csv_export()         ← "Export CSV": builds the download
│   │   ├── is_bot()                    Bots/previews/monitors → not counted (filter labt_is_bot)
│   │   └── private visitor_hash()      Salted hash of the cookie's random visitor ID
│   │
│   ├── class-labt-geo.php ──────── PASSPORT CHECK  (class LABT_Geo)
│   │   ├── resolve_country()           Cloudflare header first (Cloudflare mode), else IP lookup
│   │   ├── country_from_cloudflare()   CF-IPCountry, only in Cloudflare mode; XX/T1 ignored
│   │   ├── database_paths()            Downloaded copy first, then the bundled file
│   │   ├── database_info()             In use: bundled or downloaded, build date
│   │   ├── get_client_ip()             Finds the visitor's IP using your proxy setting
│   │   ├── private read_ip_header()    Reads one header and checks it's a real IP
│   │   ├── lookup_country()            IP → 2-letter country (blank if unknown)
│   │   └── private get_reader()        Opens the country database once and reuses it
│   │
│   ├── class-labt-seo.php ──────── INDEX CARD  (class LABT_SEO)
│   │   ├── canonical_for()             Original's URL when viewing A/B of a running test, else ''
│   │   └── filter_url() / filter_core_canonical()
│   │
│   ├── class-labt-geoip-updater.php  MAP UPDATER  (class LABT_GeoIP_Updater)
│   │   ├── set_enabled()               Monthly updates on/off, (un)schedule the weekly check
│   │   ├── update_now()                Newer DB-IP release? download → gunzip → validate → swap in
│   │   ├── candidate_releases()        This month, then last month (404 = not out yet)
│   │   ├── validate()                  Must open as a Country database and answer
│   │   └── directory() / downloaded_path() / delete_files()
│   │
│   └── countries.php ──────────── ATLAS  (plain functions, no class)
│       ├── labt_get_country_list()     The ~249 countries, grouped by region
│       └── labt_format_country_codes() Turns "US" into "United States (US)" for display
│
├── views/admin/  (PRINTED FORMS: screen layouts only, no decisions)
│   ├── settings-page.php           The Settings screen ← shown by render_settings_page()
│   │   ├── uses partial-variant-card.php twice (once for A, once for B)
│   │   ├── uses partial-config-summary.php
│   │   └── contains Save, Start/Stop, Reset-cookies and Preview tools
│   ├── partial-verdict.php        Result panel (who is ahead, confidence) ← Analytics + History
│   ├── partial-trend.php          "Day by day" table, CSS bars ← Analytics + History
│   ├── partial-countries.php      "By country" table (country tests) ← Analytics + History
│   ├── partial-variant-card.php    One variant box: page dropdown, "View" link, country picker
│   ├── partial-config-summary.php  "Current configuration" box
│   ├── analytics-page.php          The Analytics screen ← shown by render_admin_page()
│   │   ├── date range picker + "Export CSV" link
│   │   ├── uses partial-variant-stat-card.php twice (A and B)
│   │   └── links to this test's History page
│   ├── history-page.php        History list (every test, newest first)
│   ├── history-detail.php      One test: setup, results, outcome form, actions
│   └── partial-variant-stat-card.php  One variant's visits / conversions / rate
│
├── assets/
│   ├── js/admin.js ────────────── HELPFUL CLERK (runs in your browser, Settings screen only)
│   │   ├── init()                       Starts the four helpers below once the page loads
│   │   ├── initCountryPickers()         Turns the plain country list into a searchable picker
│   │   │   └── buildCountryPicker()     (with chips you can click × to remove)
│   │   ├── initLivePermalink()          Updates the "View ↗" link when you pick a page
│   │   ├── initDuplicateWarning()       Warns if the same page is chosen twice
│   │   ├── initPreviewLinks()           Builds the preview links in Admin tools
│   │   ├── i18n()                       Fetches translated button text
│   │   └── cssEscape()                  Small safety helper
│   └── css/admin.css ──────────── INTERIOR DESIGN (look and layout)
│
├── vendor/  ───────────────────── SUPPLIER: MaxMind DB reader + dbip-country-lite.mmdb
└── composer.json, readme.txt, reasoning.md, LICENSE   (setup, store listing, history notes, licence)
```

### Who asks whom for help

> **How to read this:** `A ──► B` means "department A asks department B to do something." This
> shows how changing one part could affect another.

```
Doorman (Redirector)  ──► Admin office: "what are the current settings?"
                      ──► Passport check: "what's this visitor's country?"
                      ──► Accountant: "record that this visitor got A/B"
Accountant (Analytics)──► Admin office: settings and page names
                      ──► Builder: "what's the table called?"
                      ──► Doorman: "write this cookie for me"
                      ──► Passport check: "what's the IP?" (for the fingerprint)
Admin office (Settings)──► Doorman: "clear the cookies"
                      ──► Accountant: "show the Analytics screen"
                      ──► Atlas: "give me the country list"
```

## 12. Security, in plain words

| Risk | How the plugin protects against it |
|---|---|
| A stranger triggering admin buttons | Every button checks that you're an administrator and that the click came from your own dashboard (nonce). |
| Malicious form input | Every value is cleaned and checked against an allowed list before it's saved. |
| Database tampering | All database queries use WordPress's safe query tools. |
| Visitors faking their country | By default the plugin trusts only the real connection address. Proxy headers are trusted only if you choose to. |
| Visitor privacy | No IP addresses are stored, only one-way fingerprints. |
| Preview links misused | Preview links work only for logged-in admins and never affect the statistics. |
| SEO damage | Only temporary (302) redirects are used. |

---

## 13. Problems found and fixed (3 December 2026, released as 2.0.1)

All of the items below were reproduced on the local test site (fs-backup-2), fixed, and then
re-tested in a real Chrome browser.

### Saving problems (the "settings don't stick" reports)

| What testers saw | What was really happening | Fix |
|---|---|---|
| **Active switches itself off after Save** and **Status never becomes Active** | When the setup isn't valid yet (for example, a variant isn't chosen or two pages are the same), the plugin refuses to activate and writes a warning that explains why. That warning was never shown, because WordPress only displays such warnings when the page address contains `settings-updated`, and the plugin redirected without it. On top of that, the page was told to *hide* warnings straight after a save. You only ever saw "Settings saved." | Warnings now appear at the top, for example "Cannot activate campaign: Original, Variant A, and Variant B must be three distinct published pages." |
| **Page variants reset on save** | The **Start campaign** button below the form was a separate mini-form. It ignored everything on screen and re-used the *previously saved* pages, which were often still empty. Anything you'd just chosen was thrown away, and activation then failed silently. | The button is now **Save & start campaign**. It saves what's on screen and starts the campaign in one click. **Stop campaign** works the same way. |
| "Current configuration" showed **Home Page** for unset variants | The label code treated "no page chosen" (0) as "home page" for the variants too. | Unset variants now show "—". |
| **Trusted proxy header always reverted to "Direct"** | The Save code never read this field from the form. | It's now saved. |

Files changed: `includes/class-labt-settings.php`, `views/admin/settings-page.php`,
`includes/class-labt-analytics.php` (labels only).

### Layout problems

| What testers saw | Cause | Fix |
|---|---|---|
| **Original page dropdown wider than its box** | The settings table was only half converted to a card layout, so it stretched to fit the *longest page title* in the dropdown. | The table is now fully block-based, and dropdowns are capped at the box width. |
| **Redirection and proxy descriptions run past the box** | Same cause: the stretched table carried the text with it. | Fixed by the same change. Long words now wrap. |
| **"Settings saved." appeared squeezed into the title bar** | WordPress places messages after the page title, which in this design sits inside the header row. | Added WordPress's standard "messages go here" marker below the header. |

File changed: `assets/css/admin.css` (plus the marker in `views/admin/settings-page.php`).

### Analytics problem

- **Geo mode never counted conversions.** The thank-you shortcode looks for the "which variant"
  cookie, which only Random mode used to write. Geo mode now writes it too, so conversions are
  counted. Verified: a simulated US visitor went to Variant A and a UK visitor to Variant B, and
  both got the cookie. File changed: `includes/class-labt-redirector.php`.

### Still open (limitations, not fixed)

1. **Caching plugins can bypass the test.** If your host or a caching plugin (WP Rocket,
   Cloudflare APO and so on) serves a saved copy of the Original page, the plugin never runs.
   Exclude the Original page's URL from caching.
2. **The numbers are approximate.** After the 30-day cookie expires, a returning visitor may be
   re-assigned to the other variant.
3. **No `languages/` folder yet.** It's needed before translation files can be added.

## 14. Ways the plugin can be extended

- **Add or remove countries** without editing the plugin, using the `labt_country_list` filter
  (a developer task).
- **Ideas already planned in `reasoning.md`:**
  - an uneven split for Random mode (for example 70/30)
  - a "statistically significant?" indicator on Analytics
  - running more than one campaign at a time
