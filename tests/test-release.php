<?php
// phpcs:ignoreFile -- test file. Phase 7: canonical, Cloudflare country, GeoIP updater.

suite( 'SEO: canonical on variants' );

test( 'running test: variant pages point their canonical at the Original', function () {
	labt_reset();
	labt_visit( 10 );
	check_same( 'http://example.test/offer/', LABT_SEO::filter_url( 'http://example.test/offer-b/' ) );
	check_same( 'http://example.test/offer/', LABT_SEO::filter_core_canonical( 'http://example.test/offer-b/', (object) array( 'ID' => 10 ) ) );
} );

test( 'Original, other pages, and other posts asked about keep their own canonical', function () {
	labt_reset();
	labt_visit( 2 );
	check_same( 'http://example.test/offer/', LABT_SEO::filter_url( 'http://example.test/offer/' ) );
	labt_visit( 5 );
	check_same( 'http://example.test/about/', LABT_SEO::filter_url( 'http://example.test/about/' ) );
	// core asks about a specific post (e.g. in a list) while viewing a variant
	labt_visit( 10 );
	check_same( 'http://example.test/about/', LABT_SEO::filter_core_canonical( 'http://example.test/about/', (object) array( 'ID' => 5 ) ) );
} );

test( 'no running test → canonical untouched; Home Page as Original → home URL', function () {
	labt_reset( array( 'campaign_active' => 0 ) );
	labt_visit( 7 );
	check_same( 'http://example.test/offer-a/', LABT_SEO::filter_url( 'http://example.test/offer-a/' ) );
	labt_reset( array( 'original_page_id' => 0 ) );
	labt_visit( 7 );
	check_same( 'http://example.test/', LABT_SEO::filter_url( 'http://example.test/offer-a/' ) );
} );

suite( 'Geo: Cloudflare country header' );

test( 'Cloudflare mode uses CF-IPCountry (no database lookup needed)', function () {
	labt_reset( array( 'redirection_method' => 'geo', 'trusted_proxy_header' => 'cloudflare' ) );
	$_COOKIE = array();
	$_SERVER['REMOTE_ADDR']       = '127.0.0.1'; // would not resolve in the database
	$_SERVER['HTTP_CF_IPCOUNTRY'] = 'BD';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
	unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
} );

test( 'header ignored unless the site is set to Cloudflare; XX / T1 / junk ignored', function () {
	$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
	check_same( '', LABT_Geo::country_from_cloudflare( 'direct' ) );
	check_same( '', LABT_Geo::country_from_cloudflare( 'x_forwarded_for' ) );
	check_same( 'US', LABT_Geo::country_from_cloudflare( 'cloudflare' ) );
	foreach ( array( 'XX', 'T1', 'USA', 'u', '<b>' ) as $bad ) {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = $bad;
		check_same( '', LABT_Geo::country_from_cloudflare( 'cloudflare' ), $bad );
	}
	unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
} );

test( 'without the header, Cloudflare mode falls back to the IP lookup', function () {
	unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.8';
	check_same( 'US', LABT_Geo::resolve_country( 'cloudflare' ) );
	unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
} );

suite( 'GeoIP updater (DB-IP monthly release)' );

/**
 * Fake download.db-ip.com. $releases maps 'YYYY-MM' → body (gz bytes) or an
 * HTTP code (int). Anything else → 404. Logs requested URLs.
 */
function labt_fake_dbip( array $releases ) {
	$GLOBALS['labt_http_log'] = array();
	LABT_GeoIP_Updater::$http = function ( $url, $args ) use ( $releases ) {
		$GLOBALS['labt_http_log'][] = $url;
		if ( ! preg_match( '#^https://download\.db-ip\.com/free/dbip-country-lite-(\d{4}-\d{2})\.mmdb\.gz$#', $url, $m ) ) {
			return array( 'response' => array( 'code' => 400 ), 'body' => '' );
		}
		$r = $releases[ $m[1] ] ?? 404;
		return is_int( $r )
			? array( 'response' => array( 'code' => $r ), 'body' => '' )
			: array( 'response' => array( 'code' => 200 ), 'body' => $r );
	};
}

