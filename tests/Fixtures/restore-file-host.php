<?php
/**
 * PHP functions as a host shows them to the classes of BackupsForRestic\Restore that change and
 * verify live files, for tests/Unit/Restore/FileChangeHostTest.php, ChunkDigestClockTest.php and
 * FileSpaceHostTest.php: a host whose disable_functions leaves some of them undefined, a host
 * with or without an opcode cache, whose entries the apply and the undo invalidate for each
 * file they change, a host whose free-space probe reports what the test says, and a worker
 * clock that is not the file system's.
 *
 * Namespaced code that calls a function without a leading backslash gets the function of its own
 * namespace when one exists, and PHP keeps the function that it found for each call once the call
 * ran. So only a test that PHPUnit runs in a process of its own loads this file, before any class
 * of that namespace has called these functions; the class under test is then the one that process
 * loaded, a mutated one under Infection too. $GLOBALS['backups_for_restic_file_host'] describes
 * the host: 'disabled' lists the functions that it leaves undefined, 'opcache' says whether it has
 * an opcode cache, 'free' is what its free-space probe reports, and 'time' is the second that its
 * clock shows. Each path that opcache_invalidate() is asked to forget is appended to its 'steps',
 * where a test's observer of the worker appends the worker's steps.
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
