<?php
/**
 * Makes the engine's namespace see PHP without the POSIX extension: beside the functions that
 * disabled-functions.php treats as disabled, the extension's constant is not defined. A test that
 * needs it runs in a process of its own and requires this file before the engine first asks.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

require_once __DIR__ . '/disabled-functions.php';

/**
 * As PHP's defined(), but false for the POSIX extension's constant of the page size.
 *
 * @param string $name Constant name.
 * @return bool Whether it is defined.
 */
function defined( string $name ): bool {
	return 'POSIX_SC_PAGESIZE' !== $name && \defined( $name );
}
