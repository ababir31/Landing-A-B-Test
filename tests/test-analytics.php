<?php
// phpcs:ignoreFile -- test file. Real LABT_Analytics on in-memory SQLite.

suite( 'Analytics: visitor identity (plan 2.1)' );

test( 'two people on the same network + same phone are counted separately', function () {
	labt_visit( 2 );
	labt_run_request();          // person 1
	labt_new_browser();
	labt_run_request();          // person 2: same IP + User-Agent, own cookie
	check_same( 2, count( labt_events() ) );
} );

test( 'same browser returning is counted once', function () {
	labt_visit( 2 );
	for ( $i = 0; $i < 3; $i++ ) {
		labt_run_request();
	}
	check_same( 1, count( labt_events() ) );
} );

test( 'stored hash is not the raw visitor ID', function () {
	labt_visit( 2 );
	labt_run_request();
	$id   = explode( '.', $_COOKIE['landing_ab_assign_c1'] )[1];
	$hash = $GLOBALS['wpdb']->get_var( 'SELECT visitor_hash FROM wp_landing_ab_events' );
	check( 40 === strlen( $hash ) && false === strpos( $hash, $id ), 'hash should be salted sha1' );
} );

suite( 'Analytics: conversions' );

test( 'assigned visitor converts → credited to their variant', function () {
	labt_visit( 2 );
	labt_run_request();
	$variant = $_COOKIE['landing_ab_assign_c1'][0];
	labt_convert();
	check_same( array( 'conversion', 2, $variant, null ), labt_events()[1] );
} );

test( 'thank-you page reloads count one conversion', function () {
	labt_visit( 2 );
	labt_run_request();
	labt_convert();
	unset( $_COOKIE['landing_ab_converted_c1'] ); // even after the 1h dedup cookie expires
	labt_convert();
	check_same( 2, count( labt_events() ) );
} );

test( 'no assignment cookie → no conversion', function () {
	labt_convert();
	check_same( array(), labt_events() );
} );

test( 'cookie but no recorded assignment → no conversion (plan 2.4)', function () {
	// e.g. stats were cleared since the visitor was assigned.
	foreach ( array( 'b', 'b.0123456789abcdef' ) as $cookie ) {
		$_COOKIE = array( 'landing_ab_assign_c1' => $cookie );
		labt_convert();
		check_same( array(), labt_events(), "cookie '$cookie'" );
	}
} );

test( 'geo visitor: first visit and conversion match up', function () {
	labt_reset( array( 'redirection_method' => 'geo' ) );
	$_SERVER['REMOTE_ADDR'] = '103.4.145.1'; // BD → B
	labt_visit( 2 );
	labt_run_request();
	labt_convert();
	check_same(
		array( array( 'assignment', 2, 'b', 'BD' ), array( 'conversion', 2, 'b', null ) ),
		labt_events()
	);
} );

test( 'legacy cookie visitor (IP+UA identity) can still convert', function () {
	// Assignment recorded by ≤ 2.0.2 with the IP+UA hash, cookie is plain "a".
	$ua   = $_SERVER['HTTP_USER_AGENT'];
	$hash = sha1( '127.0.0.1|' . $ua . '|test-salt' );
	$GLOBALS['wpdb']->raw_insert( 'assignment', 'a', $hash, gmdate( 'Y-m-d H:i:s' ) );
	$_COOKIE['landing_ab_assign_c1'] = 'a';
	labt_convert();
	check_same( 'conversion', labt_events()[1][0] ?? null );
} );

suite( 'Analytics: bots (plan 2.2)' );

$bots = array(
	'Googlebot'         => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
	'Google AdsBot'     => 'AdsBot-Google (+http://www.google.com/adsbot.html)',
	'Bingbot'           => 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
	'Facebook preview'  => 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
	'Slack preview'     => 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
	'WhatsApp preview'  => 'WhatsApp/2.23.20.0 A',
	'LinkedIn preview'  => 'LinkedInBot/1.0 (compatible; Mozilla/5.0; Apache-HttpClient +http://www.linkedin.com)',
	'Twitter preview'   => 'Twitterbot/1.0',
	'curl'              => 'curl/8.4.0',
	'Python requests'   => 'python-requests/2.31.0',
	'Headless Chrome'   => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/120.0.0.0 Safari/537.36',
	'UptimeRobot'       => 'Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)',
	'GPTBot'            => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.0; +https://openai.com/gptbot)',
	'empty User-Agent'  => '',
);
foreach ( $bots as $name => $ua ) {
	test( "bot not counted: $name", function () use ( $ua ) {
		$_SERVER['HTTP_USER_AGENT'] = $ua;
		labt_visit( 2 );
		check( null !== labt_run_request()['url'], 'bots are still redirected like users' );
		check_same( array(), labt_events() );
	} );
}

