<?php
// phpcs:ignoreFile -- test file. Phase 9: verdict + split check (LABT_Results).

suite( 'Results: verdict and confidence' );

function labt_m( $visitors, $conversions ) {
	return array( 'assignments' => $visitors, 'conversions' => $conversions );
}

test( 'normal distribution helper matches known values', function () {
	check( abs( LABT_Results::normal_cdf( 0 ) - 0.5 ) < 1e-6, 'cdf(0)' );
	check( abs( LABT_Results::normal_cdf( 1.96 ) - 0.9750 ) < 1e-4, 'cdf(1.96)' );
	check( abs( LABT_Results::normal_cdf( -1.96 ) - 0.0250 ) < 1e-4, 'cdf(-1.96)' );
} );

test( 'confidence: 5% vs 7% on 1,000 each ≈ 94% (worked by hand: z = 1.883)', function () {
	$c = LABT_Results::confidence( 1000, 50, 1000, 70 );
	check( abs( $c - 94.0 ) <= 0.1, "got $c" );
} );

test( 'no visitors → no_data; one side under 100 visitors → too early, with what is still needed', function () {
	check_same( 'no_data', LABT_Results::verdict( labt_m( 0, 0 ), labt_m( 0, 0 ) )['state'] );
	$v = LABT_Results::verdict( labt_m( 99, 5 ), labt_m( 150, 4 ) );
	check_same( array( 'too_early', 1, 1 ), array( $v['state'], $v['need_visitors'], $v['need_conversions'] ) );
	check_same( 'a', $v['leader'], 'leader still reported while too early' );
	check_same( null, $v['confidence'] );
} );

test( 'enough data, not significant → leading, with lift and confidence', function () {
	$v = LABT_Results::verdict( labt_m( 1000, 50 ), labt_m( 1000, 70 ) );
	check_same( array( 'leading', 'b', 40.0 ), array( $v['state'], $v['leader'], $v['lift'] ) );
	check( $v['confidence'] < LABT_Results::WIN_CONFIDENCE, 'below 95' );
} );

test( 'clear difference → winner (5% vs 8% on 1,000 each ≈ 99.3%)', function () {
	$v = LABT_Results::verdict( labt_m( 1000, 50 ), labt_m( 1000, 80 ) );
	check_same( array( 'winner', 'b' ), array( $v['state'], $v['leader'] ) );
	check( abs( $v['confidence'] - 99.3 ) <= 0.1, 'got ' . $v['confidence'] );
	check_same( '>99%', LABT_Results::format_confidence( $v['confidence'] ) );
	check_same( '94%', LABT_Results::format_confidence( 94.9 ), 'rounds down, never overstates' );
} );

test( 'A can win too; equal rates → tie; other side at 0% → no lift figure', function () {
	check_same( 'a', LABT_Results::verdict( labt_m( 1000, 90 ), labt_m( 1000, 50 ) )['leader'] );
	$t = LABT_Results::verdict( labt_m( 200, 10 ), labt_m( 400, 20 ) );
	check_same( array( 'tie', '' ), array( $t['state'], $t['leader'] ) );
	$z = LABT_Results::verdict( labt_m( 200, 0 ), labt_m( 200, 12 ) );
	check_same( array( 'b', null ), array( $z['leader'], $z['lift'] ) );
} );

test( 'bad input is clamped (conversions > visitors, negatives) instead of breaking the math', function () {
	$v = LABT_Results::verdict( labt_m( 100, 500 ), labt_m( -5, 3 ) );
	check( in_array( $v['state'], array( 'too_early', 'no_data' ), true ), 'state ' . $v['state'] );
	check_same( 0.0, LABT_Results::confidence( 100, 100, 100, 100 ), 'everyone converted on both sides' );
	$c = LABT_Results::verdict( labt_m( 150, 500 ), labt_m( 150, 3 ) ); // more conversions than visitors
	check( is_finite( (float) $c['confidence'] ) && $c['confidence'] <= 100, 'confidence stays a real percentage: ' . var_export( $c['confidence'], true ) );
	check_same( array( 'winner', 'a' ), array( $c['state'], $c['leader'] ) );
} );

suite( 'Results: 50/50 split check' );

