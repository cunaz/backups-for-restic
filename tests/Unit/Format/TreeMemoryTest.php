<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * What TreeCodec::decode() tells a budget before each node holds what decoding the node takes,
 * measured in two ways. The peak of what PHP's allocator gives out until the next node does not
 * show the moment in which PHP moves a growing table to a larger place while it holds both,
 * since zend_mm_realloc_slow() puts the peak back; a memory limit of what PHP has reserved, what
 * the budget was told and the block that the engine's budget keeps free (MemoryBudget::MARGIN)
 * counts that moment as well, and PHP ends with a fatal error if the bound is short. Each tree in
 * a process of its own, so that what PHP keeps of earlier tests does not count.
 */
final class TreeMemoryTest extends TestCase {

	/** The block that MemoryBudget::measure() keeps free beside the room it gives out. */
	private const int BLOCK = 2097152;

	/**
	 * Trees of nodes as a backup writes them, and of nodes whose decoding takes the most for each
	 * byte of their text: many small values, lists and objects nested as deep as the decoder
	 * reads, many members, long strings.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function trees(): iterable {
		foreach ( array_keys( self::shapes() ) as $name ) {
			yield $name => [ $name ];
		}
	}

	/**
	 * The trees, made when a test needs one, so that their text is not handed to its process.
	 *
	 * @return array<string, \Closure(): string>
	 */
	private static function shapes(): array {
		$one    = static fn ( string $value ): string => '{"nodes":[{"name":"a","type":"file","x":' . $value . '}]}';
		$many   = static fn ( string $value, int $count ): string => $one( '[' . implode( ',', array_fill( 0, $count, $value ) ) . ']' );
		$shapes = [
			'nodes as a backup writes them' => static function (): string {
				$nodes = [];
				for ( $number = 0; $number < 2000; ++$number ) {
					$time    = '2026-11-27T10:00:00.123456789+01:00';
					$nodes[] = new Node( sprintf( 'image-%06d-1024x768-scaled.jpg', $number ), NodeType::File, 0644, $time, $time, $time, 1000, 1000, 'www-data', 'www-data', 1234567, 2049, 12, 1, content: [ Id::of( (string) $number ) ] );
				}
				return TreeCodec::encode( $nodes );
			},
			'the shortest nodes'            => static fn (): string => '{"nodes":[' . implode( ',', array_map( static fn ( int $number ): string => '{"name":"' . sprintf( '%06d', $number ) . '","type":"file"}', range( 0, 19999 ) ) ) . "]}\n",
			'a file of 20,000 blobs'        => static fn (): string => '{"nodes":[{"name":"video.mp4","type":"file","content":[' . implode( ',', array_fill( 0, 20000, '"' . str_repeat( 'ab', 32 ) . '"' ) ) . ']}]}',
			'a member of 20,000 members'    => static fn (): string => $one( '{' . implode( ',', array_map( static fn ( int $number ): string => '"k' . $number . '":0', range( 1, 20000 ) ) ) . '}' ),
			'one list as deep as can be'    => static fn (): string => $one( str_repeat( '[', 60 ) . str_repeat( ']', 60 ) ),
			'one object as deep as can be'  => static fn (): string => $one( str_repeat( '{"":', 60 ) . '0' . str_repeat( '}', 60 ) ),
			'a name of 3 MB'                => static fn (): string => '{"nodes":[{"name":"' . str_repeat( 'n', 3000000 ) . '","type":"file"}]}',
			'a name of escaped characters'  => static fn (): string => '{"nodes":[{"name":"' . str_repeat( '\\u00e9', 300000 ) . '","type":"file"}]}',
			'strings just beyond a bin'     => static fn (): string => $many( '"' . str_repeat( 's', 3049 ) . '"', 2000 ),
		];
		foreach ( [ '0', '""', '"a"', '1.5', 'null', '99999999999999999999', '[]', '{}', '[0]', '[[]]', '{"":0}', '{"a":[]}' ] as $value ) {
			$shapes[ 'a list of 20,000 times ' . $value ] = static fn (): string => $many( $value, 20000 );
		}
		foreach ( [ 2, 10, 59 ] as $depth ) {
			$lists   = str_repeat( '[', $depth ) . '0' . str_repeat( ']', $depth );
			$objects = str_repeat( '{"":', $depth ) . '0' . str_repeat( '}', $depth );
			$mixed   = str_repeat( '[{"":', intdiv( $depth, 2 ) ) . '0' . str_repeat( '}]', intdiv( $depth, 2 ) );

			$shapes[ 'lists nested ' . $depth . ' deep' ]   = static fn (): string => $many( $lists, intdiv( 200000, strlen( $lists ) + 1 ) );
			$shapes[ 'objects nested ' . $depth . ' deep' ] = static fn (): string => $many( $objects, intdiv( 200000, strlen( $objects ) + 1 ) );
			$shapes[ 'both nested ' . $depth . ' deep' ]    = static fn (): string => $many( $mixed, intdiv( 200000, strlen( $mixed ) + 1 ) );
		}
		return $shapes;
	}

