<?php
// phpcs:ignoreFile -- test file. Real LABT_Settings + LABT_Campaigns on SQLite.

/**
 * Simulate submitting the Settings form: current saved settings + $changes,
 * with an optional Start / Stop and the "changed a running test" choice.
 */
function labt_save( array $changes = array(), $toggle = '', $mode = 'new' ) {
	$GLOBALS['labt']['notices'] = array();
	$input = array_merge( LABT_Settings::get_options(), $changes );
	return LABT_Setup_Form::apply_campaign_changes( $input, $toggle, $mode );
}

/** A clean site with no plugin settings saved yet. */
function labt_fresh_site() {
	labt_reset();
	unset( $GLOBALS['labt']['wp_options']['landing_ab_test_options'] );
}

/** Fill in pages A/B on a fresh site. */
const LABT_SETUP = array( 'original_page_id' => 2, 'variant_a_page_id' => 7, 'variant_b_page_id' => 10, 'redirection_method' => 'random' );

function labt_campaign_count() {
	return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_landing_ab_campaigns' );
}

suite( 'Campaigns: lifecycle' );

test( 'first save creates a draft test and links the settings to it', function () {
	labt_fresh_site();
	$saved = labt_save( LABT_SETUP + array( 'campaign_name' => 'Headline test' ) );
	$c     = LABT_Campaigns::get( $saved['campaign_id'] );
	check_same( 'draft', $c['status'] );
	check_same( 'Headline test', $c['name'] );
	check_same( 'c' . $c['id'], $saved['cookie_key'] );
	check_same( 0, $saved['campaign_active'] );
} );

test( 'empty name → named after the Original page', function () {
	labt_fresh_site();
	$saved = labt_save( LABT_SETUP );
	check_same( 'Test on Offer', LABT_Campaigns::get( $saved['campaign_id'] )['name'] );
} );

test( 'Start: draft becomes running, settings active', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP );
	$saved = labt_save( array(), 'start' );
	$c     = LABT_Campaigns::get( $saved['campaign_id'] );
	check_same( 'running', $c['status'] );
	check( null !== $c['started_at'], 'started_at set' );
	check_same( 1, $saved['campaign_active'] );
	check_same( 1, labt_campaign_count(), 'no extra test created' );
} );

test( 'Start refused (A = B) → stays a draft with an explanation', function () {
	labt_fresh_site();
	$saved = labt_save( array( 'original_page_id' => 2, 'variant_a_page_id' => 7, 'variant_b_page_id' => 7 ), 'start' );
	check_same( 'draft', LABT_Campaigns::get( $saved['campaign_id'] )['status'] );
	check_same( 0, $saved['campaign_active'] );
	check( in_array( 'campaign_activation_failed', $GLOBALS['labt']['notices'], true ), 'explains why' );
} );

test( 'running + rename only → same test, new name', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id    = labt_settings()['campaign_id'];
	$saved = labt_save( array( 'campaign_name' => 'Renamed' ) );
	check_same( $id, $saved['campaign_id'] );
	check_same( 'Renamed', LABT_Campaigns::get( $id )['name'] );
	check_same( 'running', LABT_Campaigns::get( $id )['status'] );
} );

test( 'running + setup changed + "new" → old stopped & frozen, new test running', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$old_id = labt_settings()['campaign_id'];
	$GLOBALS['wpdb']->raw_insert( 'assignment', 'a', 'h1', gmdate( 'Y-m-d H:i:s' ), 2, null, $old_id );

	$saved = labt_save( array( 'variant_b_page_id' => 5 ), '', 'new' );
	$old   = LABT_Campaigns::get( $old_id );
	$new   = LABT_Campaigns::get( $saved['campaign_id'] );

	check( $new['id'] !== $old_id, 'a new test was created' );
	check_same( 'stopped', $old['status'] );
	check( null !== $old['ended_at'], 'old test has an end date' );
	check_same( 1, $old['final_stats']['a']['assignments'], 'old results frozen' );
	check_same( 10, $old['variant_b_page_id'], 'old test keeps its setup' );
	check_same( 'running', $new['status'] );
	check_same( 5, $new['variant_b_page_id'] );
	check_same( 'c' . $new['id'], $saved['cookie_key'], 'new visitors, new cookies' );
	check_same( 1, $saved['campaign_active'] );
	check( in_array( 'new_test_started', $GLOBALS['labt']['notices'], true ), 'admin is told' );
} );