/** A release like DB-IP's: the bundled .mmdb, gzipped (or $raw gzipped). */
function labt_dbip_gz( $raw = null ) {
	return gzencode( null === $raw ? file_get_contents( LABT_PLUGIN_DIR . LABT_Geo::DB_RELATIVE_PATH ) : $raw );
}

function labt_geoip_fresh( $now = '2027-02-10 12:00:00' ) {
	labt_reset();
	LABT_GeoIP_Updater::delete_files();
	LABT_Geo::reset_reader();
	LABT_GeoIP_Updater::$http = null;
	LABT_GeoIP_Updater::$now  = strtotime( $now . ' UTC' );
}

test( 'bundled file is DB-IP Lite and is the release in use by default', function () {
	labt_geoip_fresh();
	$r = new \MaxMind\Db\Reader( LABT_PLUGIN_DIR . LABT_Geo::DB_RELATIVE_PATH );
	check_same( 'DBIP-Country-Lite', $r->metadata()->databaseType );
	$r->close();
	check_same( '2026-12', LABT_GeoIP_Updater::release_in_use() );
	check_same( 'bundled', LABT_Geo::database_info()['source'] );
} );

test( 'off by default: the weekly task never downloads; switching on/off (un)schedules it', function () {
	labt_geoip_fresh();
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	check_same( false, LABT_GeoIP_Updater::is_enabled() );
	LABT_GeoIP_Updater::run_scheduled();
	check_same( array(), $GLOBALS['labt_http_log'] );
	LABT_GeoIP_Updater::set_enabled( true );
	check( false !== wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ), 'scheduled' );
	LABT_GeoIP_Updater::set_enabled( false );
	check_same( false, wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ) );
} );

test( 'deactivate then reactivate (or re-save with the box ticked) brings the weekly check back', function () {
	labt_geoip_fresh();
	LABT_GeoIP_Updater::set_enabled( true );
	wp_clear_scheduled_hook( LABT_GeoIP_Updater::CRON_HOOK ); // what deactivation does
	LABT_GeoIP_Updater::ensure_schedule();                   // activation
	check( false !== wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ), 'restored on activation' );
	wp_clear_scheduled_hook( LABT_GeoIP_Updater::CRON_HOOK );
	LABT_GeoIP_Updater::set_enabled( true );                 // save with the box still ticked
	check( false !== wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ), 'restored on save' );
	LABT_GeoIP_Updater::set_enabled( false );
	LABT_GeoIP_Updater::ensure_schedule();
	check_same( false, wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ), 'stays off when switched off' );
} );

test( 'new release: downloaded from DB-IP (no key), installed in uploads, used for lookups', function () {
	labt_geoip_fresh();
	LABT_GeoIP_Updater::set_enabled( true );
	check_same( 'bundled', LABT_Geo::database_info()['source'] ); // reader already open on the bundled file
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	LABT_GeoIP_Updater::run_scheduled();
	check_same( array( 'https://download.db-ip.com/free/dbip-country-lite-2027-02.mmdb.gz' ), $GLOBALS['labt_http_log'] );
	$path = LABT_GeoIP_Updater::downloaded_path();
	check( '' !== $path, 'installed' );
	check( file_exists( dirname( $path ) . '/.htaccess' ) && file_exists( dirname( $path ) . '/index.php' ), 'folder protected' );
	check_same( array(), glob( dirname( $path ) . '/tmp-*' ), 'no temporary files left' );
	check_same( 'downloaded', LABT_Geo::database_info()['source'] );
	check_same( 'US', LABT_Geo::lookup_country( '8.8.8.8' ) );
	$s = LABT_GeoIP_Updater::get();
	check_same( array( '2027-02', '' ), array( $s['installed_release'], $s['last_error'] ) );
} );

test( "this month's release not out yet (404) → last month's is used", function () {
	labt_geoip_fresh( '2027-03-01 01:00:00' );
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	$res = LABT_GeoIP_Updater::update_now();
	check( $res['ok'], 'ok' );
	check_same( 2, count( $GLOBALS['labt_http_log'] ) );
	check_same( '2027-02', LABT_GeoIP_Updater::get()['installed_release'] );
} );

