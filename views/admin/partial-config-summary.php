<?php
/**
 * "Current configuration" summary partial.
 *
 * -----------------------------------------------------------------------------
 *  What this renders
 * -----------------------------------------------------------------------------
 *  A read-only card beneath the save form that reflects what is CURRENTLY
 *  saved in the database. Useful as a sanity check: after saving, the admin
 *  can quickly confirm the plugin really has the values they expect.
 *
 * -----------------------------------------------------------------------------
 *  Variables expected in scope
 * -----------------------------------------------------------------------------
 *  @var array  $options         The full options array from get_option().
 *  @var string $original_label  Pre-formatted label for the Original page
 *                               (e.g. "Sale Page (http://site/sale/)").
 *                               Rendering a page label is annoying enough
 *                               that we build it in the Settings class and
 *                               pass it in already-escaped.
 *  @var string $variant_a_label Same as above for Variant A.
 *  @var string $variant_b_label Same as above for Variant B.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

// Render the configured countries as "Country Name (XX), …" using the helper
// from includes/countries.php. If nothing is configured we show an em dash
// so the row visually lines up with the others.
$countries_a_display = $options['variant_a_countries']
	? implode( ', ', labt_format_country_codes( $options['variant_a_countries'] ) )
	: '-';
$countries_b_display = $options['variant_b_countries']
	? implode( ', ', labt_format_country_codes( $options['variant_b_countries'] ) )
	: '-';

// Human-readable label for the trusted-proxy mode. Keep in sync with the
// <select> options in views/admin/settings-page.php. Falls back to the raw
// stored value if some future setting slips in without a label here.
$proxy_mode_labels = array(
	'direct'          => esc_html__( 'Directly', 'landing-ab-test' ),
	'cloudflare'      => esc_html__( 'Through Cloudflare', 'landing-ab-test' ),
	'x_real_ip'       => esc_html__( 'Through an Nginx proxy', 'landing-ab-test' ),
	'x_forwarded_for' => esc_html__( 'Through a load balancer', 'landing-ab-test' ),
);
$proxy_mode_key     = isset( $options['trusted_proxy_header'] ) ? $options['trusted_proxy_header'] : 'direct';
$proxy_mode_display = isset( $proxy_mode_labels[ $proxy_mode_key ] )
	? $proxy_mode_labels[ $proxy_mode_key ]
	: $proxy_mode_key;
?>
<h2><?php esc_html_e( 'Saved setup', 'landing-ab-test' ); ?></h2>
<ul>
	<li><strong><?php esc_html_e( 'Test:', 'landing-ab-test' ); ?></strong>
		<?php echo esc_html( $campaign ? $campaign['name'] : '-' ); ?>
	</li>
	<li><strong><?php esc_html_e( 'Original:', 'landing-ab-test' ); ?></strong>
		<?php
		// $original_label is intentionally pre-escaped by the Settings class
		// (it contains HTML like <a href>), so we echo it raw.
		echo wp_kses_post( $original_label );
		?>
	</li>
	<li><strong><?php esc_html_e( 'Variant A:', 'landing-ab-test' ); ?></strong>
		<?php echo wp_kses_post( $variant_a_label ); ?>
	</li>
	<li><strong><?php esc_html_e( 'Variant B:', 'landing-ab-test' ); ?></strong>
		<?php echo wp_kses_post( $variant_b_label ); ?>
	</li>
	<li><strong><?php esc_html_e( 'Split:', 'landing-ab-test' ); ?></strong>
		<?php echo esc_html( 'geo' === $options['redirection_method'] ? __( 'By country', 'landing-ab-test' ) : __( 'At random, 50/50', 'landing-ab-test' ) ); ?>
	</li>
	<?php if ( 'geo' === $options['redirection_method'] ) : ?>
		<li><strong><?php esc_html_e( 'Countries A:', 'landing-ab-test' ); ?></strong>
			<?php echo esc_html( $countries_a_display ); ?>
		</li>
		<li><strong><?php esc_html_e( 'Countries B:', 'landing-ab-test' ); ?></strong>
			<?php echo esc_html( $countries_b_display ); ?>
		</li>
		<li><strong><?php esc_html_e( 'Visitors arrive:', 'landing-ab-test' ); ?></strong>
			<?php echo esc_html( $proxy_mode_display ); ?>
		</li>
	<?php endif; ?>
	<li><strong><?php esc_html_e( 'Status:', 'landing-ab-test' ); ?></strong>
		<?php echo esc_html( $lab_badge ); ?>
	</li>
</ul>
