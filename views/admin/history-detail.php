<?php
/**
 * One test from the history: setup, results, outcome form and actions.
 *
 * Variables in scope (from LABT_History::render_page()):
 *   @var array      $campaign    Campaign record.
 *   @var array      $results     Frozen (finished) or live (running/draft) stats.
 *   @var bool       $is_current  Is this the test the Settings screen shows?
 *   @var bool       $is_running  Is it running now?
 *   @var array      $verdict     LABT_Results::verdict() on $results (partial-verdict.php).
 *   @var array      $lab_trend      LABT_Analytics::get_trend() (partial-trend.php).
 *   @var array      $lab_countries  LABT_Analytics::get_countries(), country tests only.
 *   @var array|null $notice_text [text, type] flash message.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

$c          = $campaign;
$badge      = LABT_History::status_badge( $c );
$is_running = ( LABT_Campaigns::STATUS_RUNNING === $c['status'] );
$is_frozen  = in_array( $c['status'], array( LABT_Campaigns::STATUS_STOPPED, LABT_Campaigns::STATUS_ARCHIVED ), true ) && is_array( $c['final_stats'] );

/**
 * Renders a small form posting one history action.
 */
$lab_action = static function ( $do, $label, $class = 'button', $confirm = '' ) use ( $c ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lab-inline-form"
		<?php if ( $confirm ) : ?>onsubmit="return confirm('<?php echo esc_js( $confirm ); ?>');"<?php endif; ?>>
		<?php wp_nonce_field( LABT_History::NONCE_ACTION ); ?>
		<input type="hidden" name="action" value="landing_ab_test_history" />
		<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>" />
		<input type="hidden" name="campaign" value="<?php echo esc_attr( $c['id'] ); ?>" />
		<button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};

