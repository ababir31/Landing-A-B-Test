<?php
/**
 * Reads a test's numbers and says what they mean.
 *
 * -----------------------------------------------------------------------------
 *  Two questions, answered with plain statistics (no libraries)
 * -----------------------------------------------------------------------------
 *  1. verdict()     Which version is ahead, by how much, and how sure can we
 *                   be? Two-proportion z-test with a pooled rate. The
 *                   "confidence" shown is 1 − p (two-sided), as a percentage.
 *                   Nothing is called until both versions have at least
 *                   MIN_VISITORS visitors and MIN_CONVERSIONS conversions
 *                   between them — small samples swing wildly.
 *
 *  2. split_check() In "at random, 50/50" tests, did visitors really split
 *                   about evenly? A big imbalance ("sample ratio mismatch")
 *                   usually means a cache or a redirect problem, and makes
 *                   the result unreliable. Only flagged when very unlikely
 *                   by chance (p < 0.001), so it doesn't cry wolf.
 *
 *  Stateless, no WordPress calls: easy to test.
 *
 * @package Landing_AB_Test
 */

defined( 'ABSPATH' ) || exit;

/**
 * Statistics: who is ahead, confidence and the traffic split check. See the file header for details.
 */
class LABT_Results {

	/** Visitors each version needs before any verdict. */
	const MIN_VISITORS = 100;

	/** Conversions (both versions together) needed before any verdict. */
	const MIN_CONVERSIONS = 10;

	/** Confidence (%) at which the leader is called the winner. */
	const WIN_CONFIDENCE = 95;

	/** Split check: minimum visitors before looking, and the alarm level. */
	const SPLIT_MIN_VISITORS = 200;
	const SPLIT_P_ALARM      = 0.001;

	/**
	 * Verdict for two versions.
	 *
	 * @param array $a ['assignments' => int, 'conversions' => int].
	 * @param array $b Same for B.
	 * @return array {
	 *   @type string     $state      'no_data' | 'too_early' | 'tie' | 'leading' | 'winner'
	 *   @type string     $leader     'a' | 'b' | '' (none)
	 *   @type float|null $lift       Leader's rate relative to the other, in % (null if the other is 0%).
	 *   @type float|null $confidence 0–100 (null when too early / no data).
	 *   @type int        $need_visitors     Visitors each version still needs (too_early).
	 *   @type int        $need_conversions  Conversions still needed in total (too_early).
	 * }
	 */
	public static function verdict( array $a, array $b ) {
		$na = max( 0, (int) $a['assignments'] );
		$nb = max( 0, (int) $b['assignments'] );
		$ca = min( $na, max( 0, (int) $a['conversions'] ) );
		$cb = min( $nb, max( 0, (int) $b['conversions'] ) );

		$out = array(
			'state'            => 'no_data',
			'leader'           => '',
			'lift'             => null,
			'confidence'       => null,
			'need_visitors'    => 0,
			'need_conversions' => 0,
		);
		if ( 0 === $na + $nb ) {
			return $out;
		}

		$ra = $na > 0 ? $ca / $na : 0.0;
		$rb = $nb > 0 ? $cb / $nb : 0.0;
		if ( $ra !== $rb ) {
			$out['leader'] = $ra > $rb ? 'a' : 'b';
			$low           = min( $ra, $rb );
			$out['lift']   = $low > 0 ? round( ( max( $ra, $rb ) / $low - 1 ) * 100, 1 ) : null;
		}

		$out['need_visitors']    = max( 0, self::MIN_VISITORS - min( $na, $nb ) );
		$out['need_conversions'] = max( 0, self::MIN_CONVERSIONS - ( $ca + $cb ) );
		if ( $out['need_visitors'] > 0 || $out['need_conversions'] > 0 ) {
			$out['state'] = 'too_early';
			return $out;
		}

		$out['confidence'] = self::confidence( $na, $ca, $nb, $cb );
		if ( '' === $out['leader'] ) {
			$out['state'] = 'tie';
		} else {
			$out['state'] = $out['confidence'] >= self::WIN_CONFIDENCE ? 'winner' : 'leading';
		}
		return $out;
	}

	/**
	 * Confidence that the two conversion rates really differ: (1 − p) × 100,
	 * two-sided two-proportion z-test with a pooled rate.
	 *
	 * @param int $na Visitors A.
	 * @param int $ca Conversions A.
	 * @param int $nb Visitors B.
	 * @param int $cb Conversions B.
	 * @return float 0–100, one decimal.
	 */
	public static function confidence( $na, $ca, $nb, $cb ) {
		if ( $na < 1 || $nb < 1 ) {
			return 0.0;
		}
		$pooled = ( $ca + $cb ) / ( $na + $nb );
		$se     = sqrt( $pooled * ( 1 - $pooled ) * ( 1 / $na + 1 / $nb ) );
		if ( $se <= 0 ) {
			return 0.0; // everyone or no one converted on both sides: no evidence of a difference.
		}
		$z = abs( $ca / $na - $cb / $nb ) / $se;
		$p = 2 * ( 1 - self::normal_cdf( $z ) );
		return round( max( 0.0, min( 100.0, ( 1 - $p ) * 100 ) ), 1 );
	}

	/**
	 * Did a 50/50 random split come out about even?
	 *
	 * @param int $na Visitors A.
	 * @param int $nb Visitors B.
	 * @return array{checked: bool, uneven: bool, share_a: float, share_b: float, p: float|null}
	 */
	public static function split_check( $na, $nb ) {
		$na  = max( 0, (int) $na );
		$nb  = max( 0, (int) $nb );
		$n   = $na + $nb;
		$out = array(
			'checked' => false,
			'uneven'  => false,
			'share_a' => $n ? round( $na / $n * 100, 1 ) : 0.0,
			'share_b' => $n ? round( $nb / $n * 100, 1 ) : 0.0,
			'p'       => null,
		);
		if ( $n < self::SPLIT_MIN_VISITORS ) {
			return $out;
		}
		$z              = abs( $na - $n / 2 ) / sqrt( $n / 4 );
		$out['checked'] = true;
		$out['p']       = 2 * ( 1 - self::normal_cdf( $z ) );
		$out['uneven']  = $out['p'] < self::SPLIT_P_ALARM;
		return $out;
	}

	/**
	 * Standard normal cumulative distribution, via erf (Abramowitz & Stegun
	 * 7.1.26, absolute error < 1.5e-7 — plenty for a percentage).
	 *
	 * @param float $x Value.
	 * @return float
	 */
	public static function normal_cdf( $x ) {
		$t    = 1 / ( 1 + 0.3275911 * abs( $x ) / M_SQRT2 );
		$poly = $t * ( 0.254829592 + $t * ( -0.284496736 + $t * ( 1.421413741 + $t * ( -1.453152027 + $t * 1.061405429 ) ) ) );
		$erf  = 1 - $poly * exp( -( $x * $x ) / 2 );
		return $x >= 0 ? ( 1 + $erf ) / 2 : ( 1 - $erf ) / 2;
	}

	/**
	 * Confidence as people should read it: whole numbers, never "100%".
	 *
	 * @param float $confidence 0–100.
	 * @return string e.g. "94%", ">99%".
	 */
	public static function format_confidence( $confidence ) {
		if ( $confidence > 99 ) {
			return '>99%';
		}
		return number_format_i18n( floor( $confidence ) ) . '%';
	}
}
