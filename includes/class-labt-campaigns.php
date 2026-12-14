<?php
/**
 * Campaign records for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What a campaign is
 * -----------------------------------------------------------------------------
 *  One test run: a name, the three pages, the method + country lists, when it
 *  started and ended, and (once stopped) a frozen copy of its results. Every
 *  analytics event belongs to exactly one campaign via events.campaign_id.
 *
 *  Lifecycle:
 *
 *      draft ──start──▶ running ──stop──▶ stopped        (archived: legacy data)
 *
 *  A stopped campaign is history and is never edited again (except its name):
 *  starting again, or changing the setup of a stopped test, creates a NEW
 *  campaign. Changing pages / method / countries of a RUNNING test either
 *  starts a new campaign (default) or, if the admin chooses, keeps collecting
 *  into the current one.
 *
 * -----------------------------------------------------------------------------
 *  Relationship with the settings option
 * -----------------------------------------------------------------------------
 *  The `landing_ab_test_options` option keeps a copy of the CURRENT campaign's
 *  setup (pages, method, countries) plus `campaign_id`, `cookie_key`,
 *  `campaign_name` and `campaign_active`. The frontend redirector only ever
 *  reads that option (one cached get_option), never this table.
 *  LABT_Settings keeps the two in sync on every save.
 *
 * -----------------------------------------------------------------------------
 *  cookie_key
 * -----------------------------------------------------------------------------
 *  Suffix of the visitor cookies (landing_ab_assign_<key>, ...). New
 *  campaigns use "c<id>", so every campaign starts with fresh visitors. The
 *  campaign migrated from ≤ 2.1 keeps its old key (the Original page ID) so
 *  visitors already in a running test keep their variant after upgrading.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

// Table names below are built from $wpdb->prefix (never from input) and
// interpolated; every value goes through $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Test records (campaigns): create, start, stop, archive, and their frozen results. See the file header for details.
 */
class LABT_Campaigns {

	const STATUS_DRAFT    = 'draft';
	const STATUS_RUNNING  = 'running';
	const STATUS_STOPPED  = 'stopped';
	const STATUS_ARCHIVED = 'archived';

	/** Fields that define what a test measures. Changing them = a different test. */
	const SETUP_FIELDS = array( 'original_page_id', 'variant_a_page_id', 'variant_b_page_id', 'method', 'countries_a', 'countries_b' );

	/**
	 * The campaigns table name.
	 *
	 * @return string Fully prefixed table name.
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'landing_ab_campaigns';
	}

	// -------------------------------------------------------------------------
	// Read
	// -------------------------------------------------------------------------

	/**
	 * Returns one campaign as an array, or null.
	 *
	 * The country lists (countries_a, countries_b) are decoded to arrays and
	 * final_stats to an array (or null).
	 *
	 * @param int $id Campaign ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The campaign the settings screen currently points at, or null.
	 *
	 * @return array|null
	 */
	public static function current() {
		$options = LABT_Settings::get_options();
		return self::get( isset( $options['campaign_id'] ) ? $options['campaign_id'] : 0 );
	}

