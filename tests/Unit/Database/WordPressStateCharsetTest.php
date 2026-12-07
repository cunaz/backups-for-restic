<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\WordPressState;
use BackupsForRestic\Exception\DatabaseFailed;
use PHPUnit\Framework\TestCase;

/**
 * The character set in which a restore reads and writes the roles and plugins as WordPress
 * does: the one in which the site's own connection receives its results, and what it cannot
 * receive as stored.
 */
final class WordPressStateCharsetTest extends TestCase {

	private const string NAME = 'SELECT @@SESSION.character_set_results AS results LIMIT 1';

	/**
	 * A connection whose session receives its results in the given character set, or unconverted.
	 *
	 * @param list<array<string,string|null>> $rows What the server answers.
	 */
	private static function connection( array $rows ): Connection {
		return new class( $rows ) implements Connection {
			/** @param list<array<string,string|null>> $rows */
			public function __construct( private array $rows ) {}

			public function rows( string $sql ): array {
				if ( WordPressStateCharsetTest::query() !== $sql ) {
					throw new \LogicException( 'Unexpected query: ' . $sql );
				}
				return $this->rows;
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'Naming the character set changes nothing: ' . $sql );
			}
		};
	}

	/** The query for the character set's name. */
	public static function query(): string {
		return self::NAME;
	}

	private static function named( ?string $results ): string {
		return WordPressState::charset( self::connection( [ [ 'results' => $results ] ] ) );
	}

	public function test_the_character_set_is_the_one_in_which_the_sites_connection_receives_its_results(): void {
		self::assertSame( 'latin1', self::named( 'latin1' ) );
		self::assertSame( 'utf8mb4', self::named( 'utf8mb4' ) );
		// Both names of utf8mb3, whose connection the server sends no character of four bytes.
		self::assertSame( 'utf8mb3', self::named( 'utf8mb3' ) );
		self::assertSame( 'utf8mb3', self::named( 'utf8' ) );
		// Results that the server does not convert are the stored bytes.
		self::assertSame( 'binary', self::named( null ) );
		self::assertSame( 'binary', self::named( 'binary' ) );
		self::assertSame( str_repeat( 'a', 32 ), self::named( str_repeat( 'a', 32 ) ) );
	}

	public function test_a_name_that_names_no_character_set_never_reaches_a_statement(): void {
		foreach ( [ '', 'latin1) AS BINARY), (SELECT 1', 'Latin1', "latin1\n", 'latin-1', str_repeat( 'a', 33 ) ] as $name ) {
			try {
				self::named( $name );
				self::fail( 'The character set ' . json_encode( $name, JSON_THROW_ON_ERROR ) . ' was accepted.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'The database connection of the site uses a character set that the restore cannot name.', $refused->getMessage() );
			}
		}
	}

	public function test_an_answer_without_its_row_is_no_unconverted_connection(): void {
		// A row limit of 0 left on the session cuts a query without a limit of its own to no row,
		// which was read as results that the server does not convert.
		foreach ( [ [], [ [ 'other' => 'latin1' ] ] ] as $rows ) {
			try {
				WordPressState::charset( self::connection( $rows ) );
				self::fail( 'An answer without the character set was taken for one.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'The database connection of the site did not say in which character set it receives results.', $refused->getMessage() );
			}
		}
	}

	/**
	 * The site's options table as the server answers the read of one option in a character set:
	 * the value, or the refusal of the plugin's connection.
	 *
	 * @param list<string> $queries The queries asked.
	 */
	private static function stored( string|DatabaseFailed $answer, array &$queries ): Connection {
		return new class( $answer, $queries ) implements Connection {
			/** @param list<string> $queries */
			public function __construct( private string|DatabaseFailed $answer, private array &$queries ) {}

			public function rows( string $sql ): array {
				$this->queries[] = $sql;
				if ( $this->answer instanceof DatabaseFailed ) {
					throw $this->answer;
				}
				return [
					[
						'stored_bytes' => (string) strlen( $this->answer ),
						'stored_value' => $this->answer,
					],
				];
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'Reading changes nothing: ' . $sql );
			}
		};
	}

	public function test_a_value_that_the_sites_connection_cannot_receive_as_stored_is_one_that_no_reader_accepts(): void {
		$queries = [];
		$roles   = serialize( [ 'emoji' => [ 'name' => "\u{1F680}" ] ] );
		// A connection in utf8mb3: the server sends each character of four bytes as a question
		// mark, so WordPress reads lengths that no longer match. Before, it was read in utf8mb4
		// and accepted.
		self::assertSame( '', ( new WordPressState( self::stored( $roles, $queries ), 'utf8mb3' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		self::assertStringContainsString( 'CONVERT(option_value USING utf8mb4)', $queries[0], 'utf8mb3 is read through utf8mb4, whose name raises no deprecation warning.' );
		self::assertSame( $roles, ( new WordPressState( self::stored( $roles, $queries ), 'utf8mb4' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		$accented = serialize( [ 'redacteur' => [ 'name' => 'Rédacteur' ] ] );
		self::assertSame( $accented, ( new WordPressState( self::stored( $accented, $queries ), 'utf8mb3' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		// MariaDB refuses to convert a character that the site's character set lacks, with a
		// warning that the plugin's connection refuses. Before, that ended the read without a code.
		$lossy = new DatabaseFailed(
			'The database reported a warning while restoring; the batch was refused.',
			[
				'warnings' => 1,
				'warning'  => 1977,
			]
		);
		self::assertSame( '', ( new WordPressState( self::stored( $lossy, $queries ), 'latin1' ) )->capabilities( 'wp_', 1 ) );
		foreach ( [
			[
				'warnings' => 1,
				'warning'  => 1366,
			],
			[ 'warnings' => 1 ],
			[ 'code' => 1146 ],
		] as $context ) {
			try {
				( new WordPressState( self::stored( new DatabaseFailed( 'refused', $context ), $queries ), 'latin1' ) )->option( 'wp_options', 'active_plugins', 262144 );
				self::fail( 'Another refusal was taken for a value that cannot be received.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( $context, $refused->context() );
			}
		}
	}
}
