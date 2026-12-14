<?php
/**
 * Main admin settings page template.
 *
 * -----------------------------------------------------------------------------
 *  What this renders
 * -----------------------------------------------------------------------------
 *  The full HTML of the "Landing A/B Test" top-level admin page:
 *
 *    - Save form (Original page, Variant A/B cards, Method, Campaign toggle)
 *    - Toggle form (Start/Stop campaign — separate form so Save isn't needed)
 *    - "Current configuration" read-only summary
 *
 * -----------------------------------------------------------------------------
 *  Variables expected in scope
 * -----------------------------------------------------------------------------
 *  All provided by LABT_Settings::render_settings_page() before `require`.
 *
 *  @var array $options         Raw plugin options (see LABT_Settings::get_options()).
 *  @var array $pages           WP_Post[] of published pages.
 *  @var array $country_list    Full code => name array from countries.php.
 *  @var string $variant_a_url  Permalink of saved Variant A page (or '').
 *  @var string $variant_b_url  Permalink of saved Variant B page (or '').
 *  @var string $original_label Pre-rendered HTML label for Original page.
 *  @var string $variant_a_label Same, for Variant A.
 *  @var string $variant_b_label Same, for Variant B.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap">
	<?php /* -------- Page header (title + campaign toggle + save button)
	         The toggle and submit button live visually in this header but
	         need to post with the main <form id="lab-main-form"> below.
	         HTML5's `form=` attribute associates an input with a form by
	         ID regardless of DOM nesting, so no JS is needed.
	         -------- */ ?>
	<?php
	/* -------- Current test status (shown as a badge in the header) -------- */
	$lab_status = $campaign ? $campaign['status'] : '';
	$is_running = ( LABT_Campaigns::STATUS_RUNNING === $lab_status );
	$lab_date   = static function ( $utc ) {
		return $utc ? get_date_from_gmt( $utc, get_option( 'date_format' ) ) : '';
	};
	if ( $is_running ) {
		/* translators: %s: date the test started */
		$lab_badge       = sprintf( __( 'Running since %s', 'landing-ab-test' ), $lab_date( $campaign['started_at'] ) );
		$lab_badge_class = 'lab-status--active';
	} elseif ( in_array( $lab_status, array( LABT_Campaigns::STATUS_STOPPED, LABT_Campaigns::STATUS_ARCHIVED ), true ) ) {
		/* translators: %s: date the test stopped */
		$lab_badge       = sprintf( __( 'Stopped %s', 'landing-ab-test' ), $lab_date( $campaign['ended_at'] ) );
		$lab_badge_class = 'lab-status--inactive';
	} else {
		$lab_badge       = __( 'Not started', 'landing-ab-test' );
		$lab_badge_class = 'lab-status--draft';
	}
	?>
	<?php /* -------- Page header: title, status, Save, and the ONE Start/Stop
	         control. The buttons sit visually here but submit the main
	         <form id="lab-main-form"> below via HTML5's form= attribute.
	         Start / Stop add lab_toggle=start|stop, so whatever is on screen
	         is saved together with the status change.
	         -------- */ ?>
	<div class="lab-page-header">
		<h1><?php esc_html_e( 'Landing A/B Test', 'landing-ab-test' ); ?></h1>
		<div class="lab-page-header__actions">
			<span class="lab-status <?php echo esc_attr( $lab_badge_class ); ?>"><?php echo esc_html( $lab_badge ); ?></span>
			<button type="submit" form="lab-main-form" class="button">
				<?php esc_html_e( 'Save', 'landing-ab-test' ); ?>
			</button>
			<?php if ( $is_running ) : ?>
				<?php /* Opens the Stop dialog below (admin.js). Without the
				         dialog (old browser / JS off) it falls back to a
				         plain confirm and stops without a winner. */ ?>
				<button type="submit" form="lab-main-form" name="lab_toggle" value="stop" class="button lab-button-stop"
					data-lab-stop-dialog="lab-stop-dialog"
					data-lab-confirm="<?php echo esc_attr__( 'Stop this test? Its results will be frozen and saved. Visitors will see the Original page again.', 'landing-ab-test' ); ?>">
					<?php esc_html_e( 'Stop test', 'landing-ab-test' ); ?>
				</button>
			<?php else : ?>
				<button type="submit" form="lab-main-form" name="lab_toggle" value="start" class="button button-primary">
					<?php esc_html_e( 'Save & start test', 'landing-ab-test' ); ?>
				</button>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( $is_running && $live_stats ) : ?>
		<?php /* -------- Stop dialog: last look at the numbers + outcome.
		         Its fields belong to the main form (form= attribute). -------- */ ?>
		<dialog id="lab-stop-dialog" class="lab-stop-dialog" aria-labelledby="lab-stop-dialog-title">
			<h2 id="lab-stop-dialog-title"><?php esc_html_e( 'Stop this test?', 'landing-ab-test' ); ?></h2>
			<p><?php esc_html_e( 'Its results are frozen and kept in History. Visitors see the Original page again.', 'landing-ab-test' ); ?></p>
			<table class="lab-stop-dialog__stats">
				<thead><tr><th></th><th><?php esc_html_e( 'Visitors', 'landing-ab-test' ); ?></th><th><?php esc_html_e( 'Conversions', 'landing-ab-test' ); ?></th><th><?php esc_html_e( 'Conv. rate', 'landing-ab-test' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( array( 'a' => 'A', 'b' => 'B' ) as $lab_slug => $lab_letter ) : $lab_m = $live_stats[ $lab_slug ]; ?>
						<tr>
							<th scope="row"><?php /* translators: %s: A or B */ printf( esc_html__( 'Variant %s', 'landing-ab-test' ), esc_html( $lab_letter ) ); ?></th>
							<td><?php echo esc_html( number_format_i18n( $lab_m['assignments'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $lab_m['conversions'] ) ); ?></td>
							<td><?php echo esc_html( $lab_m['assignments'] > 0 ? number_format_i18n( $lab_m['cr'], 2 ) . '%' : '-' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<fieldset class="lab-stop-dialog__winner">
				<legend><?php esc_html_e( 'Winner (optional, you can set it later in History)', 'landing-ab-test' ); ?></legend>
				<?php
				$lab_choices = array(
					''     => __( 'Decide later', 'landing-ab-test' ),
					'a'    => __( 'Variant A', 'landing-ab-test' ),
					'b'    => __( 'Variant B', 'landing-ab-test' ),
					'none' => __( 'No clear winner', 'landing-ab-test' ),
				);
				foreach ( $lab_choices as $lab_value => $lab_label ) :
					?>
					<label><input type="radio" form="lab-main-form" name="lab_winner" value="<?php echo esc_attr( $lab_value ); ?>" <?php checked( '', $lab_value ); ?> /> <?php echo esc_html( $lab_label ); ?></label>
				<?php endforeach; ?>
			</fieldset>
			<p class="lab-stop-dialog__apply">
				<label>
					<input type="checkbox" form="lab-main-form" name="lab_apply_winner" value="1" />
					<?php esc_html_e( 'Send everyone to the winner from now on', 'landing-ab-test' ); ?>
				</label>
				<span class="description"><?php esc_html_e( 'Only when A or B is picked. You can switch this off later in History.', 'landing-ab-test' ); ?></span>
			</p>
			<p>
				<label for="lab-stop-notes"><?php esc_html_e( 'Notes (optional)', 'landing-ab-test' ); ?></label>
				<textarea id="lab-stop-notes" form="lab-main-form" name="lab_notes" rows="3" class="large-text"></textarea>
			</p>
			<div class="lab-stop-dialog__actions">
				<button type="button" class="button" data-lab-dialog-close><?php esc_html_e( 'Cancel', 'landing-ab-test' ); ?></button>
				<button type="submit" form="lab-main-form" name="lab_toggle" value="stop" class="button lab-button-stop"><?php esc_html_e( 'Stop test', 'landing-ab-test' ); ?></button>
			</div>
		</dialog>
	<?php endif; ?>

	<?php /* WordPress core JS moves admin notices to just after this marker.
	         Without it, notices are inserted after the <h1> — i.e. INSIDE the
	         flex header, wedged between the title and the Save button. */ ?>
	<hr class="wp-header-end" />

	<?php
	$lab_winner = $is_running ? null : LABT_Winner::get();
	$lab_wc     = $lab_winner ? LABT_Campaigns::get( $lab_winner['campaign_id'] ) : null;
	?>
	<?php if ( $lab_winner ) : ?>
		<div class="notice notice-info inline lab-winner-live">
			<p>
				<?php
				printf(
					/* translators: 1: Variant A/B, 2: link to the test in History */
					esc_html__( 'No test is running. Everyone who opens the Original page is sent to %1$s, the winner of %2$s. Starting a test switches this off.', 'landing-ab-test' ),
					esc_html( LABT_History::winner_label( $lab_winner['variant'] ) ),
					'<a href="' . esc_url( LABT_History::url( array( 'campaign' => $lab_winner['campaign_id'] ) ) ) . '">' . esc_html( $lab_wc ? $lab_wc['name'] : __( 'an earlier test', 'landing-ab-test' ) ) . '</a>'
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<p>
		<?php esc_html_e(
			'Pick the page to test and two versions of it, decide who sees which, then start the test. Every test you run is kept in History with its own results.',
			'landing-ab-test'
		); ?>
	</p>

	<?php /* -------- Validation + warning notices (Phase 4)
	         Rendered from add_settings_error() queued during save. The
	         admin-post handlers persist them via the "settings_errors"
	         transient so they survive the wp_safe_redirect. Pass `false`
	         for the $sanitize param — we've already sanitized in sanitize_options.
	         Last arg `true` means hide duplicates of the same code/message.
	         -------- */ ?>
	<?php
	// Third arg MUST be false: `true` ("hide on update") suppresses every
	// notice when ?settings-updated is present — i.e. right after a save,
	// the only time these notices exist.
	settings_errors( 'landing_ab_test', false, false );
	?>

	<?php /* -------- Flash notices after form posts -------- */ ?>
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query flag ?>
	<?php if ( isset( $_GET['updated'] ) ) : ?>
		<div class="updated notice">
			<p><?php esc_html_e( 'Test setup saved.', 'landing-ab-test' ); ?></p>
		</div>
	<?php endif; ?>

	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query flag ?>
	<?php if ( isset( $_GET['lab_notice'] ) ) : ?>
		<?php
		$notice = sanitize_key( wp_unslash( $_GET['lab_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice_text = '';
		if ( 'cookies_reset' === $notice ) {
			$notice_text = esc_html__( 'Done. Your browser is a new visitor for this test again. Open the Original page to be sent to A or B afresh.', 'landing-ab-test' );
		}
		if ( '' !== $notice_text ) {
			echo '<div class="updated notice"><p>' . esc_html( $notice_text ) . '</p></div>';
		}
		?>
	<?php endif; ?>

	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query flag ?>
	<?php if ( isset( $_GET['toggled'] ) ) : ?>
		<?php
		// Only two values are ever written to this flag; still, we sanitize
		// and verify so arbitrary ?toggled=<anything> query strings can't
		// inject text into the admin page.
		$toggled = sanitize_key( wp_unslash( $_GET['toggled'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $toggled, array( 'start', 'stop' ), true ) ) {
			$message = ( 'start' === $toggled )
				? esc_html__( 'Test started.', 'landing-ab-test' )
				: esc_html__( 'Test stopped. Its results are saved.', 'landing-ab-test' );
			echo '<div class="updated notice"><p>' . esc_html( $message ) . '</p></div>';
		}
		?>
	<?php endif; ?>

	<?php /* =========================================================
	         THE FORM — three steps:
	           1. Pages      (name, Original, Variant A/B)
	           2. Split      (method, countries, advanced proxy)
	           3. Goal       (conversion shortcode + where it was found)
	         Save / Start / Stop live in the page header and submit this
	         form through the form="lab-main-form" attribute.
	         ========================================================= */ ?>
	<form id="lab-main-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-running="<?php echo $is_running ? '1' : '0'; ?>">
		<?php wp_nonce_field( LABT_Settings::NONCE_ACTION ); ?>
		<input type="hidden" name="action" value="landing_ab_test_save" />

		<?php /* ===================== Step 1: Pages ===================== */ ?>
		<section class="lab-step" aria-labelledby="lab-step-1">
			<h2 id="lab-step-1" class="lab-step__title"><span class="lab-step__num" aria-hidden="true">1</span><?php esc_html_e( 'Pages', 'landing-ab-test' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="campaign_name"><?php esc_html_e( 'Test name', 'landing-ab-test' ); ?></label>
					</th>
					<td>
						<input type="text" id="campaign_name" name="campaign_name" class="regular-text" maxlength="100"
							value="<?php echo esc_attr( $options['campaign_name'] ); ?>"
							placeholder="<?php echo esc_attr__( 'e.g. Black Friday headline test', 'landing-ab-test' ); ?>" />
						<p class="description"><?php esc_html_e( 'So you can find this test later. Leave empty to name it after the Original page.', 'landing-ab-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="original_page_id"><?php esc_html_e( 'Original page', 'landing-ab-test' ); ?></label>
					</th>
					<td>
						<select id="original_page_id" name="original_page_id" class="lab-page-select" required>
							<option value="-1"><?php esc_html_e( 'Select a page', 'landing-ab-test' ); ?></option>
							<option value="0" data-url="<?php echo esc_attr( home_url( '/' ) ); ?>" <?php selected( $options['original_page_id'], 0 ); ?>>
								<?php
								/* translators: %s: home URL */
								printf( esc_html__( 'Home Page (%s)', 'landing-ab-test' ), esc_url( home_url( '/' ) ) );
								?>
							</option>
							<?php foreach ( $pages as $p ) : ?>
								<option value="<?php echo esc_attr( $p->ID ); ?>" data-url="<?php echo esc_attr( get_permalink( $p ) ); ?>" <?php selected( $options['original_page_id'], $p->ID ); ?>>
									<?php echo esc_html( $p->post_title . ' (' . get_permalink( $p ) . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php esc_html_e( 'The page your visitors arrive on: the one your ads or links point to. Visitors who open it are sent to Variant A or B.', 'landing-ab-test' ); ?>
						</p>
					</td>
				</tr>
			</table>

			<?php /* Hidden until admin.js sees two identical pages. The server checks again on save. */ ?>
			<div id="lab-duplicate-warning" class="lab-duplicate-warning" hidden>
				<span class="lab-duplicate-warning__text">
					<?php esc_html_e( 'Original, Variant A, and Variant B must be three different pages.', 'landing-ab-test' ); ?>
				</span>
			</div>

			<div class="lab-variants-grid">
				<?php
				$letter  = 'A';
				$slug    = 'a';
				$page_id = (int) $options['variant_a_page_id'];
				$url     = $variant_a_url;
				require LABT_PLUGIN_DIR . 'views/admin/partial-variant-card.php';

				$letter  = 'B';
				$slug    = 'b';
				$page_id = (int) $options['variant_b_page_id'];
				$url     = $variant_b_url;
				require LABT_PLUGIN_DIR . 'views/admin/partial-variant-card.php';
				?>
			</div>
		</section>

		<?php /* ===================== Step 2: How visitors are split ===================== */ ?>
		<section class="lab-step" aria-labelledby="lab-step-2">
			<h2 id="lab-step-2" class="lab-step__title"><span class="lab-step__num" aria-hidden="true">2</span><?php esc_html_e( 'Who sees which version', 'landing-ab-test' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="redirection_method"><?php esc_html_e( 'Split visitors', 'landing-ab-test' ); ?></label>
					</th>
					<td>
						<select id="redirection_method" name="redirection_method">
							<option value="random" <?php selected( $options['redirection_method'], 'random' ); ?>>
								<?php esc_html_e( 'At random, 50/50', 'landing-ab-test' ); ?>
							</option>
							<option value="geo" <?php selected( $options['redirection_method'], 'geo' ); ?>>
								<?php esc_html_e( 'By country', 'landing-ab-test' ); ?>
							</option>
						</select>
						<?php
						echo LABT_Settings::help_tip( __( 'At random: each new visitor gets A or B by chance and keeps seeing the same one (remembered in a cookie for 30 days). By country: the visitor\'s country is looked up from their IP address in a database bundled with the plugin; nothing is sent to other services.', 'landing-ab-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
						?>
						<p class="description lab-random-only"><?php esc_html_e( 'Half of your new visitors see A, the other half see B. Each visitor keeps seeing the same version.', 'landing-ab-test' ); ?></p>
						<p class="description lab-geo-only"><?php esc_html_e( 'Choose countries for each variant below. Visitors from other countries stay on the Original page.', 'landing-ab-test' ); ?></p>
					</td>
				</tr>
			</table>

			<div class="lab-variants-grid lab-geo-only">
				<?php
				foreach ( array( 'A' => 'a', 'B' => 'b' ) as $letter => $slug ) {
					$countries = (array) $options[ 'variant_' . $slug . '_countries' ];
					require LABT_PLUGIN_DIR . 'views/admin/partial-variant-countries.php';
				}
				?>
			</div>

			<details class="lab-advanced lab-geo-only" <?php echo ( 'direct' !== $options['trusted_proxy_header'] ) ? 'open' : ''; ?>>
				<summary><?php esc_html_e( 'Advanced: is your site behind Cloudflare or a proxy?', 'landing-ab-test' ); ?></summary>
				<p>
					<label for="trusted_proxy_header"><?php esc_html_e( 'How visitors reach your site', 'landing-ab-test' ); ?></label><br />
					<select id="trusted_proxy_header" name="trusted_proxy_header">
						<option value="direct" <?php selected( $options['trusted_proxy_header'], 'direct' ); ?>><?php esc_html_e( 'Directly (most sites, recommended)', 'landing-ab-test' ); ?></option>
						<option value="cloudflare" <?php selected( $options['trusted_proxy_header'], 'cloudflare' ); ?>><?php esc_html_e( 'Through Cloudflare', 'landing-ab-test' ); ?></option>
						<option value="x_real_ip" <?php selected( $options['trusted_proxy_header'], 'x_real_ip' ); ?>><?php esc_html_e( 'Through an Nginx proxy (X-Real-IP)', 'landing-ab-test' ); ?></option>
						<option value="x_forwarded_for" <?php selected( $options['trusted_proxy_header'], 'x_forwarded_for' ); ?>><?php esc_html_e( 'Through a load balancer (X-Forwarded-For)', 'landing-ab-test' ); ?></option>
					</select>
				</p>
				<p class="description">
					<?php esc_html_e( 'Change this only if your host or Cloudflare sits in front of your site and every visitor seems to come from the same country. Picking a proxy your site does not use lets visitors fake their country.', 'landing-ab-test' ); ?>
				</p>
			</details>

			<?php
			/* -------- Country database: status + optional monthly DB-IP update -------- */
			$lab_db  = LABT_Geo::database_info();
			$lab_gi  = LABT_GeoIP_Updater::get();
			$lab_age = $lab_db['built'] ? max( 0, (int) floor( ( time() - $lab_db['built'] ) / ( 30 * DAY_IN_SECONDS ) ) ) : null;
			?>
			<details class="lab-advanced lab-geo-only" <?php echo ( '' !== $lab_gi['last_error'] || ( ! $lab_gi['enabled'] && null !== $lab_age && $lab_age >= 6 ) ) ? 'open' : ''; ?>>
				<summary><?php esc_html_e( 'Country database', 'landing-ab-test' ); ?></summary>
				<p class="lab-geoip-status">
					<?php
					if ( ! $lab_db['available'] ) {
						esc_html_e( 'No country database could be opened, so every visitor stays on the Original page.', 'landing-ab-test' );
					} else {
						printf(
							/* translators: 1: month and year of the release, 2: "bundled with the plugin" or "downloaded", 3: age in months */
							esc_html__( 'In use: the %1$s release, %2$s (%3$s).', 'landing-ab-test' ),
							esc_html( $lab_db['built'] ? wp_date( 'F Y', $lab_db['built'] ) : '-' ),
							esc_html( 'downloaded' === $lab_db['source'] ? __( 'downloaded', 'landing-ab-test' ) : __( 'bundled with the plugin', 'landing-ab-test' ) ),
							/* translators: %d: months */
							esc_html( null === $lab_age ? '-' : sprintf( _n( '%d month old', '%d months old', $lab_age, 'landing-ab-test' ), $lab_age ) )
						);
					}
					?>
				</p>
				<?php if ( '' !== $lab_gi['last_error'] ) : ?>
					<p class="lab-geoip-error"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php echo esc_html( $lab_gi['last_error'] ); ?></p>
				<?php endif; ?>
				<p class="description">
					<?php esc_html_e( 'Internet addresses move between countries over time, so the database slowly goes out of date. DB-IP publishes a free new release every month.', 'landing-ab-test' ); ?>
				</p>
				<input type="hidden" name="lab_geoip_form" value="1" />
				<p>
					<label>
						<input type="checkbox" name="lab_geoip_auto" value="1" <?php checked( $lab_gi['enabled'] ); ?> />
						<?php esc_html_e( 'Keep it up to date: download the new release each month from download.db-ip.com', 'landing-ab-test' ); ?>
					</label>
					<?php echo LABT_Settings::help_tip( __( 'Your site downloads one file (about 4 MB) a month. Nothing about your visitors is sent. Off by default.', 'landing-ab-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- help_tip() escapes. ?>
				</p>
				<?php if ( $lab_gi['last_check'] ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: date and time */
							esc_html__( 'Last checked: %s.', 'landing-ab-test' ),
							esc_html( get_date_from_gmt( $lab_gi['last_check'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
						);
						?>
					</p>
				<?php endif; ?>
				<p>
					<button type="submit" class="button" name="lab_geoip_update" value="1"><?php esc_html_e( 'Save and check for a new release now', 'landing-ab-test' ); ?></button>
				</p>
				<p class="lab-geoip-credit">
					<?php
					printf(
						/* translators: %s: link to DB-IP */
						esc_html__( 'IP geolocation by %s (CC BY 4.0).', 'landing-ab-test' ),
						'<a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a>'
					);
					?>
				</p>
			</details>
		</section>

		<?php /* ===================== Step 3: Goal ===================== */ ?>
		<section class="lab-step" aria-labelledby="lab-step-3">
			<h2 id="lab-step-3" class="lab-step__title"><span class="lab-step__num" aria-hidden="true">3</span><?php esc_html_e( 'Count conversions', 'landing-ab-test' ); ?></h2>
			<div class="lab-conversion">
				<p><?php esc_html_e( 'Put this shortcode on the page visitors reach after they convert, for example your thank-you or order-received page:', 'landing-ab-test' ); ?></p>
				<p class="lab-conversion__code">
					<code id="lab-shortcode">[<?php echo esc_html( LABT_Analytics::SHORTCODE ); ?>]</code>
					<button type="button" class="button button-small" data-lab-copy="lab-shortcode" data-lab-copied="<?php echo esc_attr__( 'Copied', 'landing-ab-test' ); ?>"><?php esc_html_e( 'Copy', 'landing-ab-test' ); ?></button>
				</p>
				<?php if ( $conversion_pages ) : ?>
					<p class="lab-conversion__status lab-conversion__status--ok">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<?php esc_html_e( 'Found on:', 'landing-ab-test' ); ?>
						<?php
						$lab_links = array();
						foreach ( $conversion_pages as $cp ) {
							$lab_links[] = '<a href="' . esc_url( get_edit_post_link( $cp['id'] ) ) . '">' . esc_html( $cp['title'] ) . '</a>';
						}
						echo wp_kses_post( implode( ', ', $lab_links ) );
						?>
					</p>
				<?php else : ?>
					<p class="lab-conversion__status lab-conversion__status--missing">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php esc_html_e( 'Not found on any published page or post yet, so no conversions can be counted.', 'landing-ab-test' ); ?>
						<?php
						echo LABT_Settings::help_tip( __( 'Only page and post content is checked. If you placed the shortcode in a widget or theme template it still works, it just can\'t be detected here.', 'landing-ab-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
						?>
					</p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'A conversion counts once per visitor, and only for visitors who were sent to A or B.', 'landing-ab-test' ); ?></p>
			</div>
		</section>

		<?php /* -------- Changing a RUNNING test
		         Revealed by admin.js once the pages, method or countries
		         differ from what the running test uses. Without JS the
		         server default ("new") applies and a notice explains it.
		         -------- */ ?>
		<?php if ( $is_running ) : ?>
			<div id="lab-change-mode" class="notice notice-warning inline lab-change-mode" hidden>
				<p><strong><?php esc_html_e( 'This test is running and you changed what it tests.', 'landing-ab-test' ); ?></strong></p>
				<p>
					<label>
						<input type="radio" name="lab_change_mode" value="new" checked />
						<?php esc_html_e( 'Start a new test with these settings (recommended: the current results are saved and the new test starts from zero)', 'landing-ab-test' ); ?>
					</label>
				</p>
				<p>
					<label>
						<input type="radio" name="lab_change_mode" value="continue" />
						<?php esc_html_e( 'Keep collecting into the current test (results before and after the change are mixed)', 'landing-ab-test' ); ?>
					</label>
				</p>
			</div>
		<?php endif; ?>
	</form>

	<hr />

	<?php /* -------- Read-only "what did we save" card -------- */ ?>
	<?php require LABT_PLUGIN_DIR . 'views/admin/partial-config-summary.php'; ?>

	<?php /* =========================================================
	         ADMIN TOOLS (Phase 6)
	         Testing helpers — reset the caller's own cookies, open the
	         Original URL forcing a specific variant or country.
	         ========================================================= */ ?>
	<h2><?php esc_html_e( 'Try it yourself', 'landing-ab-test' ); ?></h2>

	<div class="lab-admin-tools">

		<?php /* -------- Reset cookies tool -------- */ ?>
		<div class="lab-tool">
			<h3><?php esc_html_e( 'Be a new visitor again', 'landing-ab-test' ); ?></h3>
			<p class="description">
				<?php esc_html_e(
					'Your browser remembers which version you were shown. This forgets it (in your browser only), so you can go through the test again without a private window.',
					'landing-ab-test'
				); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( LABT_Settings::NONCE_ACTION ); ?>
				<input type="hidden" name="action" value="landing_ab_test_reset_my_cookies" />
				<?php submit_button( esc_html__( 'Forget my version', 'landing-ab-test' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>

		<?php /* -------- Preview a specific variant -------- */ ?>
		<?php if ( $original_url && $options['variant_a_page_id'] > 0 && $options['variant_b_page_id'] > 0 ) : ?>
			<div class="lab-tool">
				<h3><?php esc_html_e( 'See a variant', 'landing-ab-test' ); ?></h3>
				<p class="description">
					<?php esc_html_e(
						'Opens the Original page as if you had been sent to the version you pick. Works only for you while logged in, and is not counted in the results.',
						'landing-ab-test'
					); ?>
				</p>
				<div class="lab-tool__row">
					<label for="lab-preview-variant">
						<?php esc_html_e( 'Variant:', 'landing-ab-test' ); ?>
					</label>
					<select id="lab-preview-variant">
						<option value=""><?php esc_html_e( 'Select a version', 'landing-ab-test' ); ?></option>
						<option value="a"><?php esc_html_e( 'Variant A', 'landing-ab-test' ); ?></option>
						<option value="b"><?php esc_html_e( 'Variant B', 'landing-ab-test' ); ?></option>
					</select>
					<a
						id="lab-preview-variant-link"
						class="button disabled"
						href="#"
						target="_blank"
						rel="noopener"
						data-original-url="<?php echo esc_attr( $original_url ); ?>"
						aria-disabled="true"
					>
						<?php esc_html_e( 'Open preview ↗', 'landing-ab-test' ); ?>
					</a>
				</div>
			</div>

			<?php /* -------- Preview as a country (geo mode) -------- */ ?>
			<div class="lab-tool">
				<h3><?php esc_html_e( 'See the page as a visitor from…', 'landing-ab-test' ); ?></h3>
				<p class="description">
					<?php esc_html_e(
						'When splitting by country: opens the Original page as if you were visiting from the country you pick. Works only for you while logged in, and is not counted in the results.',
						'landing-ab-test'
					); ?>
				</p>
				<div class="lab-tool__row">
					<label for="lab-preview-country">
						<?php esc_html_e( 'Country:', 'landing-ab-test' ); ?>
					</label>
					<select id="lab-preview-country">
						<option value=""><?php esc_html_e( 'Select a country', 'landing-ab-test' ); ?></option>
						<?php foreach ( $country_list as $code => $name ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>">
								<?php echo esc_html( $name . ' (' . $code . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a
						id="lab-preview-country-link"
						class="button disabled"
						href="#"
						target="_blank"
						rel="noopener"
						data-original-url="<?php echo esc_attr( $original_url ); ?>"
						aria-disabled="true"
					>
						<?php esc_html_e( 'Open preview ↗', 'landing-ab-test' ); ?>
					</a>
				</div>
			</div>
		<?php endif; ?>

	</div>

</div>
