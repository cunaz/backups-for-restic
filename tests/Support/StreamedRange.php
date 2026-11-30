<?php
/**
 * A downloaded range, written into a private file as a streamed answer arrives.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Support\WorkFile;

/**
 * What a test backend does for Backend::load_to_file(): empties the existing file and writes
 * the range into it in pieces, as WordPress' HTTP API writes a streamed answer, so that no copy
 * of the range is held beside the object the backend keeps. A range that goes beyond the object
 * leaves the bytes that exist in the file and is refused as RestBackend refuses a short answer.
 */
final class StreamedRange {

	/**
	 * Bytes written at once, as WordPress' HTTP API hands them over (Requests::BUFFER_SIZE): small
	 * strings, which take no page of a block.
	 */
	public const int PIECE = 1160;

	/**
	 * Writes a range of an object into a file.
	 *
	 * @param string $file   Existing file.
	 * @param string $whole The whole object.
	 * @param int    $offset First byte.
	 * @param int    $length Number of bytes.
	 * @throws InvalidArgument If the range is empty or starts before the object.
	 * @throws BackendException If the object holds fewer bytes than the range.
	 */
	public static function write( string $file, string $whole, int $offset, int $length ): void {
		if ( $offset < 0 || $length < 1 ) {
			throw new InvalidArgument( 'A range to download must start in the object and hold at least one byte.' );
		}
		$destination = new WorkFile( $file );
		$destination->truncate( 0 );
		$destination->seek( 0 );
		$end = min( strlen( $whole ), $offset + $length );
		for ( $at = $offset; $at < $end; $at += self::PIECE ) {
			$destination->write( substr( $whole, $at, min( self::PIECE, $end - $at ) ) );
		}
		$destination->flush();
		$destination->close();
		if ( $end - $offset !== $length ) {
			BackendException::raise(
				'The server did not return the number of bytes that were requested.',
				[
					'expected' => $length,
					'received' => max( 0, $end - $offset ),
				]
			);
		}
	}
}