test( 'small samples are not judged; normal wobble is fine; a lopsided split is flagged', function () {
	check_same( false, LABT_Results::split_check( 120, 79 )['checked'], 'under 200 visitors' );
	$ok = LABT_Results::split_check( 520, 480 );
	check( $ok['checked'] && ! $ok['uneven'], '52/48 on 1,000 is normal' );
	$edge = LABT_Results::split_check( 540, 460 ); // p ≈ 0.011: odd, but not alarming
	check( ! $edge['uneven'], '54/46 on 1,000 is not flagged (alarm only below p 0.001)' );
	$bad = LABT_Results::split_check( 600, 400 );
	check( $bad['uneven'], '60/40 on 1,000 is flagged' );
	check_same( array( 60.0, 40.0 ), array( $bad['share_a'], $bad['share_b'] ) );
} );

suite( 'Analytics page state' );

test( 'status comes from the test record; archived reads as stopped; no record → settings switch', function () {
	$opts = array( 'campaign_active' => 1, 'redirection_method' => 'geo' );
	$s    = LABT_Analytics::page_state( $opts, array( 'status' => 'running', 'method' => 'random', 'started_at' => '2026-12-01 10:00:00', 'ended_at' => null ) );
	check_same( array( 'running', 'random', strtotime( '2026-12-01 10:00:00 UTC' ), 0 ), array_values( $s ) );
	$off = array( 'campaign_active' => 0, 'redirection_method' => 'random' );
	check_same( 'stopped', LABT_Analytics::page_state( $off, array( 'status' => 'archived', 'method' => 'geo', 'started_at' => null, 'ended_at' => null ) )['status'] );
	// the redirect obeys the switch, so the page does too
	check_same( 'running', LABT_Analytics::page_state( $opts, array( 'status' => 'draft', 'method' => 'random', 'started_at' => null, 'ended_at' => null ) )['status'], 'switch on → running' );
	check_same( 'stopped', LABT_Analytics::page_state( $off, array( 'status' => 'running', 'method' => 'random', 'started_at' => null, 'ended_at' => null ) )['status'], 'switch off, record running → stopped' );
	check_same( 'draft', LABT_Analytics::page_state( $off, array( 'status' => 'draft', 'method' => 'random', 'started_at' => null, 'ended_at' => null ) )['status'] );
	check_same( array( 'running', 'geo' ), array_slice( array_values( LABT_Analytics::page_state( $opts, null ) ), 0, 2 ) );
	check_same( 'draft', LABT_Analytics::page_state( array( 'campaign_active' => 0, 'redirection_method' => 'random' ), null )['status'] );
} );

suite( 'Page links on cards' );

test( 'title links to the page in a new tab; Home Page only for the Original; missing pages show "-"', function () {
	labt_reset();
	$link = LABT_Settings::page_link( 7 );
	check( false !== strpos( $link, 'href="http://example.test/offer-a/"' ) && false !== strpos( $link, 'target="_blank"' ) && false !== strpos( $link, 'rel="noopener"' ), $link );
	check( false !== strpos( $link, 'screen-reader-text' ), 'tells screen readers it opens a new tab' );
	check( false === strpos( strip_tags( $link ), 'http' ), 'URL is not spelled out' );
	check_same( '-', LABT_Settings::page_link( 0 ), 'unset variant' );
	check( false !== strpos( LABT_Settings::page_link( 0, true ), 'Home Page' ), 'Original = Home Page' );
	check_same( '-', LABT_Settings::page_link( 999 ), 'deleted page' );
} );

test( 'export link: current test by range, a past test by id, always with a nonce', function () {
	$now  = LABT_Analytics::export_url( 7 );
	$past = LABT_Analytics::export_url( 0, 42 );
	check( false !== strpos( $now, 'action=landing_ab_test_export_csv' ) && false !== strpos( $now, 'days=7' ), $now );
	check( false === strpos( $now, 'campaign=' ), 'current test carries no id' );
	check( false !== strpos( $past, 'campaign=42' ) && false !== strpos( $past, 'days=0' ), $past );
	check( false !== strpos( $now, '_wpnonce=' ) && false !== strpos( $past, '_wpnonce=' ), 'nonce' );
} );
