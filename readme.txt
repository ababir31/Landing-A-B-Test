=== Landing A/B Test ===
Contributors: ababir, rsiddiqe
Tags: ab testing, landing page, split test, conversion, geo location
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.3
Stable tag: 2.10.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A/B test WordPress landing pages: split visitors at random or by country, count conversions, keep every test's results, and send everyone to the winner.

== Description ==

Landing A/B Test lets you test two versions of a landing page against your current one. Pick the **Original** page (the one your ads and links point to) and two **variants**. While the test runs, visitors who open the Original are sent to Variant A or Variant B:

* **At random, 50/50:** each new visitor gets A or B by chance and keeps seeing the same one.
* **By country:** you choose which countries see A and which see B. Visitors from other countries stay on the Original.

Put the `[landing_ab_conversion]` shortcode on your thank-you page and the plugin counts conversions per variant, keeps each test's results in **History**, and, once you have a winner, can send every visitor straight to it.

= Features =

* Three-step setup: pages → who sees which version → conversion tracking (with a check that the shortcode is on a published page).
* Random 50/50 (sticky) or by-country split, with a searchable country picker.
* Results per variant: visitors, conversions, conversion rate; whole test or last 7 / 30 days; CSV export.
* **History**: every test with its dates, frozen results, winner and your notes. Duplicate a test, archive it, or delete it.
* **Send everyone to the winner** after a test (no test running, nothing recorded).
* Admin-bar menu on the test pages: see which version you are on, preview A or B.
* Search-engine safe: temporary (302) redirects and a canonical link from the variants to the Original while a test runs (works with WordPress core, Yoast SEO, Rank Math, All in One SEO and The SEO Framework).
* Works behind page caches: the Original is marked as not cacheable while it redirects.
* Bots, crawlers and link previews are redirected but never counted.
* Behind Cloudflare: uses Cloudflare's own country header.
* Country lookups with the bundled DB-IP database (free, CC BY 4.0), with optional monthly updates and no account needed.
* Translation-ready. GPLv2. No upsells, no "Powered by" links.

= Privacy =

