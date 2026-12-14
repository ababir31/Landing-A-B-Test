<?php
/**
 * "Apply winner": after a test, send every visitor of the Original page to
 * the winning variant.
 *
 * -----------------------------------------------------------------------------
 *  How it works
 * -----------------------------------------------------------------------------
 *  Stored in its own option (landing_ab_test_winner), NOT in the settings
 *  option, so saving Settings can never change or lose it:
 *
 *      campaign_id       the finished test it came from
 *      variant           'a' or 'b'
 *      original_page_id  page visitors arrive on (0 = Home Page)
 *      target_page_id    page they are sent to
 *      since             UTC time it was switched on
 *
 *  The redirector uses it only while NO test is running: a 302 to the
 *  target, no cookies, nothing recorded. Starting any test switches it off
 *  (LABT_Campaigns::start()), so a running test always has the Original to
 *  itself.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends Original visitors to a finished test's winner. See the file header for details.
 */
class LABT_Winner {

	/** Option name. */
	const OPTION = 'landing_ab_test_winner';

	/**
	 * The active winner redirect, or null.
	 *
	 * @return array|null
	 */
	public static function get() {
		$w = get_option( self::OPTION, null );
		if ( ! is_array( $w ) || empty( $w['target_page_id'] ) || ! isset( $w['original_page_id'] ) ) {
			return null;
		}
		return array(
			'campaign_id'      => (int) $w['campaign_id'],
			'variant'          => ( 'b' === $w['variant'] ) ? 'b' : 'a',
			'original_page_id' => (int) $w['original_page_id'],
			'target_page_id'   => (int) $w['target_page_id'],
			'since'            => isset( $w['since'] ) ? (string) $w['since'] : '',
		);
	}

	/**
	 * Is the winner of this test currently being applied?
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return bool
	 */
	public static function is_applied( $campaign_id ) {
		$w = self::get();
		return $w && (int) $campaign_id === $w['campaign_id'];
	}

	/**
	 * Why a test's winner can't be applied right now, or '' if it can.
	 *
	 * @param array|null $campaign Campaign record.
	 * @return string Reason key: not_found | running | no_winner | another_running | page_unavailable | ''
	 */
	public static function cannot_apply( $campaign ) {
		if ( ! $campaign ) {
			return 'not_found';
		}
		if ( LABT_Campaigns::STATUS_RUNNING === $campaign['status'] ) {
			return 'running';
		}
		if ( ! in_array( $campaign['winner'], array( 'a', 'b' ), true ) ) {
			return 'no_winner';
		}
		$current = LABT_Campaigns::current();
		if ( $current && LABT_Campaigns::STATUS_RUNNING === $current['status'] ) {
			return 'another_running';
		}
		$target = (int) $campaign[ 'variant_' . $campaign['winner'] . '_page_id' ];
		$post   = $target > 0 ? get_post( $target ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return 'page_unavailable';
		}
		return '';
	}

	/**
	 * Starts sending everyone to the test's winning page.
	 *
	 * @param int $campaign_id Finished test with winner 'a' or 'b'.
	 * @return string '' on success, otherwise a cannot_apply() reason.
	 */
	public static function apply( $campaign_id ) {
		$c      = LABT_Campaigns::get( $campaign_id );
		$reason = self::cannot_apply( $c );
		if ( '' !== $reason ) {
			return $reason;
		}
		update_option(
			self::OPTION,
			array(
				'campaign_id'      => (int) $c['id'],
				'variant'          => $c['winner'],
				'original_page_id' => (int) $c['original_page_id'],
				'target_page_id'   => (int) $c[ 'variant_' . $c['winner'] . '_page_id' ],
				'since'            => current_time( 'mysql', true ),
			)
		);
		return '';
	}

	/**
	 * Stops the winner redirect (the Original is shown again).
	 */
	public static function clear() {
		delete_option( self::OPTION );
	}

	/**
	 * Message for a cannot_apply() reason.
	 *
	 * @param string $reason Reason key.
	 * @return string
	 */
	public static function reason_text( $reason ) {
		switch ( $reason ) {
			case 'running':
				return __( 'Stop this test first.', 'landing-ab-test' );
			case 'no_winner':
				return __( 'Choose Variant A or Variant B as the winner first.', 'landing-ab-test' );
			case 'another_running':
				return __( 'Another test is running. Stop it first.', 'landing-ab-test' );
			case 'page_unavailable':
				return __( 'The winning page is no longer published.', 'landing-ab-test' );
			default:
				return __( 'That test no longer exists.', 'landing-ab-test' );
		}
	}
}