test( 'running + setup changed + "continue" → same test, updated setup', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id    = labt_settings()['campaign_id'];
	$saved = labt_save( array( 'variant_b_page_id' => 5 ), '', 'continue' );
	check_same( $id, $saved['campaign_id'] );
	check_same( 5, LABT_Campaigns::get( $id )['variant_b_page_id'] );
	check_same( 'running', LABT_Campaigns::get( $id )['status'] );
	check_same( 1, labt_campaign_count() );
} );

test( 'Stop → stopped with frozen results; settings inactive', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id = labt_settings()['campaign_id'];
	$GLOBALS['wpdb']->raw_insert( 'assignment', 'b', 'h1', gmdate( 'Y-m-d H:i:s' ), 2, null, $id );
	$saved = labt_save( array(), 'stop' );
	$c     = LABT_Campaigns::get( $id );
	check_same( 'stopped', $c['status'] );
	check_same( 1, $c['final_stats']['b']['assignments'] );
	check_same( 0, $saved['campaign_active'] );
	check_same( $id, $saved['campaign_id'], 'settings still show the stopped test' );
} );

test( 'Stop with a changed setup → the change becomes a new draft', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id    = labt_settings()['campaign_id'];
	$saved = labt_save( array( 'variant_a_page_id' => 5 ), 'stop' );
	check_same( 'stopped', LABT_Campaigns::get( $id )['status'] );
	check_same( 7, LABT_Campaigns::get( $id )['variant_a_page_id'], 'stopped test keeps what it ran' );
	check_same( 'draft', LABT_Campaigns::get( $saved['campaign_id'] )['status'] );
	check_same( 5, LABT_Campaigns::get( $saved['campaign_id'] )['variant_a_page_id'] );
} );

test( 'Start after Stop → a NEW test; the stopped one is untouched', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$first = labt_settings()['campaign_id'];
	labt_save( array(), 'stop' );
	$saved = labt_save( array(), 'start' );
	check( $saved['campaign_id'] !== $first, 'restart = new run' );
	check_same( 'stopped', LABT_Campaigns::get( $first )['status'] );
	check_same( 'running', LABT_Campaigns::get( $saved['campaign_id'] )['status'] );
} );

test( 'stopped test: saving the same setup only renames it', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id = labt_settings()['campaign_id'];
	labt_save( array(), 'stop' );
	$saved = labt_save( array( 'campaign_name' => 'Final name' ) );
	check_same( $id, $saved['campaign_id'] );
	check_same( 'Final name', LABT_Campaigns::get( $id )['name'] );
	check_same( 1, labt_campaign_count() );
} );

test( 'stopped test: changing the setup starts a new draft', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id = labt_settings()['campaign_id'];
	labt_save( array(), 'stop' );
	$saved = labt_save( array( 'variant_a_page_id' => 5 ) );
	check( $saved['campaign_id'] !== $id, 'history is not edited' );
	check_same( 'draft', LABT_Campaigns::get( $saved['campaign_id'] )['status'] );
} );

test( 'random mode: editing country lists is not a setup change', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id    = labt_settings()['campaign_id'];
	$saved = labt_save( array( 'variant_a_countries' => array( 'GB' ) ), '', 'new' );
	check_same( $id, $saved['campaign_id'] );
} );

test( 'geo mode: editing country lists IS a setup change', function () {
	labt_fresh_site();
	labt_save( array( 'redirection_method' => 'geo', 'variant_a_countries' => array( 'US' ) ) + LABT_SETUP, 'start' );
	$id    = labt_settings()['campaign_id'];
	$saved = labt_save( array( 'variant_a_countries' => array( 'US', 'GB' ) ), '', 'new' );
	check( $saved['campaign_id'] !== $id, 'new test for new countries' );
	$same  = labt_save( array( 'variant_a_countries' => array( 'GB', 'US' ) ), '', 'new' );
	check_same( $saved['campaign_id'], $same['campaign_id'], 'order of countries does not matter' );
} );

