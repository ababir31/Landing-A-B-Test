<?php
/**
 * Test history screen for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class owns
 * -----------------------------------------------------------------------------
 *   - The "History" admin page: the list of every test, and one test's
 *     detail page (?campaign=<id>) with its frozen results.
 *   - The history actions, all posted to admin-post.php
 *     (action=landing_ab_test_history, do=<action>):
 *
 *        save_result  winner + notes + name of a test
 *        duplicate    copy a test's setup into a new draft and open Settings
 *        archive      hide a finished test from the list (data kept)
 *        unarchive    bring it back
 *        delete       remove a test and its recorded data for good
 *
 *  A running test can't be archived or deleted (stop it first), and a test
 *  can't be duplicated while another one is running — duplicating makes the
 *  copy the current test on the Settings screen.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * History screen: list of past tests, test detail and its actions. See the file header for details.
 */
class LABT_History {

	/** Admin page slug. */
	const PAGE_SLUG = 'landing-ab-test-history';

	/** Nonce action shared by all history forms. */
	const NONCE_ACTION = 'landing_ab_test_history';

	/**
	 * Registers the admin-post handler. (The menu entry is added by
	 * LABT_Settings::add_settings_page() so all submenus live in one place.)
	 */
	public static function register_hooks() {
		add_action( 'admin_post_landing_ab_test_history', array( __CLASS__, 'handle_action' ) );
	}

