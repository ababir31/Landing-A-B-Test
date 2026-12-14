<?php
/**
 * Activation + schema installer for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class does
 * -----------------------------------------------------------------------------
 *  Creates (and on upgrade, modifies) the custom MySQL table where analytics
 *  events are stored:
 *
 *      {prefix}landing_ab_events
 *
 *  The table records two kinds of events — "assignment" (visitor was first
 *  bucketed into Variant A or B) and "conversion" (visitor hit the
 *  conversion shortcode after being assigned). See LABT_Analytics for the
 *  recording and query logic.
 *
 * -----------------------------------------------------------------------------
 *  Two entry points
 * -----------------------------------------------------------------------------
 *   1. install()       — called from register_activation_hook() in the main
 *                        plugin file. Runs when the admin clicks "Activate".
 *
 *   2. maybe_install() — called from admin_init. Re-runs install() if the
 *                        stored schema version differs from the constant
 *                        below. This covers edge cases like:
 *                          - Plugin files were copied in without clicking
 *                            Activate (e.g. an FTP update).
 *                          - A future version bumps the schema and the
 *                            admin doesn't deactivate/reactivate.
 *                        get_option() is cached by WP so this is cheap.
 *
 * -----------------------------------------------------------------------------
 *  Why dbDelta and not raw CREATE TABLE
 * -----------------------------------------------------------------------------
 *  dbDelta compares our desired schema against what's in MySQL and emits
 *  ALTER TABLE for differences. We use it for both initial install and for
 *  future column additions — so upgrades are automatic as long as the SQL
 *  is written in dbDelta's picky style (see the comment on $sql below).
 *
 * -----------------------------------------------------------------------------
 *  What we deliberately DO NOT do
 * -----------------------------------------------------------------------------
 *   - Drop the table on deactivation. Admins routinely deactivate plugins
 *     while debugging and would lose their stats. DROP lives in uninstall.php
 *     (added in Phase 7) which only runs on "Delete", not on "Deactivate".
 *
 *   - Store any PII. The visitor_hash column is a salted SHA-1 of a
 *     random per-visitor ID (legacy rows: IP + user-agent) — not reversible.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the database tables. See the file header for details.
 */
class LABT_Activator {

	/**
	 * Schema version. Bump this whenever you change the table shape so
	 * maybe_install() picks up the change and calls dbDelta again.
	 *
	 * This is NOT the plugin version — they advance independently.
	 *
	 *   1.0  events table                         (plugin 2.0 – 2.1)
	 *   2.0  campaigns table + events.campaign_id (plugin 2.2)
	 *   2.1  events indexes: 5 → 2 (plugin 2.9.3), see drop_unused_indexes()
	 */
	const SCHEMA_VERSION = '2.1';

	/**
	 * Events indexes that no query uses any more (dropped by the 2.1
	 * upgrade). dbDelta() only adds indexes, never removes them.
	 */
	const UNUSED_EVENT_INDEXES = array( 'campaign_stats', 'campaign_event', 'created_at', 'visitor_campaign' );

	/**
	 * Name of the option that remembers the installed schema version.
	 */
	const SCHEMA_VERSION_OPTION = 'landing_ab_test_schema_version';

	/**
	 * Short-lived option used as a lock so two simultaneous requests can't
	 * run the upgrade (and the data migration) twice.
	 */
	const UPGRADE_LOCK_OPTION = 'landing_ab_test_upgrade_lock';

	/**
	 * Returns the fully-qualified events table name (with prefix).
	 *
	 * @return string e.g. "wp_landing_ab_events"
	 */
	public static function events_table() {
		global $wpdb;
		return $wpdb->prefix . 'landing_ab_events';
	}

