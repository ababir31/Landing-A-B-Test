<?php
/**
 * Admin settings screen for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class owns
 * -----------------------------------------------------------------------------
 *  Everything wp-admin-side:
 *    - Registering the top-level menu
 *    - Registering the single option with the Settings API (for sanitization)
 *    - Handling the two admin-post form submissions (save + toggle)
 *    - Enqueuing the admin stylesheet with filemtime() cache-busting
 *    - Rendering the settings page via view templates
 *    - Providing public helpers (get_options, label_for_page) used by both
 *      the view templates and the frontend Redirector
 *
 * -----------------------------------------------------------------------------
 *  What this class does NOT own
 * -----------------------------------------------------------------------------
 *  - Frontend redirect logic              → LABT_Redirector
 *  - Country data                         → includes/countries.php
 *  - IP / country lookup                  → LABT_Geo
 *
 * -----------------------------------------------------------------------------
 *  Stability notes — DO NOT change these without a migration
 * -----------------------------------------------------------------------------
 *  OPTION_NAME, NONCE_ACTION, PAGE_SLUG, and the two admin-post action names
 *  ('landing_ab_test_save' / 'landing_ab_test_toggle') are part of the
 *  plugin's persisted state. Renaming them breaks existing installs on
 *  upgrade. If you ever need to change one, write an upgrade routine that
 *  copies the old key into the new one on activation.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

class LABT_Settings {

	// -------------------------------------------------------------------------
	//  Persistent identifiers — see note above about why these are frozen.
	// -------------------------------------------------------------------------

	/** Option group name — required by register_setting(). */
	const OPTION_GROUP = 'landing_ab_test_options_group';

	/** Key under which the full options array lives in wp_options. */
	const OPTION_NAME = 'landing_ab_test_options';

	/** Nonce action used for BOTH Save and Start/Stop forms. */
	const NONCE_ACTION = 'landing_ab_test_nonce_action';

	/** Admin menu slug. Also forms the body class "toplevel_page_<slug>". */
	const PAGE_SLUG = 'landing-ab-test-settings';

	/** Submenu slug for the Analytics page. */
	const PAGE_SLUG_ANALYTICS = 'landing-ab-test-analytics';

	/**
	 * Hook suffix returned by add_submenu_page() for the Analytics page.
	 *
	 * Captured at menu-registration time so enqueue_admin_assets() can
	 * compare against it without having to re-implement WP's internal
	 * "parent_slug_page_submenu_slug" naming convention.
	 *
	 * @var string|null
	 */
	private static $analytics_hook = null;

	/**
	 * Hook suffix of the History page (see $analytics_hook).
	 *
	 * @var string|null
	 */
	private static $history_hook = null;

	// -------------------------------------------------------------------------
	//  Hook registration
	// -------------------------------------------------------------------------

	/**
	 * Registers every WP hook this class owns.
	 *
	 * Called once from LABT_Plugin::boot(). Having all the hooks in one place
	 * makes it easy for a maintainer to answer "what does this plugin react to?".
	 */
	public static function register_hooks() {
		add_action( 'admin_menu',                        array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_init',                        array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts',             array( __CLASS__, 'enqueue_admin_assets' ) );

		// Both forms post to admin-post.php with these actions in the hidden
		// `action` field. WordPress fires admin_post_<action> for logged-in
		// users (admin_post_nopriv_<action> for anonymous, which we don't want).
		add_action( 'admin_post_landing_ab_test_save',             array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_landing_ab_test_toggle',           array( __CLASS__, 'handle_toggle_campaign' ) );
		add_action( 'admin_post_landing_ab_test_reset_my_cookies', array( __CLASS__, 'handle_reset_my_cookies' ) );
	}

	// -------------------------------------------------------------------------
	//  Menu & settings registration
	// -------------------------------------------------------------------------

	/**
	 * Adds the top-level "Landing A/B Test" menu plus two submenus:
	 *
	 *   Landing A/B Test
	 *     ├── Settings    (renames WP's auto-generated first submenu)
	 *     └── Analytics   (new in Phase 5)
	 *
	 * Position 25 places it just below "Comments" in the default sidebar
	 * ordering — high enough to be noticed, low enough not to crowd the
	 * core "write new post" area.
	 */
	public static function add_settings_page() {
		add_menu_page(
			esc_html__( 'Landing A/B Test', 'landing-ab-test' ),
			esc_html__( 'Landing A/B Test', 'landing-ab-test' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' ),
			'dashicons-randomize',
			25
		);

		// The first submenu under a top-level menu is auto-created with the
		// SAME label as the parent. Calling add_submenu_page() with the
		// parent's own slug simply renames it to "Test Setup".
		add_submenu_page(
			self::PAGE_SLUG,
			esc_html__( 'Test Setup', 'landing-ab-test' ),
			esc_html__( 'Test Setup', 'landing-ab-test' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' )
		);

		// Analytics submenu. Capturing the returned hook suffix is the
		// safest way to match the page later in admin_enqueue_scripts.
		self::$analytics_hook = add_submenu_page(
			self::PAGE_SLUG,
			esc_html__( 'Analytics', 'landing-ab-test' ),
			esc_html__( 'Analytics', 'landing-ab-test' ),
			'manage_options',
			self::PAGE_SLUG_ANALYTICS,
			array( 'LABT_Analytics', 'render_admin_page' )
		);

		// History submenu: every test, its frozen results, winner and notes.
		self::$history_hook = add_submenu_page(
			self::PAGE_SLUG,
			esc_html__( 'History', 'landing-ab-test' ),
			esc_html__( 'History', 'landing-ab-test' ),
			'manage_options',
			LABT_History::PAGE_SLUG,
			array( 'LABT_History', 'render_page' )
		);
	}

	/**
	 * Registers the plugin's option with the Settings API.
	 *
	 * We don't actually post to options.php (we use admin-post.php so we
	 * can do custom work after save), but register_setting() still gives
	 * us a canonical sanitize callback and default value that other code
	 * can introspect.
	 */
	public static function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'sanitize_callback' => array( __CLASS__, 'sanitize_options' ),
				'default'           => self::get_default_options(),
			)
		);
	}

	/**
	 * Enqueues the admin CSS + JS on our settings page only.
	 *
	 * Keyed on the auto-generated hook suffix "toplevel_page_<slug>" so
	 * neither asset leaks into any other wp-admin screen.
	 *
	 * Version strings use filemtime() so browsers auto-reload whenever we
	 * edit either file during development — no manual "1.0.0" → "1.0.1"
	 * bumps. Falls back to LABT_VERSION if the file is missing.
	 *
	 * JS is enqueued with `in_footer = true` AND the module has its own
	 * DOMContentLoaded guard, so it's safe even if the enqueue location
	 * ever changes.
	 *
	 * Translatable strings used by admin.js are shipped via
	 * wp_localize_script() under the `labtAdmin` global. If you ADD a
	 * new user-facing string to admin.js, add it to the array below too,
	 * then wrap the JS fallback in i18n() the same way as the others.
	 *
	 * @param string $hook Current admin page hook — WP passes this to us.
	 */
	public static function enqueue_admin_assets( $hook ) {
		$is_settings  = ( 'toplevel_page_' . self::PAGE_SLUG === $hook );
		$is_analytics = ( null !== self::$analytics_hook && $hook === self::$analytics_hook );
		$is_history   = ( null !== self::$history_hook && $hook === self::$history_hook );

		if ( ! $is_settings && ! $is_analytics && ! $is_history ) {
			return;
		}

		// --- CSS — loaded on BOTH pages so stat cards + variant cards share
		//     the same styles. ---
		$css_path = LABT_PLUGIN_DIR . 'assets/css/admin.css';
		$css_url  = LABT_PLUGIN_URL . 'assets/css/admin.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : LABT_VERSION;
		wp_enqueue_style( 'landing-ab-test-admin', $css_url, array(), $css_ver );

		// --- JS — Settings page ONLY. The Analytics page is read-only,
		//     has no country picker, no live chip, no duplicate warning. ---
		if ( ! $is_settings ) {
			return;
		}

		$js_path = LABT_PLUGIN_DIR . 'assets/js/admin.js';
		$js_url  = LABT_PLUGIN_URL . 'assets/js/admin.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : LABT_VERSION;
		wp_enqueue_script( 'landing-ab-test-admin', $js_url, array(), $js_ver, true );

		// Hand translatable strings to the JS. Everything under `i18n`
		// mirrors the keys admin.js reads defensively; missing keys fall
		// back to English literals in the script.
		wp_localize_script(
			'landing-ab-test-admin',
			'labtAdmin',
			array(
				'i18n' => array(
					'search'          => esc_html__( 'Search countries…', 'landing-ab-test' ),
					'noMatch'         => esc_html__( 'No countries match', 'landing-ab-test' ),
					'selectCountries' => esc_html__( 'Select countries…', 'landing-ab-test' ),
					'filterPages'     => esc_html__( 'Type to filter pages…', 'landing-ab-test' ),
					'remove'          => esc_html__( 'Remove', 'landing-ab-test' ),
					'view'            => esc_html__( 'View ↗', 'landing-ab-test' ),
				),
			)
		);
	}

	// -------------------------------------------------------------------------
	//  Form handlers
	// -------------------------------------------------------------------------

	/**
	 * Handles the Settings form: Save, "Start test" and "Stop test" all post
	 * here (the Start / Stop buttons add lab_toggle=start|stop).
	 *
	 * Flow:
	 *   1. Capability + nonce.
	 *   2. Build the raw input from $_POST. The campaign status is NOT a
	 *      form field — it only changes through Start / Stop.
	 *   3. apply_campaign_changes() validates, updates the campaign
	 *      records and saves the option.
	 *   4. Redirect back with notices.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'landing-ab-test' ),
				'',
				array( 'response' => 403 )
			);
		}

		// check_admin_referer() calls wp_die() on failure — no need to handle.
		check_admin_referer( self::NONCE_ACTION );

		$current = self::get_options();

		// Build the untrusted input array. Every superglobal access goes
		// through wp_unslash() first because WP magic-quotes everything.
		$input = array(
			'campaign_name'        => isset( $_POST['campaign_name'] )
				? sanitize_text_field( wp_unslash( $_POST['campaign_name'] ) )
				: $current['campaign_name'],

			'original_page_id'     => isset( $_POST['original_page_id'] )
				? (int) $_POST['original_page_id']
				: 0,

			'variant_a_page_id'    => isset( $_POST['variant_a_page_id'] )
				? (int) $_POST['variant_a_page_id']
				: 0,

			'variant_b_page_id'    => isset( $_POST['variant_b_page_id'] )
				? (int) $_POST['variant_b_page_id']
				: 0,

			'redirection_method'   => isset( $_POST['redirection_method'] )
				? sanitize_text_field( wp_unslash( $_POST['redirection_method'] ) )
				: 'random',

			'trusted_proxy_header' => isset( $_POST['trusted_proxy_header'] )
				? sanitize_key( wp_unslash( $_POST['trusted_proxy_header'] ) )
				: 'direct',

			// These come in as arrays of ISO codes. sanitize_options will
			// enforce "known codes only".
			'variant_a_countries'  => isset( $_POST['variant_a_countries'] )
				? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['variant_a_countries'] ) )
				: array(),

			'variant_b_countries'  => isset( $_POST['variant_b_countries'] )
				? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['variant_b_countries'] ) )
				: array(),

			// Not editable in the form — carried over from the saved state.
			'campaign_active'      => $current['campaign_active'],
			'campaign_id'          => $current['campaign_id'],
			'cookie_key'           => $current['cookie_key'],
		);

		$toggle = isset( $_POST['lab_toggle'] )
			? sanitize_key( wp_unslash( $_POST['lab_toggle'] ) )
			: '';
		if ( ! in_array( $toggle, array( 'start', 'stop' ), true ) ) {
			$toggle = '';
		}

		// When the setup of a RUNNING test changes, the admin picks between
		// starting a new test (default — keeps results comparable) and
		// continuing the current one.
		$change_mode = ( isset( $_POST['lab_change_mode'] ) && 'continue' === sanitize_key( wp_unslash( $_POST['lab_change_mode'] ) ) )
			? 'continue'
			: 'new';

		// Optional outcome entered in the "Stop test" dialog.
		$stop_details = array(
			'winner' => isset( $_POST['lab_winner'] ) ? sanitize_key( wp_unslash( $_POST['lab_winner'] ) ) : '',
			'notes'  => isset( $_POST['lab_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['lab_notes'] ) ) : '',
			'apply'  => ! empty( $_POST['lab_apply_winner'] ),
		);
		// Empty notes mean "leave unchanged" (notes may already exist from History).
		if ( '' === $stop_details['notes'] ) {
			$stop_details['notes'] = null;
		}

		$saved = self::apply_campaign_changes( $input, $toggle, $change_mode, $stop_details );

		// Country database: monthly DB-IP update on/off. The hidden
		// lab_geoip_form field tells "unticked" apart from "section absent".
		if ( ! empty( $_POST['lab_geoip_form'] ) ) {
			$auto = ! empty( $_POST['lab_geoip_auto'] );
			if ( $auto !== LABT_GeoIP_Updater::is_enabled() ) {
				LABT_GeoIP_Updater::set_enabled( $auto );
			}
		}
		if ( ! empty( $_POST['lab_geoip_update'] ) ) {
			$geo = LABT_GeoIP_Updater::update_now();
			add_settings_error( 'landing_ab_test', 'geoip_update', esc_html( $geo['message'] ), $geo['ok'] ? 'success' : 'error' );
		}

		// Keep any add_settings_error() messages across the redirect.
		self::persist_admin_notices();

		$args = array(
			'page'    => self::PAGE_SLUG,
			'updated' => '1',
		);
		// Only announce "started" if activation actually succeeded;
		// otherwise the "Cannot activate campaign" error explains why.
		if ( 'stop' === $toggle || ( 'start' === $toggle && ! empty( $saved['campaign_active'] ) ) ) {
			$args['toggled'] = $toggle;
		}

		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	/**
	 * Applies a Save / Start / Stop to the campaign records and saves the
	 * settings option. The single place where a test's lifecycle changes.
	 *
	 * Rules (see LABT_Campaigns for the lifecycle):
	 *   - Running test, setup unchanged (or only renamed) → updated in place.
	 *   - Running test, setup changed:
	 *       change_mode "new"      → the running test is stopped (results
	 *                                frozen) and a new test starts.
	 *       change_mode "continue" → the running test is updated in place.
	 *   - Stop → the running test is stopped. If the setup on screen was
	 *     also changed, that setup becomes a new draft.
	 *   - Stopped / archived tests are history: a changed setup or a Start
	 *     creates a NEW test; otherwise only the name can change.
	 *   - Draft → updated in place; Start makes it running.
	 *   - Validation refusing to start (e.g. pages not distinct) leaves the
	 *     test a draft and shows the reason.
	 *
	 * @param array  $input        Raw settings (see handle_save_settings()).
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

		$options  = self::sanitize_options( $input ); // may refuse activation
		$setup    = LABT_Campaigns::setup_from_options( $options );
		$campaign = LABT_Campaigns::get( $options['campaign_id'] );
		$status   = $campaign ? $campaign['status'] : '';
		$id       = $campaign ? (int) $campaign['id'] : 0;

		if ( LABT_Campaigns::STATUS_RUNNING === $status ) {
			$changed = LABT_Campaigns::setup_changed( $campaign, $setup );

			if ( 'stop' === $toggle ) {
				LABT_Campaigns::update( $id, array( 'name' => $setup['name'] ) );
				LABT_Campaigns::stop(
					$id,
					isset( $stop_details['winner'] ) ? $stop_details['winner'] : null,
					isset( $stop_details['notes'] ) ? $stop_details['notes'] : null
				);
				if ( ! empty( $stop_details['apply'] ) ) {
					LABT_Winner::apply( $id ); // silently skipped without an A/B winner.
				}
				if ( $changed ) {
					$id = LABT_Campaigns::create( $setup );
				}
				LABT_Redirector::delete_assignment_cookie( $campaign['cookie_key'] );
			} elseif ( $changed && 'new' === $change_mode ) {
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
			} else {
				LABT_Campaigns::update( $id, $setup );
				if ( empty( $options['campaign_active'] ) ) {
					// Saved setup is no longer valid (e.g. a page was
					// unpublished) — the test can't keep running.
					LABT_Campaigns::stop( $id );
				}
			}
		} else {
			$is_history = in_array( $status, array( LABT_Campaigns::STATUS_STOPPED, LABT_Campaigns::STATUS_ARCHIVED ), true );
			$starting   = ( 'start' === $toggle && ! empty( $options['campaign_active'] ) );

			if ( ! $campaign || ( $is_history && ( $starting || LABT_Campaigns::setup_changed( $campaign, $setup ) ) ) ) {
				$id = LABT_Campaigns::create( $setup );
			} elseif ( $is_history ) {
				LABT_Campaigns::update( $id, array( 'name' => $setup['name'] ) );
			} else {
				LABT_Campaigns::update( $id, $setup ); // draft
			}

			if ( $starting ) {
				LABT_Campaigns::start( $id );
			}
		}

		// Mirror the current campaign into the option the redirector reads.
		$campaign = LABT_Campaigns::get( $id );
		if ( $campaign ) {
			$options['campaign_id']     = $campaign['id'];
			$options['cookie_key']      = $campaign['cookie_key'];
			$options['campaign_name']   = $campaign['name'];
			$options['campaign_active'] = ( LABT_Campaigns::STATUS_RUNNING === $campaign['status'] ) ? 1 : 0;
		}
		update_option( self::OPTION_NAME, $options );
		return $options;
	}

	/**
	 * A small "?" that shows extra detail on hover or keyboard focus.
	 *
	 * The text is also the element's accessible name, so screen readers
	 * announce it.
	 *
	 * @param string $text Help text (plain).
	 * @return string Escaped HTML.
	 */
	public static function help_tip( $text ) {
		return sprintf(
			'<span class="lab-help" tabindex="0" role="img" aria-label="%1$s" data-tip="%1$s">?</span>',
			esc_attr( $text )
		);
	}

	/**
	 * Published content that contains the conversion shortcode.
	 *
	 * Only post content is searched; a shortcode placed in a widget or a
	 * theme template can't be seen from here, which the screen says.
	 *
	 * @param int $limit Max results.
	 * @return array[] [ ['id' => int, 'title' => string, 'type' => string], ... ]
	 */
	public static function conversion_pages( $limit = 5 ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type FROM {$wpdb->posts}
				 WHERE post_status = 'publish' AND post_content LIKE %s
				 ORDER BY post_title LIMIT %d",
				'%' . $wpdb->esc_like( '[' . LABT_Analytics::SHORTCODE ) . '%',
				(int) $limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row['ID'],
				'title' => '' !== (string) $row['post_title'] ? (string) $row['post_title'] : __( '(no title)', 'landing-ab-test' ),
				'type'  => (string) $row['post_type'],
			);
		}
		return $out;
	}

	/**
	 * Public URL of the Original page ('' if the page is gone).
	 *
	 * @param array $options Plugin settings.
	 * @return string
	 */
	public static function original_url( array $options ) {
		$original_id = (int) $options['original_page_id'];
		if ( 0 === $original_id ) {
			return home_url( '/' );
		}
		$url = get_permalink( $original_id );
		return $url ? $url : '';
	}

	/**
	 * Makes a campaign the current one on the Settings screen: copies its
	 * setup into the settings option and points the option at it.
	 *
	 * Used by History → Duplicate (the copy is a draft to review and start).
	 * Callers must make sure no other test is running — the redirector
	 * follows whatever campaign the option points at.
	 *
	 * @param int $id Campaign ID.
	 */
	public static function use_campaign( $id ) {
		$c = LABT_Campaigns::get( $id );
		if ( ! $c ) {
			return;
		}
		$options = self::get_options();
		$options = array_merge(
			$options,
			array(
				'campaign_id'         => $c['id'],
				'cookie_key'          => $c['cookie_key'],
				'campaign_name'       => $c['name'],
				'campaign_active'     => ( LABT_Campaigns::STATUS_RUNNING === $c['status'] ) ? 1 : 0,
				'original_page_id'    => $c['original_page_id'],
				'variant_a_page_id'   => $c['variant_a_page_id'],
				'variant_b_page_id'   => $c['variant_b_page_id'],
				'redirection_method'  => $c['method'],
				'variant_a_countries' => $c['countries_a'],
				'variant_b_countries' => $c['countries_b'],
			)
		);
		update_option( self::OPTION_NAME, $options );
	}

	/**
	 * Builds the settings-page URL used after every form post.
	 *
	 * Always adds `settings-updated=true`: WordPress core only reads the
	 * persisted `settings_errors` transient when that query arg is present
	 * (see get_settings_errors()). Without it every validation warning —
	 * "Cannot activate campaign", "page was reset", country overlap — was
	 * silently dropped and the admin only ever saw "Settings saved."
	 *
	 * @param array $args Query args to add.
	 * @return string
	 */
	private static function redirect_url( array $args ) {
		$args['settings-updated'] = 'true';
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Legacy Start/Stop handler (admin-post action landing_ab_test_toggle).
	 *
	 * The screen no longer uses it — Start / Stop submit the main form — but
	 * old bookmarked forms may still post here. Applies the toggle to the
	 * saved settings without changing anything else.
	 */
	public static function handle_toggle_campaign() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'landing-ab-test' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::NONCE_ACTION );

		$toggle = isset( $_POST['toggle'] )
			? sanitize_key( wp_unslash( $_POST['toggle'] ) )
			: '';

		if ( ! in_array( $toggle, array( 'start', 'stop' ), true ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$saved = self::apply_campaign_changes( self::get_options(), $toggle, 'continue' );
		self::persist_admin_notices();

		$args = array( 'page' => self::PAGE_SLUG );
		if ( 'stop' === $toggle || ! empty( $saved['campaign_active'] ) ) {
			$args['toggled'] = $toggle;
		}

		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	// -------------------------------------------------------------------------
	//  Sanitization & defaults
	// -------------------------------------------------------------------------

	/**
	 * Returns the default values for every option field.
	 *
	 * Extracted into a method so defaults are defined in exactly one place —
	 * used by both register_setting() and wp_parse_args() in get_options().
	 *
	 * When you add a NEW option key, add it here with a safe default so
	 * existing installs (which don't have the key in wp_options yet) still
	 * read a predictable value.
	 *
	 * @return array
	 */
	public static function get_default_options() {
		return array(
			// Mirror of the current campaign (see LABT_Campaigns).
			'campaign_id'          => 0,
			'cookie_key'           => '',
			'campaign_name'        => '',

			'original_page_id'     => 0,
			'variant_a_page_id'    => 0,
			'variant_b_page_id'    => 0,
			'campaign_active'      => 0,
			'redirection_method'   => 'random',
			'variant_a_countries'  => array(),
			'variant_b_countries'  => array(),

			/*
			 * Which proxy header, if any, to trust for the client IP.
			 *
			 *   'direct'           — no proxy; read REMOTE_ADDR only.
			 *   'cloudflare'       — trust HTTP_CF_CONNECTING_IP
			 *   'x_real_ip'        — trust HTTP_X_REAL_IP (common nginx setup)
			 *   'x_forwarded_for'  — trust HTTP_X_FORWARDED_FOR (left-most)
			 *
			 * Default is 'direct' because that's the only mode an attacker
			 * cannot spoof. Admins behind a real proxy MUST select the
			 * matching option for geo targeting to resolve correctly —
			 * see Phase 4 of the refactor plan.
			 */
			'trusted_proxy_header' => 'direct',
		);
	}

	/**
	 * Returns the list of allowed values for 'trusted_proxy_header'.
	 *
	 * Used by sanitize_options() and by the admin view. Keeping the list in
	 * one place means adding a new proxy type only touches one spot.
	 *
	 * @return string[]
	 */
	public static function get_allowed_proxy_modes() {
		return array( 'direct', 'cloudflare', 'x_real_ip', 'x_forwarded_for' );
	}

	/**
	 * Validates and normalizes a raw options array.
	 *
	 * This is both the settings-API sanitize_callback AND the function our
	 * admin-post handlers call explicitly. The duplicate role is intentional
	 * so a maintainer looking at either entry point sees the same
	 * validation logic applied.
	 *
	 * Validation rules (in order of application):
	 *   - All page IDs are cast to ints.
	 *   - original_page_id == -1 (the UI "unset" sentinel) becomes 0.
	 *   - redirection_method must be 'random' or 'geo'; anything else → 'random'.
	 *   - trusted_proxy_header must be one of the allowed values; else 'direct'.
	 *   - ALL THREE page IDs must be a published `page` post if > 0,
	 *     otherwise they're reset to 0 AND a `warning` admin notice is
	 *     queued telling the admin what we reset.
	 *   - If campaign_active is 1 but the three IDs aren't valid & distinct,
	 *     campaign_active flips to 0 AND an `error` admin notice is queued
	 *     telling the admin why the campaign didn't start.
	 *   - Country arrays are filtered against the known picker list, and
	 *     overlap between A and B emits a `warning` admin notice (no
	 *     mutation — runtime just resolves A first).
	 *
	 * The admin notices are queued via add_settings_error() under the
	 * group slug "landing_ab_test". The admin-post handlers persist them
	 * via a transient so they survive the wp_safe_redirect back to the
	 * settings page.
	 *
	 * @param array $input Raw input array (may have extra/missing keys).
	 * @return array Clean, trusted options array.
	 */
	public static function sanitize_options( $input ) {
		$output = array(
			'campaign_id'          => isset( $input['campaign_id'] ) ? max( 0, (int) $input['campaign_id'] ) : 0,
			'cookie_key'           => ( isset( $input['cookie_key'] ) && preg_match( '/^c?[0-9]{1,19}$/', (string) $input['cookie_key'] ) ) ? (string) $input['cookie_key'] : '',
			'campaign_name'        => isset( $input['campaign_name'] ) ? self::clip( sanitize_text_field( (string) $input['campaign_name'] ), 100 ) : '',
			'original_page_id'     => isset( $input['original_page_id'] ) ? (int) $input['original_page_id'] : 0,
			'variant_a_page_id'    => isset( $input['variant_a_page_id'] ) ? (int) $input['variant_a_page_id'] : 0,
			'variant_b_page_id'    => isset( $input['variant_b_page_id'] ) ? (int) $input['variant_b_page_id'] : 0,
			'campaign_active'      => isset( $input['campaign_active'] ) ? (int) $input['campaign_active'] : 0,
			'redirection_method'   => isset( $input['redirection_method'] ) ? sanitize_text_field( $input['redirection_method'] ) : 'random',
			'trusted_proxy_header' => isset( $input['trusted_proxy_header'] ) ? sanitize_key( $input['trusted_proxy_header'] ) : 'direct',
			'variant_a_countries'  => ( isset( $input['variant_a_countries'] ) && is_array( $input['variant_a_countries'] ) )
				? array_map( 'sanitize_text_field', $input['variant_a_countries'] )
				: array(),
			'variant_b_countries'  => ( isset( $input['variant_b_countries'] ) && is_array( $input['variant_b_countries'] ) )
				? array_map( 'sanitize_text_field', $input['variant_b_countries'] )
				: array(),
		);

		// Collapse the "unset" sentinel (-1 in the UI) back to 0 "home page".
		if ( -1 === $output['original_page_id'] ) {
			$output['original_page_id'] = 0;
		}

		// Clamp to the two allowed strategies — defensive, in case someone
		// posts a hand-crafted value.
		if ( ! in_array( $output['redirection_method'], array( 'random', 'geo' ), true ) ) {
			$output['redirection_method'] = 'random';
		}

		// Clamp trusted-proxy mode to the known list.
		if ( ! in_array( $output['trusted_proxy_header'], self::get_allowed_proxy_modes(), true ) ) {
			$output['trusted_proxy_header'] = 'direct';
		}

		// --- Published-page validation --------------------------------------
		//
		// All three selections (Original, A, B) must point at a published
		// page when > 0. (Original can also be 0 = "Home Page", which is
		// always valid and skipped here.) If a saved ID is now invalid —
		// e.g. the page was unpublished or deleted between saves — we reset
		// it to 0 AND queue a warning so the admin knows.
		//
		// NOTE: the sentinel 0 has a different *meaning* per field:
		//   - Original: "Home Page" (valid pick)
		//   - Variant A/B: "nothing selected" (not a valid runtime target)
		// Downstream code in LABT_Redirector handles both meanings.
		// --------------------------------------------------------------------
		$page_fields = array(
			'original_page_id'  => esc_html__( 'Original page', 'landing-ab-test' ),
			'variant_a_page_id' => esc_html__( 'Variant A', 'landing-ab-test' ),
			'variant_b_page_id' => esc_html__( 'Variant B', 'landing-ab-test' ),
		);
		$resets = array();
		foreach ( $page_fields as $key => $label ) {
			if ( $output[ $key ] > 0 ) {
				$post = get_post( $output[ $key ] );
				if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status ) {
					$output[ $key ] = 0;
					$resets[]       = $label;
				}
			}
		}
		if ( $resets ) {
			add_settings_error(
				'landing_ab_test',
				'page_reset',
				sprintf(
					/* translators: %s: comma-separated list of field names */
					esc_html__( 'The following selections were no longer published and have been reset: %s.', 'landing-ab-test' ),
					esc_html( implode( ', ', $resets ) )
				),
				'warning'
			);
		}

		// --- Campaign activation check --------------------------------------
		//
		// To activate, all three IDs must be valid (>= 0 for Original,
		// > 0 for variants) AND distinct. If not, we refuse the activation
		// and tell the admin why instead of silently flipping the flag.
		// --------------------------------------------------------------------
		if ( $output['campaign_active'] ) {
			$ids      = array( $output['original_page_id'], $output['variant_a_page_id'], $output['variant_b_page_id'] );
			$valid    = ( $ids[0] >= 0 && $ids[1] > 0 && $ids[2] > 0 );
			$distinct = ( count( array_unique( $ids ) ) === 3 );
			if ( ! $valid || ! $distinct ) {
				$output['campaign_active'] = 0;
				add_settings_error(
					'landing_ab_test',
					'campaign_activation_failed',
					esc_html__(
						'The test can\'t start yet: choose three different, published pages for the Original, Variant A and Variant B.',
						'landing-ab-test'
					),
					'error'
				);
			}
		}

		// Discard any country code that isn't in our picker list. Using
		// array_intersect against the keys of the known list means a
		// forged payload can't sneak arbitrary strings into the option.
		$iso = array_keys( labt_get_country_list() );
		$output['variant_a_countries'] = array_values( array_intersect( $output['variant_a_countries'], $iso ) );
		$output['variant_b_countries'] = array_values( array_intersect( $output['variant_b_countries'], $iso ) );

		// --- Country overlap warning ----------------------------------------
		//
		// Not a hard error — the runtime resolves A first (see
		// LABT_Redirector::choose_variant_by_geo), so overlapping countries
		// are deterministic. But it's almost always a mistake, so we flag
		// it and leave the admin to decide.
		// --------------------------------------------------------------------
		$overlap = array_values( array_intersect( $output['variant_a_countries'], $output['variant_b_countries'] ) );
		if ( $overlap ) {
			add_settings_error(
				'landing_ab_test',
				'country_overlap',
				sprintf(
					/* translators: %s: comma-separated list of ISO 3166-1 alpha-2 codes */
					esc_html__(
						'These countries are chosen for both Variant A and Variant B: %s. Visitors from them will see Variant A.',
						'landing-ab-test'
					),
					esc_html( implode( ', ', $overlap ) )
				),
				'warning'
			);
		}

		return $output;
	}

	/**
	 * Cuts a string to $max characters (multibyte-safe when available).
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum length.
	 * @return string
	 */
	private static function clip( $text, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * "Reset my cookies" admin tool (Phase 6).
	 *
	 * Deletes the three plugin cookies (assignment / geo / conversion)
	 * from the calling admin's browser so they can re-test a campaign
	 * from a clean slate.
	 *
	 * Capability-guarded: only users who can manage_options get the button
	 * in the UI, and this handler re-checks the capability as a belt-and-
	 * braces defence against anyone crafting a direct POST.
	 */
	public static function handle_reset_my_cookies() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'landing-ab-test' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( self::NONCE_ACTION );

		LABT_Redirector::delete_all_cookies_for_campaign( LABT_Redirector::cookie_key() );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE_SLUG,
					'lab_notice' => 'cookies_reset',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Persists any queued settings errors through a redirect.
	 *
	 * add_settings_error() stores messages in a global ($wp_settings_errors)
	 * that resets between requests. The Settings API normally transients
	 * this automatically when a form posts to options.php — but we post to
	 * admin-post.php, so we have to do it ourselves.
	 *
	 * Call this right before wp_safe_redirect() in save/toggle handlers.
	 */
	private static function persist_admin_notices() {
		$errors = get_settings_errors();
		if ( $errors ) {
			// sanitize_options() runs twice per save: once explicitly and
			// once more via the sanitize_option_{name} filter inside
			// update_option(). De-duplicate so each notice shows once.
			$unique = array();
			foreach ( $errors as $error ) {
				$unique[ $error['setting'] . '|' . $error['code'] ] = $error;
			}
			$errors = array_values( $unique );
			// The 'settings_errors' transient key is what settings_errors()
			// reads from when $sanitize is true. 30-second TTL is enough
			// for the browser to round-trip the redirect.
			set_transient( 'settings_errors', $errors, 30 );
		}
	}

	// -------------------------------------------------------------------------
	//  Public accessors
	// -------------------------------------------------------------------------

	/**
	 * Returns the full plugin options array, with defaults filled in.
	 *
	 * Called from render_settings_page() and from LABT_Redirector on every
	 * frontend request. Should stay cheap — WP already caches get_option().
	 *
	 * @return array
	 */
	public static function get_options() {
		$defaults = self::get_default_options();
		$opt      = get_option( self::OPTION_NAME, $defaults );
		return wp_parse_args( $opt, $defaults );
	}

	/**
	 * Builds a human-readable HTML label for a page ID.
	 *
	 * Used by the "Current configuration" summary. Returns a short HTML
	 * string that includes the page title and a clickable permalink.
	 * Already escaped where it needs to be; the view template passes the
	 * result through wp_kses_post().
	 *
	 * Special cases:
	 *   - id < 0  → "—" (nothing configured)
	 *   - id == 0 → "Home Page (home_url)" for the Original page, but "—"
	 *               for variants, where 0 means "not selected yet"
	 *   - other   → "Title (permalink)"
	 *
	 * @param int  $id           Page ID, or 0 for home, or negative for unset.
	 * @param bool $zero_is_home True for the Original page (0 = home page);
	 *                           false for variants (0 = nothing selected).
	 * @return string HTML snippet.
	 */
	public static function label_for_page( $id, $zero_is_home = true ) {
		$id = (int) $id;
		if ( $id < 0 || ( 0 === $id && ! $zero_is_home ) ) {
			return '-';
		}
		if ( 0 === $id ) {
			return esc_html__( 'Home Page', 'landing-ab-test' ) . ' (' . esc_url( home_url( '/' ) ) . ')';
		}

		$url   = get_permalink( $id );
		$title = get_the_title( $id );
		if ( ! $url || '' === $title ) {
			return '-';
		}
		return esc_html( $title ) . ' (' . esc_url( $url ) . ')';
	}

	/**
	 * A page's title as a link that opens it in a new tab (Analytics and
	 * History cards): shorter than label_for_page(), which spells out the URL.
	 *
	 * @param int  $id           Page ID.
	 * @param bool $zero_is_home Treat 0 as the Home Page (Original only).
	 * @return string HTML, or '-' when there is no such page.
	 */
	public static function page_link( $id, $zero_is_home = false ) {
		$id = (int) $id;
		if ( $id < 0 || ( 0 === $id && ! $zero_is_home ) ) {
			return '-';
		}
		$url   = 0 === $id ? home_url( '/' ) : get_permalink( $id );
		$title = 0 === $id ? __( 'Home Page', 'landing-ab-test' ) : get_the_title( $id );
		if ( ! $url || '' === $title ) {
			return '-';
		}
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $title )
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'landing-ab-test' ) . '</span></a>';
	}

	// -------------------------------------------------------------------------
	//  Page render
	// -------------------------------------------------------------------------

	/**
	 * Renders the admin settings page by loading the view template.
	 *
	 * All variable assembly happens here — the view itself is dumb and
	 * only references pre-computed values. Keeps the template easy to
	 * reason about (no queries, no logic).
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// --- Collect data for the view ---
		$options      = self::get_options();
		$campaign     = LABT_Campaigns::get( $options['campaign_id'] );
		// Live numbers for the "Stop test" dialog.
		$live_stats   = ( $campaign && LABT_Campaigns::STATUS_RUNNING === $campaign['status'] )
			? LABT_Analytics::get_stats( (int) $campaign['id'], 0 )
			: null;
		$pages        = self::get_published_pages();
		$country_list = labt_get_country_list();

		// Pre-compute the permalinks for the preview chips. The view only
		// needs a string per variant, and this keeps get_permalink() calls
		// out of the template.
		$variant_a_url = ( $options['variant_a_page_id'] > 0 ) ? get_permalink( $options['variant_a_page_id'] ) : '';
		$variant_b_url = ( $options['variant_b_page_id'] > 0 ) ? get_permalink( $options['variant_b_page_id'] ) : '';

		// Pre-render the page labels for the "Current configuration" card.
		$original_label  = self::label_for_page( $options['original_page_id'] );
		$variant_a_label = self::label_for_page( $options['variant_a_page_id'], false );
		$variant_b_label = self::label_for_page( $options['variant_b_page_id'], false );

		// Pre-compute the URL of the Original landing page. The Admin
		// Tools preview link builder uses this as the base URL and appends
		// ?lab_preview_country=XX or ?lab_preview_variant=a|b to it.
		// When no Original is configured yet this stays empty and the
		// view hides the preview block.
		$original_url = self::original_url( $options );

		// Step 3: where the conversion shortcode was found.
		$conversion_pages = self::conversion_pages();

		// --- Load the view ---
		require LABT_PLUGIN_DIR . 'views/admin/settings-page.php';
	}

	// -------------------------------------------------------------------------
	//  Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns every published `page` post, sorted alphabetically by title.
	 *
	 * Used to populate the Original / Variant A / Variant B dropdowns in
	 * the admin UI. Alphabetical order makes the dropdown predictable for
	 * sites with many pages.
	 *
	 * Runs once per Settings view. Meta and term caches are skipped (the
	 * dropdowns only need titles and permalinks). On sites with many
	 * pages admin.js adds a filter box above each dropdown.
	 *
	 * @return WP_Post[]
	 */
	private static function get_published_pages() {
		$query = new WP_Query(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'          => true, // skip SQL_CALC_FOUND_ROWS for speed
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return $query->posts;
	}
}
