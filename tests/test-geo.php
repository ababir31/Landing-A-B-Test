<?php
// phpcs:ignoreFile -- test file. Uses the REAL MaxMind DB reader + bundled DB-IP .mmdb.

suite( 'Geo mode (real DB-IP database)' );

$geo = array( 'redirection_method' => 'geo' );

test( 'database + library load and resolve known IPs', function () {
	check_same( 'US', LABT_Geo::lookup_country( '8.8.8.8' ) );
	check_same( 'BD', LABT_Geo::lookup_country( '103.4.145.1' ) );
	check_same( 'GB', LABT_Geo::lookup_country( '81.2.69.142' ) );
	check_same( 'JP', LABT_Geo::lookup_country( '2001:200::1' ), 'IPv6 (WIDE Project, Japan)' );
	check_same( 'DE', LABT_Geo::lookup_country( '2a01:4f8::1' ), 'IPv6 (Hetzner, Germany)' );
	check_same( '', LABT_Geo::lookup_country( '127.0.0.1' ), 'loopback has no country' );
} );

test( 'US visitor (Variant A list) → Variant A', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
	check_same( array( array( 'assignment', 2, 'a', 'US' ) ), labt_events() );
} );

test( 'BD visitor (Variant B list) → Variant B', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR'] = '103.4.145.1';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );

test( 'GB visitor (in neither list) stays on Original', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR'] = '81.2.69.142';
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
	check_same( array( array( 'assignment', 2, 'o', 'GB' ) ), labt_events(), 'recorded as stayed-on-Original' );
	check( ! isset( $_COOKIE['landing_ab_assign_c1'] ), 'no A/B cookie for Original visitors' );
} );

test( 'unknown country (local IP) stays on Original, nothing cached', function () use ( $geo ) {
	labt_reset( $geo );
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
	check( ! isset( $_COOKIE['landing_ab_country_c1'] ), 'a failed lookup must not be cached' );
	check_same( array( array( 'assignment', 2, 'o', null ) ), labt_events(), 'counted as unlocated' );
	labt_run_request();
	check_same( 1, count( labt_events() ), 'not re-counted on the next visit' );
} );

test( 'country in both lists → Variant A wins', function () use ( $geo ) {
	labt_reset( $geo + array( 'variant_b_countries' => array( 'US', 'BD' ) ) );
	$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
} );

test( 'country is cached in a cookie and reused', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
	labt_visit( 2 );
	labt_run_request();
	check_same( 'US', $_COOKIE['landing_ab_country_c1'] ?? null );
	// Same browser, new IP: cached country still wins for the cookie lifetime.
	$_SERVER['REMOTE_ADDR'] = '103.4.145.1';
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
	check_same( 1, count( labt_events() ), 'only the first resolution is recorded' );
} );

test( 'direct mode ignores a spoofed CF-Connecting-IP header', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR']           = '81.2.69.142'; // GB, unlisted
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.8';     // forged US
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'cloudflare mode trusts CF-Connecting-IP', function () use ( $geo ) {
	labt_reset( $geo + array( 'trusted_proxy_header' => 'cloudflare' ) );
	$_SERVER['REMOTE_ADDR']           = '81.2.69.142';
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.8';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
} );

test( 'X-Forwarded-For mode uses the left-most address', function () use ( $geo ) {
	labt_reset( $geo + array( 'trusted_proxy_header' => 'x_forwarded_for' ) );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '103.4.145.1, 10.0.0.1, 10.0.0.2';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );

test( 'admin preview ?lab_preview_country=BD → Variant B, no cookies, nothing recorded', function () use ( $geo ) {
	labt_reset( $geo );
	$GLOBALS['labt']['admin_user'] = true;
	labt_query( 'lab_preview_country=bd' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
	check_same( array(), $_COOKIE );
	check_same( array(), labt_events() );
} );

test( 'geo visitor gets the assignment cookie so conversions can be credited', function () use ( $geo ) {
	labt_reset( $geo );
	$_SERVER['REMOTE_ADDR'] = '103.4.145.1';
	labt_visit( 2 );
	labt_run_request();
	check( (bool) preg_match( '/^b\.[0-9a-f]{16}$/', $_COOKIE['landing_ab_assign_c1'] ?? '' ), 'cookie should be b.<visitor id>' );
} );

test( 'tampered country cookie is ignored and re-resolved', function () use ( $geo ) {
	labt_reset( $geo );
	$_COOKIE['landing_ab_country_c1'] = 'USA'; // malformed: 3 letters
	$_SERVER['REMOTE_ADDR']          = '103.4.145.1';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );

test( 'admin preview ignores a malformed country (?lab_preview_country=USA) and uses the real one', function () use ( $geo ) {
	labt_reset( $geo );
	$GLOBALS['labt']['admin_user'] = true;
	labt_query( 'lab_preview_country=USA' );
	$_SERVER['REMOTE_ADDR'] = '103.4.145.1'; // BD
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/', labt_run_request()['url'] );
} );
