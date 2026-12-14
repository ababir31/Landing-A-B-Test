<?php
// phpcs:ignoreFile -- test file. Real LABT_History + LABT_Campaigns + LABT_Settings on SQLite.

/** Visits/conversions for campaign $id: $a = [visits, conv], $b = [visits, conv]. */
function labt_hist_events( $id, array $a, array $b ) {
	$db = $GLOBALS['wpdb'];
	foreach ( array( 'a' => $a, 'b' => $b ) as $v => $n ) {
		for ( $i = 0; $i < $n[0]; $i++ ) {
			$db->raw_insert( 'assignment', $v, "h$id$v$i", '2026-12-01 10:00:00', 2, null, $id );
			if ( $i < $n[1] ) {
				$db->raw_insert( 'conversion', $v, "h$id$v$i", '2026-12-01 11:00:00', 2, null, $id );
			}
		}
	}
}

/** Start a test with events, then stop it. Returns its ID. */
function labt_hist_finished_test( $name, array $a = array( 4, 1 ), array $b = array( 4, 2 ), $winner = null, $notes = null ) {
	$s  = labt_save( LABT_SETUP + array( 'campaign_name' => $name, 'campaign_id' => 0, 'cookie_key' => '' ), 'start' );
	$id = $s['campaign_id'];
	labt_hist_events( $id, $a, $b );
	labt_save( array(), 'stop' );
	if ( null !== $winner || null !== $notes ) {
		LABT_Campaigns::set_result( $id, $winner, (string) $notes );
	}
	return $id;
}

function labt_event_count( $id ) {
	return (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_landing_ab_events WHERE campaign_id = " . (int) $id );
}

suite( 'History: stop dialog' );

test( 'stopping with a winner and notes saves both, with frozen results', function () {
	labt_fresh_site();
	$s = labt_save( LABT_SETUP, 'start' );
	labt_hist_events( $s['campaign_id'], array( 10, 1 ), array( 10, 3 ) );
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => 'b', 'notes' => 'Shorter headline won' ) );
	$c = LABT_Campaigns::get( $s['campaign_id'] );
	check_same( 'stopped', $c['status'] );
	check_same( 'b', $c['winner'] );
	check_same( 'Shorter headline won', $c['notes'] );
	check_same( 3, $c['final_stats']['b']['conversions'] );
} );

test( 'stopping with "decide later" and empty notes keeps notes written earlier', function () {
	labt_fresh_site();
	$s = labt_save( LABT_SETUP, 'start' );
	LABT_Campaigns::update( $s['campaign_id'], array( 'notes' => 'written during the test' ) );
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => '', 'notes' => null ) );
	$c = LABT_Campaigns::get( $s['campaign_id'] );
	check_same( null, $c['winner'] );
	check_same( 'written during the test', $c['notes'] );
} );

test( 'a bogus winner value is ignored', function () {
	labt_fresh_site();
	$s = labt_save( LABT_SETUP, 'start' );
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), 'stop', 'new', array( 'winner' => 'c', 'notes' => null ) );
	check_same( null, LABT_Campaigns::get( $s['campaign_id'] )['winner'] );
} );

test( 'winner/notes are only used when stopping, not on a plain Save', function () {
	labt_fresh_site();
	$s = labt_save( LABT_SETUP, 'start' );
	LABT_Setup_Form::apply_campaign_changes( LABT_Settings::get_options(), '', 'continue', array( 'winner' => 'a', 'notes' => 'x' ) );
	$c = LABT_Campaigns::get( $s['campaign_id'] );
	check_same( 'running', $c['status'] );
	check_same( null, $c['winner'] );
} );

suite( 'History: list and results' );

test( 'list shows running first, then newest; archived hidden unless asked', function () {
	labt_fresh_site();
	$old = labt_hist_finished_test( 'Old' );
	LABT_Campaigns::update( $old, array( 'started_at' => '2026-01-01 00:00:00' ) );
	$mid = labt_hist_finished_test( 'Mid' );
	LABT_Campaigns::update( $mid, array( 'started_at' => '2026-06-01 00:00:00' ) );
	$arch = labt_hist_finished_test( 'Gone' );
	LABT_History::perform( 'archive', $arch );
	$run = labt_save( LABT_SETUP + array( 'campaign_name' => 'Now', 'campaign_id' => 0, 'cookie_key' => '' ), 'start' )['campaign_id'];
	LABT_Campaigns::update( $run, array( 'started_at' => '2025-01-01 00:00:00' ) ); // oldest start, still first
	$names = array_column( LABT_Campaigns::list_all(), 'name' );
	check_same( array( 'Now', 'Mid', 'Old' ), $names );
	check_same( 4, count( LABT_Campaigns::list_all( true ) ) );
	check_same( 1, LABT_Campaigns::count_archived() );
} );

