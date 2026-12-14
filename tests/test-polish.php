<?php
// phpcs:ignoreFile -- test file. Phase 6: apply winner, admin bar, conversion detection.

/** A finished test with winner $winner, shown on Settings. Returns its ID. */
function labt_finished_with_winner( $winner = 'b' ) {
	labt_fresh_site();
	$id = labt_save( LABT_SETUP, 'start' )['campaign_id'];
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => $winner, 'notes' => null ) );
	return $id;
}

suite( 'Apply winner' );

test( 'applied winner: Original → winning page (302, query kept), nothing recorded, no cookie', function () {
	$id = labt_finished_with_winner( 'b' );
	check_same( '', LABT_Winner::apply( $id ) );
	$_COOKIE = array();
	$_SERVER['QUERY_STRING'] = 'utm_source=mail';
	labt_visit( 2 );
	$r = labt_run_request();
	check_same( array( 'http://example.test/offer-b/?utm_source=mail', 302 ), array( $r['url'], $r['status'] ) );
	check_same( 0, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_landing_ab_events WHERE created_at > '2000'" ) - 0 );
	check_same( array(), array_keys( array_filter( $GLOBALS['labt']['cookies'] ?? array() ) ) );
	check( isset( $GLOBALS['labt']['headers']['Cache-Control'] ), 'not cacheable' );
	$_SERVER['QUERY_STRING'] = '';
} );

test( 'applied winner leaves every other page alone, including the winning page itself', function () {
	$id = labt_finished_with_winner( 'a' );
	LABT_Winner::apply( $id );
	foreach ( array( 5, 7, 10 ) as $page ) {
		labt_visit( $page );
		check_same( null, labt_run_request()['url'], "page $page" );
	}
} );

test( 'Home Page as Original: only the front page is redirected', function () {
	$id = labt_finished_with_winner( 'b' );
	LABT_Campaigns::update( $id, array( 'original_page_id' => 0 ) );
	LABT_Winner::apply( $id );
	labt_visit( 5 );
	check_same( null, labt_run_request()['url'] );
	labt_visit( 0, true );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );

test( 'cannot apply: no A/B winner, still running, another test running, winning page unpublished', function () {
	$id = labt_finished_with_winner( 'none' );
	check_same( 'no_winner', LABT_Winner::apply( $id ) );
	check_same( null, LABT_Winner::get() );

	labt_fresh_site();
	$run = labt_save( LABT_SETUP, 'start' )['campaign_id'];
	LABT_Campaigns::update( $run, array( 'winner' => 'a' ) );
	check_same( 'running', LABT_Winner::apply( $run ) );

	$id = labt_finished_with_winner( 'b' );
	labt_save( LABT_SETUP + array( 'campaign_id' => 0, 'cookie_key' => '' ), 'start' );
	check_same( 'another_running', LABT_Winner::apply( $id ) );

	$id = labt_finished_with_winner( 'b' );
	$GLOBALS['labt']['unpublished'] = array( 10 );
	check_same( 'page_unavailable', LABT_Winner::apply( $id ) );
	$GLOBALS['labt']['unpublished'] = array();
} );

test( 'starting any test switches the winner redirect off; the test then runs normally', function () {
	$id = labt_finished_with_winner( 'b' );
	LABT_Winner::apply( $id );
	labt_save( array(), 'start' );
	check_same( null, LABT_Winner::get() );
	$_COOKIE = array();
	labt_visit( 2 );
	$url = labt_run_request()['url'];
	check( in_array( $url, array( 'http://example.test/offer-a/', 'http://example.test/offer-b/' ), true ), "test redirect ($url)" );
	check_same( 1, count( labt_events() ) );
} );

test( 'Stop dialog with "send everyone to the winner" applies it; without A/B winner it is skipped', function () {
	labt_fresh_site();
	$id = labt_save( LABT_SETUP, 'start' )['campaign_id'];
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => 'a', 'notes' => null, 'apply' => true ) );
	check_same( array( $id, 'a', 7 ), array( LABT_Winner::get()['campaign_id'], LABT_Winner::get()['variant'], LABT_Winner::get()['target_page_id'] ) );

	labt_fresh_site();
	labt_save( LABT_SETUP, 'start' );
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => '', 'notes' => null, 'apply' => true ) );
	check_same( null, LABT_Winner::get() );
} );

