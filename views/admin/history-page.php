<?php
/**
 * History list: every test, newest first.
 *
 * Variables in scope (from LABT_History::render_page()):
 *
 *   @var array      $rows           [ ['campaign' => array, 'results' => array], ... ]
 *   @var bool       $show_archived  Whether archived tests are included.
 *   @var int        $archived_count Number of archived tests.
 *   @var int        $current_id     Campaign the Settings screen points at.
 *   @var array|null $notice_text    [text, type] flash message.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

$lab_cr = static function ( array $m ) {
	return ( $m['assignments'] > 0 ) ? number_format_i18n( $m['cr'], 2 ) . '%' : '-';
};
?>
<div class="wrap lab-history">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Test history', 'landing-ab-test' ); ?></h1>
	<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG ) ); ?>">
		<?php esc_html_e( 'Test Setup', 'landing-ab-test' ); ?>
	</a>
	<hr class="wp-header-end" />

	<?php if ( $notice_text ) : ?>
		<div class="notice notice-<?php echo esc_attr( $notice_text[1] ); ?> is-dismissible"><p><?php echo esc_html( $notice_text[0] ); ?></p></div>
	<?php endif; ?>

	<p class="lab-history__intro">
		<?php esc_html_e( 'Every test you have run, with the results it had when it stopped. Open a test to record the winner and your notes, duplicate it, or export its data.', 'landing-ab-test' ); ?>
	</p>

	<?php if ( $archived_count > 0 ) : ?>
		<p class="lab-history__filter">
			<?php if ( $show_archived ) : ?>
				<a href="<?php echo esc_url( LABT_History::url() ); ?>"><?php esc_html_e( 'Hide archived tests', 'landing-ab-test' ); ?></a>
			<?php else : ?>
				<a href="<?php echo esc_url( LABT_History::url( array( 'archived' => 1 ) ) ); ?>">
					<?php
					/* translators: %d: number of archived tests */
					printf( esc_html( _n( 'Show %d archived test', 'Show %d archived tests', $archived_count, 'landing-ab-test' ) ), (int) $archived_count );
					?>
				</a>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php if ( ! $rows ) : ?>
		<div class="lab-empty">
			<p><strong><?php esc_html_e( 'No tests yet.', 'landing-ab-test' ); ?></strong></p>
			<p>
				<?php esc_html_e( 'Set up your first test on the Test Setup screen. Once it runs, it will appear here with its results.', 'landing-ab-test' ); ?>
			</p>
			<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'Set up a test', 'landing-ab-test' ); ?></a></p>
		</div>
	<?php else : ?>
		<table class="widefat striped lab-history-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Test', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Pages', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Dates', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Visitors', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Conv. rate A', 'landing-ab-test' ); ?></th>
					<th scope="col" class="num"><?php esc_html_e( 'Conv. rate B', 'landing-ab-test' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Winner', 'landing-ab-test' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$c        = $row['campaign'];
					$r        = $row['results'];
					$badge    = LABT_History::status_badge( $c );
					$visitors = $r['a']['assignments'] + $r['b']['assignments'];
					$detail   = LABT_History::url( array( 'campaign' => $c['id'] ) );
					?>
					<tr>
						<td>
							<a class="lab-history__name" href="<?php echo esc_url( $detail ); ?>"><?php echo esc_html( $c['name'] ); ?></a>
							<span class="lab-status lab-status--<?php echo esc_attr( $badge[1] ); ?>"><?php echo esc_html( $badge[0] ); ?></span>
							<?php if ( LABT_Winner::is_applied( $c['id'] ) ) : ?>
								<span class="lab-history__current lab-history__applied"><?php esc_html_e( 'winner in use', 'landing-ab-test' ); ?></span>
							<?php endif; ?>
							<?php if ( (int) $c['id'] === $current_id ) : ?>
								<span class="lab-history__current"><?php esc_html_e( 'on Test Setup', 'landing-ab-test' ); ?></span>
							<?php endif; ?>
							<div class="lab-history__method">
								<?php echo esc_html( 'geo' === $c['method'] ? __( 'By country', 'landing-ab-test' ) : __( 'At random, 50/50', 'landing-ab-test' ) ); ?>
							</div>
						</td>
						<td class="lab-history__pages">
							<?php echo esc_html( LABT_History::page_title( $c['original_page_id'], true ) ); ?>
							<span aria-hidden="true">→</span>
							<span class="lab-history__variant lab-history__variant--a">A</span> <?php echo esc_html( LABT_History::page_title( $c['variant_a_page_id'] ) ); ?>
							<span class="lab-history__sep">/</span>
							<span class="lab-history__variant lab-history__variant--b">B</span> <?php echo esc_html( LABT_History::page_title( $c['variant_b_page_id'] ) ); ?>
						</td>
						<td><?php echo esc_html( LABT_History::date_range( $c ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $visitors ) ); ?></td>
						<td class="num<?php echo 'a' === $c['winner'] ? ' lab-history__win' : ''; ?>"><?php echo esc_html( $lab_cr( $r['a'] ) ); ?></td>
						<td class="num<?php echo 'b' === $c['winner'] ? ' lab-history__win' : ''; ?>"><?php echo esc_html( $lab_cr( $r['b'] ) ); ?></td>
						<td>
							<?php echo esc_html( LABT_History::winner_label( $c['winner'] ) ); ?>
							<?php if ( '' !== (string) $c['notes'] ) : ?>
								<div class="lab-history__notes" title="<?php echo esc_attr( $c['notes'] ); ?>"><?php echo esc_html( wp_trim_words( $c['notes'], 12 ) ); ?></div>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
