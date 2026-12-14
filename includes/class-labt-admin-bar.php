<?php
/**
 * Admin-bar menu on the front end: tells an admin which version of the
 * test page they are looking at and links to the other one.
 *
 * Shown only to users who can manage the plugin, and only on the pages of
 * the running test (Original, Variant A, Variant B) or, when a winner is
 * applied, on its Original and winning page.
 *
 *     A/B test: Variant B
 *       ├ Preview Variant A          (Original URL + ?lab_preview_variant=a)
 *       ├ Preview Variant B
 *       ├ Results
 *       └ Test Setup
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Toolbar menu on the front end: test status and preview links for admins. See the file header for details.
 */
class LABT_Admin_Bar {

	/** Top-level node ID. */
	const NODE = 'landing-ab-test';

	/**
	 * Registers the hook.
	 */
	public static function register_hooks() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_menu' ), 100 );
	}

	/**
	 * Adds the test menu to the toolbar (admin_bar_menu callback).
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function add_menu( $bar ) {
		if ( is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( self::nodes() as $node ) {
			$bar->add_node( $node );
		}
	}

	/**
	 * Nodes for the page being viewed (empty = show nothing).
	 *
	 * @return array[] Arguments for WP_Admin_Bar::add_node().
	 */
	public static function nodes() {
		$options = LABT_Settings::get_options();

		if ( ! empty( $options['campaign_active'] ) ) {
			$original = (int) $options['original_page_id'];
			$pages    = array(
				'a' => (int) $options['variant_a_page_id'],
				'b' => (int) $options['variant_b_page_id'],
			);
			$where    = self::where( $original, $pages );
			if ( '' === $where ) {
				return array();
			}
			$labels = array(
				'original' => __( 'A/B test: Original page', 'landing-ab-test' ),
				'a'        => __( 'A/B test: Variant A', 'landing-ab-test' ),
				'b'        => __( 'A/B test: Variant B', 'landing-ab-test' ),
			);
			$base   = LABT_Settings::original_url( $options );
			$nodes  = array( self::top( $labels[ $where ], admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG_ANALYTICS ) ) );
			if ( $base ) {
				foreach ( array(
					'a' => 'A',
					'b' => 'B',
				) as $v => $letter ) {
					$nodes[] = self::child(
						'preview-' . $v,
						/* translators: %s: A or B */
						sprintf( __( 'Preview Variant %s', 'landing-ab-test' ), $letter ),
						add_query_arg( array( 'lab_preview_variant' => $v ), $base )
					);
				}
			}
			$nodes[] = self::child( 'results', __( 'Results', 'landing-ab-test' ), admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG_ANALYTICS ) );
			$nodes[] = self::child( 'settings', __( 'Test Setup', 'landing-ab-test' ), admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG ) );
			return $nodes;
		}

		$winner = LABT_Winner::get();
		if ( $winner ) {
			$where = self::where( $winner['original_page_id'], array( $winner['variant'] => $winner['target_page_id'] ) );
			if ( '' === $where ) {
				return array();
			}
			$history = LABT_History::url( array( 'campaign' => $winner['campaign_id'] ) );
			return array(
				self::top(
					/* translators: %s: A or B */
					sprintf( __( 'A/B winner in use: Variant %s', 'landing-ab-test' ), strtoupper( $winner['variant'] ) ),
					$history
				),
				self::child( 'winner', __( 'Everyone on the Original is sent here', 'landing-ab-test' ), $history ),
				self::child( 'settings', __( 'Test Setup', 'landing-ab-test' ), admin_url( 'admin.php?page=' . LABT_Settings::PAGE_SLUG ) ),
			);
		}

		return array();
	}

	/**
	 * Which test page is being viewed: 'original', 'a', 'b' or ''.
	 *
	 * @param int   $original Original page ID (0 = Home Page).
	 * @param array $pages    ['a' => id, 'b' => id] (either may be missing).
	 * @return string
	 */
	private static function where( $original, array $pages ) {
		foreach ( $pages as $v => $id ) {
			if ( $id > 0 && is_page( $id ) ) {
				return $v;
			}
		}
		// Never is_page( 0 ): an empty argument means "any page".
		$on_original = ( $original > 0 ) ? is_page( $original ) : is_front_page();
		return $on_original ? 'original' : '';
	}

	/**
	 * Top-level node.
	 *
	 * @param string $title Text.
	 * @param string $href  Link.
	 * @return array
	 */
	private static function top( $title, $href ) {
		return array(
			'id'    => self::NODE,
			'title' => '<span class="ab-icon dashicons dashicons-randomize" style="top:2px"></span>' . esc_html( $title ),
			'href'  => $href,
		);
	}

	/**
	 * Child node.
	 *
	 * @param string $id    Suffix.
	 * @param string $title Text.
	 * @param string $href  Link.
	 * @return array
	 */
	private static function child( $id, $title, $href ) {
		return array(
			'id'     => self::NODE . '-' . $id,
			'parent' => self::NODE,
			'title'  => esc_html( $title ),
			'href'   => $href,
		);
	}
}
