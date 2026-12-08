<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The three steps of .github/actions/check-package that run Plugin Check (docs/04 §5.8). The
 * test runs each step's script with stand-ins for php and python3 and reads the arguments that
 * the scripts, WP-CLI and report.py would get.
 *
 * The scan with nothing set aside: Plugin Check 2.2.0 prepares its runtime checks before
 * WordPress loads the plugins only when WP-CLI's first two arguments are "plugin check"
 * (CLI_Runner::is_plugin_check()), and no option may narrow what it scans or reports. The scan
 * of WordPress.org: the arguments of the plugin directory's Plugin_Scan::run_plugin_check()
 * (meta repository, r15761), in their order, on the built package. The scan with the
 * annotations switched off: the same as the first, on a copy that is made and checked first,
 * and compared with the first.
 */
final class PluginCheckStepTest extends TestCase {

	/** The options of `wp plugin check` that narrow what it scans or what it reports. */
	private const array NARROWING = [
		'--checks',
		'--exclude-checks',
		'--categories',
		'--ignore-codes',
		'--exclude-files',
		'--exclude-directories',
		'--ignore-warnings',
		'--ignore-errors',
		'--severity',
		'--error-severity',
		'--warning-severity',
		'--include-low-severity-errors',
		'--include-low-severity-warnings',
		'--mode',
	];

	private string $scratch;

	protected function setUp(): void {
		$this->scratch = TempDir::create( 'plugin-check-step' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	public function test_the_full_scan_sets_nothing_aside_and_gives_wp_cli_plugin_check_as_its_first_arguments(): void {
		[ , $checks, $reports ] = $this->run_step( 'Run Plugin Check' );
		self::assertCount( 1, $checks );
		self::assertStringStartsWith( '.tools/bin/wp plugin check backups-for-restic ', $checks[0] );
		self::assertStringContainsString( ' --path=/runner/temp/plugin-check/site', $checks[0] );
		foreach ( self::NARROWING as $option ) {
			self::assertStringNotContainsString( ' ' . $option, $checks[0] );
		}
		self::assertSame( [ '/action/report.py full ' . $this->scratch . '/plugin-check-results.txt /action/findings.txt' ], $reports );
	}

	public function test_the_scan_as_wordpress_org_runs_it_has_its_arguments_in_their_order_on_the_built_package(): void {
		[ $step, $checks, $reports ] = $this->run_step( 'Plugin Check as WordPress.org runs it on a submission' );
		self::assertStringContainsString( "        PACKAGE: \${{ github.workspace }}/build/backups-for-restic\n", $step );
		self::assertSame(
			[ '.tools/bin/wp --url=https://wordpress.org/plugins plugin check --error-severity=7 --warning-severity=6 --include-low-severity-errors --exclude-checks=prefixing --categories=plugin_repo --format=json --slug=backups-for-restic /workspace/build/backups-for-restic --require=/runner/temp/plugin-check/site/wp-content/plugins/plugin-check/cli.php --path=/runner/temp/plugin-check/site' ],
			$checks
		);
		self::assertSame( [ '/action/report.py wordpress-org ' . $this->scratch . '/plugin-check-wordpress-org.txt /action/findings.txt' ], $reports );
	}

	public function test_the_scan_with_the_annotations_switched_off_scans_a_checked_copy_as_the_package_is_scanned(): void {
		[ , $checks, $reports, $calls ] = $this->run_step( 'Plugin Check with the annotations switched off' );

		$copy = $this->scratch . '/without-annotations/backups-for-restic';
		self::assertSame(
			[
				'bin/copy-without-annotations.php /workspace/build/backups-for-restic ' . $copy,
				'bin/copy-without-annotations.php --check /workspace/build/backups-for-restic ' . $copy,
				'.tools/bin/wp plugin check ' . $copy . ' --slug=backups-for-restic --format=strict-json --fields=file,line,column,type,severity,code,message --require=/runner/temp/plugin-check/site/wp-content/plugins/plugin-check/cli.php --path=/runner/temp/plugin-check/site',
			],
			$calls
		);
		self::assertDirectoryExists( dirname( $copy ) );
		foreach ( self::NARROWING as $option ) {
			self::assertStringNotContainsString( ' ' . $option, $checks[0] );
		}
		self::assertSame( [ '/action/report.py without-annotations ' . $this->scratch . '/plugin-check-without-annotations.txt /action/annotated.txt ' . $this->scratch . '/plugin-check-results.txt' ], $reports );
	}

	/**
	 * Runs the script of a step of the action with stand-ins for php and python3.
	 *
	 * @param string $name The step's name.
	 * @return array{string, list<string>, list<string>, list<string>} The step as the action
	 *         writes it, the calls of WP-CLI that run Plugin Check, the arguments of each call of
	 *         python3, and the arguments of each call of php.
	 */
	private function run_step( string $name ): array {
		$action = (string) file_get_contents( dirname( __DIR__, 3 ) . '/.github/actions/check-package/action.yml' );
		self::assertSame( 1, preg_match( '/^    - name: ' . preg_quote( $name, '/' ) . '\n((?: {6}.*\n|\n)+)/m', $action, $step ), "The action has the step \"$name\"." );
		self::assertSame( 1, preg_match( '/^      run: \|\n((?: {8}.*\n|\n)+)/m', $step[1], $run ), 'The step has a run block.' );
		file_put_contents( $this->scratch . '/step.sh', (string) preg_replace( '/^ {8}/m', '', $run[1] ) );
		mkdir( $this->scratch . '/bin' );
		file_put_contents( $this->scratch . '/bin/php', "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> \"\$CALLS\"\n" );
		file_put_contents( $this->scratch . '/bin/python3', "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> \"\$REPORTS\"\n" );
		chmod( $this->scratch . '/bin/php', 0755 );
		chmod( $this->scratch . '/bin/python3', 0755 );
		$process = proc_open(
			[ 'bash', '--noprofile', '--norc', '-eo', 'pipefail', $this->scratch . '/step.sh' ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes,
			$this->scratch,
			[
				'PATH'               => $this->scratch . '/bin:' . getenv( 'PATH' ),
				'CALLS'              => $this->scratch . '/calls',
				'REPORTS'            => $this->scratch . '/reports',
				'SITE'               => '/runner/temp/plugin-check/site',
				'PACKAGE'            => '/workspace/build/backups-for-restic',
				'RUNNER_TEMP'        => $this->scratch,
				'GITHUB_ACTION_PATH' => '/action',
			]
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		self::assertSame( 0, proc_close( $process ), $output );
		$calls = is_file( $this->scratch . '/calls' ) ? array_map( 'strval', (array) file( $this->scratch . '/calls', FILE_IGNORE_NEW_LINES ) ) : [];
		return [
			$step[1],
			array_values( array_filter( $calls, static fn ( string $call ): bool => str_contains( $call, 'plugin check' ) ) ),
			is_file( $this->scratch . '/reports' ) ? array_map( 'strval', (array) file( $this->scratch . '/reports', FILE_IGNORE_NEW_LINES ) ) : [],
			$calls,
		];
	}
}
