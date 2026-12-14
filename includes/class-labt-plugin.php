<?php
/**
 * Main plugin orchestrator for Landing A/B Test.
 *
 * -----------------------------------------------------------------------------
 *  Purpose
 * -----------------------------------------------------------------------------
 *  Tiny wrapper whose only job is to wire each feature class to its hooks
 *  in one spot. If you ever need to disable a feature for debugging, you
 *  can comment out the corresponding line in boot() and the rest keeps
 *  working.
 *
 *  This class deliberately owns no feature logic — it only knows about
 *  classes that own their own hook registration.
 *
 * -----------------------------------------------------------------------------
 *  Load order
 * -----------------------------------------------------------------------------
 *  The main plugin file (landing-ab-test.php) requires every class file
 *  BEFORE calling LABT_Plugin::boot(), so by the time this runs all
 *  classes are known.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires every feature class to WordPress. See the file header for details.
 */
class LABT_Plugin {

	/**
	 * Entry point. Called once from landing-ab-test.php.
	 *
	 * Each feature class registers its own hooks: we prefer that over
	 * "the orchestrator registers every hook" because it keeps hook lists
	 * next to the handlers.
	 *
	 * Translations need no code: since WordPress 4.6, strings with the
	 * 'landing-ab-test' text domain load from translate.wordpress.org
	 * language packs automatically.
	 */
	public static function boot() {
		/*
		 * Schema-freshness safety net. Plugin updates don't fire the
		 * activation hook, so every request checks the schema version
		 * (one cached get_option()) and upgrades + migrates on the first
		 * request after an update — front end included, so running tests
		 * keep recording. See LABT_Activator::maybe_install().
		 */
		add_action( 'init', array( 'LABT_Activator', 'maybe_install' ), 5 );

		LABT_Settings::register_hooks();
		LABT_Setup_Form::register_hooks();
		LABT_Redirector::register_hooks();
		LABT_Analytics::register_hooks();
		LABT_History::register_hooks();
		LABT_Admin_Bar::register_hooks();
		LABT_SEO::register_hooks();
		LABT_GeoIP_Updater::register_hooks();

		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
	}

	/**
	 * Suggested privacy-policy text (Settings → Privacy → Policy Guide).
	 */
	public static function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Landing A/B Test sets the cookies below only on visitors who open a page that is being tested. Adapt this text to your site.', 'landing-ab-test' ) . '</p>';
		$text .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'landing-ab-test' ) . ' </strong>';
		$text .= esc_html__( 'We sometimes test different versions of a page. When you open such a page, a cookie remembers which version you were shown (30 days), together with a random identifier, so you keep seeing the same version and we can count how many visitors each version had and how many of them completed a purchase or sign-up. If the version depends on your country, your country is worked out from your IP address on our own server and kept in a cookie for 6 hours. A third cookie (1 hour) stops a conversion from being counted twice. We do not store your IP address; we store only a scrambled form of the random identifier, the version you saw, your country (for country-based tests) and the time. No information is shared with third parties.', 'landing-ab-test' ) . '</p>';
		wp_add_privacy_policy_content( 'Landing A/B Test', wp_kses_post( $text ) );
	}
}
