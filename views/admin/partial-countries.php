<?php
/**
 * Country table for country tests (Analytics + History): visitors per
 * country, where they were sent, conversions and rate. Plain table + CSS bars.
 *
 * Variables expected in scope:
 *
 *  @var array $lab_countries LABT_Analytics::get_countries().
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $lab_countries ) ) {
	return;
}
$all_visitors      = array_sum( array_column( $lab_countries, 'visitors' ) );
$lab_country_names = labt_get_country_list();
$dest_names        = array(
	'a' => __( 'Variant A', 'landing-ab-test' ),
	'b' => __( 'Variant B', 'landing-ab-test' ),
	'o' => __( 'Original', 'landing-ab-test' ),
);
$any_original      = false;
?>
<section class="lab-detail lab-countries" aria-labelledby="lab-countries-title" data-lab-countries="<?php echo esc_attr( count( $lab_countries ) ); ?>">
	<h2 id="lab-countries-title"><?php esc_html_e( 'By country', 'landing-ab-test' ); ?></h2>
	<div class="lab-table-scroll">
		<table class="widefat striped lab-countries__table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Country', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sent to', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Share of visitors', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Visitors', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Converted', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Rate', 'landing-ab-test' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $lab_countries as $row ) : ?>
					<?php
					$sent = array();
					foreach ( array( 'a', 'b', 'o' ) as $v ) {
						if ( ! empty( $row['sent'][ $v ] ) ) {
							$sent[] = 1 === count( $row['sent'] )
								? $dest_names[ $v ]
								/* translators: 1: destination, e.g. "Variant A", 2: number of visitors */
								: sprintf( __( '%1$s (%2$s)', 'landing-ab-test' ), $dest_names[ $v ], number_format_i18n( $row['sent'][ $v ] ) );
						}
					}
					$testable = ( isset( $row['sent']['a'] ) ? $row['sent']['a'] : 0 ) + ( isset( $row['sent']['b'] ) ? $row['sent']['b'] : 0 );
					if ( ! empty( $row['sent']['o'] ) ) {
						$any_original = true;
					}
					$share = $all_visitors ? $row['visitors'] / $all_visitors * 100 : 0;
					if ( '' === $row['code'] ) {
						$name = __( 'Not located', 'landing-ab-test' );
					} else {
						$name = isset( $lab_country_names[ $row['code'] ] ) ? $lab_country_names[ $row['code'] ] . ' (' . $row['code'] . ')' : $row['code'];
					}
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $name ); ?></th>
						<td><?php echo esc_html( implode( ', ', $sent ) ); ?></td>
						<td class="lab-bar-cell">
							<span class="lab-bar-track" aria-hidden="true"><span class="lab-bar lab-bar--share" style="width:<?php echo esc_attr( round( $share, 1 ) ); ?>%"></span></span>
							<span class="lab-bar-cell__value"><?php echo esc_html( number_format_i18n( $share, 1 ) . '%' ); ?></span>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['visitors'] ) ); ?></td>
						<td class="num"><?php echo esc_html( $testable ? number_format_i18n( $row['conversions'] ) : '-' ); ?></td>
						<td class="num"><?php echo esc_html( $testable ? number_format_i18n( $row['conversions'] / $testable * 100, 1 ) . '%' : '-' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php if ( $any_original ) : ?>
		<p class="description"><?php esc_html_e( 'Visitors who stayed on the Original are not part of the test, so their conversions and rate are left empty. Rates count only visitors sent to A or B.', 'landing-ab-test' ); ?></p>
	<?php endif; ?>
</section>
