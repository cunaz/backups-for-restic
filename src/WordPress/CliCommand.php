<?php
/**
 * WP-CLI commands.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\WordPress;

use BackupsForRestic\Doctor\Doctor;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\ValidationFailed;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Maintenance\CheckUnverified;
use BackupsForRestic\Jobs\Restore\RestoreRequest;
use BackupsForRestic\Restore\ApplyManifest;
use BackupsForRestic\Restore\SnapshotBrowser;
use BackupsForRestic\Settings\Schema;
use BackupsForRestic\Support\GoQuote;

defined( 'ABSPATH' ) || exit;

/**
 * Manages backups from the command line (docs/02-architecture.md §13.3). Optional: every
 * command has an equivalent in the admin area.
 */
final class CliCommand {

	/** How many stored jobs that cannot be read status names, newest first, as the page shows them. */
	private const int UNREADABLE_SHOWN = 5;

	/**
	 * Whether this process ticks for "tick" or a command that waits for its job, which say what
	 * to run when their tick puts the site into maintenance for a database exchange
	 * (exchange_elsewhere()).
	 *
	 * @var bool
	 */
	private static bool $ticking = false;

	/**
	 * Whether a tick of this process may put the site into maintenance for a database exchange
	 * (ExchangeSite::$driver): it ticks for this plugin's command at a terminal, whose operator it
	 * then tells to run the command again, which WordPress starts in that maintenance. The plugin
	 * starts no process itself (docs/03, principle 3), and a command that a cron job runs has no
	 * operator to follow it: such a tick leaves the site up.
	 *
	 * @return bool Whether this process drives an exchange.
	 */
	public static function drives_exchange(): bool {
		return self::$ticking && defined( 'STDIN' ) && defined( 'STDOUT' ) && stream_isatty( STDIN ) && stream_isatty( STDOUT );
	}

	/**
	 * Registers the command.
	 *
	 * @param Container $container Services.
	 */
	public static function register( Container $container ): void {
		// The maintenance gate recognises the command by this name before WordPress loads.
		\WP_CLI::add_command( FileMaintenanceGate::COMMAND, new self( $container ) );
	}

	/**
	 * Creates the command.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private readonly Container $container ) {
	}

	/**
	 * Checks whether this server can run backups.
	 */
	public function doctor(): void {
		$blocked = false;
		foreach ( $this->container->doctor( true ) as $check ) {
			$texts   = Messages::check( $check );
			$blocked = $blocked || 'critical' === $check->status;
			\WP_CLI::line( sprintf( '[%s] %s %s', $check->status, $texts['label'], $texts['description'] ) );
		}
		if ( $blocked ) {
			\WP_CLI::error( __( 'This server cannot run backups yet.', 'backups-for-restic' ) );
		}
		\WP_CLI::success( __( 'This server can run backups.', 'backups-for-restic' ) );
	}

	/**
	 * Prints repository credentials and the commands for offline recovery.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Allow the complete kit to be written to a file or pipe.
	 *
	 * @subcommand recovery-kit
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function recovery_kit( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args['force'] ) && ( ! function_exists( 'stream_isatty' ) || ! stream_isatty( STDOUT ) ) ) {
			\WP_CLI::error( __( 'The recovery kit contains credentials. Use an interactive terminal or pass --force to write it to a private destination.', 'backups-for-restic' ) );
		}
		if ( get_current_user_id() > 0 && ! RestRoutes::allowed() ) {
			\WP_CLI::error( __( 'The selected WordPress user cannot manage backups.', 'backups-for-restic' ) );
		}
		if ( ! $this->container->settings()->bool( 'setup.completed' ) ) {
			\WP_CLI::error( __( 'Complete the backup setup before exporting the recovery kit.', 'backups-for-restic' ) );
		}
		try {
			\WP_CLI::line( RecoveryKit::deliver( $this->container, 'cli' ) );
		} catch ( PluginException $error ) {
			\WP_CLI::error( $error->getMessage() );
		}
	}

	/**
	 * Starts a backup.
	 *
	 * ## OPTIONS
	 *
	 * [--wait]
	 * : Run the backup in this process until it ends.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function backup( array $args, array $assoc_args ): void {
		$this->start_job( JobType::Backup, $assoc_args );
	}

	/**
	 * Removes this site's snapshots that the retention policy no longer keeps.
	 *
	 * ## OPTIONS
	 *
	 * [--wait]
	 * : Run the job in this process until it ends.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function forget( array $args, array $assoc_args ): void {
		$this->start_job( JobType::Forget, $assoc_args );
	}

	/**
	 * Deletes the packs that no snapshot uses.
	 *
	 * ## OPTIONS
	 *
	 * [--wait]
	 * : Run the job in this process until it ends.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function prune( array $args, array $assoc_args ): void {
		$this->start_job( JobType::Prune, $assoc_args );
	}

	/**
	 * Checks the repository and reads a share of its packs.
	 *
	 * ## OPTIONS
	 *
	 * [--read-data-subset=<percent>]
	 * : Share of packs to download and verify, 0 to 100. Default: the setting (2).
	 *
	 * [--wait]
	 * : Run the job in this process until it ends.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		$data = [];
		if ( isset( $assoc_args['read-data-subset'] ) ) {
			$percent = filter_var(
				$assoc_args['read-data-subset'],
				FILTER_VALIDATE_INT,
				[
					'options' => [
						'min_range' => 0,
						'max_range' => 100,
					],
				]
			);
			if ( false === $percent ) {
				\WP_CLI::error( __( '--read-data-subset must be a number from 0 to 100.', 'backups-for-restic' ) );
			}
			$data['read_data_subset_percent'] = $percent;
		}
		$this->start_job( JobType::Check, $assoc_args, $data );
	}

	/**
	 * Restores snapshot files into private staging.
	 *
	 * ## OPTIONS
	 *
	 * <snapshot>
	 * : Full snapshot ID or unambiguous prefix of at least eight characters.
	 *
	 * [<path>...]
	 * : Absolute paths in the snapshot. Omit to stage the whole snapshot.
	 *
	 * [--archive]
	 * : Also prepare a ZIP download of the staged files.
	 *
	 * [--database-preview]
	 * : Rehearse importing the selected complete database dump into temporary tables.
	 *
	 * [--wait]
	 * : Run the restore in this process and print the staging directory.
	 *
	 * @param list<string>          $args       Snapshot ID and optional paths.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function restore( array $args, array $assoc_args ): void {
		$snapshot = $args[0] ?? '';
		try {
			if ( 64 !== strlen( $snapshot ) ) {
				$browser = $this->container->snapshot_browser();
				if ( null === $browser ) {
					\WP_CLI::error( Messages::job_error( 'configuration' )['message'] );
				}
				$snapshot = $browser->resolve( $snapshot );
			} else {
				SnapshotBrowser::full_id( $snapshot );
			}
		} catch ( PluginException $e ) {
			\WP_CLI::error( Messages::snapshot_error( SnapshotBrowser::failure( $e )[0] )['message'] );
		}
		try {
			$request = RestoreRequest::from_input( $snapshot, isset( $args[1] ) ? array_slice( $args, 1 ) : null, isset( $assoc_args['archive'] ), isset( $assoc_args['database-preview'] ) );
		} catch ( \BackupsForRestic\Exception\InvalidArgument $e ) {
			\WP_CLI::error( __( 'Choose up to 256 absolute paths inside the snapshot.', 'backups-for-restic' ) );
		}
		$this->start_job( JobType::Restore, $assoc_args, $request->to_data() );
	}

	/**
	 * Creates the requested job and runs or chains it.
	 *
	 * @param JobType               $type       Job type.
	 * @param array<string, string> $assoc_args Options.
	 * @param array<string, mixed>  $data       Job data.
	 */
	private function start_job( JobType $type, array $assoc_args, array $data = [] ): void {
		$this->check_start( $type );
		try {
			// The data is part of the new job document: a later save could meet the job's first tick.
			$job = $this->container->jobs()->create( $type, 'cli', time(), $data );
		} catch ( JobConflict $conflict ) {
			$code   = JobError::from_throwable( $conflict )->code;
			$active = $conflict->context()['job'] ?? null;
			\WP_CLI::error( self::refusal( $conflict, 'job_conflict' === $code && is_string( $active ) ? implode( ' ', Messages::job_conflict( $this->container->jobs()->get( $active ) ) ) : Messages::job_error( $code )['message'] ) );
		} catch ( StorageFailed ) {
			\WP_CLI::error( __( 'The job could not be started. Check free space and write permissions in the private working directory.', 'backups-for-restic' ) );
		}
		/* translators: %s: job ID. */
		\WP_CLI::line( sprintf( __( 'Job %s created.', 'backups-for-restic' ), $job->id ) );
		if ( isset( $assoc_args['wait'] ) ) {
			$this->run_until_idle( 300.0 );
			$this->report( $job->id );
			return;
		}
		Cron::chain( $this->container );
	}

