<?php
/**
 * Makes posix_sysconf() and disk_free_space() behave in the engine's namespace as on a host that
 * lists them in disable_functions: PHP then reports them as undefined, and calling one is an
 * Error. A test that needs it runs in a process of its own and requires this file before the
 * engine first calls either, since PHP binds an unqualified call to the function it finds then.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

/** The functions that this process treats as disabled. */
const DISABLED_FUNCTIONS = [ 'posix_sysconf', 'disk_free_space' ];

/**
 * As PHP's function_exists(), but false for the functions treated as disabled.
 *
 * @param string $name Function name.
 * @return bool Whether it can be called.
 */
function function_exists( string $name ): bool {
	return ! in_array( strtolower( $name ), DISABLED_FUNCTIONS, true ) && \function_exists( $name );
}

/**
 * A call that a host's disable_functions would refuse.
 *
 * @param int $name The setting asked for.
 * @return never
 * @throws \Error Always.
 */
function posix_sysconf( int $name ): never {
	throw new \Error( 'Call to undefined function posix_sysconf(), asked for ' . $name . '.' );
}

/**
 * A call that a host's disable_functions would refuse.
 *
 * @param string $directory The directory asked about.
 * @return never
 * @throws \Error Always.
 */
function disk_free_space( string $directory ): never {
	throw new \Error( 'Call to undefined function disk_free_space(), asked for ' . $directory . '.' );
}
