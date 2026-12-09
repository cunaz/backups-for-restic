<?php
/**
 * The real clock plus the pauses that a wait asked for, which take no time.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

/**
 * Time for a SessionDrain in the database tests: microtime() plus every pause that the drain
 * asked for so far, and a pause moves the clock on by its length at once instead of sleeping.
 * Within a wait the drain then looks at the sessions as often and in the same order as one that
 * sleeps, and measures its grace, its quiet interval and its bound on this clock, against the
 * entry into maintenance and the tick's deadline that the job gives it on the real one; only the
 * time between its looks is gone. The pauses add up over the waits of a test: in a later wait the
 * clock is ahead of the real one by the earlier pauses, as if the request had come that much later
 * after its entry, so that less of the grace or none is left before the first look. A test that
 * reads what the wait has done on the real clock, as the age of the maintenance marker, reads it on
 * this one. What another process does in real time, as a request that ends its session a second
 * later, does not come sooner with it, and the looks of a drain on this clock follow each other
 * without a pause: a test whose drain waits for such a session keeps a drain that sleeps.
 */
final class JumpingClock {

	/** Seconds of the pauses so far. */
	public float $paused = 0.0;

	/** The real time plus the pauses so far, in seconds. */
	public function now(): float {
		return microtime( true ) + $this->paused;
	}

	/**
	 * A pause, which moves the clock on by its length at once.
	 *
	 * @param float $seconds Length of the pause.
	 */
	public function pause( float $seconds ): void {
		$this->paused += $seconds;
	}
}
