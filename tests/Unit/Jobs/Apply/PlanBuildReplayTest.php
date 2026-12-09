<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs\Apply;

use BackupsForRestic\Jobs\Apply\PlanBuild;
use BackupsForRestic\Restore\ApplyPlan;
use BackupsForRestic\Restore\DirectorySpellings;
use BackupsForRestic\Restore\DiskFilePlan;
use BackupsForRestic\Restore\FileSpace;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A background review whose request wrote its rows and claims to disk and died before the
 * runner saved its checkpoint: the next request replays those rows from the checkpoint that was
 * saved, over what the dead request left. Within one build ordinals only grow, so a claim of a
 * later ordinal is such a leftover, which the replayed row takes over; and the claim of a new
 * destination counts only while its row creates that destination under the claim's key. The
 * live folder changes between the two requests, as a site does. The names straße.txt,
 * strasse.txt and ﬆrasse.txt differ in their simple case folding, which the review compares
 * live names by, and have one key, which it compares new destinations by.
 */
final class PlanBuildReplayTest extends TestCase {

	private string $root;
	private string $live;
	private string $files;

	protected function setUp(): void {
		$this->root  = TempDir::create( 'plan-replay' );
		$this->live  = $this->root . '/live';
		$this->files = $this->root . '/stage';
		mkdir( $this->live );
		mkdir( $this->files . $this->live, 0700, true );
		mkdir( $this->root . '/plan' );
		mkdir( $this->root . '/review' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->root );
	}

	/**
	 * Stages entries below the live folder, and writes the report that lists them in this order.
	 *
	 * @param array<string, string|null> $entries Name below the live folder => the content of a
	 *                                            file, or null for a folder.
	 */
	private function stage( array $entries ): void {
		$lines = [];
		foreach ( $entries as $name => $content ) {
			$path = $this->live . '/' . $name;
			if ( null === $content ) {
				mkdir( $this->files . $path );
			} else {
				file_put_contents( $this->files . $path, $content );
			}
			$lines[] = json_encode(
				[
					'path' => $path,
					'type' => null === $content ? 'dir' : 'file',
					'mode' => null === $content ? 0755 : 0644,
				],
				JSON_THROW_ON_ERROR
			);
		}
		file_put_contents( $this->root . '/entries.jsonl', implode( "\n", $lines ) . "\n" );
	}

	/**
	 * One request of the build, from a saved checkpoint to the end of the report. It writes its
	 * rows and claims to disk and answers the checkpoint that the runner saves after it, or
	 * not, where the request dies first.
	 *
	 * @param array<string, mixed> $saved  The checkpoint that the runner saved last.
	 * @param int|null             $device Device of the private journal, the live folder's if null.
	 * @return array<string, mixed> The checkpoint of this request.
	 */
	private function request( array $saved, ?int $device = null ): array {
		$build  = new PlanBuild( new DiskFilePlan( $this->root . '/plan' ), new ApplyPlan( [ $this->live ], [] ), $this->files, $saved, new FileSpace( $this->root ) );
		$report = fopen( $this->root . '/entries.jsonl', 'rb' );
		self::assertIsResource( $report );
		try {
			self::assertTrue( $build->apply( $report, $device ?? $this->device(), microtime( true ) + 60, new DirectorySpellings( $this->root . '/review', microtime( true ) + 60 ) ) );
		} finally {
			fclose( $report );
		}
		return $build->checkpoint();
	}

	/** The device of the test's folder, which holds the live folder and the private journal. */
	private function device(): int {
		$stat = stat( $this->root );
		self::assertIsArray( $stat );
		return $stat['dev'];
	}

	/**
	 * The rows of the plan, by their name below the live folder.
	 *
	 * @param array<string, mixed> $checkpoint The checkpoint of the request that put them.
	 * @return array<string, list<string|null>> Action, reason, and the spelling that a refusal names.
	 */
	private function rows( array $checkpoint ): array {
		$disk = new DiskFilePlan( $this->root . '/plan' );
		$rows = [];
		for ( $index = 0; $index < $checkpoint['counts']['rows']; ++$index ) {
			$row = $disk->built( $index );
			$rows[ substr( Bytes::base64url_decode( $row['path'] ), strlen( $this->live ) + 1 ) ] = [ $row['action'], $row['reason'], isset( $row['spelling'] ) ? Bytes::base64url_decode( $row['spelling'] ) : null ];
		}
		return $rows;
	}

	public function test_an_earlier_row_that_became_a_creation_takes_over_the_claim_that_a_dead_request_left_for_a_later_one(): void {
		$this->stage(
			[
				'a.txt'       => 'first',
				'straße.txt'  => 'snapshot',
				'strasse.txt' => 'snapshot',
			]
		);
		file_put_contents( $this->live . '/straße.txt', 'live' );
		$first = $this->request( [] );
		self::assertSame(
			[
				'a.txt'       => [ 'create', 'missing_destination', null ],
				'straße.txt'  => [ 'replace', 'existing_file', null ],
				'strasse.txt' => [ 'create', 'missing_destination', null ],
			],
			$this->rows( $first )
		);
		// The request dies before the runner saves its checkpoint, and the site removes
		// straße.txt meanwhile: the replay creates it, and a.txt, which it puts first, cut the
		// page of rows that the dead request wrote.
		unlink( $this->live . '/straße.txt' );
		self::assertSame(
			[
				'a.txt'       => [ 'create', 'missing_destination', null ],
				'straße.txt'  => [ 'create', 'missing_destination', null ],
				'strasse.txt' => [ 'refuse', 'equatable_destinations', $this->live . '/straße.txt' ],
			],
			$this->rows( $this->request( [] ) )
		);
	}

