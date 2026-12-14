<?php
/**
 * Test bootstrap: a tiny test runner + just enough WordPress stand-ins to
 * load the REAL plugin classes (redirector, geo) outside WordPress.
 *
 * What is real:   every plugin class (Redirector, Geo, Analytics, Settings,
 *                 Campaigns, Activator), countries.php, the MaxMind library
 *                 + .mmdb.
 * What is faked:  WordPress functions (options live in an array), and $wpdb —
 *                 an in-memory SQLite database with the events + campaigns
 *                 tables, so the plugin's SQL really runs.
 *
 * Run everything with:  tests/run.sh
 */

// phpcs:ignoreFile -- test scaffolding, not shipped code.

error_reporting( E_ALL );
ob_start(); // setcookie() needs headers not yet sent.

define( 'ABSPATH', __DIR__ . '/' );
define( 'LABT_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'COOKIEPATH', '/' );
define( 'COOKIE_DOMAIN', '' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'ARRAY_A', 'ARRAY_A' );

require LABT_PLUGIN_DIR . 'vendor/autoload.php';

// -----------------------------------------------------------------------------
//  Fake site state — each test calls labt_reset() then tweaks what it needs.
// -----------------------------------------------------------------------------

/** Pages on the fake site: id => permalink. */
const LABT_TEST_PAGES = array(
	2  => 'http://example.test/offer/',
	5  => 'http://example.test/about/',
	7  => 'http://example.test/offer-a/',
	10 => 'http://example.test/offer-b/',
);

/**
 * Fresh fake site. $options override the plugin settings, which by default
 * describe a RUNNING random test (campaign 1, cookie key "c1").
 */
function labt_reset( array $options = array() ) {
	$GLOBALS['labt'] = array(
		'wp_options' => array(),
		'settings'   => array_merge(
			array(
				'campaign_id'          => 1,
				'cookie_key'           => 'c1',
				'campaign_name'        => 'Test',
				'original_page_id'     => 2,
				'variant_a_page_id'    => 7,
				'variant_b_page_id'    => 10,
				'campaign_active'      => 1,
				'redirection_method'   => 'random',
				'trusted_proxy_header' => 'direct',
				'variant_a_countries'  => array( 'US' ),
				'variant_b_countries'  => array( 'BD' ),
			),
			$options
		),
		'page_id'    => 0,     // ID of the page being viewed; 0 = not a page.
		'is_front'   => false, // viewing the site's front page?
		'is_admin'   => false,
		'admin_user' => false, // logged in with manage_options?
		'filters'    => array(), // hook => callable[]
		'headers'    => array(),
		'permalinks' => LABT_TEST_PAGES, // override to simulate plain permalinks
		'unpublished' => array(),        // page IDs get_post() reports as drafts
		'notices'    => array(),         // add_settings_error() calls
	);
	$GLOBALS['labt']['wp_options']['landing_ab_test_options'] = $GLOBALS['labt']['settings'];
	unset( $GLOBALS['labt']['settings'] );
	$GLOBALS['wpdb']->reset();
	$_COOKIE = array();
	$_GET    = array();
	$_SERVER = array(
		'REMOTE_ADDR'     => '127.0.0.1',
		'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1',
	);
}

/** Simulate a request query string (sets both QUERY_STRING and $_GET). */
function labt_query( $raw ) {
	$_SERVER['QUERY_STRING'] = $raw;
	parse_str( $raw, $_GET );
}

/** Simulate viewing a page. */
function labt_visit( $page_id, $is_front = false ) {
	$GLOBALS['labt']['page_id']  = $page_id;
	$GLOBALS['labt']['is_front'] = $is_front;
}

/** Thrown by the fake wp_redirect() so the redirector's `exit` never runs. */
class LABT_Test_Redirect extends Exception {
	public $url;
	public $status;
	public function __construct( $url, $status ) {
		parent::__construct( "redirect to $url" );
		$this->url    = $url;
		$this->status = $status;
	}
}

/**
 * Run the redirector for the current fake request.
 *
 * @return array{url: ?string, status: ?int}  url is null when no redirect.
 */
function labt_run_request() {
	try {
		LABT_Redirector::maybe_redirect_to_variant();
		return array( 'url' => null, 'status' => null );
	} catch ( LABT_Test_Redirect $r ) {
		return array( 'url' => $r->url, 'status' => $r->status );
	}
}

// -----------------------------------------------------------------------------
//  WordPress stand-ins (behaviour copied from core where it matters)
// -----------------------------------------------------------------------------

function add_action() {}
function add_filter() {}
function register_setting() {}
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_url( $s ) { return (string) $s; }
function home_url( $p = "" ) { return "http://example.test" . $p; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['labt']['wp_options'] ) ? $GLOBALS['labt']['wp_options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['labt']['wp_options'][ $name ] = $value; return true; }
function add_option( $name, $value = '', $dep = '', $autoload = null ) {
	if ( array_key_exists( $name, $GLOBALS['labt']['wp_options'] ) ) { return false; }
	$GLOBALS['labt']['wp_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) { unset( $GLOBALS['labt']['wp_options'][ $name ] ); return true; }
function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['labt']['notices'][] = $code; }
function get_the_title( $id ) { return array( 2 => 'Offer', 5 => 'About', 7 => 'Offer A', 10 => 'Offer B' )[ (int) $id ] ?? ''; }
function get_post( $id ) {
	if ( ! isset( LABT_TEST_PAGES[ (int) $id ] ) ) { return null; }
	return (object) array(
		'ID'          => (int) $id,
		'post_type'   => 'page',
		'post_status' => in_array( (int) $id, $GLOBALS['labt']['unpublished'], true ) ? 'draft' : 'publish',
	);
}

/** Shortcut: the plugin's saved settings array. */
function labt_settings() { return $GLOBALS['labt']['wp_options']['landing_ab_test_options']; }
function is_admin() { return $GLOBALS['labt']['is_admin']; }
function is_ssl() { return false; }
function is_user_logged_in() { return $GLOBALS['labt']['admin_user']; }
function current_user_can( $cap ) { return $GLOBALS['labt']['admin_user']; }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( $v ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_rand( $min, $max ) { return random_int( $min, $max ); }
function get_permalink( $id ) {
	$map = $GLOBALS['labt']['permalinks'] ?? LABT_TEST_PAGES;
	return $map[ (int) $id ] ?? false;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function nocache_headers() { $GLOBALS['labt']['headers']['Cache-Control'] = 'no-cache, must-revalidate, max-age=0'; }
function wp_redirect( $url, $status = 302 ) { throw new LABT_Test_Redirect( $url, $status ); }
function wp_safe_redirect( $url, $status = 302, $by = '' ) { wp_redirect( $url, $status ); }
/** Like core: same-host URLs pass, others get $fallback (filter allowed_redirect_hosts not modelled). */
function wp_validate_redirect( $url, $fallback = '' ) {
	$host = parse_url( $url, PHP_URL_HOST );
	return ( ! $host || 'example.test' === $host ) ? $url : $fallback;
}

/** Mirrors WP_Query::is_page(): empty $page means "any page" (core behaviour). */
function is_page( $page = '' ) {
	if ( ! $GLOBALS['labt']['page_id'] ) {
		return false;
	}
	if ( empty( $page ) ) {
		return true;
	}
	return in_array( (int) $GLOBALS['labt']['page_id'], array_map( 'intval', (array) $page ), true );
}
function is_front_page() { return $GLOBALS['labt']['is_front']; }

/** Simplified add_query_arg( array $args, string $url ). */
function add_query_arg( $args, $url ) {
	$parts = parse_url( $url );
	parse_str( $parts['query'] ?? '', $existing );
	$query = http_build_query( array_merge( $existing, $args ) );
	$base  = strtok( $url, '?' );
	return '' === $query ? $base : $base . '?' . $query;
}
function remove_query_arg( $keys, $url ) {
	$parts = parse_url( $url );
	parse_str( $parts['query'] ?? '', $existing );
	foreach ( (array) $keys as $k ) {
		unset( $existing[ $k ] );
	}
	$query = http_build_query( $existing );
	$base  = strtok( $url, '?' );
	return '' === $query ? $base : $base . '?' . $query;
}

function wp_salt( $scheme = 'auth' ) { return 'test-salt'; }
function get_date_from_gmt( $d, $f = 'Y-m-d H:i:s' ) { return $d; }
function get_charset_collate() { return ''; }
function current_time( $type, $gmt = false ) { return gmdate( 'Y-m-d H:i:s' ); }
function add_shortcode() {}
function add_filter_for_test( $hook, callable $fn ) { $GLOBALS['labt']['filters'][ $hook ][] = $fn; }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['labt']['filters'][ $hook ] ?? array() as $fn ) {
		$value = $fn( $value, ...$args );
	}
	return $value;
}

// -----------------------------------------------------------------------------
//  Fake $wpdb on in-memory SQLite (same columns as LABT_Activator's table)
// -----------------------------------------------------------------------------

class LABT_Test_WPDB {
	public $prefix = 'wp_';
	public $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->create_tables();
	}
	/** (Re)creates the tables; IF NOT EXISTS so reset() can restore after an uninstall test. */
	private function create_tables() {
		$this->pdo->exec(
			'CREATE TABLE IF NOT EXISTS wp_landing_ab_events (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				event_type TEXT NOT NULL, variant TEXT NOT NULL,
				campaign_id INTEGER NOT NULL DEFAULT 0,
				original_page_id INTEGER NOT NULL, visitor_hash TEXT NOT NULL,
				country TEXT NULL, created_at TEXT NOT NULL
			)'
		);
		$this->pdo->exec(
			"CREATE TABLE IF NOT EXISTS wp_landing_ab_campaigns (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				name TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'draft',
				original_page_id INTEGER NOT NULL DEFAULT 0,
				variant_a_page_id INTEGER NOT NULL DEFAULT 0,
				variant_b_page_id INTEGER NOT NULL DEFAULT 0,
				method TEXT NOT NULL DEFAULT 'random',
				countries_a TEXT, countries_b TEXT,
				cookie_key TEXT NOT NULL DEFAULT '',
				started_at TEXT, ended_at TEXT, winner TEXT, notes TEXT, final_stats TEXT,
				created_at TEXT NOT NULL, updated_at TEXT NOT NULL
			)"
		);
		$this->pdo->exec( "CREATE TABLE IF NOT EXISTS wp_posts ( ID INTEGER PRIMARY KEY, post_title TEXT NOT NULL DEFAULT '', post_type TEXT NOT NULL DEFAULT 'page', post_status TEXT NOT NULL DEFAULT 'publish', post_content TEXT NOT NULL DEFAULT '' )" );
	}
	public $insert_id = 0;
	public $posts     = 'wp_posts';
	/** Same as WordPress: escape LIKE wildcards with a backslash. */
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	/** MySQL's LIKE uses \ as escape character by default; SQLite needs it spelled out. */
	private function mysql_like( $query ) {
		// MySQL's SHOW INDEX (Key_name is column 2) → SQLite's index list.
		$query = preg_replace( '/^SHOW INDEX FROM (\w+)$/', "SELECT '$1' AS tbl, 0 AS non_unique, name AS key_name FROM pragma_index_list('$1')", trim( $query ) );
		return preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $query );
	}
	public function get_charset_collate() { return ''; }
	public function reset() {
		$this->create_tables();
		$this->pdo->exec( 'DELETE FROM wp_landing_ab_events' );
		$this->pdo->exec( 'DELETE FROM wp_landing_ab_campaigns' );
		$this->pdo->exec( 'DELETE FROM wp_posts' );
		$this->pdo->exec( "DELETE FROM sqlite_sequence" );
	}

	/** Mimics $wpdb->prepare() for %s / %d. */
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
			},
			$query
		);
	}
	public function get_var( $query ) {
		$query = $this->mysql_like( $query );
		$row = $this->pdo->query( $query )->fetch( PDO::FETCH_NUM );
		return $row ? $row[0] : null;
	}
	public function get_results( $query, $output = 'OBJECT' ) {
		$query = $this->mysql_like( $query );
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}
	public function get_row( $query, $output = 'OBJECT' ) {
		$query = $this->mysql_like( $query );
		$row = $this->pdo->query( $query )->fetch( PDO::FETCH_ASSOC );
		return $row ?: null;
	}
	public function get_col( $query, $x = 0 ) {
		$query = $this->mysql_like( $query );
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_COLUMN, $x );
	}
	public function query( $query ) {
		// MySQL's ALTER TABLE t DROP INDEX i → SQLite's DROP INDEX i.
		$query = preg_replace( '/^ALTER TABLE \w+ DROP INDEX (\w+)$/', 'DROP INDEX $1', trim( $query ) );
		return $this->pdo->exec( $query );
	}
	public function insert( $table, array $data, $format = null ) {
		$cols = implode( ', ', array_keys( $data ) );
		$qs   = implode( ', ', array_fill( 0, count( $data ), '?' ) );
		$ok   = $this->pdo->prepare( "INSERT INTO $table ($cols) VALUES ($qs)" )->execute( array_values( $data ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $ok;
	}
	public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
		$set  = implode( ', ', array_map( function ( $k ) { return "$k = ?"; }, array_keys( $data ) ) );
		$cond = implode( ' AND ', array_map( function ( $k ) { return "$k = ?"; }, array_keys( $where ) ) );
		return $this->pdo->prepare( "UPDATE $table SET $set WHERE $cond" )->execute( array_merge( array_values( $data ), array_values( $where ) ) );
	}
	public function delete( $table, array $where, $format = null ) {
		$cond = implode( ' AND ', array_map( function ( $k ) { return "$k = ?"; }, array_keys( $where ) ) );
		return $this->pdo->prepare( "DELETE FROM $table WHERE $cond" )->execute( array_values( $where ) );
	}
	/** Test helper: insert a raw row, e.g. with an old created_at. */
	public function raw_insert( $type, $variant, $hash, $created_at, $original = 2, $country = null, $campaign_id = 1 ) {
		$this->insert(
			'wp_landing_ab_events',
			array( 'event_type' => $type, 'variant' => $variant, 'campaign_id' => $campaign_id, 'original_page_id' => $original, 'visitor_hash' => $hash, 'country' => $country, 'created_at' => $created_at )
		);
	}
}
$GLOBALS['wpdb'] = new LABT_Test_WPDB();

