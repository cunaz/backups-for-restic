<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The database mutation gate runs in parts, each with some of its source files, and a job that
 * keeps the gate's name holds the sum of their counts to the floors of the configuration
 * (bin/mutation-verdict.sh, database-mutation.yml, docs/04 §5.6). The sum must be held as one run
 * of the whole gate would be: by Infection's own check of the floors and by the bound of
 * bin/mutation-gate.sh, with the floors read as that script reads them; and every source file
 * must lie in exactly one part.
 */
final class MutationVerdictTest extends TestCase {

	/**
	 * The runs of MutationGatesTest whose timed-out or skipped mutants bound the score, with
	 * Infection's own exit status 0: the counts "killed errored syntax escaped timed-out
	 * not-covered [skipped]", the gate script's exit status, and what it prints about the bounds.
	 *
	 * @return array<string, array{string, int, string}>
	 */
	public static function bounded_runs(): array {
		$runs = [];
		foreach ( MutationGatesTest::timed_out_runs() as $name => [ $counts, $infection, $expected, $annotation ] ) {
			if ( '0' === $infection ) {
				$runs[ $name ] = [ $counts, $expected, $annotation ];
			}
		}
		return $runs;
	}

	/**
	 * The sum of two parts gets the gate script's annotation for the same counts in one run, and
	 * fails where that script fails or where Infection's own check of the floors 80 % and 84 %
	 * would have failed the run (here only for 30 detected of 40, which the gate's test gives
	 * Infection's status 0).
	 */
	#[DataProvider( 'bounded_runs' )]
	public function test_the_sum_of_the_parts_is_bounded_as_one_run_of_the_gate( string $counts, int $gate, string $annotation ): void {
		$infection_fails     = self::infection_fails( $counts, 80.0, 84.0 );
		[ $status, $output ] = self::verdict( "    \"minMsi\": 80,\n    \"minCoveredMsi\": 84,\n", self::halves( $counts ) );
		self::assertSame( $infection_fails ? 1 : $gate, $status, $output );
		if ( '' === $annotation ) {
			self::assertStringNotContainsString( '::notice::', $output );
			self::assertStringNotContainsString( 'more than 5 percent', $output );
			self::assertStringNotContainsString( 'Infection skipped', $output );
		} else {
			self::assertStringContainsString( $annotation, $output );
			self::assertStringNotContainsString( str_starts_with( $annotation, '::notice::' ) ? 'leave a score below its floor' : '::notice::', $output );
		}
		if ( $infection_fails ) {
			self::assertStringContainsString( '::error::The MSI of the parts together lies below its floor: Infection would fail one run of the whole gate with these counts.', $output );
		} else {
			self::assertStringNotContainsString( 'lies below its floor', $output );
		}
	}

