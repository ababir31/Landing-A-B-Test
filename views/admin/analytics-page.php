<?php
/**
 * Analytics admin page template.
 *
 * -----------------------------------------------------------------------------
 *  What this page shows (top to bottom)
 * -----------------------------------------------------------------------------
 *   - Test header: name, Original, status (Not started / Running / Stopped)
 *     and when it ran.
 *   - Problems that make the numbers wrong or empty: no conversion
 *     shortcode on any page, a lopsided 50/50 split, no visitors yet.
 *   - The verdict: who is ahead, by how much, and how sure we can be.
 *   - Time range (running tests only) + raw-data export.
 *   - Two stat cards (A, B), then "stayed on the Original" for country tests.
 *   - "How is this counted?" (collapsed).
 *
 * -----------------------------------------------------------------------------
 *  Variables expected in scope (set by LABT_Analytics::render_admin_page())
 * -----------------------------------------------------------------------------
 *  @var int        $days               0 (whole test), 7 or 30; always 0 unless running.
 *  @var array      $options            Plugin options.
 *  @var array|null $campaign           Current test record.
 *  @var array      $view               LABT_Analytics::page_state(): status, method, started, ended.
 *  @var array      $stats              get_stats(): a, b, o.
 *  @var array      $verdict            LABT_Results::verdict().
 *  @var array|null $split              LABT_Results::split_check() (random tests) or null.
 *  @var int        $total              Everyone counted, incl. stayed on the Original.
 *  @var bool       $counts_conversions Is the shortcode on a published page?
 *  @var array|null $winner             LABT_Winner::get() when this test's winner is applied.
 *  @var array      $lab_trend          LABT_Analytics::get_trend() (partial-trend.php).
 *  @var array      $lab_countries      LABT_Analytics::get_countries(), country tests only.
 *  @var string     $original_label, $variant_a_label, $variant_b_label  Page labels (HTML).
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

$range_labels = array(
	0  => __( 'Whole test', 'landing-ab-test' ),
	7  => __( 'Last 7 days', 'landing-ab-test' ),
	30 => __( 'Last 30 days', 'landing-ab-test' ),
);
$setup_url    = admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG );
$is_running   = 'running' === $view['status'];
$ab_visitors  = $stats['a']['assignments'] + $stats['b']['assignments'];
$date_format  = get_option( 'date_format' );
$fmt_rate     = static function ( $metrics ) {
	return $metrics['assignments'] > 0 ? number_format_i18n( $metrics['cr'], 1 ) . '%' : '-';
};
?>
<div class="wrap lab-analytics">
	<h1><?php esc_html_e( 'Landing A/B Test: Analytics', 'landing-ab-test' ); ?></h1>

	<?php if ( empty( $options['variant_a_page_id'] ) || empty( $options['variant_b_page_id'] ) ) : ?>
		<div class="notice notice-info inline">
			<p>
				<?php
				printf(
					wp_kses(
						/* translators: %s: link to the Test Setup page */
						__( 'No test is set up yet. Pick an Original page and two variants on the <a href="%s">Test Setup</a> page.', 'landing-ab-test' ),
						array( 'a' => array( 'href' => array() ) )
					),
					esc_url( $setup_url )
				);
				?>
			</p>
		</div>
	<?php else : ?>

		<?php /* ======================= Test header ======================= */ ?>
		<div class="lab-campaign-header">
			<div class="lab-campaign-header__row">
				<strong><?php esc_html_e( 'Test:', 'landing-ab-test' ); ?></strong>
				<?php echo esc_html( $campaign ? $campaign['name'] : '-' ); ?>
			</div>
			<div class="lab-campaign-header__row">
				<strong><?php esc_html_e( 'Original:', 'landing-ab-test' ); ?></strong>
				<?php echo wp_kses_post( $original_label ); ?>
			</div>
			<div class="lab-campaign-header__row">
				<strong><?php esc_html_e( 'Status:', 'landing-ab-test' ); ?></strong>
				<?php
				$badges = array(
					'draft'   => array( 'draft', __( 'Not started', 'landing-ab-test' ) ),
					'running' => array( 'active', __( 'Running', 'landing-ab-test' ) ),
					'stopped' => array( 'inactive', __( 'Stopped', 'landing-ab-test' ) ),
				);
				$badge  = $badges[ $view['status'] ];
				echo '<span class="lab-status lab-status--' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
				?>
			</div>
			<?php if ( $view['started'] ) : ?>
				<div class="lab-campaign-header__row lab-campaign-header__when">
					<?php
					if ( $is_running ) {
						printf(
							/* translators: 1: start date, 2: how long, e.g. "11 days" */
							esc_html__( 'Started %1$s · running for %2$s', 'landing-ab-test' ),
							esc_html( wp_date( $date_format, $view['started'] ) ),
							esc_html( human_time_diff( $view['started'], time() ) )
						);
					} elseif ( $view['ended'] ) {
						printf(
							/* translators: 1: start date, 2: end date, 3: how long, e.g. "11 days" */
							esc_html__( 'Ran %1$s to %2$s (%3$s)', 'landing-ab-test' ),
							esc_html( wp_date( $date_format, $view['started'] ) ),
							esc_html( wp_date( $date_format, $view['ended'] ) ),
							esc_html( human_time_diff( $view['started'], $view['ended'] ) )
						);
					}
					?>
				</div>
			<?php endif; ?>
		</div>

		<?php if ( 'draft' === $view['status'] ) : ?>

			<?php /* Not started: nothing to read yet. */ ?>
			<div class="notice notice-info inline lab-analytics-empty">
				<p>
					<?php esc_html_e( 'This test hasn\'t started yet. Results appear here once it runs.', 'landing-ab-test' ); ?>
					<a href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Start it on Test Setup', 'landing-ab-test' ); ?></a>
				</p>
			</div>

		<?php else : ?>

			<?php /* ======================= Problems ======================= */ ?>
			<?php if ( $winner ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						printf(
							/* translators: 1: "Variant A" or "Variant B", 2: date */
							esc_html__( 'Everyone who opens the Original page is being sent to %1$s (since %2$s). Nothing is counted while this is on.', 'landing-ab-test' ),
							esc_html( 'b' === $winner['variant'] ? __( 'Variant B', 'landing-ab-test' ) : __( 'Variant A', 'landing-ab-test' ) ),
							esc_html( $winner['since'] ? get_date_from_gmt( $winner['since'], $date_format ) : '-' )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( ! $counts_conversions ) : ?>
				<div class="notice notice-warning inline lab-analytics-warning" data-lab-warning="no-shortcode">
					<p>
						<?php
						printf(
							wp_kses(
								/* translators: 1: the shortcode, 2: link to Test Setup step 3 */
								__( 'No published page contains %1$s, so conversions can\'t be counted. Add it to your thank-you page. See <a href="%2$s">Test Setup, step 3</a>.', 'landing-ab-test' ),
								array(
									'a'    => array( 'href' => array() ),
									'code' => array(),
								)
							),
							'<code>[' . esc_html( LABT_Analytics::SHORTCODE ) . ']</code>',
							esc_url( $setup_url . '#lab-step-3' )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $split && $split['uneven'] ) : ?>
				<div class="notice notice-warning inline lab-analytics-warning" data-lab-warning="uneven-split">
					<p>
						<strong><?php esc_html_e( 'Visitors are not splitting evenly.', 'landing-ab-test' ); ?></strong>
						<?php
						printf(
							/* translators: 1: share of A in %, 2: share of B in %, 3: number of visitors */
							esc_html__( 'Variant A got %1$s and Variant B %2$s of %3$s visitors. With a 50/50 split that is very unlikely to be chance. The usual cause is a page cache serving the Original (so some visitors are never redirected), or a redirect that only works for some visitors. Until that is fixed, the result may be wrong.', 'landing-ab-test' ),
							esc_html( number_format_i18n( $split['share_a'], 1 ) . '%' ),
							esc_html( number_format_i18n( $split['share_b'], 1 ) . '%' ),
							esc_html( number_format_i18n( $ab_visitors ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php /* ======================= Verdict ======================= */ ?>
			<?php if ( 0 === $total ) : ?>
				<div class="notice notice-info inline lab-analytics-empty">
					<p>
						<?php
						if ( $is_running && $days > 0 ) {
							/* translators: %s: "Last 7 days" or "Last 30 days" */
							printf( esc_html__( 'No visitors in this time range (%s).', 'landing-ab-test' ), esc_html( $range_labels[ $days ] ) );
						} elseif ( $is_running ) {
							esc_html_e( 'No visitors yet. Visitors are counted when they open the Original page:', 'landing-ab-test' );
							echo ' ' . wp_kses_post( $original_label );
						} else {
							esc_html_e( 'This test was stopped before anyone visited.', 'landing-ab-test' );
						}
						?>
					</p>
				</div>
			<?php elseif ( 0 === $ab_visitors ) : ?>
				<?php /* Visitors came, but every one stayed on the Original (country tests). */ ?>
				<div class="notice notice-info inline lab-analytics-empty" data-lab-empty="all-stayed">
					<p>
						<?php
						printf(
							/* translators: %s: number of visitors */
							esc_html( _n( 'Nobody has been sent to Variant A or B yet: the %s visitor so far stayed on the Original, because their country is on neither list or could not be located.', 'Nobody has been sent to Variant A or B yet: all %s visitors so far stayed on the Original, because their country is on neither list or could not be located.', $total, 'landing-ab-test' ) ),
							esc_html( number_format_i18n( $total ) )
						);
						echo ' ';
						printf(
							wp_kses(
								/* translators: %s: link to Test Setup */
								__( 'Testing from your own computer? Local addresses have no country, so use "Try it yourself" on <a href="%s">Test Setup</a> to preview as a visitor from any country.', 'landing-ab-test' ),
								array( 'a' => array( 'href' => array() ) )
							),
							esc_url( $setup_url )
						);
						?>
					</p>
				</div>
			<?php elseif ( 'no_data' !== $verdict['state'] ) : ?>
				<?php require LABT_PLUGIN_DIR . 'views/admin/partial-verdict.php'; ?>
			<?php endif; ?>

			<?php /* ======================= Range + export ======================= */ ?>
			<form method="get" class="lab-analytics-filter">
				<input type="hidden" name="page" value="<?php echo esc_attr( LABT_Settings::PAGE_SLUG_ANALYTICS ); ?>" />
				<?php if ( $is_running ) : ?>
					<label for="lab-days"><?php esc_html_e( 'Time range:', 'landing-ab-test' ); ?></label>
					<select id="lab-days" name="days" data-lab-autosubmit>
						<?php foreach ( $range_labels as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $days, $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php submit_button( __( 'Apply', 'landing-ab-test' ), 'secondary', 'submit', false ); ?>
				<?php else : ?>
					<span class="lab-analytics-filter__fixed"><?php esc_html_e( 'Showing the whole test.', 'landing-ab-test' ); ?></span>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'landing_ab_test_export_csv', 'days' => $days ), admin_url( 'admin-post.php' ) ), 'landing_ab_test_export_csv' ) ); ?>">
					<?php esc_html_e( 'Export raw data (CSV)', 'landing-ab-test' ); ?>
				</a>
			</form>

			<?php /* ======================= Stat cards ======================= */ ?>
			<h2 class="screen-reader-text"><?php esc_html_e( 'Results by version', 'landing-ab-test' ); ?></h2>
			<div class="lab-stats-grid">
				<?php
				$leader_slug = in_array( $verdict['state'], array( 'leading', 'winner' ), true ) ? $verdict['leader'] : '';
				foreach ( array( 'a' => $variant_a_label, 'b' => $variant_b_label ) as $slug => $page_label ) {
					$letter    = strtoupper( $slug );
					$metrics   = $stats[ $slug ];
					$is_leader = $leader_slug === $slug;
					require LABT_PLUGIN_DIR . 'views/admin/partial-variant-stat-card.php';
				}
				?>
			</div>

			<?php if ( 'geo' === $view['method'] || $stats['o']['assignments'] > 0 ) : ?>
				<p class="lab-analytics-stayed" data-lab-stayed="<?php echo esc_attr( $stats['o']['assignments'] ); ?>">
					<?php
					printf(
						/* translators: 1: number of visitors, 2: share of everyone, e.g. "12%" */
						esc_html( _n( '%1$s visitor stayed on the Original (country on neither list, or not located). That is %2$s of everyone who opened it.', '%1$s visitors stayed on the Original (country on neither list, or not located). That is %2$s of everyone who opened it.', $stats['o']['assignments'], 'landing-ab-test' ) ),
						'<strong>' . esc_html( number_format_i18n( $stats['o']['assignments'] ) ) . '</strong>',
						esc_html( $total ? number_format_i18n( $stats['o']['assignments'] / $total * 100, 0 ) . '%' : '0%' )
					);
					?>
				</p>
			<?php endif; ?>

			<?php
			require LABT_PLUGIN_DIR . 'views/admin/partial-trend.php';
			require LABT_PLUGIN_DIR . 'views/admin/partial-countries.php';
			?>

			<details class="lab-analytics-note">
				<summary><?php esc_html_e( 'How is this counted?', 'landing-ab-test' ); ?></summary>
				<p><?php esc_html_e( 'Visitors: people first sent to each version during the time range, counted once each. Conversions: how many of those visitors later reached a page containing the conversion shortcode. Bots and link previews are not counted. Each visitor is told apart by a random ID in a cookie, stored only as a salted hash; no IP addresses are stored.', 'landing-ab-test' ); ?></p>
			</details>

		<?php endif; ?>

		<p class="lab-analytics-links">
			<?php if ( ! empty( $options['campaign_id'] ) ) : ?>
				<a href="<?php echo esc_url( LABT_History::url( array( 'campaign' => (int) $options['campaign_id'] ) ) ); ?>"><?php esc_html_e( 'Winner, notes and data for this test', 'landing-ab-test' ); ?></a> ·
			<?php endif; ?>
			<a href="<?php echo esc_url( LABT_History::url() ); ?>"><?php esc_html_e( 'All past tests', 'landing-ab-test' ); ?></a>
		</p>

	<?php endif; ?>
</div>