	/**
	 * Creates or upgrades both tables, then migrates data if coming from
	 * an older schema.
	 *
	 * Safe to call repeatedly — dbDelta diffs against the current schema
	 * and only runs ALTER TABLE when needed; the migration skips anything
	 * already migrated.
	 *
	 * Called from:
	 *   - register_activation_hook()  (user clicks Activate)
	 *   - maybe_install()             (any request, when the version differs)
	 */
	public static function install() {
		global $wpdb;

		$from            = (string) get_option( self::SCHEMA_VERSION_OPTION, '' );
		$events          = self::events_table();
		$campaigns       = LABT_Campaigns::table();
		$charset_collate = $wpdb->get_charset_collate();

		/*
		 * dbDelta style guide (from WP core):
		 *   - Each field on its own line.
		 *   - Lowercase field types with explicit length: bigint(20), char(1).
		 *   - Uppercase SQL keywords: CREATE TABLE, PRIMARY KEY, KEY.
		 *   - EXACTLY TWO SPACES between "PRIMARY KEY" and "(id)".
		 *   - Use KEY, never INDEX.
		 *   - No apostrophes or backticks around field names.
		 *
		 * Events columns:
		 *   id               Auto-inc primary key.
		 *   event_type       'assignment' or 'conversion'.
		 *   variant          'a' / 'b' — the variant the visitor saw; 'o' for a
		 *                    geo visitor whose country is on neither list and
		 *                    stayed on the Original (assignment only).
		 *   campaign_id      The campaign (test run) this event belongs to.
		 *   original_page_id The Original page at the time. Kept for
		 *                    reference and for the pre-2.0 migration.
		 *   visitor_hash     Salted SHA-1 of the cookie's random visitor ID
		 *                    (legacy: IP + UA). Opaque, non-PII, 40 hex
		 *                    chars. Used for dedup and joining conversions.
		 *   country          2-letter ISO code when known (geo mode), NULL
		 *                    otherwise.
		 *   created_at       UTC timestamp when the event happened.
		 *
		 * Indexes (every visit writes to each one, so only the two the
		 * queries need):
		 *   campaign_time    Analytics, trend, countries and CSV: one test,
		 *                    one event type, a date range.
		 *   visitor_cmp      Duplicate check per visit + the conversion join.
		 */
		$sql_events = "CREATE TABLE $events (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(20) NOT NULL,
			variant char(1) NOT NULL,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			original_page_id bigint(20) unsigned NOT NULL,
			visitor_hash char(40) NOT NULL,
			country char(2) DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY campaign_time (campaign_id, event_type, created_at),
			KEY visitor_cmp (visitor_hash, campaign_id)
		) $charset_collate;";

		/*
		 * Campaigns: one row per test run. See LABT_Campaigns for the
		 * lifecycle. countries_* and final_stats hold JSON.
		 */
		$sql_campaigns = "CREATE TABLE $campaigns (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			original_page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variant_a_page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variant_b_page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			method varchar(10) NOT NULL DEFAULT 'random',
			countries_a text,
			countries_b text,
			cookie_key varchar(20) NOT NULL DEFAULT '',
			started_at datetime DEFAULT NULL,
			ended_at datetime DEFAULT NULL,
			winner varchar(4) DEFAULT NULL,
			notes text,
			final_stats text,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) $charset_collate;";

		// dbDelta() lives in wp-admin/includes/upgrade.php, which isn't
		// loaded during a normal frontend request.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_events );
		dbDelta( $sql_campaigns );

		if ( version_compare( '' === $from ? '0' : $from, '2.0', '<' ) ) {
			LABT_Campaigns::migrate_from_v1();
		}
		// After the migration above, which still filters by original_page_id.
		self::drop_unused_indexes();

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Removes the events indexes listed in UNUSED_EVENT_INDEXES, where they
	 * exist. Each one cost a write on every visit and none is read (see the
	 * index notes in install()). Safe to run again: missing ones are skipped.
	 */
	private static function drop_unused_indexes() {
		global $wpdb;
		$table    = self::events_table();
		$existing = $wpdb->get_col( "SHOW INDEX FROM $table", 2 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name from $wpdb->prefix; schema change.
		foreach ( array_intersect( self::UNUSED_EVENT_INDEXES, array_unique( (array) $existing ) ) as $index ) {
			$wpdb->query( "ALTER TABLE $table DROP INDEX $index" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed names from UNUSED_EVENT_INDEXES; schema upgrade.
		}
	}

	/**
	 * Runs install() when the stored schema version doesn't match.
	 *
	 * Hooked to `init` (every request) so an upgraded plugin migrates on the
	 * very first request — front end included — instead of waiting for an
	 * admin to log in while running tests can't record. The common case
	 * costs one cached get_option().
	 *
	 * add_option() is atomic (unique option_name), so it doubles as a lock:
	 * only one request runs the upgrade; a lock older than 5 minutes is
	 * treated as stale (e.g. a request that died mid-upgrade).
	 */
	public static function maybe_install() {
		if ( get_option( self::SCHEMA_VERSION_OPTION ) === self::SCHEMA_VERSION ) {
			return;
		}
		if ( ! add_option( self::UPGRADE_LOCK_OPTION, time(), '', 'no' ) ) {
			if ( time() - (int) get_option( self::UPGRADE_LOCK_OPTION ) < 300 ) {
				return; // another request is upgrading right now.
			}
			update_option( self::UPGRADE_LOCK_OPTION, time(), false );
		}
		self::install();
		delete_option( self::UPGRADE_LOCK_OPTION );
	}
}