* **No visitor data leaves your site.** Countries are looked up on your own server, in a database file that ships with the plugin. (If you switch on monthly database updates, your server downloads one file a month from download.db-ip.com; nothing about your visitors is sent.)
* **No IP addresses are stored.** Each visitor gets a random ID in a cookie; the database stores only a salted hash of it.
* **Cookies** (all HttpOnly, Secure on HTTPS, SameSite=Lax; `<key>` is the test's ID):

| Cookie | Purpose | Lifetime |
|---|---|---|
| `landing_ab_assign_<key>` | Which version (A or B) this browser sees, plus its random visitor ID | 30 days |
| `landing_ab_country_<key>` | The visitor's country, so it isn't looked up on every visit (by-country tests only) | 6 hours |
| `landing_ab_converted_<key>` | Stops a refreshed thank-you page from counting twice | 1 hour |

* The plugin adds a suggested paragraph to **Settings → Privacy → Policy Guide** for your privacy policy.
* Deleting the plugin removes its settings, tables, scheduled task and downloaded files.

IP geolocation by [DB-IP](https://db-ip.com). The bundled "IP to Country Lite" database is licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

== Installation ==

1. Install and activate **Landing A/B Test** (Plugins → Add New, or upload the ZIP).
2. Create your two variant pages as normal WordPress pages.
3. Go to **Landing A/B Test → Test Setup** and follow the three steps:
   1. Pick the Original page and the two variants.
   2. Choose *At random, 50/50* or *By country* (and the countries).
   3. Put `[landing_ab_conversion]` on your thank-you page. The screen confirms when it finds it.
4. Click **Save & start test**.
5. Follow the results under **Analytics**; finished tests are kept under **History**.

== Frequently Asked Questions ==

= Do I need an account with a geolocation service? =

No. The plugin ships DB-IP's free "IP to Country Lite" database and looks countries up on your own server. DB-IP publishes a new release every month; tick **Keep it up to date** under **Test Setup → step 2 → Country database** and the plugin downloads it for you (no account or key). Behind Cloudflare, Cloudflare's country header is used first.

= How accurate is the country lookup? =

Country-level lookups from free databases are right for the large majority of visitors, but not all: VPNs, corporate networks, mobile carriers and some cloud services can show up in another country. Visitors who can't be placed stay on the Original page.

= How does the random 50/50 split work? =

The first time a visitor opens the Original page, the plugin picks A or B at random and remembers it in a 30-day cookie. The same browser keeps seeing the same version.

= What happens to visitors from countries I didn't choose? =

They stay on the Original page. They are counted separately: the test's page under **History** shows how many visitors stayed on the Original.

= Will this hurt my SEO? =

It is built to follow Google's advice for A/B tests: redirects are temporary (302), and while a test runs the variants carry a canonical link to the Original, so search engines keep the Original indexed. When a test is not running, nothing is changed.

= My site is behind Cloudflare or a proxy and everyone gets the same country. =

In **Test Setup → step 2 → Advanced**, choose how visitors reach your site (for example *Through Cloudflare*). Leave it on *Directly* unless your site really is behind that proxy, otherwise visitors could fake their country.

= How do I see a variant myself, or test the country split from my desk? =

Use **Try it yourself** at the bottom of Test Setup, or the admin-bar menu on the test pages. Previews work only for logged-in admins and are never counted.

= Are conversions counted twice when someone refreshes the thank-you page? =

No. Each visitor's conversion counts once per test.

= What happens when I change a running test? =

If you change the pages, the split method or (by country) the countries, you choose: start a new test (the current results are saved in History) or keep collecting into the current one.

= Does deleting the plugin remove my data? =

**Deactivate** keeps everything. **Delete** (Plugins screen) removes the settings, both database tables, the update task and any downloaded country database.

== Screenshots ==

1. Test Setup, step 1: the Original page and the two variants.
2. Test Setup, step 2: random or by country, with the searchable country picker.
3. Analytics: visitors, conversions and conversion rate per variant.
4. History: every test with its results, winner and notes.

== Changelog ==

= 2.10.0 =

Performance, and a fix for older PHP.

* Fix: on PHP 7.3 to 8.0 the plugin stopped the whole site with a fatal error ("Composer detected issues in your platform"), although it says it supports PHP 7.3. The bundled GeoIP2 library needed PHP 8.1. The plugin now uses only MaxMind's small DB reader, which works on PHP 7.2 and later. Country lookups give exactly the same results (checked on 22,000 addresses) and are about a third faster.
* Faster: the visits table keeps two indexes instead of five. Every visit is recorded with fewer writes, and in tests with 300,000 visits loading was twice as fast, deleting a test twice as fast and the 7-day results and CSV export noticeably quicker. The change runs once, automatically, on the first page load after updating. No data changes.
* Smaller: about 470 KB less library code in the plugin.
* Translations load the standard WordPress way (language packs), with no extra work on each page load.

= 2.9.2 =

Maintenance: easier to read code, no change to how the plugin works.

* Code: the Save, Start and Stop handling has its own class, and the longest functions are split into small named steps.
* Code: one shared check for administrator permission and security token on every form and download.
* Removed: an old Start/Stop form handler the screens no longer use.
* Developers: a phpcs.xml.dist ruleset (WordPress-Extra, WordPress-Docs, PHP 7.3 compatibility) is included in the source.

= 2.9.1 =

Maintenance.

* Fix: the monthly country database update stopped after the plugin was deactivated and reactivated, while Test Setup still showed it as on. Reactivating, or saving Test Setup, now brings it back.
* Hardening: visitors are only ever redirected to addresses on this site. If a variant's address points somewhere else, the visitor stays on the Original.
* Code follows the WordPress Coding Standards (WordPress-Extra and WordPress-Docs) with no warnings. No change to screens or data.

= 2.9.0 =

Analytics polish.

* Changed: Variant B is now orange instead of red, so it no longer reads as "losing" and stays easy to tell apart from blue for colour-blind readers.
* Changed: the time range on Analytics applies as soon as you pick it (the Apply button remains when JavaScript is off).
* Changed: page names on the Analytics and History cards link to the page and open it in a new tab, instead of spelling out the URL.
* Changed: "Export CSV" is now "Export raw data (CSV)", to say it contains every visit rather than the summary.
* Accessibility: clearer heading order on Analytics and History for screen reader users.

= 2.8.0 =

Analytics detail.

* New: "Day by day" table on Analytics and History: new visitors, how many converted, and each version's conversion rate so far (weekly rows for tests longer than about two months). Days follow the site's timezone.
* New: "By country" table for country tests: visitors, where they were sent, conversions and rate, with a share bar.
* New: the result panel and the "Ahead" tag also appear on each test's History page.
* Fix: dates on Analytics now use the site's timezone (wp_date).
* Requires WordPress 5.3 or later.

= 2.7.0 =

Analytics that tells you what the numbers mean.

* New: a result panel on Analytics says which version is ahead, by how much, and how confident you can be (95% or more = winner). It waits for at least 100 visitors per version and 10 conversions before calling anything.
* New: warnings when conversions can't be counted (no published page has the shortcode) and when a 50/50 test isn't splitting evenly, which usually points to a page cache.
* New: clear states for a test that hasn't started, has no visitors yet, or where everyone stayed on the Original (with a tip for testing from your own computer).
* New: the test's start date and how long it has run; "stayed on the Original" visitors shown for country tests; the leading version's card is marked "Ahead".
* Change: stopped tests always show the whole test (a "last 7 days" window would count back from today and show nothing).
* Change: conversion rate shows "-" when nobody visited, instead of 0.00%; the counting notes are tucked into "How is this counted?".
* Change: no long dashes in the plugin's text.
* Developers: `labt_conversion_shortcode_detected` filter, for sites whose shortcode lives in a widget or template.

= 2.6.0 =

Open country data.

* Change: the bundled country database is now DB-IP's free "IP to Country Lite" (December 2026 release, CC BY 4.0) instead of MaxMind GeoLite2, whose licence restricts redistribution. Same file format, so lookups work exactly as before.
* Change: database updates come from DB-IP's free monthly release: one checkbox, no account or licence key. Off by default; when on, the site checks weekly and downloads at most one file a month. Each download is unpacked and test-read before use; the bundled file stays as a fallback. (Replaces the MaxMind account fields from 2.5.0.)
* New: "IP geolocation by DB-IP" credit on the Test Setup screen and in the readme, as the licence asks.

= 2.5.0 =

Search engines, country data, release.

* New: while a test runs, Variant A and B tell search engines that the Original is the main page (canonical link). Works with WordPress core, Yoast SEO, Rank Math, All in One SEO and The SEO Framework.
* New: behind Cloudflare, the visitor's country comes from Cloudflare's own header.
* New: optional weekly country-database updates with your own free MaxMind account (Test Setup → step 2 → Country database). Downloads are checksum-verified and tested before use; the bundled database stays as a fallback.
* New: suggested privacy-policy text under Settings → Privacy.
* Change: the "Settings" screen is now called "Test Setup" (same address, so bookmarks still work).
* Readme: cookies, privacy and setup rewritten for the current screens. Tested up to WordPress 7.2.

= 2.4.0 =

Easier setup, and use the winner.

* New: Settings is now three steps: 1. Pages, 2. Who sees which version, 3. Count conversions.
* New: the conversion step shows the shortcode with a Copy button and tells you which published pages already contain it, or warns when none do.
* New: "Send everyone to the winner". After a test, every visitor of the Original page can be sent to the winning page (temporary 302 redirect, nothing recorded). Switch it on in the Stop dialog or on the test's History page; starting a new test switches it off.
* New: admin-bar menu on the test pages for admins: which version you are looking at, preview A or B, results and settings.
* New: long page lists get a filter box.
* Change: countries are chosen in step 2, next to the split method; the proxy setting moved under "Advanced" and only shows when splitting by country.
* Change: Analytics opens on the whole test; last 7 / 30 days remain available.
* Change: plain-language wording throughout, with "?" tips for the technical details.

= 2.3.0 =

Test history.

* New: **History** screen listing every test: pages, method, dates and length, visitors, conversion rate of A and B, winner and notes. Running test first, then newest.
* New: open a test to see its results as they were when it stopped, and to record the winner (A, B or no clear winner), notes and name.
* New: "Stop test" opens a short dialog with the final numbers, where you can pick the winner and add a note.
* New: Duplicate a past test as a new draft on the Settings screen.
* New: Archive hides a finished test from the list and keeps its data; "Show archived" brings it back.
* New: CSV export of any single test from its History page.
* Change: "Clear stats" on the Analytics screen is replaced by "Delete this test" on the test's History page. It deletes only that test and its data. A running test must be stopped first.

= 2.2.0 =

Every test is now its own record.

* New: tests (campaigns) are saved as separate records with a name, their setup, start and end dates, and their own results. This is the groundwork for the upcoming History and Dashboard screens.
* New: "Test name" field.
* New: when you change the pages, method or (in Geo mode) countries of a running test, you choose between starting a new test (recommended; the current results are kept separately) and continuing the current one.
* New: stopping a test freezes its results. Starting again starts a new test, so results of different runs are never mixed.
* New: each test uses its own visitor cookies, so a new test starts with fresh visitors.
* New: Geo visitors whose country is on neither list (or can't be located) are now counted as "stayed on the Original".
* Change: one Start / Stop control in the page header with a status badge ("Running since…", "Stopped…", "Not started") replaces the Active switch and the separate button.
* Upgrade: existing settings and statistics are moved into the new layout automatically on the first page view after updating. A running test keeps running and its visitors keep their variant. Statistics for other Original pages are kept as archived tests.

= 2.1.0 =

More accurate analytics.

* Improvement: each visitor now gets a random ID in the A/B cookie. Previously visitors were told apart by IP address + browser, so people sharing a network and the same phone model (offices, mobile carriers) were merged into one and under-counted.
* Improvement: bots, search crawlers, social link previews (Facebook, Slack, WhatsApp, LinkedIn…), uptime monitors and scripts are no longer counted. They are still redirected like real visitors, as Google recommends for A/B tests. In-app browsers (LinkedIn, Facebook, Instagram, Pinterest) still count as real visitors. New `labt_is_bot` filter.
* Fix: with a date range selected, conversions from visitors who arrived before that range were counted, so the conversion rate could exceed 100%. Stats are now per group of visitors who arrived in the range.
* Fix: a conversion is only counted for a visitor who was actually assigned in the campaign.
* Fix: in Geo mode the A/B cookie is now written before the visit is recorded, so a geo visitor's visit and conversion always match up.
* Compatibility: existing "a"/"b" cookies keep working until they expire.

= 2.0.2 =

Redirect fixes.

* Fix: when the Original page was set to "Home Page", visitors to every other page on the site were redirected to a variant. Now only the front page redirects.
* Fix: the visitor's query string (utm_source, gclid, fbclid and other tracking parameters) is now kept when redirecting to a variant, so ad and analytics attribution keeps working.
* Fix: the Original page is now marked as not cacheable (DONOTCACHEPAGE and no-cache headers) while a campaign is running, so page caches and CDNs no longer serve one visitor's redirect to everyone.
* Fix: a malformed country cookie is now ignored and the country is looked up again.
* Change: logging out no longer resets the visitor's A/B assignment, which used to move returning customers to the other variant mid-test.

= 2.0.1 =

Bug-fix release.

* Fix: validation messages after saving (for example "Cannot activate campaign") were never shown, so the Active switch appeared to turn itself off with no explanation.
* Fix: the "Start campaign" button discarded the pages chosen on screen and re-used the previously saved ones. It is now "Save & start campaign" and saves the form together with the status change.
* Fix: the "Trusted proxy header" setting could not be changed; it reverted to "Direct" on every save.
* Fix: Geo Location campaigns never recorded conversions, because the variant cookie was only set in Random mode.
* Fix: "Current configuration" showed "Home Page" for variants that had not been chosen yet.
* Fix: the Original page dropdown and field descriptions overflowed the settings card.
* Fix: admin notices appeared squeezed into the page header next to the Save button.

= 2.0.0 =

This is a significant refactor-and-features release. **Breaking change for sites behind a proxy or CDN**: see "Trusted proxy header" below.

**Architecture**

* Split the single 640-line plugin file into dedicated classes under `includes/` and templates under `views/admin/`.
* Namespaced everything with the `LABT_` prefix.
* All user-facing strings wrapped in `__()` / `esc_html__()` with text domain `landing-ab-test`; added `Text Domain` and `Domain Path` plugin headers.
* Added `Requires at least` and `Requires PHP` plugin headers.
* CSS and JS auto-versioned via `filemtime()` for reliable cache busting.

**Country picker**

* Replaced the ~60-entry subset with the full ISO 3166-1 alpha-2 list (~249 countries), grouped by UN subregion.
* New `labt_country_list` filter so other plugins or themes can add/remove countries without editing the core file.
* Vanilla-JS chip-style dropdown with live search, chips, "+N more" collapse, and an "N selected" summary. Progressive enhancement over the native `<select multiple>`.

**UX pass**

* Redirection method dropdown moved above the Variant cards (it governs them).
* Pure-CSS `:has()` rule hides the country fields when Random mode is selected.
* Live permalink preview chip updates as you change a variant page, without a save.
* Inline duplicate warning catches Original == A, Original == B, or A == B before you hit save.
* Gutenberg-style toggle for the campaign-active checkbox.

**Security + correctness**

* New **Trusted proxy header** setting (Direct / Cloudflare / X-Real-IP / X-Forwarded-For). The default is "Direct". On sites behind Cloudflare, nginx, or a load balancer you MUST select the matching option for geo targeting to resolve correctly. This closes a spoofing vulnerability where any visitor could forge a proxy header.
* Original page now validated the same way as Variant A and B (must be a published page).
* Silent "cannot activate campaign" failures replaced with explicit admin notices that explain why.
* Country overlap between A and B now surfaces a warning on save.
* All `$_POST` / `$_GET` / `$_COOKIE` access runs through `wp_unslash()` before sanitize.
* Static-cached MaxMind Reader so the `.mmdb` file is memory-mapped once per request, not per redirect.

**Analytics**

* New `wp_landing_ab_events` table created on activation with proper indexes.
* Assignment events recorded on first bucketing (random + geo modes). Visitor identity is `sha1(IP + User-Agent + wp_salt)`, no raw IP stored.
* `[landing_ab_conversion]` shortcode records conversions on a success page.
* New **Analytics** admin submenu with visits / conversions / conversion rate per variant and a 7/30/all-time filter.
* CSV export of the raw event log.

**Admin tools**

* "Reset my cookies" button clears all three plugin cookies (assignment, geo cache, conversion dedup) from the admin's browser.
* "Preview a specific variant" opens the Original URL with `?lab_preview_variant=a|b`.
* "Preview as a country" opens the Original URL with `?lab_preview_country=XX`.
* "Clear stats for this campaign" button on the Analytics page (destructive; requires JS confirm and a nonce).

**Submission readiness**

* Added `uninstall.php` that drops the custom table, deletes plugin options, and clears stale transients on `Delete`.
* Bundled `LICENSE` file with full GPLv2 text.
* Expanded readme with FAQ and screenshots sections.

= 1.2.0 =
* Added support for the site home page as the original A/B test target.

= 1.1.0 =
* Added geo-location redirection by country using GeoLite2.
* Added helper for local testing with override IPs.

= 1.0.0 =
* Initial release with sticky A/B testing functionality.

== Upgrade Notice ==

= 2.10.0 =
Fixes a site-wide fatal error on PHP 7.3 to 8.0 and speeds up visit recording. The visits table's indexes are updated once, automatically (no data changes); on very large tables this takes a moment, so back up first as with any update that changes tables.

= 2.9.2 =
Code clean-up only. No change to screens, settings or data.

= 2.9.1 =
Fixes the monthly country database update not resuming after reactivation. No database changes.

= 2.9.0 =
Analytics polish: Variant B is orange instead of red, the time range applies straight away, and card page names link to the page. No database changes.

= 2.8.0 =
Adds day by day and by country tables to Analytics and History. Requires WordPress 5.3 or later. No database changes.

= 2.7.0 =
Analytics now shows who is ahead and how confident you can be, and warns about setups that make the numbers wrong. No database changes.

= 2.6.0 =
Switches the bundled country database to DB-IP (open licence) and makes monthly updates a single checkbox. No database changes.

= 2.5.0 =
Canonical links on variants during tests, Cloudflare country support, optional MaxMind updates. No database changes. Updating from 2.1 or older? Your data moves to the new test-history tables automatically (see 2.2.0). Back up first, as with any update that changes tables.

= 2.4.0 =
Three-step Settings, conversion-page detection, and "send everyone to the winner" after a test. No database changes.

= 2.3.0 =
Adds the History screen. "Clear stats" moved to each test's History page as "Delete this test".

= 2.2.0 =
Adds a test history table. Existing data is migrated automatically on the first page view after updating, and running tests keep running with the same visitors. Back up your database before updating, as with any update that changes database tables.

= 2.1.0 =
More accurate visitor and conversion counts: bots are no longer counted, people sharing a network are no longer merged, and conversion rates can no longer exceed 100%. Numbers from before this version may be slightly inflated by bots.

= 2.0.2 =
Important if your Original page is the Home Page (every page was being redirected) or if you run ads to your landing page (tracking parameters were being dropped). Recommended for all users.

= 2.0.1 =
Fixes settings not sticking (Active switch, variant pages, trusted proxy header), Geo Location conversions not being counted, and layout overflow on the Settings screen. Recommended for all users.

= 2.0.0 =
Significant refactor plus analytics. If your site is behind Cloudflare, nginx, or a load balancer, open Settings and pick the matching "Trusted proxy header" option. The default changed to "Direct" for security.

== License ==

This plugin is licensed under the GPLv2 or later. See the bundled `LICENSE` file or https://www.gnu.org/licenses/gpl-2.0.html for the full text.