	/**
	 * The floors as MutationGatesTest has the gate script read them from the configuration,
	 * with 10 timed-out mutants of 100 in two parts: the verdict refuses what the script refuses,
	 * with the same words, and holds the sum to what it reads. The floors on the command line are
	 * the gate script's alone; the parts set theirs to 0 there.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function floor_readings(): array {
		$readings = [];
		foreach ( MutationGatesTest::floor_readings() as $name => [ $floors, $options, $printed ] ) {
			if ( [] === $options ) {
				$readings[ $name ] = [ $floors, $printed ];
			}
		}
		return $readings;
	}

	#[DataProvider( 'floor_readings' )]
	public function test_the_verdict_reads_the_floors_as_the_gate_script_does( string $floors, string $printed ): void {
		[ $status, $output ] = self::verdict( $floors, self::halves( '85 0 0 5 10 0' ) );
		// Each reading either fails or holds the run to 86 %, which its lower bound of 85 % misses.
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( $printed, $output );
	}

	/**
	 * Infection's own check of the sum: its MSI and covered code MSI, rounded half up to
	 * hundredths, against the floors, without a bound (no timed-out or skipped mutant). The
	 * counts are "killed errored syntax escaped timed-out not-covered", the floors MSI and
	 * covered code MSI.
	 *
	 * @return array<string, array{string, string, string, int, string}>
	 */
	public static function scores(): array {
		return [
			'both scores at their floors'                => [ '80 0 0 16 0 4', '80', '83.33', 0, 'MSI 80.00 %, covered code MSI 83.33 %' ],
			// 639 of 800 is 79.875 % exactly, which rounds half up to 79.88 %.
			'a half rounds up to the floor'              => [ '639 0 0 161 0 0', '79.88', '79.88', 0, 'MSI 79.88 %, covered code MSI 79.88 %' ],
			'and lies below a floor above it'            => [ '639 0 0 161 0 0', '79.89', '79.88', 1, '::error::The MSI of the parts together lies below its floor' ],
			'79.99 % lies below 80 %'                    => [ '15998 0 0 4002 0 0', '80', '80', 1, '::error::The MSI of the parts together lies below its floor' ],
			'errors and syntax errors count as detected' => [ '70 5 5 20 0 0', '80', '80', 0, 'MSI 80.00 %, covered code MSI 80.00 %' ],
			'the covered code MSI below its floor'       => [ '83 0 0 17 0 0', '80', '84', 1, '::error::The covered code MSI of the parts together lies below its floor' ],
			'not covered mutants lower only the MSI'     => [ '84 0 0 0 0 16', '84.01', '84', 1, '::error::The MSI of the parts together lies below its floor' ],
			'floors of 0 are no check'                   => [ '0 0 0 10 0 0', '0', '0', 0, 'MSI 0.00 %, covered code MSI 0.00 %' ],
			'a floor in hundredths'                      => [ '8450 0 0 1550 0 0', '84.5', '84.5', 0, 'against the floors 84.50 % and 84.50 %' ],
		];
	}

	#[DataProvider( 'scores' )]
	public function test_infection_s_own_check_holds_the_sum_to_the_floors( string $counts, string $msi, string $covered, int $expected, string $printed ): void {
		[ $status, $output ] = self::verdict( "    \"minMsi\": $msi,\n    \"minCoveredMsi\": $covered,\n", self::halves( $counts ) );
		self::assertSame( $expected, $status, $output );
		self::assertStringContainsString( $printed, $output );
		self::assertSame( $expected, self::infection_fails( $counts, (float) $msi, (float) $covered ) ? 1 : 0, 'Infection\'s own arithmetic gives the same verdict.' );
	}

	public function test_the_counts_of_every_part_are_added_up(): void {
		$parts               = [
			"Total: 11\n\nKilled by Test Framework: 5\nKilled by Static Analysis: 1\nErrored: 1\nSyntax Errors: 0\nEscaped: 1\nTimed Out: 0\nSkipped: 0\nIgnored: 1\nNot Covered: 2\n",
			"Total: 9\n\nKilled by Test Framework: 6\nKilled by Static Analysis: 0\nErrored: 0\nSyntax Errors: 1\nEscaped: 1\nTimed Out: 0\nSkipped: 0\nIgnored: 0\nNot Covered: 1\n",
			"Total: 4\n\nKilled by Test Framework: 3\nKilled by Static Analysis: 0\nErrored: 0\nSyntax Errors: 0\nEscaped: 1\nTimed Out: 0\nSkipped: 0\nIgnored: 0\nNot Covered: 0\n",
		];
		[ $status, $output ] = self::verdict( "    \"minMsi\": 70,\n    \"minCoveredMsi\": 80,\n", $parts );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString( "The sum of the 3 parts:\nTotal: 24\nKilled by Test Framework: 14\nKilled by Static Analysis: 1\nErrored: 1\nSyntax Errors: 1\nEscaped: 3\nTimed Out: 0\nSkipped: 0\nIgnored: 1\nNot Covered: 3\n", $output );
		// 17 detected of 23 scored (the total less the ignored one), and of 20 covered.
		self::assertStringContainsString( 'MSI 73.91 %, covered code MSI 85.00 %, against the floors 70.00 % and 80.00 %.', $output );
	}