$countries = static function ( array $codes ) {
	return $codes ? implode( ', ', labt_format_country_codes( $codes ) ) : '-';
};
?>
<div class="wrap lab-history lab-history-detail">
	<p class="lab-history__back"><a href="<?php echo esc_url( LABT_History::url() ); ?>">← <?php esc_html_e( 'All tests', 'landing-ab-test' ); ?></a></p>

	<h1 class="lab-history-detail__title">
		<?php echo esc_html( $c['name'] ); ?>
		<span class="lab-status lab-status--<?php echo esc_attr( $badge[1] ); ?>"><?php echo esc_html( $badge[0] ); ?></span>
	</h1>
	<hr class="wp-header-end" />

	<?php if ( $notice_text ) : ?>
		<div class="notice notice-<?php echo esc_attr( $notice_text[1] ); ?> is-dismissible"><p><?php echo esc_html( $notice_text[0] ); ?></p></div>
	<?php endif; ?>

	<?php /* -------- Setup -------- */ ?>
	<table class="lab-history-setup">
		<tr><th><?php esc_html_e( 'Dates', 'landing-ab-test' ); ?></th><td><?php echo esc_html( LABT_History::date_range( $c ) ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Original', 'landing-ab-test' ); ?></th><td><?php echo wp_kses_post( LABT_Settings::label_for_page( $c['original_page_id'] ) ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Method', 'landing-ab-test' ); ?></th><td><?php echo esc_html( 'geo' === $c['method'] ? __( 'By country', 'landing-ab-test' ) : __( 'At random, 50/50', 'landing-ab-test' ) ); ?></td></tr>
		<?php if ( 'geo' === $c['method'] ) : ?>
			<tr><th><?php esc_html_e( 'Countries A', 'landing-ab-test' ); ?></th><td><?php echo esc_html( $countries( $c['countries_a'] ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Countries B', 'landing-ab-test' ); ?></th><td><?php echo esc_html( $countries( $c['countries_b'] ) ); ?></td></tr>
		<?php endif; ?>
	</table>

	<?php /* -------- Results -------- */ ?>
	<h2>
		<?php esc_html_e( 'Results', 'landing-ab-test' ); ?>
		<span class="lab-history__results-note">
			<?php
			echo esc_html(
				$is_frozen
					? __( '(frozen when the test stopped)', 'landing-ab-test' )
					: __( '(live, updating while the test runs)', 'landing-ab-test' )
			);
			?>
		</span>
	</h2>
	<?php
	$stats     = $results;
	$days      = 0;
	$setup_url = admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG );
	$lab_verdict_tag = 'h3';
	require LABT_PLUGIN_DIR . 'views/admin/partial-verdict.php';
	$leader_slug = in_array( $verdict['state'], array( 'leading', 'winner' ), true ) ? $verdict['leader'] : '';
	?>
	<div class="lab-stats-grid">
		<?php
		$letter     = 'A';
		$slug       = 'a';
		$metrics    = $results['a'];
		$is_leader  = 'a' === $leader_slug;
		$page_label = LABT_Settings::page_link( $c['variant_a_page_id'] );
		require LABT_PLUGIN_DIR . 'views/admin/partial-variant-stat-card.php';

		$letter     = 'B';
		$slug       = 'b';
		$metrics    = $results['b'];
		$is_leader  = 'b' === $leader_slug;
		$page_label = LABT_Settings::page_link( $c['variant_b_page_id'] );
		require LABT_PLUGIN_DIR . 'views/admin/partial-variant-stat-card.php';
		?>
	</div>
	<?php if ( 'geo' === $c['method'] ) : ?>
		<p class="lab-history__unlisted">
			<?php
			printf(
				/* translators: %s: number of visitors */
				esc_html__( 'Stayed on the Original (country on neither list, or not located): %s visitors.', 'landing-ab-test' ),
				esc_html( number_format_i18n( isset( $results['o']['assignments'] ) ? $results['o']['assignments'] : 0 ) )
			);
			?>
		</p>
	<?php endif; ?>

	<?php
	require LABT_PLUGIN_DIR . 'views/admin/partial-trend.php';
	require LABT_PLUGIN_DIR . 'views/admin/partial-countries.php';
	?>

	<?php /* -------- Outcome -------- */ ?>
	<h2><?php esc_html_e( 'Outcome', 'landing-ab-test' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lab-outcome">
		<?php wp_nonce_field( LABT_History::NONCE_ACTION ); ?>
		<input type="hidden" name="action" value="landing_ab_test_history" />
		<input type="hidden" name="do" value="save_result" />
		<input type="hidden" name="campaign" value="<?php echo esc_attr( $c['id'] ); ?>" />

		<p>
			<label for="lab-name"><strong><?php esc_html_e( 'Name', 'landing-ab-test' ); ?></strong></label><br />
			<input type="text" id="lab-name" name="name" class="regular-text" maxlength="100" value="<?php echo esc_attr( $c['name'] ); ?>" />
		</p>

		<fieldset>
			<legend><strong><?php esc_html_e( 'Winner', 'landing-ab-test' ); ?></strong></legend>
			<?php
			$choices = array(
				''     => __( 'Not decided', 'landing-ab-test' ),
				'a'    => __( 'Variant A', 'landing-ab-test' ),
				'b'    => __( 'Variant B', 'landing-ab-test' ),
				'none' => __( 'No clear winner', 'landing-ab-test' ),
			);
			foreach ( $choices as $value => $label ) :
				?>
				<label class="lab-outcome__choice">
					<input type="radio" name="winner" value="<?php echo esc_attr( $value ); ?>" <?php checked( (string) $c['winner'], $value ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>

		<p>
			<label for="lab-notes"><strong><?php esc_html_e( 'Notes', 'landing-ab-test' ); ?></strong></label><br />
			<textarea id="lab-notes" name="notes" rows="4" class="large-text" placeholder="<?php echo esc_attr__( 'What did you learn? What will you try next?', 'landing-ab-test' ); ?>"><?php echo esc_textarea( (string) $c['notes'] ); ?></textarea>
		</p>
		<?php submit_button( __( 'Save outcome', 'landing-ab-test' ), 'primary', 'submit', false ); ?>
	</form>

	<?php /* -------- Apply the winner -------- */ ?>
	<?php
	$lab_applied = LABT_Winner::is_applied( $c['id'] );
	$lab_reason  = LABT_Winner::cannot_apply( $c );
	?>
	<?php if ( $lab_applied || ( ! $is_running && in_array( $c['winner'], array( 'a', 'b' ), true ) ) ) : ?>
		<h2><?php esc_html_e( 'Use the winner', 'landing-ab-test' ); ?></h2>
		<?php if ( $lab_applied ) : ?>
			<?php $lab_w = LABT_Winner::get(); ?>
			<div class="notice notice-success inline lab-winner-live">
				<p>
					<?php
					printf(
						/* translators: 1: Variant A/B, 2: date */
						esc_html__( 'Everyone who opens the Original page is being sent to %1$s (since %2$s). Nothing is recorded while this is on.', 'landing-ab-test' ),
						esc_html( LABT_History::winner_label( $lab_w['variant'] ) ),
						esc_html( $lab_w['since'] ? get_date_from_gmt( $lab_w['since'], get_option( 'date_format' ) ) : '-' )
					);
					?>
				</p>
			</div>
			<?php $lab_action( 'stop_winner', __( 'Stop sending visitors to the winner', 'landing-ab-test' ) ); ?>
		<?php else : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: Variant A/B */
					esc_html__( 'Send everyone who opens the Original page to %s, without running a test. Starting a new test switches this off.', 'landing-ab-test' ),
					esc_html( LABT_History::winner_label( $c['winner'] ) )
				);
				?>
			</p>
			<?php if ( '' === $lab_reason ) : ?>
				<?php
				/* translators: %s: Variant A/B */
				$lab_action( 'apply_winner', sprintf( __( 'Send everyone to %s', 'landing-ab-test' ), LABT_History::winner_label( $c['winner'] ) ), 'button button-primary' );
				?>
			<?php else : ?>
				<p><button type="button" class="button" disabled><?php esc_html_e( 'Send everyone to the winner', 'landing-ab-test' ); ?></button>
				<span class="description"><?php echo esc_html( LABT_Winner::reason_text( $lab_reason ) ); ?></span></p>
			<?php endif; ?>
		<?php endif; ?>
	<?php endif; ?>

	<?php /* -------- Actions -------- */ ?>
	<h2><?php esc_html_e( 'Actions', 'landing-ab-test' ); ?></h2>
	<div class="lab-history-actions">
		<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'landing_ab_test_export_csv', 'days' => 0, 'campaign' => $c['id'] ), admin_url( 'admin-post.php' ) ), 'landing_ab_test_export_csv' ) ); ?>">
			<?php esc_html_e( 'Export raw data (CSV)', 'landing-ab-test' ); ?>
		</a>
		<?php $lab_action( 'duplicate', __( 'Duplicate as a new test', 'landing-ab-test' ) ); ?>
		<?php if ( LABT_Campaigns::STATUS_ARCHIVED === $c['status'] ) : ?>
			<?php $lab_action( 'unarchive', __( 'Restore to history', 'landing-ab-test' ) ); ?>
		<?php elseif ( ! $is_running ) : ?>
			<?php $lab_action( 'archive', __( 'Archive', 'landing-ab-test' ) ); ?>
		<?php endif; ?>
	</div>
	<?php if ( $is_running ) : ?>
		<p class="description"><?php esc_html_e( 'This test is running. Stop it on the Test Setup screen to archive or delete it.', 'landing-ab-test' ); ?></p>
	<?php endif; ?>

	<?php if ( ! $is_running ) : ?>
		<div class="lab-danger-zone">
			<h2><?php esc_html_e( 'Danger zone', 'landing-ab-test' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Permanently delete this test and every visit and conversion recorded for it. Other tests are not touched. This cannot be undone.', 'landing-ab-test' ); ?>
			</p>
			<?php $lab_action( 'delete', __( 'Delete this test', 'landing-ab-test' ), 'button button-link-delete', __( 'Permanently delete this test and all its recorded data?', 'landing-ab-test' ) ); ?>
		</div>
	<?php endif; ?>
</div>
