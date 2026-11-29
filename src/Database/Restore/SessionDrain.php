<?php
/**
 * Waits for requests that started before WordPress entered maintenance.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Exception\DatabaseFailed;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress checks its maintenance marker once, before it connects to the database. A request
 * that passed the check earlier keeps running, and its statements that queue behind the
 * exchange's table locks would run against the other generation afterwards. After a grace
 * period that covers the step from that check to the connection, the exchange waits until
 * the site's account has had no other session in the site's database for a quiet interval.
 * That includes a request from before maintenance that reconnects under a new connection ID,
 * and the requests that the maintenance gate admits.
 */
final readonly class SessionDrain {

	/**
	 * Current time in seconds.
	 *
	 * @var \Closure():float
	 */
	private \Closure $clock;

	/**
	 * Sleeps for a number of seconds.
	 *
	 * @var \Closure(float):void
	 */
	private \Closure $sleep;

	/**
	 * Sets the bounds of the wait.
	 *
	 * @param float                       $grace Seconds between entering maintenance and the first look at the sessions.
	 * @param float                       $bound Seconds the sessions may take to end.
	 * @param float                       $minimum Seconds of waiting granted even when the tick is nearly spent.
	 * @param float                       $poll Seconds between two checks.
	 * @param float                       $quiet Seconds without another session before the exchange starts.
	 * @param (\Closure():float)|null     $clock Current time; microtime() unless a test sets one.
	 * @param (\Closure(float):void)|null $sleep Sleeper; usleep() unless a test sets one.
	 */
	public function __construct( private float $grace = 2.0, private float $bound = 60.0, private float $minimum = 5.0, private float $poll = 0.2, private float $quiet = 1.0, ?\Closure $clock = null, ?\Closure $sleep = null ) {
		$this->clock = $clock ?? static fn (): float => microtime( true );
		$this->sleep = $sleep ?? static function ( float $seconds ): void {
			usleep( (int) ( $seconds * 1e6 ) );
		};
	}

	/**
	 * Waits until the account has had no other session in the site's database for the quiet
	 * interval, looking first after the grace period, which runs from the entry into
	 * maintenance. The wait itself begins then, or when this call comes later, as in a request
	 * that WordPress started in maintenance some time after the entry: it ends at the tick's
	 * deadline, but never later than the bound after its beginning and never sooner than the
	 * minimum. A session list that cannot be shown complete never counts as quiet. While it
	 * waits, it asks the keeper about once a second, and once more before it accepts a quiet
	 * interval: the keeper answers whether the maintenance marker still held the site and renews
	 * it only then, so that the marker's window needs to hold only until this wait begins. Where
	 * the marker no longer held, as after a hold-up of this process for longer than its window,
	 * requests may have booted with every plugin meanwhile; the wait ends, and no quiet interval
	 * from before counts.
	 *
	 * @param Connection             $connection The session that will take the exchange locks.
	 * @param string                 $database Site database, as bound by the reviewed plan.
	 * @param float                  $entered Time maintenance was entered, on this drain's clock.
	 * @param float                  $deadline End of the tick, on the same clock.
	 * @param (\Closure():bool)|null $keep Answers whether what holds the site in maintenance still held it, and renews it if so; none for a wait without a marker.
	 * @throws DatabaseFailed With the code database_exchange_sessions if other sessions stay,
	 *                        performance_schema if the list stays incomplete until the end, or
	 *                        database_exchange_lapsed if the keeper found the site out of maintenance.
	 */
	public function wait( Connection $connection, string $database, float $entered, float $deadline, ?\Closure $keep = null ): void {
		$catalog = new SwapCatalog( $connection );
		$listed  = $entered + $this->grace;
		$this->pause( $listed - ( $this->clock )() );
		$start = max( $listed, ( $this->clock )() );
		$until = $start + min( $this->bound, max( $this->minimum, $deadline - $start ) );
		$since = null;
		$kept  = $start;
		for ( ;; ) {
			$others = $catalog->sessions( $database );
			$now    = ( $this->clock )();
			if ( [] === $others ) {
				$since ??= $now;
				if ( $now - $since >= $this->quiet ) {
					// A hold-up within the quiet interval shows here, before it counts.
					self::keep( $keep );
					return;
				}
			} else {
				$since = null;
			}
			if ( null !== $keep && $now - $kept >= 1.0 ) {
				self::keep( $keep );
				$kept = $now;
			}
			if ( $now >= $until ) {
				if ( null === $others ) {
					DatabaseFailed::raise( 'The Performance Schema did not show every session of the server before the wait ended.', [ 'code' => 'performance_schema' ] );
				}
				DatabaseFailed::raise( 'Other sessions of the site database account did not end, or did not stay away, before the wait ended.', [ 'code' => 'database_exchange_sessions' ] );
			}
			$this->pause( min( $this->poll, $until - $now ) );
		}
	}

	/**
	 * Asks the keeper whether the site is still in maintenance, which renews it if so.
	 *
	 * @param (\Closure():bool)|null $keep Keeper, or none.
	 * @throws DatabaseFailed With the code database_exchange_lapsed if it is not.
	 */
	private static function keep( ?\Closure $keep ): void {
		if ( null !== $keep && true !== $keep() ) {
			DatabaseFailed::raise( 'The maintenance for the database exchange ended while this request waited for earlier requests: it was held up for longer than the maintenance lasts.', [ 'code' => 'database_exchange_lapsed' ] );
		}
	}

	/**
	 * Sleeps for a positive interval.
	 *
	 * @param float $seconds Interval; nothing happens for zero or less.
	 */
	private function pause( float $seconds ): void {
		if ( $seconds > 0.0 ) {
			( $this->sleep )( $seconds );
		}
	}
}
