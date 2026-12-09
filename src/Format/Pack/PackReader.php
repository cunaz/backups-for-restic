<?php
/**
 * Pack parsing.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Format\Pack;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Support\Bytes;

defined( 'ABSPATH' ) || exit;

/**
 * Reads pack headers and opens blobs. All sizes come from the server and are checked before
 * use, so a malicious or corrupted pack cannot make the plugin read out of bounds or allocate
 * unbounded memory.
 */
final class PackReader {

	/** Largest stored data blob accepted (restic chunks are at most 8 MiB). */
	public const int MAX_BLOB_LENGTH = 67108864;

	/**
	 * Largest stored tree accepted. A tree is the listing of one folder, which restic writes as
	 * one blob however many entries the folder has: its only bound is the 32-bit length of a pack
	 * header entry. The plugin reads a tree as one range of a data file and decodes it in memory,
	 * so it reads a tree of up to 128 MiB, the largest pack that restic writes by its pack size
	 * (MaxPackSize), the longest range of a data file that the plugin asks for
	 * (Backend\RestBackend) and the most content that it decompresses (Format\Compression): the
	 * listing of a folder of about 300,000 entries. Below that, the job's memory decides.
	 */
	public const int MAX_TREE_LENGTH = 134217728;

	/**
	 * The largest stored blob of a type that the plugin reads (MAX_BLOB_LENGTH, MAX_TREE_LENGTH).
	 *
	 * @param BlobType $type Blob type.
	 * @return int Bytes.
	 */
	public static function max_length( BlobType $type ): int {
		return BlobType::Tree === $type ? self::MAX_TREE_LENGTH : self::MAX_BLOB_LENGTH;
	}

	/**
	 * Reads the header length from the last four bytes of a pack.
	 *
	 * @param string $last_four_bytes Last four bytes.
	 * @param int    $pack_size       Size of the pack.
	 * @return int Length of the sealed header.
	 * @throws FormatException If the length is impossible.
	 */
	public static function header_length( string $last_four_bytes, int $pack_size ): int {
		$length = Bytes::read_uint32_le( $last_four_bytes );
		if ( $length < Cipher::OVERHEAD || $length + 4 > $pack_size || $length + 4 > PackWriter::MAX_HEADER_SIZE ) {
			FormatException::raise( 'Pack header length is invalid.', [ 'length' => $length ] );
		}
		return $length;
	}

	/**
	 * Decrypts and parses a pack header.
	 *
	 * @param Cipher $cipher        Cipher with the master key.
	 * @param string $sealed_header Sealed header (without the trailing length).
	 * @param int    $pack_size     Size of the pack.
	 * @return list<PackEntry> Entries with offsets.
	 * @throws FormatException If the header is malformed or entries exceed the pack.
	 */
	public static function read_header( Cipher $cipher, string $sealed_header, int $pack_size ): array {
		$header  = $cipher->open( $sealed_header );
		$limit   = $pack_size - strlen( $sealed_header ) - 4;
		$entries = [];
		$offset  = 0;
		$cursor  = 0;
		$length  = strlen( $header );

		while ( $cursor < $length ) {
			$type_byte  = ord( $header[ $cursor ] );
			$compressed = $type_byte >= 2;
			$entry_size = $compressed ? 41 : 37;
			if ( $type_byte > 3 || $cursor + $entry_size > $length ) {
				throw new FormatException( 'Pack header contains an invalid entry.' );
			}

			$type         = 1 === ( $type_byte & 1 ) ? BlobType::Tree : BlobType::Data;
			$stored       = Bytes::read_uint32_le( $header, $cursor + 1 );
			$uncompressed = $compressed ? Bytes::read_uint32_le( $header, $cursor + 5 ) : 0;
			$id           = Id::from_bytes( substr( $header, $cursor + $entry_size - 32, 32 ) );
			if ( $stored < Cipher::OVERHEAD || $stored > self::max_length( $type ) || $offset + $stored > $limit ) {
				throw new FormatException( 'Pack header entry points outside the pack.' );
			}

			$entries[] = new PackEntry( $type, $id, $offset, $stored, $uncompressed );
			$offset   += $stored;
			$cursor   += $entry_size;
		}

		return $entries;
	}

	/**
	 * Opens a stored blob and verifies that its content matches its ID.
	 *
	 * The stored bytes are let go once they are decrypted: when the caller passes them as a
	 * temporary value, such as a slice of a downloaded range, a compressed blob is decoded
	 * beside its plaintext alone. When the decoder would find too little memory left, PHP first
	 * gives back the pages that strings freed since keep for reuse, as it does itself before it
	 * refuses an allocation, and the decoder measures after that; giving them back costs time
	 * in a heap of many small strings, so it is done only then.
	 *
	 * @param Cipher    $cipher Cipher with the master key.
	 * @param PackEntry $entry  Header entry.
	 * @param string    $sealed Stored bytes of the blob.
	 * @return string Plaintext.
	 * @throws InsufficientDecodingMemory If decoding the blob does not fit into the memory left.
	 * @throws FormatException If the content does not match the ID.
	 */
	public static function open_blob( Cipher $cipher, PackEntry $entry, string $sealed ): string {
		if ( strlen( $sealed ) !== $entry->length ) {
			throw new FormatException( 'Blob has an unexpected length.' );
		}

		$plaintext = $cipher->open( $sealed );
		unset( $sealed );
		if ( $entry->uncompressed_length > 0 ) {
			if ( Compression::decoding( $entry->uncompressed_length ) > Compression::free_memory() ) {
				gc_mem_caches();
			}
			$plaintext = Compression::decompress( $plaintext, $entry->uncompressed_length );
		}

		if ( ! Id::of( $plaintext )->equals( $entry->id ) ) {
			FormatException::raise( 'Blob content does not match its ID.', [ 'id' => $entry->id->hex() ] );
		}
		return $plaintext;
	}
}
