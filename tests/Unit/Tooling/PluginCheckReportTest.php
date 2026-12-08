<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * .github/actions/check-package/report.py compares the findings of Plugin Check on the package
 * with findings.txt, the list of the findings that stay (docs/04 §5.8). It compares exactly and
 * in both directions, for the scan with nothing set aside ("full") and for the scan that
 * WordPress.org runs on a submission ("wordpress-org"). The second also fails on an error that
 * would block the submission there. The third kind ("without-annotations") compares the scan of
 * a copy with the annotations switched off with the scan of the package and with annotated.txt,
 * the list of the findings that annotations hide. Output that does not read as Plugin Check's
 * results fails: a check that did not run must not pass.
 */
final class PluginCheckReportTest extends TestCase {

	private const string FOPEN = 'WordPress.WP.AlternativeFunctions.file_system_operations_fopen';

	private const string RENAME = 'WordPress.WP.AlternativeFunctions.rename_rename';

	private const string UNLINK = 'WordPress.WP.AlternativeFunctions.unlink_unlink';

	private const string NONCE = 'WordPress.Security.NonceVerification.Missing';

	private const string MYSQLI = 'WordPress.DB.RestrictedFunctions.mysql_mysqli_init';

	/** Three findings that annotations hide, in two lines, with a comment and an empty line. */
	private const string ANNOTATED = "# The findings that annotations hide.\n\nsrc/W.php " . self::NONCE . " WARNING 5 2\nsrc/W.php " . self::MYSQLI . " ERROR 7 1\n";

	/** Three findings in two pairs of file and code, with a comment and an empty line. */
	private const string LIST = "# The findings that stay.\n\nsrc/A.php " . self::FOPEN . " 2\nsrc/B.php " . self::RENAME . " 1\n";

	private string $scratch;

	protected function setUp(): void {
		$this->scratch = TempDir::create( 'plugin-check-report' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	public function test_the_listed_findings_pass_in_both_kinds_of_output(): void {
		[ $status, $output ] = $this->report( 'full', self::strict_json( self::listed() ) );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'Plugin Check with nothing set aside: 3 findings in 2 files: 3 ERROR of severity 5.', $output );
		self::assertStringContainsString( 'They are the 3 findings that findings.txt lists, in 2 pairs of file and code.', $output );

		[ $status, $output ] = $this->report( 'wordpress-org', self::per_file_json( self::listed( 'ERROR_LOW_SEVERITY' ) ) );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'Plugin Check as WordPress.org runs it on a submission: 3 findings in 2 files: 3 ERROR_LOW_SEVERITY.', $output );
		self::assertStringContainsString( 'None of them blocks a submission to WordPress.org.', $output );
		self::assertStringContainsString( 'They are the 3 findings that findings.txt lists, in 2 pairs of file and code.', $output );
	}

	/**
	 * A finding whose pair of file and code the list does not name: another code in a listed
	 * file, a listed code in another file, and a warning. Errors come in the type of their kind
	 * of output, so that none of them would block a submission.
	 *
	 * @return iterable<string, array{string, array<string, int|string>}>
	 */
	public static function unlisted(): iterable {
		$errors = [
			'full'          => 'ERROR',
			'wordpress-org' => 'ERROR_LOW_SEVERITY',
		];
		foreach ( $errors as $kind => $error ) {
			yield "$kind, another code" => [ $kind, self::finding( 'src/A.php', self::UNLINK, 10, $error ) ];
			yield "$kind, another file" => [ $kind, self::finding( 'src/C.php', self::FOPEN, 10, $error ) ];
			yield "$kind, a warning" => [ $kind, self::finding( 'src/A.php', 'WordPress.Security.EscapeOutput.OutputNotEscaped', 7, 'WARNING' ) ];
		}
	}

