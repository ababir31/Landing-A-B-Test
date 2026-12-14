<?php
/**
 * What happens when the Test Setup form is posted: Save, Start, Stop, and
 * the "Reset my cookies" tool.
 *
 * -----------------------------------------------------------------------------
 *  Flow of one Save / Start / Stop
 * -----------------------------------------------------------------------------
 *  handle_save()
 *    1. labt_verify_request()     capability + nonce
 *    2. read_*()                  the posted form, sanitized field by field
 *    3. apply_campaign_changes()  validate, change the test records, save
 *                                 the option the front end reads
 *    4. apply_country_database()  the monthly DB-IP update switch / button
 *    5. redirect back to Test Setup with the notices
 *
 *  apply_campaign_changes() is the ONE place where a test's lifecycle
 *  changes (see LABT_Campaigns for the statuses). It is public so tests and
 *  History can drive it directly.
 *
 * -----------------------------------------------------------------------------
 *  Stability note
 * -----------------------------------------------------------------------------
 *  The admin-post actions ('landing_ab_test_save',
 *  'landing_ab_test_reset_my_cookies') are posted by the screen's forms;
 *  keep the names when refactoring.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the Test Setup form posts. See the file header for details.
 */
class LABT_Setup_Form {

	/**
	 * Registers the two admin-post handlers.
	 */
	public static function register_hooks() {
		add_action( 'admin_post_landing_ab_test_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_landing_ab_test_reset_my_cookies', array( __CLASS__, 'handle_reset_my_cookies' ) );
	}

	// -------------------------------------------------------------------------
	// Save / Start / Stop
	// -------------------------------------------------------------------------