	public function test_an_earlier_row_that_no_longer_creates_holds_no_claim_that_a_dead_request_left(): void {
		$this->stage(
			[
				'straße.txt'        => 'snapshot',
				'strasse.txt'       => 'snapshot',
				"\u{FB06}rasse.txt" => 'snapshot',
			]
		);
		$first = $this->request( [] );
		self::assertSame(
			[
				'straße.txt'        => [ 'create', 'missing_destination', null ],
				'strasse.txt'       => [ 'refuse', 'equatable_destinations', $this->live . '/straße.txt' ],
				"\u{FB06}rasse.txt" => [ 'refuse', 'equatable_destinations', $this->live . '/straße.txt' ],
			],
			$this->rows( $first )
		);
		// The request dies before the runner saves its checkpoint, and straße.txt appears on the
		// site meanwhile: the replay replaces it, and the next new name takes the claim over,
		// which the third then meets.
		file_put_contents( $this->live . '/straße.txt', 'live' );
		self::assertSame(
			[
				'straße.txt'        => [ 'replace', 'existing_file', null ],
				'strasse.txt'       => [ 'create', 'missing_destination', null ],
				"\u{FB06}rasse.txt" => [ 'refuse', 'equatable_destinations', $this->live . '/strasse.txt' ],
			],
			$this->rows( $this->request( [] ) )
		);
	}

	public function test_a_row_whose_new_destination_has_another_key_since_holds_no_claim_of_the_key_it_had(): void {
		$this->stage(
			[
				'straße'        => null,
				'straße/a.txt'  => 'snapshot',
				'strasse'       => null,
				'strasse/a.txt' => 'snapshot',
			]
		);
		$first = $this->request( [] );
		self::assertSame(
			[
				'straße'        => [ 'mkdir', 'missing_destination', null ],
				'straße/a.txt'  => [ 'create', 'missing_destination', null ],
				'strasse'       => [ 'refuse', 'equatable_destinations', $this->live . '/straße' ],
				'strasse/a.txt' => [ 'refuse', 'equatable_destinations', $this->live . '/straße/a.txt' ],
			],
			$this->rows( $first )
		);
		// The request dies before the runner saves its checkpoint, and the site makes the folder
		// straße meanwhile, which the live folder keeps apart from strasse: the replay keeps the
		// folder, and creates straße/a.txt below a folder that exists, under another key.
		mkdir( $this->live . '/straße' );
		self::assertSame(
			[
				'straße'        => [ 'keep', 'existing_directory', null ],
				'straße/a.txt'  => [ 'create', 'missing_destination', null ],
				'strasse'       => [ 'mkdir', 'missing_destination', null ],
				'strasse/a.txt' => [ 'create', 'missing_destination', null ],
			],
			$this->rows( $this->request( [] ) )
		);
	}

	public function test_a_row_that_the_build_refuses_after_its_claim_holds_none(): void {
		$this->stage(
			[
				'straße.txt'  => 'snapshot',
				'strasse.txt' => 'snapshot',
			]
		);
		// A journal on another file system than the live folder's: the review refuses each change
		// for it, after the claim of its new destination.
		self::assertSame(
			[
				'straße.txt'  => [ 'refuse', 'different_filesystem', null ],
				'strasse.txt' => [ 'refuse', 'different_filesystem', null ],
			],
			$this->rows( $this->request( [], $this->device() + 1 ) )
		);
	}

	public function test_a_replay_without_a_change_of_the_site_puts_the_rows_of_a_build_that_no_request_interrupted(): void {
		$this->stage(
			[
				'a.txt'         => 'first',
				'straße.txt'    => 'snapshot',
				'strasse.txt'   => 'snapshot',
				'straße'        => null,
				'straße/b.txt'  => 'snapshot',
				'strasse'       => null,
				'strasse/b.txt' => 'snapshot',
			]
		);
		file_put_contents( $this->live . '/a.txt', 'live' );
		$first = $this->request( [] );
		$rows  = $this->rows( $first );
		self::assertSame(
			[
				'a.txt'         => [ 'replace', 'existing_file', null ],
				'straße.txt'    => [ 'create', 'missing_destination', null ],
				'strasse.txt'   => [ 'refuse', 'equatable_destinations', $this->live . '/straße.txt' ],
				'straße'        => [ 'mkdir', 'missing_destination', null ],
				'straße/b.txt'  => [ 'create', 'missing_destination', null ],
				'strasse'       => [ 'refuse', 'equatable_destinations', $this->live . '/straße' ],
				'strasse/b.txt' => [ 'refuse', 'equatable_destinations', $this->live . '/straße/b.txt' ],
			],
			$rows
		);
		// The request dies before the runner saves its checkpoint; nothing changes on the site.
		$replay = $this->request( [] );
		self::assertSame( $rows, $this->rows( $replay ) );
		self::assertSame( $first, $replay );
	}
}
