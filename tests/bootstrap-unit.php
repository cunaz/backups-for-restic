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
// of its tests that runs by itself: PHPUnit loads this file in both. The database and the
// conformance suite keep 128 MiB. A test about a limit sets one of its own, relative to the
// memory in use (docs/04 §5.1). PHPUnit also loads this file when no suite is chosen.
( static function (): void {
	$room  = 268435456;
	$limit = ini_parse_quantity( (string) ini_get( 'memory_limit' ) );
	if ( $limit > 0 && $limit < $room ) {
		ini_set( 'memory_limit', (string) $room ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The room of the unit suite's process, see above.
	}
} )();
