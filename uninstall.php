<?php
/**
 * Landing A/B Test — uninstall routine.
 *
 * -----------------------------------------------------------------------------
 *  When this runs
 * -----------------------------------------------------------------------------
 *  WordPress executes this file ONLY when the admin clicks "Delete" on the
 *  Plugins screen — NOT on "Deactivate". That distinction is important: we
 *  deliberately keep the analytics events table through a deactivation so
 *  admins who are just troubleshooting another plugin don't lose their
 *  stats. See the Phase 5 activator docblock for the full rationale.
 *
 * -----------------------------------------------------------------------------
 *  What this removes
 * -----------------------------------------------------------------------------
 *   - wp_options row: landing_ab_test_options           (settings)
 *   - wp_options row: landing_ab_test_schema_version    (installer marker)
 *   - wp_options row: landing_ab_test_winner            ("send everyone to the winner")
 *   - wp_options row: landing_ab_test_geoip             (monthly-update switch + status)
 *   - WP-Cron event : labt_geoip_update                 (weekly database download)
 *   - Folder       : wp-content/uploads/labt-geoip/     (downloaded country database)
 *   - Custom table : {prefix}landing_ab_events          (analytics rows)
 *   - Custom table : {prefix}landing_ab_campaigns       (test history)
 *   - Transient    : settings_errors                    (stale flash notices)
 *
 * -----------------------------------------------------------------------------
 *  What this does NOT remove
 * -----------------------------------------------------------------------------
 *   - Cookies in visitors' browsers. They live client-side and will expire
 *     naturally (max 30 days — the A/B assignment cookie lifetime).
 *   - vendor/dbip-country-lite.mmdb — WordPress deletes the plugin directory
 *     wholesale after this file runs, so the DB file goes with it.
 *
 * -----------------------------------------------------------------------------
 *  Safety guard
 * -----------------------------------------------------------------------------
 *  WP_UNINSTALL_PLUGIN is set by WordPress ONLY while the uninstall process
 *  is running. If someone requests this file directly (e.g. by typing its
 *  URL), the constant isn't defined and we exit immediately.
 *
 * @package Landing_AB_Test
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/*
 * Delete persisted plugin state.
 *
 * We call delete_option() rather than touching the wp_options table
 * directly so WordPress properly invalidates the object cache.
 */
delete_option( 'landing_ab_test_options' );
delete_option( 'landing_ab_test_schema_version' );
delete_option( 'landing_ab_test_upgrade_lock' );
delete_option( 'landing_ab_test_winner' );
delete_option( 'landing_ab_test_geoip' ); // monthly-update switch + status.
wp_clear_scheduled_hook( 'labt_geoip_update' );

/*
 * Country database downloaded by the monthly DB-IP update
 * (wp-content/uploads/labt-geoip/). Plain PHP here: the plugin's classes
 * are not loaded during uninstall.
 */
$labt_uploads = wp_upload_dir( null, false );
if ( ! empty( $labt_uploads['basedir'] ) ) {
	$labt_dir = rtrim( $labt_uploads['basedir'], '/\\' ) . '/labt-geoip';
	if ( is_dir( $labt_dir ) ) {
		foreach ( (array) scandir( $labt_dir ) as $labt_name ) {
			if ( is_file( $labt_dir . '/' . $labt_name ) ) {
				@unlink( $labt_dir . '/' . $labt_name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $labt_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

/*
 * Any transient settings_errors stashed by persist_admin_notices() just
 * before a redirect — typically consumed on the next admin pageview and
 * then gone, but on an "activate → delete without visiting admin" cycle
 * one could linger. Belt and braces.
 */
delete_transient( 'settings_errors' );

/*
 * Drop the analytics events table.
 *
 * We can't use dbDelta for a DROP (it only handles CREATE / ALTER), so we
 * issue a direct query. $table is built from $wpdb->prefix — not from any
 * user-supplied value — so SQL injection is not a concern here. The
 * `IF EXISTS` guard makes this safe to re-run on a fresh install where
 * the table was never created.
 */
$table           = $wpdb->prefix . 'landing_ab_events';
$campaigns_table = $wpdb->prefix . 'landing_ab_campaigns';

// phpcs:disable WordPress.DB.DirectDatabaseQuery
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
$wpdb->query( "DROP TABLE IF EXISTS `{$campaigns_table}`" );
// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:enable WordPress.DB.DirectDatabaseQuery