test( 'running test whose page was unpublished → stopped on save', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$id = labt_settings()['campaign_id'];
	$GLOBALS['labt']['unpublished'] = array( 10 );
	$saved = labt_save( array(), '', 'continue' );
	check_same( 0, $saved['campaign_active'] );
	check_same( 'stopped', LABT_Campaigns::get( $id )['status'] );
} );

suite( 'Campaigns: visitors and results per test' );

test( 'a new test starts with fresh visitors; events go to the right test', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	$first = labt_settings()['campaign_id'];
	labt_visit( 2 );
	labt_run_request();
	$first_cookie = 'landing_ab_assign_c' . $first;
	check( isset( $_COOKIE[ $first_cookie ] ), 'cookie for test 1' );

	labt_save( array( 'variant_b_page_id' => 5 ), '', 'new' );
	$second = labt_settings()['campaign_id'];
	labt_run_request(); // same browser, still has test-1 cookie
	check( isset( $_COOKIE[ 'landing_ab_assign_c' . $second ] ), 'assigned again for test 2' );

	$rows = $GLOBALS['wpdb']->get_results( 'SELECT campaign_id, COUNT(*) n FROM wp_landing_ab_events GROUP BY campaign_id ORDER BY campaign_id' );
	check_same( array( array( 'campaign_id' => $first, 'n' => 1 ), array( 'campaign_id' => $second, 'n' => 1 ) ), $rows );
	check_same( 1, LABT_Campaigns::get( $first )['final_stats']['a']['assignments'] + LABT_Campaigns::get( $first )['final_stats']['b']['assignments'], 'test 1 results frozen at 1 visitor' );
} );

test( 'stopped test does not collect conversions', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	labt_visit( 2 );
	labt_run_request();
	labt_save( array(), 'stop' );
	labt_convert();
	check_same( 0, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_landing_ab_events WHERE event_type = 'conversion'" ) );
} );

test( 'stopped test does not redirect', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	labt_save( array(), 'stop' );
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );

suite( 'Campaigns: upgrade from 2.1 (migration)' );

/** Pre-2.2 state: settings without campaign fields, events without campaign_id. */
function labt_v1_site( array $settings ) {
	labt_reset();
	$GLOBALS['labt']['wp_options']['landing_ab_test_options'] = $settings + array(
		'original_page_id' => 2, 'variant_a_page_id' => 7, 'variant_b_page_id' => 10,
		'redirection_method' => 'random', 'trusted_proxy_header' => 'direct',
		'variant_a_countries' => array(), 'variant_b_countries' => array(),
	);
	$GLOBALS['labt']['wp_options']['landing_ab_test_schema_version'] = '1.0';
}

function labt_v1_event( $type, $variant, $hash, $original, $when ) {
	$GLOBALS['wpdb']->raw_insert( $type, $variant, $hash, $when, $original, null, 0 );
}

