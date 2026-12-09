<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The key under which the review compares two destinations that an apply would create: no file
 * system can be asked about two names before the first exists, so below the deepest folder that
 * exists, which keeps its bytes, the names compare as they do with protected paths, at least as
 * loosely as any file system that takes several spellings for one name. Without the intl
 * extension a name that keeps characters outside ASCII compares by what canonical equivalence
 * cannot change in it, and so two such names that only differ there share a key: the cost of
 * not knowing how a file system normalizes them.
 */
final class PlannerCreationKeyTest extends TestCase {

	private string $live;

	protected function setUp(): void {
		$this->live = TempDir::create( 'creation-key' );
		mkdir( $this->live . '/Album' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->live );
	}

	private function key( string $path, bool $normalizer ): string {
		return ( new ApplyPlan( [ $this->live ], [], normalizer: $normalizer ) )->creation_key( $this->live . $path );
	}

	/**
	 * Two new paths that some file system takes for one, and whether the comparison uses intl.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function equatable(): array {
		$cases = [
			'full case folding'     => [ '/straße.txt', '/STRASSE.txt' ],
			'canonical equivalence' => [ "/caf\u{e9}.txt", "/cafe\u{301}.txt" ],
			'an ignorable'          => [ '/readme.txt', "/read\u{ad}me.txt" ],
			'a dotless i of NTFS'   => [ '/info.txt', "/\u{131}nfo.txt" ],
			'a new folder'          => [ '/Straße/photo.jpg', '/strasse/photo.jpg' ],
			'below an old folder'   => [ "/Album/caf\u{e9}.jpg", "/Album/cafe\u{301}.jpg" ],
		];
		$data  = [];
		foreach ( $cases as $name => [ $first, $second ] ) {
			$data[ $name . ', with intl' ]    = [ $first, $second, true ];
			$data[ $name . ', without intl' ] = [ $first, $second, false ];
		}
		$data['compatibility, with intl'] = [ "/\u{FF21}.txt", '/a.txt', true ];
		// What the comparison without intl costs: canonical equivalence could take both for one.
		$data['letters outside ASCII, without intl'] = [ "/M\u{fc}ller.pdf", "/M\u{f6}ller.pdf", false ];
		return $data;
	}

	#[DataProvider( 'equatable' )]
	public function test_two_new_paths_that_a_file_system_may_take_for_one_share_a_key( string $first, string $second, bool $normalizer ): void {
		if ( $normalizer && ! class_exists( \Normalizer::class ) ) {
			self::markTestSkipped( 'The comparison with intl needs the intl extension.' );
		}
		self::assertSame( $this->key( $first, $normalizer ), $this->key( $second, $normalizer ) );
	}

	/**
	 * Two new paths that every file system keeps apart, and whether the comparison uses intl.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function apart(): array {
		return [
			'other letters, with intl'              => [ "/M\u{fc}ller.pdf", "/M\u{f6}ller.pdf", true ],
			'an accent, without intl'               => [ "/caf\u{e9}.txt", '/cafe.txt', false ],
			'other ASCII letters, without intl'     => [ "/caf\u{e9}.txt", "/cof\u{e9}.txt", false ],
			'another folder, with intl'             => [ '/one/photo.jpg', '/two/photo.jpg', true ],
			// A folder that exists keeps its bytes: what the file system takes for it was asked.
			'an old and a new folder, without intl' => [ '/Album/photo.jpg', '/album/photo.jpg', false ],
		];
	}

	#[DataProvider( 'apart' )]
	public function test_two_new_paths_that_every_file_system_keeps_apart_have_keys_of_their_own( string $first, string $second, bool $normalizer ): void {
		if ( $normalizer && ! class_exists( \Normalizer::class ) ) {
			self::markTestSkipped( 'The comparison with intl needs the intl extension.' );
		}
		self::assertNotSame( $this->key( $first, $normalizer ), $this->key( $second, $normalizer ) );
	}

	public function test_the_key_starts_at_the_deepest_folder_that_exists(): void {
		self::assertSame( $this->live . "/Album\0Dnew\0Dphoto.jpg", $this->key( '/Album/New/Photo.jpg', true ) );
		self::assertSame( $this->live . "\0Dalbum\0Dphoto.jpg", $this->key( '/album/photo.jpg', false ) );
		// Without intl a name that keeps characters outside ASCII counts by the rest of it, marked
		// apart from the names whose key decides.
		self::assertSame( $this->live . "/Album\0Ucaf.jpg", $this->key( "/Album/Caf\u{e9}.jpg", false ) );
		// A link counts as existing, also one that leads nowhere.
		symlink( $this->live . '/missing', $this->live . '/Album/link' );
		self::assertSame( $this->live . "/Album/link\0Dx", $this->key( '/Album/link/x', true ) );
		self::assertSame( $this->live . '/Album/link' . "\0", $this->key( '/Album/link', true ) );
	}

	public function test_a_link_that_another_process_removed_counts_as_new(): void {
		$plan = new ApplyPlan( [ $this->live ], [] );
		symlink( $this->live . '/missing', $this->live . '/Album/New' );
		// PHP keeps what lstat() found at the last path it looked at (file_exists() asks anew),
		// and another process removes the link without PHP noticing.
		self::assertTrue( is_link( $this->live . '/Album/New' ) );
		$child = proc_open( [ PHP_BINARY, '-n', '-r', 'exit( unlink( $argv[1] ) ? 0 : 1 );', $this->live . '/Album/New' ], [], $pipes );
		self::assertIsResource( $child );
		self::assertSame( 0, proc_close( $child ) );
		self::assertSame( $this->live . "/Album\0Dnew", $plan->creation_key( $this->live . '/Album/New' ) );
	}
}
