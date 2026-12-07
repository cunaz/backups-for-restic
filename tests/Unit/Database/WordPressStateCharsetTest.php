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
	 * the value, with the question marks that the conversion added where the read counts them,
	 * or the refusal of the plugin's connection.
	 *
	 * @param list<string> $queries The queries asked.
	 * @param int|null     $lost    The read's stored_lost, null for a read that has none.
	 * @param int|null     $limit   The read's limit, beyond which it gives no value.
	 */
	private static function stored( string|DatabaseFailed $answer, array &$queries, ?int $lost = null, ?int $limit = null ): Connection {
		return new class( $answer, $queries, $lost, $limit ) implements Connection {
			/** @param list<string> $queries */
			public function __construct( private string|DatabaseFailed $answer, private array &$queries, private ?int $lost, private ?int $limit ) {}

			public function rows( string $sql ): array {
				$this->queries[] = $sql;
				if ( $this->answer instanceof DatabaseFailed ) {
					throw $this->answer;
				}
				$row = [
					'stored_bytes' => (string) strlen( $this->answer ),
					'stored_value' => null === $this->limit || strlen( $this->answer ) <= $this->limit ? $this->answer : null,
				];
				return [ null === $this->lost ? $row : $row + [ 'stored_lost' => (string) $this->lost ] ];
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'Reading changes nothing: ' . $sql );
			}
		};
	}

	public function test_a_value_that_the_sites_connection_cannot_receive_as_stored_is_one_that_it_cannot_carry(): void {
		$queries = [];
		$roles   = serialize( [ 'emoji' => [ 'name' => "\u{1F680}" ] ] );
		// A connection in utf8mb3: the server sends each character of four bytes as a question
		// mark, so WordPress reads lengths that no longer match. Before 2026-11-28 it was read in
		// utf8mb4 and accepted, then as an empty value, refused with the code of the value.
		self::assertFalse( ( new WordPressState( self::stored( $roles, $queries, 0 ), 'utf8mb3' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		self::assertStringContainsString( 'CONVERT(option_value USING utf8mb4)', $queries[0], 'utf8mb3 is read through utf8mb4, whose name raises no deprecation warning.' );
		self::assertSame( $roles, ( new WordPressState( self::stored( $roles, $queries, 0 ), 'utf8mb4' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		$accented = serialize( [ 'redacteur' => [ 'name' => 'Rédacteur' ] ] );
		self::assertSame( $accented, ( new WordPressState( self::stored( $accented, $queries, 0 ), 'utf8mb3' ) )->option( 'wp_options', 'wp_user_roles', 1048576 ) );
		// MariaDB refuses to convert a character that the site's character set lacks, with a
		// warning that the plugin's connection refuses. Before 2026-11-28 that ended the read
		// without a code, then it was read as an empty value.
		$lossy = new DatabaseFailed(
			'The database reported a warning while restoring; the batch was refused.',
			[
				'warnings' => 1,
				'warning'  => 1977,
			]
		);
		self::assertFalse( ( new WordPressState( self::stored( $lossy, $queries ), 'latin1' ) )->capabilities( 'wp_', 1 ) );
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

	public function test_the_read_counts_the_question_marks_that_its_conversion_added_where_mysql_gives_no_warning(): void {
		// Tables in latin1 that hold the UTF-8 bytes of plügin/plügin.php, and a site whose
		// connection uses cp1251, which lacks the letters that the two bytes of ü are in latin1:
		// MySQL gives a question mark for each without a warning, and the lengths that serialize()
		// wrote still match. Before, the read gave pl??gin/pl??gin.php, which the reader of the
		// list accepted and the exchange wrote back.
		$queries = [];
		$changed = serialize( [ 'pl??gin/pl??gin.php' ] );
		self::assertFalse( ( new WordPressState( self::stored( $changed, $queries, 4 ), 'cp1251' ) )->option( 'wp_options', 'active_plugins', 262144 ) );
		self::assertStringContainsString( ",CHAR_LENGTH(CONVERT(option_value USING cp1251))-CHAR_LENGTH(REPLACE(CONVERT(option_value USING cp1251),'?',''))-(CHAR_LENGTH(option_value)-CHAR_LENGTH(REPLACE(option_value,'?',''))) AS stored_lost FROM `wp_options` WHERE ", $queries[0], 'The statement that reads the value counts them.' );
		self::assertFalse( ( new WordPressState( self::stored( serialize( [ 'r?le' => true ] ), $queries, 1 ), 'latin2' ) )->capabilities( 'wp_', 1 ) );
		self::assertStringContainsString( ",CHAR_LENGTH(CONVERT(meta_value USING latin2))-CHAR_LENGTH(REPLACE(CONVERT(meta_value USING latin2),'?',''))-(CHAR_LENGTH(meta_value)-CHAR_LENGTH(REPLACE(meta_value,'?',''))) AS stored_lost FROM `wp_usermeta` WHERE ", $queries[1] );
		// A value that the connection carries reads as before, also one with question marks of its own.
		$own = serialize( [ 'what?' => true ] );
		self::assertSame( $own, ( new WordPressState( self::stored( $own, $queries, 0 ), 'cp1251' ) )->capabilities( 'wp_', 1 ) );
		// A value beyond the limit is given by its length, which its reader refuses with its bound.
		self::assertSame( strlen( $changed ), ( new WordPressState( self::stored( $changed, $queries, 4, 10 ), 'cp1251' ) )->option( 'wp_options', 'active_plugins', 10 ) );
		// A read without a character set of its own converts nothing and counts nothing.
		self::assertSame( $changed, ( new WordPressState( self::stored( $changed, $queries ) ) )->option( 'wp_options', 'active_plugins', 262144 ) );
		self::assertStringNotContainsString( 'stored_lost', $queries[4] );
		self::assertSame( $own, ( new WordPressState( self::stored( $own, $queries ) ) )->capabilities( 'wp_', 1 ) );
		self::assertStringNotContainsString( 'stored_lost', $queries[5] );
	}

	public function test_a_value_that_the_sites_connection_cannot_carry_is_refused_with_a_code_of_its_own(): void {
		try {
			WordPressState::carried( false );
			self::fail( 'A value that the site\'s connection cannot carry was read.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_charset_lossy', $refused->context()['code'] ?? null );
			self::assertSame( 'A stored WordPress value holds a character that the character set of the site\'s database connection lacks.', $refused->getMessage() );
		}
		foreach ( [ 'a:0:{}', '', 12, null ] as $value ) {
			self::assertSame( $value, WordPressState::carried( $value ) );
		}
		// The check of the administrator's capabilities under the roles of the generation that the
		// exchange brings live reads the role map first, which the conversion changed here.
		$queries = [];
		try {
			( new WordPressState( self::stored( serialize( [ 'r?le' => [] ] ), $queries, 1 ), 'latin2' ) )->missing( 'wp_', 'wp_options', 1, [ 'manage_options' ] );
			self::fail( 'A role map that the site\'s connection cannot carry was read.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( 'database_charset_lossy', $refused->context()['code'] ?? null );
		}
		self::assertCount( 1, $queries );
		self::assertStringContainsString( 'option_name=0x' . bin2hex( 'wp_user_roles' ), $queries[0] );
	}
}
