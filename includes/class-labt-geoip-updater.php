<?php
/**
 * Keeps the country database fresh with DB-IP's free monthly release.
 *
 * -----------------------------------------------------------------------------
 *  Source and licence
 * -----------------------------------------------------------------------------
 *  "IP to Country Lite" by DB-IP (https://db-ip.com), CC BY 4.0 — free to
 *  bundle and redistribute with credit to DB-IP. A copy ships in
 *  vendor/dbip-country-lite.mmdb; DB-IP publishes a new one each month at
 *
 *      https://download.db-ip.com/free/dbip-country-lite-YYYY-MM.mmdb.gz
 *
 *  No account or key is needed.
 *
 * -----------------------------------------------------------------------------
 *  Opt-in only
 * -----------------------------------------------------------------------------
 *  Nothing is downloaded until the admin ticks "Keep it up to date" (Test
 *  Setup → step 2 → Country database). Then a weekly WP-Cron check (and the
 *  "check now" button) does:
 *
 *    1. Work out the newest release that could exist: this month, or last
 *       month when this month's isn't published yet (HTTP 404).
 *       Skip releases that are not newer than the database in use, so a
 *       site downloads at most one file a month.
 *    2. GET it over HTTPS, gunzip it (gzip's own CRC catches damage).
 *    3. Open it with the reader: must be a *Country* database and answer a
 *       known address with a two-letter code.
 *    4. Move it into  wp-content/uploads/labt-geoip/dbip-country-lite.mmdb
 *       in one rename, so a half-written file is never read.
 *
 *  Any failure keeps the database already in use; the bundled file is the
 *  last fallback (LABT_Geo::database_paths()).
 *
 *  Option landing_ab_test_geoip (not autoloaded):
 *    enabled, last_check, last_error, installed_at, installed_release (YYYY-MM).
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Optional monthly download of the DB-IP country database. See the file header for details.
 */
class LABT_GeoIP_Updater {

	/** Option holding the switch + status. */
	const OPTION = 'landing_ab_test_geoip';

	/** WP-Cron hook. */
	const CRON_HOOK = 'labt_geoip_update';

	/** Monthly release URL; %s = YYYY-MM. */
	const URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.mmdb.gz';

	/** Folder name under uploads. */
	const DIR = 'labt-geoip';

	/** File name. */
	const FILE = 'dbip-country-lite.mmdb';

	/** Largest download accepted (the file is ~4 MB gzipped). */
	const MAX_BYTES = 67108864;

	/**
	 * Replaceable HTTP GET for tests: function ( $url, array $args ) → array|WP_Error
	 * shaped like wp_remote_get().
	 *
	 * @var callable|null
	 */
	public static $http = null;

	/**
	 * Replaceable clock for tests (Unix time), null = time().
	 *
	 * @var int|null
	 */
	public static $now = null;

