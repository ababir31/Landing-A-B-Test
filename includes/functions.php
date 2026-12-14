<?php
/**
 * Small global helpers shared by the admin handlers.
 *
 * A plain function (not a class method) on purpose: the WordPress coding
 * standard can then recognise it as the nonce check (see phpcs.xml.dist),
 * so every handler that calls it first may read the posted form.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stops any admin request that isn't from an administrator with a valid
 * nonce for $nonce_action. Every form and download handler calls this first.
 *
 * @param string $nonce_action Nonce action of the form or link.
 */
function labt_verify_request( $nonce_action ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die(
			esc_html__( 'Insufficient permissions.', 'landing-ab-test' ),
			'',
			array( 'response' => 403 )
		);
	}
	check_admin_referer( $nonce_action ); // Dies on a missing or stale nonce.
}
