<?php
/**
 * Variant stat card partial for the Analytics page.
 *
 * -----------------------------------------------------------------------------
 *  What this renders
 * -----------------------------------------------------------------------------
 *  One of the two side-by-side stat cards on the Analytics admin page.
 *  Mirrors the visual language of the Settings-page variant cards (same
 *  accent colour, same badge), so an admin flipping between the two pages
 *  feels at home.
 *
 * -----------------------------------------------------------------------------
 *  Variables expected in scope
 * -----------------------------------------------------------------------------
 *
 *  @var string $letter      'A' or 'B'.
 *  @var string $slug        'a' or 'b'.
 *  @var array  $metrics     ['assignments' => int, 'conversions' => int, 'cr' => float]
 *  @var string $page_label  Pre-rendered HTML label for the variant page
 *                           (title + permalink), or '-' if unset.
 *  @var bool   $is_leader   Is this version ahead (verdict leading/winner)?
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="lab-stat-card lab-variant-<?php echo esc_attr( $slug ); ?><?php echo ! empty( $is_leader ) ? ' lab-stat-card--leader' : ''; ?>">

	<div class="lab-stat-card__header">
		<span class="lab-variant-badge" aria-hidden="true"><?php echo esc_html( $letter ); ?></span>
		<div class="lab-stat-card__title">
			<h3>
				<?php
				/* translators: %s: variant letter, A or B */
				printf( esc_html__( 'Variant %s', 'landing-ab-test' ), esc_html( $letter ) );
				?>
				<?php if ( ! empty( $is_leader ) ) : ?>
					<span class="lab-stat-card__leader"><?php esc_html_e( 'Ahead', 'landing-ab-test' ); ?></span>
				<?php endif; ?>
			</h3>
			<div class="lab-stat-card__page"><?php echo wp_kses_post( $page_label ); ?></div>
		</div>
	</div>

	<div class="lab-stat-card__metrics">
		<div class="lab-stat-metric">
			<div class="lab-stat-metric__label"><?php esc_html_e( 'Visitors', 'landing-ab-test' ); ?></div>
			<div class="lab-stat-metric__value"><?php echo esc_html( number_format_i18n( $metrics['assignments'] ) ); ?></div>
		</div>

		<div class="lab-stat-metric">
			<div class="lab-stat-metric__label"><?php esc_html_e( 'Conversions', 'landing-ab-test' ); ?></div>
			<div class="lab-stat-metric__value"><?php echo esc_html( number_format_i18n( $metrics['conversions'] ) ); ?></div>
		</div>

		<div class="lab-stat-metric lab-stat-metric--highlight">
			<div class="lab-stat-metric__label"><?php esc_html_e( 'Conversion rate', 'landing-ab-test' ); ?></div>
			<div class="lab-stat-metric__value">
				<?php
				// One decimal; "—" when nobody visited (0% would look like a result).
				echo esc_html( $metrics['assignments'] > 0 ? number_format_i18n( $metrics['cr'], 1 ) . '%' : '-' );
				?>
			</div>
		</div>
	</div>

</div>
