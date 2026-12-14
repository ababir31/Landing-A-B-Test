<?php
/**
 * Search-engine hygiene while a test runs.
 *
 * -----------------------------------------------------------------------------
 *  What and why
 * -----------------------------------------------------------------------------
 *  During a test, Variant A and Variant B are near-copies of the Original.
 *  Google's guidance for A/B tests with redirects: use temporary (302)
 *  redirects — the redirector already does — and put
 *  <link rel="canonical"> on the variants pointing at the Original, so the
 *  variants are not indexed as duplicates and the Original keeps its
 *  ranking.
 *
 *  We never print a second canonical tag. Instead we change the URL in the
 *  tag that is already printed:
 *    - WordPress core         get_canonical_url        (rel_canonical())
 *    - Yoast SEO              wpseo_canonical
 *    - Rank Math              rank_math/frontend/canonical
 *    - All in One SEO         aioseo_canonical_url
 *    - The SEO Framework      the_seo_framework_rel_canonical_output
 *  (SEOPress has no documented canonical filter we could confirm; with it
 *  active, set the variants' canonical in SEOPress itself.)
 *
 *  Only while a test is running, and only on the two variant pages.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Points the canonical URL of variant pages at the Original. See the file header for details.
 */
class LABT_SEO {

	/**
	 * Registers the filters.
	 */
	public static function register_hooks() {
		add_filter( 'get_canonical_url', array( __CLASS__, 'filter_core_canonical' ), 20, 2 );
		add_filter( 'wpseo_canonical', array( __CLASS__, 'filter_url' ), 20 );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'filter_url' ), 20 );
		add_filter( 'aioseo_canonical_url', array( __CLASS__, 'filter_url' ), 20 );
		add_filter( 'the_seo_framework_rel_canonical_output', array( __CLASS__, 'filter_url' ), 20 );
	}

	/**
	 * Canonical URL the current request should use, or '' to leave it alone.
	 *
	 * @param int|null $post_id Post being asked about (core passes it);
	 *                          null = the main query's page.
	 * @return string
	 */
	public static function canonical_for( $post_id = null ) {
		$options = LABT_Settings::get_options();
		if ( empty( $options['campaign_active'] ) ) {
			return '';
		}
		$variants = array_filter( array( (int) $options['variant_a_page_id'], (int) $options['variant_b_page_id'] ) );
		if ( ! $variants ) {
			return '';
		}

		$on_variant = ( null === $post_id )
			? is_page( $variants )
			: in_array( (int) $post_id, $variants, true );
		if ( ! $on_variant ) {
			return '';
		}

		$url = LABT_Settings::original_url( $options );
		return $url ? $url : '';
	}

	/**
	 * WordPress core: get_canonical_url( $url, $post ).
	 *
	 * @param string  $url  Canonical URL.
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function filter_core_canonical( $url, $post = null ) {
		$id       = ( $post && isset( $post->ID ) ) ? (int) $post->ID : null;
		$override = self::canonical_for( $id );
		return '' !== $override ? $override : $url;
	}

	/**
	 * SEO plugins that filter the bare URL.
	 *
	 * @param string $url Canonical URL.
	 * @return string
	 */
	public static function filter_url( $url ) {
		$override = self::canonical_for();
		return '' !== $override ? $override : $url;
	}
}
