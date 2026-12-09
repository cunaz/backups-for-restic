<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Database\Restore\CreateStatement;
use BackupsForRestic\Database\Restore\SqlLexer;
use BackupsForRestic\Database\Restore\TableFile;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Tests\Support\StagedDump;
use BackupsForRestic\Tests\Support\TempDir;

final class TableFileTest extends TestCase {

	private string $directory;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'import-file' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_batch_positions_resume_duplicate_rows_without_rereading_the_first_batch(): void {
		$manifest = StagedDump::write( $this->directory );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		// Independent SHA-256 checkpoints for the exact bytes in StagedDump::table().
		self::assertSame( 'fb695063a650a3dfa57657d190d4b3a3f7a6677f8430d4aa45927b065764037c', $file->header_digest );
		self::assertSame( 2, $file->batch( $file->data_offset, 0 )?->rows );
		self::assertSame( '', $file->transcript( '' ), 'Legacy imports keep their empty transcript.' );
		$transcript = $file->transcript( $file->header_digest );
		self::assertSame( 'e09b965dee151044fd712e7d24ec2ee8ca49f5b9701194d4620e86e87a51a447', $transcript );
		$offset   = $file->position();
		$identity = $file->identity;
		$file->close();
		$resumed = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			self::assertSame( $identity, $resumed->identity );
			$batch = $resumed->batch( $offset, 2 );
			self::assertSame( 2, $batch?->rows );
			self::assertStringStartsWith( 'INSERT INTO `shadow`', $batch?->sql ?? '' );
			$transcript = $resumed->transcript( $transcript );
			self::assertSame( '1267abd4740e9a10b4c284d7d78d68f01f17619fb240d39a8527eaa858c6bbd5', $transcript );
			self::assertNull( $resumed->batch( $resumed->position(), 4 ) );
			self::assertSame( '8df6b787be2d0d2a047e28d88e035879287ce24cc78ae1700fb7c77bad2a8d39', $resumed->transcript( $transcript ) );
			self::assertSame( strlen( StagedDump::table() ), $resumed->position() );
		} finally {
			$resumed->close();
		}
	}

	/** @return iterable<string, array{string,string}> */
	public static function changed_headers(): iterable {
		yield 'foreign DROP' => [ 'DROP TABLE IF EXISTS `wp_rows`;', 'DROP TABLE IF EXISTS `wp_users`;' ];
		yield 'combined commands' => [ 'SET NAMES utf8mb4;', 'SET NAMES utf8mb4; DROP TABLE `wp_users`;' ];
		yield 'escaped strings disabled' => [ "'NO_AUTO_VALUE_ON_ZERO'", "'NO_BACKSLASH_ESCAPES'" ];
		yield 'foreign timezone' => [ "'+00:00'", "'+02:00'" ];
		yield 'wrong version' => [ 'dump/1', 'dump/2' ];
		yield 'missing preamble' => [ "SET UNIQUE_CHECKS = 0;\n", '' ];
		yield 'CRLF conversion' => [ "\n", "\r\n" ];
	}

	#[DataProvider( 'changed_headers' )]
	public function test_only_the_exact_dump_preamble_is_accepted( string $from, string $to ): void {
		$manifest = StagedDump::write( $this->directory, str_replace( $from, $to, StagedDump::table() ) );
		$this->expectException( FormatException::class );
		new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
	}

	/** @return iterable<string, array{string,string}> */
	public static function changed_data(): iterable {
		yield 'wrong columns' => [ '(`a`,`b`) VALUES', '(`b`,`a`) VALUES' ];
		yield 'wrong INSERT destination' => [ 'INSERT INTO `wp_rows`', 'INSERT INTO `wp_users`' ];
		yield 'row count mismatch' => [ 'end table rows=4', 'end table rows=5' ];
		yield 'trailer bytes mismatch' => [ ' bytes=', ' bytes=9' ];
		yield 'data after trailer' => [ ' bytes=', ' bytes=0; DROP TABLE `wp_users`; --' ];
		yield 'missing trailer' => [ '-- end table rows=', 'INSERT INTO `wp_rows` VALUES ' ];
	}

	#[DataProvider( 'changed_data' )]
	public function test_invalid_rows_or_completion_never_pass( string $from, string $to ): void {
		$manifest = StagedDump::write( $this->directory, str_replace( $from, $to, StagedDump::table() ) );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			$this->expectException( FormatException::class );
			$rows = 0;
			for ( $i = 0; $i < 3; ++$i ) {
				$batch = $file->batch( $file->position(), $rows );
				$rows += $batch?->rows ?? 0;
			}
		} finally {
			$file->close();
		}
	}

	/**
	 * The header and the definition are read with the bound of a definition,
	 * CreateStatement::MAX_BYTES, not with the 16 MiB of a row's statement. A line of exactly that
	 * many bytes is read to its end, as the first line of the header shows, which then differs from
	 * the header; one byte more is refused as it is read, a header line as a definition, and not by
	 * the parser, which would refuse such a definition too. The test holds one such line at a time
	 * and parses none: the unit suite runs under its memory limit, and a test that leaves PHP with
	 * more memory taken can make a later one refuse.
	 */
	public function test_a_definition_line_is_read_with_the_bound_of_a_definition(): void {
		$this->assert_refused( 'The staged database table header differs from the dump format.', self::with_line( 0, CreateStatement::MAX_BYTES ) );
		$this->assert_refused( 'A staged database statement is missing, too large or unfinished.', self::with_line( 0, CreateStatement::MAX_BYTES + 1 ) );
		$this->assert_refused( 'A staged database statement is missing, too large or unfinished.', self::with_line( 7, CreateStatement::MAX_BYTES + 1 ) );
	}

	/**
	 * Expects the table file of a dump to be refused when it is opened.
	 *
	 * @param string $message The text of the refusal.
	 * @param string $sql     Dump of one table.
	 */
	/**
	 * The column `b` with a line break in its name: in the CREATE and the INSERTs as the dump
	 * writes it now, and in the INSERTs alone as an earlier version wrote it, which put a space for
	 * the line break in the CREATE.
	 *
	 * @return iterable<string, array{string, string}> Name in the CREATE and in the INSERTs.
	 */
	public static function names_with_line_breaks(): iterable {
		foreach ( [
			'LF'    => "\n",
			'CR LF' => "\r\n",
			'CR'    => "\r",
		] as $break => $bytes ) {
			yield $break . ', this version' => [ "`b{$bytes}c`", "`b{$bytes}c`" ];
			yield $break . ', an earlier version' => [ '`b c`', "`b{$bytes}c`" ];
		}
	}

	/**
	 * A statement that a name's line break made span lines is refused with a code of its own,
	 * database_restore_line_break, and the table, which the job's log names. Before, it was the
	 * parser's refusal of an unfinished name or of a line with a CR, database_restore_format.
	 */
	#[DataProvider( 'names_with_line_breaks' )]
	public function test_a_name_with_a_line_break_is_refused_with_a_code_of_its_own( string $create, string $insert ): void {
		$sql      = StagedDump::table();
		$rows     = (int) strpos( $sql, "\nINSERT" );
		$manifest = StagedDump::write( $this->directory, StagedDump::with_updated_trailer( str_replace( '`b`', $create, substr( $sql, 0, $rows ) ) . str_replace( '`b`', $insert, substr( $sql, $rows ) ) ) );
		try {
			$file = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
			try {
				$file->batch( $file->data_offset, 0 );
			} finally {
				$file->close();
			}
			self::fail( 'The table was read.' );
		} catch ( FormatException $refused ) {
			self::assertSame(
				[
					'code'  => 'database_restore_line_break',
					'table' => 'wp_rows',
				],
				$refused->context()
			);
			self::assertSame( 'A name in the definition of a table of the dump holds a line break, so that its statements span lines, which the plugin\'s import does not read.', $refused->getMessage() );
			self::assertInstanceOf( FormatException::class, $refused->getPrevious(), 'The parser\'s refusal stays the cause.' );
		}
	}

	/** A CR in a string is the parser's refusal of a line that is not one, without that code. */
	public function test_a_line_break_outside_a_name_keeps_the_parsers_refusal(): void {
		$manifest = StagedDump::write( $this->directory, StagedDump::with_updated_trailer( str_replace( "'same'),(1", "'sa\rme'),(1", StagedDump::table() ) ) );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			$file->batch( $file->data_offset, 0 );
			self::fail( 'The batch was read.' );
		} catch ( FormatException $refused ) {
			self::assertSame( [], $refused->context() );
			self::assertSame( 'A database dump statement exceeds its limit or is not one physical line.', $refused->getMessage() );
		} finally {
			$file->close();
		}
		$this->assert_refused( 'A database dump statement exceeds its limit or is not one physical line.', StagedDump::with_updated_trailer( str_replace( 'ENGINE=InnoDB', "COMMENT='a\rb' ENGINE=InnoDB", StagedDump::table() ) ) );
	}

	private function assert_refused( string $message, string $sql ): void {
		try {
			new TableFile( $this->directory, StagedDump::write( $this->directory, $sql ), 0, 'shadow', 'owner' );
			self::fail( 'The table file was opened.' );
		} catch ( FormatException $refused ) {
			self::assertSame( $message, $refused->getMessage() );
		}
	}

	/**
	 * The dump of StagedDump::table() with one line, by its number from 0, padded to the given
	 * length without its line feed: 0 is the first line of the header, 7 the definition.
	 *
	 * @param int $index  Number of the line.
	 * @param int $bytes  Length of the line.
	 * @return string Dump of one table.
	 */
	private static function with_line( int $index, int $bytes ): string {
		$lines           = explode( "\n", StagedDump::table() );
		$lines[ $index ] = str_pad( substr( $lines[ $index ], 0, 16 ), $bytes, 'x' );
		self::assertSame( $bytes, strlen( $lines[ $index ] ) );
		return implode( "\n", $lines );
	}

	/**
	 * A line that the parser refused is searched for a name with a line break without a list of
	 * its pieces. A line of the reader's 16 MiB in tokens of a few bytes made such a list of more
	 * than a gigabyte, so that PHP stopped at its memory limit where the import refuses the line.
	 * The line and its copy take 32 MiB; the process has 64 MiB more than it holds.
	 */
	#[RunInSeparateProcess]
	public function test_a_refused_line_of_the_longest_length_is_searched_within_the_memory_limit(): void {
		$head = 'INSERT INTO `wp_rows` (`a`,`b`) VALUES ';
		$sql  = StagedDump::table();
		$from = (int) strpos( $sql, "\nINSERT" ) + 1;
		$sql  = substr( $sql, 0, $from ) . $head . str_repeat( "(1,'x'),", intdiv( SqlLexer::MAX_BYTES - strlen( $head ), 8 ) - 1 ) . "(1,'x');" . substr( $sql, (int) strpos( $sql, "\n", $from ) );
		self::assertSame( SqlLexer::MAX_BYTES - 1, (int) strpos( $sql, "\n", $from ) - $from );
		$manifest = StagedDump::write( $this->directory, StagedDump::with_updated_trailer( $sql ) );
		unset( $sql );
		$file = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * 1048576 ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- This separate process measures what searching a refused line takes.
		try {
			$file->batch( $file->data_offset, 0 );
			self::fail( 'The batch was read.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'A database dump INSERT exceeds its row batch limit.', $refused->getMessage() );
			self::assertSame( [], $refused->context() );
		} finally {
			$file->close();
		}
	}

	/** A row's statement keeps the bound of the importer, 16 MiB, beyond that of a definition. */
	public function test_a_row_statement_longer_than_a_definition_is_read(): void {
		$value    = str_repeat( 'y', CreateStatement::MAX_BYTES + 1 );
		$sql      = str_replace( "(1,'same')", "(1,'" . $value . "')", StagedDump::table() );
		$manifest = StagedDump::write( $this->directory, StagedDump::with_updated_trailer( $sql ) );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			$batch = $file->batch( $file->data_offset, 0 );
			self::assertGreaterThan( CreateStatement::MAX_BYTES, strlen( $batch?->sql ?? '' ) );
		} finally {
			$file->close();
		}
	}

	public function test_a_symlink_is_refused_even_when_its_target_is_the_right_dump(): void {
		$manifest = StagedDump::write( $this->directory );
		rename( $this->directory . '/010-wp_rows.sql', $this->directory . '/other.sql' );
		symlink( $this->directory . '/other.sql', $this->directory . '/010-wp_rows.sql' );
		$this->expectException( StorageFailed::class );
		new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
	}

	public function test_same_size_replacement_while_reading_is_refused(): void {
		$manifest = StagedDump::write( $this->directory );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			file_put_contents( $this->directory . '/replacement', StagedDump::table() );
			rename( $this->directory . '/replacement', $this->directory . '/010-wp_rows.sql' );
			$this->expectException( StorageFailed::class );
			$file->batch( $file->data_offset, 0 );
		} finally {
			$file->close();
		}
	}

	public function test_the_manifest_cannot_silently_omit_rows(): void {
		$manifest = StagedDump::write( $this->directory, null, 1 );
		$file     = new TableFile( $this->directory, $manifest, 0, 'shadow', 'owner' );
		try {
			$this->expectException( FormatException::class );
			$file->batch( $file->data_offset, 0 );
		} finally {
			$file->close();
		}
	}
}
