<?php
/**
 * Bounded grouped range requests for consecutive file blobs.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Restore;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;

defined( 'ABSPATH' ) || exit;

/**
 * Groups only contiguous stored ranges in file order. Every member authenticates separately.
 * A group is downloaded into the run's private file in one request, at most MAX_BYTES and
 * MAX_BLOBS, and read from there one blob at a time (ADR 0036).
 */
final class BlobBatch {

	public const int MAX_BYTES = 16777216;
	public const int MAX_BLOBS = 128;

	/**
	 * The largest stored length of a data blob: a chunk of at most 8 MiB, encrypted, and when
	 * it is compressed, in a zstd frame no larger than libzstd's bound for 8 MiB. restic
	 * compresses every data blob of a compressed repository, also one that does not compress;
	 * a full chunk of such data is then stored in raw blocks, 202 bytes longer than itself.
	 *
	 * @param PackEntry $entry Index entry of a data blob.
	 * @return int Bytes.
	 */
	public static function max_length( PackEntry $entry ): int {
		return ( 0 === $entry->uncompressed_length ? RabinChunker::MAX_SIZE : Compression::bound( RabinChunker::MAX_SIZE ) ) + Cipher::OVERHEAD;
	}

	/**
	 * Downloads one group into the private file and hands its blobs, verified, to the writer one
	 * at a time.
	 *
	 * MAX_BYTES, MAX_BLOBS and a run of blobs contiguous in one pack bound a group; the group is
	 * never held in memory, only the blob being opened, so memory does not lower those bounds. It
	 * can end a group earlier: with a memory budget each blob is counted (MemoryBudget::blob())
	 * against the memory left, measured right before, and a later blob that does not fit ends the
	 * group before it, so that it is the first of the next group; only a first blob that does not
	 * fit is refused, before anything is downloaded. Once the group has arrived, each blob is
	 * counted again before it is opened: a block that the blobs before it emptied and that PHP
	 * keeps takes its strings that go into blocks (still_fits()), also where the plan fitted only
	 * once PHP gave back (the mark of the read is then lowered, MemoryBudget::lowered()); a blob
	 * that no longer fits, because other code took memory meanwhile, is refused, and so is one
	 * whose decoding the decoder finds too large, as for a frame that does not declare its size.
	 * PHP first gives back what it keeps for reuse only where a blob would not fit, or where less
	 * than a block of room is left once the group has arrived (still_fits()). A blob's bytes are
	 * let go once the writer returns.
	 *
	 * @param Repository                  $repository Locked repository.
	 * @param IndexSet                    $index Current index loaded under that lock.
	 * @param list<Id>                    $content The file's ordered content IDs.
	 * @param int                         $first First uncommitted blob ordinal.
	 * @param \Closure(int, string): void $write Takes the blob's ordinal and its authenticated bytes, in file order; keeps no reference to them.
	 * @param RangeFile                   $file The run's private file for the group's range.
	 * @throws FormatException If a location, size, response or content hash is invalid.
	 * @throws UnsupportedRepository If a blob is compressed and PHP lacks the zstd extension.
	 * @throws IndexTooLarge With the code restore_blob_memory if the first blob does not fit into the memory left, or a blob no longer does once the group has arrived.
	 * @throws StorageFailed With the code RangeFile::WRITE_FAILED if the range cannot be written to the private file.
	 */
	public static function read( Repository $repository, IndexSet $index, array $content, int $first, \Closure $write, RangeFile $file ): void {
		if ( $first < 0 || ! isset( $content[ $first ] ) ) {
			throw new FormatException( 'The restore blob cursor is outside its file.' );
		}
		$memory    = $repository->memory();
		$since     = MemoryBudget::mark();
		$room      = null === $memory ? PHP_INT_MAX : $memory->measure();
		$given     = false;
		$locations = [];
		$pack      = null;
		$offset    = 0;
		$length    = 0;
		for ( $number = $first; isset( $content[ $number ] ) && $number - $first < self::MAX_BLOBS; ++$number ) {
			$location = $index->find( $content[ $number ], BlobType::Data );
			if ( null === $location ) {
				throw new FormatException( 'A selected file references a missing data blob.' );
			}
			$entry = $location->entry;
			if ( $entry->length < Cipher::OVERHEAD || $entry->length > self::max_length( $entry ) || $entry->uncompressed_length > RabinChunker::MAX_SIZE || $entry->offset < 0 || $entry->offset > PHP_INT_MAX - $entry->length ) {
				throw new FormatException( 'A selected file has an invalid or oversized data blob.' );
			}
			if ( $entry->uncompressed_length > 0 && ! Compression::available() ) {
				// Refused before the memory left is asked for a decoding that cannot happen.
				throw new UnsupportedRepository( 'The repository contains compressed data and PHP lacks the zstd extension.' );
			}
			if ( null !== $pack && ( ! $pack->equals( $location->pack ) || $entry->offset !== $offset + $length || $entry->length > self::MAX_BYTES - $length ) ) {
				break;
			}
			// With memory enough, a plain bound fits and the blob is not counted.
			if ( null !== $memory && ! MemoryBudget::plainly_fits( $entry, $room ) ) {
				$need = MemoryBudget::blob( $entry, $room );
				if ( $need > $room && ! $given ) {
					$given = true;
					$room  = $memory->measure( true );
					$since = MemoryBudget::lowered( $since );
					$need  = MemoryBudget::blob( $entry, $room );
				}
				if ( $need > $room ) {
					if ( null === $pack ) {
						MemoryBudget::refuse_blob(
							[
								'memory_limit' => $memory->limit,
								'available'    => $room,
								'blob_bytes'   => $need,
								'moment'       => 'before_download',
							]
						);
					}
					break;
				}
			}
			if ( null === $pack ) {
				$pack   = $location->pack;
				$offset = $entry->offset;
			}
			$locations[ $number ] = $entry;
			$length              += $entry->length;
		}
		if ( null === $pack ) {
			throw new FormatException( 'The restore could not plan a data range.' );
		}
		$file->load( $repository->backend(), $pack->hex(), $offset, $length );
		foreach ( $locations as $number => $entry ) {
			if ( null !== $memory ) {
				self::still_fits( $memory, $entry, $since );
			}
			try {
				// The stored bytes are a temporary value: open_blob() lets them go before it decodes.
				$plain = PackReader::open_blob( $repository->cipher(), $entry, $file->read( $entry->offset - $offset, $entry->length ) );
			} catch ( InsufficientDecodingMemory $error ) {
				// Not damage: decoding takes more than the budget counted for the blob's entry, as for
				// a frame without a declared size and with a large window, or other code took memory.
				MemoryBudget::refuse_blob(
					[
						'blob_bytes' => null === $memory ? 0 : MemoryBudget::blob( $entry ),
						'moment'     => 'decoding',
					],
					$error
				);
			}
			if ( strlen( $plain ) > RabinChunker::MAX_SIZE ) {
				throw new FormatException( 'A restored data blob exceeds the chunk size limit.' );
			}
			$write( $number, $plain );
			unset( $plain );
		}
	}

