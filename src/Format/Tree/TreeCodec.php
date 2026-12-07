<?php
/**
 * Tree blobs.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Format\Tree;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Format\JsonText;
use BackupsForRestic\Support\GoJson;

defined( 'ABSPATH' ) || exit;

/**
 * A tree blob is the JSON listing of one directory: {"nodes":[…]} followed by a newline, with
 * nodes strictly ordered by name (byte order) as restic's TreeJSONBuilder requires.
 */
final class TreeCodec {

	/**
	 * What appending a Node to the list of a tree's Nodes takes for each Node already in it, at
	 * most. When the list is full, PHP makes places of 16 bytes for twice as many Nodes and copies
	 * the old places while they are still there: 32 bytes for each Node, with the allocator's
	 * rounding up to a quarter more below 4 KiB and up to a page more beyond (16 bytes for each
	 * place and 8 for the list, so that 128 Nodes grow to 4,104 bytes, which take two pages). That
	 * is at most 64 bytes for each Node in the list.
	 */
	public const int LIST_GROWTH = 64;

	/**
	 * Encodes nodes into a tree blob.
	 *
	 * @param list<Node> $nodes Nodes sorted by name.
	 * @return string Tree blob.
	 * @throws InvalidArgument If nodes are not strictly ordered by name.
	 */
	public static function encode( array $nodes ): string {
		$parts    = [];
		$previous = null;
		foreach ( $nodes as $node ) {
			if ( null !== $previous && strcmp( $node->name, $previous ) <= 0 ) {
				throw new InvalidArgument( 'Tree nodes must be sorted by name and unique.' );
			}
			$previous = $node->name;
			$parts[]  = $node->to_json();
		}
		return '{"nodes":[' . implode( ',', $parts ) . "]}\n";
	}

	/**
	 * Decodes a tree blob node by node. The text is checked as a whole first, without making any
	 * of its values (GoJson::validate()), though PHP's checker copies each string in turn, at
	 * most the text's length, which reading the text counted already and has let go by then: two
	 * of the three copies of a download, the decoder's second copy of a compressed tree's content
	 * (Compression::copies()), or what opening a cached listing took (TreeCache::fits()). Then
	 * only the members of the outermost object are walked to find its node list, decoding only
	 * names that can spell it (JsonText::last_member()), and each node is decoded from its own
	 * text and made into a Node before the next one. Decoded as a whole, a tree held its text,
	 * every node as a decoded array and every Node at once, about 3.3 KiB for an entry of 400
	 * bytes; node by node it holds its text, the Nodes and one decoded array, about 1.4 KiB for
	 * such an entry.
	 *
	 * Before each node is decoded, $reserve is told what that takes beside the memory in use, at
	 * most (parsing(), and the growth of the list of Nodes); it may refuse, and then nothing of the
	 * node has been made.
	 *
	 * The outermost value must be an object, and a node list must be a list in the text, as restic
	 * reads a tree: a list without members or an object whose names are 0, 1 and so on is the same
	 * array as a list once decoded, so the text says which it is. An absent or null node list is an
	 * empty tree. With a name that comes more than once, the last member decides, as for PHP's
	 * decoder.
	 *
	 * @param string                     $blob    Tree blob.
	 * @param (\Closure(int): void)|null $reserve Told, before each node is decoded, how many bytes that takes beside the memory in use; may refuse.
	 * @return list<Node> Nodes.
	 * @throws FormatException If the blob is not a tree or its names are not strictly ordered.
	 */
	public static function decode( string $blob, ?\Closure $reserve = null ): array {
		GoJson::validate( $blob );
		$start = strspn( $blob, JsonText::SPACE );
		if ( '{' !== $blob[ $start ] ) {
			throw new FormatException( 'Repository object is not a JSON object.' );
		}
		$list = JsonText::last_member( $blob, $start, 'nodes' )[1];
		if ( null !== $list && 'n' !== $blob[ $list ] && '[' !== $blob[ $list ] ) {
			throw new FormatException( 'Tree blob has no node list.' );
		}

		$result   = [];
		$previous = null;
		// Without a list there are no nodes; in a valid text only commas and spaces lie between them.
		for ( $position = null !== $list && '[' === $blob[ $list ] ? $list + 1 : strlen( $blob ); ; $position = $end + 1 ) {
			$position += strspn( $blob, JsonText::SPACE . ',', $position );
			$char      = $blob[ $position ] ?? ']';
			if ( ']' === $char ) {
				break;
			}
			// The text is valid (GoJson::validate() above), so every node ends before the text does.
			$end = match ( $char ) {
				'{', '[' => JsonText::container_end( $blob, $position ),
				'"'      => JsonText::string_end( $blob, $position ),
				default  => $position + strcspn( $blob, ',]' . JsonText::SPACE, $position ) - 1,
			} ?? strlen( $blob );
			$length = $end + 1 - $position;
			if ( null !== $reserve ) {
				$reserve( self::parsing( $blob, $position, $length ) + self::LIST_GROWTH * count( $result ) );
			}
			$node = GoJson::decode( substr( $blob, $position, $length ), 2 );
			if ( ! is_array( $node ) ) {
				throw new FormatException( 'Tree blob contains an invalid node.' );
			}
			$decoded = Node::from_array( $node );
			unset( $node );
			if ( null !== $previous && strcmp( $decoded->name, $previous ) <= 0 ) {
				throw new FormatException( 'Tree nodes must be sorted by name and unique.' );
			}
			$previous = $decoded->name;
			$result[] = $decoded;
		}
		return $result;
	}

	/**
	 * What decoding one node of a tree's text takes beside the memory in use, at most (decode()),
	 * counted from the characters of its text: a copy of the text, as long as itself; for each list
	 * and object, which PHP's decoder makes with a table of 56 bytes and room for eight members,
	 * 376 bytes for an object, and its place in the list or object that holds it, 456 bytes; for
	 * each further member a place of up to 40 bytes, twice that while its table grows, 80 bytes
	 * for each comma; for each string, of which there are half as many as quotes, its bytes and 32,
	 * in PHP's bins up to a quarter more, five fourths of the text and 20 bytes for each quote; and
	 * the Node made of it, which holds its strings, its name unquoted and for each ID of its
	 * content an object of about 140 bytes for 67 bytes of text: four times the text and 4 KiB.
	 * Brackets, commas and quotes inside strings are counted as well, so the bound is only larger
	 * for them. Measured on PHP 8.3 to 8.6 (TreeMemoryTest), decoding and the Node take 6.5 bytes
	 * for each byte of a node of 400 bytes as a backup writes it, and at most 108 for lists nested
	 * in each other; the bound is 24 and 231 bytes for these.
	 *
	 * @param string $text   The tree's text.
	 * @param int    $start  First byte of the node's text.
	 * @param int    $length Length of the node's text.
	 * @return int Bytes.
	 */
	public static function parsing( string $text, int $start, int $length ): int {
		$containers = substr_count( $text, '{', $start, $length ) + substr_count( $text, '[', $start, $length );
		$commas     = substr_count( $text, ',', $start, $length );
		$quotes     = substr_count( $text, '"', $start, $length );
		return 456 * $containers + 80 * ( $commas + 1 ) + 20 * $quotes + intdiv( 25 * $length, 4 ) + 4096;
	}
}
