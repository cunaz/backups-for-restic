<?php
/**
 * Makes the engine's namespace see another process put a file in place of the downloaded one in
 * the moment between its check and its opening: when the range file is opened to be read and a
 * file named like it with ".swap" stands beside it, that file is moved onto it first. A test that
 * needs it runs in a process of its own and requires this file before the engine first opens one.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

/**
 * As PHP's fopen(), but with the swap.
 *
 * @param string $filename Path.
 * @param string $mode     Mode.
 * @return resource|false Handle.
 */
function fopen( string $filename, string $mode ) {
	if ( 'rb' === $mode && is_file( $filename . '.swap' ) ) {
		rename( $filename . '.swap', $filename );
	}
	return \fopen( $filename, $mode );
}
