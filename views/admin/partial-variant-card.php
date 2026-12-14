<?php
/**
 * Variant card partial.
 *
 * -----------------------------------------------------------------------------
 *  What this file renders
 * -----------------------------------------------------------------------------
 *  One of the two side-by-side "Variant X" cards on the admin settings page:
 *
 *    ┌────────────────────────┐
 *    │  (A)  Variant A        │  ← header with badge
 *    │  PAGE                  │  ← uppercase field label
 *    │  [ dropdown         ▼] │  ← page selector
 *    │  [ /url/preview ]  View↗│  ← permalink chip (only when selected)
 *    │  COUNTRIES (GEO TARGET.)│
 *    │  [ multi-select         │
 *    │    country listbox    ] │
 *    │  Visitors from these… │
 *    └────────────────────────┘
 *
 *  The *same* template is included twice by views/admin/settings-page.php —
 *  once with letter 'A', once with letter 'B'. Keep it fully variable so it
 *  stays reusable.
 *
 * -----------------------------------------------------------------------------
 *  Variables expected in scope
 * -----------------------------------------------------------------------------
 *  Caller must set these before `require`-ing this partial. The settings page
 *  does this in `render_settings_page()`.
 *
 *  @var string $letter       Either 'A' or 'B'. Shown in the badge and header.
 *  @var string $slug         Either 'a' or 'b'. Used as the form-field key:
 *                            "variant_{$slug}_page_id", "variant_{$slug}_countries".
 *  @var int    $page_id      Currently saved page ID for this variant.
 *  @var string $url          Permalink of the saved page (or '' if unset).
 *  @var array  $pages        WP_Post[] of published pages (for the dropdown).
 *
 *  Countries are chosen in step 2 (partial-variant-countries.php).
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

// Derive the field names from the slug so there's no copy-paste between
// Variant A and Variant B. If someone ever renames these, it only changes here.
$page_field_id = 'variant_' . $slug . '_page_id';
?>
<div class="lab-variant-card lab-variant-<?php echo esc_attr( $slug ); ?>">

	<div class="lab-variant-header">
		<span class="lab-variant-badge" aria-hidden="true"><?php echo esc_html( $letter ); ?></span>
		<h3>
			<?php
			/* translators: %s: variant letter, A or B */
			printf( esc_html__( 'Variant %s', 'landing-ab-test' ), esc_html( $letter ) );
			?>
		</h3>
	</div>

	<?php /* -------- Page selector + permalink preview -------- */ ?>
	<div class="lab-variant-field">
		<label for="<?php echo esc_attr( $page_field_id ); ?>">
			<?php esc_html_e( 'Page', 'landing-ab-test' ); ?>
		</label>

		<select id="<?php echo esc_attr( $page_field_id ); ?>" name="<?php echo esc_attr( $page_field_id ); ?>" class="lab-page-select" required>
			<option value="0" data-url=""><?php esc_html_e( 'Select a page', 'landing-ab-test' ); ?></option>
			<?php foreach ( $pages as $p ) : ?>
				<?php
				/*
				 * data-url carries the permalink so admin.js can update the
				 * preview chip live when the admin changes the dropdown,
				 * without needing a REST call.
				 */
				?>
				<option value="<?php echo esc_attr( $p->ID ); ?>" data-url="<?php echo esc_attr( get_permalink( $p ) ); ?>" <?php selected( $page_id, $p->ID ); ?>>
					<?php echo esc_html( $p->post_title ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<?php if ( $url ) : ?>
			<?php /* Preview chip — visible once a page is selected and saved. */ ?>
			<div class="lab-page-preview">
				<span class="lab-permalink" title="<?php echo esc_attr( $url ); ?>">
					<?php echo esc_html( $url ); ?>
				</span>
				<a class="lab-view-link" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'View ↗', 'landing-ab-test' ); ?>
				</a>
			</div>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: example URL pattern */
					esc_html__( 'e.g., %s', 'landing-ab-test' ),
					esc_html( '/sale/v' . strtolower( $letter ) )
				);
				?>
			</p>
		<?php endif; ?>
	</div>

</div>