	/**
	 * Turns a raw database row into a campaign array (types and JSON decoded).
	 *
	 * @param array $row Raw DB row.
	 * @return array
	 */
	private static function hydrate( array $row ) {
		foreach ( array( 'id', 'original_page_id', 'variant_a_page_id', 'variant_b_page_id' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		foreach ( array( 'countries_a', 'countries_b' ) as $k ) {
			$decoded   = json_decode( (string) $row[ $k ], true );
			$row[ $k ] = is_array( $decoded ) ? $decoded : array();
		}
		$stats              = json_decode( (string) $row['final_stats'], true );
		$row['final_stats'] = is_array( $stats ) ? $stats : null;
		return $row;
	}

	// -------------------------------------------------------------------------
	// Write
	// -------------------------------------------------------------------------

	/**
	 * Creates a campaign and returns its ID (0 on failure).
	 *
	 * @param array $data Any campaign fields; missing ones get defaults.
	 * @return int
	 */
	public static function create( array $data ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array_merge(
			array(
				'name'              => '',
				'status'            => self::STATUS_DRAFT,
				'original_page_id'  => 0,
				'variant_a_page_id' => 0,
				'variant_b_page_id' => 0,
				'method'            => 'random',
				'countries_a'       => array(),
				'countries_b'       => array(),
				'cookie_key'        => '',
				'started_at'        => null,
				'ended_at'          => null,
				'winner'            => null,
				'notes'             => '',
				'final_stats'       => null,
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			$data
		);
		if ( '' === trim( (string) $data['name'] ) ) {
			$data['name'] = self::default_name( (int) $data['original_page_id'] );
		}

		$ok = $wpdb->insert( self::table(), self::encode( $data ) );
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		if ( '' === (string) $data['cookie_key'] ) {
			self::update( $id, array( 'cookie_key' => 'c' . $id ) );
		}
		return $id;
	}

	/**
	 * Updates fields of a campaign.
	 *
	 * @param int   $id   Campaign ID.
	 * @param array $data Fields to change.
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), self::encode( $data ), array( 'id' => (int) $id ) );
	}

	/**
	 * JSON-encodes array fields for storage.
	 *
	 * @param array $data Campaign fields.
	 * @return array
	 */
	private static function encode( array $data ) {
		foreach ( array( 'countries_a', 'countries_b' ) as $k ) {
			if ( array_key_exists( $k, $data ) && is_array( $data[ $k ] ) ) {
				$data[ $k ] = wp_json_encode( array_values( $data[ $k ] ) );
			}
		}
		if ( array_key_exists( 'final_stats', $data ) && is_array( $data['final_stats'] ) ) {
			$data['final_stats'] = wp_json_encode( $data['final_stats'] );
		}
		return $data;
	}

	/**
	 * Marks a campaign as running from now.
	 *
	 * @param int $id Campaign ID.
	 */
	public static function start( $id ) {
		// A running test owns the Original page: switch off any
		// "send everyone to the winner" redirect from an earlier test.
		LABT_Winner::clear();
		self::update(
			$id,
			array(
				'status'     => self::STATUS_RUNNING,
				'started_at' => current_time( 'mysql', true ),
				'ended_at'   => null,
			)
		);
	}

	/**
	 * Ends a campaign and freezes its results.
	 *
	 * @param int         $id     Campaign ID.
	 * @param string|null $winner Optional outcome: 'a', 'b' or 'none'.
	 * @param string|null $notes  Optional notes; null leaves them unchanged.
	 */
	public static function stop( $id, $winner = null, $notes = null ) {
		$data = array(
			'status'      => self::STATUS_STOPPED,
			'ended_at'    => current_time( 'mysql', true ),
			'final_stats' => LABT_Analytics::get_stats( $id, 0 ),
		);
		if ( in_array( $winner, self::WINNERS, true ) ) {
			$data['winner'] = $winner;
		}
		if ( null !== $notes ) {
			$data['notes'] = (string) $notes;
		}
		self::update( $id, $data );
	}

	// -------------------------------------------------------------------------
	// History
	// -------------------------------------------------------------------------

	/** Allowed values for the winner field. 'none' = no clear winner. */
	const WINNERS = array( 'a', 'b', 'none' );

	/**
	 * All campaigns, newest first (running first, then by start/creation).
	 *
	 * @param bool $include_archived Include archived tests.
	 * @return array[] Hydrated campaign records.
	 */
	public static function list_all( $include_archived = false ) {
		global $wpdb;
		$table = self::table();
		$where = $include_archived ? '' : $wpdb->prepare( 'WHERE status <> %s', self::STATUS_ARCHIVED );
		$rows  = $wpdb->get_results(
			"SELECT * FROM $table $where
			 ORDER BY ( status = 'running' ) DESC, COALESCE( started_at, created_at ) DESC, id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * How many archived tests exist (for the "Show archived" link).
	 *
	 * @return int
	 */
	public static function count_archived() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = %s", self::STATUS_ARCHIVED ) );
	}

	/**
	 * Results of a test: the frozen snapshot once it has ended, live numbers
	 * while it is a draft or running.
	 *
	 * @param array $campaign Campaign record.
	 * @return array Same shape as LABT_Analytics::get_stats().
	 */
	public static function results( array $campaign ) {
		if ( is_array( $campaign['final_stats'] ) && in_array( $campaign['status'], array( self::STATUS_STOPPED, self::STATUS_ARCHIVED ), true ) ) {
			return $campaign['final_stats'] + array( 'o' => array( 'assignments' => 0 ) );
		}
		return LABT_Analytics::get_stats( (int) $campaign['id'], 0 );
	}

	/**
	 * Records the outcome of a test.
	 *
	 * @param int         $id     Campaign ID.
	 * @param string|null $winner 'a', 'b', 'none', or null/'' for "not decided".
	 * @param string      $notes  Free text.
	 */
	public static function set_result( $id, $winner, $notes ) {
		self::update(
			$id,
			array(
				'winner' => in_array( $winner, self::WINNERS, true ) ? $winner : null,
				'notes'  => (string) $notes,
			)
		);
	}

	/**
	 * Copies a test's setup into a new draft.
	 *
	 * @param int $id Campaign to copy.
	 * @return int New campaign ID, or 0 if the source doesn't exist.
	 */
	public static function duplicate( $id ) {
		$source = self::get( $id );
		if ( ! $source ) {
			return 0;
		}
		$copy = array();
		foreach ( array_merge( array( 'name' ), self::SETUP_FIELDS ) as $field ) {
			$copy[ $field ] = $source[ $field ];
		}
		/* translators: %s: name of the copied test */
		$copy['name'] = sprintf( __( 'Copy of %s', 'landing-ab-test' ), $source['name'] );
		return self::create( $copy );
	}

	/**
	 * Hides a finished test from the history list (data is kept).
	 *
	 * @param int $id Campaign ID.
	 * @return bool False if the test is running (stop it first).
	 */
	public static function archive( $id ) {
		$c = self::get( $id );
		if ( ! $c || self::STATUS_RUNNING === $c['status'] ) {
			return false;
		}
		self::update( $id, array( 'status' => self::STATUS_ARCHIVED ) );
		return true;
	}

	/**
	 * Brings an archived test back into the history list.
	 *
	 * @param int $id Campaign ID.
	 * @return bool
	 */
	public static function unarchive( $id ) {
		$c = self::get( $id );
		if ( ! $c || self::STATUS_ARCHIVED !== $c['status'] ) {
			return false;
		}
		self::update( $id, array( 'status' => $c['started_at'] ? self::STATUS_STOPPED : self::STATUS_DRAFT ) );
		return true;
	}

	/**
	 * Permanently deletes a test and all its recorded visits/conversions.
	 *
	 * @param int $id Campaign ID.
	 * @return bool False if the test is running (stop it first).
	 */
	public static function delete( $id ) {
		global $wpdb;
		$c = self::get( $id );
		if ( ! $c || self::STATUS_RUNNING === $c['status'] ) {
			return false;
		}
		$wpdb->delete( LABT_Activator::events_table(), array( 'campaign_id' => (int) $id ), array( '%d' ) );
		$wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
		return true;
	}

	// -------------------------------------------------------------------------
	// Setup helpers
	// -------------------------------------------------------------------------

	/**
	 * Extracts the campaign setup from a settings array.
	 *
	 * @param array $options Sanitized settings.
	 * @return array Campaign fields.
	 */
	public static function setup_from_options( array $options ) {
		return array(
			'name'              => isset( $options['campaign_name'] ) ? (string) $options['campaign_name'] : '',
			'original_page_id'  => (int) $options['original_page_id'],
			'variant_a_page_id' => (int) $options['variant_a_page_id'],
			'variant_b_page_id' => (int) $options['variant_b_page_id'],
			'method'            => (string) $options['redirection_method'],
			'countries_a'       => array_values( (array) $options['variant_a_countries'] ),
			'countries_b'       => array_values( (array) $options['variant_b_countries'] ),
		);
	}

	/**
	 * Did the setup (not just the name) change?
	 *
	 * Country lists only matter in geo mode; their order never matters.
	 *
	 * @param array $campaign Campaign record.
	 * @param array $setup    Output of setup_from_options().
	 * @return bool
	 */
	public static function setup_changed( array $campaign, array $setup ) {
		foreach ( self::SETUP_FIELDS as $field ) {
			$old = $campaign[ $field ];
			$new = $setup[ $field ];
			if ( is_array( $old ) ) {
				if ( 'geo' !== $setup['method'] && 'geo' !== $campaign['method'] ) {
					continue;
				}
				sort( $old );
				sort( $new );
			}
			if ( $old != $new ) { // phpcs:ignore Universal.Operators.StrictComparisons -- int/string from DB.
				return true;
			}
		}
		return false;
	}

	/**
	 * "Test on <Original title>".
	 *
	 * @param int $original_id Original page ID (0 = home page).
	 * @return string
	 */
	public static function default_name( $original_id ) {
		$title = ( 0 === (int) $original_id ) ? __( 'Home Page', 'landing-ab-test' ) : get_the_title( (int) $original_id );
		if ( '' === (string) $title ) {
			$title = '#' . (int) $original_id;
		}
		/* translators: %s: title of the Original page */
		return sprintf( __( 'Test on %s', 'landing-ab-test' ), $title );
	}

	// -------------------------------------------------------------------------
	// Migration from ≤ 2.1 (no campaigns table)
	// -------------------------------------------------------------------------

	/**
	 * Turns pre-2.2 data into campaigns. Safe to run more than once.
	 *
	 *  1. The current settings become a campaign ("Test on <page>"):
	 *     running if the campaign was active, stopped if it has events,
	 *     otherwise a draft. It keeps cookie_key = Original page ID, so
	 *     visitors keep their variant.
	 *  2. Events of any OTHER Original page become an archived
	 *     "Legacy test" each.
	 *  3. Every event gets its campaign_id; totals are unchanged.
	 *  4. The settings option is pointed at the current campaign.
	 */
	public static function migrate_from_v1() {
		global $wpdb;
		$events  = LABT_Activator::events_table();
		$options = get_option( LABT_Settings::OPTION_NAME );
		$options = is_array( $options ) ? $options : array();

		// --- 1. Current settings -------------------------------------------
		if ( empty( $options['campaign_id'] ) && isset( $options['original_page_id'] ) ) {
			$original = (int) $options['original_page_id'];
			$range    = self::event_range( $original );
			$has_data = ! empty( $range['first'] );
			$active   = ! empty( $options['campaign_active'] );
			$has_set  = ( ! empty( $options['variant_a_page_id'] ) || ! empty( $options['variant_b_page_id'] ) );

			if ( $has_set || $has_data ) {
				if ( $active ) {
					$status = self::STATUS_RUNNING;
				} elseif ( $has_data ) {
					$status = self::STATUS_STOPPED;
				} else {
					$status = self::STATUS_DRAFT;
				}

				$id = self::create(
					array(
						'status'            => $status,
						'original_page_id'  => $original,
						'variant_a_page_id' => isset( $options['variant_a_page_id'] ) ? (int) $options['variant_a_page_id'] : 0,
						'variant_b_page_id' => isset( $options['variant_b_page_id'] ) ? (int) $options['variant_b_page_id'] : 0,
						'method'            => isset( $options['redirection_method'] ) ? (string) $options['redirection_method'] : 'random',
						'countries_a'       => isset( $options['variant_a_countries'] ) ? (array) $options['variant_a_countries'] : array(),
						'countries_b'       => isset( $options['variant_b_countries'] ) ? (array) $options['variant_b_countries'] : array(),
						'cookie_key'        => (string) $original,
						'started_at'        => $has_data ? $range['first'] : ( $active ? current_time( 'mysql', true ) : null ),
						'ended_at'          => ( self::STATUS_STOPPED === $status ) ? $range['last'] : null,
					)
				);

				if ( $id ) {
					self::assign_events( $original, $id );
					if ( self::STATUS_STOPPED === $status ) {
						self::update( $id, array( 'final_stats' => LABT_Analytics::get_stats( $id, 0 ) ) );
					}
					$campaign                   = self::get( $id );
					$options['campaign_id']     = $id;
					$options['cookie_key']      = $campaign['cookie_key'];
					$options['campaign_name']   = $campaign['name'];
					$options['campaign_active'] = ( self::STATUS_RUNNING === $status ) ? 1 : 0;
					update_option( LABT_Settings::OPTION_NAME, $options );
				}
			}
		}

		// --- 2. Leftover events of other Original pages --------------------
		$others = $wpdb->get_col( "SELECT DISTINCT original_page_id FROM $events WHERE campaign_id = 0" );
		foreach ( (array) $others as $original ) {
			$original = (int) $original;
			$range    = self::event_range( $original );
			$id       = self::create(
				array(
					/* translators: %s: title of the Original page */
					'name'             => sprintf( __( 'Legacy test: %s', 'landing-ab-test' ), self::page_title( $original ) ),
					'status'           => self::STATUS_ARCHIVED,
					'original_page_id' => $original,
					'cookie_key'       => (string) $original,
					'started_at'       => $range['first'],
					'ended_at'         => $range['last'],
				)
			);
			if ( $id ) {
				self::assign_events( $original, $id );
				self::update( $id, array( 'final_stats' => LABT_Analytics::get_stats( $id, 0 ) ) );
			}
		}
	}

	/**
	 * First / last event time for an Original page's not-yet-migrated events.
	 *
	 * @param int $original Original page ID.
	 * @return array{first: ?string, last: ?string}
	 */
	private static function event_range( $original ) {
		global $wpdb;
		$events = LABT_Activator::events_table();
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT MIN(created_at) AS first, MAX(created_at) AS last FROM $events WHERE original_page_id = %d AND campaign_id = 0",
				$original
			),
			ARRAY_A
		);
		return array(
			'first' => ( $row && $row['first'] ) ? $row['first'] : null,
			'last'  => ( $row && $row['last'] ) ? $row['last'] : null,
		);
	}

	/**
	 * Attaches an Original page's unassigned events to a campaign.
	 *
	 * @param int $original    Original page ID.
	 * @param int $campaign_id Campaign ID.
	 */
	private static function assign_events( $original, $campaign_id ) {
		global $wpdb;
		$events = LABT_Activator::events_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE $events SET campaign_id = %d WHERE original_page_id = %d AND campaign_id = 0",
				$campaign_id,
				$original
			)
		);
	}

	/**
	 * A page's title for test names; 0 is the Home Page.
	 *
	 * @param int $id Page ID (0 = home).
	 * @return string
	 */
	private static function page_title( $id ) {
		if ( 0 === (int) $id ) {
			return __( 'Home Page', 'landing-ab-test' );
		}
		$title = get_the_title( (int) $id );
		return '' !== (string) $title ? $title : '#' . (int) $id;
	}
}
