<?php
/**
 * Bootstrap of the unit test suite alone (phpunit.xml.dist): the room of its process.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

// The unit suite runs in one process, and with opcache off that process keeps the compiled code
// of every test class and of every class that its tests have loaded: about 50 MiB before the
// first test, more with each class, and beside it what finished tests leave behind until PHP
// collects it. Under the 128 MiB of phpunit.xml.dist that left each test less room with every
// test class added, until tests that build a few dozen MiB ended in PHP's fatal error, on some
// PHP versions and not on others, in a test that the change at hand had not touched. A request
// of the plugin holds none of the suite.
//
// So the process of the unit suite runs under twice that limit, and so does the process of each
// of its tests that runs by itself: PHPUnit loads this file in both, after it has applied the
// settings of phpunit.xml.dist. A test about a limit sets one of its own, relative to the memory
// in use (docs/04 §5.1).
//
// The database and the conformance suite keep 128 MiB where a suite runs by itself, which is how
// CI and the scripts of composer.json run them. With no suite chosen all three share one process,
// PHPUnit loads this file for it, and a process has one limit: such a run has the room of the
// unit suite throughout.
//
// A test in a process of its own that preserves the global state has the files of its parent
// loaded again before the settings of phpunit.xml.dist are applied. This file would then count
// as loaded, the 128 MiB would come after it and stay. So it keeps itself out of that list, and
// PHPUnit loads it in such a process where it loads it in every other.
$GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST'][] = __FILE__;

( static function (): void {
	$room  = 268435456;
	$limit = ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
	if ( $limit > 0 && $limit < $room ) {
		ini_set( 'memory_limit', (string) $room ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The room of the unit suite's process, see above.
	}
} )();