	/**
	 * Ends the command with an error if a job of a type may not start now: before the setup is
	 * completed, without a repository, or for forget and prune in retention mode external.
	 *
	 * @param JobType $type Job type.
	 */
	private function check_start( JobType $type ): void {
		$refusal = $type->refusal( $this->container->settings() );
		if ( null !== $refusal ) {
			\WP_CLI::error( Messages::job_error( $refusal )['message'] );
		}
	}

	/**
	 * Advances the active job.
	 *
	 * ## OPTIONS
	 *
	 * [--until-idle]
	 * : Keep going until no job is left.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function tick( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['until-idle'] ) ) {
			$this->run_until_idle( $this->container->tick_budget() );
			return;
		}
		self::$ticking = true;
		try {
			$report = Cron::tick( $this->container, null, false, self::waiting( ... ) );
		} finally {
			self::$ticking = false;
		}
		\WP_CLI::line( $report->status . ( null === $report->job ? '' : ' ' . $report->job->id . ' ' . $report->job->state->value . ' ' . $report->job->step ) );
		if ( null !== $report->job && $this->container->database_changes()->awaits_admission( $report->job ) ) {
			$this->exchange_elsewhere( $report->job );
		}
	}

	/**
	 * Says that this run, which WordPress started in the maintenance of a database exchange,
	 * waits for another tick that holds the runner (Cron::run()).
	 */
	private static function waiting(): void {
		\WP_CLI::line( __( 'Another tick holds the runner. This run, which WordPress started in the maintenance for the database exchange, waits for it while the maintenance lasts, and then runs the exchange.', 'backups-for-restic' ) );
	}

	/**
	 * Says what runs the database exchange of the active job, for which the site is in
	 * maintenance: a process that WordPress starts in it, which loads only this plugin
	 * (FileMaintenanceGate::own_command()). This process loaded the site's plugins before
	 * maintenance and ends, so that neither its open session holds up the exchange nor its own
	 * end, whose hooks can save options, comes after it. The plugin starts no process itself; the
	 * operator runs the command again, and where the site requests itself, the entry into
	 * maintenance has sent the request that the site sends to itself (DatabaseChanges::swap()):
	 * this process sends no second one.
	 *
	 * @param Job $job The job, as its tick left it.
	 */
	private function exchange_elsewhere( Job $job ): void {
		if ( is_string( $job->data['database_chain'] ?? null ) ) {
			\WP_CLI::line(
				sprintf(
					/* translators: %d: seconds after which the site leaves maintenance without the exchange. */
					__( 'The site is in maintenance for the database exchange. It runs only in a process that WordPress starts in maintenance and that loads only Backups for restic, which this one is not, since it loaded the other plugins before: the request that the site has sent to itself, or "wp backups-for-restic tick" run now. Without either the site leaves maintenance %d seconds after it entered it, and the job ends before it changes a table.', 'backups-for-restic' ),
					DatabaseChanges::WINDOW
				)
			);
			return;
		}
		\WP_CLI::line(
			sprintf(
				/* translators: %d: seconds after which the site leaves maintenance without the exchange. */
				__( 'The site is in maintenance for the database exchange. Run "wp backups-for-restic tick" now: the exchange runs only in a process that WordPress starts in maintenance and that loads only Backups for restic, which this one is not, since it loaded the other plugins before. Without such a process the site leaves maintenance %d seconds after it entered it, and the job ends before it changes a table.', 'backups-for-restic' ),
				DatabaseChanges::WINDOW
			)
		);
	}

	/**
	 * Shows the last backup, the active job and the version of the database server, with a
	 * warning below the oldest releases that a database rehearsal and a table exchange run on,
	 * and the stored jobs that cannot be read, which keep every new job, scheduled backups
	 * included, from starting: the newest five with their texts, as the page shows them, and how
	 * many more there are.
	 */
	public function status(): void {
		$jobs     = $this->container->jobs();
		$last     = $this->container->state()->get( 'last_backup' );
		$overview = $jobs->overview();
		$active   = $overview['active'];
		\WP_CLI::line( sprintf( '%s: %s', __( 'Last backup', 'backups-for-restic' ), is_int( $last['finished'] ?? null ) ? gmdate( 'Y-m-d H:i:s', $last['finished'] ) . ' UTC' : '-' ) );
		\WP_CLI::line( sprintf( '%s: %s', __( 'Active job', 'backups-for-restic' ), null === $active ? '-' : $active->id . ' (' . Messages::job_step( $active ) . ')' ) );
		// As the Environment tab says it: below the oldest releases that a database rehearsal
		// and a table exchange run on, before a restore is asked for.
		$server = $this->container->database_server();
		\WP_CLI::line( sprintf( '%s: %s', __( 'Database server', 'backups-for-restic' ), '' === $server->server ? '-' : $server->server ) );
		if ( $server->below() ) {
			$texts = Messages::check( Doctor::database_server( $server ) );
			\WP_CLI::warning( $texts['label'] . '. ' . $texts['description'] );
		}
		$unreadable = $overview['unreadable'];
		foreach ( array_slice( $unreadable, 0, self::UNREADABLE_SHOWN ) as $id ) {
			$texts = Messages::stored_job( $jobs->unreadable_code( $id ), $id );
			\WP_CLI::line( sprintf( '%s: %s', __( 'Stored job that cannot be read', 'backups-for-restic' ), $id ) );
			\WP_CLI::warning( $texts['message'] . ' ' . $texts['hint'] );
		}
		$more = count( $unreadable ) - self::UNREADABLE_SHOWN;
		if ( $more > 0 ) {
			/* translators: %d: number of further stored jobs that cannot be read. */
			\WP_CLI::warning( sprintf( _n( '%d more stored job cannot be read either.', '%d more stored jobs cannot be read either.', $more, 'backups-for-restic' ), $more ) );
		}
	}

	/**
	 * Lists the snapshots in the repository. The host name is whatever the client that wrote
	 * the snapshot chose; it is printed with control characters quoted, as ls prints names.
	 */
	public function snapshots(): void {
		try {
			$repository = $this->container->access()->open_cached();
			if ( null === $repository ) {
				\WP_CLI::error( Messages::job_error( 'configuration' )['message'] );
			}
			foreach ( $repository->snapshots() as $id => $snapshot ) {
				\WP_CLI::line( sprintf( '%s  %s  %s', substr( $id, 0, 8 ), $snapshot->time, SnapshotBrowser::printable( $snapshot->hostname ) ) );
			}
		} catch ( PluginException $e ) {
			\WP_CLI::error( Messages::job_error( JobError::from_throwable( $e )->code )['message'] );
		}
	}

	/**
	 * Lists a directory of a snapshot.
	 *
	 * ## OPTIONS
	 *
	 * <snapshot>
	 * : Snapshot ID, or its first 8 or more characters as "snapshots" prints them.
	 *
	 * [<path>]
	 * : Directory inside the snapshot. Default: /.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic ls 1a2b3c4d
	 *     wp backups-for-restic ls 1a2b3c4d /var/www/html/wp-content/uploads
	 *
	 * @param list<string> $args Snapshot and path.
	 */
	public function ls( array $args ): void {
		try {
			$browser = $this->container->snapshot_browser();
			if ( null === $browser ) {
				\WP_CLI::error( Messages::job_error( 'configuration' )['message'] );
			}
			// A terminal takes the whole directory; each line is printed without control characters.
			$page = $browser->directory( $browser->resolve( $args[0] ?? '' ), $args[1] ?? '/', 0, null );
			foreach ( $page['entries'] as $entry ) {
				\WP_CLI::line( SnapshotBrowser::line( $entry ) );
			}
		} catch ( PluginException $e ) {
			\WP_CLI::error( Messages::snapshot_error( SnapshotBrowser::failure( $e )[0], SnapshotBrowser::listing( $e ) )['message'] );
		}
	}

