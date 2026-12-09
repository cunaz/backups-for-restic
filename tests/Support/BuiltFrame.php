<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

/**
 * zstd frames built block by block, for the edges of RFC 8878 that encoders write rarely or only
 * for large content: many small compressed blocks, a window larger than the content, several
 * frames in one object.
 *
 * A compressed block here holds no sequences, only literals that repeat one byte (RFC 8878,
 * 3.1.1.3.1.1, RLE_Literals_Block). Four bytes of block content then regenerate up to 4,095
 * bytes, so that a frame of 1,100 such blocks takes about 7.7 KB and declares 4.4 MB.
 */
final class BuiltFrame {

	/** Window_Descriptor of a window of 512 KiB, the one restic writes for larger objects. */
	public const int WINDOW_512_KIB = 0x48;

	/**
	 * Window_Descriptor of a window of 128 MiB, the largest that libzstd decodes by default in a
	 * frame without a declared size.
	 */
	public const int WINDOW_128_MIB = 0x88;

	/**
	 * A frame header without a dictionary or a checksum.
	 *
	 * @param int|null $size       Content size to declare in four bytes, or null for none.
	 * @param int|null $descriptor Window_Descriptor, or null for a single segment (needs a size).
	 * @return string Magic number, Frame_Header_Descriptor, window and size.
	 */
	public static function header( ?int $size, ?int $descriptor ): string {
		$flags = ( null === $size ? 0 : 0x80 ) | ( null === $descriptor ? 0x20 : 0 );
		return "\x28\xb5\x2f\xfd" . chr( $flags ) . ( null === $descriptor ? '' : chr( $descriptor ) ) . ( null === $size ? '' : pack( 'V', $size ) );
	}

	/**
	 * A compressed block that regenerates one byte repeated, from RLE literals and no sequences.
	 *
	 * @param string $byte  The byte.
	 * @param int    $count How often, 1 to 1,048,575.
	 * @param bool   $last  Whether the block ends its frame.
	 * @return string Block header and content.
	 */
	public static function literals( string $byte, int $count, bool $last ): string {
		if ( $count < 32 ) {
			$header = chr( 1 | $count << 3 );
		} elseif ( $count < 4096 ) {
			$header = chr( 1 | 4 | ( $count & 15 ) << 4 ) . chr( $count >> 4 );
		} else {
			$header = chr( 1 | 12 | ( $count & 15 ) << 4 ) . chr( ( $count >> 4 ) & 255 ) . chr( $count >> 12 );
		}
		return self::block( 2, $header . $byte . "\x00", $last );
	}

	/**
	 * A raw block.
	 *
	 * @param string $content Its bytes.
	 * @param bool   $last    Whether the block ends its frame.
	 * @return string Block header and content.
	 */
	public static function raw( string $content, bool $last ): string {
		return self::block( 0, $content, $last );
	}

	/**
	 * An RLE block.
	 *
	 * @param string $byte  The byte.
	 * @param int    $count How often.
	 * @param bool   $last  Whether the block ends its frame.
	 * @return string Block header and its byte.
	 */
	public static function rle( string $byte, int $count, bool $last ): string {
		return substr( pack( 'V', $count << 3 | 1 << 1 | ( $last ? 1 : 0 ) ), 0, 3 ) . $byte;
	}

	/**
	 * A frame of compressed blocks that regenerate the given number of bytes each, the last one
	 * the rest; block n repeats the letter n modulo 26 after "a".
	 *
	 * @param int      $content    Bytes of content, at least one.
	 * @param int      $piece      Bytes per block.
	 * @param bool     $sized      Whether the frame declares its size.
	 * @param int|null $descriptor Window_Descriptor, or null for a single segment.
	 * @return string Frame.
	 */
	public static function small_blocks( int $content, int $piece, bool $sized, ?int $descriptor ): string {
		$frame  = self::header( $sized ? $content : null, $descriptor );
		$blocks = intdiv( $content + $piece - 1, $piece );
		for ( $number = 0; $number < $blocks; ++$number ) {
			$frame .= self::literals( chr( 97 + $number % 26 ), min( $piece, $content - $piece * $number ), $blocks - 1 === $number );
		}
		return $frame;
	}

	/**
	 * What small_blocks() decodes to.
	 *
	 * @param int $content Bytes of content.
	 * @param int $piece   Bytes per block.
	 * @return string Content.
	 */
	public static function small_blocks_content( int $content, int $piece ): string {
		$decoded = '';
		for ( $number = 0; $piece * $number < $content; ++$number ) {
			$decoded .= str_repeat( chr( 97 + $number % 26 ), min( $piece, $content - $piece * $number ) );
		}
		return $decoded;
	}

	/**
	 * A block header and content.
	 *
	 * @param int    $type    Block_Type: 0 raw, 2 compressed.
	 * @param string $content Block_Content.
	 * @param bool   $last    Whether the block ends its frame.
	 * @return string Block.
	 */
	private static function block( int $type, string $content, bool $last ): string {
		return substr( pack( 'V', strlen( $content ) << 3 | $type << 1 | ( $last ? 1 : 0 ) ), 0, 3 ) . $content;
	}
}
