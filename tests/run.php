<?php
// phpcs:ignoreFile -- test runner. Usage: tests/run.sh  (or: php tests/run.php)

require __DIR__ . '/bootstrap.php';

foreach ( glob( __DIR__ . '/test-*.php' ) as $file ) {
	require $file;
}

$r = $GLOBALS['labt_results'];
fwrite(
	STDOUT,
	sprintf(
		"\n%d passed, %d failed, %d known bugs (xfail), %d unexpectedly fixed (xpass)\n",
		$r['pass'],
		$r['fail'],
		$r['xfail'],
		$r['xpass']
	)
);

// Fail the run on real failures, and on XPASS so stale markers get cleaned up.
exit( ( $r['fail'] + $r['xpass'] ) > 0 ? 1 : 0 );
