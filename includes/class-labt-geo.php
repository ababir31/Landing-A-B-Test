<?php
/**
 * GeoIP lookup helper for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class does
 * -----------------------------------------------------------------------------
 *  Two things, and only two things:
 *    1. Figure out the visitor's IP address from request headers.
 *    2. Look that IP up in the country database (DB-IP "IP to Country Lite",
 *       CC BY 4.0, bundled; optionally refreshed monthly) to get a
 *       2-letter ISO country code (e.g. "US", "IN"). The file is in the
 *       .mmdb format and read with the MaxMind DB reader library.
 *       Behind Cloudflare, Cloudflare's own country header is used first.
 *
 *  The class is stateless static — there is nothing to instantiate. The
 *  Redirector calls LABT_Geo::get_client_ip() and LABT_Geo::lookup_country()
 *  on each page load when the admin has selected the "geo" strategy.
 *
 * -----------------------------------------------------------------------------
 *  Why no hooks here
 * -----------------------------------------------------------------------------
 *  This is a pure helper. Keeping WordPress hooks out of it means the code
 *  is easy to unit test (just call a function with an IP string) and easy
 *  to reuse from other plugins/tools.
 *
 * -----------------------------------------------------------------------------
 *  Trusted-proxy model (added in Phase 4)
 * -----------------------------------------------------------------------------
 *  get_client_ip() accepts a mode string that tells it which header, if
 *  any, carries the real client IP:
 *
 *     'direct'          — no proxy; use REMOTE_ADDR only (default)
 *     'cloudflare'      — read HTTP_CF_CONNECTING_IP, else REMOTE_ADDR
 *     'x_real_ip'       — read HTTP_X_REAL_IP,        else REMOTE_ADDR
 *     'x_forwarded_for' — read HTTP_X_FORWARDED_FOR (left-most), else REMOTE_ADDR
 *
 *  REMOTE_ADDR is used as the fallback in every mode because it comes
 *  from the TCP layer (set by the kernel) and cannot be spoofed via an
 *  HTTP header.
 *
 *  SECURITY NOTE: enabling a proxy mode implicitly says "I trust this
 *  header". If an attacker can reach the origin server directly, bypassing
 *  the proxy, they can still forge the header. The admin is responsible
 *  for ensuring only the proxy can reach the origin (firewall rules,
 *  Cloudflare's "Authenticated Origin Pulls", etc.).
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Visitor IP and country lookup. See the file header for details.
 */
class LABT_Geo {

	/**
	 * Path to the bundled DB-IP country database, relative to the plugin root.
	 * Licence: CC BY 4.0, credit "IP geolocation by DB-IP" (see
	 * vendor/dbip-country-lite-LICENSE.txt).
	 *
	 * The .mmdb file is committed to the repo intentionally — it's the whole
	 * point of shipping a self-contained geo targeting feature without
	 * requiring an external service call (which would fail WP directory
	 * guideline #7 about external tracking without consent).
	 */
	const DB_RELATIVE_PATH = 'vendor/dbip-country-lite.mmdb';

	/**
	 * Cached MaxMind DB reader instance.
	 *
	 * The Reader memory-maps the .mmdb file, which is comparatively expensive
	 * to do on every request. We keep a single instance for the entire PHP
	 * process so repeated lookups (should never happen in practice, but just
	 * in case) are cheap.
	 *
	 * @var \MaxMind\Db\Reader|null
	 */
	private static $reader = null;

	/**
	 * File the cached reader was opened from.
	 *
	 * @var string
	 */
	private static $reader_path = '';

	/**
	 * Memoised false flag so we only attempt Reader construction once per
	 * request. If the first attempt failed (missing lib, missing file,
	 * corrupt db), later calls short-circuit without retrying.
	 *
	 * @var bool
	 */
	private static $reader_tried = false;

	/**
	 * Mapping from trusted-proxy mode → the $_SERVER key we should read.
	 *
	 * 'direct' is intentionally absent: that mode skips header reading
	 * entirely and uses REMOTE_ADDR, so there's no header to look up.
	 */
	const PROXY_HEADER_MAP = array(
		'cloudflare'      => 'HTTP_CF_CONNECTING_IP',
		'x_real_ip'       => 'HTTP_X_REAL_IP',
		'x_forwarded_for' => 'HTTP_X_FORWARDED_FOR',
	);

