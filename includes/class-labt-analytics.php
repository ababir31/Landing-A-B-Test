<?php
/**
 * Analytics recorder + query layer for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this class owns
 * -----------------------------------------------------------------------------
 *   - Recording "assignment" events (visitor was first bucketed into A/B).
 *   - Recording "conversion" events (visitor hit the shortcode on a success page).
 *   - Computing per-campaign stats (visits, conversions, CR%) for the admin page.
 *   - Registering the [landing_ab_conversion] shortcode.
 *
 * -----------------------------------------------------------------------------
 *  Privacy model
 * -----------------------------------------------------------------------------
 *  No raw PII is stored. Each visitor is identified by:
 *
 *      visitor_hash = sha1( "vid|" + visitor_id + "|" + wp_salt('auth') )
 *
 *  visitor_id is a random 16-hex value created on first assignment and kept
 *  in the assignment cookie (see LABT_Redirector). It is per campaign and
 *  expires with the cookie (30 days). Visitors with a legacy "a"/"b" cookie
 *  from ≤ 2.0.2 keep the old identity, sha1( ip|user_agent|salt ), until
 *  that cookie expires.
 *
 *  wp_salt() mixes in the site's secret, so nothing in the table can be
 *  traced back to a cookie or IP address without it.
 *
 *  Bots (LABT_Analytics::is_bot(), filter `labt_is_bot`) are redirected
 *  like everyone else but never recorded.
 *
 * -----------------------------------------------------------------------------
 *  Dedup strategy
 * -----------------------------------------------------------------------------
 *  We dedup BOTH assignment and conversion events at insert time via a
 *  SELECT against (visitor_hash, campaign_id, event_type). The
 *  `visitor_campaign` index on the events table keeps that cheap.
 *
 *  For conversions, we also drop a short-lived cookie
 *  (landing_ab_converted_<id>) so a refresh of the thank-you page doesn't
 *  even hit the DB. The SELECT is still there as a defence-in-depth check
 *  for when the visitor has cleared cookies but still passed through the
 *  original sticky assignment.
 *
 * -----------------------------------------------------------------------------
 *  Failure handling
 * -----------------------------------------------------------------------------
 *  Nothing in this class may throw an uncaught exception — analytics
 *  failures must NOT affect the redirect pipeline. DB errors fall through
 *  silently. If the events table is missing, LABT_Activator::maybe_install()
 *  on the next admin pageview will recreate it.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

// Table names below are built from $wpdb->prefix (never from input) and
// interpolated; every value goes through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Records visits and conversions and builds the Analytics screen and CSV export. See the file header for details.
 */
class LABT_Analytics {

	/** Shortcode name. Changing this breaks admins' pages — DO NOT rename. */
	const SHORTCODE = 'landing_ab_conversion';

	/** Dedup cookie prefix (suffixed by the campaign cookie key). */
	const COOKIE_PREFIX_CONVERTED = 'landing_ab_converted_';

	/** TTL for the conversion dedup cookie — 1 hour in seconds. */
	const COOKIE_TTL_CONVERTED = 3600;

	/** Trend table: longer spans are grouped by week. */
	const MAX_DAILY_ROWS = 62;

	/**
	 * Registers the shortcode handler + CSV export admin-post handler.
	 *
	 * Called once from LABT_Plugin::boot(). Assignment recording is
	 * called directly from LABT_Redirector at the point of bucketing;
	 * it doesn't need a hook.
	 */
	public static function register_hooks() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_conversion_shortcode' ) );

