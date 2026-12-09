<?php
/**
 * PHP functions as a host shows them to the classes of BackupsForRestic\Restore that change and
 * verify live files and read the names of folders, for tests/Unit/Restore/FileChangeHostTest.php,
 * ChunkDigestClockTest.php, FileSpaceHostTest.php, DirectorySpellingsHostTest.php,
 * LiveSpellingsHostTest.php and PlannerEquatingHostTest.php: a host whose disable_functions
 * leaves some of them undefined, a host with or without an opcode cache, whose entries the apply
 * and the undo invalidate for each file they change, a host whose free-space probe reports what
 * the test says, a worker clock that is not the file system's, and random bytes that the test
 * chooses.
 *
 * Namespaced code that calls a function without a leading backslash gets the function of its own
 * namespace when one exists, and PHP keeps the function that it found for each call once the call
 * ran. So only a test that PHPUnit runs in a process of its own loads this file, before any class
 * of that namespace has called these functions; the class under test is then the one that process
 * loaded, a mutated one under Infection too. $GLOBALS['backups_for_restic_file_host'] describes
 * the host: 'disabled' lists the functions that it leaves undefined, 'opcache' says whether it has
 * an opcode cache, 'free' is what its free-space probe reports, 'time' is the second that its
 * clock shows, 'microtime' the time to the microsecond that microtime( true ) shows, and 'random'
 * the bytes that random_bytes() gives for a request of their length. Each path that
 * opcache_invalidate() is asked to forget is appended to its 'steps', where a test's observer of
 * the worker appends the worker's steps, and each time that usleep() is asked to sleep to its
 * 'sleeps'.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Restore;

/**
 * Whether the host defines a function, as function_exists() answers where some are disabled.
 * The opcode cache's functions exist where the host has one, also when this PHP has none.
 *
 * @param string $name Function.
 * @return bool Whether it is defined.
 */
function function_exists( string $name ): bool {
	$host = $GLOBALS['backups_for_restic_file_host'] ?? [];
	if ( 'opcache_invalidate' === $name ) {
		return true === ( $host['opcache'] ?? false );
	}
	return ! in_array( $name, $host['disabled'] ?? [], true ) && \function_exists( $name );
}

/**
 * Notes that the opcode cache is asked to forget a script.
 *
 * @param string $path Script.
 * @param bool   $force Whether to forget it whatever its time.
 * @return bool Whether it was forgotten.
 */
function opcache_invalidate( string $path, bool $force = false ): bool {
	$GLOBALS['backups_for_restic_file_host']['steps'][] = 'invalidate ' . $path . ( $force ? '' : ' if older' );
	return true;
}

/**
 * The free bytes that the host's probe reports for a directory.
 *
 * @param string $directory Directory.
 * @return float|false Free bytes, or false where the probe fails.
 */
function disk_free_space( string $directory ): float|false {
	$host = $GLOBALS['backups_for_restic_file_host'] ?? [];
	return array_key_exists( 'free', $host ) ? $host['free'] : \disk_free_space( $directory );
}

/**
 * The second that the worker's clock shows.
 *
 * @return int Unix time.
 */
function time(): int {
	return $GLOBALS['backups_for_restic_file_host']['time'] ?? \time();
}

/**
 * The time that the worker's clock shows to the microsecond, as microtime( true ) answers it.
 *
 * @param bool $as_float Whether to answer a number of seconds.
 * @return string|float The time.
 */
function microtime( bool $as_float = false ): string|float {
	$host = $GLOBALS['backups_for_restic_file_host'] ?? [];
	return $as_float && array_key_exists( 'microtime', $host ) ? (float) $host['microtime'] : \microtime( $as_float );
}

/**
 * Random bytes: those that the test chose, where it chose as many as are asked for.
 *
 * @param int $length Number of bytes.
 * @return string Bytes.
 */
function random_bytes( int $length ): string {
	$chosen = $GLOBALS['backups_for_restic_file_host']['random'] ?? null;
	return is_string( $chosen ) && strlen( $chosen ) === $length ? $chosen : \random_bytes( $length );
}

/**
 * Sleeps as the host's usleep() does, and appends the microseconds asked for to the host's
 * 'sleeps'. Where the test set the worker's clock to the microsecond, that clock moves on by the
 * time asked for instead and no time passes; the second that time() shows, where the test set it,
 * moves on by the seconds that the sleep crossed. A test may set a second that lags behind the
 * microsecond, as two readings of a clock at the turn of a second can: a sleep of nothing then
 * leaves both as they were.
 *
 * @param int $microseconds Time to sleep.
 */
function usleep( int $microseconds ): void {
	$GLOBALS['backups_for_restic_file_host']['sleeps'][] = $microseconds;
	$host = $GLOBALS['backups_for_restic_file_host'];
	if ( ! array_key_exists( 'microtime', $host ) ) {
		\usleep( $microseconds );
		return;
	}
	$then = (float) $host['microtime'];
	$now  = $then + $microseconds / 1000000;
	$GLOBALS['backups_for_restic_file_host']['microtime'] = $now;
	if ( array_key_exists( 'time', $host ) ) {
		$GLOBALS['backups_for_restic_file_host']['time'] = (int) $host['time'] + (int) ( floor( $now ) - floor( $then ) );
	}
}