/**
 * All recorded events as [type, original_id, variant, country] rows, oldest first.
 */
function labt_events() {
	$rows = $GLOBALS['wpdb']->get_results( 'SELECT event_type, original_page_id, variant, country FROM wp_landing_ab_events ORDER BY id' );
	return array_map(
		function ( $r ) { return array( $r['event_type'], (int) $r['original_page_id'], $r['variant'], $r['country'] ); },
		$rows
	);
}

/** Simulate a new, separate browser (no cookies) — same network by default. */
function labt_new_browser() {
	$_COOKIE = array();
}

/** Run the [landing_ab_conversion] shortcode as if a thank-you page loaded. */
function labt_convert() {
	return LABT_Analytics::render_conversion_shortcode();
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $message;
		public function __construct( $code = '', $message = '' ) { $this->message = $message; }
		public function get_error_message() { return $this->message; }
	}
}
define( 'LABT_TEST_UPLOADS', sys_get_temp_dir() . '/labt-test-uploads-' . getmypid() );
register_shutdown_function( function () {
	if ( is_dir( LABT_TEST_UPLOADS ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( LABT_TEST_UPLOADS, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) { $f->isDir() ? rmdir( $f ) : unlink( $f ); }
		rmdir( LABT_TEST_UPLOADS );
	}
} );

// Formatting / URL stubs (only where the test bootstrap has none yet).
foreach ( array(
	'esc_attr'           => function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'_n'                 => function ( $one, $many, $n ) { return 1 == $n ? $one : $many; },
	'number_format_i18n' => function ( $n, $d = 0 ) { return number_format( (float) $n, $d ); },
	'date_i18n'          => function ( $f, $ts ) { return gmdate( $f, $ts ); },
	'admin_url'          => function ( $p = '' ) { return 'http://example.test/wp-admin/' . $p; },
	'home_url'           => function ( $p = '' ) { return 'http://example.test' . $p; },
	// Uploads → a temp folder removed when the run ends.
	'wp_upload_dir'      => function () { return array( 'basedir' => LABT_TEST_UPLOADS, 'error' => false ); },
	'wp_mkdir_p'         => function ( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); },
	'wp_generate_password' => function ( $n = 12 ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); },
	// Cron: remembered in $GLOBALS['labt']['cron'].
	'wp_next_scheduled'  => function ( $hook ) { return $GLOBALS['labt']['cron'][ $hook ] ?? false; },
	'wp_schedule_event'  => function ( $ts, $rec, $hook ) { $GLOBALS['labt']['cron'][ $hook ] = $ts; return true; },
	'wp_clear_scheduled_hook' => function ( $hook ) { unset( $GLOBALS['labt']['cron'][ $hook ] ); return 1; },
	// HTTP response helpers (responses come from LABT_GeoIP_Updater::$http in tests).
	'is_wp_error'        => function ( $x ) { return $x instanceof WP_Error; },
	'wp_remote_retrieve_response_code' => function ( $r ) { return $r['response']['code'] ?? ''; },
	'wp_remote_retrieve_body' => function ( $r ) { return $r['body'] ?? ''; },
	'wp_remote_get'      => function () { throw new Exception( 'no real HTTP in tests' ); },
	'delete_transient'   => function () { return true; },
	// Site timezone: set $GLOBALS['labt_tz'] (e.g. 'Asia/Dhaka') in a test.
	'wp_date'            => function ( $f, $ts = null ) { return ( new DateTime( '@' . ( null === $ts ? time() : $ts ) ) )->setTimezone( new DateTimeZone( $GLOBALS['labt_tz'] ?? 'UTC' ) )->format( $f ); },
	'wp_timezone'        => function () { return new DateTimeZone( $GLOBALS['labt_tz'] ?? 'UTC' ); },
) as $fn => $impl ) {
	if ( ! function_exists( $fn ) ) {
		$GLOBALS['labt_stub_impl'][ $fn ] = $impl;
		eval( "function $fn( ...\$a ) { return call_user_func_array( \$GLOBALS['labt_stub_impl']['$fn'], \$a ); }" );
	}
}