$humans = array(
	'iPhone Safari'          => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
	'Chrome desktop'         => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
	'LinkedIn in-app'        => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [LinkedInApp]/9.29.6',
	'Facebook in-app'        => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/21A329 [FBAN/FBIOS;FBAV/440.0.0.38.105;FBBV/1]',
	'Instagram in-app'       => 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36 Instagram 312.0.0.32.112 Android',
	'Pinterest in-app'       => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [Pinterest/iOS]',
	'CUBOT phone'            => 'Mozilla/5.0 (Linux; Android 12; CUBOT X50) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36',
);
foreach ( $humans as $name => $ua ) {
	test( "real visitor counted: $name", function () use ( $ua ) {
		$_SERVER['HTTP_USER_AGENT'] = $ua;
		labt_visit( 2 );
		labt_run_request();
		check_same( 1, count( labt_events() ) );
	} );
}

test( 'labt_is_bot filter can add a custom bot', function () {
	add_filter_for_test( 'labt_is_bot', function ( $is_bot, $ua ) {
		return $is_bot || false !== stripos( $ua, 'iPhone' );
	} );
	labt_visit( 2 );
	labt_run_request();
	check_same( array(), labt_events() );
} );

suite( 'Analytics: stats (plan 2.3)' );

test( 'counts visitors and conversions per variant', function () {
	$now = gmdate( 'Y-m-d H:i:s' );
	$db  = $GLOBALS['wpdb'];
	foreach ( array( 'h1', 'h2', 'h3', 'h4' ) as $h ) {
		$db->raw_insert( 'assignment', 'a', $h, $now );
	}
	$db->raw_insert( 'assignment', 'b', 'h5', $now );
	$db->raw_insert( 'assignment', 'b', 'h6', $now );
	$db->raw_insert( 'conversion', 'a', 'h1', $now );
	$db->raw_insert( 'conversion', 'b', 'h5', $now );
	$db->raw_insert( 'conversion', 'b', 'h6', $now );
	$s = LABT_Analytics::get_stats( 1, 7 );
	check_same( array( 'assignments' => 4, 'conversions' => 1, 'cr' => 25.0 ), $s['a'] );
	check_same( array( 'assignments' => 2, 'conversions' => 2, 'cr' => 100.0 ), $s['b'] );
} );

test( 'date window never shows a rate above 100%', function () {
	$db  = $GLOBALS['wpdb'];
	$old = gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS );
	$now = gmdate( 'Y-m-d H:i:s' );
	// 3 visitors assigned 10 days ago convert today; 1 visitor assigned today.
	foreach ( array( 'o1', 'o2', 'o3' ) as $h ) {
		$db->raw_insert( 'assignment', 'a', $h, $old );
		$db->raw_insert( 'conversion', 'a', $h, $now );
	}
	$db->raw_insert( 'assignment', 'a', 'n1', $now );
	$week = LABT_Analytics::get_stats( 1, 7 )['a'];
	check_same( 1, $week['assignments'] );
	check_same( 0, $week['conversions'], 'old visitors\' conversions belong to their own cohort' );
	$all = LABT_Analytics::get_stats( 1, 0 )['a'];
	check_same( array( 'assignments' => 4, 'conversions' => 3, 'cr' => 75.0 ), $all );
} );

test( 'other campaigns are not mixed in', function () {
	$now = gmdate( 'Y-m-d H:i:s' );
	$GLOBALS['wpdb']->raw_insert( 'assignment', 'a', 'x', $now, 2, null, 99 ); // same page, other campaign
	check_same( 0, LABT_Analytics::get_stats( 1, 0 )['a']['assignments'] );
} );
