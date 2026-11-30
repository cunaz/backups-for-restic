<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\FileSpace;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The free space that the review and the apply compare with what the file data needs (ADR 0041):
 * the host's free-space probe as PHP reports it, a host that disables the probe, and the sizes
 * that a row charges. The tests of a host run in a process of their own, which stands in for the
 * probe as FileSpace calls it (tests/Fixtures/restore-file-host.php).
 */
final class FileSpaceHostTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'file-space' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * Stands in for the host in this process.
	 *
	 * @param array<string, mixed> $host Host description, see the fixture.
	 */
	private static function host( array $host ): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/restore-file-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 10 s of CPU time.
		set_time_limit( 10 );
		$GLOBALS['backups_for_restic_file_host'] = $host;
	}

	#[RunInSeparateProcess]
	public function test_the_free_space_that_a_host_reports_is_taken_as_whole_bytes(): void {
		// What the probe reports, the free bytes taken from it, and whether 1,000 bytes fit.
		$probes = [
			'some bytes'                     => [ 4096.0, 4096, true ],
			'none'                           => [ 0.0, 0, false ],
			'a negative figure'              => [ -1.0, null, null ],
			'a failure'                      => [ false, null, null ],
			'the largest integer and beyond' => [ 9223372036854775807.0, PHP_INT_MAX, true ],
			'far beyond it'                  => [ 1.0e20, PHP_INT_MAX, true ],
		];
		$space  = new FileSpace( $this->directory );
		foreach ( $probes as $case => [ $reported, $free, $enough ] ) {
			self::host( [ 'free' => $reported ] );
			self::assertSame(
				[
					'required_bytes'  => 1000,
					'available_bytes' => $free,
					'enough_space'    => $enough,
				],
				$space->estimate( 1000 ),
				$case
			);
		}
		// A host that disables the probe reports none.
		self::host( [ 'disabled' => [ 'disk_free_space' ] ] );
		self::assertSame(
			[
				'required_bytes'  => 1000,
				'available_bytes' => null,
				'enough_space'    => null,
			],
			$space->estimate( 1000 )
		);
	}

	/**
	 * Rows whose identities do not give the reviewed lengths of the files they write.
	 *
	 * @return iterable<string, array{0: string, 1: string, 2: string}>
	 */
	public static function invalid_payloads(): iterable {
		$file = '1:2:1000:1000:33188:12:1700000000:1700000000';
		yield 'a created file with two identities' => [ 'create', $file . '/' . $file, 'The file preview has incomplete payload identities.' ];
		yield 'a replacement with one' => [ 'replace', $file, 'The file preview has incomplete payload identities.' ];
		yield 'an identity of nine fields' => [ 'create', $file . ':9', 'The file preview has an invalid payload length.' ];
		yield 'a length that is no number' => [ 'create', '1:2:1000:1000:33188:twelve:1700000000:1700000000', 'The file preview has an invalid payload length.' ];
	}

	#[DataProvider( 'invalid_payloads' )]
	public function test_a_row_whose_identities_give_no_reviewed_length_is_refused( string $action, string $identity, string $refusal ): void {
		$row             = ApplyManifest::row( 'cGF0aA', '/site/path', $action, 'test' );
		$row['identity'] = $identity;
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( $refusal );
		( new FileSpace( $this->directory ) )->row( $row );
	}

	public function test_a_length_is_never_negative_and_a_volume_that_is_gone_has_no_block_size(): void {
		try {
			( new FileSpace( $this->directory ) )->allocation( -1 );
			self::fail( 'A negative length must be refused.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'A file payload length cannot be negative.', $refused->getMessage() );
		}
		$this->expectException( StorageFailed::class );
		$this->expectExceptionMessage( 'The private file-change volume is unavailable.' );
		( new FileSpace( $this->directory . '/gone' ) )->allocation( 1 );
	}

	public function test_a_sum_beyond_the_largest_integer_stays_the_largest_integer(): void {
		self::assertSame( PHP_INT_MAX, FileSpace::add( 2 ** 62, 2 ** 62 ) );
		self::assertSame( 2 ** 62 + 7, FileSpace::add( 2 ** 62, 7 ) );
	}
}
