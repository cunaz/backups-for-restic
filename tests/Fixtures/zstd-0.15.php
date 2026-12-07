<?php
/**
 * Makes the namespace of the repository format see version 0.15.2 of the zstd extension, whose
 * decoder copies its output once more than the later versions (Format\Compression::buffers()),
 * whatever version PHP has loaded or none. The decoder's guard, the index budget's check of a
 * compressed index file and the engine's count of a blob then count for 0.15, while the
 * extension that decodes stays the one PHP has loaded. A test that needs it runs in a process of
 * its own and requires this file before the version is first asked for.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Format;

/**
 * As PHP's phpversion(), but 0.15.2 for the zstd extension.
 *
 * @param string|null $extension Extension name; PHP's own version if null.
 * @return string|false Version, or false if the extension is not loaded.
 */
function phpversion( ?string $extension = null ): string|false {
	return 'zstd' === $extension ? '0.15.2' : \phpversion( $extension );
}
