<?php
// phpcs:ignoreFile -- test stub. LABT_Activator::install() requires
// ABSPATH . 'wp-admin/includes/upgrade.php' for dbDelta(); in tests ABSPATH
// is tests/, and the SQLite schema is created by the fake $wpdb instead.
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $sql ) {
		$GLOBALS['labt']['dbdelta_calls'] = ( $GLOBALS['labt']['dbdelta_calls'] ?? 0 ) + 1;
		return array();
	}
}
