<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Tests\Support\GiveBacks;
use BackupsForRestic\Tests\Support\InMemoryBackend;
use PHPUnit\Framework\TestCase;

/**
 * Repository::load_tree() decodes the nodes of a tree only where what that takes fits beside
 * the memory in use (Repository::tree_guard()): a tree whose text was downloaded and opened can
 * still be one whose nodes need many times its length, and that ended in PHP's fatal error.
 */
final class TreeGuardTest extends TestCase {

	private Repository $repository;

	protected function setUp(): void {
		$this->repository = Repository::initialize( new InMemoryBackend(), 'secret', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
	}

	protected function tearDown(): void {
		unset( $this->repository );
	}

	/**
	 * A tree of nodes with a member that lists the given number of zeros: its text is two bytes for
	 * each, and decoding a node takes about 86 for each (TreeCodec::parsing()).
	 *
	 * @param list<int> $zeros For each node, how many zeros its member lists.
	 * @return array{IndexSet, Id, string} The index, the tree's ID and its text.
	 */
	private function tree( array $zeros ): array {
		$nodes = [];
		foreach ( $zeros as $number => $count ) {
			$nodes[] = '{"name":"' . $number . '","type":"file","x":[' . implode( ',', array_fill( 0, $count, '0' ) ) . ']}';
		}
		$text  = '{"nodes":[' . implode( ',', $nodes ) . "]}\n";
		$store = new BlobStore( $this->repository, new IndexSet() );
		$id    = $store->save( BlobType::Tree, $text );
		$store->flush();
		$store->write_index();
		return [ $this->repository->load_index(), $id, $text ];
	}

	/**
	 * A budget that leaves the given room beside the memory reserved once PHP gave back what it
	 * keeps (MemoryBudget::measure(), GiveBacks::reserved()).
	 */
	private static function budget( GiveBacks $gives, int $room ): MemoryBudget {
		return $gives->budget( GiveBacks::reserved() + MemoryBudget::MARGIN + $room );
	}

	/**
	 * A tree that was downloaded and opened, and one of whose nodes then does not fit, is refused as
	 * a folder listing that does not fit, with its ID, before the node is decoded. The node takes
	 * about six times the room, more than PHP can give back of what the reads free.
	 */
	public function test_a_tree_whose_node_does_not_fit_is_refused_before_the_node_is_decoded(): void {
		[ $index, $id, $text ] = $this->tree( [ 100, 300000 ] );
		$gives                 = new GiveBacks();
		$this->repository->limit_memory( self::budget( $gives, 4194304 ) );
		self::assertSame( $text, $this->repository->load_blob( $index, BlobType::Tree, $id ), 'The text fits.' );
		try {
			$this->repository->load_tree( $index, $id );
			self::fail( 'The second node does not fit.' );
		} catch ( IndexTooLarge $refused ) {
			$context = $refused->context();
			self::assertSame( 'A folder listing of the snapshot does not fit beside the memory already in use.', $refused->getMessage() );
			self::assertSame( [ 'tree', 'memory_limit', 'available', 'parsing_bytes', 'moment', 'code' ], array_keys( $context ) );
			self::assertSame( $id->hex(), $context['tree'] );
			self::assertSame( 'parsing', $context['moment'] );
			self::assertSame( 'tree_memory', $context['code'] );
			$second = strpos( $text, ',{"name":"1"' ) + 1;
			self::assertSame( TreeCodec::parsing( $text, $second, strlen( $text ) - 3 - $second ) + TreeCodec::LIST_GROWTH, $context['parsing_bytes'] );
			self::assertLessThan( $context['parsing_bytes'], $context['available'] );
		}
	}

	/**
	 * PHP is asked to give back what it keeps once for a tree: where that makes room, the node is
	 * decoded, and a later node that does not fit then is refused without asking again. The next
	 * tree asks again.
	 */
	public function test_php_gives_back_once_for_a_tree(): void {
		$held  = str_repeat( 'h', 16 * 1048576 );
		$asked = 0;
		$this->repository->limit_memory(
			new MemoryBudget(
				memory_get_usage( true ) + MemoryBudget::MARGIN + 4194304,
				static function () use ( &$held, &$asked ): void {
					++$asked;
					$held = null;
				}
			)
		);
		$guard = $this->repository->tree_guard( Id::of( 'a tree' ) );
		self::assertNotNull( $guard );
		$guard( 8388608 );
		self::assertSame( 1, $asked, 'The node fitted once PHP gave back.' );
		$guard( 1024 );
		self::assertSame( 1, $asked, 'A node that fits asks nothing.' );
		try {
			$guard( 64 * 1048576 );
			self::fail( 'The node does not fit.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( 'tree_memory', $refused->context()['code'] ?? null );
		}
		self::assertSame( 1, $asked, 'Refused without asking again.' );
		$held = str_repeat( 'h', 16 * 1048576 );
		$next = $this->repository->tree_guard( Id::of( 'another tree' ) );
		self::assertNotNull( $next );
		$next( 8388608 );
		self::assertSame( 2, $asked, 'The next tree asks again.' );
	}

	/**
	 * A node may take all the room that is left, and not a byte more.
	 */
	public function test_a_node_may_take_the_room_left_and_no_more(): void {
		$budget = ( new GiveBacks() )->budget( memory_get_usage( true ) + MemoryBudget::MARGIN + 8388608 );
		$this->repository->limit_memory( $budget );
		$guard = $this->repository->tree_guard( Id::of( 'a tree' ) );
		self::assertNotNull( $guard );
		$budget->measure( true );
		$room = $budget->measure();
		$guard( $room );
		try {
			$guard( $room + 1 );
			self::fail( 'A byte more than the room was taken.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( $room, $refused->context()['available'] ?? null );
		}
	}

	/**
	 * What the caller keeps free beside the tree counts with each node: a node may take the room
	 * left beside it, and not a byte more, and the refusal counts both.
	 */
	public function test_what_the_caller_keeps_free_counts_with_each_node(): void {
		$budget = ( new GiveBacks() )->budget( memory_get_usage( true ) + MemoryBudget::MARGIN + 8388608 );
		$this->repository->limit_memory( $budget );
		$beside = 3 * 1048576;
		$guard  = $this->repository->tree_guard( Id::of( 'a tree' ), $beside );
		self::assertNotNull( $guard );
		$budget->measure( true );
		$room = $budget->measure();
		$guard( $room - $beside );
		try {
			$guard( $room - $beside + 1 );
			self::fail( 'A byte more than the room beside what the caller keeps was taken.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( $room, $refused->context()['available'] ?? null );
			self::assertSame( $room + 1, $refused->context()['parsing_bytes'] ?? null );
		}
	}

	/**
	 * A tree that fits by itself is refused where the caller keeps more free beside it than is
	 * left, four times as much, before its first node is decoded.
	 */
	public function test_a_tree_is_refused_where_what_the_caller_keeps_free_leaves_no_room(): void {
		[ $index, $id ] = $this->tree( [ 100 ] );
		$this->repository->limit_memory( self::budget( new GiveBacks(), 4194304 ) );
		self::assertCount( 1, $this->repository->load_tree( $index, $id ) );
		try {
			$this->repository->load_tree( $index, $id, 16777216 );
			self::fail( 'The tree was decoded beside more than the room left.' );
		} catch ( IndexTooLarge $refused ) {
			self::assertSame( 'tree_memory', $refused->context()['code'] ?? null );
			self::assertSame( $id->hex(), $refused->context()['tree'] ?? null );
			self::assertGreaterThan( 16777216, $refused->context()['parsing_bytes'] ?? 0 );
		}
	}

	/**
	 * Without a budget, nothing is measured.
	 */
	public function test_without_a_budget_nothing_is_measured(): void {
		self::assertNull( $this->repository->tree_guard( Id::of( 'a tree' ) ) );
	}
}
