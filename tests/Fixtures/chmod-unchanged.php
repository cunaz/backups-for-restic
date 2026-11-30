<?php
/**
 * Makes the engine's namespace see a file system on which chmod() succeeds and changes nothing. A test that needs it runs in a process of its own
 * and requires this file before the engine first calls chmod().
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

/**
 * A chmod() that changes nothing.
 *
 * @param string $filename    Path.
 * @param int    $permissions Mode asked for.
 * @return bool True, and the mode stays.
 */
function chmod( string $filename, int $permissions ): bool {
	return true;
}