test( 'finished test shows its frozen numbers, even after more events arrive', function () {
	labt_fresh_site();
	$id = labt_hist_finished_test( 'T', array( 4, 1 ), array( 4, 2 ) );
	labt_hist_events( $id, array( 50, 50 ), array( 0, 0 ) ); // late junk rows
	$r = LABT_Campaigns::results( LABT_Campaigns::get( $id ) );
	check_same( 4, $r['a']['assignments'] );
	check_same( 25.0, (float) $r['a']['cr'] );
	check_same( 50.0, (float) $r['b']['cr'] );
} );

test( 'running test shows live numbers', function () {
	labt_fresh_site();
	$id = labt_save( LABT_SETUP, 'start' )['campaign_id'];
	labt_hist_events( $id, array( 2, 1 ), array( 3, 0 ) );
	$r = LABT_Campaigns::results( LABT_Campaigns::get( $id ) );
	check_same( 2, $r['a']['assignments'] );
	check_same( 3, $r['b']['assignments'] );
} );

suite( 'History: actions' );

test( 'save_result stores winner, notes and new name; renaming the current test updates Settings', function () {
	labt_fresh_site();
	$id  = labt_hist_finished_test( 'T' );
	$out = LABT_History::perform( 'save_result', $id, array( 'winner' => 'a', 'notes' => 'A won', 'name' => 'Hero image test' ) );
	$c   = LABT_Campaigns::get( $id );
	check_same( 'saved', $out['notice'] );
	check_same( array( 'a', 'A won', 'Hero image test' ), array( $c['winner'], $c['notes'], $c['name'] ) );
	check_same( 'Hero image test', LABT_Settings::get_options()['campaign_name'] );
} );

test( 'save_result with an empty name keeps the old name; "not decided" clears the winner', function () {
	labt_fresh_site();
	$id = labt_hist_finished_test( 'Keep me', array( 1, 0 ), array( 1, 0 ), 'a' );
	LABT_History::perform( 'save_result', $id, array( 'winner' => '', 'notes' => '', 'name' => '  ' ) );
	$c = LABT_Campaigns::get( $id );
	check_same( 'Keep me', $c['name'] );
	check_same( null, $c['winner'] );
} );

test( 'duplicate → new draft with the same setup, shown on Settings, own cookie key, no data', function () {
	labt_fresh_site();
	$src = labt_save( array_merge( LABT_SETUP, array( 'redirection_method' => 'geo', 'variant_a_countries' => array( 'US' ), 'variant_b_countries' => array( 'BD', 'IN' ), 'campaign_name' => 'Geo run' ) ), 'start' )['campaign_id'];
	labt_hist_events( $src, array( 3, 1 ), array( 3, 1 ) );
	labt_save( array(), 'stop' );
	$out = LABT_History::perform( 'duplicate', $src );
	$opt = LABT_Settings::get_options();
	$new = LABT_Campaigns::get( $opt['campaign_id'] );
	check_same( true, $out['to_settings'] );
	check( $new['id'] !== $src, 'a new campaign' );
	check_same( 'draft', $new['status'] );
	check_same( 'Copy of Geo run', $new['name'] );
	check_same( array( 'geo', array( 'US' ), array( 'BD', 'IN' ), 7, 10 ), array( $new['method'], $new['countries_a'], $new['countries_b'], $new['variant_a_page_id'], $new['variant_b_page_id'] ) );
	check_same( 'c' . $new['id'], $opt['cookie_key'] );
	check_same( array( 'geo', array( 'BD', 'IN' ), 0 ), array( $opt['redirection_method'], $opt['variant_b_countries'], $opt['campaign_active'] ) );
	check_same( 0, labt_event_count( $new['id'] ) );
	check_same( 'stopped', LABT_Campaigns::get( $src )['status'] );
} );

test( 'duplicate is refused while another test is running', function () {
	labt_fresh_site();
	$old = labt_hist_finished_test( 'Old' );
	$run = labt_save( LABT_SETUP + array( 'campaign_id' => 0, 'cookie_key' => '' ), 'start' )['campaign_id'];
	$before = labt_campaign_count();
	$out = LABT_History::perform( 'duplicate', $old );
	check_same( 'stop_first_duplicate', $out['notice'] );
	check_same( $before, labt_campaign_count() );
	check_same( $run, LABT_Settings::get_options()['campaign_id'] );
	check_same( 1, LABT_Settings::get_options()['campaign_active'] );
} );

