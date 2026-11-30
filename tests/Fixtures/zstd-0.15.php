<?php
/**
 * Makes the engine's namespace see version 0.15.2 of the zstd extension, whose decoder copies its
 * output once more than the later versions (MemoryBudget::decoder_buffers()), whatever version
 * PHP has loaded or none. A test that needs it runs in a process of its own and requires this
 * file before the engine first asks.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

/**
 * As PHP's phpversion(), but 0.15.2 for the zstd extension.
 *
 * @param string|null $extension Extension name; PHP's own version if null.
 * @return string|false Version, or false if the extension is not loaded.
 */
function phpversion( ?string $extension = null ): string|false {
	return 'zstd' === $extension ? '0.15.2' : \phpversion( $extension );
}
