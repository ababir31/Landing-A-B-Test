<?php
// phpcs:ignoreFile -- test file. Phase 10: trend + country breakdown.

suite( 'Analytics detail: trend' );

/** Inserts an assignment (and optionally its conversion) at a UTC time. */
function labt_event( $campaign, $variant, $utc, $converted = false, $country = null ) {
	static $n = 0;
	$n++;
	$hash = 'h' . $n . '-' . mt_rand();
	$pdo  = $GLOBALS['wpdb']->pdo;
	$ins  = $pdo->prepare( 'INSERT INTO wp_landing_ab_events (event_type, variant, campaign_id, original_page_id, visitor_hash, country, created_at) VALUES (?,?,?,?,?,?,?)' );
	$ins->execute( array( 'assignment', $variant, $campaign, 2, $hash, $country, $utc ) );
	if ( $converted ) {
		$ins->execute( array( 'conversion', $variant, $campaign, 2, $hash, $country, gmdate( 'Y-m-d H:i:s', strtotime( $utc . ' UTC' ) + 3 * DAY_IN_SECONDS ) ) );
	}
}

test( 'one row per day, gaps included; cohort conversions; rate so far ends at the overall rate', function () {
	labt_reset();
	$GLOBALS['labt_tz'] = 'UTC';
	labt_event( 1, 'a', '2026-12-01 10:00:00', true );
	labt_event( 1, 'a', '2026-12-01 11:00:00' );
	labt_event( 1, 'b', '2026-12-01 12:00:00' );
	labt_event( 1, 'b', '2026-12-03 09:00:00', true );   // Dec 2 has nobody
	labt_event( 1, 'b', '2026-12-03 09:30:00', true );
	labt_event( 1, 'o', '2026-12-03 10:00:00' );         // stayed on Original: not in the trend
	labt_event( 1, 'o', '2026-12-06 10:00:00' );         // ...and a day with only them adds no row
	labt_event( 2, 'a', '2026-12-02 10:00:00', true );   // other test: ignored
	$t = LABT_Analytics::get_trend( 1, 0 );
	check_same( 'day', $t['unit'] );
	check_same( array( '2026-12-01', '2026-12-02', '2026-12-03' ), array_map( function ( $r ) { return gmdate( 'Y-m-d', $r['start'] ); }, $t['rows'] ) );
	check_same( array( 2, 1, 50.0 ), $t['rows'][0]['a'], 'Dec 1, A: 2 visitors, 1 converted (3 days later, still counted on Dec 1)' );
	check_same( array( 0, 0, 50.0 ), $t['rows'][1]['a'], 'Dec 2, A: nobody, rate so far unchanged' );
	check_same( array( 2, 2, 66.67 ), $t['rows'][2]['b'], 'Dec 3, B: rate so far = 2 of 3' );
	$stats = LABT_Analytics::get_stats( 1, 0 );
	check_same( $stats['b']['cr'], $t['rows'][2]['b'][2], 'last "so far" equals the overall rate' );
} );

test( 'days follow the site timezone (UTC 20:00 is the next day in Dhaka, +6)', function () {
	labt_reset();
	$GLOBALS['labt_tz'] = 'Asia/Dhaka';
	labt_event( 1, 'a', '2026-12-01 17:00:00' ); // 23:00 Dec 1 in Dhaka
	labt_event( 1, 'a', '2026-12-01 20:00:00' ); // 02:00 Dec 2 in Dhaka
	$t    = LABT_Analytics::get_trend( 1, 0 );
	$tz   = new DateTimeZone( 'Asia/Dhaka' );
	$days = array_map( function ( $r ) use ( $tz ) { return ( new DateTime( '@' . $r['start'] ) )->setTimezone( $tz )->format( 'Y-m-d H:i' ); }, $t['rows'] );
	check_same( array( '2026-12-01 00:00', '2026-12-02 00:00' ), $days );
	check_same( array( 1, 1 ), array( $t['rows'][0]['a'][0], $t['rows'][1]['a'][0] ) );
	$GLOBALS['labt_tz'] = 'UTC';
} );

test( 'running test: rows continue to today even after quiet days; no data → no rows', function () {
	labt_reset();
	check_same( array(), LABT_Analytics::get_trend( 1, 0 )['rows'] );
	labt_event( 1, 'a', '2026-12-01 10:00:00' );
	$t = LABT_Analytics::get_trend( 1, 0, strtotime( '2026-12-05 08:00:00 UTC' ) );
	check_same( 5, count( $t['rows'] ) );
} );

test( 'spans over 62 days are grouped by week, starting Monday', function () {
	labt_reset();
	labt_event( 1, 'a', '2026-09-02 10:00:00', true ); // a Wednesday
	labt_event( 1, 'b', '2026-12-10 10:00:00' );
	$t = LABT_Analytics::get_trend( 1, 0 );
	check_same( 'week', $t['unit'] );
	check_same( '2026-08-31', gmdate( 'Y-m-d', $t['rows'][0]['start'] ), 'first week starts on Monday Aug 31' );
	check_same( 'Mon', gmdate( 'D', end( $t['rows'] )['start'] ) );
	$sum = array_sum( array_map( function ( $r ) { return $r['a'][0] + $r['b'][0]; }, $t['rows'] ) );
	check_same( 2, $sum, 'every visitor lands in exactly one week' );
} );

suite( 'Analytics detail: countries' );

test( 'per country: visitors, where they were sent, conversions; most visitors first; not located = ""', function () {
	labt_reset();
	labt_event( 1, 'a', '2026-12-01 10:00:00', true, 'US' );
	labt_event( 1, 'a', '2026-12-01 10:00:00', false, 'US' );
	labt_event( 1, 'a', '2026-12-01 10:00:00', false, 'US' );
	labt_event( 1, 'b', '2026-12-01 10:00:00', true, 'BD' );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, 'GB' );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, 'GB' );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, null );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, null );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, null );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, null ); // 4 not located: more than any country, still last
	$c = LABT_Analytics::get_countries( 1, 0 );
	check_same( array( 'US', 'GB', 'BD', '' ), array_column( $c, 'code' ) );
	check_same( array( 3, 1, array( 'a' => 3 ) ), array( $c[0]['visitors'], $c[0]['conversions'], $c[0]['sent'] ) );
	check_same( array( 'o' => 2 ), $c[1]['sent'] );
	check_same( 4, $c[3]['visitors'], 'not located' );
	labt_event( 1, 'o', '2026-12-01 10:00:00', false, '??' ); // malformed code merges into "not located"
	$c = LABT_Analytics::get_countries( 1, 0 );
	check_same( array( 'o' => 5 ), end( $c )['sent'], 'merged rows add up' );
} );

test( 'a country whose list changed mid-test shows both destinations', function () {
	labt_reset();
	labt_event( 1, 'a', '2026-12-01 10:00:00', false, 'IN' );
	labt_event( 1, 'b', '2026-12-05 10:00:00', false, 'IN' );
	check_same( array( 'a' => 1, 'b' => 1 ), LABT_Analytics::get_countries( 1, 0 )[0]['sent'] );
} );
