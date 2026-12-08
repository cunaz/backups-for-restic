<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * .github/actions/check-package/report.py compares the findings of Plugin Check on the package
 * with findings.txt, the list of the findings that stay (docs/04 §5.8). It compares the scan
 * with nothing set aside ("full") exactly and in both directions. Output that does not read as
 * Plugin Check's results fails: a check that did not run must not pass.
 */
final class PluginCheckReportTest extends TestCase {

	private const string FOPEN = 'WordPress.WP.AlternativeFunctions.file_system_operations_fopen';

	private const string RENAME = 'WordPress.WP.AlternativeFunctions.rename_rename';

	private const string UNLINK = 'WordPress.WP.AlternativeFunctions.unlink_unlink';

	/** Three findings in two pairs of file and code, with a comment and an empty line. */
	private const string LIST = "# The findings that stay.\n\nsrc/A.php " . self::FOPEN . " 2\nsrc/B.php " . self::RENAME . " 1\n";

	private string $scratch;

	protected function setUp(): void {
		$this->scratch = TempDir::create( 'plugin-check-report' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	public function test_the_listed_findings_pass(): void {
		[ $status, $output ] = $this->report( self::strict_json( self::listed() ) );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'Plugin Check with nothing set aside: 3 findings in 2 files: 3 ERROR of severity 5.', $output );
		self::assertStringContainsString( 'They are the 3 findings that findings.txt lists, in 2 pairs of file and code.', $output );
	}

	/**
	 * A finding whose pair of file and code the list does not name: another code in a listed
	 * file, a listed code in another file, and a warning.
	 *
	 * @return iterable<string, array{array<string, int|string>}>
	 */
	public static function unlisted(): iterable {
		yield 'another code' => [ self::finding( 'src/A.php', self::UNLINK ) ];
		yield 'another file' => [ self::finding( 'src/C.php', self::FOPEN ) ];
		yield 'a warning' => [ self::finding( 'src/A.php', 'WordPress.Security.EscapeOutput.OutputNotEscaped', 7, 'WARNING' ) ];
	}

	/**
	 * @param array<string, int|string> $finding The finding that the list does not name.
	 */
	#[DataProvider( 'unlisted' )]
	public function test_a_finding_that_the_list_does_not_name_fails( array $finding ): void {
		[ $status, $output ] = $this->report( self::strict_json( [ ...self::listed(), $finding ] ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( sprintf( '::error file=%s,line=%d,col=3::%s, which findings.txt does not list for this file: Found: %s.', $finding['file'], $finding['line'], $finding['code'], $finding['code'] ), $output );
		self::assertStringContainsString( 'The findings are not those that ', $output );
	}

	public function test_a_number_that_differs_from_the_list_fails(): void {
		[ $status, $output ] = $this->report( self::strict_json( [ ...self::listed(), self::finding( 'src/A.php', self::FOPEN, 30 ) ] ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/A.php::Plugin Check reports ' . self::FOPEN . ' 3 times in this file, and findings.txt lists it 2 times.', $output );
		self::assertStringContainsString( '  line 30, column 3: Found: ' . self::FOPEN . '.', $output );

		[ $status, $output ] = $this->report( self::strict_json( array_slice( self::listed(), 1 ) ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/A.php::Plugin Check reports ' . self::FOPEN . ' once in this file, and findings.txt lists it 2 times.', $output );
	}

	public function test_a_listed_finding_that_is_no_longer_reported_fails(): void {
		[ $status, $output ] = $this->report( self::strict_json( array_slice( self::listed(), 0, 2 ) ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/B.php::findings.txt lists ' . self::RENAME . ' once in this file, and Plugin Check no longer reports it.', $output );
	}

	public function test_a_scan_that_reports_nothing_passes_only_an_empty_list(): void {
		[ $status, $printed ] = $this->report( "Success: Checks complete. No errors found.\n", "# Nothing stays.\n" );
		self::assertSame( 0, $status, $printed );
		self::assertStringContainsString( 'They are the 0 findings that findings.txt lists, in 0 pairs of file and code.', $printed );

		[ $status, $printed ] = $this->report( "Success: Checks complete. No errors found.\n" );
		self::assertSame( 1, $status, $printed );
		self::assertStringContainsString( '::error file=src/A.php::findings.txt lists ' . self::FOPEN . ' 2 times in this file, and Plugin Check no longer reports it.', $printed );
	}

	/**
	 * Output that is not Plugin Check's results.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function unreadable(): iterable {
		$finding = self::finding( 'src/A.php', self::FOPEN );
		$json    = static fn ( mixed $value ): string => json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		yield 'nothing' => [ '' ];
		yield 'an error of WP-CLI' => [ "Error: Plugin with slug backups-for-restic is not installed.\n" ];
		yield 'a PHP warning before the findings' => [ "PHP Warning:  Undefined variable \$x in /site/x.php on line 3\n" . self::strict_json( self::listed() ) ];
		yield 'two arrays' => [ self::strict_json( self::listed() ) . "\n" . self::strict_json( self::listed() ) ];
		yield 'an object' => [ $json( [ 'findings' => self::listed() ] ) ];
		yield 'a cut-off array' => [ substr( self::strict_json( self::listed() ), 0, -20 ) ];
		yield 'a finding without a code' => [ $json( [ array_diff_key( $finding, [ 'code' => true ] ) ] ) ];
		yield 'a finding without a severity' => [ $json( [ array_diff_key( $finding, [ 'severity' => true ] ) ] ) ];
		yield 'a type of another kind' => [ $json( [ [ 'type' => 'ERROR_LOW_SEVERITY' ] + $finding ] ) ];
		yield 'a line in quotes' => [ $json( [ [ 'line' => '10' ] + $finding ] ) ];
	}

	#[DataProvider( 'unreadable' )]
	public function test_output_that_is_not_plugin_checks_results_fails( string $output ): void {
		[ $status, $printed ] = $this->report( $output );
		self::assertSame( 1, $status, $printed );
		self::assertStringContainsString( '::error::Plugin Check printed something other than its results; see the log.', $printed );
	}

	/**
	 * Lines that the list cannot hold.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function malformed_lists(): iterable {
		yield 'no number' => [ 'src/A.php ' . self::FOPEN . "\n", 'Line 1 is not "<file> <code> <number>": src/A.php ' . self::FOPEN ];
		yield 'a number of zero' => [ "# Comment.\nsrc/A.php " . self::FOPEN . " 0\n", 'Line 2 is not "<file> <code> <number>"' ];
		yield 'a number in words' => [ 'src/A.php ' . self::FOPEN . " two\n", 'Line 1 is not "<file> <code> <number>"' ];
		yield 'a fourth field' => [ 'src/A.php ' . self::FOPEN . " 2 3\n", 'Line 1 is not "<file> <code> <number>"' ];
		yield 'a pair twice' => [ self::LIST . 'src/A.php ' . self::FOPEN . " 1\n", 'Line 5 names src/A.php ' . self::FOPEN . ' a second time.' ];
	}

	#[DataProvider( 'malformed_lists' )]
	public function test_a_list_out_of_its_format_cannot_be_read( string $inventory, string $message ): void {
		[ $status, $output ] = $this->report( self::strict_json( self::listed() ), $inventory );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( '::error::' . $message, $output );
	}

	public function test_wrong_arguments_and_a_missing_file_end_with_status_two(): void {
		[ $status, $output ] = $this->run_script( [ 'quick', $this->scratch . '/results.txt', $this->scratch . '/findings.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'Usage: report.py full RESULTS FINDINGS', $output );

		[ $status, $output ] = $this->run_script( [ 'full', $this->scratch . '/results.txt' ] );
		self::assertSame( 2, $status, $output );

		file_put_contents( $this->scratch . '/findings.txt', self::LIST );
		[ $status, $output ] = $this->run_script( [ 'full', $this->scratch . '/missing.txt', $this->scratch . '/findings.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'missing.txt', $output );
	}

	/**
	 * One finding as the scan with nothing set aside prints it.
	 *
	 * @param string $file File of the package.
	 * @param string $code Code.
	 * @param int    $line Line.
	 * @param string $type Type.
	 * @return array{file: string, line: int, column: int, type: string, severity: int, code: string, message: string}
	 */
	private static function finding( string $file, string $code, int $line = 10, string $type = 'ERROR' ): array {
		return [
			'file'     => $file,
			'line'     => $line,
			'column'   => 3,
			'type'     => $type,
			'severity' => 5,
			'code'     => $code,
			'message'  => 'Found: ' . $code . '.',
		];
	}

	/**
	 * The three findings that LIST names.
	 *
	 * @return list<array{file: string, line: int, column: int, type: string, severity: int, code: string, message: string}>
	 */
	private static function listed(): array {
		return [
			self::finding( 'src/A.php', self::FOPEN, 10 ),
			self::finding( 'src/A.php', self::FOPEN, 20 ),
			self::finding( 'src/B.php', self::RENAME, 10 ),
		];
	}

	/**
	 * The output of --format=strict-json: one JSON array, without a line break after it.
	 *
	 * @param list<array<string, int|string>> $findings Findings.
	 * @return string Output.
	 */
	private static function strict_json( array $findings ): string {
		return json_encode( $findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Runs report.py on the output of the scan with nothing set aside and a list.
	 *
	 * @param string $output    What Plugin Check printed.
	 * @param string $inventory The list of the findings that stay.
	 * @return array{int, string} The exit status and what the script printed.
	 */
	private function report( string $output, string $inventory = self::LIST ): array {
		file_put_contents( $this->scratch . '/results.txt', $output );
		file_put_contents( $this->scratch . '/findings.txt', $inventory );
		return $this->run_script( [ 'full', $this->scratch . '/results.txt', $this->scratch . '/findings.txt' ] );
	}

	/**
	 * Runs report.py.
	 *
	 * @param list<string> $arguments Its arguments.
	 * @return array{int, string} The exit status and what the script printed.
	 */
	private function run_script( array $arguments ): array {
		$process = proc_open(
			[ 'python3', dirname( __DIR__, 3 ) . '/.github/actions/check-package/report.py', ...$arguments ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes,
			$this->scratch
		);
		self::assertIsResource( $process );
		$printed = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		return [ proc_close( $process ), $printed ];
	}
}