test( 'running test → running campaign; all events kept and linked', function () {
	labt_v1_site( array( 'campaign_active' => 1 ) );
	labt_v1_event( 'assignment', 'a', 'h1', 2, '2026-11-01 10:00:00' );
	labt_v1_event( 'assignment', 'b', 'h2', 2, '2026-11-02 10:00:00' );
	labt_v1_event( 'conversion', 'b', 'h2', 2, '2026-11-03 10:00:00' );
	labt_v1_event( 'assignment', 'a', 'h9', 5, '2026-10-01 10:00:00' ); // other Original page

	LABT_Activator::maybe_install();

	$opt = labt_settings();
	$c   = LABT_Campaigns::get( $opt['campaign_id'] );
	check_same( 'running', $c['status'] );
	check_same( '2', $c['cookie_key'], 'keeps the old cookie name' );
	check_same( '2026-11-01 10:00:00', $c['started_at'] );
	check_same( 1, $opt['campaign_active'] );
	check_same( '2.1', get_option( 'landing_ab_test_schema_version' ) );

	$s = LABT_Analytics::get_stats( $c['id'], 0 );
	check_same( array( 1, 1, 1 ), array( $s['a']['assignments'], $s['b']['assignments'], $s['b']['conversions'] ), 'same totals' );
	check_same( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_landing_ab_events WHERE campaign_id = 0' ), 'no orphan events' );
	check_same( 4, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_landing_ab_events' ), 'nothing deleted' );

	$legacy = $GLOBALS['wpdb']->get_row( "SELECT * FROM wp_landing_ab_campaigns WHERE original_page_id = 5" );
	check_same( 'archived', $legacy['status'] );
	check_same( 'Legacy test: About', $legacy['name'] );
} );

test( 'visitors of a running test keep their variant after the upgrade', function () {
	labt_v1_site( array( 'campaign_active' => 1 ) );
	LABT_Activator::maybe_install();
	$_COOKIE['landing_ab_assign_2'] = 'b'; // cookie set by 2.1
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );

test( 'inactive test with data → stopped campaign with frozen results', function () {
	labt_v1_site( array( 'campaign_active' => 0 ) );
	labt_v1_event( 'assignment', 'a', 'h1', 2, '2026-11-01 10:00:00' );
	labt_v1_event( 'assignment', 'a', 'h2', 2, '2026-11-05 10:00:00' );
	LABT_Activator::maybe_install();
	$c = LABT_Campaigns::get( labt_settings()['campaign_id'] );
	check_same( 'stopped', $c['status'] );
	check_same( '2026-11-05 10:00:00', $c['ended_at'] );
	check_same( 2, $c['final_stats']['a']['assignments'] );
} );

test( 'configured but never run → draft', function () {
	labt_v1_site( array( 'campaign_active' => 0 ) );
	LABT_Activator::maybe_install();
	check_same( 'draft', LABT_Campaigns::get( labt_settings()['campaign_id'] )['status'] );
} );

test( 'running the upgrade twice creates nothing new', function () {
	labt_v1_site( array( 'campaign_active' => 1 ) );
	labt_v1_event( 'assignment', 'a', 'h9', 5, '2026-10-01 10:00:00' );
	LABT_Activator::maybe_install();
	$GLOBALS['labt']['wp_options']['landing_ab_test_schema_version'] = '1.0'; // force a re-run
	LABT_Activator::maybe_install();
	check_same( 2, labt_campaign_count() );
} );

test( 'fresh install (no settings, no data) → no campaign', function () {
	labt_fresh_site();
	unset( $GLOBALS['labt']['wp_options']['landing_ab_test_schema_version'] );
	LABT_Activator::maybe_install();
	check_same( 0, labt_campaign_count() );
	check_same( '2.1', get_option( 'landing_ab_test_schema_version' ) );
} );

test( 'upgrade lock: a second request does not run the upgrade at the same time', function () {
	labt_v1_site( array( 'campaign_active' => 1 ) );
	add_option( 'landing_ab_test_upgrade_lock', time() ); // another request is upgrading
	LABT_Activator::maybe_install();
	check_same( 0, labt_campaign_count() );
	check_same( '1.0', get_option( 'landing_ab_test_schema_version' ) );
} );

test( 'upgrade lock older than 5 minutes is ignored', function () {
	labt_v1_site( array( 'campaign_active' => 1 ) );
	add_option( 'landing_ab_test_upgrade_lock', time() - 600 );
	LABT_Activator::maybe_install();
	check_same( 1, labt_campaign_count() );
	check_same( false, get_option( 'landing_ab_test_upgrade_lock' ), 'lock released' );
} );

test( 'during the upgrade window (no campaign yet) the redirector stands still', function () {
	labt_reset( array( 'campaign_id' => 0, 'cookie_key' => '' ) );
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
	check_same( array(), labt_events() );
} );

suite( 'Form input rules (sanitize_options)' );

test( 'choices are clamped, the Original\'s "nothing chosen" means Home Page, unknown countries are dropped', function () {
	labt_reset();
	$GLOBALS['labt']['notices'] = array();
	$o = LABT_Settings::sanitize_options(
		array(
			'original_page_id'     => -1,
			'redirection_method'   => 'evil',
			'trusted_proxy_header' => 'evil',
			'variant_a_countries'  => array( 'US', 'ZZ', 'us', 'USA' ),
			'variant_b_countries'  => array( 'BD' ),
		)
	);
	check_same( 0, $o['original_page_id'], 'Home Page' );
	check_same( 'random', $o['redirection_method'] );
	check_same( 'direct', $o['trusted_proxy_header'] );
	check_same( array( 'US' ), $o['variant_a_countries'] );
	check_same( array(), $GLOBALS['labt']['notices'], 'nothing to warn about' );
} );

test( 'a country on both lists is kept (A wins) but warned about', function () {
	labt_reset();
	$GLOBALS['labt']['notices'] = array();
	$o = LABT_Settings::sanitize_options(
		array(
			'variant_a_countries' => array( 'US', 'GB' ),
			'variant_b_countries' => array( 'GB', 'BD' ),
		)
	);
	check_same( array( 'GB', 'BD' ), $o['variant_b_countries'] );
	check_same( array( 'country_overlap' ), $GLOBALS['labt']['notices'] );
} );

test( 'after Start, the saved option points at the running test (the front end reads only this)', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP );
	$saved = labt_save( array(), 'start' );
	$opt   = LABT_Settings::get_options();
	$c     = LABT_Campaigns::current();
	check_same( 1, (int) $opt['campaign_active'] );
	check_same( (int) $c['id'], (int) $opt['campaign_id'] );
	check_same( $c['cookie_key'], $opt['cookie_key'] );
	check_same( (int) $saved['campaign_id'], (int) $opt['campaign_id'], 'returns what it saved' );
} );

test( 'Save repairs a switch that says "running" for a stopped test, so the front end stops redirecting', function () {
	labt_fresh_site();
	labt_save( LABT_SETUP );
	$id = (int) labt_save( array(), 'start' )['campaign_id'];
	LABT_Campaigns::stop( $id ); // stopped elsewhere; the option still says active
	$opt                    = LABT_Settings::get_options();
	$opt['campaign_active'] = 1;
	update_option( LABT_Settings::OPTION_NAME, $opt );
	labt_save(); // plain Save, nothing changed
	check_same( 0, (int) LABT_Settings::get_options()['campaign_active'] );
} );

test( 'schema 2.1 upgrade drops the unused event indexes and keeps the rest (safe to run twice)', function () {
	labt_fresh_site();
	$pdo = $GLOBALS['wpdb']->pdo;
	foreach ( array( 'campaign_stats', 'created_at', 'visitor_campaign', 'campaign_event' ) as $old ) {
		$pdo->exec( "CREATE INDEX $old ON wp_landing_ab_events (campaign_id)" );
	}
	$pdo->exec( 'CREATE INDEX visitor_cmp ON wp_landing_ab_events (visitor_hash, campaign_id)' );
	update_option( LABT_Activator::SCHEMA_VERSION_OPTION, '2.0' );
	$names = function () use ( $pdo ) {
		$n = $pdo->query( "SELECT name FROM pragma_index_list('wp_landing_ab_events')" )->fetchAll( PDO::FETCH_COLUMN );
		sort( $n );
		return $n;
	};
	LABT_Activator::maybe_install();
	check_same( array( 'visitor_cmp' ), $names(), 'only the index in use is left (dbDelta adds campaign_time on MySQL)' );
	check_same( '2.1', get_option( LABT_Activator::SCHEMA_VERSION_OPTION ) );
	LABT_Activator::install();
	check_same( array( 'visitor_cmp' ), $names(), 'second run changes nothing' );
	$pdo->exec( 'DROP INDEX visitor_cmp' );
} );
