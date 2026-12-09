<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\WordPress;

use BackupsForRestic\WordPress\Messages;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * What Site Health, the command line and the notice say of a check that memory kept from
 * verifying packs it sampled (ADR 0022): how many, the blobs where they are known, and the two
 * ways out. Messages calls WordPress's __() and _n(), so the test loads stubs in a process of its
 * own.
 */
final class CheckMessagesTest extends TestCase {

	#[RunInSeparateProcess]
	public function test_what_a_check_could_not_verify_is_told_with_the_two_ways_out(): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/translate.php';
		$ways = ' Raise PHP\'s memory limit and check again, or verify the repository with "restic check --read-data" on another computer.';
		self::assertSame( '2 of the packs that the check downloaded could not be verified in the memory that PHP had left. 3002 blobs were not opened and may still be damaged.' . $ways, Messages::check_unverified( 2, 3002 ) );
		self::assertSame( '1 of the packs that the check downloaded could not be verified in the memory that PHP had left. 1 blob was not opened and may still be damaged.' . $ways, Messages::check_unverified( 1, 1 ) );
		self::assertSame( '1 of the packs that the check downloaded could not be verified in the memory that PHP had left. Its blobs were not opened and may still be damaged.' . $ways, Messages::check_unverified( 1, null ) );
		self::assertSame( '3 of the packs that the check downloaded could not be verified in the memory that PHP had left. Their blobs were not opened and may still be damaged.' . $ways, Messages::check_unverified( 3, null ) );
	}
}