	/**
	 * Save handler for the main form. Start and Stop post the same form with
	 * lab_toggle=start|stop, so whatever is on screen is saved with them.
	 */
	public static function handle_save() {
		labt_verify_request( LABT_Settings::NONCE_ACTION );

		$form = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in the read_*() helpers.

		$toggle = self::read_toggle( $form );
		$saved  = self::apply_campaign_changes(
			self::read_setup( $form, LABT_Settings::get_options() ),
			$toggle,
			self::read_change_mode( $form ),
			self::read_stop_details( $form )
		);
		self::apply_country_database( $form );

		// Keep the add_settings_error() messages across the redirect.
		self::persist_admin_notices();

		$args = array(
			'page'    => LABT_Settings::PAGE_SLUG,
			'updated' => '1',
		);
		// Only announce "started" if the start really happened; otherwise the
		// "can't start yet" error explains why.
		if ( 'stop' === $toggle || ( 'start' === $toggle && ! empty( $saved['campaign_active'] ) ) ) {
			$args['toggled'] = $toggle;
		}
		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	/**
	 * The test setup fields of the form. The status is not a form field: it
	 * only changes through Start / Stop. The test's identity is carried
	 * over from the saved options.
	 *
	 * @param array $form    Unslashed $_POST.
	 * @param array $current Saved options.
	 * @return array Raw settings for apply_campaign_changes().
	 */
	private static function read_setup( array $form, array $current ) {
		$countries = static function ( $key ) use ( $form ) {
			return isset( $form[ $key ] ) ? array_map( 'sanitize_text_field', (array) $form[ $key ] ) : array();
		};
		return array(
			'campaign_name'        => isset( $form['campaign_name'] ) ? sanitize_text_field( $form['campaign_name'] ) : $current['campaign_name'],
			'original_page_id'     => isset( $form['original_page_id'] ) ? (int) $form['original_page_id'] : 0,
			'variant_a_page_id'    => isset( $form['variant_a_page_id'] ) ? (int) $form['variant_a_page_id'] : 0,
			'variant_b_page_id'    => isset( $form['variant_b_page_id'] ) ? (int) $form['variant_b_page_id'] : 0,
			'redirection_method'   => isset( $form['redirection_method'] ) ? sanitize_text_field( $form['redirection_method'] ) : 'random',
			'trusted_proxy_header' => isset( $form['trusted_proxy_header'] ) ? sanitize_key( $form['trusted_proxy_header'] ) : 'direct',
			// Only known country codes survive LABT_Settings::sanitize_options().
			'variant_a_countries'  => $countries( 'variant_a_countries' ),
			'variant_b_countries'  => $countries( 'variant_b_countries' ),
			'campaign_active'      => $current['campaign_active'],
			'campaign_id'          => $current['campaign_id'],
			'cookie_key'           => $current['cookie_key'],
		);
	}

	/**
	 * Which button was pressed: 'start', 'stop', or '' for Save.
	 *
	 * @param array $form Unslashed $_POST.
	 * @return string
	 */
	private static function read_toggle( array $form ) {
		$toggle = isset( $form['lab_toggle'] ) ? sanitize_key( $form['lab_toggle'] ) : '';
		return in_array( $toggle, array( 'start', 'stop' ), true ) ? $toggle : '';
	}

	/**
	 * When the setup of a RUNNING test changes, the admin chooses between
	 * starting a new test ('new', the default: keeps results comparable)
	 * and continuing the current one ('continue').
	 *
	 * @param array $form Unslashed $_POST.
	 * @return string
	 */
	private static function read_change_mode( array $form ) {
		return ( isset( $form['lab_change_mode'] ) && 'continue' === sanitize_key( $form['lab_change_mode'] ) ) ? 'continue' : 'new';
	}

	/**
	 * The optional outcome from the "Stop test" dialog. Empty notes mean
	 * "leave unchanged" (null): notes may already exist from History.
	 *
	 * @param array $form Unslashed $_POST.
	 * @return array{winner: string, notes: string|null, apply: bool}
	 */
	private static function read_stop_details( array $form ) {
		$notes = isset( $form['lab_notes'] ) ? sanitize_textarea_field( $form['lab_notes'] ) : '';
		return array(
			'winner' => isset( $form['lab_winner'] ) ? sanitize_key( $form['lab_winner'] ) : '',
			'notes'  => '' === $notes ? null : $notes,
			'apply'  => ! empty( $form['lab_apply_winner'] ),
		);
	}

	/**
	 * The country database section: the monthly update switch and the
	 * "Update now" button. The hidden lab_geoip_form field tells "unticked"
	 * apart from "section not on the page".
	 *
	 * @param array $form Unslashed $_POST.
	 */
	private static function apply_country_database( array $form ) {
		if ( ! empty( $form['lab_geoip_form'] ) ) {
			// Always applied (not only on change), so saving also repairs a
			// missing schedule.
			LABT_GeoIP_Updater::set_enabled( ! empty( $form['lab_geoip_auto'] ) );
		}
		if ( ! empty( $form['lab_geoip_update'] ) ) {
			$result = LABT_GeoIP_Updater::update_now();
			add_settings_error( 'landing_ab_test', 'geoip_update', esc_html( $result['message'] ), $result['ok'] ? 'success' : 'error' );
		}
	}

	// -------------------------------------------------------------------------
	// Test lifecycle
	// -------------------------------------------------------------------------

	/**
	 * Applies a Save / Start / Stop to the test records and saves the
	 * settings option the front end reads.
	 *
	 * Rules (see LABT_Campaigns for the lifecycle):
	 *   - Running test, setup unchanged (or only renamed): updated in place.
	 *   - Running test, setup changed:
	 *       change_mode "new"      the running test is stopped (results
	 *                              frozen) and a new test starts.
	 *       change_mode "continue" the running test is updated in place.
	 *   - Stop: the running test is stopped. If the setup on screen was also
	 *     changed, that setup becomes a new draft.
	 *   - Stopped / archived tests are history: a changed setup or a Start
	 *     creates a NEW test; otherwise only the name can change.
	 *   - Draft: updated in place; Start makes it running.
	 *   - Validation refusing to start (e.g. pages not distinct) leaves the
	 *     test a draft and shows the reason.
	 *
	 * @param array  $input        Raw settings (see read_setup()).
	 * @param string $toggle       'start', 'stop' or ''.
	 * @param string $change_mode  'new' or 'continue'.
	 * @param array  $stop_details Optional ['winner' => 'a'|'b'|'none'|'', 'notes' => string|null,
	 *                             'apply' => bool] used when the test is stopped. 'apply' sends
	 *                             every visitor to the winner afterwards (LABT_Winner).
	 * @return array The saved settings.
	 */
	public static function apply_campaign_changes( array $input, $toggle, $change_mode, array $stop_details = array() ) {
		if ( 'start' === $toggle ) {
			$input['campaign_active'] = 1;
		} elseif ( 'stop' === $toggle ) {
			$input['campaign_active'] = 0;
		}

		$options  = LABT_Settings::sanitize_options( $input ); // May refuse the start.
		$setup    = LABT_Campaigns::setup_from_options( $options );
		$campaign = LABT_Campaigns::get( $options['campaign_id'] );

		if ( $campaign && LABT_Campaigns::STATUS_RUNNING === $campaign['status'] ) {
			$id = self::change_running_test( $campaign, $setup, $options, $toggle, $change_mode, $stop_details );
		} else {
			$id = self::change_idle_test( $campaign, $setup, $options, $toggle );
		}
		return self::save_as_current( $options, $id );
	}

	/**
	 * Save / Stop on a running test.
	 *
	 * @param array  $campaign     The running test.
	 * @param array  $setup        Setup on screen (LABT_Campaigns::setup_from_options()).
	 * @param array  $options      Sanitized settings.
	 * @param string $toggle       'stop' or ''.
	 * @param string $change_mode  'new' or 'continue'.
	 * @param array  $stop_details See apply_campaign_changes().
	 * @return int The test Test Setup shows afterwards.
	 */
	private static function change_running_test( array $campaign, array $setup, array $options, $toggle, $change_mode, array $stop_details ) {
		$id      = (int) $campaign['id'];
		$changed = LABT_Campaigns::setup_changed( $campaign, $setup );

		if ( 'stop' === $toggle ) {
			return self::stop_running_test( $campaign, $setup, $changed, $stop_details );
		}

		if ( $changed && 'new' === $change_mode ) {
			// Keep results comparable: freeze this test, start a new one.
			LABT_Campaigns::stop( $id );
			$id = LABT_Campaigns::create( $setup );
			if ( ! empty( $options['campaign_active'] ) ) {
				LABT_Campaigns::start( $id );
				add_settings_error(
					'landing_ab_test',
					'new_test_started',
					esc_html__( 'You changed the setup of a running test, so a new test was started. The previous test and its results are saved.', 'landing-ab-test' ),
					'info'
				);
			}
			return $id;
		}

		LABT_Campaigns::update( $id, $setup );
		if ( empty( $options['campaign_active'] ) ) {
			// The saved setup is no longer valid (e.g. a page was
			// unpublished), so the test can't keep running.
			LABT_Campaigns::stop( $id );
		}
		return $id;
	}

	/**
	 * Stop pressed on a running test: freeze it with the outcome from the
	 * Stop dialog, optionally apply the winner, and keep a changed setup as
	 * a new draft.
	 *
	 * @param array $campaign     The running test.
	 * @param array $setup        Setup on screen.
	 * @param bool  $changed      Whether the setup on screen differs from the test's.
	 * @param array $stop_details See apply_campaign_changes().
	 * @return int The test Test Setup shows afterwards.
	 */
	private static function stop_running_test( array $campaign, array $setup, $changed, array $stop_details ) {
		$id = (int) $campaign['id'];
		LABT_Campaigns::update( $id, array( 'name' => $setup['name'] ) );
		LABT_Campaigns::stop(
			$id,
			isset( $stop_details['winner'] ) ? $stop_details['winner'] : null,
			isset( $stop_details['notes'] ) ? $stop_details['notes'] : null
		);
		if ( ! empty( $stop_details['apply'] ) ) {
			LABT_Winner::apply( $id ); // Skipped without an A/B winner.
		}
		LABT_Redirector::delete_assignment_cookie( $campaign['cookie_key'] );
		return $changed ? LABT_Campaigns::create( $setup ) : $id;
	}

	/**
	 * Save / Start when no test is running (none yet, a draft, or a test
	 * from History).
	 *
	 * @param array|null $campaign The current test, if any.
	 * @param array      $setup    Setup on screen.
	 * @param array      $options  Sanitized settings.
	 * @param string     $toggle   'start' or ''.
	 * @return int The test Test Setup shows afterwards.
	 */
	private static function change_idle_test( $campaign, array $setup, array $options, $toggle ) {
		$is_history = $campaign && in_array( $campaign['status'], array( LABT_Campaigns::STATUS_STOPPED, LABT_Campaigns::STATUS_ARCHIVED ), true );
		$starting   = ( 'start' === $toggle && ! empty( $options['campaign_active'] ) );

		if ( ! $campaign || ( $is_history && ( $starting || LABT_Campaigns::setup_changed( $campaign, $setup ) ) ) ) {
			// Past tests are never reused: a new run gets a new record.
			$id = LABT_Campaigns::create( $setup );
		} elseif ( $is_history ) {
			$id = (int) $campaign['id'];
			LABT_Campaigns::update( $id, array( 'name' => $setup['name'] ) );
		} else {
			$id = (int) $campaign['id'];
			LABT_Campaigns::update( $id, $setup ); // Draft.
		}

		if ( $starting ) {
			LABT_Campaigns::start( $id );
		}
		return $id;
	}

	/**
	 * Mirrors test $id into the option the redirector reads, and saves it.
	 *
	 * @param array $options Sanitized settings.
	 * @param int   $id      The test Test Setup shows.
	 * @return array The saved settings.
	 */
	private static function save_as_current( array $options, $id ) {
		$campaign = LABT_Campaigns::get( $id );
		if ( $campaign ) {
			$options['campaign_id']     = $campaign['id'];
			$options['cookie_key']      = $campaign['cookie_key'];
			$options['campaign_name']   = $campaign['name'];
			$options['campaign_active'] = ( LABT_Campaigns::STATUS_RUNNING === $campaign['status'] ) ? 1 : 0;
		}
		update_option( LABT_Settings::OPTION_NAME, $options );
		return $options;
	}

	// -------------------------------------------------------------------------
	// Reset my cookies
	// -------------------------------------------------------------------------

	/**
	 * Deletes the plugin's cookies (assignment, country, conversion) from
	 * the admin's own browser, so they can try the test as a new visitor.
	 */
	public static function handle_reset_my_cookies() {
		labt_verify_request( LABT_Settings::NONCE_ACTION );

		LABT_Redirector::delete_all_cookies_for_campaign( LABT_Redirector::cookie_key() );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => LABT_Settings::PAGE_SLUG,
					'lab_notice' => 'cookies_reset',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Keeps the queued add_settings_error() messages across the redirect.
	 *
	 * WordPress keeps them in a global that resets between requests. The
	 * Settings API saves them itself only for forms posted to options.php;
	 * this form posts to admin-post.php.
	 */
	private static function persist_admin_notices() {
		$errors = get_settings_errors();
		if ( ! $errors ) {
			return;
		}
		// sanitize_options() runs twice per save: once directly and once via
		// the sanitize_option_{name} filter inside update_option(). Keep one
		// of each notice.
		$unique = array();
		foreach ( $errors as $error ) {
			$unique[ $error['setting'] . '|' . $error['code'] ] = $error;
		}
		// settings_errors() reads this transient; 30 seconds covers the redirect.
		set_transient( 'settings_errors', array_values( $unique ), 30 );
	}

	/**
	 * The Test Setup URL to return to after a post.
	 *
	 * Always adds settings-updated=true: WordPress only reads the saved
	 * notices when that query arg is present (see get_settings_errors()).
	 *
	 * @param array $args Query args to add.
	 * @return string
	 */
	private static function redirect_url( array $args ) {
		$args['settings-updated'] = 'true';
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