	/**
	 * Returns the visitor's IP address as a validated string.
	 *
	 * Behaviour per trusted_mode:
	 *
	 *   'direct'           – skip all headers; use REMOTE_ADDR.
	 *   'cloudflare' / …   – try the configured header, else REMOTE_ADDR.
	 *   unknown value      – treated as 'direct' (defensive).
	 *
	 * REMOTE_ADDR is always the ultimate fallback: it's set by the TCP
	 * stack from the actual peer address and cannot be spoofed by an
	 * HTTP client.
	 *
	 * If NO usable IP is found (impossible in practice, but defensive),
	 * we return loopback. The database lookup for 127.0.0.1 misses, which
	 * the redirector interprets as "unknown country, serve original" —
	 * a safe default.
	 *
	 * @param string $trusted_mode One of: 'direct', 'cloudflare',
	 *                             'x_real_ip', 'x_forwarded_for'.
	 *                             Any other value is treated as 'direct'.
	 * @return string IPv4 or IPv6 address.
	 */
	public static function get_client_ip( $trusted_mode = 'direct' ) {
		// If the admin picked a specific proxy header, try that first.
		// We DON'T walk other headers as a fallback — the whole point of
		// the setting is to limit what the plugin trusts.
		if ( isset( self::PROXY_HEADER_MAP[ $trusted_mode ] ) ) {
			$ip = self::read_ip_header( self::PROXY_HEADER_MAP[ $trusted_mode ] );
			if ( '' !== $ip ) {
				return $ip;
			}
			// Configured header was absent or invalid — fall through to
			// REMOTE_ADDR. In production this probably means the request
			// didn't actually come through the configured proxy (either
			// misconfiguration or someone hitting the origin directly).
		}

		// REMOTE_ADDR is the TCP peer. Always safe to use; never spoofable.
		$ip = self::read_ip_header( 'REMOTE_ADDR' );
		return '' !== $ip ? $ip : '127.0.0.1';
	}

	/**
	 * Reads one $_SERVER header, sanitizes, and validates as an IP.
	 *
	 * Handles the X-Forwarded-For "chain" quirk: that header can contain
	 * `client, proxy1, proxy2` and the left-most entry is the original
	 * client. All other headers we care about carry a single address.
	 *
	 * @param string $key $_SERVER key to read.
	 * @return string Validated IP, or '' if missing/invalid.
	 */
	private static function read_ip_header( $key ) {
		if ( empty( $_SERVER[ $key ] ) ) {
			return '';
		}

		// wp_unslash() reverses the magic-quotes-style escaping WordPress
		// applies to superglobals. ALWAYS do this before reading values
		// from $_SERVER / $_POST / $_GET / $_COOKIE / $_REQUEST.
		$value = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );

		if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
			$parts = explode( ',', $value );
			$value = trim( $parts[0] );
		}

		// FILTER_VALIDATE_IP accepts both IPv4 and IPv6 and rejects
		// obvious garbage. We don't restrict to public ranges here — the
		// The database lookup will naturally miss private/reserved ranges.
		return filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * The visitor's country: Cloudflare's header when the site is behind
	 * Cloudflare, otherwise the IP looked up in the country database.
	 *
	 * @param string $trusted_mode Proxy mode from the settings.
	 * @return string ISO code (e.g. "US"), or '' when unknown.
	 */
	public static function resolve_country( $trusted_mode = 'direct' ) {
		$from_cloudflare = self::country_from_cloudflare( $trusted_mode );
		if ( '' !== $from_cloudflare ) {
			return $from_cloudflare;
		}
		return self::lookup_country( self::get_client_ip( $trusted_mode ) );
	}

	/**
	 * Country Cloudflare already worked out (CF-IPCountry header).
	 *
	 * Trusted only when the site owner chose "Through Cloudflare" — on any
	 * other site a visitor could send this header to fake their country.
	 * Cloudflare's special values XX (unknown) and T1 (Tor) are ignored,
	 * and so is anything that isn't two capital letters.
	 *
	 * @param string $trusted_mode Proxy mode from the settings.
	 * @return string ISO code or ''.
	 */
	public static function country_from_cloudflare( $trusted_mode ) {
		if ( 'cloudflare' !== $trusted_mode || empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			return '';
		}
		$code = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) );
		if ( ! preg_match( '/^[A-Z]{2}$/', $code ) || in_array( $code, array( 'XX', 'T1' ), true ) ) {
			return '';
		}
		return $code;
	}

	/**
	 * Returns the ISO 3166-1 alpha-2 country code for the given IP.
	 *
	 * Returns an empty string on any kind of failure. The empty return is
	 * intentional: the redirector uses it as a sentinel for "unknown country,
	 * serve the Original page", so we don't want to throw up to the caller.
	 *
	 * Reasons this can return '':
	 *   - MaxMind DB reader not loaded (vendor/autoload.php not found)
	 *   - .mmdb file missing (someone stripped vendor/ from the plugin)
	 *   - IP is in a private/reserved range (no record in the database)
	 *   - Database corrupt / read error
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return string ISO code (e.g. "US"), or '' on failure.
	 */
	public static function lookup_country( $ip ) {
		$reader = self::get_reader();
		if ( null === $reader ) {
			return '';
		}

		return self::country_in( $reader, $ip );
	}

	/**
	 * Looks up one IP in an open database.
	 *
	 * Any failure (not a valid IP, no record for it, a damaged file) gives
	 * '': the caller reads that as "unknown country, serve the Original".
	 *
	 * @param \MaxMind\Db\Reader $reader Open database.
	 * @param string             $ip     IPv4 or IPv6 address.
	 * @return string ISO code (e.g. "US"), or ''.
	 */
	public static function country_in( $reader, $ip ) {
		try {
			$record = $reader->get( (string) $ip );
		} catch ( \Exception $e ) {
			return '';
		}
		return ( is_array( $record ) && isset( $record['country']['iso_code'] ) ) ? (string) $record['country']['iso_code'] : '';
	}

	/**
	 * Facts about the country database in use (Settings status line).
	 *
	 * @return array{available: bool, built: int|null, source: string}
	 *         source: 'downloaded' (monthly DB-IP update), 'bundled', or ''.
	 */
	public static function database_info() {
		$reader = self::get_reader();
		if ( ! $reader ) {
			return array(
				'available' => false,
				'built'     => null,
				'source'    => '',
			);
		}
		$built = null;
		try {
			$meta  = $reader->metadata();
			$built = isset( $meta->buildEpoch ) ? (int) $meta->buildEpoch : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- library property.
		} catch ( \Exception $e ) {
			$built = null;
		}
		$source = ( LABT_PLUGIN_DIR . self::DB_RELATIVE_PATH === self::$reader_path ) ? 'bundled' : 'downloaded';
		return array(
			'available' => true,
			'built'     => $built,
			'source'    => $source,
		);
	}

	/**
	 * Database files to try, preferred first.
	 *
	 * @return string[]
	 */
	public static function database_paths() {
		$paths = array();
		if ( class_exists( 'LABT_GeoIP_Updater' ) ) {
			$downloaded = LABT_GeoIP_Updater::downloaded_path();
			if ( '' !== $downloaded ) {
				$paths[] = $downloaded;
			}
		}
		$bundled = LABT_PLUGIN_DIR . self::DB_RELATIVE_PATH;
		if ( file_exists( $bundled ) ) {
			$paths[] = $bundled;
		}
		/**
		 * Filters the country database files tried, in order.
		 *
		 * @param string[] $paths Absolute .mmdb paths.
		 */
		return (array) apply_filters( 'labt_geoip_database_paths', $paths );
	}

	/**
	 * Forget the cached reader (after a new database was installed, and in tests).
	 */
	public static function reset_reader() {
		self::$reader       = null;
		self::$reader_path  = '';
		self::$reader_tried = false;
	}

	/**
	 * Returns a cached MaxMind DB reader, or null if unavailable.
	 *
	 * We only attempt construction once per request. Subsequent calls hit
	 * the static cache.
	 *
	 * @return \MaxMind\Db\Reader|null
	 */
	private static function get_reader() {
		if ( self::$reader_tried ) {
			return self::$reader;
		}
		self::$reader_tried = true;

		// The library might not be installed if someone pulled the source
		// from GitHub without running `composer install` first.
		if ( ! class_exists( '\MaxMind\Db\Reader' ) ) {
			return null;
		}

		// Newest first: a database downloaded by the monthly update
		// (LABT_GeoIP_Updater), then the one bundled with the plugin.
		foreach ( self::database_paths() as $path ) {
			try {
				self::$reader      = new \MaxMind\Db\Reader( $path );
				self::$reader_path = $path;
				return self::$reader;
			} catch ( \Exception $e ) {
				self::$reader = null; // unreadable: try the next one.
			}
		}
		return null;
	}
}