	/**
	 * Loads the code that decoding a node runs, which PHP keeps in the memory of the process the
	 * first time without opcache: that is not what decoding takes.
	 */
	private static function load_code(): void {
		TreeCodec::decode(
			TreeCodec::encode( [ new Node( 'a\n', NodeType::File, 0644, size: 1, content: [ Id::of( 'a' ) ] ), new Node( 'b', NodeType::Dir, subtree: Id::of( 'b' ) ) ] ),
			static function ( int $bytes ): void {}
		);
	}

	/**
	 * Every node is decoded within what the budget was told before it: by the peak until the next
	 * node, and under a memory limit that leaves PHP no more than that and one block.
	 */
	#[DataProvider( 'trees' )]
	#[RunInSeparateProcess]
	public function test_decoding_a_node_takes_no_more_than_the_budget_was_told( string $name ): void {
		self::load_code();
		$blob   = self::shapes()[ $name ]();
		$limit  = (string) ini_get( 'memory_limit' );
		$told   = [];
		$peaks  = [];
		$at     = 0;
		$finish = static function () use ( &$told, &$peaks, &$at ): void {
			if ( count( $peaks ) < count( $told ) ) {
				$peaks[] = memory_get_peak_usage() - $at;
			}
		};
		try {
			$nodes = TreeCodec::decode(
				$blob,
				static function ( int $bytes ) use ( &$told, &$at, $finish ): void {
					$finish();
					$told[] = $bytes;
					// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- This process of its own leaves the node no more than the engine's budget would.
					ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + $bytes + self::BLOCK ) );
					$at = memory_get_usage();
					memory_reset_peak_usage();
				}
			);
			$finish();
		} finally {
			ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The process's limit again.
		}
		self::assertCount( count( $nodes ), $told, 'The budget was told before each node.' );
		foreach ( $peaks as $number => $peak ) {
			self::assertLessThanOrEqual( $told[ $number ], $peak, 'Node ' . $number );
		}
	}

	/**
	 * Between two nodes only the Nodes made are held: here the first node's list of 100,000 numbers,
	 * which its Node does not keep, took 2 MiB while it was decoded.
	 */
	#[RunInSeparateProcess]
	public function test_only_the_nodes_made_are_held_from_one_node_to_the_next(): void {
		self::load_code();
		$blob   = '{"nodes":[{"name":"a","type":"file","x":[' . implode( ',', array_fill( 0, 100000, '0' ) ) . ']},{"name":"b","type":"file"}]}';
		$held   = [];
		$before = memory_get_usage();
		TreeCodec::decode(
			$blob,
			static function ( int $bytes ) use ( &$held, $before ): void {
				$held[] = memory_get_usage() - $before;
			}
		);
		self::assertCount( 2, $held );
		self::assertLessThan( 65536, $held[1] );
	}
}
