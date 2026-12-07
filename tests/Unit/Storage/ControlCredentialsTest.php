<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Storage\ControlCredentials;
use BackupsForRestic\Tests\Support\FixedRandom;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The control credential that a review gives the browser before it confirms a live change
 * (GitHub issue #93): bound to its holder and its review, one per holder, never stored itself.
 */
final class ControlCredentialsTest extends TestCase {

	private const string ADMIN = '1|session-of-the-admin';

	private const string REVIEW = 'backups_for_restic_live|https://example.com|files|apply|20261207T230000Z-0a9300|default|ab|';

	private string $directory;

	private FrozenClock $clock;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'controls' );
		$this->clock     = new FrozenClock();
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_credential_holds_for_its_holder_and_its_review_until_it_is_forgotten(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $credential );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		self::assertTrue( $this->controls()->holds( $credential, self::ADMIN, self::REVIEW ), 'It uses nothing up, and another request reads the same store.' );
		$controls->forget( self::ADMIN );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		self::assertSame( [], $this->stored() );
	}

	public function test_a_credential_is_256_random_bits_as_hexadecimal_digits(): void {
		$credential = ( new ControlCredentials( $this->directory, new FixedRandom( 'controls', str_repeat( "\xff", 32 ) ), $this->clock ) )->issue( self::ADMIN, self::REVIEW );

		self::assertSame( str_repeat( 'f', 64 ), $credential );
		self::assertNotSame( $this->controls()->issue( self::ADMIN, self::REVIEW ), $this->controls()->issue( self::ADMIN, self::REVIEW ) );
	}

	public function test_a_credential_of_another_review_another_user_or_another_session_holds_nothing(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'other-plan-job' ), 'another review' );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, str_replace( '|ab|', '|cd|', self::REVIEW ) ), 'another digest' );
		self::assertFalse( $controls->holds( $credential, '2|session-of-the-admin', self::REVIEW ), 'another user' );
		self::assertFalse( $controls->holds( $credential, '1|another-session', self::REVIEW ), 'another session' );
		self::assertFalse( $controls->holds( $credential, '', self::REVIEW ), 'no holder' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'It stays valid for its own.' );
	}

	public function test_a_wrong_credential_holds_nothing(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$other      = substr( $credential, 0, 63 ) . ( 'a' === $credential[63] ? 'b' : 'a' );

		foreach ( [ $other, '', 'short', $credential . 'a', strtoupper( $credential ), substr( $credential, 0, 63 ) . "\n", substr( $credential, 0, 63 ) . 'g', str_repeat( 'a', 100000 ) ] as $number => $wrong ) {
			self::assertFalse( $controls->holds( $wrong, self::ADMIN, self::REVIEW ), 'wrong ' . $number );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_a_new_review_replaces_the_holders_credential_and_no_other(): void {
		$controls = $this->controls();
		$first    = $controls->issue( self::ADMIN, self::REVIEW );
		$another  = $controls->issue( '2|session-of-an-editor', self::REVIEW );
		$second   = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertFalse( $controls->holds( $first, self::ADMIN, self::REVIEW ), 'A second review of the same restore does not revive the first credential.' );
		self::assertTrue( $controls->holds( $second, self::ADMIN, self::REVIEW ) );
		self::assertTrue( $controls->holds( $another, '2|session-of-an-editor', self::REVIEW ) );
		$third = $controls->issue( self::ADMIN, self::REVIEW . 'of-another-restore' );
		self::assertFalse( $controls->holds( $second, self::ADMIN, self::REVIEW ), 'A review of another restore replaces it too.' );
		self::assertTrue( $controls->holds( $third, self::ADMIN, self::REVIEW . 'of-another-restore' ) );
		self::assertCount( 2, $this->stored() );
		$controls->forget( self::ADMIN );
		self::assertTrue( $controls->holds( $another, '2|session-of-an-editor', self::REVIEW ), 'Forgetting a holder leaves the others.' );
	}

	public function test_a_credential_expires_with_its_review(): void {
		$controls = $this->controls();
		$early    = $controls->issue( self::ADMIN, self::REVIEW );
		$late     = $controls->issue( '2|another', self::REVIEW );

		$this->clock->advance( ControlCredentials::LIFETIME - 1 );
		self::assertTrue( $controls->holds( $early, self::ADMIN, self::REVIEW ) );
		$this->clock->advance( 1 );
		self::assertFalse( $controls->holds( $late, '2|another', self::REVIEW ) );
		$controls->issue( '3|third', self::REVIEW );
		self::assertSame( [ hash( 'sha256', '3|third' ) ], array_column( $this->stored(), 'holder' ), 'Expired credentials leave the store when one is issued.' );
	}

	public function test_a_credential_survives_a_clock_that_is_set_back_a_little(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		$this->clock->advance( -60 );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		$this->clock->advance( -400 );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'A record that expires further ahead than a lifetime and the tolerance is none of this class.' );
	}

	public function test_the_store_is_private_and_holds_no_credential_no_holder_and_no_review(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		$file    = $this->directory . '/control-credentials.json';
		$content = (string) file_get_contents( $file );
		self::assertSame( 0600, fileperms( $file ) & 0777 );
		self::assertStringNotContainsString( $credential, $content );
		self::assertStringNotContainsString( 'session', $content );
		self::assertStringNotContainsString( 'example.com', $content );
		self::assertSame(
			[
				[
					'hash'    => hash( 'sha256', $credential ),
					'holder'  => hash( 'sha256', self::ADMIN ),
					'review'  => hash( 'sha256', self::REVIEW ),
					'expires' => $this->clock->seconds + 86400,
				],
			],
			$this->stored()
		);
		self::assertSame( [], glob( $this->directory . '/*.tmp' ) );
	}

	public function test_the_credential_that_expires_first_gives_way_when_the_store_is_full(): void {
		$controls = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 3 );
		$issued   = [];
		for ( $number = 0; $number < 5; $number++ ) {
			$issued[] = $controls->issue( 'holder-' . $number, self::REVIEW );
			$this->clock->advance( 1 );
		}

		self::assertCount( 3, $this->stored() );
		self::assertFalse( $controls->holds( $issued[0], 'holder-0', self::REVIEW ) );
		self::assertFalse( $controls->holds( $issued[1], 'holder-1', self::REVIEW ) );
		self::assertTrue( $controls->holds( $issued[2], 'holder-2', self::REVIEW ) );
		self::assertTrue( $controls->holds( $issued[4], 'holder-4', self::REVIEW ) );
	}

	public function test_a_damaged_store_is_treated_as_empty(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$file       = $this->directory . '/control-credentials.json';
		$sound      = (string) file_get_contents( $file );
		$record     = $this->stored()[0];

		$damaged = [
			'',
			'not json',
			substr( $sound, 0, -5 ),
			'[]',
			'{"version":2,"credentials":' . json_encode( [ $record ] ) . '}',
			'{"version":1,"credentials":"none"}',
			'{"version":1,"credentials":[' . str_repeat( '[', 600 ) . str_repeat( ']', 600 ) . ']}',
			json_encode(
				[
					'version'     => 1,
					'credentials' => [ [ 'expires' => PHP_INT_MAX ] + $record, [ 'hash' => strtoupper( $record['hash'] ) ] + $record, [ 'holder' => 7 ] + $record, [ 'review' => null ] + $record, 'text', null ],
				]
			),
			str_repeat( ' ', 1 << 20 ) . $sound,
		];
		foreach ( $damaged as $number => $content ) {
			file_put_contents( $file, $content );
			self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'damage ' . $number );
		}

		$again = $controls->issue( self::ADMIN, self::REVIEW );
		self::assertCount( 1, $this->stored(), 'Issuing replaces what could not be read.' );
		self::assertTrue( $controls->holds( $again, self::ADMIN, self::REVIEW ) );
	}

	public function test_no_credential_is_issued_where_it_cannot_be_stored(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$moved      = $this->directory . '-moved';
		rename( $this->directory, $moved );
		try {
			self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'Without its store, no credential is known.' );
			try {
				$controls->issue( self::ADMIN, self::REVIEW );
				self::fail( 'A credential that is stored nowhere must not be handed out.' );
			} catch ( StorageFailed $failed ) {
				self::assertSame( [], $failed->context() );
			}
		} finally {
			rename( $moved, $this->directory );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_a_credential_is_issued_and_forgotten_only_with_exclusive_access(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$lock       = $this->directory . '/control-credentials.lock';
		unlink( $lock );
		mkdir( $lock );
		try {
			foreach ( [ fn () => $controls->issue( '2|another', self::REVIEW ), fn () => $controls->forget( self::ADMIN ) ] as $number => $change ) {
				try {
					$change();
					self::fail( 'A change of the store must stop when the lock is unavailable: ' . $number );
				} catch ( StorageFailed ) {
					self::assertCount( 1, $this->stored() );
				}
			}
		} finally {
			rmdir( $lock );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	private function controls(): ControlCredentials {
		return new ControlCredentials( $this->directory, new SystemRandom(), $this->clock );
	}

	/**
	 * The records of the store as the file holds them.
	 *
	 * @return list<array<string, mixed>> Records.
	 */
	private function stored(): array {
		$data = json_decode( (string) file_get_contents( $this->directory . '/control-credentials.json' ), true );
		return is_array( $data ) && is_array( $data['credentials'] ?? null ) ? $data['credentials'] : [];
	}
}
