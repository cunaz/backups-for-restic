<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Tests\Support\WholeTreeDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TreeCodec::decode() reads a tree node by node, so that the text of a tree from the repository
 * never takes several times its length at once (threat T-19). It reads every tree as a decoder
 * of the whole text does (WholeTreeDecoder), and before each node it tells a budget what
 * decoding that node takes.
 */
final class TreeCodecTest extends TestCase {

	/**
	 * The name spelled with an escape for each of its bytes, the longest spelling that JSON has
	 * for it.
	 */
	private static function escaped( string $name ): string {
		$text = '';
		foreach ( str_split( $name ) as $byte ) {
			// chr( 92 ) avoids a literal backslash-u sequence in this file.
			$text .= chr( 92 ) . sprintf( 'u%04x', ord( $byte ) );
		}
		return '"' . $text . '"';
	}

	/**
	 * Trees and what they hold: the names of their nodes, or the message of the refusal. Where the
	 * text and PHP's arrays disagree, the text decides, as for restic, which reads a tree's text
	 * into a struct with a list of nodes: a list is not a tree, and an object is not a node list,
	 * even where PHP's decoder makes the same array of them.
	 *
	 * @return iterable<string, array{string, list<string>|string}>
	 */
	public static function trees(): iterable {
		$a = '{"name":"a","type":"file"}';
		$b = '{"name":"b","type":"file"}';
		yield 'as the plugin writes it' => [
			TreeCodec::encode( [ new Node( 'a', NodeType::File, size: 5, content: [ Id::of( 'a' ) ] ), new Node( 'b', NodeType::Dir, subtree: Id::of( 'b' ) ), new Node( 'c', NodeType::Symlink, link_target: '../a' ) ] ),
			[ 'a', 'b', 'c' ],
		];
		yield 'with spaces around every token' => [ " \n\t{ \"nodes\" :\r\n[ " . $a . " ,\n " . $b . " ] } \n", [ 'a', 'b' ] ];
		yield 'without a node list' => [ '{}', [] ];
		yield 'with a null node list' => [ '{"nodes":null}', [] ];
		yield 'with an empty node list' => [ '{"nodes":[ ]}', [] ];
		yield 'with members before and after the node list' => [ '{"a":{"nodes":[1]},"nodes":[' . $a . '],"z":[[{"nodes":2}],"]"]}', [ 'a' ] ];
		yield 'with brackets, quotes and backslashes in strings' => [ '{"nodes":[{"name":"a]}{[,","type":"file","user":"\"{["},{"name":"b","type":"symlink","linktarget":"\\\\\"]}"}]}', [ 'a]}{[,', 'b' ] ];
		yield 'with two node lists, of which the last decides' => [ '{"nodes":[' . $a . '],"nodes":[' . $b . ']}', [ 'b' ] ];
		yield 'with a null node list after a node list' => [ '{"nodes":[' . $a . '],"nodes":null}', [] ];
		yield 'with the name of the node list escaped' => [ '{' . self::escaped( 'nodes' ) . ':[' . $a . ']}', [ 'a' ] ];
		yield 'with names that begin with a NUL character' => [ '{"\u0000":1,"nodes":[{"\u0000":2,"name":"a","type":"file"}]}', [ 'a' ] ];
		yield 'with a member named 0 beside the node list' => [ '{"0":' . $a . ',"nodes":[]}', [] ];
		yield 'with a member named 0 and no node list' => [ '{"0":' . $a . '}', [] ];
		yield 'with a node that has a member named nodes' => [ '{"nodes":[{"name":"a","type":"file","nodes":[' . $b . ']}]}', [ 'a' ] ];
		yield 'nested as deep as the decoder reads' => [ '{"nodes":[{"name":"a","type":"file","x":' . str_repeat( '[', 60 ) . str_repeat( ']', 60 ) . '}]}', [ 'a' ] ];
		yield 'nested a level deeper' => [ '{"nodes":[{"name":"a","type":"file","x":' . str_repeat( '[', 61 ) . str_repeat( ']', 61 ) . '}]}', 'Repository object is not valid JSON.' ];
		yield 'with a comma after the last node' => [ '{"nodes":[' . $a . ',]}', 'Repository object is not valid JSON.' ];
		yield 'with a value after the object' => [ '{"nodes":[]} {}', 'Repository object is not valid JSON.' ];
		yield 'with an integer beyond 64 bits as a name' => [ '{"0":{9223372036854775808:0},"nodes":[]}', 'Repository object is not valid JSON.' ];
		yield 'with a name that is not UTF-8' => [ "{\"nodes\":[{\"name\":\"\xff\",\"type\":\"file\"}]}", 'Repository object is not valid JSON.' ];
		yield 'that is a list' => [ '[]', 'Repository object is not a JSON object.' ];
		yield 'that is a list of nodes' => [ ' [' . $a . ']', 'Repository object is not a JSON object.' ];
		yield 'that is a string' => [ ' "nodes" ', 'Repository object is not a JSON object.' ];
		yield 'that is null' => [ 'null', 'Repository object is not a JSON object.' ];
		yield 'with a node list that is an empty object' => [ '{"nodes":{}}', 'Tree blob has no node list.' ];
		yield 'with a node list that is an object of numbered nodes' => [ '{"nodes":{"0":' . $a . '}}', 'Tree blob has no node list.' ];
		yield 'with a node list that is a string' => [ '{"nodes":"[]"}', 'Tree blob has no node list.' ];
		yield 'with a node list that is a number' => [ '{"nodes":0}', 'Tree blob has no node list.' ];
		yield 'with a node list that is false' => [ '{"nodes":false}', 'Tree blob has no node list.' ];
		yield 'with a node that is a number' => [ '{"nodes":[1]}', 'Tree blob contains an invalid node.' ];
		yield 'with a node that is null' => [ '{"nodes":[null]}', 'Tree blob contains an invalid node.' ];
		yield 'with a node that is a string with a comma and a bracket' => [ '{"nodes":["a, ]b"]}', 'Tree blob contains an invalid node.' ];
		yield 'with a node that is true after a node' => [ '{"nodes":[' . $a . ', true ]}', 'Tree blob contains an invalid node.' ];
		yield 'with a node that is an empty list' => [ '{"nodes":[[]]}', 'Tree node lacks name or type.' ];
		yield 'with a node that is a list holding a node' => [ '{"nodes":[[' . $a . ']]}', 'Tree node lacks name or type.' ];
		yield 'with names out of order' => [ '{"nodes":[' . $b . ',' . $a . ']}', 'Tree nodes must be sorted by name and unique.' ];
		yield 'with a name twice' => [ '{"nodes":[' . $a . ',' . $a . ']}', 'Tree nodes must be sorted by name and unique.' ];
	}

