<?php
// phpcs:ignoreFile -- test file.

suite( 'Which pages redirect' );

test( 'Original page redirects', function () {
	labt_visit( 2 );
	check( null !== labt_run_request()['url'], 'Original should redirect' );
} );

test( 'other pages do not redirect', function () {
	labt_visit( 5 ); // /about
	check_same( null, labt_run_request()['url'] );
} );

test( 'variant pages never redirect (no loops)', function () {
	labt_visit( 7 );
	check_same( null, labt_run_request()['url'] );
	labt_visit( 10 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'non-page views (posts, archives) do not redirect', function () {
	labt_visit( 0 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'wp-admin requests are never touched', function () {
	$GLOBALS['labt']['is_admin'] = true;
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'missing variant page → campaign treated as not ready', function () {
	labt_reset( array( 'variant_b_page_id' => 0 ) );
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );

test( 'Original = Home Page: front page redirects', function () {
	labt_reset( array( 'original_page_id' => 0 ) );
	labt_visit( 5, true ); // static front page is page 5
	check( null !== labt_run_request()['url'], 'front page should redirect' );
} );

test( 'Original = Home Page: other pages must NOT redirect', function () {
	labt_reset( array( 'original_page_id' => 0 ) );
	labt_visit( 5 ); // /about, not the front page
	check_same( null, labt_run_request()['url'] );
} );

test( 'Original = Home Page: variant pages still do not redirect', function () {
	labt_reset( array( 'original_page_id' => 0 ) );
	labt_visit( 7 );
	check_same( null, labt_run_request()['url'] );
} );

suite( 'Query string on redirect' );

test( 'UTM / gclid are kept', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_query( 'utm_source=google&gclid=abc123' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/?utm_source=google&gclid=abc123', labt_run_request()['url'] );
} );

test( 'original encoding is preserved exactly', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_query( 'utm_campaign=black%20friday%26more&q=caf%C3%A9' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/?utm_campaign=black%20friday%26more&q=caf%C3%A9', labt_run_request()['url'] );
} );

test( 'no query string → clean URL', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_visit( 2 );
	check_same( 'http://example.test/offer-a/', labt_run_request()['url'] );
} );

test( 'plain permalinks: page_id is not carried over (no loop)', function () {
	$GLOBALS['labt']['permalinks'] = array( 2 => 'http://example.test/?page_id=2', 7 => 'http://example.test/?page_id=7', 10 => 'http://example.test/?page_id=10' );
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_query( 'page_id=2&utm_source=fb' );
	labt_visit( 2 );
	check_same( 'http://example.test/?page_id=7&utm_source=fb', labt_run_request()['url'] );
} );

test( 'admin preview: lab_preview_* removed, other params kept', function () {
	$GLOBALS['labt']['admin_user'] = true;
	labt_query( 'lab_preview_variant=b&utm_source=test' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/?utm_source=test', labt_run_request()['url'] );
} );

test( 'array parameters are carried as-is', function () {
	$_COOKIE['landing_ab_assign_c1'] = 'b';
	labt_query( 'tags%5B%5D=a&tags%5B%5D=b' );
	labt_visit( 2 );
	check_same( 'http://example.test/offer-b/?tags%5B%5D=a&tags%5B%5D=b', labt_run_request()['url'] );
} );

suite( 'Caching' );

test( 'redirect response is marked not cacheable', function () {
	labt_visit( 2 );
	labt_run_request();
	check( isset( $GLOBALS['labt']['headers']['Cache-Control'] ), 'no Cache-Control header sent' );
	check( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'DONOTCACHEPAGE not defined' );
} );

test( 'Original served without redirect (geo, unlisted) is also not cacheable', function () {
	labt_reset( array( 'redirection_method' => 'geo' ) );
	$_SERVER['REMOTE_ADDR'] = '81.2.69.142'; // GB
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
	check( isset( $GLOBALS['labt']['headers']['Cache-Control'] ), 'no Cache-Control header sent' );
} );

test( 'unrelated pages are left cacheable', function () {
	labt_visit( 5 );
	labt_run_request();
	check_same( array(), $GLOBALS['labt']['headers'] );
} );

test( 'inactive campaign leaves the Original cacheable', function () {
	labt_reset( array( 'campaign_active' => 0 ) );
	labt_visit( 2 );
	labt_run_request();
	check_same( array(), $GLOBALS['labt']['headers'] );
} );

test( 'a variant whose address is on another host is never redirected to (visitor stays on the Original)', function () {
	labt_reset();
	$GLOBALS['labt']['permalinks']     = LABT_TEST_PAGES;
	$GLOBALS['labt']['permalinks'][7]  = 'http://elsewhere.example/offer-a/';
	$GLOBALS['labt']['permalinks'][10] = 'http://elsewhere.example/offer-b/';
	labt_visit( 2 );
	check_same( null, labt_run_request()['url'] );
} );