		// CSV export: logged-in-only (we check manage_options too), posts
		// to admin-post.php with action=landing_ab_test_export_csv. The
		// export link in views/admin/analytics-page.php provides the nonce.
		add_action(
			'admin_post_landing_ab_test_export_csv',
			array( __CLASS__, 'handle_csv_export' )
		);
	}

	// -------------------------------------------------------------------------
	// Recording
	// -------------------------------------------------------------------------

	/**
	 * Records an "assignment" event.
	 *
	 * Called from LABT_Redirector the first time a visitor is bucketed
	 * into Variant A or B for a given campaign. Dedup inside the method
	 * guarantees at most one row per (visitor_hash, campaign_id).
	 *
	 * @param int         $original_id The original page ID (stored for reference).
	 * @param string      $variant     'a', 'b', or 'o' (geo visitor left on the Original).
	 * @param string|null $country     ISO country code (geo mode only); NULL for random.
	 */
	public static function record_assignment( $original_id, $variant, $country = null ) {
		self::record_event( 'assignment', (int) $original_id, (string) $variant, $country );
	}

	/**
	 * Records a "conversion" event.
	 *
	 * Called from the shortcode handler. Dedup inside the method
	 * guarantees at most one row per (visitor_hash, campaign_id)
	 * even across a very long time window — pair with the 1-hour dedup
	 * cookie to avoid the SELECT on page refreshes.
	 *
	 * @param int    $original_id Campaign scope (original page ID).
	 * @param string $variant     'a' or 'b'.
	 */
	public static function record_conversion( $original_id, $variant ) {
		self::record_event( 'conversion', (int) $original_id, (string) $variant, null );
	}

	/**
	 * Shared recorder for both event types.
	 *
	 * Handles:
	 *   - Variant normalisation ('a' / 'b' only; anything else is dropped).
	 *   - Dedup via visitor_hash + campaign + event_type.
	 *   - INSERT with explicit format codes so $wpdb uses prepared statements.
	 *   - Swallowing errors so a dead events table never breaks the redirect.
	 *
	 * @param string      $type        'assignment' or 'conversion'.
	 * @param int         $original_id Campaign scope.
	 * @param string      $variant     'a' or 'b'.
	 * @param string|null $country     ISO code or null.
	 */
	private static function record_event( $type, $original_id, $variant, $country ) {
		$variant = strtolower( $variant );
		$allowed = ( 'assignment' === $type ) ? array( 'a', 'b', 'o' ) : array( 'a', 'b' );
		if ( ! in_array( $variant, $allowed, true ) ) {
			return;
		}

		// Every event belongs to the current campaign (test run).
		$options     = LABT_Settings::get_options();
		$campaign_id = isset( $options['campaign_id'] ) ? (int) $options['campaign_id'] : 0;
		if ( $campaign_id <= 0 ) {
			return;
		}

		// Crawlers, link previewers and monitors are still redirected like
		// everyone else (Google asks that bots see what users see), but they
		// are not visitors, so they never enter the numbers.
		if ( self::is_bot() ) {
			return;
		}

		global $wpdb;
		$table = LABT_Activator::events_table();
		$hash  = self::visitor_hash();

		// A conversion only counts for a visitor we actually assigned in this
		// campaign. Without this, a stray assignment cookie (e.g. from before
		// stats were cleared) would add conversions with no matching visit.
		if ( 'conversion' === $type ) {
			$assigned = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM $table
					 WHERE event_type = 'assignment'
					   AND campaign_id = %d
					   AND visitor_hash = %s
					   AND variant IN ('a', 'b')
					 LIMIT 1",
					$campaign_id,
					$hash
				)
			);
			if ( ! $assigned ) {
				return;
			}
		}

		// Dedup: have we already recorded this visitor for this campaign+type?
		// LIMIT 1 keeps the SELECT fast — the `visitor_cmp` KEY covers
		// (visitor_hash, campaign_id).
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM $table
				 WHERE event_type = %s
				   AND campaign_id = %d
				   AND visitor_hash = %s
				 LIMIT 1",
				$type,
				$campaign_id,
				$hash
			)
		);

		if ( $exists ) {
			return;
		}

		// current_time('mysql', true) → UTC. We always store UTC so we can
		// safely compare rows across sites in different timezones (future
		// multi-site analytics) and let the admin page format in local time.
		$wpdb->insert(
			$table,
			array(
				'event_type'       => $type,
				'variant'          => $variant,
				'campaign_id'      => $campaign_id,
				'original_page_id' => $original_id,
				'visitor_hash'     => $hash,
				'country'          => empty( $country ) ? null : $country,
				'created_at'       => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	// -------------------------------------------------------------------------
	// Shortcode: [landing_ab_conversion]
	// -------------------------------------------------------------------------

	/**
	 * Shortcode handler — records a conversion event and renders nothing.
	 *
	 * Expected use: admin drops [landing_ab_conversion] on the thank-you
	 * or checkout-success page. When a bucketed visitor hits that page we
	 * record the conversion against whichever variant they were on.
	 *
	 * Fail-silent paths (shortcode returns ''):
	 *   - No active campaign (shortcode in use but nothing to record against).
	 *   - No assignment cookie (visitor never went through the redirect).
	 *   - Conversion dedup cookie is set (same visitor already counted in TTL).
	 *   - DB table missing.
	 *
	 * @param array $atts Shortcode attributes (unused; reserved for future).
	 * @return string Empty string — the shortcode produces no visible markup.
	 */
	public static function render_conversion_shortcode( $atts = array() ) {
		unset( $atts ); // currently no attributes; declared to match the WP signature.

		$options     = LABT_Settings::get_options();
		$original_id = (int) $options['original_page_id'];

		// Only a running test collects conversions. A stopped test's results
		// are frozen in its history record.
		if ( empty( $options['campaign_active'] ) ) {
			return '';
		}

		$variant = LABT_Redirector::get_assignment()['variant'];
		if ( '' === $variant ) {
			return ''; // never assigned, or cookie corrupt.
		}

		// Short-circuit the DB entirely if we already recorded this visitor
		// recently. Keeps a refreshed thank-you page cheap.
		$dedup_cookie = self::COOKIE_PREFIX_CONVERTED . LABT_Redirector::cookie_key();
		if ( isset( $_COOKIE[ $dedup_cookie ] ) ) {
			return '';
		}

		self::record_conversion( $original_id, $variant );

		// Set the 1-hour dedup cookie. Uses LABT_Redirector's cookie helper
		// so we inherit the same security flags (Secure / HttpOnly / Lax).
		LABT_Redirector::set_cookie( $dedup_cookie, $variant, self::COOKIE_TTL_CONVERTED );

		return '';
	}

	// -------------------------------------------------------------------------
	// Query: stats for the admin analytics page
	// -------------------------------------------------------------------------

	/**
	 * Returns per-variant stats for a campaign over a time window.
	 *
	 * The admin analytics page calls this once per view. Result shape:
	 *
	 *     [
	 *       'a' => [
	 *         'assignments' => 128,
	 *         'conversions' => 12,
	 *         'cr'          => 9.4,    // conversion rate as a percentage
	 *       ],
	 *       'b' => [ ... ],
	 *     ]
	 *
	 * Also returns 'o' => ['assignments' => n]: geo visitors whose country is
	 * on neither list (or couldn't be located) and who stayed on the Original.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $days        How far back to look. 0 = all time.
	 * @return array{a: array, b: array, o: array}
	 */
	public static function get_stats( $campaign_id, $days = 7 ) {
		global $wpdb;
		$table = LABT_Activator::events_table();

		// Build the date floor. Using gmdate() because we store UTC.
		$date_from = ( $days > 0 )
			? gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) )
			: '1970-01-01 00:00:00';

		// Cohort counting: take the visitors ASSIGNED inside the window, and
		// count how many of them converted (whenever that happened). Counting
		// conversions by their own date instead could show conversions from
		// visitors assigned before the window, i.e. a rate above 100%.
		//
		// Assignments and conversions are each unique per (visitor_hash,
		// campaign), so the LEFT JOIN matches at most one conversion per
		// visitor. The visitor_campaign index covers the join.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.variant AS variant,
				        COUNT(*) AS assignments,
				        COUNT(c.id) AS conversions
				 FROM $table a
				 LEFT JOIN $table c
				        ON c.visitor_hash = a.visitor_hash
				       AND c.campaign_id = a.campaign_id
				       AND c.event_type = 'conversion'
				 WHERE a.event_type = 'assignment'
				   AND a.campaign_id = %d
				   AND a.created_at >= %s
				 GROUP BY a.variant",
				(int) $campaign_id,
				$date_from
			),
			ARRAY_A
		);

		$stats = array(
			'a' => array(
				'assignments' => 0,
				'conversions' => 0,
				'cr'          => 0.0,
			),
			'b' => array(
				'assignments' => 0,
				'conversions' => 0,
				'cr'          => 0.0,
			),
			'o' => array( 'assignments' => 0 ),
		);

		if ( ! is_array( $rows ) ) {
			return $stats;
		}

		foreach ( $rows as $row ) {
			$v = isset( $row['variant'] ) ? $row['variant'] : '';
			if ( ! isset( $stats[ $v ] ) ) {
				continue;
			}
			$stats[ $v ]['assignments'] = (int) $row['assignments'];
			if ( 'o' !== $v ) {
				$stats[ $v ]['conversions'] = (int) $row['conversions'];
			}
		}

		// Compute CR in PHP so we don't divide-by-zero in SQL.
		foreach ( array( 'a', 'b' ) as $v ) {
			$stats[ $v ]['cr'] = ( $stats[ $v ]['assignments'] > 0 )
				? round( $stats[ $v ]['conversions'] / $stats[ $v ]['assignments'] * 100, 2 )
				: 0.0;
		}

		return $stats;
	}

	/**
	 * Day-by-day (or week-by-week) progress of a test, for the trend table.
	 *
	 * Same cohort counting as get_stats(): a visitor belongs to the day they
	 * were first sent to A or B, and counts as converted if they converted
	 * at any time. Each row also carries the conversion rate *so far*
	 * (everyone up to and including that day), which is what shows whether
	 * a lead held up or faded. The last row's "so far" equals get_stats().
	 *
	 * Days follow the site's timezone. The database groups by UTC hour
	 * (portable SQL, at most 24 rows a day per version); PHP moves each hour
	 * into its local day, so DST is handled. Sites on a half-hour offset can
	 * see the half hour around midnight land on the neighbouring day.
	 *
	 * Days with nobody are included (a gap is information). Spans longer
	 * than MAX_DAILY_ROWS days are grouped by week (Monday start) instead.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $days        0 = whole test, else the last N days.
	 * @param int $until       Last day to show (Unix time), 0 = last day with data.
	 * @return array{unit: string, rows: array[]} unit 'day' | 'week'; each row:
	 *         start (Unix, local midnight), a => [visitors, conversions, rate_so_far], b => […].
	 */
	public static function get_trend( $campaign_id, $days = 0, $until = 0 ) {
		global $wpdb;
		$table     = LABT_Activator::events_table();
		$date_from = ( $days > 0 ) ? gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) ) : '1970-01-01 00:00:00';

		$hours = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT SUBSTR(a.created_at, 1, 13) AS labt_hour, a.variant AS variant,
				        COUNT(*) AS visitors, COUNT(c.id) AS conversions
				 FROM $table a
				 LEFT JOIN $table c
				        ON c.visitor_hash = a.visitor_hash
				       AND c.campaign_id = a.campaign_id
				       AND c.event_type = 'conversion'
				 WHERE a.event_type = 'assignment'
				   AND a.campaign_id = %d
				   AND a.created_at >= %s
				   AND a.variant IN ('a', 'b')
				 GROUP BY labt_hour, a.variant",
				(int) $campaign_id,
				$date_from
			),
			ARRAY_A
		);
		$out   = array(
			'unit' => 'day',
			'rows' => array(),
		);
		if ( ! is_array( $hours ) || ! $hours ) {
			return $out;
		}

		// UTC hour → local day.
		$tz      = wp_timezone();
		$buckets = array(); // 'Y-m-d' local → [a => [v, c], b => [v, c]]
		foreach ( $hours as $h ) {
			try {
				$local = new DateTimeImmutable( $h['labt_hour'] . ':00:00', new DateTimeZone( 'UTC' ) );
			} catch ( Exception $e ) {
				continue;
			}
			$key = $local->setTimezone( $tz )->format( 'Y-m-d' );
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array(
					'a' => array( 0, 0 ),
					'b' => array( 0, 0 ),
				);
			}
			$buckets[ $key ][ $h['variant'] ][0] += (int) $h['visitors'];
			$buckets[ $key ][ $h['variant'] ][1] += (int) $h['conversions'];
		}
		ksort( $buckets );

		// Every day from the first to the last (or $until), gaps included.
		$first = new DateTimeImmutable( array_key_first( $buckets ), $tz );
		$last  = new DateTimeImmutable( array_key_last( $buckets ), $tz );
		if ( $until > 0 ) {
			$end = ( new DateTimeImmutable( '@' . (int) $until ) )->setTimezone( $tz )->setTime( 0, 0 );
			if ( $end > $last ) {
				$last = $end;
			}
		}
		$span_days = (int) $first->diff( $last )->days + 1;
		$weekly    = $span_days > self::MAX_DAILY_ROWS;
		if ( $weekly ) {
			$out['unit'] = 'week';
			$first       = $first->modify( 'monday this week' );
		}

		$step  = $weekly ? '+1 week' : '+1 day';
		$total = array(
			'a' => array( 0, 0 ),
			'b' => array( 0, 0 ),
		);
		for ( $start = $first; $start <= $last; $start = $start->modify( $step ) ) {
			$next = $start->modify( $step );
			$row  = array(
				'start' => $start->getTimestamp(),
				'a'     => array( 0, 0, null ),
				'b'     => array( 0, 0, null ),
			);
			for ( $d = $start; $d < $next; $d = $d->modify( '+1 day' ) ) {
				$key = $d->format( 'Y-m-d' );
				if ( isset( $buckets[ $key ] ) ) {
					foreach ( array( 'a', 'b' ) as $v ) {
						$row[ $v ][0] += $buckets[ $key ][ $v ][0];
						$row[ $v ][1] += $buckets[ $key ][ $v ][1];
					}
				}
			}
			foreach ( array( 'a', 'b' ) as $v ) {
				$total[ $v ][0] += $row[ $v ][0];
				$total[ $v ][1] += $row[ $v ][1];
				$row[ $v ][2]    = $total[ $v ][0] > 0 ? round( $total[ $v ][1] / $total[ $v ][0] * 100, 2 ) : null;
			}
			$out['rows'][] = $row;
		}
		return $out;
	}

	/**
	 * Visitors and conversions per country, for country tests.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $days        0 = whole test, else the last N days.
	 * @return array[] Sorted by visitors, most first; "not located" last.
	 *         Each: code ('' = not located), visitors, conversions,
	 *         sent (variant => visitors, 'a' | 'b' | 'o').
	 */
	public static function get_countries( $campaign_id, $days = 0 ) {
		global $wpdb;
		$table     = LABT_Activator::events_table();
		$date_from = ( $days > 0 ) ? gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) ) : '1970-01-01 00:00:00';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(a.country, '') AS labt_country, a.variant AS variant,
				        COUNT(*) AS visitors, COUNT(c.id) AS conversions
				 FROM $table a
				 LEFT JOIN $table c
				        ON c.visitor_hash = a.visitor_hash
				       AND c.campaign_id = a.campaign_id
				       AND c.event_type = 'conversion'
				 WHERE a.event_type = 'assignment'
				   AND a.campaign_id = %d
				   AND a.created_at >= %s
				 GROUP BY labt_country, a.variant",
				(int) $campaign_id,
				$date_from
			),
			ARRAY_A
		);
		$by   = array();
		foreach ( (array) $rows as $r ) {
			$code = strtoupper( (string) $r['labt_country'] );
			$code = preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
			if ( ! isset( $by[ $code ] ) ) {
				$by[ $code ] = array(
					'code'        => $code,
					'visitors'    => 0,
					'conversions' => 0,
					'sent'        => array(),
				);
			}
			$v                           = in_array( $r['variant'], array( 'a', 'b', 'o' ), true ) ? $r['variant'] : 'o';
			$by[ $code ]['visitors']    += (int) $r['visitors'];
			$by[ $code ]['conversions'] += (int) $r['conversions'];
			$by[ $code ]['sent'][ $v ]   = ( isset( $by[ $code ]['sent'][ $v ] ) ? $by[ $code ]['sent'][ $v ] : 0 ) + (int) $r['visitors'];
		}
		$by = array_values( $by );
		usort(
			$by,
			static function ( $x, $y ) {
				if ( ( '' === $x['code'] ) !== ( '' === $y['code'] ) ) {
					return '' === $x['code'] ? 1 : -1; // "not located" always last.
				}
				$by_visitors = $y['visitors'] <=> $x['visitors'];
				return 0 !== $by_visitors ? $by_visitors : strcmp( $x['code'], $y['code'] );
			}
		);
		return $by;
	}

	/**
	 * Returns a list of rows suitable for CSV export.
	 *
	 * Column order matches views/admin/analytics-page.php's CSV export link.
	 *
	 * @param int $campaign_id Campaign ID.
	 * @param int $days        Time window in days. 0 = all time.
	 * @return array[] One assoc array per row.
	 */
	public static function get_events_for_export( $campaign_id, $days = 7 ) {
		global $wpdb;
		$table = LABT_Activator::events_table();

		$date_from = ( $days > 0 )
			? gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) )
			: '1970-01-01 00:00:00';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT created_at, event_type, variant, country, visitor_hash
				 FROM $table
				 WHERE campaign_id = %d
				   AND created_at >= %s
				 ORDER BY created_at ASC",
				(int) $campaign_id,
				$date_from
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	// -------------------------------------------------------------------------
	// Admin page
	// -------------------------------------------------------------------------

	/**
	 * Renders the Analytics admin page via a view template.
	 *
	 * Wired into add_submenu_page() from LABT_Settings::add_settings_page().
	 * Keeps all query / display logic in the view so this method stays a
	 * thin "collect inputs → hand off" dispatcher.
	 *
	 * Allowed values for the ?days query arg: 0 (= whole test), 7, 30.
	 * Any other value falls back to 0 — the whole test is what a test's
	 * result is about; the shorter windows are for spotting recent changes.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$allowed_days = array( 0, 7, 30 );
		$days         = 0;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view filter, checked against a fixed list.
		if ( isset( $_GET['days'] ) ) {
			$requested = (int) $_GET['days'];
			if ( in_array( $requested, $allowed_days, true ) ) {
				$days = $requested;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$options     = LABT_Settings::get_options();
		$original_id = (int) $options['original_page_id'];
		$campaign    = LABT_Campaigns::get( $options['campaign_id'] );
		$view        = self::page_state( $options, $campaign );

		// A stopped test is read as a whole: "last 7 days" would count back
		// from today, long after it ended, and show zeros.
		if ( 'running' !== $view['status'] ) {
			$days = 0;
		}
		$stats = self::get_stats( (int) $options['campaign_id'], $days );

		$verdict = LABT_Results::verdict( $stats['a'], $stats['b'] );
		$split   = ( 'random' === $view['method'] ) ? LABT_Results::split_check( $stats['a']['assignments'], $stats['b']['assignments'] ) : null;
		$total   = $stats['a']['assignments'] + $stats['b']['assignments'] + $stats['o']['assignments'];
		// One cheap query: is the conversion shortcode on any published page?
		/**
		 * Filters whether conversions can be counted (hides the "no page has
		 * the shortcode" warning on Analytics when false → true). Useful when
		 * the shortcode lives in a widget or theme template, which can't be
		 * detected from page content. Example:
		 * add_filter( 'labt_conversion_shortcode_detected', '__return_true' );
		 *
		 * @param bool $detected Found on a published post or page.
		 */
		$counts_conversions = (bool) apply_filters( 'labt_conversion_shortcode_detected', (bool) LABT_Settings::conversion_pages( 1 ) );
		$winner             = ( $campaign && LABT_Winner::is_applied( (int) $campaign['id'] ) ) ? LABT_Winner::get() : null;
		$lab_trend          = self::get_trend( (int) $options['campaign_id'], $days, 'running' === $view['status'] ? time() : 0 );
		$lab_countries      = 'geo' === $view['method'] ? self::get_countries( (int) $options['campaign_id'], $days ) : array();

		// Pre-render permalink / labels for the view (keep the template dumb).
		$variant_a_label = LABT_Settings::page_link( $options['variant_a_page_id'] );
		$variant_b_label = LABT_Settings::page_link( $options['variant_b_page_id'] );
		$original_label  = LABT_Settings::page_link( $original_id, true );

		require LABT_PLUGIN_DIR . 'views/admin/analytics-page.php';
	}

	/**
	 * Where the current test stands, for the Analytics page.
	 *
	 * "Running" follows the settings' on/off switch, because that is what
	 * the redirect obeys: the page must describe what visitors experience.
	 * When it is off, the test record tells "not started" from "stopped".
	 *
	 * @param array      $options  Plugin options.
	 * @param array|null $campaign Current campaign record.
	 * @return array{status: string, method: string, started: int, ended: int}
	 *         status: 'draft' | 'running' | 'stopped'; started/ended: Unix time or 0.
	 */
	public static function page_state( array $options, $campaign ) {
		if ( $campaign ) {
			$status = (string) $campaign['status'];
			if ( LABT_Campaigns::STATUS_ARCHIVED === $status ) {
				$status = LABT_Campaigns::STATUS_STOPPED;
			}
			$method  = (string) $campaign['method'];
			$started = empty( $campaign['started_at'] ) ? 0 : (int) strtotime( $campaign['started_at'] . ' UTC' );
			$ended   = empty( $campaign['ended_at'] ) ? 0 : (int) strtotime( $campaign['ended_at'] . ' UTC' );
		} else {
			$status  = empty( $options['campaign_active'] ) ? LABT_Campaigns::STATUS_DRAFT : LABT_Campaigns::STATUS_RUNNING;
			$method  = (string) $options['redirection_method'];
			$started = 0;
			$ended   = 0;
		}
		if ( ! empty( $options['campaign_active'] ) ) {
			$status = LABT_Campaigns::STATUS_RUNNING;
		} elseif ( LABT_Campaigns::STATUS_RUNNING === $status ) {
			$status = LABT_Campaigns::STATUS_STOPPED; // switched off without a stop record.
		}
		if ( ! in_array( $status, array( 'draft', 'running', 'stopped' ), true ) ) {
			$status = 'draft';
		}
		return array(
			'status'  => $status,
			'method'  => 'geo' === $method ? 'geo' : 'random',
			'started' => $started,
			'ended'   => $ended,
		);
	}

	// -------------------------------------------------------------------------
	// CSV export
	// -------------------------------------------------------------------------

	/**
	 * Link for the "Export raw data (CSV)" button (nonce included).
	 *
	 * @param int $days        0 = whole test, else the last N days.
	 * @param int $campaign_id A past test (History); 0 = the current test.
	 * @return string Unescaped URL.
	 */
	public static function export_url( $days, $campaign_id = 0 ) {
		$args = array(
			'action' => 'landing_ab_test_export_csv',
			'days'   => (int) $days,
		);
		if ( $campaign_id > 0 ) {
			$args['campaign'] = (int) $campaign_id;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'landing_ab_test_export_csv' );
	}

	/**
	 * Streams the raw event log as a CSV download.
	 *
	 * URL contract (matches the link in views/admin/analytics-page.php):
	 *     admin-post.php?action=landing_ab_test_export_csv&days=7&_wpnonce=…
	 *
	 * Columns (in order):
	 *     created_at (UTC) | event_type | variant | country | visitor_hash
	 *
	 * We lead the file with a UTF-8 BOM so Microsoft Excel opens the file
	 * with the right encoding on double-click — otherwise non-ASCII
	 * country names (e.g. "Côte d'Ivoire" if ever re-expanded to include
	 * names) render as mojibake. The BOM is harmless for every other
	 * tool (LibreOffice, Google Sheets, Python's csv module all ignore it).
	 *
	 * Capability + nonce are both enforced — the capability guards the
	 * action, the nonce guards against CSRF (someone tricking an admin
	 * into clicking a crafted URL).
	 */
	public static function handle_csv_export() {
		labt_verify_request( 'landing_ab_test_export_csv' );

		// Validate the ?days query param against the same allow-list the
		// Analytics page uses. Anything else means the whole test (0).
		$allowed_days = array( 0, 7, 30 );
		$days         = 0;
		if ( isset( $_GET['days'] ) ) {
			$requested = (int) $_GET['days'];
			if ( in_array( $requested, $allowed_days, true ) ) {
				$days = $requested;
			}
		}

		// ?campaign=<id> exports a test from History; default = current test.
		$options     = LABT_Settings::get_options();
		$campaign_id = isset( $_GET['campaign'] ) ? (int) $_GET['campaign'] : (int) $options['campaign_id'];
		$rows        = self::get_events_for_export( $campaign_id, $days );

		// Build a deterministic, safe filename:
		// landing-ab-test-events-{days}d-{YYYY-MM-DD}.csv.
		$range_part = ( 0 === $days ) ? 'all' : $days . 'd';
		$filename   = sprintf(
			'landing-ab-test-%d-events-%s-%s.csv',
			$campaign_id,
			$range_part,
			gmdate( 'Y-m-d' )
		);

		// --- Flush any buffers & send CSV headers ---
		// nocache_headers() prevents proxies from caching a potentially
		// sensitive export. X-Content-Type-Options: nosniff keeps browsers
		// from trying to "helpfully" treat the payload as HTML.
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		// Discard any accidental output (whitespace from PHP includes etc.)
		// so the CSV starts cleanly at column 1 of byte 0.
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$out = fopen( 'php://output', 'w' );

		// UTF-8 BOM — see docblock above.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming to php://output, not the filesystem.

		// Header row — matches the column order below.
		fputcsv(
			$out,
			array(
				esc_html__( 'Created at (UTC)', 'landing-ab-test' ),
				esc_html__( 'Event type', 'landing-ab-test' ),
				esc_html__( 'Variant', 'landing-ab-test' ),
				esc_html__( 'Country', 'landing-ab-test' ),
				esc_html__( 'Visitor hash', 'landing-ab-test' ),
			)
		);

		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array(
					isset( $row['created_at'] ) ? $row['created_at'] : '',
					isset( $row['event_type'] ) ? $row['event_type'] : '',
					isset( $row['variant'] ) ? $row['variant'] : '',
					isset( $row['country'] ) ? $row['country'] : '',
					isset( $row['visitor_hash'] ) ? $row['visitor_hash'] : '',
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.
		exit;
	}

	// -------------------------------------------------------------------------
	// Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Is the current request from a bot, crawler, link previewer or monitor?
	 *
	 * Matches the User-Agent against common automated clients. An empty
	 * User-Agent counts as a bot (real browsers always send one).
	 *
	 * Site owners can adjust the result:
	 *
	 *     add_filter( 'labt_is_bot', function ( $is_bot, $user_agent ) {
	 *         return $is_bot || false !== stripos( $user_agent, 'MyMonitor' );
	 *     }, 10, 2 );
	 *
	 * @return bool
	 */
	public static function is_bot() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		// Only names of automated clients — NOT app names. In-app browsers of
		// LinkedIn, Pinterest, Facebook, Instagram etc. are real people
		// (often the very traffic being tested) and must keep counting.
		// "(?<!cu)bot" skips the CUBOT phone brand.
		$is_bot = ( '' === $ua ) || (bool) preg_match(
			'/(?<!cu)bot\b|(?<!cu)bot\/|crawl|spider|slurp|archiver|facebookexternalhit|facebookcatalog|'
			. 'embedly|whatsapp\/|slack-imgproxy|skypeuripreview|bingpreview|pinterest\/0\.|vkshare|'
			. 'google-inspectiontool|google-read-aloud|mediapartners-google|apis-google|feedfetcher|'
			. 'lighthouse|pagespeed|gtmetrix|headlesschrome|phantomjs|puppeteer|playwright|selenium|'
			. 'pingdom|uptimerobot|statuscake|site24x7|checkly|'
			. 'curl\/|wget\/|python-requests|python-urllib|aiohttp|httpx|go-http-client|java\/|okhttp|'
			. 'axios\/|node-fetch|undici|guzzlehttp|libwww|scrapy|WordPress\//i',
			$ua
		);

		/**
		 * Filters whether the current visitor is treated as a bot (not counted
		 * in analytics).
		 *
		 * @param bool   $is_bot     Result of the built-in check.
		 * @param string $user_agent The visitor's User-Agent.
		 */
		return (bool) apply_filters( 'labt_is_bot', $is_bot, $ua );
	}

	/**
	 * Builds a non-reversible visitor identity hash.
	 *
	 * Preferred source: the random visitor ID stored in the assignment
	 * cookie (see LABT_Redirector "Assignment cookie"). This keeps people
	 * who share an IP address and device type apart.
	 *
	 * Fallback (visitors with a legacy "a"/"b" cookie from ≤ 2.0.2): the
	 * old identity of client IP + User-Agent. Keeping it for those
	 * visitors means their earlier assignment and a later conversion still
	 * produce the same hash.
	 *
	 * Both are mixed with the site's wp_salt('auth'), so the stored hash
	 * cannot be traced back to a cookie or an IP without the site secret.
	 *
	 * @return string 40-character hex string.
	 */
	private static function visitor_hash() {
		$visitor_id = LABT_Redirector::get_assignment()['visitor_id'];
		if ( '' !== $visitor_id ) {
			return sha1( 'vid|' . $visitor_id . '|' . wp_salt( 'auth' ) );
		}

		$options      = LABT_Settings::get_options();
		$trusted_mode = isset( $options['trusted_proxy_header'] )
			? (string) $options['trusted_proxy_header']
			: 'direct';

		$ip = LABT_Geo::get_client_ip( $trusted_mode );
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		return sha1( $ip . '|' . $ua . '|' . wp_salt( 'auth' ) );
	}
}