	/**
	 * URL of the history list, or of one test with $args['campaign'].
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	// -------------------------------------------------------------------------
	// Actions
	// -------------------------------------------------------------------------

	/**
	 * Handles every History form (admin-post).
	 */
	public static function handle_action() {
		labt_verify_request( self::NONCE_ACTION );

		$task = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id   = isset( $_POST['campaign'] ) ? (int) $_POST['campaign'] : 0;
		$data = array(
			'winner' => isset( $_POST['winner'] ) ? sanitize_key( wp_unslash( $_POST['winner'] ) ) : '',
			'notes'  => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
			'name'   => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
		);

		$result = self::perform( $task, $id, $data );

		$url = $result['to_settings']
			? add_query_arg(
				array(
					'page'       => LABT_Settings::PAGE_SLUG,
					'lab_notice' => $result['notice'],
				),
				admin_url( 'admin.php' )
			)
			: self::url(
				array_filter(
					array(
						'campaign'   => $result['campaign'],
						'lab_notice' => $result['notice'],
					)
				)
			);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Carries out one history action. Separate from the HTTP handler so it
	 * can be tested directly.
	 *
	 * @param string $task Action name.
	 * @param int    $id   Campaign ID.
	 * @param array  $data ['winner' => string, 'notes' => string, 'name' => string].
	 * @return array{notice: string, campaign: int, to_settings: bool} See result().
	 */
	public static function perform( $task, $id, array $data = array() ) {
		$id = (int) $id;
		if ( ! LABT_Campaigns::get( $id ) ) {
			return self::result( 'not_found' );
		}

		switch ( $task ) {
			case 'save_result':
				self::save_result( $id, $data );
				return self::result( 'saved', $id );

			case 'duplicate':
				$current = LABT_Campaigns::current();
				if ( $current && LABT_Campaigns::STATUS_RUNNING === $current['status'] ) {
					return self::result( 'stop_first_duplicate', $id );
				}
				// The copy becomes a draft on Test Setup, ready to review and start.
				LABT_Settings::use_campaign( LABT_Campaigns::duplicate( $id ) );
				return self::result( 'duplicated', 0, true );

			case 'archive':
				if ( ! LABT_Campaigns::archive( $id ) ) {
					return self::result( 'stop_first', $id );
				}
				self::detach_if_current( $id );
				return self::result( 'archived' );

			case 'unarchive':
				LABT_Campaigns::unarchive( $id );
				return self::result( 'unarchived', $id );

			case 'delete':
				if ( ! LABT_Campaigns::delete( $id ) ) {
					return self::result( 'stop_first', $id );
				}
				if ( LABT_Winner::is_applied( $id ) ) {
					LABT_Winner::clear();
				}
				self::detach_if_current( $id );
				return self::result( 'deleted' );

			case 'apply_winner':
				$reason = LABT_Winner::apply( $id );
				return self::result( '' === $reason ? 'winner_applied' : 'winner_' . $reason, $id );

			case 'stop_winner':
				if ( LABT_Winner::is_applied( $id ) ) {
					LABT_Winner::clear();
				}
				return self::result( 'winner_stopped', $id );

			default:
				return self::result( 'unknown_action', $id );
		}
	}

	/**
	 * What perform() reports back.
	 *
	 * @param string $notice      Key of the message to show.
	 * @param int    $campaign    Test to show afterwards (0 = the list).
	 * @param bool   $to_settings Open Test Setup instead.
	 * @return array{notice: string, campaign: int, to_settings: bool}
	 */
	private static function result( $notice, $campaign = 0, $to_settings = false ) {
		return array(
			'notice'      => $notice,
			'campaign'    => (int) $campaign,
			'to_settings' => (bool) $to_settings,
		);
	}

	/**
	 * Saves the outcome (winner, notes) and an optional new name.
	 *
	 * @param int   $id   Campaign ID.
	 * @param array $data ['winner' => string, 'notes' => string, 'name' => string].
	 */
	private static function save_result( $id, array $data ) {
		LABT_Campaigns::set_result( $id, isset( $data['winner'] ) ? $data['winner'] : '', isset( $data['notes'] ) ? $data['notes'] : '' );
		$name = isset( $data['name'] ) ? trim( (string) $data['name'] ) : '';
		if ( '' === $name ) {
			return;
		}
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
		LABT_Campaigns::update( $id, array( 'name' => $name ) );
		self::sync_current_name( $id, $name );
	}

	/**
	 * When the test shown on the Settings screen is archived or deleted,
	 * Settings keeps the pages on screen but no longer points at that test,
	 * so the next Save / Start creates a fresh one.
	 *
	 * @param int $id Campaign ID.
	 */
	private static function detach_if_current( $id ) {
		$options = LABT_Settings::get_options();
		if ( (int) $options['campaign_id'] !== (int) $id ) {
			return;
		}
		$options['campaign_id']     = 0;
		$options['cookie_key']      = '';
		$options['campaign_name']   = '';
		$options['campaign_active'] = 0;
		update_option( LABT_Settings::OPTION_NAME, $options );
	}

	/**
	 * Keeps the Settings screen's copy of the name in step when the
	 * current test is renamed from History.
	 *
	 * @param int    $id   Campaign ID.
	 * @param string $name New name.
	 */
	private static function sync_current_name( $id, $name ) {
		$options = LABT_Settings::get_options();
		if ( (int) $options['campaign_id'] === (int) $id ) {
			$options['campaign_name'] = $name;
			update_option( LABT_Settings::OPTION_NAME, $options );
		}
	}

	// -------------------------------------------------------------------------
	// Page
	// -------------------------------------------------------------------------

	/**
	 * Renders the list, or one test when ?campaign=<id> is present.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameters.
		$notice        = isset( $_GET['lab_notice'] ) ? sanitize_key( wp_unslash( $_GET['lab_notice'] ) ) : '';
		$campaign_id   = isset( $_GET['campaign'] ) ? (int) $_GET['campaign'] : 0;
		$show_archived = ! empty( $_GET['archived'] );
		// phpcs:enable

		$notice_text = self::notice_text( $notice );
		$current_id  = (int) LABT_Settings::get_options()['campaign_id'];

		if ( $campaign_id > 0 ) {
			$campaign = LABT_Campaigns::get( $campaign_id );
			if ( $campaign ) {
				$results       = LABT_Campaigns::results( $campaign );
				$is_current    = ( $campaign_id === $current_id );
				$is_running    = LABT_Campaigns::STATUS_RUNNING === $campaign['status'];
				$verdict       = LABT_Results::verdict( $results['a'], $results['b'] );
				$lab_trend     = LABT_Analytics::get_trend( $campaign_id, 0, $is_running ? time() : 0 );
				$lab_countries = 'geo' === $campaign['method'] ? LABT_Analytics::get_countries( $campaign_id, 0 ) : array();
				require LABT_PLUGIN_DIR . 'views/admin/history-detail.php';
				return;
			}
			$notice_text = self::notice_text( 'not_found' );
		}

		$campaigns      = LABT_Campaigns::list_all( $show_archived );
		$archived_count = LABT_Campaigns::count_archived();
		$rows           = array();
		foreach ( $campaigns as $c ) {
			$rows[] = array(
				'campaign' => $c,
				'results'  => LABT_Campaigns::results( $c ),
			);
		}
		require LABT_PLUGIN_DIR . 'views/admin/history-page.php';
	}

	/**
	 * Message for a ?lab_notice key.
	 *
	 * @param string $key Notice key.
	 * @return array{0: string, 1: string}|null [text, type] or null.
	 */
	public static function notice_text( $key ) {
		$map = array(
			'saved'                => array( __( 'Test saved.', 'landing-ab-test' ), 'success' ),
			'archived'             => array( __( 'Test archived. Its results are kept; use "Show archived" to see it.', 'landing-ab-test' ), 'success' ),
			'unarchived'           => array( __( 'Test restored to the history list.', 'landing-ab-test' ), 'success' ),
			'deleted'              => array( __( 'Test and its recorded data deleted.', 'landing-ab-test' ), 'success' ),
			'stop_first'           => array( __( 'This test is running. Stop it on the Test Setup screen first.', 'landing-ab-test' ), 'error' ),
			'stop_first_duplicate' => array( __( 'Another test is running. Stop it before setting up a copy.', 'landing-ab-test' ), 'error' ),
			'not_found'            => array( __( 'That test no longer exists.', 'landing-ab-test' ), 'error' ),
			'unknown_action'       => array( __( 'Unknown action.', 'landing-ab-test' ), 'error' ),
			'winner_applied'       => array( __( 'Done. Everyone who opens the Original page is now sent to the winning page.', 'landing-ab-test' ), 'success' ),
			'winner_stopped'       => array( __( 'Stopped sending visitors to the winner. The Original page is shown again.', 'landing-ab-test' ), 'success' ),
		);
		foreach ( array( 'running', 'no_winner', 'another_running', 'page_unavailable', 'not_found' ) as $reason ) {
			$map[ 'winner_' . $reason ] = array( LABT_Winner::reason_text( $reason ), 'error' );
		}
		return isset( $map[ $key ] ) ? $map[ $key ] : null;
	}

	// -------------------------------------------------------------------------
	// Formatting helpers for the views
	// -------------------------------------------------------------------------

	/**
	 * Status badge: [label, css modifier].
	 *
	 * @param array $c Campaign.
	 * @return array{0: string, 1: string}
	 */
	public static function status_badge( array $c ) {
		switch ( $c['status'] ) {
			case LABT_Campaigns::STATUS_RUNNING:
				return array( __( 'Running', 'landing-ab-test' ), 'active' );
			case LABT_Campaigns::STATUS_STOPPED:
				return array( __( 'Finished', 'landing-ab-test' ), 'inactive' );
			case LABT_Campaigns::STATUS_ARCHIVED:
				return array( __( 'Archived', 'landing-ab-test' ), 'inactive' );
			default:
				return array( __( 'Not started', 'landing-ab-test' ), 'draft' );
		}
	}

	/**
	 * "12 Nov 2026 to 3 Dec 2026 (21 days)" / "since 12 Nov 2026 (5 days)" / "-".
	 *
	 * @param array $c Campaign.
	 * @return string
	 */
	public static function date_range( array $c ) {
		if ( empty( $c['started_at'] ) ) {
			return '-';
		}
		$fmt   = get_option( 'date_format' );
		$start = get_date_from_gmt( $c['started_at'], $fmt );
		$end   = empty( $c['ended_at'] ) ? null : get_date_from_gmt( $c['ended_at'], $fmt );
		$days  = self::duration_days( $c );
		/* translators: %d: number of days */
		$length = sprintf( _n( '%d day', '%d days', $days, 'landing-ab-test' ), $days );
		return $end
			/* translators: 1: start date, 2: end date, 3: length such as "5 days" */
			? sprintf( __( '%1$s to %2$s (%3$s)', 'landing-ab-test' ), $start, $end, $length )
			/* translators: 1: start date, 2: length such as "5 days" */
			: sprintf( __( 'since %1$s (%2$s)', 'landing-ab-test' ), $start, $length );
	}

	/**
	 * Whole days between start and end (or now). At least 1 once started.
	 *
	 * @param array $c Campaign.
	 * @return int
	 */
	public static function duration_days( array $c ) {
		if ( empty( $c['started_at'] ) ) {
			return 0;
		}
		$start = strtotime( $c['started_at'] . ' UTC' );
		$end   = empty( $c['ended_at'] ) ? time() : strtotime( $c['ended_at'] . ' UTC' );
		return max( 1, (int) ceil( ( $end - $start ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Winner label.
	 *
	 * @param string|null $winner Stored value.
	 * @return string
	 */
	public static function winner_label( $winner ) {
		switch ( $winner ) {
			case 'a':
				return __( 'Variant A', 'landing-ab-test' );
			case 'b':
				return __( 'Variant B', 'landing-ab-test' );
			case 'none':
				return __( 'No clear winner', 'landing-ab-test' );
			default:
				return '-';
		}
	}

	/**
	 * Plain page title for a page ID (0 = Home Page).
	 *
	 * @param int  $id           Page ID.
	 * @param bool $zero_is_home 0 means the home page (Original) or "none" (variants).
	 * @return string
	 */
	public static function page_title( $id, $zero_is_home = false ) {
		$id = (int) $id;
		if ( 0 === $id ) {
			return $zero_is_home ? __( 'Home Page', 'landing-ab-test' ) : '-';
		}
		$title = get_the_title( $id );
		/* translators: %d: page ID of a page that no longer exists */
		return '' !== (string) $title ? $title : sprintf( __( 'Deleted page #%d', 'landing-ab-test' ), $id );
	}
}