test( 'a duplicated draft can be started and records under its own campaign', function () {
	labt_fresh_site();
	$src = labt_hist_finished_test( 'T' );
	LABT_History::perform( 'duplicate', $src );
	$s = labt_save( array(), 'start' );
	check( $s['campaign_id'] !== $src, 'started the copy' );
	check_same( 'running', LABT_Campaigns::get( $s['campaign_id'] )['status'] );
	check_same( 1, $s['campaign_active'] );
} );

test( 'archive / unarchive keep data; running test cannot be archived', function () {
	labt_fresh_site();
	$id = labt_hist_finished_test( 'T' );
	$n  = labt_event_count( $id );
	check_same( 'archived', LABT_History::perform( 'archive', $id )['notice'] );
	check_same( 'archived', LABT_Campaigns::get( $id )['status'] );
	check_same( $n, labt_event_count( $id ) );
	LABT_History::perform( 'unarchive', $id );
	check_same( 'stopped', LABT_Campaigns::get( $id )['status'] );

	$run = labt_save( LABT_SETUP + array( 'campaign_id' => 0, 'cookie_key' => '' ), 'start' )['campaign_id'];
	check_same( 'stop_first', LABT_History::perform( 'archive', $run )['notice'] );
	check_same( 'running', LABT_Campaigns::get( $run )['status'] );
} );

test( 'an archived draft comes back as a draft', function () {
	labt_fresh_site();
	$id = labt_save( LABT_SETUP )['campaign_id'];
	LABT_History::perform( 'archive', $id );
	LABT_History::perform( 'unarchive', $id );
	check_same( 'draft', LABT_Campaigns::get( $id )['status'] );
} );

test( 'delete removes only that test and its events; running test cannot be deleted', function () {
	labt_fresh_site();
	$keep = labt_hist_finished_test( 'Keep' );
	$del  = labt_hist_finished_test( 'Delete' );
	$kept = labt_event_count( $keep );
	check_same( 'deleted', LABT_History::perform( 'delete', $del )['notice'] );
	check_same( null, LABT_Campaigns::get( $del ) );
	check_same( 0, labt_event_count( $del ) );
	check_same( $kept, labt_event_count( $keep ) );

	$run = labt_save( LABT_SETUP + array( 'campaign_id' => 0, 'cookie_key' => '' ), 'start' )['campaign_id'];
	labt_hist_events( $run, array( 1, 0 ), array( 1, 0 ) );
	check_same( 'stop_first', LABT_History::perform( 'delete', $run )['notice'] );
	check_same( 2, labt_event_count( $run ) );
} );

test( 'deleting the test shown on Settings detaches it; next Save makes a fresh draft', function () {
	labt_fresh_site();
	$id = labt_hist_finished_test( 'T' );
	check_same( $id, LABT_Settings::get_options()['campaign_id'] );
	LABT_History::perform( 'delete', $id );
	$opt = LABT_Settings::get_options();
	check_same( array( 0, '', 7 ), array( $opt['campaign_id'], $opt['cookie_key'], $opt['variant_a_page_id'] ) );
	$s = labt_save();
	check( $s['campaign_id'] > 0 && $s['campaign_id'] !== $id, 'new draft created' );
	check_same( 'draft', LABT_Campaigns::get( $s['campaign_id'] )['status'] );
} );

test( 'archiving the test shown on Settings detaches it too', function () {
	labt_fresh_site();
	$id = labt_hist_finished_test( 'T' );
	LABT_History::perform( 'archive', $id );
	check_same( 0, LABT_Settings::get_options()['campaign_id'] );
} );

test( 'unknown action or missing test does nothing', function () {
	labt_fresh_site();
	$id     = labt_hist_finished_test( 'T' );
	$before = labt_campaign_count();
	check_same( 'unknown_action', LABT_History::perform( 'drop_tables', $id )['notice'] );
	check_same( 'not_found', LABT_History::perform( 'delete', 99999 )['notice'] );
	check_same( $before, labt_campaign_count() );
} );

suite( 'History: formatting' );

test( 'duration counts whole days, at least 1; draft has none', function () {
	check_same( 0, LABT_History::duration_days( array( 'started_at' => null, 'ended_at' => null ) ) );
	check_same( 1, LABT_History::duration_days( array( 'started_at' => '2026-12-01 10:00:00', 'ended_at' => '2026-12-01 10:05:00' ) ) );
	check_same( 21, LABT_History::duration_days( array( 'started_at' => '2026-11-12 00:00:00', 'ended_at' => '2026-12-03 00:00:00' ) ) );
} );

test( 'page titles: Home Page, deleted page, unset variant', function () {
	check_same( 'Home Page', LABT_History::page_title( 0, true ) );
	check_same( '-', LABT_History::page_title( 0 ) );
	check_same( 'Offer A', LABT_History::page_title( 7 ) );
	check_same( 'Deleted page #404', LABT_History::page_title( 404 ) );
} );