// Real classes under test.
require LABT_PLUGIN_DIR . 'includes/functions.php';
require LABT_PLUGIN_DIR . 'includes/countries.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-geo.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-activator.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-campaigns.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-settings.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-setup-form.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-history.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-winner.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-results.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-admin-bar.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-seo.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-geoip-updater.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-analytics.php';
require LABT_PLUGIN_DIR . 'includes/class-labt-redirector.php';

// -----------------------------------------------------------------------------
//  Minimal test runner
// -----------------------------------------------------------------------------
//
//  test( 'name', fn )                 — normal test; must pass.
//  test( 'name', fn, 'plan 1.1' )     — KNOWN BUG: expected to fail until the
//                                       referenced plan item is done. Reported
//                                       as XFAIL; if it starts passing it is
//                                       reported as XPASS so the marker can be
//                                       removed.
// -----------------------------------------------------------------------------

$GLOBALS['labt_results'] = array( 'pass' => 0, 'fail' => 0, 'xfail' => 0, 'xpass' => 0 );

class LABT_Test_Failure extends Exception {}

function check( $condition, $message ) {
	if ( ! $condition ) {
		throw new LABT_Test_Failure( $message );
	}
}

function check_same( $expected, $actual, $message = '' ) {
	if ( $expected !== $actual ) {
		throw new LABT_Test_Failure(
			( $message ? "$message — " : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
		);
	}
}

function test( $name, callable $fn, $known_bug = null ) {
	labt_reset();
	$error = null;
	try {
		$fn();
	} catch ( LABT_Test_Failure $e ) {
		$error = $e->getMessage();
	} catch ( Throwable $e ) {
		$error = get_class( $e ) . ': ' . $e->getMessage();
	}

	$r = &$GLOBALS['labt_results'];
	if ( null === $known_bug ) {
		if ( null === $error ) {
			$r['pass']++;
			fwrite( STDOUT, "  \033[32mPASS\033[0m  $name\n" );
		} else {
			$r['fail']++;
			fwrite( STDOUT, "  \033[31mFAIL\033[0m  $name\n        $error\n" );
		}
	} elseif ( null !== $error ) {
		$r['xfail']++;
		fwrite( STDOUT, "  \033[33mXFAIL\033[0m $name  [known bug, $known_bug]\n" );
	} else {
		$r['xpass']++;
		fwrite( STDOUT, "  \033[36mXPASS\033[0m $name  [$known_bug looks fixed — remove the marker]\n" );
	}
}

function suite( $title ) {
	fwrite( STDOUT, "\n$title\n" );
}

function wp_nonce_url( $url, $action = -1 ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . '_wpnonce=test'; }
function admin_url( $p = "" ) { return "http://example.test/wp-admin/" . $p; }