	/**
	 * @param string              $blob     Tree blob.
	 * @param list<string>|string $expected Names of the nodes, or the message of the refusal.
	 */
	#[DataProvider( 'trees' )]
	public function test_a_tree_is_read_node_by_node_as_its_whole_text_reads( string $blob, array|string $expected ): void {
		try {
			$names = array_map( static fn ( Node $node ): string => $node->name, WholeTreeDecoder::compare( $blob ) );
		} catch ( FormatException | InvalidArgument $refused ) {
			self::assertSame( $expected, $refused->getMessage() );
			return;
		}
		self::assertSame( $expected, $names );
	}

	/**
	 * Before each node the budget is told what decoding it takes beside the memory in use: what
	 * TreeCodec::parsing() counts in the node's text, and 64 bytes for each Node already made,
	 * for the list of Nodes to grow.
	 */
	public function test_a_budget_is_told_before_each_node_what_decoding_it_takes(): void {
		$nodes = [
			new Node( 'a', NodeType::File, size: 5, content: [ Id::of( 'a' ) ] ),
			new Node( 'b', NodeType::Dir, subtree: Id::of( 'b' ) ),
			new Node( 'c', NodeType::Symlink, link_target: '../a' ),
		];
		$blob  = TreeCodec::encode( $nodes );
		$told  = [];
		$read  = TreeCodec::decode(
			$blob,
			static function ( int $bytes ) use ( &$told ): void {
				$told[] = $bytes;
			}
		);
		self::assertEquals( $nodes, $read );
		$start    = strlen( '{"nodes":[' );
		$expected = [];
		foreach ( $nodes as $count => $node ) {
			$length     = strlen( $node->to_json() );
			$expected[] = TreeCodec::parsing( $blob, $start, $length ) + 64 * $count;
			$start     += $length + 1;
		}
		self::assertSame( $expected, $told );
	}

	/**
	 * A budget that refuses stops the decoding before the node is decoded: here the second node
	 * lacks its type, and what comes out is the budget's refusal.
	 */
	public function test_a_budget_that_refuses_stops_the_decoding_before_the_node(): void {
		$calls  = 0;
		$refuse = new \OverflowException( 'No room for the second node.' );
		try {
			TreeCodec::decode(
				'{"nodes":[{"name":"a","type":"file"},{"name":"b"}]}',
				static function ( int $bytes ) use ( &$calls, $refuse ): void {
					if ( 2 === ++$calls ) {
						throw $refuse;
					}
				}
			);
			self::fail( 'The budget refused.' );
		} catch ( \OverflowException $refused ) {
			self::assertSame( $refuse, $refused );
		}
		self::assertSame( 2, $calls );
	}

	/**
	 * The budget is told what a node's own text takes, without the spaces after it: here a
	 * number, which is then no node.
	 */
	public function test_a_budget_is_told_what_a_node_takes_without_the_spaces_after_it(): void {
		$blob = '{"nodes":[ 12345   , 6]}';
		$told = [];
		try {
			TreeCodec::decode(
				$blob,
				static function ( int $bytes ) use ( &$told ): void {
					$told[] = $bytes;
				}
			);
			self::fail( 'A number is no node.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'Tree blob contains an invalid node.', $refused->getMessage() );
		}
		self::assertSame( [ TreeCodec::parsing( $blob, 11, 5 ) ], $told );
	}

	/**
	 * What decoding a node takes is counted from the characters of its text and only of its text:
	 * 456 bytes for each list or object, 80 for each comma and 80 more, 20 for each quote, six and
	 * a quarter for each byte, and 4 KiB.
	 */
	public function test_what_decoding_a_node_takes_is_counted_from_its_characters(): void {
		$node = '{"name":"a","type":"file","content":["ab"]}';
		// Two containers, two commas, twelve quotes and 43 bytes: 912 + 240 + 240 + 268 + 4096.
		self::assertSame( 5756, TreeCodec::parsing( '[{"x":' . $node . ',"y"]', 6, 43 ) );
	}
}
