<?php
/**
 * Country picker for one variant (Settings, step 2, "By country" only).
 *
 * Variables in scope:
 *   @var string $letter       'A' or 'B'.
 *   @var string $slug         'a' or 'b'.
 *   @var array  $countries    Selected ISO codes.
 *   @var array  $country_list ISO code => name.
 *
 * The wrapper class lab-variant-field--countries is what admin.js turns
 * into the searchable chip picker; without JS the native multi-select works.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

$countries_field    = 'variant_' . $slug . '_countries';
$countries_field_id = $countries_field;
?>
<div class="lab-variant-card lab-variant-<?php echo esc_attr( $slug ); ?> lab-variant-card--countries">
	<div class="lab-variant-header">
		<span class="lab-variant-badge" aria-hidden="true"><?php echo esc_html( $letter ); ?></span>
		<h3>
			<?php
			/* translators: %s: variant letter, A or B */
			printf( esc_html__( 'Countries for Variant %s', 'landing-ab-test' ), esc_html( $letter ) );
			?>
		</h3>
	</div>
	<?php /* -------- Country targeting (used only in Geo mode)
	         The modifier class `lab-variant-field--countries` is used by:
	           - admin.css  → `:has(#redirection_method option[value="random"]:checked)`
	                          rule hides this field when Random is selected.
	           - admin.js   → turns the inner <select multiple> into the
	                          chip-style country picker.
	         Progressive enhancement: with JS disabled you still get the
	         native multi-select listbox, so the feature degrades gracefully.
	         -------- */ ?>
	<div class="lab-variant-field lab-variant-field--countries">
		<label for="<?php echo esc_attr( $countries_field_id ); ?>">
			<?php
			/* translators: %s: variant letter, A or B */
			printf( esc_html__( 'Visitors from these countries see Variant %s', 'landing-ab-test' ), esc_html( $letter ) );
			?>
		</label>

		<select
			id="<?php echo esc_attr( $countries_field_id ); ?>"
			name="<?php echo esc_attr( $countries_field ); ?>[]"
			multiple
			size="8">
			<?php foreach ( $country_list as $code => $name ) : ?>
				<option
					value="<?php echo esc_attr( $code ); ?>"
					<?php echo in_array( $code, $countries, true ) ? 'selected' : ''; ?>>
					<?php echo esc_html( $name . ' (' . $code . ')' ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<p class="description">
			<?php esc_html_e( 'If a country is chosen for both A and B, A is used.', 'landing-ab-test' ); ?>
		</p>
	</div>
</div>
