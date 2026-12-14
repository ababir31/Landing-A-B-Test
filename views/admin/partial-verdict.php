<?php
/**
 * Result panel: who is ahead, by how much, how confident (Analytics + History).
 *
 * Variables expected in scope:
 *
 *  @var array    $verdict      LABT_Results::verdict().
 *  @var array    $stats        ['a' => metrics, 'b' => metrics] (assignments, conversions, cr).
 *  @var bool     $is_running   Running test ("is ahead") or finished ("did better").
 *  @var int      $days         0 = whole test; 7 / 30 adds a "based on" line.
 *  @var array    $range_labels Labels for $days (only needed when $days > 0).
 *  @var string   $setup_url    Test Setup URL.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

if ( 'no_data' === $verdict['state'] ) {
	return;
}
// Heading level: h2 on Analytics; History nests the panel under "Results" (h3).
$lab_verdict_tag = ( isset( $lab_verdict_tag ) && 'h3' === $lab_verdict_tag ) ? 'h3' : 'h2';
$fmt_rate        = static function ( $metrics ) {
	return $metrics['assignments'] > 0 ? number_format_i18n( $metrics['cr'], 1 ) . '%' : '-';
};
?>
	<?php
	$lead_name  = 'b' === $verdict['leader'] ? __( 'Variant B', 'landing-ab-test' ) : __( 'Variant A', 'landing-ab-test' );
	$lead       = $verdict['leader'] ? $stats[ $verdict['leader'] ] : null;
	$other      = $verdict['leader'] ? $stats[ 'a' === $verdict['leader'] ? 'b' : 'a' ] : null;
	$other_name = 'a' === $verdict['leader'] ? __( 'Variant B', 'landing-ab-test' ) : __( 'Variant A', 'landing-ab-test' );
	$compare    = '';
	if ( $lead ) {
		$compare = sprintf(
			/* translators: 1: leading variant, 2: its rate, 3: other variant, 4: its rate */
			__( '%1$s converts at %2$s, %3$s at %4$s', 'landing-ab-test' ),
			$lead_name,
			$fmt_rate( $lead ),
			$other_name,
			$fmt_rate( $other )
		);
		if ( null !== $verdict['lift'] ) {
			/* translators: %s: relative difference, e.g. "+23%" */
			$compare .= ' ' . sprintf( __( '(%s better)', 'landing-ab-test' ), '+' . number_format_i18n( $verdict['lift'], 1 ) . '%' );
		}
		$compare .= '.';
	}
	$classes = array(
		'too_early' => 'lab-verdict--early',
		'tie'       => 'lab-verdict--tie',
		'leading'   => 'lab-verdict--leading',
		'winner'    => 'lab-verdict--winner',
	);
	?>
	<section class="lab-verdict <?php echo esc_attr( $classes[ $verdict['state'] ] ); ?>" aria-labelledby="lab-verdict-title" data-lab-verdict="<?php echo esc_attr( $verdict['state'] . ':' . $verdict['leader'] ); ?>">
		<<?php echo esc_html( $lab_verdict_tag ); ?> id="lab-verdict-title" class="lab-verdict__title">
			<?php
			switch ( $verdict['state'] ) {
				case 'too_early':
					esc_html_e( 'Too early to tell', 'landing-ab-test' );
					break;
				case 'tie':
					esc_html_e( 'No difference so far', 'landing-ab-test' );
					break;
				case 'leading':
					/* translators: %s: "Variant A" or "Variant B" */
					printf( esc_html( $is_running ? __( '%s is ahead, but not certain yet', 'landing-ab-test' ) : __( '%s did better, but not clearly', 'landing-ab-test' ) ), esc_html( $lead_name ) );
					break;
				case 'winner':
					/* translators: %s: "Variant A" or "Variant B" */
					printf( esc_html( $is_running ? __( '%s is winning', 'landing-ab-test' ) : __( '%s won', 'landing-ab-test' ) ), esc_html( $lead_name ) );
					break;
			}
			?>
		</<?php echo esc_html( $lab_verdict_tag ); ?>>

		<p class="lab-verdict__body">
			<?php
			if ( 'too_early' === $verdict['state'] ) {
				$needs = array();
				if ( $verdict['need_visitors'] > 0 ) {
					/* translators: %s: number of visitors */
					$needs[] = sprintf( _n( '%s more visitor for the smaller version', '%s more visitors for the smaller version', $verdict['need_visitors'], 'landing-ab-test' ), number_format_i18n( $verdict['need_visitors'] ) );
				}
				if ( $verdict['need_conversions'] > 0 ) {
					/* translators: %s: number of conversions */
					$needs[] = sprintf( _n( '%s more conversion', '%s more conversions', $verdict['need_conversions'], 'landing-ab-test' ), number_format_i18n( $verdict['need_conversions'] ) );
				}
				printf(
					/* translators: 1: visitors per version, 2: conversions in total */
					esc_html__( 'Small numbers swing a lot, so a result is only shown once each version has at least %1$s visitors and both together at least %2$s conversions.', 'landing-ab-test' ),
					esc_html( number_format_i18n( LABT_Results::MIN_VISITORS ) ),
					esc_html( number_format_i18n( LABT_Results::MIN_CONVERSIONS ) )
				);
				if ( $needs && $is_running ) {
					/* translators: %s: what is still needed, e.g. "40 more visitors for the smaller version and 6 more conversions" */
					echo ' ' . esc_html( sprintf( __( 'Still needed: %s.', 'landing-ab-test' ), implode( __( ' and ', 'landing-ab-test' ), $needs ) ) );
				}
				if ( $compare ) {
					/* translators: %s: comparison sentence */
					echo ' ' . esc_html( sprintf( __( 'Right now: %s This can easily change.', 'landing-ab-test' ), $compare ) );
				}
			} elseif ( 'tie' === $verdict['state'] ) {
				printf(
					/* translators: %s: conversion rate */
					esc_html__( 'Both versions convert at %s.', 'landing-ab-test' ),
					esc_html( $fmt_rate( $stats['a'] ) )
				);
			} else {
				echo esc_html( $compare ) . ' ';
				if ( 'winner' === $verdict['state'] ) {
					esc_html_e( 'A difference this large is very unlikely to be chance.', 'landing-ab-test' );
					if ( $is_running ) {
						echo ' ';
						printf(
							wp_kses(
								/* translators: 1: "Variant A" or "Variant B", 2: link to Test Setup */
								__( 'You can stop the test on <a href="%2$s">Test Setup</a> and send everyone to %1$s.', 'landing-ab-test' ),
								array( 'a' => array( 'href' => array() ) )
							),
							esc_html( $lead_name ),
							esc_url( $setup_url )
						);
					}
				} else {
					echo esc_html(
						$is_running
							/* translators: %s: required confidence, e.g. "95%" */
							? sprintf( __( 'The difference could still be chance. Keep the test running until confidence reaches %s.', 'landing-ab-test' ), LABT_Results::WIN_CONFIDENCE . '%' )
							: __( 'The difference could be chance.', 'landing-ab-test' )
					);
				}
			}
			?>
		</p>

		<?php if ( null !== $verdict['confidence'] ) : ?>
			<p class="lab-verdict__confidence">
				<?php
				printf(
					/* translators: %s: confidence, e.g. "94%" */
					esc_html__( 'Confidence: %s', 'landing-ab-test' ),
					'<strong>' . esc_html( LABT_Results::format_confidence( $verdict['confidence'] ) ) . '</strong>'
				);
				$lab_tip = sprintf(
					/* translators: %s: required confidence, e.g. "95%" */
					__( 'How sure you can be that the two versions really convert differently, and the gap is not luck. %s or more is the usual bar for calling a winner.', 'landing-ab-test' ),
					LABT_Results::WIN_CONFIDENCE . '%'
				);
				echo ' ' . LABT_Settings::help_tip( $lab_tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- help_tip() escapes.
				?>
			</p>
		<?php endif; ?>

		<?php if ( $days > 0 ) : ?>
			<p class="lab-verdict__range">
				<?php
				/* translators: %s: "Last 7 days" or "Last 30 days" */
				printf( esc_html__( 'Based on: %s. Judge the test on the whole test, not a short window.', 'landing-ab-test' ), esc_html( $range_labels[ $days ] ) );
				?>
			</p>
		<?php endif; ?>
	</section>