test( 'already newest → nothing downloaded (at most one download a month)', function () {
	labt_geoip_fresh( '2026-12-20 12:00:00' ); // bundled file is the 2026-12 release
	labt_fake_dbip( array( '2026-12' => labt_dbip_gz() ) );
	$res = LABT_GeoIP_Updater::update_now();
	check( $res['ok'] && false !== strpos( $res['message'], 'newest' ), 'reported as current' );
	check_same( array(), $GLOBALS['labt_http_log'], 'no request' );
	// after a download, the next weekly check in the same month is also skipped
	labt_geoip_fresh( '2027-02-10 12:00:00' );
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	LABT_GeoIP_Updater::update_now();
	LABT_GeoIP_Updater::update_now();
	check_same( 1, count( $GLOBALS['labt_http_log'] ) );
} );

test( 'January looks back to December of the previous year', function () {
	LABT_GeoIP_Updater::$now = strtotime( '2028-01-03 00:00:00 UTC' );
	check_same( array( '2028-01', '2027-12' ), LABT_GeoIP_Updater::candidate_releases() );
} );

test( 'server error, network error → clear message, nothing changed', function () {
	labt_geoip_fresh();
	labt_fake_dbip( array( '2027-02' => 503 ) );
	$res = LABT_GeoIP_Updater::update_now();
	check( ! $res['ok'] && false !== strpos( $res['message'], '503' ), '503' );
	LABT_GeoIP_Updater::$http = function () { return new WP_Error( 'x', 'timed out' ); };
	$res = LABT_GeoIP_Updater::update_now();
	check( ! $res['ok'] && false !== strpos( $res['message'], 'timed out' ), 'network' );
	check( '' !== LABT_GeoIP_Updater::get()['last_error'], 'error stored' );
	check_same( '', LABT_GeoIP_Updater::downloaded_path() );
} );

test( 'damaged download, or a file that is not a working country database → rejected', function () {
	labt_geoip_fresh();
	labt_fake_dbip( array( '2027-02' => 'this is not gzip' ) );
	check( false !== strpos( LABT_GeoIP_Updater::update_now()['message'], 'damaged' ), 'not gzip' );
	$gz = labt_dbip_gz();
	labt_fake_dbip( array( '2027-02' => substr( $gz, 0, (int) ( strlen( $gz ) / 2 ) ) ) );
	check( false !== strpos( LABT_GeoIP_Updater::update_now()['message'], 'damaged' ), 'truncated' );
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz( 'garbage garbage garbage' ) ) );
	check( false !== strpos( LABT_GeoIP_Updater::update_now()['message'], 'could not be read' ), 'not an mmdb' );
	check_same( '', LABT_GeoIP_Updater::downloaded_path() );
	check_same( '', LABT_GeoIP_Updater::get()['installed_release'] );
} );

/**
 * Builds a tiny, valid .mmdb (MaxMind DB format) for tests: IPv4, one tree
 * node whose two records both point at $data, so every address returns it.
 */
function labt_mmdb_encode( $v ) {
	if ( is_array( $v ) && array_keys( $v ) === range( 0, count( $v ) - 1 ) && $v ) {
		$out = chr( count( $v ) ) . chr( 11 - 7 ); // array (extended type 11)
		foreach ( $v as $item ) { $out .= labt_mmdb_encode( $item ); }
		return $out;
	}
	if ( is_array( $v ) ) { // map (type 7), also used for the empty array
		$out = chr( ( 7 << 5 ) | count( $v ) );
		foreach ( $v as $k => $item ) { $out .= labt_mmdb_encode( (string) $k ) . labt_mmdb_encode( $item ); }
		return $out;
	}
	if ( is_int( $v ) ) { // uint32 (type 6), 4 bytes
		return chr( ( 6 << 5 ) | 4 ) . pack( 'N', $v );
	}
	return chr( ( 2 << 5 ) | strlen( $v ) ) . $v; // utf8 string (type 2), < 29 bytes
}
function labt_mmdb_build( $database_type, array $data ) {
	$node_count = 1;
	$pointer    = $node_count + 16; // data record: node_count + 16 + offset 0
	$tree       = substr( pack( 'N', $pointer ), 1 ) . substr( pack( 'N', $pointer ), 1 ); // record_size 24
	$meta       = array(
		'binary_format_major_version' => 2,
		'binary_format_minor_version' => 0,
		'build_epoch'                 => 1798761600,
		'database_type'               => $database_type,
		'description'                 => array( 'en' => 'test' ),
		'ip_version'                  => 4,
		'languages'                   => array( 'en' ),
		'node_count'                  => $node_count,
		'record_size'                 => 24,
	);
	return $tree . str_repeat( "\0", 16 ) . labt_mmdb_encode( $data ) . "\xAB\xCD\xEFMaxMind.com" . labt_mmdb_encode( $meta );
}