	/**
	 * Registers the cron hook.
	 */
	public static function register_hooks() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled' ) );
		// 'weekly' is built in since WordPress 5.4; add it for older sites.
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				if ( ! isset( $schedules['weekly'] ) ) {
					$schedules['weekly'] = array(
						'interval' => WEEK_IN_SECONDS,
						'display'  => 'Once Weekly',
					);
				}
				return $schedules;
			}
		);
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	/**
	 * Stored switch and status.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'enabled'           => false,
				'last_check'        => '',
				'last_error'        => '',
				'installed_at'      => '',
				'installed_release' => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Is "keep it up to date" switched on?
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return (bool) self::get()['enabled'];
	}

	/**
	 * Turns automatic updates on or off and (un)schedules the weekly check.
	 *
	 * @param bool $enabled Whether automatic updates are on.
	 */
	public static function set_enabled( $enabled ) {
		$s            = self::get();
		$s['enabled'] = (bool) $enabled;
		if ( ! $enabled ) {
			$s['last_error'] = '';
		}
		update_option( self::OPTION, $s, false );

		if ( $enabled ) {
			self::ensure_schedule();
		} else {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Puts the weekly check back when updates are on but nothing is
	 * scheduled. Deactivating the plugin clears the task while the switch
	 * stays on, so this runs again on activation (and on every save).
	 */
	public static function ensure_schedule() {
		if ( self::is_enabled() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( self::now() + HOUR_IN_SECONDS, 'weekly', self::CRON_HOOK );
		}
	}

	// -------------------------------------------------------------------------
	// Update
	// -------------------------------------------------------------------------

	/**
	 * WP-Cron entry point.
	 */
	public static function run_scheduled() {
		if ( self::is_enabled() ) {
			self::update_now();
		}
	}

	/**
	 * Downloads and installs DB-IP's newest release if it is newer than the
	 * database in use.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function update_now() {
		$result = self::download_and_install();

		$s               = self::get();
		$s['last_check'] = gmdate( 'Y-m-d H:i:s', self::now() );
		$s['last_error'] = $result['ok'] ? '' : $result['message'];
		if ( ! empty( $result['release'] ) ) {
			$s['installed_at']      = $s['last_check'];
			$s['installed_release'] = $result['release'];
			LABT_Geo::reset_reader(); // use the new file from now on.
		}
		update_option( self::OPTION, $s, false );
		unset( $result['release'] );
		return $result;
	}

	/**
	 * The work behind update_now().
	 *
	 * @return array{ok: bool, message: string, release?: string}
	 */
	private static function download_and_install() {
		if ( ! function_exists( 'gzdecode' ) ) {
			return self::fail( __( 'This server cannot unpack .gz files (PHP zlib extension missing).', 'landing-ab-test' ) );
		}

		$in_use     = self::release_in_use();
		$candidates = array_filter(
			self::candidate_releases(),
			static function ( $release ) use ( $in_use ) {
				return $release > $in_use; // 'YYYY-MM' strings compare in date order.
			}
		);
		if ( ! $candidates ) {
			return array(
				'ok'      => true,
				'message' => __( 'The country database is already the newest release.', 'landing-ab-test' ),
			);
		}

		$args = array(
			'timeout'             => 120,
			'limit_response_size' => self::MAX_BYTES,
		);
		foreach ( $candidates as $release ) {
			$response = self::$http ? call_user_func( self::$http, sprintf( self::URL, $release ), $args ) : wp_remote_get( sprintf( self::URL, $release ), $args );
			if ( is_wp_error( $response ) ) {
				/* translators: %s: error from the HTTP library */
				return self::fail( sprintf( __( 'Could not reach DB-IP: %s', 'landing-ab-test' ), $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 404 === $code ) {
				continue; // this month's release isn't out yet: try last month's.
			}
			if ( 200 !== $code ) {
				/* translators: %d: HTTP status code */
				return self::fail( sprintf( __( 'DB-IP answered with HTTP %d. Nothing was changed.', 'landing-ab-test' ), $code ) );
			}
			$error = self::install( (string) wp_remote_retrieve_body( $response ) );
			if ( '' !== $error ) {
				return self::fail( $error );
			}
			return array(
				'ok'      => true,
				/* translators: %s: month and year of the release */
				'message' => sprintf( __( 'The %s country database was downloaded and is now in use.', 'landing-ab-test' ), self::release_label( $release ) ),
				'release' => $release,
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'The country database is already the newest release.', 'landing-ab-test' ),
		);
	}

	/**
	 * Unpacks, checks and swaps in a downloaded .mmdb.gz.
	 *
	 * @param string $gz Gzipped database.
	 * @return string '' or error.
	 */
	private static function install( $gz ) {
		$mmdb = '' === $gz ? false : @gzdecode( $gz ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- returns false on damaged data.
		if ( false === $mmdb || '' === $mmdb ) {
			return __( 'The download was damaged and could not be unpacked. Nothing was changed.', 'landing-ab-test' );
		}
		$dir = self::directory();
		if ( '' === $dir ) {
			return __( 'Could not create the folder for the database in wp-content/uploads.', 'landing-ab-test' );
		}
		$tmp = $dir . '/tmp-' . wp_generate_password( 12, false ) . '.mmdb';
		file_put_contents( $tmp, $mmdb ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$error = self::validate( $tmp );
		if ( '' === $error && ! @rename( $tmp, $dir . '/' . self::FILE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			$error = __( 'Could not save the database in wp-content/uploads.', 'landing-ab-test' );
		}
		if ( '' !== $error ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		return $error;
	}

	/**
	 * Opens the file with the reader and checks it is a working country
	 * database.
	 *
	 * @param string $path .mmdb path.
	 * @return string '' or error.
	 */
	public static function validate( $path ) {
		if ( ! class_exists( '\MaxMind\Db\Reader' ) ) {
			return __( 'The GeoIP library is missing.', 'landing-ab-test' );
		}
		try {
			$reader = new \MaxMind\Db\Reader( $path );
			$type   = $reader->metadata()->databaseType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- library property.
			$code   = false === stripos( $type, 'Country' ) ? '' : LABT_Geo::country_in( $reader, '8.8.8.8' );
			$reader->close();
		} catch ( Exception $e ) {
			return __( 'The downloaded database could not be read. Nothing was changed.', 'landing-ab-test' );
		}
		if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return __( 'The download is not a working country database. Nothing was changed.', 'landing-ab-test' );
		}
		return '';
	}

	// -------------------------------------------------------------------------
	// Releases
	// -------------------------------------------------------------------------

	/**
	 * This month's and last month's release names, newest first.
	 *
	 * @return string[] e.g. array( '2027-01', '2026-12' )
	 */
	public static function candidate_releases() {
		$year  = (int) gmdate( 'Y', self::now() );
		$month = (int) gmdate( 'n', self::now() );
		$prev  = 1 === $month ? sprintf( '%04d-12', $year - 1 ) : sprintf( '%04d-%02d', $year, $month - 1 );
		return array( sprintf( '%04d-%02d', $year, $month ), $prev );
	}

	/**
	 * Release (YYYY-MM) of the newest database available on this site:
	 * the downloaded copy if there is one, else the bundled file.
	 *
	 * @return string '' when unknown.
	 */
	public static function release_in_use() {
		$bundled = self::release_of( LABT_PLUGIN_DIR . LABT_Geo::DB_RELATIVE_PATH );
		$s       = self::get();
		$mine    = '' !== self::downloaded_path() ? (string) $s['installed_release'] : '';
		return max( $bundled, $mine );
	}

	/**
	 * Release month of a database file, from its build date.
	 *
	 * @param string $path .mmdb path.
	 * @return string YYYY-MM or ''.
	 */
	private static function release_of( $path ) {
		if ( ! is_readable( $path ) || ! class_exists( '\MaxMind\Db\Reader' ) ) {
			return '';
		}
		try {
			$reader = new \MaxMind\Db\Reader( $path );
			$epoch  = (int) $reader->metadata()->buildEpoch; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- library property.
			$reader->close();
		} catch ( Exception $e ) {
			return '';
		}
		return $epoch > 0 ? gmdate( 'Y-m', $epoch ) : '';
	}

	/**
	 * "December 2026" for '2026-12'.
	 *
	 * @param string $release YYYY-MM.
	 * @return string
	 */
	public static function release_label( $release ) {
		$ts = strtotime( $release . '-01 00:00:00 UTC' );
		return $ts ? wp_date( 'F Y', $ts ) : $release;
	}

	// -------------------------------------------------------------------------
	// Paths
	// -------------------------------------------------------------------------

	/**
	 * Folder for the downloaded database (created on demand, with files
	 * that stop the web server from listing or serving it).
	 *
	 * @return string Absolute path, or '' when it can't be created.
	 */
	public static function directory() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		$dir = rtrim( $uploads['basedir'], '/\\' ) . '/' . self::DIR;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		// phpcs:enable
		return $dir;
	}

	/**
	 * Path of the downloaded database if there is one, else ''.
	 *
	 * @return string
	 */
	public static function downloaded_path() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return '';
		}
		$path = rtrim( $uploads['basedir'], '/\\' ) . '/' . self::DIR . '/' . self::FILE;
		return is_readable( $path ) ? $path : '';
	}

	/**
	 * Removes the downloaded database and its folder (uninstall).
	 */
	public static function delete_files() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}
		$dir = rtrim( $uploads['basedir'], '/\\' ) . '/' . self::DIR;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			$file = $dir . '/' . $name;
			if ( is_file( $file ) ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Current Unix time (replaceable in tests).
	 *
	 * @return int
	 */
	private static function now() {
		return null === self::$now ? time() : (int) self::$now;
	}

	/**
	 * Failure result.
	 *
	 * @param string $message Error for the admin.
	 * @return array{ok: bool, message: string}
	 */
	private static function fail( $message ) {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}
}