	/**
	 * @param string                    $kind    Kind of output.
	 * @param array<string, int|string> $finding The finding that the list does not name.
	 */
	#[DataProvider( 'unlisted' )]
	public function test_a_finding_that_the_list_does_not_name_fails( string $kind, array $finding ): void {
		$findings = [ ...self::listed( 'full' === $kind ? 'ERROR' : 'ERROR_LOW_SEVERITY' ), $finding ];

		[ $status, $output ] = $this->report( $kind, 'full' === $kind ? self::strict_json( $findings ) : self::per_file_json( $findings ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( sprintf( '::error file=%s,line=%d,col=3::%s, which findings.txt does not list for this file: Found: %s.', $finding['file'], $finding['line'], $finding['code'], $finding['code'] ), $output );
		self::assertStringContainsString( 'The findings are not those that ', $output );
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function kinds(): iterable {
		yield 'full' => [ 'full' ];
		yield 'wordpress-org' => [ 'wordpress-org' ];
	}

	#[DataProvider( 'kinds' )]
	public function test_a_number_that_differs_from_the_list_fails( string $kind ): void {
		$type   = 'full' === $kind ? 'ERROR' : 'ERROR_LOW_SEVERITY';
		$more   = [ ...self::listed( $type ), self::finding( 'src/A.php', self::FOPEN, 30, $type ) ];
		$fewer  = array_slice( self::listed( $type ), 1 );
		$render = static fn ( array $findings ): string => 'full' === $kind ? self::strict_json( $findings ) : self::per_file_json( $findings );

		[ $status, $output ] = $this->report( $kind, $render( $more ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/A.php::Plugin Check reports ' . self::FOPEN . ' 3 times in this file, and findings.txt lists it 2 times.', $output );
		self::assertStringContainsString( '  line 30, column 3: Found: ' . self::FOPEN . '.', $output );

		[ $status, $output ] = $this->report( $kind, $render( $fewer ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/A.php::Plugin Check reports ' . self::FOPEN . ' once in this file, and findings.txt lists it 2 times.', $output );
	}

	#[DataProvider( 'kinds' )]
	public function test_a_listed_finding_that_is_no_longer_reported_fails( string $kind ): void {
		$findings = array_slice( self::listed( 'full' === $kind ? 'ERROR' : 'ERROR_LOW_SEVERITY' ), 0, 2 );

		[ $status, $output ] = $this->report( $kind, 'full' === $kind ? self::strict_json( $findings ) : self::per_file_json( $findings ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/B.php::findings.txt lists ' . self::RENAME . ' once in this file, and Plugin Check no longer reports it.', $output );
	}

	/**
	 * What Plugin Check prints when it reports nothing: "Success: ..." for either kind, and for
	 * WordPress.org's scan nothing at all where its severity filter leaves nothing.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function nothing_reported(): iterable {
		yield 'full, success' => [ 'full', "Success: Checks complete. No errors found.\n" ];
		yield 'wordpress-org, success' => [ 'wordpress-org', "Success: Checks complete. No errors found.\n" ];
		yield 'wordpress-org, nothing' => [ 'wordpress-org', '' ];
	}

	#[DataProvider( 'nothing_reported' )]
	public function test_a_scan_that_reports_nothing_passes_only_an_empty_list( string $kind, string $output ): void {
		[ $status, $printed ] = $this->report( $kind, $output, "# Nothing stays.\n" );
		self::assertSame( 0, $status, $printed );
		self::assertStringContainsString( 'They are the 0 findings that findings.txt lists, in 0 pairs of file and code.', $printed );

		[ $status, $printed ] = $this->report( $kind, $output );
		self::assertSame( 1, $status, $printed );
		self::assertStringContainsString( '::error file=src/A.php::findings.txt lists ' . self::FOPEN . ' 2 times in this file, and Plugin Check no longer reports it.', $printed );
	}

	/**
	 * Output that is not Plugin Check's results, each in a kind that must refuse it.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function unreadable(): iterable {
		$finding = self::finding( 'src/A.php', self::FOPEN );
		$json    = static fn ( mixed $value ): string => json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		yield 'full, nothing' => [ 'full', '' ];
		yield 'full, an error of WP-CLI' => [ 'full', "Error: Plugin with slug backups-for-restic is not installed.\n" ];
		yield 'full, a PHP warning before the findings' => [ 'full', "PHP Warning:  Undefined variable \$x in /site/x.php on line 3\n" . self::strict_json( self::listed() ) ];
		yield 'full, two arrays' => [ 'full', self::strict_json( self::listed() ) . "\n" . self::strict_json( self::listed() ) ];
		yield 'full, an object' => [ 'full', $json( [ 'findings' => self::listed() ] ) ];
		yield 'full, a cut-off array' => [ 'full', substr( self::strict_json( self::listed() ), 0, -20 ) ];
		yield 'full, a finding without a code' => [ 'full', $json( [ array_diff_key( $finding, [ 'code' => true ] ) ] ) ];
		yield 'full, a finding without a severity' => [ 'full', $json( [ array_diff_key( $finding, [ 'severity' => true ] ) ] ) ];
		yield 'full, a type of another kind' => [ 'full', $json( [ [ 'type' => 'ERROR_LOW_SEVERITY' ] + $finding ] ) ];
		yield 'full, a line in quotes' => [ 'full', $json( [ [ 'line' => '10' ] + $finding ] ) ];
		yield 'full, the output of the other kind' => [ 'full', self::per_file_json( self::listed() ) ];
		yield 'wordpress-org, an error of WP-CLI' => [ 'wordpress-org', "Error: Invalid category.\n" ];
		yield 'wordpress-org, text before the first file' => [ 'wordpress-org', "Warning: something.\n" . self::per_file_json( self::listed() ) ];
		yield 'wordpress-org, no empty line after a file' => [ 'wordpress-org', str_replace( "]\n\nFILE", "]\nFILE", self::per_file_json( self::listed() ) ) ];
		yield 'wordpress-org, a file without its findings' => [ 'wordpress-org', "FILE: src/A.php\n\n" ];
		yield 'wordpress-org, a file with no finding' => [ 'wordpress-org', "FILE: src/A.php\n[]\n\n" ];
		yield 'wordpress-org, a cut-off array' => [ 'wordpress-org', "FILE: src/A.php\n" . substr( $json( [ $finding ] ), 0, -10 ) . "\n\n" ];
		yield 'wordpress-org, a finding without a message' => [ 'wordpress-org', "FILE: src/A.php\n" . $json( [ array_diff_key( $finding, [ 'message' => true ] ) ] ) . "\n\n" ];
		yield 'wordpress-org, a type of another kind' => [ 'wordpress-org', "FILE: src/A.php\n" . $json( [ [ 'type' => 'NOTICE' ] + $finding ] ) . "\n\n" ];
		yield 'wordpress-org, the output of the other kind' => [ 'wordpress-org', self::strict_json( self::listed() ) ];
	}

	#[DataProvider( 'unreadable' )]
	public function test_output_that_is_not_plugin_checks_results_fails( string $kind, string $output ): void {
		[ $status, $printed ] = $this->report( $kind, $output );
		self::assertSame( 1, $status, $printed );
		self::assertStringContainsString( '::error::Plugin Check printed something other than its results; see the log.', $printed );
	}

	public function test_an_error_that_would_block_a_submission_fails_even_where_the_list_names_it(): void {
		$findings = [ ...array_slice( self::listed( 'ERROR_LOW_SEVERITY' ), 0, 2 ), self::finding( 'src/B.php', self::RENAME, 10, 'ERROR' ) ];

		[ $status, $output ] = $this->report( 'wordpress-org', self::per_file_json( $findings ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/B.php,line=10,col=3::This would block a submission to WordPress.org: ' . self::RENAME . ': Found: ' . self::RENAME . '.', $output );
		self::assertStringContainsString( '1 of the findings are errors that block a submission to WordPress.org.', $output );
		self::assertStringContainsString( 'They are the 3 findings that findings.txt lists', $output );
	}

	public function test_only_the_scan_of_wordpress_org_leaves_out_the_warnings_of_the_readme_parser(): void {
		$readme = self::finding( 'readme.txt', 'readme_parser_warnings_trimmed_section_description', 0, 'WARNING' );

		[ $status, $output ] = $this->report( 'wordpress-org', self::per_file_json( [ ...self::listed( 'ERROR_LOW_SEVERITY' ), $readme ] ) );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( '3 findings in 2 files', $output );

		[ $status, $output ] = $this->report( 'full', self::strict_json( [ ...self::listed(), $readme ] ) );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=readme.txt,line=0,col=3::readme_parser_warnings_trimmed_section_description, which findings.txt does not list for this file', $output );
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
		[ $status, $output ] = $this->report( 'full', self::strict_json( self::listed() ), $inventory );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( '::error::' . $message, $output );
	}

	public function test_wrong_arguments_and_a_missing_file_end_with_status_two(): void {
		[ $status, $output ] = $this->run_script( [ 'quick', $this->scratch . '/results.txt', $this->scratch . '/findings.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'Usage: report.py full|wordpress-org RESULTS FINDINGS', $output );

		[ $status, $output ] = $this->run_script( [ 'full', $this->scratch . '/results.txt' ] );
		self::assertSame( 2, $status, $output );

		file_put_contents( $this->scratch . '/findings.txt', self::LIST );
		[ $status, $output ] = $this->run_script( [ 'full', $this->scratch . '/missing.txt', $this->scratch . '/findings.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'missing.txt', $output );
	}

	public function test_the_findings_that_annotations_hide_pass_where_annotated_txt_lists_them(): void {
		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...self::annotated() ] );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'Plugin Check with the annotations switched off: 6 findings in 3 files: 3 ERROR of severity 5, 1 ERROR of severity 7, 2 WARNING of severity 5.', $output );
		self::assertStringContainsString( "The annotations hide 3 findings in 1 files:\n     2 " . self::NONCE . " (WARNING of severity 5)\n     1 " . self::MYSQLI . ' (ERROR of severity 7)', $output );
		self::assertStringContainsString( 'They are the 3 findings that annotated.txt lists, in 2 lines.', $output );
	}

	/**
	 * A hidden finding that annotated.txt does not list: another code, another file, and a listed
	 * code of another type or severity.
	 *
	 * @return iterable<string, array{list<array<string, int|string>>, list<string>}>
	 */
	public static function unlisted_hidden(): iterable {
		yield 'another code' => [
			[ ...self::annotated(), self::finding( 'src/W.php', self::UNLINK, 50 ) ],
			[ '::error file=src/W.php,line=50,col=3::An annotation hides ' . self::UNLINK . ' (ERROR of severity 5), which annotated.txt does not list for this file: Found: ' . self::UNLINK . '.' ],
		];
		yield 'another file' => [
			[ ...self::annotated(), self::finding( 'src/V.php', self::NONCE, 50, 'WARNING' ) ],
			[ '::error file=src/V.php,line=50,col=3::An annotation hides ' . self::NONCE . ' (WARNING of severity 5), which annotated.txt does not list for this file' ],
		];
		yield 'another severity' => [
			[ ...array_slice( self::annotated(), 0, 2 ), self::finding( 'src/W.php', self::MYSQLI, 40, 'ERROR', 5 ) ],
			[
				'::error file=src/W.php,line=40,col=3::An annotation hides ' . self::MYSQLI . ' (ERROR of severity 5), which annotated.txt does not list for this file',
				'::error file=src/W.php::annotated.txt lists ' . self::MYSQLI . ' (ERROR of severity 7) once in this file, and no annotation hides it any more.',
			],
		];
		yield 'another type' => [
			[ ...array_slice( self::annotated(), 0, 2 ), self::finding( 'src/W.php', self::MYSQLI, 40, 'WARNING', 7 ) ],
			[ '::error file=src/W.php,line=40,col=3::An annotation hides ' . self::MYSQLI . ' (WARNING of severity 7), which annotated.txt does not list for this file' ],
		];
	}

	/**
	 * @param list<array<string, int|string>> $hidden   The findings beyond the scan of the package.
	 * @param list<string>                    $messages What the comparison says.
	 */
	#[DataProvider( 'unlisted_hidden' )]
	public function test_a_hidden_finding_that_annotated_txt_does_not_list_fails( array $hidden, array $messages ): void {
		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...$hidden ] );
		self::assertSame( 1, $status, $output );
		foreach ( $messages as $message ) {
			self::assertStringContainsString( $message, $output );
		}
		self::assertStringContainsString( 'The findings that the annotations hide are not those that ' . $this->scratch . '/annotated.txt lists.', $output );
	}

	public function test_a_number_of_hidden_findings_that_differs_from_annotated_txt_fails(): void {
		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...self::annotated(), self::finding( 'src/W.php', self::NONCE, 32, 'WARNING' ) ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/W.php::Annotations hide ' . self::NONCE . ' (WARNING of severity 5) 3 times in this file, and annotated.txt lists it 2 times.', $output );
		self::assertStringContainsString( '  line 32, column 3: Found: ' . self::NONCE . '.', $output );

		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...array_slice( self::annotated(), 1 ) ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/W.php::Annotations hide ' . self::NONCE . ' (WARNING of severity 5) once in this file, and annotated.txt lists it 2 times.', $output );
	}

	public function test_a_listed_line_that_no_annotation_hides_any_more_fails(): void {
		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...array_slice( self::annotated(), 0, 2 ) ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/W.php::annotated.txt lists ' . self::MYSQLI . ' (ERROR of severity 7) once in this file, and no annotation hides it any more.', $output );

		[ $status, $output ] = $this->hidden( self::listed() );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( 'The annotations hide 0 findings in 0 files:', $output );
		self::assertStringContainsString( '::error file=src/W.php::annotated.txt lists ' . self::NONCE . ' (WARNING of severity 5) 2 times in this file, and no annotation hides it any more.', $output );

		[ $status, $output ] = $this->hidden( self::listed(), self::listed(), "# No annotation hides anything.\n" );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( 'They are the 0 findings that annotated.txt lists, in 0 lines.', $output );
	}

	/**
	 * A scan of the copy that reports less than the scan of the package: a finding missing, or
	 * reported at another place.
	 *
	 * @return iterable<string, array{list<array<string, int|string>>, int}>
	 */
	public static function copies_that_report_less(): iterable {
		yield 'a finding missing' => [ [ ...array_slice( self::listed(), 0, 1 ), self::listed()[2], ...self::annotated() ], 0 ];
		yield 'a finding on another line' => [ [ ...array_slice( self::listed(), 0, 1 ), self::finding( 'src/A.php', self::FOPEN, 21 ), self::listed()[2], ...self::annotated() ], 1 ];
		yield 'a finding of another severity' => [ [ ...array_slice( self::listed(), 0, 1 ), self::finding( 'src/A.php', self::FOPEN, 20, 'ERROR', 6 ), self::listed()[2], ...self::annotated() ], 1 ];
	}

	/**
	 * @param list<array<string, int|string>> $findings What the scan of the copy reports.
	 * @param int                             $unlisted How many hidden findings annotated.txt does not list.
	 */
	#[DataProvider( 'copies_that_report_less' )]
	public function test_a_scan_of_the_copy_that_misses_a_finding_of_the_package_fails( array $findings, int $unlisted ): void {
		[ $status, $output ] = $this->hidden( $findings );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error file=src/A.php,line=20,col=3::The scan with the annotations switched off does not report this finding of the scan of the package: ' . self::FOPEN . ': Found: ' . self::FOPEN . '.', $output );
		self::assertStringContainsString( '::error::The scan with the annotations switched off misses 1 findings of the scan of the package: the copy differs from the package in more than its annotations.', $output );
		self::assertSame( $unlisted, substr_count( $output, 'which annotated.txt does not list for this file' ) );
	}

	public function test_an_unreadable_scan_of_the_copy_or_of_the_package_fails(): void {
		file_put_contents( $this->scratch . '/annotated.txt', self::ANNOTATED );
		foreach ( [ [ "Error: The plugin could not be found.\n", self::strict_json( self::listed() ) ], [ self::strict_json( [ ...self::listed(), ...self::annotated() ] ), '' ] ] as [ $copy, $package ] ) {
			file_put_contents( $this->scratch . '/copy.txt', $copy );
			file_put_contents( $this->scratch . '/package.txt', $package );

			[ $status, $output ] = $this->run_script( [ 'without-annotations', $this->scratch . '/copy.txt', $this->scratch . '/annotated.txt', $this->scratch . '/package.txt' ] );
			self::assertSame( 1, $status, $output );
			self::assertStringContainsString( '::error::Plugin Check printed something other than its results; see the log.', $output );
		}
	}

	/**
	 * Lines that annotated.txt cannot hold.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function malformed_annotated_lists(): iterable {
		$form = 'is not "<file> <code> <type> <severity> <number>"';
		yield 'no severity' => [ 'src/W.php ' . self::NONCE . " WARNING 2\n", "Line 1 $form: src/W.php " . self::NONCE . ' WARNING 2' ];
		yield 'the form of findings.txt' => [ 'src/W.php ' . self::NONCE . " 2\n", "Line 1 $form" ];
		yield 'a type of the scan of WordPress.org' => [ 'src/W.php ' . self::NONCE . " ERROR_LOW_SEVERITY 5 2\n", "Line 1 $form" ];
		yield 'a severity of 11' => [ 'src/W.php ' . self::NONCE . " WARNING 11 2\n", "Line 1 $form" ];
		yield 'a severity of 0' => [ 'src/W.php ' . self::NONCE . " WARNING 0 2\n", "Line 1 $form" ];
		yield 'a number of 0' => [ "# Comment.\nsrc/W.php " . self::NONCE . " WARNING 5 0\n", "Line 2 $form" ];
		yield 'a line twice' => [ self::ANNOTATED . 'src/W.php ' . self::MYSQLI . " ERROR 7 1\n", 'Line 5 names src/W.php ' . self::MYSQLI . ' ERROR 7 a second time.' ];
	}

	#[DataProvider( 'malformed_annotated_lists' )]
	public function test_an_annotated_list_out_of_its_format_cannot_be_read( string $inventory, string $message ): void {
		[ $status, $output ] = $this->hidden( [ ...self::listed(), ...self::annotated() ], self::listed(), $inventory );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( '::error::' . $message, $output );
	}

	public function test_the_comparison_without_annotations_needs_the_scan_of_the_package(): void {
		file_put_contents( $this->scratch . '/annotated.txt', self::ANNOTATED );
		file_put_contents( $this->scratch . '/copy.txt', self::strict_json( self::listed() ) );

		[ $status, $output ] = $this->run_script( [ 'without-annotations', $this->scratch . '/copy.txt', $this->scratch . '/annotated.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'report.py without-annotations RESULTS ANNOTATED PACKAGE_RESULTS', $output );

		[ $status, $output ] = $this->run_script( [ 'full', $this->scratch . '/copy.txt', $this->scratch . '/annotated.txt', $this->scratch . '/copy.txt' ] );
		self::assertSame( 2, $status, $output );

		[ $status, $output ] = $this->run_script( [ 'without-annotations', $this->scratch . '/copy.txt', $this->scratch . '/annotated.txt', $this->scratch . '/missing.txt' ] );
		self::assertSame( 2, $status, $output );
		self::assertStringContainsString( 'missing.txt', $output );
	}

	/**
	 * One finding as the scan with nothing set aside prints it.
	 *
	 * @param string $file     File of the package.
	 * @param string $code     Code.
	 * @param int    $line     Line.
	 * @param string $type     Type.
	 * @param int    $severity Severity.
	 * @return array{file: string, line: int, column: int, type: string, severity: int, code: string, message: string}
	 */
	private static function finding( string $file, string $code, int $line = 10, string $type = 'ERROR', int $severity = 5 ): array {
		return [
			'file'     => $file,
			'line'     => $line,
			'column'   => 3,
			'type'     => $type,
			'severity' => $severity,
			'code'     => $code,
			'message'  => 'Found: ' . $code . '.',
		];
	}

	/**
	 * The three findings that LIST names.
	 *
	 * @param string $type Their type.
	 * @return list<array{file: string, line: int, column: int, type: string, severity: int, code: string, message: string}>
	 */
	private static function listed( string $type = 'ERROR' ): array {
		return [
			self::finding( 'src/A.php', self::FOPEN, 10, $type ),
			self::finding( 'src/A.php', self::FOPEN, 20, $type ),
			self::finding( 'src/B.php', self::RENAME, 10, $type ),
		];
	}

	/**
	 * The three findings that ANNOTATED names, as the scan of the copy reports them.
	 *
	 * @return list<array{file: string, line: int, column: int, type: string, severity: int, code: string, message: string}>
	 */
	private static function annotated(): array {
		return [
			self::finding( 'src/W.php', self::NONCE, 30, 'WARNING' ),
			self::finding( 'src/W.php', self::NONCE, 31, 'WARNING' ),
			self::finding( 'src/W.php', self::MYSQLI, 40, 'ERROR', 7 ),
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
	 * The output of --format=json with WordPress.org's fields: for each file a line "FILE: <path>",
	 * the file's findings with line, column, type, code, message and docs, and an empty line.
	 *
	 * @param list<array<string, int|string>> $findings Findings.
	 * @return string Output.
	 */
	private static function per_file_json( array $findings ): string {
		$files = [];
		foreach ( $findings as $finding ) {
			$files[ $finding['file'] ][] = [
				'line'    => $finding['line'],
				'column'  => $finding['column'],
				'type'    => $finding['type'],
				'code'    => $finding['code'],
				'message' => $finding['message'],
				'docs'    => '',
			];
		}
		$output = '';
		foreach ( $files as $file => $items ) {
			$output .= 'FILE: ' . $file . "\n" . json_encode( $items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n\n";
		}
		return $output;
	}

	/**
	 * Runs report.py on an output of Plugin Check and a list.
	 *
	 * @param string $kind      Kind of output.
	 * @param string $output    What Plugin Check printed.
	 * @param string $inventory The list of the findings that stay.
	 * @return array{int, string} The exit status and what the script printed.
	 */
	private function report( string $kind, string $output, string $inventory = self::LIST ): array {
		file_put_contents( $this->scratch . '/results.txt', $output );
		file_put_contents( $this->scratch . '/findings.txt', $inventory );
		return $this->run_script( [ $kind, $this->scratch . '/results.txt', $this->scratch . '/findings.txt' ] );
	}

	/**
	 * Runs report.py on the scan of the copy without annotations, the scan of the package, and a
	 * list of the findings that annotations hide.
	 *
	 * @param list<array<string, int|string>> $copy      What the scan of the copy reports.
	 * @param list<array<string, int|string>> $package   What the scan of the package reports.
	 * @param string                          $annotated The list.
	 * @return array{int, string} The exit status and what the script printed.
	 */
	private function hidden( array $copy, array $package = [], string $annotated = self::ANNOTATED ): array {
		file_put_contents( $this->scratch . '/copy.txt', self::strict_json( $copy ) );
		file_put_contents( $this->scratch . '/package.txt', self::strict_json( [] === $package ? self::listed() : $package ) );
		file_put_contents( $this->scratch . '/annotated.txt', $annotated );
		return $this->run_script( [ 'without-annotations', $this->scratch . '/copy.txt', $this->scratch . '/annotated.txt', $this->scratch . '/package.txt' ] );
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