test( 'readable .mmdb that is the wrong kind, or has no country codes → rejected', function () {
	labt_geoip_fresh();
	labt_fake_dbip( array( '2027-02' => gzencode( labt_mmdb_build( 'Test-ASN', array( 'country' => array( 'iso_code' => 'US' ) ) ) ) ) );
	check( false !== strpos( LABT_GeoIP_Updater::update_now()['message'], 'Nothing was changed' ), 'not a country database' );
	labt_fake_dbip( array( '2027-02' => gzencode( labt_mmdb_build( 'DBIP-Country-Lite', array( 'continent' => array( 'code' => 'NA' ) ) ) ) ) );
	check( false !== strpos( LABT_GeoIP_Updater::update_now()['message'], 'not a working country database' ), 'no country codes' );
	check_same( '', LABT_GeoIP_Updater::downloaded_path() );
	// the builder itself is sound: a proper one is accepted
	labt_fake_dbip( array( '2027-02' => gzencode( labt_mmdb_build( 'DBIP-Country-Lite', array( 'country' => array( 'iso_code' => 'US' ) ) ) ) ) );
	check( LABT_GeoIP_Updater::update_now()['ok'], 'tiny valid country database accepted' );
	LABT_GeoIP_Updater::delete_files();
	LABT_Geo::reset_reader();
} );

test( 'a downloaded file that later breaks falls back to the bundled database', function () {
	labt_geoip_fresh();
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	LABT_GeoIP_Updater::update_now();
	file_put_contents( LABT_GeoIP_Updater::downloaded_path(), 'corrupted' );
	LABT_Geo::reset_reader();
	check_same( 'bundled', LABT_Geo::database_info()['source'] );
	check_same( 'US', LABT_Geo::lookup_country( '8.8.8.8' ) );
	LABT_GeoIP_Updater::delete_files();
	LABT_Geo::reset_reader();
} );

suite( 'Uninstall' );

test( 'uninstall removes options, the scheduled update, downloaded files and both tables', function () {
	labt_geoip_fresh();
	LABT_GeoIP_Updater::set_enabled( true );
	labt_fake_dbip( array( '2027-02' => labt_dbip_gz() ) );
	LABT_GeoIP_Updater::update_now();
	update_option( 'landing_ab_test_winner', array( 'campaign_id' => 1 ) );
	$dir = dirname( LABT_GeoIP_Updater::downloaded_path() );
	check( is_dir( $dir ), 'precondition: download folder exists' );

	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'landing-ab-test/landing-ab-test.php' );
	}
	include LABT_PLUGIN_DIR . 'uninstall.php';

	foreach ( array( 'landing_ab_test_options', 'landing_ab_test_winner', 'landing_ab_test_geoip' ) as $opt ) {
		check_same( false, get_option( $opt, false ), $opt );
	}
	check_same( false, wp_next_scheduled( LABT_GeoIP_Updater::CRON_HOOK ) );
	check( ! is_dir( $dir ), 'download folder removed' );
	global $wpdb;
	check_same( null, $wpdb->get_var( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'wp_landing_ab_campaigns'" ), 'campaigns table dropped' );
	check_same( null, $wpdb->get_var( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'wp_landing_ab_events'" ), 'events table dropped' );
	LABT_GeoIP_Updater::$http = null;
	LABT_GeoIP_Updater::$now  = null;
	LABT_Geo::reset_reader();
	labt_reset(); // rebuild for any later suites
} );
