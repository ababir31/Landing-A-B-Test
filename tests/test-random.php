<?php
// phpcs:ignoreFile -- test file.

suite( 'Random mode' );

test( 'new visitors split roughly 50/50 (10,000 visitors)', function () {
	$counts = array( 'a' => 0, 'b' => 0 );
	for ( $i = 0; $i < 10000; $i++ ) {
		labt_reset();
		labt_visit( 2 );
		$res = labt_run_request();
		check( null !== $res['url'], 'every visitor on the Original should be redirected' );
		$counts[ false !== strpos( $res['url'], 'offer-a' ) ? 'a' : 'b' ]++;
	}
	// 4 standard deviations of a fair coin over 10k flips = ±200.
	check( abs( $counts['a'] - 5000 ) < 200, "split too uneven: A={$counts['a']} B={$counts['b']}" );
} );

test( 'redirect uses 302, never 301', function () {
	labt_visit( 2 );
	check_same( 302, labt_run_request()['status'] );
} );

test( 'returning visitor always gets the same variant', function () {
	labt_visit( 2 );
	$first = labt_run_request()['url'];
	for ( $i = 0; $i < 50; $i++ ) {
		check_same( $first, labt_run_request()['url'], "visit $i" );
	}
} );

test( 'assignment recorded once per visitor, not per visit', function () {
	labt_visit( 2 );
	for ( $i = 0; $i < 5; $i++ ) {
		labt_run_request();
	}
	check_same( 1, count( labt_events() ) );
} );

test( 'tampered cookie is replaced with a valid assignment', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'zzz';
	labt_visit( 2 );
	check( null !== labt_run_request()['url'], 'should still redirect' );
	check( (bool) preg_match( '/^[ab]\.[0-9a-f]{16}$/', $_COOKIE['landing_ab_assign_c1'] ), 'cookie should be a.<id> or b.<id>' );
} );

test( 'inactive campaign never redirects', function () {
	labt_reset( array( 'campaign_active' => 0 ) );
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'admin preview ?lab_preview_variant=b forces B and records nothing', function () {
	$GLOBALS['labt']['admin_user'] = true;
	labt_query( 'lab_preview_variant=b' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
	check_same( array(), labt_events() );
} );

test( 'preview parameter is ignored for non-admins', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_query( 'lab_preview_variant=b' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
} );

test( 'legacy cookie "a" (≤ 2.0.2) is still honoured, not rewritten', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
	check_same( 'a', $_COOKIE['landing_ab_assign_c1'] );
	check_same( array(), labt_events(), 'returning visitor is not re-counted' );
} );