	/**
	 * Previews file changes for an unexpired staged restore, one JSON object per entry.
	 *
	 * Of two new entries of one folder that a file system may take for one, it refuses the later
	 * with `equatable_destinations` and names the earlier, as the review does. It holds up to
	 * 16,384 new names at a time, of a folder and the folders above it, and refuses a further one
	 * with `uncompared_destination`. It ends with an error where it refuses an entry.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : ID of a successful restore job.
	 *
	 * [--include-wp-config]
	 * : Include wp-config.php in the preview.
	 *
	 * @subcommand apply-plan
	 * @param list<string>          $args       Restore job ID.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function apply_plan( array $args, array $assoc_args ): void {
		$id      = $args[0] ?? '';
		$staging = $this->container->staging();
		$hours   = $this->container->settings()->int( 'restore.staging_expiry_hours' );
		$files   = $staging->files_directory( $id, $hours );
		if ( null === $files ) {
			\WP_CLI::error( __( 'This restore has no available staging directory.', 'backups-for-restic' ) );
		}
		$refused = false;
		try {
			$plan   = $this->container->apply_plan( isset( $assoc_args['include-wp-config'] ), $id );
			$report = $staging->open_download( $id, $hours, 'report', '' );
			if ( null === $report ) {
				\WP_CLI::error( __( 'The staging report is unavailable.', 'backups-for-restic' ) );
			}
			try {
				foreach ( ApplyManifest::report( $report ) as $entry ) {
					if ( ! in_array( $entry['type'], [ 'dir', 'file' ], true ) ) {
						$destination = $plan->destination( $entry['path'] );
						\WP_CLI::line(
							(string) wp_json_encode(
								[
									'path'        => GoQuote::quote( $entry['path'] ),
									'action'      => 'skip',
									'destination' => null === $destination ? null : GoQuote::quote( $destination ),
									'reason'      => 'unstaged_special_entry',
								],
								JSON_UNESCAPED_SLASHES
							)
						);
					}
				}
			} finally {
				fclose( $report ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the verified native stream returned by Staging.
			}
			foreach ( $plan->actions( $files, true ) as $entry ) {
				$refused = $refused || 'refuse' === $entry['action'];
				// A refusal that names the spelling that the file system takes the name for shows
				// every character outside ASCII escaped, so that two spellings that look alike differ.
				$also                 = isset( $entry['spelling'] ) ? GoQuote::OUTSIDE_ASCII : '';
				$entry['path']        = GoQuote::quote( $entry['path'], $also );
				$entry['destination'] = null === $entry['destination'] ? null : GoQuote::quote( $entry['destination'], $also );
				if ( isset( $entry['spelling'] ) ) {
					$entry['spelling'] = GoQuote::quote( $entry['spelling'], $also );
				}
				\WP_CLI::line( (string) wp_json_encode( $entry, JSON_UNESCAPED_SLASHES ) );
			}
		} catch ( PluginException $error ) {
			\WP_CLI::error( self::file_refusal( $error ) );
		}
		if ( $refused ) {
			\WP_CLI::error( __( 'The preview contains refused entries.', 'backups-for-restic' ) );
		}
	}

	/**
	 * Reviews and reverses the file changes of an apply job. Each entry is reverted only if it
	 * still is as the apply left it; an entry that changed since is kept and listed with its
	 * reason, and stays undoable until the apply's recovery window ends. The command prints the
	 * review with its totals and its digest. On a terminal, with its output not redirected, it
	 * asks before it undoes anything; any answer but y ends the command without an error, and
	 * nothing is undone. A script confirms a review that an earlier run printed, with that
	 * review's digest.
	 *
	 * ## OPTIONS
	 *
	 * <apply-job>
	 * : ID of the original apply job.
	 *
	 * [--digest[=<digest>]]
	 * : The digest that an earlier run printed for the review that you confirm. The undo then
	 * starts without a prompt, and only while the review made again has that digest: while
	 * every entry is decided as before.
	 * Without it, the command asks where its input and its output are both a terminal, and
	 * refuses elsewhere.
	 *
	 * [--yes]
	 * : Not accepted: a review is confirmed on a terminal or with its digest. A script that
	 * passes it stops with an error and undoes nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic undo 20261120T000000Z-0a0b0c
	 *     wp backups-for-restic undo 20261120T000000Z-0a0b0c --digest=<digest>
	 *
	 * @param list<string>              $args Apply job.
	 * @param array<string,string|bool> $assoc_args Confirmation options; a flag without a value is true.
	 */
	public function undo( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['yes'] ) ) {
			\WP_CLI::error( __( 'undo no longer takes --yes, and nothing was undone. Run it on a terminal to see its review and confirm it there, or pass --digest with the digest that a review of this apply printed.', 'backups-for-restic' ) );
		}
		// A script binds to a review that it was shown: an empty or missing digest is no confirmation.
		$given = $assoc_args['digest'] ?? null;
		if ( null !== $given && ( ! is_string( $given ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $given ) ) ) {
			\WP_CLI::error( __( '--digest needs the digest that an earlier run of this command printed: 64 characters, the digits 0 to 9 and the letters a to f. Nothing was undone.', 'backups-for-restic' ) );
		}
		$id    = $args[0] ?? '';
		$apply = $this->container->jobs()->get( $id );
		if ( null === $apply ) {
			// As logs and cancel answer it. Before, an ID that no job has, such as a mistyped one,
			// was answered as an apply whose undo is over.
			$this->missing_job( $id );
		}
		if ( JobType::Apply !== $apply->type ) {
			\WP_CLI::error( __( 'This job is not an apply of staged files, so there is nothing to undo. The Restores tab lists the applies that can still be undone.', 'backups-for-restic' ) );
		}
		if ( ! $apply->state->is_terminal() ) {
			\WP_CLI::error( __( 'This apply has not ended yet. Once it has ended, it can be undone for 24 hours.', 'backups-for-restic' ) );
		}
		$service = $this->container->file_changes();
		try {
			$preview = $service->request_preview( $id, true, false );
			$plan    = null;
			if ( $preview instanceof Job ) {
				$plan = $preview->id;
				$this->run_until_idle( $this->container->tick_budget() );
				$preview = $service->request_preview( $id, true, false, $plan );
			}
			if ( ! $preview instanceof Job && true === ( $preview['undone'] ?? null ) && is_array( $preview['totals'] ?? null ) ) {
				self::undo_totals( $preview['totals'] );
				\WP_CLI::success( __( 'Nothing is left to revert: every entry is as it was before the apply, or was removed since. The apply is now recorded as undone.', 'backups-for-restic' ) );
				return;
			}
			do {
				if ( $preview instanceof Job ) {
					\WP_CLI::error( __( 'The undo preview is still being prepared.', 'backups-for-restic' ) );
				}
				foreach ( $preview['entries'] as $entry ) {
					\WP_CLI::line( (string) wp_json_encode( $entry, JSON_UNESCAPED_SLASHES ) );
				}
				$next = $preview['next_offset'] ?? null;
				if ( null !== $next ) {
					$preview = $service->request_preview( $id, true, false, $plan, $next );
				}
			} while ( null !== $next );
			$totals = $preview['totals'] ?? null;
			if ( is_array( $totals ) ) {
				self::undo_totals( $totals );
				if ( 0 === $totals['restore'] + $totals['remove'] ) {
					$texts = Messages::job_error( 'undo_nothing_to_revert' );
					\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
				}
			}
			if ( ! $preview['applicable'] ) {
				\WP_CLI::error( __( 'The current live files cannot be safely reverted.', 'backups-for-restic' ) );
			}
			/* translators: %s: SHA-256 digest of the review. */
			\WP_CLI::line( sprintf( __( 'Digest of this review: %s', 'backups-for-restic' ), $preview['digest'] ) );
			if ( null !== $given ) {
				// The service checks the digest against the live files again when the undo starts.
				if ( ! hash_equals( $preview['digest'], $given ) ) {
					\WP_CLI::error( __( 'The live files are not as the review with this digest found them, so nothing was undone. The review above is the current one: confirm it on a terminal, or pass its digest.', 'backups-for-restic' ) );
				}
			} elseif ( ! self::terminal() ) {
				// Piped input is bound to no review that it was shown, and an answer typed while the
				// output goes into a file is given to a review and a prompt that nobody saw.
				\WP_CLI::error( __( 'There is no terminal to confirm the undo, so nothing was undone: the command asks only where its input and its output are both a terminal, so that you see the review that you confirm. Run the command on a terminal without redirecting its output, or run it again with --digest and the digest that this review printed.', 'backups-for-restic' ) );
			} else {
				\WP_CLI::confirm( __( 'Undo these changes on this WordPress installation?', 'backups-for-restic' ) );
			}
			$job = $service->start_undo( $id, $preview['digest'], '', $plan );
			$this->run_until_idle( $this->container->tick_budget() );
			$this->report( $job->id );
		} catch ( PluginException $error ) {
			\WP_CLI::error( self::file_refusal( $error ) );
		}
	}

	/**
	 * Prints the totals of an undo review by action.
	 *
	 * @param array{restore:int,remove:int,keep:int} $totals Totals.
	 */
	private static function undo_totals( array $totals ): void {
		/* translators: 1: files to restore, 2: files and folders to remove, 3: entries to keep. */
		\WP_CLI::line( sprintf( __( 'To restore: %1$d. To remove: %2$d. To keep: %3$d.', 'backups-for-restic' ), $totals['restore'], $totals['remove'], $totals['keep'] ) );
	}

	/**
	 * Reviews and forgets a database restore binding whose private tables are on another
	 * database server or in another database, as the Restores tab does: the command prints what
	 * the discard forgets, what stays and the digest of that review, and the site address has to
	 * be typed on a terminal, with the output not redirected, to confirm it. A script confirms a
	 * review that an earlier run printed, with the site address and that review's digest.
	 * Nothing is dropped: the command lists the tables that a database administrator removes by
	 * hand where they are.
	 *
	 * ## OPTIONS
	 *
	 * <apply-job>
	 * : ID of the database apply job that holds the binding.
	 *
	 * [--site-url[=<url>]]
	 * : The site address, which confirms the discard without a prompt, together with --digest.
	 * Without it, the command asks for the address where its input and its output are both a
	 * terminal, and refuses elsewhere.
	 *
	 * [--digest[=<digest>]]
	 * : The digest that an earlier run printed for the review that you confirm; required with
	 * --site-url. The binding must still be as that review showed it.
	 *
	 * [--yes]
	 * : Not accepted: the discard is confirmed with the typed site address. A script that passes
	 * it stops with an error and discards nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic database-discard 20261120T000000Z-0a0b0c
	 *     wp backups-for-restic database-discard 20261120T000000Z-0a0b0c --site-url=https://example.com --digest=<digest>
	 *
	 * @subcommand database-discard
	 * @param list<string>              $args Apply job.
	 * @param array<string,string|bool> $assoc_args Confirmation options; a flag without a value is true.
	 */
	public function database_discard( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['yes'] ) ) {
			\WP_CLI::error( __( 'database-discard no longer takes --yes, and nothing was discarded. Run it without --yes to see its review, then confirm by typing the site address, or pass --site-url with the site address and --digest with the digest that the review printed.', 'backups-for-restic' ) );
		}
		// A script binds to a review that it was shown: an empty or missing digest is no confirmation.
		$given = $assoc_args['digest'] ?? null;
		if ( null !== $given && ( ! is_string( $given ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $given ) ) ) {
			\WP_CLI::error( __( '--digest needs the digest that an earlier run of this command printed: 64 characters, the digits 0 to 9 and the letters a to f. Nothing was discarded.', 'backups-for-restic' ) );
		}
		$scripted = array_key_exists( 'site-url', $assoc_args );
		if ( $scripted && null === $given ) {
			\WP_CLI::error( __( '--site-url needs --digest with the digest that an earlier run of this command printed for the review that you confirm. Nothing was discarded.', 'backups-for-restic' ) );
		}
		$user = get_current_user_id();
		if ( $user > 0 && ! RestRoutes::database_writes_allowed() ) {
			\WP_CLI::error( __( 'The selected WordPress user may not change the database of this site.', 'backups-for-restic' ) );
		}
		$id      = $args[0] ?? '';
		$service = $this->container->database_changes();
		try {
			$review = $service->discard_review( $id, $user );
		} catch ( PluginException $refused ) {
			self::discard_refused( $refused );
		}
		self::discard_review( $review );
		$digest = $given ?? $review['digest'];
		if ( ! hash_equals( $review['digest'], $digest ) ) {
			$texts = Messages::job_error( 'database_discard_changed' );
			\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
		}
		if ( ! $scripted && ! self::terminal() ) {
			\WP_CLI::error( __( 'There is no terminal to ask for the site address, so nothing was discarded: the command asks only where its input and its output are both a terminal, so that you see the review that you confirm. Run the command on a terminal without redirecting its output, or pass --site-url with the site address and --digest with the digest that this review printed.', 'backups-for-restic' ) );
		}
		/* translators: %s: the site address. */
		$typed = $scripted ? $assoc_args['site-url'] : self::typed( sprintf( __( 'Type the site address, %s, to discard this binding, or press Enter to keep it:', 'backups-for-restic' ), home_url() ) );
		if ( home_url() !== $typed ) {
			/* translators: %s: the site address. */
			\WP_CLI::error( sprintf( __( 'The typed address is not the site address, %s. Nothing was discarded.', 'backups-for-restic' ), home_url() ) );
		}
		$lock = $this->container->runner_lock();
		if ( ! $lock->acquire() ) {
			$texts = Messages::job_error( 'database_discard_busy' );
			\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
		}
		try {
			$discarded = $service->discard( $id, $user, 'wp-cli', $digest );
		} catch ( PluginException $refused ) {
			self::discard_refused( $refused );
		} finally {
			$lock->release();
		}
		if ( PHP_INT_MAX === $discarded['until'] ) {
			/* translators: 1: number of private table names, 2: database name, 3: MySQL server UUID. */
			\WP_CLI::success( sprintf( __( 'The binding was discarded and nothing was dropped. Remove those of the %1$d tables listed above that exist in the database %2$s on the server %3$s by hand, where you can verify them. Until you mark them as taken care of, "wp backups-for-restic database-discarded" lists them.', 'backups-for-restic' ), count( $discarded['tables'] ), SnapshotBrowser::printable( $discarded['database'] ), SnapshotBrowser::printable( $discarded['server'] ) ) );
			return;
		}
		/* translators: 1: number of private table names, 2: database name, 3: MySQL server UUID, 4: date and time until which the tables are listed. */
		\WP_CLI::success( sprintf( __( 'The binding was discarded and nothing was dropped. Remove those of the %1$d tables listed above that exist in the database %2$s on the server %3$s by hand, where you can verify them. Until %4$s, or until you mark them as taken care of, "wp backups-for-restic database-discarded" lists them.', 'backups-for-restic' ), count( $discarded['tables'] ), SnapshotBrowser::printable( $discarded['database'] ), SnapshotBrowser::printable( $discarded['server'] ), gmdate( 'Y-m-d H:i:s', $discarded['until'] ) . ' UTC' ) );
	}

	/**
	 * Lists the private tables of discarded database restore bindings, which a database
	 * administrator removes by hand where they are, or marks those of one binding as taken care
	 * of. The tables of a binding are listed for 90 days after its discard, or until they are
	 * marked so; the job history keeps its job and log until then.
	 *
	 * ## OPTIONS
	 *
	 * [<apply-job>]
	 * : ID of the database apply job whose binding was discarded. Without it, every binding that
	 * lists tables is printed.
	 *
	 * [--done]
	 * : Mark the tables of this binding as taken care of. They are no longer listed, and the job
	 * history prunes the job as any other, with its record of the discard and its log.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic database-discarded
	 *     wp backups-for-restic database-discarded 20261120T000000Z-0a0b0c --done
	 *
	 * @subcommand database-discarded
	 * @param list<string>              $args Apply job.
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function database_discarded( array $args, array $assoc_args ): void {
		$service = $this->container->database_changes();
		$id      = $args[0] ?? null;
		if ( isset( $assoc_args['done'] ) ) {
			if ( null === $id ) {
				\WP_CLI::error( __( '--done needs the ID of the database apply job whose tables are taken care of. Nothing was changed.', 'backups-for-restic' ) );
			}
			$user = get_current_user_id();
			if ( $user > 0 && ! RestRoutes::database_writes_allowed() ) {
				\WP_CLI::error( __( 'The selected WordPress user may not change the database of this site.', 'backups-for-restic' ) );
			}
			$lock = $this->container->runner_lock();
			if ( ! $lock->acquire() ) {
				$texts = Messages::job_error( 'database_discarded_busy' );
				\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
			}
			try {
				$entry = $service->discarded_done( $id, $user, 'wp-cli' );
			} catch ( PluginException $refused ) {
				self::discard_refused( $refused );
			} finally {
				$lock->release();
			}
			/* translators: 1: number of private table names, 2: ID of the database apply job. */
			\WP_CLI::success( sprintf( __( 'The %1$d private tables of the discarded binding of %2$s are no longer listed.', 'backups-for-restic' ), count( $entry['tables'] ), $entry['job'] ) );
			return;
		}
		try {
			$listed = $service->discarded_bindings();
		} catch ( PluginException $refused ) {
			self::discard_refused( $refused );
		}
		if ( null !== $id ) {
			$listed = array_values( array_filter( $listed, static fn ( array $entry ): bool => $id === $entry['job'] ) );
			if ( [] === $listed ) {
				$texts = Messages::job_error( 'database_discarded_missing' );
				\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
			}
		}
		if ( [] === $listed ) {
			\WP_CLI::line( __( 'No discarded binding lists private tables to remove by hand.', 'backups-for-restic' ) );
			return;
		}
		foreach ( $listed as $entry ) {
			$at = self::utc( $entry['at'] );
			if ( null === $at ) {
				/* translators: %s: ID of the database apply job. */
				\WP_CLI::line( sprintf( __( 'Database restore %s, discarded; its record states a time of the discard past every date', 'backups-for-restic' ), $entry['job'] ) );
			} else {
				/* translators: 1: ID of the database apply job, 2: date and time of the discard. */
				\WP_CLI::line( sprintf( __( 'Database restore %1$s, discarded on %2$s', 'backups-for-restic' ), $entry['job'], $at ) );
			}
			$until = self::utc( $entry['until'] );
			if ( null === $until ) {
				/* translators: 1: database name, 2: MySQL server UUID. */
				\WP_CLI::line( sprintf( __( 'Private tables to remove by hand where they exist, in the database %1$s on the server %2$s (listed until they are marked as taken care of):', 'backups-for-restic' ), SnapshotBrowser::printable( $entry['database'] ), '' === $entry['server'] ? '–' : SnapshotBrowser::printable( $entry['server'] ) ) );
			} else {
				/* translators: 1: database name, 2: MySQL server UUID, 3: date and time until which the tables are listed. */
				\WP_CLI::line( sprintf( __( 'Private tables to remove by hand where they exist, in the database %1$s on the server %2$s (listed until %3$s):', 'backups-for-restic' ), SnapshotBrowser::printable( $entry['database'] ), '' === $entry['server'] ? '–' : SnapshotBrowser::printable( $entry['server'] ), $until ) );
			}
			foreach ( $entry['tables'] as $table ) {
				\WP_CLI::line( '  ' . SnapshotBrowser::printable( $table ) );
			}
		}
	}

	/**
	 * Lists the private tables that the cleanups of database restores left on the server because
	 * they could not prove them to be their copies, or because they were rebuilt after the
	 * exchange, or marks those of one restore as taken care of. The plugin drops none of them,
	 * and it cannot be deleted while one of them is in the database. They are listed until the
	 * heartbeat sees them gone from the database that held them, or until they are marked so; the
	 * job history keeps the job and its log until then.
	 *
	 * ## OPTIONS
	 *
	 * [<apply-job>]
	 * : ID of the database apply job whose cleanup left the tables. Without it, every job that
	 * lists tables is printed.
	 *
	 * [--done]
	 * : Mark the tables of this job as taken care of, for example after you dropped them on a
	 * database server that the site no longer uses, or for tables that you keep. They are no
	 * longer listed: afterwards the plugin can be deleted while they are in the database, and the
	 * job history deletes the job as any other, with its log, the only record of their names.
	 * Needs --digest.
	 *
	 * [--digest=<digest>]
	 * : With --done: the digest that the listing of this job printed. The mark covers the tables
	 * that the listing with this digest showed, and is refused where the job names others now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic database-left
	 *     wp backups-for-restic database-left 20261120T000000Z-0a0b0c --done --digest=<digest>
	 *
	 * @subcommand database-left
	 * @param list<string>              $args Apply job.
	 * @param array<string,string|bool> $assoc_args Options.
	 */
	public function database_left( array $args, array $assoc_args ): void {
		$service = $this->container->database_changes();
		$id      = $args[0] ?? null;
		if ( isset( $assoc_args['done'] ) ) {
			if ( null === $id ) {
				\WP_CLI::error( __( '--done needs the ID of the database apply job whose tables are taken care of. Nothing was changed.', 'backups-for-restic' ) );
			}
			// The mark covers what a listing showed: without its digest, there is nothing it covers.
			$given = $assoc_args['digest'] ?? null;
			if ( ! is_string( $given ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $given ) ) {
				\WP_CLI::error( __( '--done needs --digest with the digest that the listing of this job printed: 64 characters, the digits 0 to 9 and the letters a to f. Nothing was changed.', 'backups-for-restic' ) );
			}
			$user = get_current_user_id();
			if ( $user > 0 && ! RestRoutes::database_writes_allowed() ) {
				\WP_CLI::error( __( 'The selected WordPress user may not change the database of this site.', 'backups-for-restic' ) );
			}
			$lock = $this->container->runner_lock();
			if ( ! $lock->acquire() ) {
				$texts = Messages::job_error( 'database_discarded_busy' );
				\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
			}
			try {
				$entry = $service->left_done( $id, $user, 'wp-cli', $given );
			} catch ( PluginException $refused ) {
				self::discard_refused( $refused );
			} finally {
				$lock->release();
			}
			/* translators: 1: number of private table names, 2: ID of the database apply job. */
			\WP_CLI::success( sprintf( __( 'The %1$d private tables that the cleanup of %2$s left are no longer listed.', 'backups-for-restic' ), count( $entry['tables'] ), $entry['job'] ) );
			return;
		}
		try {
			$listed = $service->left_listed();
		} catch ( PluginException $refused ) {
			self::discard_refused( $refused );
		}
		if ( null !== $id ) {
			$listed = array_values( array_filter( $listed, static fn ( array $entry ): bool => $id === $entry['job'] ) );
			if ( [] === $listed ) {
				$texts = Messages::job_error( 'database_left_missing' );
				\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
			}
		}
		if ( [] === $listed ) {
			\WP_CLI::line( __( 'No cleanup left private tables to check by hand.', 'backups-for-restic' ) );
			return;
		}
		foreach ( $listed as $entry ) {
			/* translators: %s: ID of the database apply job. */
			\WP_CLI::line( sprintf( __( 'Database restore %s', 'backups-for-restic' ), $entry['job'] ) );
			\WP_CLI::line(
				sprintf(
					/* translators: 1: database name, 2: MySQL server UUID. */
					__( 'Private tables that its cleanup kept, in the database %1$s on the server %2$s. Drop by hand only those that you have verified to be this restore\'s copies; they are listed until the heartbeat sees them gone from that database, or until they are marked as taken care of, which is needed also after they were dropped where the site\'s database account may not see them:', 'backups-for-restic' ),
					'' === $entry['database'] ? '–' : SnapshotBrowser::printable( $entry['database'] ),
					'' === $entry['server'] ? '–' : SnapshotBrowser::printable( $entry['server'] )
				)
			);
			foreach ( $entry['tables'] as $table ) {
				\WP_CLI::line( '  ' . SnapshotBrowser::printable( $table ) );
			}
			/* translators: %s: SHA-256 digest of the listing of one job. */
			\WP_CLI::line( sprintf( __( 'Digest of this listing: %s', 'backups-for-restic' ), $entry['digest'] ) );
			\WP_CLI::line(
				sprintf(
					/* translators: 1: ID of the database apply job, 2: SHA-256 digest of the listing. */
					__( 'Once they are taken care of, "wp backups-for-restic database-left %1$s --done --digest=%2$s" marks them so. Afterwards the plugin can be deleted while they are in the database, and the job history deletes this job with its log, the only record of their names.', 'backups-for-restic' ),
					$entry['job'],
					$entry['digest']
				)
			);
		}
	}

	/**
	 * A time that a job document states, as WP-CLI prints it, in UTC, or null where it lies past
	 * every date that the Restores tab can show (a JavaScript Date holds 8,640,000,000,000 seconds
	 * on either side of 1970), as PHP_INT_MAX, no end, does: only a record changed outside the
	 * plugin states such a time, and gmdate() would print it with a year of up to twelve digits.
	 *
	 * @param int $time Unix time.
	 * @return string|null The time, or null.
	 */
	private static function utc( int $time ): ?string {
		return abs( $time ) > 8640000000000 ? null : gmdate( 'Y-m-d H:i:s', $time ) . ' UTC';
	}

	/**
	 * Prints the review of a discard: what it forgets, what stays and its digest. The names come
	 * from another database or server and are printed with what does not print quoted.
	 *
	 * @param array{job:string,restore:string,database:string,server:string,connected:array{database:string,server:string},tables:list<string>,generation:string|null,retained_until:int|null,undo_until:int|null,kept:list<string>,digest:string} $review Review.
	 */
	private static function discard_review( array $review ): void {
		/* translators: 1: ID of the database apply job, 2: ID of its restore job. */
		\WP_CLI::line( sprintf( __( 'Database restore %1$s (from restore %2$s)', 'backups-for-restic' ), $review['job'], '' === $review['restore'] ? '–' : $review['restore'] ) );
		/* translators: 1: database name, 2: MySQL server UUID. */
		\WP_CLI::line( sprintf( __( 'Its private tables are in the database %1$s on the server %2$s.', 'backups-for-restic' ), SnapshotBrowser::printable( $review['database'] ), '' === $review['server'] ? '–' : SnapshotBrowser::printable( $review['server'] ) ) );
		/* translators: 1: database name, 2: MySQL server UUID. */
		\WP_CLI::line( sprintf( __( 'This site uses the database %1$s on the server %2$s.', 'backups-for-restic' ), SnapshotBrowser::printable( $review['connected']['database'] ), '' === $review['connected']['server'] ? __( 'that reports no server UUID', 'backups-for-restic' ) : SnapshotBrowser::printable( $review['connected']['server'] ) ) );
		if ( PHP_INT_MAX === $review['undo_until'] ) {
			// An end that does not fit into an integer (JobStore::later()): gmdate() would print the year 292277026596.
			\WP_CLI::line( __( 'Discarding ends the undo of this database restore for good. Its undo window has no end: it could still bring the earlier tables back once the site uses the database that holds them again.', 'backups-for-restic' ) );
		} elseif ( null !== $review['undo_until'] ) {
			/* translators: %s: date and time when the undo window of the database restore ends. */
			\WP_CLI::line( sprintf( __( 'Discarding ends the undo of this database restore for good. Until %s, it could still bring the earlier tables back once the site uses the database that holds them again.', 'backups-for-restic' ), gmdate( 'Y-m-d H:i:s', $review['undo_until'] ) . ' UTC' ) );
		} elseif ( 'undone' === $review['generation'] && PHP_INT_MAX === $review['retained_until'] ) {
			\WP_CLI::line( __( 'This database restore was undone. Among these tables are those that the undo replaced, which the plugin would have kept with no end.', 'backups-for-restic' ) );
		} elseif ( 'undone' === $review['generation'] && null !== $review['retained_until'] ) {
			/* translators: %s: date and time until which the tables that the undo replaced are kept. */
			\WP_CLI::line( sprintf( __( 'This database restore was undone. Among these tables are those that the undo replaced, which the plugin would have kept until %s.', 'backups-for-restic' ), gmdate( 'Y-m-d H:i:s', $review['retained_until'] ) . ' UTC' ) );
		} elseif ( 'applied' === $review['generation'] && null !== $review['retained_until'] && $review['retained_until'] <= time() ) {
			/* translators: %s: date and time when the undo window of the database restore ended. */
			\WP_CLI::line( sprintf( __( 'The undo window of this database restore ended on %s.', 'backups-for-restic' ), gmdate( 'Y-m-d H:i:s', $review['retained_until'] ) . ' UTC' ) );
		} elseif ( 'applied' === $review['generation'] ) {
			\WP_CLI::line( __( 'The undo of this database restore is no longer available.', 'backups-for-restic' ) );
		} elseif ( null === $review['generation'] ) {
			\WP_CLI::line( __( 'This database restore recorded no completed exchange.', 'backups-for-restic' ) );
		}
		\WP_CLI::line( __( 'Private tables to remove by hand where they exist, on the server that holds them; the plugin drops none of them:', 'backups-for-restic' ) );
		foreach ( $review['tables'] as $table ) {
			\WP_CLI::line( '  ' . SnapshotBrowser::printable( $table ) );
		}
		\WP_CLI::line( __( 'What stays:', 'backups-for-restic' ) );
		foreach ( $review['kept'] as $kept ) {
			\WP_CLI::line( '  ' . Messages::discard_kept( $kept ) );
		}
		/* translators: %s: SHA-256 digest of the review. */
		\WP_CLI::line( sprintf( __( 'Digest of this review: %s', 'backups-for-restic' ), $review['digest'] ) );
	}

	/**
	 * Ends the command with the text of a refused or failed review or discard, and for a
	 * database failure with what the database raised. A failure that the service does not name
	 * is unexpected: nothing recorded it, so its own message follows.
	 *
	 * @param PluginException $refused Refusal or failure.
	 * @return never
	 */
	private static function discard_refused( PluginException $refused ): never {
		$code = JobError::from_throwable( $refused )->code;
		if ( in_array( $code, [ 'job_inaccessible', 'job_unreadable' ], true ) && is_string( $refused->context()['job'] ?? null ) ) {
			// A stored job that cannot be read is named, with what to do about it.
			\WP_CLI::error( self::refusal( $refused ) );
		}
		$known = in_array( $code, [ ...DatabaseChanges::DISCARD_REFUSALS, ...DatabaseChanges::DISCARD_FAILURES ], true );
		$texts = Messages::job_error( $known ? $code : 'database_discard_unexpected' );
		$cause = $known ? $refused->getPrevious() : $refused;
		$extra = '';
		$error = $cause instanceof PluginException ? $cause->context()['code'] ?? null : null;
		if ( $cause instanceof PluginException && null === $error ) {
			/* translators: %s: technical message of what failed. */
			$extra = ' ' . sprintf( __( 'Details: %s', 'backups-for-restic' ), $cause->getMessage() );
		} elseif ( $cause instanceof PluginException ) {
			/* translators: 1: technical message of what failed, 2: error code of the database server or of the plugin. */
			$extra = ' ' . sprintf( __( 'Details: %1$s (code %2$s)', 'backups-for-restic' ), $cause->getMessage(), (string) $error );
		}
		\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] . $extra );
	}

	/**
	 * Whether a typed answer can confirm a review: only where the command's standard input and
	 * its standard output are both a terminal. The review and the question are printed to the
	 * output, so with the output redirected into a file or a pipe they reach nobody, while what is
	 * typed on the terminal still reaches the command. Until 2026-11-28 only the input had to be a
	 * terminal, and `wp backups-for-restic undo <id> > file` undid the apply on a typed y after a
	 * review that went into the file. A script confirms with the digest of a review instead.
	 *
	 * @return bool True if both are a terminal.
	 */
	private static function terminal(): bool {
		return stream_isatty( STDIN ) && stream_isatty( STDOUT );
	}

	/**
	 * Asks a question and reads the answer, one line of standard input, as WP_CLI::confirm()
	 * does. Without an answer, as from a closed input, the answer is empty.
	 *
	 * @param string $question Question.
	 * @return string The answer without surrounding white space.
	 */
	private static function typed( string $question ): string {
		\WP_CLI::line( $question );
		$answer = fgets( STDIN );
		return false === $answer ? '' : trim( $answer );
	}

	/**
	 * Shows or changes settings.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, get or set.
	 *
	 * [<path>]
	 * : The setting, for example schedule.backup.hour.
	 *
	 * [<value>...]
	 * : The new value. Several values make a list.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backups-for-restic settings list
	 *     wp backups-for-restic settings get retention.keep.daily
	 *     wp backups-for-restic settings set retention.keep.daily 14
	 *     wp backups-for-restic settings set backup.extra_roots /var/www/shared /var/www/media
	 *
	 * @param list<string> $args Action, path and values.
	 */
	public function settings( array $args ): void {
		$settings = $this->container->settings();
		$values   = $settings->to_array();
		$action   = $args[0] ?? '';
		$path     = $args[1] ?? '';
		if ( 'list' === $action ) {
			foreach ( $values as $name => $value ) {
				\WP_CLI::line( $name . ' = ' . self::shown( $value ) . ( $settings->is_overridden( $name ) ? ' (wp-config.php)' : '' ) );
			}
			return;
		}
		if ( ! in_array( $action, [ 'get', 'set' ], true ) || ! array_key_exists( $path, $values ) ) {
			\WP_CLI::error( __( 'Usage: settings list, settings get <path>, or settings set <path> <value>. "settings list" names the paths.', 'backups-for-restic' ) );
		}
		if ( 'get' === $action ) {
			\WP_CLI::line( self::shown( $values[ $path ] ) );
			return;
		}
		if ( ! Schema::editable( $path ) ) {
			\WP_CLI::error( __( 'This setting cannot be changed here.', 'backups-for-restic' ) );
		}
		$given = array_slice( $args, 2 );
		if ( [] === $given ) {
			\WP_CLI::error( __( 'Give the new value after the path.', 'backups-for-restic' ) );
		}
		try {
			// One value as it is; several are the lines of a list.
			$saved = $this->container->save_settings( [ $path => implode( "\n", $given ) ] );
		} catch ( ValidationFailed $e ) {
			\WP_CLI::error( Messages::validation( $e->errors()[ $path ] ?? [] ) );
		}
		\WP_CLI::success( $path . ' = ' . self::shown( $saved->to_array()[ $path ] ?? null ) );
	}

	/**
	 * A setting's value as one line of text.
	 *
	 * @param mixed $value Value.
	 * @return string Text.
	 */
	private static function shown( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Cancels a job: the active one, or the one named.
	 *
	 * ## OPTIONS
	 *
	 * [<job>]
	 * : Job ID. Default: the active job.
	 *
	 * @param list<string> $args Job ID.
	 */
	public function cancel( array $args ): void {
		$id = $args[0] ?? $this->container->jobs()->active()?->id;
		if ( null === $id ) {
			\WP_CLI::success( __( 'No job is active.', 'backups-for-restic' ) );
			return;
		}
		$job = $this->container->runner()->cancel( $id, [ 'user' => 'wp-cli' ] );
		if ( null === $job ) {
			$this->missing_job( $id );
		}
		if ( ! $job->state->is_terminal() ) {
			// The cleanup releases the repository lock; do it now if no other tick is at work.
			Cron::tick( $this->container, null, false );
			$job = $this->container->jobs()->get( $id ) ?? $job;
		}
		\WP_CLI::success( $job->id . ' ' . Messages::state( $job->state->value ) . ( $job->state->is_terminal() ? '' : ' ' . __( '(cancel requested; the running step ends first)', 'backups-for-restic' ) ) );
	}

	/**
	 * Prints the log of a job: the latest one, or the one named.
	 *
	 * ## OPTIONS
	 *
	 * [<job>]
	 * : Job ID. Default: the latest job.
	 *
	 * [--lines=<number>]
	 * : How many of the last entries to print. Default: 50.
	 *
	 * @param list<string>          $args       Job ID.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function logs( array $args, array $assoc_args ): void {
		$jobs = $this->container->jobs();
		$job  = isset( $args[0] ) ? $jobs->get( $args[0] ) : ( $jobs->latest( 1 )[0] ?? null );
		if ( null === $job ) {
			$this->missing_job( $args[0] ?? '' );
		}
		$lines = max( 1, (int) ( $assoc_args['lines'] ?? 50 ) );
		\WP_CLI::line( $job->id . ' ' . Messages::job_type( $job->type->value ) . ' ' . Messages::state( $job->state->value ) );
		foreach ( $jobs->log( $job )->read( $lines ) as $entry ) {
			$context = is_array( $entry['context'] ?? null ) && [] !== $entry['context'] ? ' ' . (string) wp_json_encode( $entry['context'] ) : '';
			\WP_CLI::line( sprintf( '%s %-7s %s%s', gmdate( 'Y-m-d H:i:s', is_int( $entry['time'] ?? null ) ? $entry['time'] : 0 ), is_string( $entry['level'] ?? null ) ? $entry['level'] : '', is_string( $entry['message'] ?? null ) ? $entry['message'] : '', $context ) );
		}
	}

	/**
	 * What the command line says about a refused or failed file preview, apply or undo: the
	 * texts with which the file routes answer it (RestRoutes::file_refusal()), as the page shows
	 * them, and for a stored job that cannot be read the texts that name it. Before, the
	 * exception's technical message, such as "This apply has no available undo.".
	 *
	 * @param PluginException $error Refusal or failure.
	 * @return string Text.
	 */
	private static function file_refusal( PluginException $error ): string {
		[ $code ] = RestRoutes::file_refusal( $error );
		$job      = $error->context()['job'] ?? null;
		$texts    = in_array( $code, [ 'job_inaccessible', 'job_unreadable' ], true ) && is_string( $job ) ? Messages::stored_job( $code, $job ) : RestRoutes::texts( $code );
		return trim( $texts['message'] . ' ' . $texts['hint'] );
	}

	/**
	 * What the command line says about a refusal: for a stored job that cannot be read
	 * (JobStore::refuse_unreadable()), the texts that name the job and what to do, as the
	 * admin page shows them; otherwise the given text or the exception's message.
	 *
	 * @param PluginException $error    Refusal.
	 * @param string|null     $fallback Text for any other refusal, or null for the exception's message.
	 * @return string Text.
	 */
	private static function refusal( PluginException $error, ?string $fallback = null ): string {
		$context = $error->context();
		$code    = $context['code'] ?? null;
		$job     = $context['job'] ?? null;
		if ( in_array( $code, [ 'job_inaccessible', 'job_unreadable' ], true ) && is_string( $job ) ) {
			$texts = Messages::stored_job( $code, $job );
			return $texts['message'] . ' ' . $texts['hint'];
		}
		return $fallback ?? $error->getMessage();
	}

	/**
	 * Ends a command for a job ID that JobStore::get() does not load: a stored job that cannot
	 * be read says so with the texts of the refusal of a new job, any other ID that no job has it.
	 *
	 * @param string $id Job ID.
	 */
	private function missing_job( string $id ): never {
		$jobs = $this->container->jobs();
		if ( $jobs->has_document( $id ) ) {
			$texts = Messages::stored_job( $jobs->unreadable_code( $id ), $id );
			\WP_CLI::error( $texts['message'] . ' ' . $texts['hint'] );
		}
		\WP_CLI::error( __( 'The job does not exist.', 'backups-for-restic' ) );
	}

	/**
	 * Ticks until no job is left. While another tick is at work, for example one that a
	 * request to wp-cron.php started, this waits for it: that tick's report names no job, and
	 * the job is not done because somebody else is working on it. A database exchange that
	 * waits for a request that WordPress starts in maintenance, which this process is not, ends
	 * the run with what to run instead (DatabaseChanges::awaits_admission(),
	 * exchange_elsewhere()), and so does one that waits, with the site up, for the Restores tab
	 * or the command at a terminal (DatabaseChanges::exchange()). Where WordPress started this
	 * process in that maintenance, it runs the exchange; it ends when another such request has
	 * begun it, since its open session would keep that attempt's wait for earlier requests
	 * going.
	 *
	 * @param float $budget Seconds per tick.
	 */
	private function run_until_idle( float $budget ): void {
		do {
			self::$ticking = true;
			try {
				$report = Cron::run( $this->container, $budget, self::waiting( ... ) );
			} finally {
				self::$ticking = false;
			}
			if ( null !== $report->job ) {
				\WP_CLI::line( $report->job->state->value . ' ' . Messages::job_step( $report->job ) );
				if ( $this->container->database_changes()->awaits_admission( $report->job ) ) {
					// Its session would keep the exchange waiting: the process says what runs it and ends.
					$this->exchange_elsewhere( $report->job );
					return;
				}
				if ( 'waiting' === DatabaseChanges::exchange( $report->job ) ) {
					// Nothing that this run would do brings the request that can run the exchange.
					return;
				}
			}
			$active = 'busy' === $report->status ? $report->job ?? $this->container->jobs()->active() : null;
			if ( null !== $active && 'exchanging' === DatabaseChanges::exchange( $active ) ) {
				\WP_CLI::line( __( 'The database exchange runs in another request that WordPress started in maintenance. This process ends, so that its connection to the database does not hold the exchange up; "wp backups-for-restic status" shows how the job goes on.', 'backups-for-restic' ) );
				return;
			}
			if ( 'waiting' === $report->status || 'busy' === $report->status ) {
				sleep( 5 );
			}
		} while ( $report->has_more_work() || 'busy' === $report->status );
	}

	/**
	 * Prints how a job ended.
	 *
	 * @param string $id Job ID.
	 */
	private function report( string $id ): void {
		$job = $this->container->jobs()->get( $id );
		if ( null !== $job && JobType::Undo === $job->type && JobState::Succeeded !== $job->state && is_int( $job->result['kept'] ?? null ) ) {
			// A stopped undo still says what it did before it stopped, and what it kept.
			[ $summary ] = $this->undo_counts( $job );
			$stopped     = Messages::job_failure( $job )['message'];
			if ( JobState::Cancelled === $job->state ) {
				// A cancelled undo whose cleanup failed, for example to leave maintenance mode, says that too.
				$stopped = null === $job->error ? __( 'The undo was cancelled.', 'backups-for-restic' ) : __( 'The undo was cancelled.', 'backups-for-restic' ) . ' ' . $stopped;
			}
			/* translators: 1: why the undo stopped, 2: counts of what it did before. */
			\WP_CLI::error( sprintf( __( '%1$s Before it stopped, it did this: %2$s', 'backups-for-restic' ), $stopped, $summary ) );
		}
		if ( null === $job ) {
			\WP_CLI::error( Messages::job_error( 'internal' )['message'] );
		}
		if ( null !== $job->error ) {
			// The text of the code for this kind of job, as the admin page shows it.
			\WP_CLI::error( Messages::job_failure( $job )['message'] );
		}
		if ( JobState::Succeeded !== $job->state ) {
			\WP_CLI::error( Messages::state( $job->state->value ) );
		}
		$result = $job->result;
		if ( is_string( $result['skipped'] ?? null ) ) {
			\WP_CLI::warning( Messages::job_error( 'append_only' === $result['skipped'] ? 'repository_append_only' : 'retention_external' )['message'] );
			return;
		}
		match ( $job->type ) {
			/* translators: 1: removed snapshots, 2: kept snapshots. */
			JobType::Forget => \WP_CLI::success( sprintf( __( 'Forget finished: %1$d snapshots removed, %2$d kept.', 'backups-for-restic' ), (int) ( $result['removed'] ?? 0 ), (int) ( $result['keep'] ?? 0 ) ) ),
			/* translators: 1: deleted packs, 2: freed size. */
			JobType::Prune  => \WP_CLI::success( sprintf( __( 'Prune finished: %1$d packs deleted, %2$s freed.', 'backups-for-restic' ), (int) ( $result['packs_deleted'] ?? 0 ), size_format( (int) ( $result['bytes_deleted'] ?? 0 ) ) ) ),
			JobType::Check   => $this->report_check( $result ),
			/* translators: %s: restore directory under the private directory. */
			JobType::Restore => \WP_CLI::success( sprintf( __( 'Files staged in %s.', 'backups-for-restic' ), (string) $result['staging'] ) ),
			JobType::Undo => $this->report_undo( $job ),
			/* translators: %s: snapshot ID. */
			default         => \WP_CLI::success( sprintf( __( 'Backup finished: snapshot %s.', 'backups-for-restic' ), substr( (string) ( $result['snapshot'] ?? '' ), 0, 8 ) ) ),
		};
	}

	/**
	 * Prints what an undo did, and every entry it kept with its reason. It says that the kept
	 * entries are listed only when the whole list was printed.
	 *
	 * @param Job $job Finished undo.
	 */
	private function report_undo( Job $job ): void {
		[ $summary, $listed ] = $this->undo_counts( $job );
		if ( 'undone' === ( $job->result['apply_state'] ?? null ) ) {
			/* translators: %s: counts of what the undo did. */
			\WP_CLI::success( sprintf( __( 'The apply is fully undone: %s', 'backups-for-restic' ), $summary ) );
			return;
		}
		if ( ! $listed ) {
			/* translators: %s: counts of what the undo did. */
			\WP_CLI::success( sprintf( __( 'The apply is partly undone: %s The kept entries stay undoable until its recovery window ends.', 'backups-for-restic' ), $summary ) );
			return;
		}
		/* translators: %s: counts of what the undo did. */
		\WP_CLI::success( sprintf( __( 'The apply is partly undone: %s The kept entries are listed above with their reasons. They stay undoable until its recovery window ends.', 'backups-for-restic' ), $summary ) );
	}

	/**
	 * Prints every entry that an ended undo kept with its reason, and the number kept for each
	 * reason. The counts of what the undo did are the ones its result recorded, also where the
	 * list is not available or cannot be read to its end; the numbers by reason are printed
	 * only for a list that was read to its end.
	 *
	 * @param Job $job Ended undo.
	 * @return array{0:string,1:bool} Counts of what the undo did, and whether every kept entry was printed.
	 * @throws JobConflict If the job is no ended undo.
	 */
	private function undo_counts( Job $job ): array {
		$result = $job->result;
		$counts = [];
		$offset = 0;
		$listed = true;
		do {
			try {
				$page = $this->container->file_changes()->kept_page( $job->id, $offset );
			} catch ( JobConflict $conflict ) {
				if ( 'kept_list_unavailable' !== ( $conflict->context()['code'] ?? null ) ) {
					throw $conflict;
				}
				\WP_CLI::warning( __( 'The list of the entries that this undo kept is not available; the job\'s log says why. The counts are those that the undo recorded. While the recovery window of the apply lasts, a new undo preview shows what can be reverted now.', 'backups-for-restic' ) );
				$listed = false;
				break;
			} catch ( StorageFailed ) {
				// A sealed list whose summary or page is missing or changed: the undo did what its result says.
				\WP_CLI::warning( __( 'The list of the entries that this undo kept cannot be read to its end: a part of it is missing or was changed. The counts are those that the undo recorded. While the recovery window of the apply lasts, a new undo preview shows what can be reverted now.', 'backups-for-restic' ) );
				$listed = false;
				break;
			}
			foreach ( $page['entries'] as $entry ) {
				\WP_CLI::line( (string) wp_json_encode( $entry, JSON_UNESCAPED_SLASHES ) );
				$counts[ $entry['reason'] ] = ( $counts[ $entry['reason'] ] ?? 0 ) + 1;
			}
			$offset = $page['next_offset'];
		} while ( null !== $offset );
		foreach ( $listed ? $counts : [] as $reason => $count ) {
			/* translators: 1: number of kept entries, 2: why they were kept. */
			\WP_CLI::warning( sprintf( _n( 'Kept %1$d entry: %2$s.', 'Kept %1$d entries: %2$s.', $count, 'backups-for-restic' ), $count, Messages::undo_reason( $reason ) ) );
		}
		/* translators: 1: restored files, 2: removed entries, 3: kept entries, 4: entries that had nothing to undo. */
		return [ sprintf( __( '%1$d restored, %2$d removed, %3$d kept, %4$d unchanged.', 'backups-for-restic' ), (int) ( $result['restored'] ?? 0 ), (int) ( $result['removed'] ?? 0 ), (int) ( $result['kept'] ?? 0 ), (int) ( $result['unchanged'] ?? 0 ) ), $listed ];
	}

	/**
	 * Prints the outcome of a check; damage makes the command fail. What memory kept the check
	 * from verifying is a warning of its own, with the two ways out (ADR 0022); a check without
	 * errors then ends with that warning, not with success.
	 *
	 * @param array<string, int|string|bool|null> $result Job result.
	 */
	private function report_check( array $result ): void {
		$errors   = (int) ( $result['errors'] ?? 0 );
		$warnings = (int) ( $result['warnings'] ?? 0 );
		/* translators: 1: packs read, 2: blobs verified, 3: warnings. */
		$summary    = sprintf( __( '%1$d packs read, %2$d blobs verified, %3$d warnings.', 'backups-for-restic' ), (int) ( $result['packs_read'] ?? 0 ), (int) ( $result['blobs_verified'] ?? 0 ), $warnings );
		$unverified = CheckUnverified::of( $result );
		if ( $unverified['packs'] > 0 ) {
			$text = Messages::check_unverified( $unverified['packs'], $unverified['blobs'] );
			if ( 0 === $errors ) {
				/* translators: 1: what the check could not verify and what to do, 2: summary. */
				\WP_CLI::warning( sprintf( __( 'The check found no errors in the data it could verify. %1$s %2$s', 'backups-for-restic' ), $text, $summary ) );
				return;
			}
			\WP_CLI::warning( $text );
		}
		if ( $errors > 0 ) {
			/* translators: 1: number of errors, 2: summary. */
			\WP_CLI::error( sprintf( __( 'The check found %1$d errors. %2$s', 'backups-for-restic' ), $errors, $summary ) );
		}
		/* translators: %s: summary. */
		\WP_CLI::success( sprintf( __( 'The check found no errors. %s', 'backups-for-restic' ), $summary ) );
	}
}
