<?php
/**
 * Frontend variant redirector for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class does
 * -----------------------------------------------------------------------------
 *  Hooks `template_redirect` and, when the current request is the Original
 *  landing page of an active campaign, forwards the visitor to Variant A or
 *  Variant B using one of two strategies:
 *
 *     - "random"  →  50/50 coin flip, sticky for 30 days via a cookie
 *     - "geo"     →  country lookup (DB-IP database), matched against
 *                    the admin-configured country lists; falls back to
 *                    the Original page if the country isn't on either list
 *
 *  All cookie I/O lives here — the Settings class only calls
 *  delete_assignment_cookie() when the admin stops a campaign.
 *
 * -----------------------------------------------------------------------------
 *  Cookies this class writes
 * -----------------------------------------------------------------------------
 *  landing_ab_assign_<key>   - 'a.<16 hex>' - 30 days - A/B assignment + visitor ID
 *                              (legacy 'a' / 'b' still accepted)
 *  landing_ab_country_<key>  - ISO code     -  6 hours - cached geo lookup
 *
 *  <key> is the current campaign's cookie_key: "c<campaign id>" for tests
 *  created in 2.2+, so every new test starts with fresh visitors and old
 *  cookies are simply ignored. The test migrated from ≤ 2.1 keeps its old
 *  key (the Original page ID) so its visitors keep their variant.
 *
 * -----------------------------------------------------------------------------
 *  Redirect HTTP status
 * -----------------------------------------------------------------------------
 *  We always use 302 (temporary) and NEVER 301 (permanent). A permanent
 *  redirect would tell search engines the Original URL has been replaced,
 *  which:
 *    (a) breaks SEO when the admin eventually stops the campaign, and
 *    (b) makes the browser cache the redirect, so a user who was once
 *        bucketed into Variant A would be stuck even after we clear the
 *        cookie.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

class LABT_Redirector {

	// -------------------------------------------------------------------------
	//  Cookie configuration
	// -------------------------------------------------------------------------

	/** Prefix for the A/B sticky assignment cookie (suffixed by original id). */
	const COOKIE_PREFIX_ASSIGN = 'landing_ab_assign_';

	/** Prefix for the country cache cookie (suffixed by original id). */
	const COOKIE_PREFIX_GEO = 'landing_ab_country_';

	/** Lifetime of the A/B assignment cookie — 30 days in seconds. */
	const COOKIE_TTL_ASSIGN = 2592000; // 30 * 24 * 60 * 60

	/** Lifetime of the country cache cookie — 6 hours in seconds. */
	const COOKIE_TTL_GEO = 21600; // 6 * 60 * 60

	// -------------------------------------------------------------------------
	//  Hook registration
	// -------------------------------------------------------------------------

	/**
	 * Registers all hooks this class owns.
	 *
	 * Called once from LABT_Plugin::boot(). Keeps the hook list in one place
	 * so a maintainer can see at a glance what the redirector reacts to.
	 */
	public static function register_hooks() {
		// Priority 1: we want to run BEFORE anything that would start sending
		// output (and therefore headers), because wp_redirect() can only set
		// headers before the body begins.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_to_variant' ), 1 );

		// Note: we deliberately do NOT clear the assignment cookie on logout.
		// Doing so re-bucketed returning customers mid-test (log out → maybe
		// the other variant next time), which skews results.
	}

	// -------------------------------------------------------------------------
	//  Admin preview (Phase 6)
	// -------------------------------------------------------------------------
	//  Two query parameters, accepted ONLY for logged-in users who can
	//  manage_options. They let the admin preview a specific variant or
	//  pretend to be a visitor from a specific country, without having to
	//  flip VPNs or clear cookies.
	//
	//    ?lab_preview_variant=a|b    — force the chosen variant regardless
	//                                  of method / cookie / country.
	//    ?lab_preview_country=XX     — pretend the visitor's resolved
	//                                  country is XX (geo mode only).
	//
	//  Important properties:
	//    - No preview event is ever recorded in LABT_Analytics. This is
	//      testing traffic, not real traffic.
	//    - No cookies are set or read for previews. Each preview request
	//      starts from a clean slate.
	//    - Non-admin visitors can set the query args too — they're just
	//      ignored, because the helpers below gate on current_user_can().
	// -------------------------------------------------------------------------

	/**
	 * Returns 'a' / 'b' from ?lab_preview_variant, or '' when not applicable.
	 *
	 * @return string
	 */
	public static function get_admin_preview_variant() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		if ( empty( $_GET['lab_preview_variant'] ) ) {
			return '';
		}
		$value = strtolower( sanitize_text_field( wp_unslash( $_GET['lab_preview_variant'] ) ) );
		return ( 'a' === $value || 'b' === $value ) ? $value : '';
	}

	/**
	 * Returns an ISO 3166-1 alpha-2 country code from ?lab_preview_country,
	 * or '' when not applicable.
	 *
	 * @return string
	 */
	public static function get_admin_preview_country() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		if ( empty( $_GET['lab_preview_country'] ) ) {
			return '';
		}
		$value = strtoupper( sanitize_text_field( wp_unslash( $_GET['lab_preview_country'] ) ) );
		// Must be exactly two ASCII letters.
		return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
	}

	// -------------------------------------------------------------------------
	//  Main entry point
	// -------------------------------------------------------------------------

	/**
	 * Decides whether the current request should be redirected to a variant,
	 * and if so, performs the redirect.
	 *
	 * Early returns (in order):
	 *   1. We're in wp-admin                    — never touch admin requests.
	 *   2. Campaign is not active               — nothing to do.
	 *   3. One of the three pages isn't set     — campaign isn't ready.
	 *   4. Not currently on the Original page   — no need to redirect.
	 *   5. Already on a variant page            — prevent redirect loops.
	 *
	 * After the guards, we pick a target via the configured strategy and
	 * fire a 302 to its permalink.
	 */
	public static function maybe_redirect_to_variant() {
		if ( is_admin() ) {
			return;
		}

		$options = LABT_Settings::get_options();
		if ( empty( $options['campaign_active'] ) ) {
			// No test running: maybe a finished test's winner is applied.
			self::maybe_redirect_to_winner();
			return;
		}

		$original_id = (int) $options['original_page_id'];
		$variant_a   = (int) $options['variant_a_page_id'];
		$variant_b   = (int) $options['variant_b_page_id'];

		// Note on original_id:
		//   >  0  = a real page ID
		//   == 0  = the site's home page (special-cased in the admin UI)
		//   <  0  = "unset" sentinel from the admin picker
		if ( $original_id < 0 || $variant_a <= 0 || $variant_b <= 0 ) {
			return;
		}

		// No campaign record yet (only possible for a moment while the
		// 2.2 upgrade runs) — nothing could be recorded, so don't test.
		if ( empty( $options['campaign_id'] ) ) {
			return;
		}

		// Are we on the original? Two shapes: a real page by ID, or the
		// front page when the admin picked "Home Page" (id = 0).
		//
		// Never call is_page( 0 ): WordPress treats an empty argument as
		// "any page", which used to redirect EVERY page on the site when
		// the Original was the Home Page.
		$is_on_original = ( $original_id > 0 ) ? is_page( $original_id ) : is_front_page();
		if ( ! $is_on_original ) {
			return;
		}

		// Safety net against infinite redirect loops: if somehow the
		// current page IS one of the variants (e.g. the admin changed the
		// Original to point at an existing variant), do nothing.
		if ( is_page( $variant_a ) || is_page( $variant_b ) ) {
			return;
		}

		// From here on the response depends on the visitor (cookie, country),
		// so it must never be stored by a page cache or CDN — whether we
		// redirect or serve the Original.
		self::prevent_caching();

		// Admin preview short-circuit #1 — force a specific variant.
		// Takes precedence over both strategies. No cookies, no analytics.
		$preview_variant = self::get_admin_preview_variant();
		if ( '' !== $preview_variant ) {
			$target_id  = ( 'a' === $preview_variant ) ? $variant_a : $variant_b;
			$target_url = self::build_target_url( $target_id );
			if ( $target_url ) {
				wp_redirect( $target_url, 302 );
				exit;
			}
			return;
		}

		// Dispatch to the chosen strategy.
		$target_id = ( 'geo' === $options['redirection_method'] )
			? self::choose_variant_by_geo( $options )
			: self::choose_variant_by_random( $original_id, $variant_a, $variant_b );

		// A target_id of 0 means "unlisted country in geo mode" — leave the
		// visitor on the Original page by returning without redirecting.
		if ( $target_id <= 0 ) {
			return;
		}

		$target_url = self::build_target_url( $target_id );
		if ( ! $target_url ) {
			return;
		}

		wp_redirect( $target_url, 302 );
		exit;
	}

	/**
	 * "Apply winner" mode: everyone on the Original goes to the winning
	 * page. Same 302 and query-string handling as a test, but no cookies
	 * and nothing recorded. Only called while no test is running.
	 */
	private static function maybe_redirect_to_winner() {
		$winner = LABT_Winner::get();
		if ( ! $winner ) {
			return;
		}
		$original_id = $winner['original_page_id'];
		$target_id   = $winner['target_page_id'];

		$is_on_original = ( $original_id > 0 ) ? is_page( $original_id ) : is_front_page();
		if ( ! $is_on_original || is_page( $target_id ) ) {
			return;
		}

		// A 302, not a 301: browsers cache 301s forever, which would make
		// the Original unreachable for returning visitors once this is
		// switched off.
		self::prevent_caching();
		$target_url = self::build_target_url( $target_id );
		if ( $target_url ) {
			wp_redirect( $target_url, 302 );
			exit;
		}
	}

	// -------------------------------------------------------------------------
	//  Redirect helpers
	// -------------------------------------------------------------------------

	/**
	 * Builds the redirect URL for a variant, carrying over the visitor's
	 * query string.
	 *
	 * Landing pages are usually reached from ads and emails, so the URL
	 * carries tracking parameters (utm_*, gclid, fbclid, ...). Dropping them
	 * breaks attribution in Google Ads / GA4 / Meta, so we pass the original
	 * query string through, minus:
	 *   - our own lab_preview_* parameters (admin testing only), and
	 *   - any key the variant's permalink already has. With "plain"
	 *     permalinks the Original is ?page_id=2 and the variant ?page_id=7;
	 *     carrying page_id=2 over would send the visitor back → loop.
	 *
	 * The raw QUERY_STRING is used (not $_GET) so values keep their exact
	 * original encoding. wp_redirect() sanitizes the final Location header.
	 *
	 * @param int $target_id Variant page ID.
	 * @return string|false Absolute URL, or false if the page has no permalink.
	 */
	private static function build_target_url( $target_id ) {
		$url = get_permalink( $target_id );
		if ( ! $url ) {
			return false;
		}

		$raw = isset( $_SERVER['QUERY_STRING'] )
			? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through wp_redirect()'s sanitizer.
			: '';
		if ( '' === $raw ) {
			return $url;
		}

		$target_query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$taken        = array();
		foreach ( explode( '&', $target_query ) as $pair ) {
			if ( '' !== $pair ) {
				$taken[ self::query_key( $pair ) ] = true;
			}
		}

		$keep = array();
		foreach ( explode( '&', $raw ) as $pair ) {
			$key = self::query_key( $pair );
			if ( '' === $key || isset( $taken[ $key ] ) || 0 === strpos( $key, 'lab_preview_' ) ) {
				continue;
			}
			$keep[] = $pair;
		}

		if ( ! $keep ) {
			return $url;
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . implode( '&', $keep );
	}

	/**
	 * Returns the decoded key of one "key=value" query-string pair.
	 * Array keys like "a[0]" are reduced to "a".
	 *
	 * @param string $pair Raw pair from a query string.
	 * @return string
	 */
	private static function query_key( $pair ) {
		$key     = urldecode( (string) strtok( $pair, '=' ) );
		$bracket = strpos( $key, '[' );
		return ( false === $bracket ) ? $key : substr( $key, 0, $bracket );
	}

	/**
	 * Marks the current response as uncacheable.
	 *
	 * DONOTCACHEPAGE is the de-facto signal honoured by WP Rocket,
	 * W3 Total Cache, WP Super Cache, LiteSpeed Cache and others.
	 * nocache_headers() sends Cache-Control: no-cache, no-store, private,
	 * which CDNs (Cloudflare, Fastly) and browsers respect.
	 *
	 * Note: if a cache serves the Original page BEFORE WordPress runs, this
	 * code never executes — the admin still has to exclude the page once
	 * (the Phase 5 dashboard will warn about that).
	 */
	private static function prevent_caching() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	// -------------------------------------------------------------------------
	//  Strategies
	// -------------------------------------------------------------------------

	/**
	 * Picks a variant using sticky 50/50 random assignment.
	 *
	 * Reads the assignment cookie. If missing (first visit) OR corrupt,
	 * flips a coin and writes a fresh cookie with a new visitor ID.
	 *
	 * @param int $original_id Original page ID (recorded with the event).
	 * @param int $variant_a   Variant A page ID.
	 * @param int $variant_b   Variant B page ID.
	 * @return int Target page ID (always one of $variant_a or $variant_b).
	 */
	private static function choose_variant_by_random( $original_id, $variant_a, $variant_b ) {
		$variant = self::get_assignment()['variant'];

		if ( '' === $variant ) {
			// wp_rand() is a cryptographically-seeded alternative to rand().
			$variant = ( 0 === wp_rand( 0, 1 ) ) ? 'a' : 'b';

			// Cookie FIRST: LABT_Analytics derives the visitor identity from
			// the visitor ID inside this cookie, so it must exist before we
			// record anything.
			self::write_assignment( $variant, self::new_visitor_id() );

			// Record the first-visit event. Repeat visits short-circuit above.
			LABT_Analytics::record_assignment( $original_id, $variant, null );
		}

		return ( 'a' === $variant ) ? $variant_a : $variant_b;
	}

	// -------------------------------------------------------------------------
	//  Assignment cookie: "<variant>.<visitor id>"
	// -------------------------------------------------------------------------
	//
	//  Format: "a.3f9c0d1e2b4a5c6d" — the variant letter, a dot, and a random
	//  16-hex visitor ID generated on the first assignment. The visitor ID is
	//  what analytics uses to tell visitors apart (hashed with the site salt),
	//  so two people on the same network with the same phone model are no
	//  longer merged into one.
	//
	//  Legacy format (≤ 2.0.2): just "a" or "b". Still accepted; those
	//  visitors keep the old IP + User-Agent identity until the cookie
	//  expires, so their assignment and conversion still match up.
	// -------------------------------------------------------------------------

	/**
	 * Parses an assignment cookie value.
	 *
	 * @param string $raw Cookie value.
	 * @return array{variant: string, visitor_id: string} Empty strings when invalid.
	 */
	public static function parse_assignment( $raw ) {
		if ( preg_match( '/^([ab])(?:\.([0-9a-f]{16}))?$/', (string) $raw, $m ) ) {
			return array(
				'variant'    => $m[1],
				'visitor_id' => isset( $m[2] ) ? $m[2] : '',
			);
		}
		return array( 'variant' => '', 'visitor_id' => '' );
	}

	/**
	 * The current campaign's cookie key (suffix of every visitor cookie).
	 *
	 * Falls back to the Original page ID for settings saved before 2.2
	 * that haven't been migrated yet.
	 *
	 * @return string
	 */
	public static function cookie_key() {
		$options = LABT_Settings::get_options();
		if ( ! empty( $options['cookie_key'] ) || ( isset( $options['cookie_key'] ) && '0' === (string) $options['cookie_key'] ) ) {
			return (string) $options['cookie_key'];
		}
		return (string) (int) $options['original_page_id'];
	}

	/**
	 * Reads and parses the visitor's assignment cookie.
	 *
	 * @param string|null $key Cookie key; null = the current campaign's.
	 * @return array{variant: string, visitor_id: string}
	 */
	public static function get_assignment( $key = null ) {
		$name = self::COOKIE_PREFIX_ASSIGN . ( null === $key ? self::cookie_key() : (string) $key );
		$raw  = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		return self::parse_assignment( $raw );
	}

	/**
	 * Writes the assignment cookie.
	 *
	 * @param string $variant    'a' or 'b'.
	 * @param string $visitor_id 16-hex visitor ID, or '' to keep the legacy format.
	 */
	private static function write_assignment( $variant, $visitor_id ) {
		$value = ( '' === $visitor_id ) ? $variant : $variant . '.' . $visitor_id;
		self::set_cookie( self::COOKIE_PREFIX_ASSIGN . self::cookie_key(), $value, self::COOKIE_TTL_ASSIGN );
	}

	/**
	 * Generates a random 16-hex-character visitor ID (64 bits).
	 *
	 * @return string
	 */
	private static function new_visitor_id() {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Picks a variant using the visitor's country.
	 *
	 * Caches the country code in a short-lived cookie to avoid hitting the
	 * .mmdb file on every single pageview. If the resolved country is not
	 * in either variant's list, returns 0 — the caller treats that as
	 * "serve the Original page".
	 *
	 * Known edge case: a country can be in BOTH Variant A's and Variant B's
	 * lists (the admin UI doesn't prevent this). We resolve the ambiguity
	 * by checking A first — "A wins ties". Phase 4 will add a save-time
	 * warning so the admin at least knows.
	 *
	 * @param array $options Full options array (already fetched by caller).
	 * @return int Target page ID, or 0 to mean "no redirect".
	 */
	private static function choose_variant_by_geo( array $options ) {
		$original_id    = (int) $options['original_page_id'];
		$country_cookie = self::COOKIE_PREFIX_GEO . self::cookie_key();

		// Track whether we JUST resolved the country in this request. The
		// analytics assignment is recorded only on this "first visit per
		// 6-hour geo cookie" moment — subsequent visits short-circuit here
		// and shouldn't log a new row.
		$country_just_resolved = false;

		// --- Resolve $country_code via one of three sources ---
		$preview_country = self::get_admin_preview_country();
		if ( '' !== $preview_country ) {
			// Admin preview short-circuit — pretend the visitor is from
			// this country. No cookies, no database lookup, no analytics.
			$country_code = $preview_country;
		} else {
			$country_code = isset( $_COOKIE[ $country_cookie ] )
				? sanitize_text_field( wp_unslash( $_COOKIE[ $country_cookie ] ) )
				: '';

			// Only trust a well-formed ISO code. Anything else (edited by
			// hand, truncated, from an old plugin version) is treated as
			// "no cached country" and resolved again from the IP.
			if ( ! preg_match( '/^[A-Z]{2}$/', $country_code ) ) {
				$country_code = '';
			}

			if ( '' === $country_code ) {
				// The admin's trusted-proxy mode controls which header,
				// if any, get_client_ip() is allowed to read. Default is
				// 'direct' when the option isn't set (upgrades from < 1.3.0).
				$trusted_mode = isset( $options['trusted_proxy_header'] )
					? (string) $options['trusted_proxy_header']
					: 'direct';

				$country_code = LABT_Geo::resolve_country( $trusted_mode );
				if ( '' === $country_code ) {
					// Lookup failed entirely — no caching, no redirect. We don't
					// want to cache a "failed" result, because a transient DB
					// read error shouldn't disable geo targeting for 6 hours.
					// Counted as an Original ('o') visitor with no country, so
					// the admin can see how many visitors couldn't be located.
					LABT_Analytics::record_assignment( $original_id, 'o', null );
					return 0;
				}
				self::set_cookie( $country_cookie, $country_code, self::COOKIE_TTL_GEO );
				$country_just_resolved = true;
			}
		}

		// --- Resolve the variant from $country_code ---
		// Strict comparison matters: in_array() with loose comparison can
		// match "0" against 0 in exotic cases, causing false positives.
		$target_id = 0;
		$variant   = '';
		if ( in_array( $country_code, $options['variant_a_countries'], true ) ) {
			$target_id = (int) $options['variant_a_page_id'];
			$variant   = 'a';
		} elseif ( in_array( $country_code, $options['variant_b_countries'], true ) ) {
			$target_id = (int) $options['variant_b_page_id'];
			$variant   = 'b';
		}

		// Remember which variant this visitor was sent to, in the same
		// cookie Random mode uses. The [landing_ab_conversion] shortcode
		// reads ONLY this cookie, so without it Geo campaigns could never
		// record a conversion. Skipped in admin preview (no cookies there).
		//
		// This happens BEFORE recording the assignment: the visitor ID in
		// this cookie is the visitor's analytics identity.
		if ( '' !== $variant && '' === $preview_country ) {
			$current = self::get_assignment();
			if ( $current['variant'] !== $variant ) {
				$visitor_id = ( '' !== $current['visitor_id'] ) ? $current['visitor_id'] : self::new_visitor_id();
				self::write_assignment( $variant, $visitor_id );
			}
		}

		// Record the assignment only on the first resolution for this
		// visitor's 6-hour geo cookie window. LABT_Analytics also dedupes
		// by visitor identity so repeated expiries of the geo cookie for
		// the same browser still produce a single row per campaign.
		//
		// Note: preview requests always land here with
		// $country_just_resolved === false, so we never log them.
		//
		// A country on neither list is recorded as 'o' (stayed on the
		// Original), so the dashboard can show how much traffic the test
		// leaves out.
		if ( $country_just_resolved ) {
			LABT_Analytics::record_assignment( $original_id, '' !== $variant ? $variant : 'o', $country_code );
		}

		// $target_id === 0 means "country not on either list" — the caller
		// interprets that as "serve the Original page".
		return $target_id;
	}

	// -------------------------------------------------------------------------
	//  Public cookie API (used by the Settings class)
	// -------------------------------------------------------------------------

	/**
	 * Deletes the A/B assignment cookie for a campaign from the caller's
	 * browser. Called from LABT_Settings when the admin stops a test.
	 *
	 * @param string $key Campaign cookie key.
	 */
	public static function delete_assignment_cookie( $key ) {
		self::delete_cookie( self::COOKIE_PREFIX_ASSIGN . (string) $key );
	}

	/**
	 * Deletes ALL cookies this plugin writes for a given campaign, from
	 * the caller's browser. Used by the "Reset my cookies" admin tool so
	 * an admin can re-test a campaign from a clean slate without opening
	 * a private window.
	 *
	 * The three cookies cleared:
	 *   - landing_ab_assign_<key>     (sticky A/B assignment, 30d)
	 *   - landing_ab_country_<key>    (cached country lookup, 6h)
	 *   - landing_ab_converted_<key>  (conversion dedup, 1h)
	 *
	 * @param string $key Campaign cookie key.
	 */
	public static function delete_all_cookies_for_campaign( $key ) {
		$key = (string) $key;
		self::delete_cookie( self::COOKIE_PREFIX_ASSIGN . $key );
		self::delete_cookie( self::COOKIE_PREFIX_GEO . $key );
		self::delete_cookie( LABT_Analytics::COOKIE_PREFIX_CONVERTED . $key );
	}

	// -------------------------------------------------------------------------
	//  Low-level cookie helpers
	// -------------------------------------------------------------------------

	/**
	 * Writes a cookie with our standard security flags.
	 *
	 * The flags we always set:
	 *   - secure    = true on HTTPS (don't leak the cookie over HTTP)
	 *   - httponly  = true (JS cannot read the cookie — mitigates XSS theft)
	 *   - samesite  = Lax (sent on top-level navigations, blocks CSRF subtly)
	 *
	 * We also mirror the value into $_COOKIE so later code in the SAME
	 * request can read it back. (By default PHP only exposes freshly-set
	 * cookies on the next request.)
	 *
	 * The PHP 7.3+ array signature of setcookie() lets us pass "samesite";
	 * on older PHP we fall back to the positional form without samesite.
	 * The plugin requires PHP 7.3 anyway (see plugin header), so this is
	 * really belt-and-braces.
	 *
	 * PUBLIC on purpose: LABT_Analytics uses this to write the conversion
	 * dedup cookie, and there's no benefit to duplicating ~20 lines of
	 * cookie flags across two classes.
	 *
	 * @param string $name  Cookie name.
	 * @param string $value Cookie value.
	 * @param int    $ttl   Lifetime in seconds from "now". Pass a negative
	 *                      value to expire the cookie (see delete_cookie).
	 */
	public static function set_cookie( $name, $value, $ttl ) {
		$args = array(
			'expires'  => time() + (int) $ttl,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);

		if ( PHP_VERSION_ID >= 70300 ) {
			setcookie( $name, $value, $args );
		} else {
			setcookie(
				$name,
				$value,
				$args['expires'],
				$args['path'],
				$args['domain'],
				$args['secure'],
				$args['httponly']
			);
		}

		// Mirror into $_COOKIE so downstream code in THIS request can read it.
		$_COOKIE[ $name ] = $value;
	}

	/**
	 * Deletes a cookie by writing one with an expiry in the past.
	 *
	 * HTTP cookies cannot be "deleted" directly — the canonical way is to
	 * send one with the same name and an expiry well before "now". The
	 * browser then drops it.
	 *
	 * @param string $name Cookie name.
	 */
	private static function delete_cookie( $name ) {
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return;
		}
		// -3600 = expired an hour ago.
		self::set_cookie( $name, '', -3600 );
		unset( $_COOKIE[ $name ] );
	}
}
