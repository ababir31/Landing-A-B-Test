<?php
/**
 * Plugin Name:       Landing A/B Test
 * Plugin URI:        https://github.com/ababir/Landing-A-B-Test
 * Description:       A/B test WordPress landing pages with sticky random assignment or geo-location (country) redirection. Includes privacy-safe analytics.
 * Version:           2.10.0
 * Requires at least: 5.3
 * Requires PHP:      7.3
 * Author:            <a href="https://profiles.wordpress.org/ababir/">Abir</a>, <a href="https://profiles.wordpress.org/rsiddiqe/">Rasel</a>
 * Author URI:        https://profiles.wordpress.org/ababir/
 * Text Domain:       landing-ab-test
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Landing_AB_Test
 */

/*
 * =============================================================================
 *  BOOTSTRAP — this file is deliberately tiny
 * =============================================================================
 *
 *  All feature code lives under includes/ and views/. This file only:
 *    1. Blocks direct access.
 *    2. Defines plugin-wide constants.
 *    3. Loads Composer's autoloader for the MaxMind DB reader library.
 *    4. Requires each class / data file in load order.
 *    5. Hands control to LABT_Plugin::boot() which wires up WordPress hooks.
 *
 *  If you're new to the codebase, start by reading:
 *    - includes/class-labt-plugin.php       → hook orchestration (small)
 *    - includes/class-labt-settings.php     → admin UI and persistence
 *    - includes/class-labt-redirector.php   → frontend redirect logic
 *    - views/admin/settings-page.php        → the admin HTML
 *
 *  Naming conventions used throughout:
 *    - PHP constants start with   LABT_      (e.g. LABT_VERSION)
 *    - PHP classes  start with    LABT_      (e.g. LABT_Settings)
 *    - Option keys, cookie names, hook names use "landing_ab_test_" or
 *      "landing_ab_" — these are PERSISTED, so do not rename without a
 *      migration routine.
 * =============================================================================
 */

// Block direct access. If someone requests this file via its URL, ABSPATH
// won't be defined because WordPress hasn't bootstrapped. Exit silently.
defined( 'ABSPATH' ) || exit;

/*
 * ---------------------------------------------------------------------------
 *  Plugin constants
 * ---------------------------------------------------------------------------
 *  Defined once here, used everywhere. Centralising them makes it obvious
 *  which values are "plugin facts" versus data read from options.
 *
 *  Keep LABT_VERSION in sync with:
 *    - the "Version" header above
 *    - the "Stable tag" line in readme.txt
 *    - the Changelog entry in readme.txt
 *  WP directory guideline #15 requires all three to match.
 * ---------------------------------------------------------------------------
 */
define( 'LABT_VERSION', '2.10.0' );
define( 'LABT_PLUGIN_FILE', __FILE__ );
define( 'LABT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) ); // trailing slash.
define( 'LABT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );  // trailing slash.

/*
 * ---------------------------------------------------------------------------
 *  Composer autoloader (MaxMind DB reader, reads the .mmdb file)
 * ---------------------------------------------------------------------------
 *  The geo-targeting feature depends on geoip2/geoip2, installed via
 *  Composer into vendor/. We load the autoloader IF it exists but we do
 *  not hard-fail when it is missing — "Random" mode still works without
 *  the library. (The Redirector + Geo class gracefully degrade.)
 *
 *  If you forked this repo and geo-mode isn't working, check:
 *    - vendor/autoload.php exists                (run `composer install`)
 *    - vendor/dbip-country-lite.mmdb exists      (shipped in the repo; DB-IP, CC BY 4.0)
 * ---------------------------------------------------------------------------
 */
$labt_autoload = LABT_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $labt_autoload ) ) {
	require_once $labt_autoload;
}
unset( $labt_autoload );

/*
 * ---------------------------------------------------------------------------
 *  Load plugin files
 * ---------------------------------------------------------------------------
 *  Order matters: data + helper classes BEFORE the classes that use them,
 *  LABT_Plugin last (because boot() references the others).
 * ---------------------------------------------------------------------------
 */
require_once LABT_PLUGIN_DIR . 'includes/functions.php';             // Shared helpers (request check).
require_once LABT_PLUGIN_DIR . 'includes/countries.php';             // country data (functions only).
require_once LABT_PLUGIN_DIR . 'includes/class-labt-geo.php';        // IP + country lookup helper.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-activator.php';  // schema install + upgrade.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-campaigns.php';  // test runs (campaign records).
require_once LABT_PLUGIN_DIR . 'includes/class-labt-analytics.php';  // event recording + stats.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-redirector.php'; // frontend redirect logic.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-settings.php';   // admin UI + save handlers.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-setup-form.php'; // Save / Start / Stop form posts.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-history.php';    // history screen + actions.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-winner.php';     // "send everyone to the winner"
require_once LABT_PLUGIN_DIR . 'includes/class-labt-results.php';    // verdict + split check (statistics).
require_once LABT_PLUGIN_DIR . 'includes/class-labt-admin-bar.php';  // front-end admin bar menu.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-seo.php';        // canonical on variants.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-geoip-updater.php'; // optional monthly DB-IP updates.
require_once LABT_PLUGIN_DIR . 'includes/class-labt-plugin.php';     // main orchestrator.

/*
 * ---------------------------------------------------------------------------
 *  Activation hook
 * ---------------------------------------------------------------------------
 *  register_activation_hook() MUST be called from the main plugin file at
 *  load time — WordPress discovers it by scanning the source of the top
 *  plugin file. If we moved this call into a class method, it would never
 *  fire. LABT_Activator::install() creates the analytics events table via
 *  dbDelta.
 * ---------------------------------------------------------------------------
 */
register_activation_hook(
	__FILE__,
	static function () {
		LABT_Activator::install();
		// Deactivation cleared the weekly country-database check; restore it
		// if the update switch is still on.
		LABT_GeoIP_Updater::ensure_schedule();
	}
);

// Deactivation: stop the weekly country-database download (if one was set
// up). Settings and data are kept until the plugin is deleted.
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( LABT_GeoIP_Updater::CRON_HOOK );
	}
);

/*
 * ---------------------------------------------------------------------------
 *  Boot
 * ---------------------------------------------------------------------------
 *  A single call that wires every WordPress hook via each feature class's
 *  own register_hooks() method. Read LABT_Plugin::boot() to see the list.
 * ---------------------------------------------------------------------------
 */
LABT_Plugin::boot();
