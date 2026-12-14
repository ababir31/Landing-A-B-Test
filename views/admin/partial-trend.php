<?php
/**
 * Trend table: new visitors per day (or week) and each version's
 * conversion rate so far (Analytics + History). Plain table + CSS bars.
 *
 * Variables expected in scope:
 *
 *  @var array $lab_trend LABT_Analytics::get_trend(): unit 'day'|'week', rows.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $lab_trend['rows'] ) ) {
	return;
}
$is_week  = 'week' === $lab_trend['unit'];
$max_rate = 0.0;
foreach ( $lab_trend['rows'] as $row ) {
	$max_rate = max( $max_rate, (float) $row['a'][2], (float) $row['b'][2] );
}
$rate_cell = static function ( $value, $slug ) use ( $max_rate ) {
	if ( null === $value ) {
		return '<span class="lab-bar-cell__value">-</span>';
	}
	$width = $max_rate > 0 ? round( $value / $max_rate * 100, 1 ) : 0;
	return '<span class="lab-bar-track" aria-hidden="true"><span class="lab-bar lab-bar--' . esc_attr( $slug ) . '" style="width:' . esc_attr( $width ) . '%"></span></span>'
		. '<span class="lab-bar-cell__value">' . esc_html( number_format_i18n( $value, 1 ) . '%' ) . '</span>';
};
?>
<section class="lab-detail lab-trend" aria-labelledby="lab-trend-title" data-lab-trend="<?php echo esc_attr( $lab_trend['unit'] . ':' . count( $lab_trend['rows'] ) ); ?>">
	<h2 id="lab-trend-title"><?php echo esc_html( $is_week ? __( 'Week by week', 'landing-ab-test' ) : __( 'Day by day', 'landing-ab-test' ) ); ?></h2>
	<p class="description">
		<?php
		echo esc_html(
			$is_week
				? __( 'New visitors each week, how many of them converted, and each version\'s conversion rate so far. A lead that holds week after week is more trustworthy than one that appears suddenly.', 'landing-ab-test' )
				: __( 'New visitors each day, how many of them converted, and each version\'s conversion rate so far. A lead that holds day after day is more trustworthy than one that appears suddenly.', 'landing-ab-test' )
		);
		?>
	</p>
	<div class="lab-table-scroll">
		<table class="widefat striped lab-trend__table">
			<thead>
				<tr>
					<th scope="col"><?php echo esc_html( $is_week ? __( 'Week of', 'landing-ab-test' ) : __( 'Day', 'landing-ab-test' ) ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Visitors A', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Converted A', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Visitors B', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Converted B', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Rate so far A', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Rate so far B', 'landing-ab-test' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $lab_trend['rows'] as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( wp_date( $is_week ? 'M j, Y' : 'D, M j', $row['start'] ) ); ?></th>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['a'][0] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['a'][1] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['b'][0] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['b'][1] ) ); ?></td>
						<td class="lab-bar-cell"><?php echo $rate_cell( $row['a'][2], 'a' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $rate_cell. ?></td>
						<td class="lab-bar-cell"><?php echo $rate_cell( $row['b'][2], 'b' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $rate_cell. ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</section>