	/**
	 * Measures again, once the group has arrived, whether opening the next blob fits into the
	 * memory left (MemoryBudget::blob()). A block that the blobs before it emptied and that PHP
	 * keeps in its cache is counted in the reserved memory, but takes this blob's strings that go
	 * into blocks: PHP is asked about its free pages where it holds such blocks
	 * (MemoryBudget::kept()), so that the group the plan let through is read. Where PHP gave back
	 * (here or at the plan), the mark is lowered to what PHP reserves afterwards, so that such a
	 * block is seen above it. With less than a block of room PHP gives back before it is asked:
	 * asking then has nothing but the block kept free beside it, and pages that other code's small
	 * strings left would be taken for such a block (MemoryBudget::MARGIN). What is refused is a
	 * blob for which other code took memory meanwhile.
	 *
	 * @param MemoryBudget                    $memory The job's budget.
	 * @param PackEntry                       $entry  The blob.
	 * @param array{reserved: int, used: int} $since  The memory when the group was planned, lowered where PHP gave memory back since.
	 * @throws IndexTooLarge With the code restore_blob_memory if it no longer fits.
	 */
	private static function still_fits( MemoryBudget $memory, PackEntry $entry, array &$since ): void {
		$room = $memory->measure();
		if ( MemoryBudget::plainly_fits( $entry, $room ) ) {
			return;
		}
		$given = $room < MemoryBudget::BLOCK;
		if ( $given ) {
			// With less than a block of room, asking PHP could take the block kept free (MemoryBudget::MARGIN):
			// PHP gives back first, which lets go of the pages that kept() would take for a block.
			$room  = $memory->measure( true );
			$since = MemoryBudget::lowered( $since );
		}
		$need = MemoryBudget::blob( $entry, $room, $memory->kept( $since ) );
		if ( $need > $room && ! $given ) {
			$room  = $memory->measure( true );
			$since = MemoryBudget::lowered( $since );
			$need  = MemoryBudget::blob( $entry, $room, $memory->kept( $since ) );
		}
		if ( $need > $room ) {
			MemoryBudget::refuse_blob(
				[
					'memory_limit' => $memory->limit,
					'available'    => $room,
					'blob_bytes'   => $need,
					'moment'       => 'after_download',
				]
			);
		}
	}
}