	/**
	 * Summaries that the verdict cannot add up, and the arguments it refuses: each fails it.
	 *
	 * @return array<string, array{list<string|null>, list<string>, string}>
	 */
	public static function unreadable_parts(): array {
		$whole = "Total: 10\n\nKilled by Test Framework: 9\nKilled by Static Analysis: 0\nErrored: 0\nSyntax Errors: 0\nEscaped: 1\nTimed Out: 0\nSkipped: 0\nIgnored: 0\nNot Covered: 0\n";
		return [
			'a part without its summary' => [ [ $whole, null ], [ '--configuration=infection.json5.dist' ], '::error::The summary ' ],
			'a summary without a count'  => [ [ $whole, str_replace( "Errored: 0\n", '', $whole ) ], [ '--configuration=infection.json5.dist' ], 'has no line "Errored: N", so the counts of that part are unknown.' ],
			'counts beside the total'    => [ [ $whole, str_replace( 'Escaped: 1', 'Escaped: 2', $whole ) ], [ '--configuration=infection.json5.dist' ], 'add up to 11, not to its total of 10, so the summary cannot be trusted.' ],
			'no summary at all'          => [ [], [ '--configuration=infection.json5.dist' ], '::error::No summary log of a part was given, so nothing was measured.' ],
			'parts that mutated nothing' => [ [ str_replace( [ 'Total: 10', 'Test Framework: 9', 'Escaped: 1' ], [ 'Total: 0', 'Test Framework: 0', 'Escaped: 0' ], $whole ) ], [ '--configuration=infection.json5.dist' ], '::error::The parts mutated nothing: no score was measured.' ],
			'floors on the command line' => [ [ $whole ], [ '--min-msi=0' ], '::error::--min-msi=0: the verdict takes the configuration and the summary logs of the parts, and the floors only from the configuration.' ],
			'no configuration'           => [ [ $whole ], [ '--configuration=missing.json5' ], '::error::The Infection configuration missing.json5 cannot be read' ],
		];
	}

	/**
	 * @param list<string|null> $parts     Summaries; null for one whose file is missing.
	 * @param list<string>      $arguments Arguments before the summaries.
	 */
	#[DataProvider( 'unreadable_parts' )]
	public function test_a_part_that_cannot_be_counted_fails_the_verdict( array $parts, array $arguments, string $printed ): void {
		[ $status, $output ] = self::verdict( "    \"minMsi\": 80,\n    \"minCoveredMsi\": 84,\n", $parts, $arguments );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( $printed, $output );
	}

