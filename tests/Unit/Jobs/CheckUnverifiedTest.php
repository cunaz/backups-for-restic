<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs;

use BackupsForRestic\Jobs\Maintenance\CheckUnverified;
use PHPUnit\Framework\TestCase;

/**
 * What memory kept a check from verifying, as the dashboard, Site Health, the command line and
 * the notice read it from the check's result (ADR 0022).
 */
final class CheckUnverifiedTest extends TestCase {

	public function test_a_result_gives_the_packs_and_the_blobs_where_they_are_known(): void {
		self::assertSame(
			[
				'packs' => 2,
				'blobs' => 3002,
			],
			CheckUnverified::of(
				[
					'packs_unverified_memory' => 2,
					'blobs_unverified_memory' => 3002,
				]
			)
		);
		self::assertSame(
			[
				'packs' => 1,
				'blobs' => null,
			],
			CheckUnverified::of( [ 'packs_unverified_memory' => 1 ] ),
			'The blobs are not known.'
		);
		self::assertSame(
			[
				'packs' => 0,
				'blobs' => 0,
			],
			CheckUnverified::of(
				[
					'packs_unverified_memory' => -1,
					'blobs_unverified_memory' => -5,
				]
			),
			'No number below none.'
		);
	}

	/**
	 * A check recorded before its result counted them (2026-12) is read from the counts of its
	 * findings, one pack_memory or pack_header_memory for each pack; its blobs are not known.
	 */
	public function test_a_check_recorded_before_the_counts_is_read_from_its_findings(): void {
		$last = [
			'job'      => '20270115T030000Z-abcdef',
			'finished' => 1_800_000_000,
			'result'   => [
				'errors'   => 0,
				'warnings' => 7,
			],
			'counts'   => [
				'warning:pack_memory'        => 2,
				'warning:pack_header_memory' => 1,
				'warning:pack_unindexed'     => 4,
			],
		];
		self::assertSame(
			[
				'packs' => 3,
				'blobs' => null,
			],
			CheckUnverified::recorded( $last )
		);
		$last['result'] += [
			'packs_unverified_memory' => 0,
			'blobs_unverified_memory' => 0,
		];
		self::assertSame(
			[
				'packs' => 0,
				'blobs' => 0,
			],
			CheckUnverified::recorded( $last ),
			'What the result counts comes first.'
		);
		foreach ( [
			[],
			[
				'result' => 'damaged',
				'counts' => 'damaged',
			],
			[ 'counts' => [ 'warning:pack_memory' => '2' ] ],
		] as $nothing ) {
			self::assertSame(
				[
					'packs' => 0,
					'blobs' => null,
				],
				CheckUnverified::recorded( $nothing )
			);
		}
	}
}
