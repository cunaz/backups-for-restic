<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Replaces a folder with a link in another process, as another request or a deploy script would,
 * after this process resolved paths through it. Only another process can make that change here:
 * PHP's own rename() and symlink() clear the cache of real paths of the process that calls them.
 * The other process writes to this one's output, not to a pipe: reading a pipe would make this
 * process forget the status of the last path that it looked at.
 */
final class ParentSwap {

	/**
	 * Moves the folder aside to its name with ".moved" appended and puts a link in its place.
	 *
	 * @param string      $folder Folder.
	 * @param string|null $target What the link points to; the folder moved aside by default.
	 */
	public static function replace_with_link( string $folder, ?string $target = null ): void {
		$quoted  = var_export( $folder, true );
		$linked  = var_export( $target ?? $folder . '.moved', true );
		$code    = 'exit( rename( ' . $quoted . ', ' . $quoted . ' . ".moved" ) && symlink( ' . $linked . ', ' . $quoted . ' ) ? 0 : 1 );';
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [], $pipes );
		Assert::assertIsResource( $process );
		Assert::assertSame( 0, proc_close( $process ), 'The other process could not replace the folder with a link.' );
		clearstatcache();
		Assert::assertTrue( is_link( $folder ), 'The folder is a link now.' );
	}
}