test( 'History actions: apply, stop sending; deleting the test switches it off', function () {
	$id = labt_finished_with_winner( 'b' );
	check_same( 'winner_applied', LABT_History::perform( 'apply_winner', $id )['notice'] );
	check_same( true, LABT_Winner::is_applied( $id ) );
	check_same( 'winner_stopped', LABT_History::perform( 'stop_winner', $id )['notice'] );
	check_same( null, LABT_Winner::get() );
	LABT_History::perform( 'apply_winner', $id );
	LABT_History::perform( 'delete', $id );
	check_same( null, LABT_Winner::get() );
	$id2 = labt_finished_with_winner( 'none' );
	check_same( 'winner_no_winner', LABT_History::perform( 'apply_winner', $id2 )['notice'] );
	check( null !== LABT_History::notice_text( 'winner_no_winner' ), 'has a message' );
} );

test( 'saving Settings never touches the winner redirect', function () {
	$id = labt_finished_with_winner( 'b' );
	LABT_Winner::apply( $id );
	labt_save( array( 'campaign_name' => 'Renamed', 'variant_b_page_id' => 5 ) );
	check_same( $id, LABT_Winner::get()['campaign_id'] );
} );

suite( 'Admin bar' );

function labt_bar_titles() {
	return array_map( function ( $n ) { return strip_tags( $n['title'] ); }, LABT_Admin_Bar::nodes() );
}

test( 'running test: names the page being viewed, with previews, results and settings', function () {
	labt_reset();
	labt_visit( 10 );
	check_same( array( 'A/B test: Variant B', 'Preview Variant A', 'Preview Variant B', 'Results', 'Test Setup' ), labt_bar_titles() );
	$preview = LABT_Admin_Bar::nodes()[1]['href'];
	check_same( 'http://example.test/offer/?lab_preview_variant=a', $preview );
	labt_visit( 2 );
	check_same( 'A/B test: Original page', labt_bar_titles()[0] );
} );

test( 'nothing on unrelated pages, or when no test runs and no winner is applied', function () {
	labt_reset();
	labt_visit( 5 );
	check_same( array(), LABT_Admin_Bar::nodes() );
	labt_reset( array( 'campaign_active' => 0 ) );
	labt_visit( 10 );
	check_same( array(), LABT_Admin_Bar::nodes() );
} );

test( 'Home Page as Original: other pages are not mistaken for it', function () {
	labt_reset( array( 'original_page_id' => 0 ) );
	labt_visit( 5 );
	check_same( array(), LABT_Admin_Bar::nodes() );
	labt_visit( 0, true );
	check_same( 'A/B test: Original page', labt_bar_titles()[0] );
} );

test( 'winner applied: shown on the winning page', function () {
	$id = labt_finished_with_winner( 'b' );
	LABT_Winner::apply( $id );
	labt_visit( 10 );
	check_same( 'A/B winner in use: Variant B', labt_bar_titles()[0] );
	labt_visit( 7 );
	check_same( array(), LABT_Admin_Bar::nodes() );
} );

suite( 'Conversion tracking detection' );

test( 'finds published content with the shortcode; ignores drafts and look-alikes', function () {
	labt_reset();
	$db = $GLOBALS['wpdb'];
	$db->insert( 'wp_posts', array( 'post_title' => 'Draft thanks', 'post_status' => 'draft', 'post_content' => '[landing_ab_conversion]' ) );
	$db->insert( 'wp_posts', array( 'post_title' => 'Look-alike', 'post_content' => 'landingXabXconversion and [landing-ab-conversion]' ) );
	check_same( array(), LABT_Settings::conversion_pages() );
	$db->insert( 'wp_posts', array( 'post_title' => 'Thank you', 'post_content' => '<p>Thanks!</p>[landing_ab_conversion]' ) );
	$db->insert( 'wp_posts', array( 'post_title' => '', 'post_type' => 'post', 'post_content' => '[landing_ab_conversion foo="bar"]' ) );
	$found = LABT_Settings::conversion_pages();
	check_same( array( '(no title)', 'Thank you' ), array_column( $found, 'title' ) );
	check_same( 1, count( LABT_Settings::conversion_pages( 1 ) ) );
} );