	/**
	 * The workflow's parts mutate each source file of the gate's configuration in exactly one
	 * part, by Infection's --filter, which keeps a file whose real path a pattern matches; so
	 * also a file that is added later, whatever its name.
	 */
	public function test_the_parts_mutate_every_source_file_once(): void {
		$root     = dirname( __DIR__, 3 );
		$patterns = self::parts( self::workflow() );
		self::assertCount( 2, $patterns );
		$config = (array) json_decode( (string) preg_replace( '#^\s*//.*$#m', '', (string) file_get_contents( $root . '/infection-database.json5.dist' ) ), true, 512, JSON_THROW_ON_ERROR );
		$files  = [];
		foreach ( (array) ( $config['source']['directories'] ?? [] ) as $directory ) {
			$found = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $found as $file ) {
				if ( $file instanceof \SplFileInfo && str_ends_with( $file->getFilename(), '.php' ) ) {
					$files[] = (string) $file->getRealPath();
				}
			}
		}
		self::assertGreaterThan( 20, count( $files ) );
		$later = [ 'Alpha', 'Mu', 'Nu', 'Omega', 'Pi', 'Zulu', 'apply', 'mu', 'nu', '0Restore', '_Private', 'Ärger', 'A', 'M', 'N', 'Z', 'M1', 'N1' ];
		foreach ( $later as $name ) {
			$files[] = $root . '/src/Database/Restore/' . $name . '.php';
			$files[] = $root . '/src/Jobs/Apply/Old/' . $name . '.php';
		}
		$counts = array_fill( 1, count( $patterns ), 0 );
		foreach ( $files as $file ) {
			$parts = array_keys( array_filter( $patterns, static fn ( string $pattern ): bool => 1 === preg_match( $pattern, $file ) ) );
			self::assertCount( 1, $parts, $file . ' lies in the parts ' . implode( ', ', $parts ) . '.' );
			++$counts[ $parts[0] ];
		}
		self::assertNotContains( 0, $counts, 'Each part has files.' );
	}

	/**
	 * Each part runs the gate with its pattern and Infection's floors at 0, and the job that keeps
	 * the gate's name runs the verdict on the summary of every part with the configuration's
	 * floors, after both parts and also when one failed, and fails unless both passed; it installs
	 * no Composer. A change to the verdict script runs the workflow.
	 */
	public function test_the_job_with_the_gates_name_holds_both_parts_to_the_floors(): void {
		$workflow = self::workflow();
		$parts    = self::parts( $workflow );
		self::assertSame( 1, preg_match( '/^  mutation:\n((?:(?:    .*)?\n)+)/m', $workflow, $mutation ) );
		self::assertStringContainsString( "    name: Mutation testing (database code, MySQL 8.4, part \${{ matrix.part }} of 2)\n", $mutation[1] );
		self::assertStringContainsString( "      - run: composer mutation:database -- --no-progress \"--filter=\$FILES\" --min-msi=0 --min-covered-msi=0\n", $mutation[1] );
		self::assertStringContainsString( "          FILES: \${{ matrix.files }}\n", $mutation[1] );
		self::assertSame( 1, preg_match_all( '/--min-msi=/', $mutation[1] ), 'Only the gate step sets floors.' );
		self::assertStringContainsString( "          name: database-mutation-logs-\${{ matrix.part }}\n          path: .tools/infection-database/\n", $mutation[1] );

		self::assertSame( 1, preg_match( '/^  verdict:\n((?:(?:    .*)?\n)+)/m', $workflow, $verdict ) );
		self::assertStringContainsString( "    name: Mutation testing (database code, MySQL 8.4)\n    needs: mutation\n", $verdict[1] );
		self::assertStringContainsString( "    if: \${{ !cancelled() }}\n", $verdict[1] );
		// The verdict runs no Composer, so setup-php installs none, which it would not verify.
		self::assertStringContainsString( "          coverage: none\n          # This job runs no Composer; without this, setup-php installs the latest unverified.\n          tools: none\n", $verdict[1] );
		self::assertStringContainsString( "          pattern: database-mutation-logs-*\n          path: \${{ runner.temp }}/parts\n", $verdict[1] );
		$summaries = implode( ' ', array_map( static fn ( int $part ): string => '"$RUNNER_TEMP/parts/database-mutation-logs-' . $part . '/summary.log"', array_keys( $parts ) ) );
		self::assertStringContainsString( '        run: bin/mutation-verdict.sh --configuration=infection-database.json5.dist ' . $summaries . "\n", $verdict[1] );
		self::assertStringContainsString( "        if: always()\n        env:\n          PARTS: \${{ needs.mutation.result }}\n", $verdict[1] );
		self::assertStringContainsString( "          test \"\$PARTS\" = success\n", $verdict[1] );

		self::assertSame( 1, preg_match( "/^  pull_request:\n(?:    #.*\n)*    paths:\n((?:      - '[^']+'\n)+)/m", $workflow, $paths ) );
		self::assertStringContainsString( "      - 'bin/mutation-verdict.sh'\n", $paths[1] );
		self::assertStringContainsString( "      - 'infection-database.json5.dist'\n", $paths[1] );
	}

	/** The text of the database gate's workflow. */
	private static function workflow(): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/.github/workflows/database-mutation.yml' );
	}

	/**
	 * The patterns of the workflow's parts, by part number, as Infection reads a --filter that is
	 * a regular expression.
	 *
	 * @return array<int, string>
	 */
	private static function parts( string $workflow ): array {
		preg_match_all( "/^          - part: (\d+)\n            files: '([^']+)'\n/m", $workflow, $found, PREG_SET_ORDER );
		$patterns = [];
		foreach ( $found as [ , $part, $pattern ] ) {
			self::assertStringNotContainsString( ',', $pattern, 'Infection splits a filter at its commas.' );
			self::assertNotFalse( @preg_match( $pattern, '' ), $pattern );
			$patterns[ (int) $part ] = $pattern;
		}
		self::assertSame( range( 1, count( $patterns ) ), array_keys( $patterns ), 'The parts are numbered from 1.' );
		return $patterns;
	}

	/**
	 * The counts "killed errored syntax escaped timed-out [not-covered [skipped]]" in two
	 * summaries of Infection's format, the first with half of each count, rounded down.
	 *
	 * @return list<string>
	 */
	private static function halves( string $counts ): array {
		$numbers = array_map( 'intval', explode( ' ', $counts ) ) + array_fill( 0, 7, 0 );
		$first   = array_map( static fn ( int $count ): int => intdiv( $count, 2 ), $numbers );
		$second  = array_map( static fn ( int $count, int $half ): int => $count - $half, $numbers, $first );
		return [ self::summary( $first ), self::summary( $second ) ];
	}

	/**
	 * A summary of Infection's format.
	 *
	 * @param array<int, int> $numbers Killed, errored, syntax errors, escaped, timed out, not covered, skipped.
	 */
	private static function summary( array $numbers ): string {
		[ $killed, $errored, $syntax, $escaped, $timed, $uncovered, $skipped ] = $numbers;
		return sprintf( "Total: %d\n\nKilled by Test Framework: %d\nKilled by Static Analysis: 0\nErrored: %d\nSyntax Errors: %d\nEscaped: %d\nTimed Out: %d\nSkipped: %d\nIgnored: 0\nNot Covered: %d\n", array_sum( $numbers ), $killed, $errored, $syntax, $escaped, $timed, $skipped, $uncovered );
	}

	/**
	 * Whether Infection 0.35.10 fails a run with these counts: MinMsiChecker against the floors,
	 * with Calculator's scores.
	 */
	private static function infection_fails( string $counts, float $msi_floor, float $covered_floor ): bool {
		[ $killed, $errored, $syntax, , $timed, $uncovered, $skipped ] = array_map( 'intval', explode( ' ', $counts ) ) + array_fill( 0, 7, 0 );
		$total    = array_sum( array_map( 'intval', explode( ' ', $counts ) ) ) - $skipped;
		$detected = $killed + $errored + $syntax + $timed;
		$msi      = 0 !== $total ? round( 100 * $detected / $total, 2, PHP_ROUND_HALF_UP ) : 0.0;
		$covered  = 0 !== $total - $uncovered ? round( 100 * $detected / ( $total - $uncovered ), 2, PHP_ROUND_HALF_UP ) : 0.0;
		return ( $msi_floor > 0 && $msi < $msi_floor ) || ( $covered_floor > 0 && $covered < $covered_floor );
	}

	/**
	 * Runs a copy of the verdict script in a scratch directory with a configuration that has the
	 * given lines of floors, on the given summaries.
	 *
	 * @param list<string|null> $parts     Summaries; null for one whose file is missing.
	 * @param list<string>      $arguments Arguments before the summaries; the configuration's by default.
	 * @return array{int, string} The exit status and the output.
	 */
	private static function verdict( string $floors, array $parts, array $arguments = [ '--configuration=infection.json5.dist' ] ): array {
		$root = TempDir::create( 'mutation-verdict' );
		try {
			mkdir( $root . '/bin' );
			copy( dirname( __DIR__, 3 ) . '/bin/mutation-verdict.sh', $root . '/bin/mutation-verdict.sh' );
			file_put_contents( $root . '/infection.json5.dist', "{\n" . $floors . "    \"logs\": {\n        \"summary\": \".tools/infection/summary.log\"\n    }\n}\n" );
			$summaries = [];
			foreach ( $parts as $number => $summary ) {
				$path = $root . '/part-' . ( $number + 1 ) . '/summary.log';
				if ( null !== $summary ) {
					mkdir( dirname( $path ) );
					file_put_contents( $path, $summary );
				}
				$summaries[] = $path;
			}
			$process = proc_open(
				array_merge( [ 'bash', $root . '/bin/mutation-verdict.sh' ], $arguments, $summaries ),
				[
					1 => [ 'pipe', 'w' ],
					2 => [ 'redirect', 1 ],
				],
				$pipes,
				$root,
				[ 'PATH' => dirname( PHP_BINARY ) . PATH_SEPARATOR . getenv( 'PATH' ) ] + getenv()
			);
			self::assertIsResource( $process );
			$output = (string) stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			return [ proc_close( $process ), $output ];
		} finally {
			TempDir::remove( $root );
		}
	}
}
