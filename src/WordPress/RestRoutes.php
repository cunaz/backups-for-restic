<?php
/**
 * The plugin's REST API.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\WordPress;

use BackupsForRestic\Connection\CaCertificate;
use BackupsForRestic\Connection\Setup;
use BackupsForRestic\Doctor\Doctor;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\ValidationFailed;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Maintenance\CheckUnverified;
use BackupsForRestic\Jobs\Maintenance\RetentionSettings;
use BackupsForRestic\Jobs\Restore\RestoreRequest;
use BackupsForRestic\Restore\SnapshotBrowser;
use BackupsForRestic\Restore\StagedRestore;
use BackupsForRestic\Scheduling\SchedulePolicy;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Secrets\SecretName;
use BackupsForRestic\Secrets\SessionControl;
use BackupsForRestic\Settings\Schema;
use BackupsForRestic\Storage\ConfirmationThrottle;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Support\Decoded;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under backups-for-restic/v1 (docs/02-architecture.md §13.2). The admin UI uses nothing
 * else. Every route requires the configured backup capability. The recovery kit contains
 * repository credentials. Sensitive responses, including temporary download and review
 * grants, are delivered with no-store cache policy.
 *
 * @phpstan-type LiveReview array{digest:string,applicable:bool,plan_job?:string,...}
 */
final class RestRoutes {

	public const string REST_NAMESPACE = 'backups-for-restic/v1';

	/**
	 * What a live database apply or undo needs besides the backup capability. The approving
	 * administrator needs them now and, under the roles of the generation that becomes live,
	 * afterwards (ADR 0043, decision 5).
	 */
	public const array DATABASE_CAPABILITIES = [ 'manage_options', 'edit_users', 'promote_users', 'update_core' ];

	/** Seconds a request may spend on deleting a staging directory; the heartbeat finishes the rest. */
	private const float REMOVAL_SECONDS = 10.0;

	/** The codes of a stored job that cannot be read (JobStore::refuse_unreadable()). */
	private const array STORED_JOB_CODES = [ 'job_inaccessible', 'job_unreadable' ];

	/**
	 * How many stored jobs that cannot be read GET /status and GET /jobs list at most, newest
	 * first, with their total beside them. The job history keeps at most 500 jobs
	 * (advanced.keep_jobs), and while a job cannot be read no new job starts and none is pruned,
	 * so after a downgrade every job that a newer version wrote can be one; each comes with its
	 * texts, which the page shows for the newest five.
	 */
	private const int UNREADABLE_LISTED = 100;

	/**
	 * Creates the routes.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private readonly Container $container ) {
	}

	/**
	 * Registers the routes; hooked to rest_api_init.
	 */
	public function register(): void {
		$routes = [
			'/status'                                    => [ 'GET', 'status' ],
			'/environment'                               => [ 'GET', 'environment' ],
			'/environment/probe'                         => [ 'POST', 'begin_probe' ],
			'/environment/probe/report'                  => [ 'POST', 'report_probe' ],
			'/jobs'                                      => [ 'GET', 'jobs', 'POST', 'create_job' ],
			'/jobs/(?P<id>\d{8}T\d{6}Z-[0-9a-f]{6})'     => [ 'GET', 'job' ],
			'/jobs/(?P<id>\d{8}T\d{6}Z-[0-9a-f]{6})/cancel' => [ 'POST', 'cancel_job' ],
			'/jobs/(?P<id>\d{8}T\d{6}Z-[0-9a-f]{6})/log' => [ 'GET', 'job_log' ],
			'/jobs/(?P<id>\d{8}T\d{6}Z-[0-9a-f]{6})/kept-entries' => [ 'GET', 'undo_kept' ],
			'/snapshots'                                 => [ 'GET', 'snapshots' ],
			// Any text is taken as the ID, so that a malformed one is answered as such and not as an unknown route.
			'/snapshots/(?P<snapshot>[^/]+)'             => [ 'GET', 'snapshot' ],
			'/snapshots/(?P<snapshot>[^/]+)/tree'        => [ 'GET', 'snapshot_tree' ],
			'/restores'                                  => [ 'GET', 'restores' ],
			// Any name reaches the route, so that a malformed ID is answered with its own error.
			'/restores/(?P<id>[^/]+)'                    => [ 'DELETE', 'remove_restore' ],
			'/restores/(?P<id>[^/]+)/download'           => [ 'POST', 'download' ],
			'/restores/(?P<id>[^/]+)/apply-plan'         => [ 'POST', 'apply_preview' ],
			'/restores/(?P<id>[^/]+)/apply'              => [ 'POST', 'apply_files' ],
			'/restores/(?P<id>[^/]+)/database/plan'      => [ 'POST', 'database_preview' ],
			'/restores/(?P<id>[^/]+)/database/apply'     => [ 'POST', 'apply_database' ],
			'/database-changes'                          => [ 'GET', 'database_undoable' ],
			'/database-changes/foreign'                  => [ 'GET', 'database_foreign' ],
			'/database-changes/(?P<id>[^/]+)/undo-plan'  => [ 'POST', 'database_undo_preview' ],
			'/database-changes/(?P<id>[^/]+)/undo'       => [ 'POST', 'undo_database' ],
			'/database-changes/(?P<id>[^/]+)/discard-review' => [ 'POST', 'database_discard_preview' ],
			'/database-changes/(?P<id>[^/]+)/discard'    => [ 'POST', 'discard_database' ],
			'/database-changes/(?P<id>[^/]+)/discarded-done' => [ 'POST', 'discarded_done' ],
			'/database-changes/(?P<id>[^/]+)/left-done'  => [ 'POST', 'left_done' ],
			'/undo'                                      => [ 'GET', 'undoable' ],
			'/undo/(?P<id>[^/]+)/plan'                   => [ 'POST', 'undo_preview' ],
			'/undo/(?P<id>[^/]+)'                        => [ 'POST', 'undo_files' ],
			'/settings'                                  => [ 'GET', 'settings', 'PUT', 'update_settings' ],
			'/cache'                                     => [ 'DELETE', 'clear_cache' ],
			'/repository/test'                           => [ 'POST', 'test_repository' ],
			'/repository/save'                           => [ 'POST', 'save_repository' ],
			'/repository/create'                         => [ 'POST', 'create_repository' ],
			'/repository/connect'                        => [ 'POST', 'connect_repository' ],
			'/repository/ca-certificate'                 => [ 'POST', 'upload_ca', 'DELETE', 'delete_ca' ],
			'/setup/complete'                            => [ 'POST', 'complete_setup' ],
			'/recovery-kit'                              => [ 'POST', 'recovery_kit' ],
		];
		foreach ( $routes as $path => $methods ) {
			$endpoints = [];
			foreach ( array_chunk( $methods, 2 ) as [ $method, $callback ] ) {
				$endpoints[] = [
					'methods'             => $method,
					'callback'            => fn ( \WP_REST_Request $request ): mixed => $this->answer( \Closure::fromCallable( [ $this, $callback ] ), $request ),
					'permission_callback' => [
						self::class,
						match ( $callback ) {
								'apply_files', 'undo_files'       => 'live_writes_allowed',
								'apply_database', 'undo_database', 'discard_database', 'discarded_done', 'left_done' => 'database_writes_allowed',
								default                           => 'allowed',
						},
					],
				];
			}
			register_rest_route( self::REST_NAMESPACE, $path, $endpoints );
		}
	}

	/**
	 * Runs the method of a route. What a method does not answer itself, such as settings that
	 * the database refused to store, becomes an error response instead of a fatal error. A
	 * refusal that says how long to wait also says it in a Retry-After header.
	 *
	 * @param \Closure                               $route   The method.
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return mixed What the method answers, or the error.
	 */
	private function answer( \Closure $route, \WP_REST_Request $request ): mixed {
		try {
			$answer = $route( $request );
		} catch ( PluginException $e ) {
			return $this->error( JobError::from_throwable( $e )->code, 500 );
		}
		$data = $answer instanceof \WP_Error ? $answer->get_error_data() : null;
		if ( $answer instanceof \WP_Error && is_array( $data ) && is_int( $data['retry_after'] ?? null ) ) {
			$response = rest_convert_error_to_response( $answer );
			$response->header( 'Retry-After', (string) $data['retry_after'] );
			return $response;
		}
		return $answer;
	}

	/**
	 * Whether the current user may manage backups.
	 *
	 * @return bool True if allowed.
	 */
	public static function allowed(): bool {
		return current_user_can( self::capability() );
	}

	/** The configured capability shared by the menu, API and background authorization. */
	public static function capability(): string {
		/**
		 * Filters the capability needed to manage backups.
		 *
		 * @param string $capability Capability, manage_options by default.
		 */
		$capability = apply_filters( 'backups_for_restic_capability', 'manage_options' );
		return Decoded::string( $capability, 'manage_options' );
	}

	/**
	 * Dashboard data.
	 *
	 * @return \WP_REST_Response Response.
	 */
	public function status(): \WP_REST_Response {
		$settings = $this->container->settings();
		$state    = $this->container->state();
		// The active job, the recent ones and those that cannot be read, from one reading.
		$jobs   = $this->container->jobs()->overview( 5 );
		$active = $jobs['active'];
		$zone   = wp_timezone();
		return $this->respond(
			[
				'setup_completed' => $settings->bool( 'setup.completed' ),
				'repository'      => [
					'server'      => $settings->string( 'repository.server' ),
					'host'        => (string) wp_parse_url( $settings->string( 'repository.url' ), PHP_URL_HOST ),
					'append_only' => $this->container->append_only(),
					'usage'       => [
						'bytes' => Decoded::int( $state->get( 'usage' )['bytes'] ?? null ),
						'packs' => Decoded::int( $state->get( 'usage' )['packs'] ?? null ),
						'at'    => Decoded::int( $state->get( 'usage' )['at'] ?? null ),
					],
				],
				'last_backup'     => $state->get( 'last_backup' ),
				'active_job'      => null === $active ? null : $this->job_summary( $active ),
				'next_backup'     => SchedulePolicy::next_backup_slot( $settings, $zone, time() ),
				'recent_jobs'     => array_map( $this->job_summary( ... ), $jobs['latest'] ),
				...$this->unreadable_jobs( $jobs['unreadable'] ),
				'retention'       => [
					'mode'           => $settings->string( 'retention.mode' ),
					'after_backup'   => $settings->bool( 'retention.run_forget_after_backup' ),
					'proposed_since' => Decoded::int( $state->get( 'retention_proposal' )['since'] ?? null ),
					'switched_at'    => Decoded::int( $state->get( 'retention_switch' )['at'] ?? null ),
				],
				'maintenance'     => [
					'forget' => $this->last_maintenance( 'forget', [ 'removed', 'keep', 'skipped' ] ),
					'prune'  => $this->last_maintenance( 'prune', [ 'packs_deleted', 'bytes_deleted', 'reclaimable_bytes', 'skipped' ] ) + [ 'next' => SchedulePolicy::next_maintenance_slot( $settings, $zone, time(), 'prune' ) ],
					'check'  => $this->last_maintenance( 'check', [ 'errors', 'warnings', 'packs_read', 'bytes_read' ] ) + $this->check_unverified() + [ 'next' => SchedulePolicy::next_maintenance_slot( $settings, $zone, time(), 'check' ) ],
				],
				'check_alert'     => $this->check_alert(),
			]
		);
	}

	/**
	 * The last run of a maintenance task, with the result fields the dashboard shows.
	 *
	 * @param string       $task   forget, prune or check.
	 * @param list<string> $fields Result fields.
	 * @return array<string, mixed> Finish time and fields; finished is 0 if it never ran.
	 */
	private function last_maintenance( string $task, array $fields ): array {
		$last   = $this->container->state()->get( 'last_' . $task );
		$result = is_array( $last['result'] ?? null ) ? $last['result'] : [];
		$data   = [ 'finished' => Decoded::int( $last['finished'] ?? null ) ];
		foreach ( $fields as $field ) {
			$data[ $field ] = $result[ $field ] ?? null;
		}
		return $data;
	}

	/**
	 * What memory kept the last check from verifying (ADR 0022): the dashboard says it apart from
	 * the other warnings, and does not call those packs verified.
	 *
	 * @return array{packs_unverified_memory: int, blobs_unverified_memory: int|null} Packs, and blobs where known.
	 */
	private function check_unverified(): array {
		$unverified = CheckUnverified::recorded( $this->container->state()->get( 'last_check' ) );
		return [
			'packs_unverified_memory' => $unverified['packs'],
			'blobs_unverified_memory' => $unverified['blobs'],
		];
	}

	/**
	 * The persistent alert of a check that found damage, with translated findings.
	 *
	 * @return array<string, mixed>|null Alert, or null if the last check found no errors.
	 */
	private function check_alert(): ?array {
		$alert = $this->container->state()->get( 'check_alert' );
		if ( [] === $alert ) {
			return null;
		}
		$findings = [];
		foreach ( Decoded::arrays( $alert['findings'] ?? null ) as $finding ) {
			$findings[] = [
				'severity' => Decoded::string( $finding['severity'] ?? null ),
				'code'     => Decoded::string( $finding['code'] ?? null ),
				'object'   => substr( Decoded::string( $finding['object'] ?? null ), 0, 8 ),
				'label'    => Messages::check_finding( Decoded::string( $finding['code'] ?? null ) ),
			];
		}
		return [
			'at'       => Decoded::int( $alert['at'] ?? null ),
			'errors'   => Decoded::int( $alert['errors'] ?? null ),
			'findings' => $findings,
		];
	}

	/**
	 * Doctor results.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response Response.
	 */
	public function environment( \WP_REST_Request $request ): \WP_REST_Response {
		$checks          = [];
		$directory_ready = true;
		foreach ( $this->container->doctor( self::flag( $request, 'fresh' ) ) as $check ) {
			$checks[] = $check->to_array() + Messages::check( $check );
			if ( 'private_directory' === $check->id && 'unavailable' === $check->code ) {
				$directory_ready = false;
			}
		}
		try {
			// The site could not request itself: the admin page lets the browser look.
			$browser = $directory_ready && $this->container->exposure()->needs_browser();
		} catch ( PluginException ) {
			$browser = false;
		}
		return $this->respond(
			[
				'checks'        => $checks,
				'browser_probe' => $browser,
			]
		);
	}

	/**
	 * Writes a probe file into the private directory for the browser to request (ADR 0007),
	 * and names the known file that the browser requests beside it: without that file a
	 * refusal of the probe proves nothing (Storage\BrowserProbe).
	 *
	 * @return \WP_REST_Response|\WP_Error Response with the probe's name and URL and the control's URL, or null as URL if the directory has none.
	 */
	public function begin_probe(): \WP_REST_Response|\WP_Error {
		try {
			$exposure = $this->container->exposure();
			$location = $exposure->probe_url( '' );
			if ( null === $location ) {
				return $this->respond( [ 'url' => null ] );
			}
			$control = $exposure->control( $location );
			$probe   = $this->container->browser_probe()->begin( $location, null === $control ? null : hash( 'sha256', $control['content'] ) );
			return $this->respond(
				[
					'url'     => $exposure->probe_url( $probe ),
					'probe'   => $probe,
					'control' => null === $control ? null : $control['url'],
				]
			);
		} catch ( PluginException $e ) {
			return $this->error( JobError::from_throwable( $e )->code, 500 );
		}
	}

	/**
	 * Takes what the browser got for the probe file and for the known file beside it.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request with the probe's name, the HTTP status (0 if the request failed) and
	 *                                                        the body, and the same for the control file as control_status and control_body.
	 * @return \WP_REST_Response Response: exposed is true, false, or null if the report says nothing.
	 */
	public function report_probe( \WP_REST_Request $request ): \WP_REST_Response {
		$status  = $request->get_param( 'status' );
		$control = $request->get_param( 'control_status' );
		// The token has 32 characters; a page that serves the file starts with it.
		$body = substr( self::text( $request, 'body' ), 0, 4096 );
		// One byte more than the control file may have, so that a longer answer does not match.
		$control_body = substr( self::text( $request, 'control_body' ), 0, WpExposureCheck::CONTROL_BYTES + 1 );
		return $this->respond( [ 'exposed' => $this->container->browser_probe()->finish( self::text( $request, 'probe' ), is_numeric( $status ) ? (int) $status : 0, $body, is_numeric( $control ) ? (int) $control : 0, $control_body ) ] );
	}

	/**
	 * Recent jobs, and the stored jobs that cannot be read, from one reading of the documents
	 * (JobStore::overview()): a document that turns readable or unreadable meanwhile is in one
	 * of the two lists. Until 2026-11-28 the route read them twice, and a job whose document
	 * could not be read in the first reading and could be read in the second was in neither.
	 *
	 * @return \WP_REST_Response Response.
	 */
	public function jobs(): \WP_REST_Response {
		$jobs = $this->container->jobs()->overview( 30 );
		return $this->respond(
			[
				'jobs' => array_map( $this->job_summary( ... ), $jobs['latest'] ),
				...$this->unreadable_jobs( $jobs['unreadable'] ),
			]
		);
	}

	/**
	 * The stored jobs that cannot be read, newest first and at most UNREADABLE_LISTED, each with
	 * its code and the texts that name it (Messages::stored_job()), and how many there are:
	 * they block every new job, scheduled backups included, and no list of jobs can show them.
	 *
	 * @param list<string> $ids IDs of the stored jobs that cannot be read, newest first (JobStore::unreadable_ids()).
	 * @return array{unreadable_jobs: list<array{id: string, code: string, message: string, hint: string}>, unreadable_total: int} Jobs and their number.
	 */
	private function unreadable_jobs( array $ids ): array {
		$jobs = $this->container->jobs();
		return [
			'unreadable_jobs'  => array_map(
				static function ( string $id ) use ( $jobs ): array {
					$code = $jobs->unreadable_code( $id );
					return [
						'id'   => $id,
						'code' => $code,
					] + Messages::stored_job( $code, $id );
				},
				array_slice( $ids, 0, self::UNREADABLE_LISTED )
			),
			'unreadable_total' => count( $ids ),
		];
	}

	/**
	 * Starts a backup, or with type forget, prune or check a maintenance job, or with type
	 * restore the restore of a snapshot into a staging directory: `snapshot` is the full ID,
	 * `paths` a list of paths as the snapshot holds them, and without it the whole snapshot is
	 * restored (ADR 0037). None of them starts before the setup is completed.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function create_job( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$type = JobType::tryFrom( '' === self::text( $request, 'type' ) ? 'backup' : self::text( $request, 'type' ) );
		if ( ! in_array( $type, [ JobType::Backup, JobType::Restore, JobType::Check, JobType::Forget, JobType::Prune ], true ) ) {
			return $this->error( 'invalid_job_type', 400 );
		}
		$data = [];
		if ( JobType::Restore === $type ) {
			try {
				$data = RestoreRequest::from_input(
					$request->get_param( 'snapshot' ),
					$request->get_param( 'paths' ),
					$request->get_param( 'archive' ) ?? false,
					$request->get_param( 'database_preview' ) ?? false,
					$request->get_param( 'fresh_install' ) ?? false
				)->to_data();
			} catch ( InvalidArgument $refused ) {
				return $this->error( Decoded::string( $refused->context()['code'] ?? 'invalid_paths' ), 400 );
			}
			// Staging needs the capability alone (docs/03 §8); the job view shows who asked for it.
			$data['user'] = get_current_user_id();
		}
		$refusal = $type->refusal( $this->container->settings() );
		if ( null !== $refusal ) {
			return $this->error( $refusal, 409 );
		}
		try {
			$job = $this->container->jobs()->create( $type, 'manual', time(), $data );
		} catch ( JobConflict $conflict ) {
			return $this->conflict( $conflict );
		}
		Cron::chain( $this->container );
		return $this->respond( [ 'job' => $this->job_summary( $job ) ], 201 );
	}

	/**
	 * One job; advances it a little while an administrator watches (admin polling ticks).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function job( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id  = Decoded::string( $request->get_url_params()['id'] ?? null );
		$job = $this->container->jobs()->get( $id );
		if ( null === $job ) {
			return $this->missing_job( $id );
		}
		// A request that this job's maintenance admitted runs its database exchange: it ticks at
		// once, with a whole tick for the wait for earlier requests, which the page sends as soon
		// as its tick put the site into maintenance.
		$admitted = FileMaintenanceGate::admitted_for() === $id;
		if ( ! $job->state->is_terminal() && ( $admitted || false === get_transient( 'backups_for_restic_poll' ) ) ) {
			set_transient( 'backups_for_restic_poll', 1, 5 );
			// The cron chain and the heartbeat keep the job going; polling only adds speed.
			Cron::tick( $this->container, $admitted ? null : 5.0, false );
			$job = $this->container->jobs()->get( $id ) ?? $job;
		}
		return $this->respond( [ 'job' => $this->job_summary( $job ) ] );
	}

	/**
	 * Cancels a job: at once while queued, otherwise after the current step's cleanup. The
	 * runner records the request so that a tick running right now can neither lose it nor be
	 * overwritten by it.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function cancel_job( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id  = Decoded::string( $request->get_url_params()['id'] ?? null );
		$job = $this->container->runner()->cancel( $id, [ 'user' => get_current_user_id() ] );
		if ( null === $job ) {
			return $this->missing_job( $id );
		}
		return $this->respond( [ 'job' => $this->job_summary( $job ) ] );
	}

	/**
	 * A job's log.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function job_log( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$jobs = $this->container->jobs();
		$id   = Decoded::string( $request->get_url_params()['id'] ?? null );
		$job  = $jobs->get( $id );
		if ( null === $job ) {
			return $this->missing_job( $id );
		}
		return $this->respond(
			[
				'job'     => $this->job_summary( $job ),
				'entries' => $jobs->log( $job )->read(),
			]
		);
	}

	/**
	 * Snapshots, newest first: those of this site, or with scope=repository all of the
	 * repository. Each list is cached for five minutes; fresh=1 reads it again.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function snapshots( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$scope = self::text( $request, 'scope' );
		try {
			$scope = SnapshotBrowser::scope( '' === $scope ? SnapshotBrowser::SCOPE_SITE : $scope );
			// The policy that this request previews with. A setting saved during the read below
			// belongs to a later request, which then finds a list of another policy.
			$policy = RetentionSettings::fingerprint( $this->container->settings() );
			$cached = $this->cached_snapshots( $policy );
			if ( isset( $cached[ $scope ] ) && ! self::flag( $request, 'fresh' ) ) {
				return $this->respond(
					[
						'scope'     => $scope,
						'snapshots' => $cached[ $scope ]['snapshots'],
					]
				);
			}
			$browser = $this->container->snapshot_browser();
			if ( null === $browser ) {
				return $this->error( 'configuration', 409 );
			}
			$list = $browser->snapshots( $scope );
		} catch ( PluginException $e ) {
			[ $code, $status ] = SnapshotBrowser::failure( $e );
			return $this->error( $code, $status );
		}
		// The other list is read again now: a job that ended during the read above deleted the
		// transient, and the list from before that job must not be written back.
		$cached           = $this->cached_snapshots( $policy );
		$cached[ $scope ] = [
			'time'      => time(),
			'policy'    => $policy,
			'snapshots' => $list,
		];
		// One transient holds both lists, so every place that deletes it drops both.
		set_transient( 'backups_for_restic_snapshots', $cached, 5 * MINUTE_IN_SECONDS );
		return $this->respond(
			[
				'scope'     => $scope,
				'snapshots' => $list,
			]
		);
	}

	/**
	 * The cached snapshot lists that are younger than five minutes. Each list has its own
	 * time, because storing one of them renews the transient that holds both. A list also
	 * names the retention settings it was read under and counts as missing under any other:
	 * deleting the transient when a setting is saved does not reach a list that a request
	 * was still reading then, nor a setting that wp-config.php overrides.
	 *
	 * @param string $policy RetentionSettings::fingerprint() of this request's settings.
	 * @return array<string, array{time: int, policy: string, snapshots: array<mixed>}> Lists by scope.
	 */
	private function cached_snapshots( string $policy ): array {
		$stored = get_transient( 'backups_for_restic_snapshots' );
		$lists  = [];
		foreach ( [ SnapshotBrowser::SCOPE_SITE, SnapshotBrowser::SCOPE_REPOSITORY ] as $scope ) {
			$entry = is_array( $stored ) && is_array( $stored[ $scope ] ?? null ) ? $stored[ $scope ] : [];
			$time  = $entry['time'] ?? null;
			$list  = $entry['snapshots'] ?? null;
			if ( is_int( $time ) && is_array( $list ) && $time <= time() && time() - $time < 5 * MINUTE_IN_SECONDS && ( $entry['policy'] ?? null ) === $policy ) {
				$lists[ $scope ] = [
					'time'      => $time,
					'policy'    => $policy,
					'snapshots' => $list,
				];
			}
		}
		return $lists;
	}

	/**
	 * One snapshot with the site's manifest, or manifest null if it has none.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function snapshot( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->browse(
			static function () use ( $request ): \Closure {
				$id = SnapshotBrowser::full_id( self::text( $request, 'snapshot' ) );
				return static fn ( SnapshotBrowser $browser ): array => [ 'snapshot' => $browser->snapshot( $id ) ];
			}
		);
	}

	/**
	 * One page of one directory of a snapshot. The path is an absolute path or the token of
	 * an entry, which names it byte for byte (ADR 0039).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function snapshot_tree( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->browse(
			static function () use ( $request ): \Closure {
				$id                 = SnapshotBrowser::full_id( self::text( $request, 'snapshot' ) );
				[ $offset, $limit ] = SnapshotBrowser::paging( $request->get_param( 'offset' ), $request->get_param( 'limit' ) );
				$path               = $request->get_param( 'path' );
				// No path is the root; a value that is no text is refused as a malformed path.
				$path = null === $path || '' === $path ? '/' : ( is_string( $path ) ? $path : '' );
				SnapshotBrowser::path( $path );
				return static fn ( SnapshotBrowser $browser ): array => $browser->directory( $id, $path, $offset, $limit );
			}
		);
	}

	/**
	 * Answers a read of a snapshot: 409 without a cached key, as the snapshot list does,
	 * and every refusal or error with the code and status that the browser assigns. The
	 * request is checked first, so a malformed ID, path or page is refused with 400 before
	 * the repository is opened, whatever state the repository is in.
	 *
	 * @param \Closure(): (\Closure(SnapshotBrowser): array<string, mixed>) $checked Checks the request and returns the read.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	private function browse( \Closure $checked ): \WP_REST_Response|\WP_Error {
		try {
			$read    = $checked();
			$browser = $this->container->snapshot_browser();
			if ( null === $browser ) {
				return $this->error( 'configuration', 409 );
			}
			return $this->respond( $read( $browser ) );
		} catch ( PluginException $e ) {
			[ $code, $status ] = SnapshotBrowser::failure( $e );
			return $this->error( $code, $status, SnapshotBrowser::listing( $e ) );
		}
	}

	/**
	 * The staging directories of finished restores, newest first, with the hours after which
	 * they expire and the number of directories that are being removed (ADR 0040).
	 *
	 * @return \WP_REST_Response Response.
	 */
	public function restores(): \WP_REST_Response {
		return $this->respond( $this->staged() );
	}

	/**
	 * Issues the form fields for one download to an authorized administrator. A restored file
	 * or archive can hold wp-config.php and the database dump, which together decrypt the
	 * stored secrets, so its grant needs the WordPress password as the recovery kit does and
	 * is recorded (docs/03-security-and-threat-model.md §5.5). The reports hold names, counts
	 * and table metadata, which the page fetches by itself for its previews; they need the
	 * capability alone.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error One-time form, a refused confirmation, or a missing download.
	 */
	public function download( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$kind = self::text( $request, 'kind' );
		if ( ! Downloads::is_metadata( $kind ) ) {
			$refusal = $this->password_refusal( $request );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}
		$form = ( new Downloads( $this->container ) )->issue( Decoded::string( $request->get_url_params()['id'] ?? null ), $kind, self::text( $request, 'path' ) );
		return null === $form ? $this->error( 'download_not_found', 404 ) : $this->respond( $form, 200, true );
	}

	/**
	 * Removes the staging directory of one restore job. It leaves the list at once; when
	 * deleting a large tree takes longer than a request should, the heartbeat finishes it and
	 * `complete` is false.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function remove_restore( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = Decoded::string( $request->get_url_params()['id'] ?? null );
		try {
			$complete = $this->container->staging()->remove( $id, microtime( true ) + $this->container->tick_budget( self::REMOVAL_SECONDS ) );
		} catch ( InvalidArgument ) {
			return $this->error( 'invalid_job_id', 400 );
		} catch ( JobConflict $conflict ) {
			$context = $conflict->context();
			if ( 'restore_kept_for_undo' === ( $context['code'] ?? null ) && is_int( $context['until'] ?? null ) ) {
				return $this->kept_for_undo( $context['until'] );
			}
			if ( 'restore_in_use' === ( $context['code'] ?? null ) ) {
				return $this->error( 'restore_in_use', 409 );
			}
			return in_array( JobError::from_throwable( $conflict )->code, self::STORED_JOB_CODES, true ) ? $this->conflict( $conflict ) : $this->error( 'restore_active', 409 );
		}
		if ( null === $complete ) {
			return $this->error( 'restore_not_found', 404 );
		}
		return $this->respond(
			[
				'removed' => [
					'job'      => $id,
					'complete' => $complete,
				],
			] + $this->staged()
		);
	}

	/**
	 * The refusal to delete staged files that the undo of an apply still needs, with the time
	 * at which its recovery window ends, in the site's time zone and formats. The time is also
	 * in the data as `until`, a Unix time.
	 *
	 * @param int $until Unix time at which the undo window ends.
	 * @return \WP_Error Error.
	 */
	private function kept_for_undo( int $until ): \WP_Error {
		$format = Decoded::string( get_option( 'date_format' ), 'Y-m-d' ) . ' ' . Decoded::string( get_option( 'time_format' ), 'H:i' );
		return new \WP_Error(
			'backups_for_restic_restore_kept_for_undo',
			/* translators: %s: date and time when the recovery window of the apply ends. */
			sprintf( __( 'These staged files are kept until %s, because the undo of a live file change needs them.', 'backups-for-restic' ), (string) wp_date( $format, $until ) ),
			[
				'status' => 409,
				'hint'   => __( 'An apply that changed live files can be undone for 24 hours after it ended, and the undo needs these staged files to check each entry. Once the apply is undone completely, or those 24 hours have passed, the files can be deleted here; files whose own expiry has passed by then are removed automatically.', 'backups-for-restic' ),
				'until'  => $until,
			]
		);
	}

	/** Live writes can replace WordPress PHP files, including core and other plugins. */
	public static function live_writes_allowed(): bool {
		return self::allowed() && current_user_can( 'update_core' ) && wp_is_file_mod_allowed( 'backups_for_restic_apply' );
	}

	/** A live database exchange can replace roles, accounts, plugins and administration settings. */
	public static function database_writes_allowed(): bool {
		return self::database_user_allowed( get_current_user_id() );
	}

	/**
	 * Rechecks the account that confirmed a database apply or undo, at the entry into the
	 * exchange's maintenance and in the request that exchanges the tables, as the database holds
	 * it now (user_still_can()).
	 *
	 * @param int $user_id WordPress administrator that confirmed this operation.
	 * @return bool Whether the account retains all required capabilities.
	 */
	public static function database_user_allowed( int $user_id ): bool {
		return self::user_still_can( $user_id, self::capability(), ...self::DATABASE_CAPABILITIES );
	}

	/**
	 * Whether a stored WordPress account still has every one of these capabilities, as the
	 * database holds it now (GitHub issue #94). A process that runs many ticks, such as
	 * `wp backups-for-restic tick --until-idle`, keeps what it read first: the account in
	 * WordPress's object cache and the role map that WordPress built once, so that a role that
	 * another request took from the account, an account that it deleted, or a capability that it
	 * took from a role would count until the process ends. The check drops what WordPress caches
	 * of the account, as clean_user_cache() does (its row in the group users, its metadata, the
	 * roles and capabilities among it, in user_meta, and the lookups by login, nicename and e-mail
	 * address in userlogins, userslugs and useremail), and both places where WordPress caches the
	 * role map ({prefix}user_roles): the options that it keeps loaded (alloptions in the group
	 * options), which hold the map while it is autoloaded, and the map's own entry in the group
	 * options, which holds it where a tool or an administrator switched autoload off for it (of
	 * WP_Roles, only add_role() switches it on again). Then it builds the role map again from the
	 * stored option and asks user_can().
	 *
	 * Before that rebuild it empties the role objects and the role names of WP_Roles, where
	 * WP_Roles reads the stored option (use_db). WordPress's own rebuild, init_roles(), empties
	 * and fills them only from a map that is not empty: where another request emptied the stored
	 * map or deleted it, init_roles() returns before it touches them, and the roles that the
	 * process built before would keep granting. A stored map that is no array grants nothing:
	 * where it is not empty, as a damaged string that get_option() hands over as it is,
	 * init_roles() throws a TypeError after it emptied them, and the check refuses; where it reads
	 * as empty, as a serialization that unserialize() cannot read (false), nothing is left, as for
	 * an emptied map. Where the site's code defines the roles in the global $wp_user_roles before
	 * WordPress builds WP_Roles, use_db is off and for_site() reads nothing: the roles stay as
	 * that global made them, and emptying them would take every role away. Where the global is
	 * set only later, for_site() builds the roles from it, not from the stored option. WordPress
	 * 6.7.12, 7.0.9 and 7.1.5 agree in all of this.
	 *
	 * A role or capability that code put into the WP_Roles object in memory only is gone from
	 * then on, for this check and for the rest of the request: a capability that code grants
	 * counts through the user_has_cap filter, or through the wp_roles_init action, which
	 * WordPress fires only for a stored map that is not empty, here as at the start of every
	 * request. A persistent object cache loses these copies too, and the next reader stores them
	 * again from the database. A single site is all there is: the plugin refuses multisite.
	 *
	 * @param int    $user_id         The account.
	 * @param string ...$capabilities Each capability that it needs.
	 * @return bool Whether it has every one; false for no account and for a damaged role map.
	 */
	private static function user_still_can( int $user_id, string ...$capabilities ): bool {
		if ( $user_id < 1 ) {
			return false;
		}
		clean_user_cache( $user_id );
		wp_cache_delete( 'alloptions', 'options' );
		$roles = wp_roles();
		wp_cache_delete( $roles->role_key, 'options' );
		if ( $roles->use_db ) {
			$roles->role_objects = [];
			$roles->role_names   = [];
		}
		try {
			$roles->for_site();
		} catch ( \TypeError ) {
			return false;
		}
		foreach ( $capabilities as $capability ) {
			if ( ! user_can( $user_id, $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Why the current account may not discard a database binding or end the listing of its
	 * tables: the capabilities of database_writes_allowed() that it lacks, and whether the
	 * site's file modification policy (DISALLOW_FILE_MODS or the file_mod_allowed filter) is
	 * the reason, for which WordPress gives no account update_core. The page says so and names
	 * the WP-CLI command, which needs neither when no WordPress user is selected.
	 *
	 * @return array{write_lacking:list<string>,file_mods_disallowed:bool} The reasons.
	 */
	private static function discard_lacking(): array {
		$lacking = [];
		foreach ( array_unique( [ self::capability(), ...self::DATABASE_CAPABILITIES ] ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				$lacking[] = $capability;
			}
		}
		return [
			'write_lacking'        => $lacking,
			'file_mods_disallowed' => ! wp_is_file_mod_allowed( 'capability_update_core' ),
		];
	}

	/**
	 * Rechecks the account that confirmed a live file change, on every tick of the job, as the
	 * database holds it now (user_still_can()). Until 2026-12-07 this check dropped the account's
	 * cached row and metadata but kept the role map that the process had built, and the check of
	 * a database exchange dropped nothing.
	 *
	 * @param int $user_id WordPress user who confirmed the change.
	 * @return bool Whether the account still has the backup capability and update_core.
	 */
	public static function live_user_allowed( int $user_id ): bool {
		return self::user_still_can( $user_id, self::capability(), 'update_core' );
	}

	/** Lists apply jobs whose changes can still be reversed. */
	public function undoable(): \WP_REST_Response {
		return $this->respond( [ 'jobs' => $this->container->file_changes()->undoable() ] );
	}

	/**
	 * One page of the entries that an undo kept, with their reasons.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Page or refusal.
	 */
	public function undo_kept( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$offset = $request->get_param( 'offset' ) ?? '0';
		if ( ! is_scalar( $offset ) || 1 !== preg_match( '/\A[0-9]{1,7}\z/', (string) $offset ) ) {
			return $this->error( 'invalid_plan_page', 400 );
		}
		try {
			return $this->respond( $this->container->file_changes()->kept_page( Decoded::string( $request->get_url_params()['id'] ?? null ), (int) $offset ) );
		} catch ( JobConflict $conflict ) {
			// Only a job that does not exist is answered as one: another job, an undo that has
			// not ended and a document that cannot be read each say what is the case.
			$code = $conflict->context()['code'] ?? null;
			return match ( $code ) {
				'kept_list_unavailable', 'undo_not_ended' => $this->error( $code, 409 ),
				'job_unreadable', 'job_inaccessible' => $this->conflict( $conflict ),
				'not_an_undo' => $this->error( $code, 404 ),
				default => $this->error( 'not_found', 404 ),
			};
		} catch ( InvalidArgument ) {
			return $this->error( 'invalid_plan_page', 400 );
		} catch ( StorageFailed ) {
			// A sealed list whose summary or page is missing or changed. The undo's result stands.
			return $this->error( 'kept_list_unavailable', 409 );
		}
	}

	/** Lists database exchanges with a retained original generation available for undo. */
	public function database_undoable(): \WP_REST_Response {
		return $this->respond( [ 'jobs' => $this->container->database_changes()->undoable() ] );
	}

	/**
	 * Reviews the tables and compatibility of a rehearsed restore.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Plan or refusal.
	 */
	public function database_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->review_database( $request, false );
	}

	/**
	 * Reviews an exchange that would bring the retained tables back into service.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Plan or refusal.
	 */
	public function database_undo_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->review_database( $request, true );
	}

	/**
	 * Issues a session-specific review for the exact generations and preservation policy.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param bool                                   $undo Whether to restore retained tables.
	 * @return \WP_REST_Response|\WP_Error Reviewed plan or refusal.
	 */
	private function review_database( \WP_REST_Request $request, bool $undo ): \WP_REST_Response|\WP_Error {
		$id = Decoded::string( $request->get_url_params()['id'] ?? null );
		try {
			$service = $this->container->database_changes();
			$plan    = $undo ? $service->preview_undo( $id, get_current_user_id() ) : $service->preview( $id, get_current_user_id() );
			// Where nothing is known of the site's requests to itself, an applicable review sends a
			// probe and looks for it once it is made (Cron::asked()); a review that refuses the
			// change leads to no exchange, and sends none. Nor does one whose jobs cannot be read,
			// which the preview has read before.
			$asked = true === $plan['applicable'] ? Cron::ask( $this->container ) : null;
		} catch ( InvalidArgument | JobConflict $refused ) {
			return $this->plan_error( $refused );
		} catch ( PluginException $failure ) {
			return $this->database_failure( $failure );
		}
		// Where the site is not known to request itself, only the page that confirms it, kept
		// open, or the command at a terminal brings the request that runs the exchange: the
		// review says so, and whether it is known not to.
		$plan['requests_itself'] = Cron::asked( $this->container, $asked );
		return $this->reviewed_response( $plan, $id, $undo ? 'undo' : 'apply', false, true );
	}

	/**
	 * Queues the separately confirmed live database exchange.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Queued job or refusal.
	 */
	public function apply_database( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->start_database_change( $request, false );
	}

	/**
	 * Queues a separately reviewed reversal of a live database exchange.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Queued job or refusal.
	 */
	public function undo_database( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->start_database_change( $request, true );
	}

	/**
	 * Checks the current user's password and reviewed database binding before scheduling.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param bool                                   $undo Whether to undo an earlier exchange.
	 * @return \WP_REST_Response|\WP_Error Queued job or refusal.
	 */
	private function start_database_change( \WP_REST_Request $request, bool $undo ): \WP_REST_Response|\WP_Error {
		$review = $this->confirmed_plan( $request, $undo ? 'undo' : 'apply', true );
		if ( $review instanceof \WP_Error ) {
			// A confirmation without the digest and token of a review: a restore that the review
			// refuses, such as the rehearsal of a snapshot that holds no database dump, is answered
			// with that refusal, not as a review that changed.
			return ! $undo && 'backups_for_restic_database_exchange_changed' === $review->get_error_code() ? ( $this->unreviewable( $request ) ?? $review ) : $review;
		}
		[ $id, $digest ] = $review;
		// The exchange runs in a request that WordPress starts in maintenance; the page's tick is
		// one with this job's control token, as for a file change (FileMaintenanceGate): the
		// control of the login session, which its reviews set as the browser's cookie, or a token
		// of this answer (control()).
		[ $control, $session ] = $this->control();
		try {
			$service = $this->container->database_changes();
			$job     = $undo ? $service->start_undo( $id, get_current_user_id(), $digest, hash( 'sha256', $control ) ) : $service->start_apply( $id, get_current_user_id(), $digest, hash( 'sha256', $control ) );
		} catch ( InvalidArgument | JobConflict $refused ) {
			return $this->plan_error( $refused );
		} catch ( PluginException $failure ) {
			return $this->database_failure( $failure );
		}
		Cron::chain( $this->container );
		return self::controlled( $this->respond( self::started( $this->job_summary( $job ), $control, $session ), 201, true ), $control );
	}

	/**
	 * The answer to a confirmation that started a job: the job, and its control token where this
	 * answer made it, for a client without a login session, which sends it as a header. The
	 * control of a login session is not repeated where script can read it: the answer sets it as
	 * the cookie, as the session's reviews did.
	 *
	 * @param array<string, mixed> $job     Job summary.
	 * @param string               $control The job's control.
	 * @param bool                 $session Whether it is the control of the login session.
	 * @return array<string, mixed> Answer.
	 */
	private static function started( array $job, string $control, bool $session ): array {
		return $session ? [ 'job' => $job ] : [
			'job'           => $job,
			'control_token' => $control,
		];
	}

	/**
	 * Gives the browser that reviews or confirms a live change the control of its job as a cookie,
	 * which maintenance admits to the job's routes before WordPress performs its ordinary
	 * authentication and capability checks: the control of its login session, which becomes the
	 * grant of each job that the session confirms, or the token that a confirmation made for a
	 * client without a login session (control()). The cookie is HttpOnly, so that no script of the
	 * page reads it. Only the reviewing or initiating client gets it. It goes with the other
	 * cookies of the answer, as setcookie() adds them; as a header of the answer, which the REST
	 * server sends in its replacing form, it took the place of every cookie that other code set in
	 * the same request, such as the session cookie of another plugin, until 2026-12-07. Where
	 * output has begun already, as where other code dispatches the route within a page of its own,
	 * no cookie can be sent: the browser then gets none from this answer.
	 *
	 * @param \WP_REST_Response $response Answer.
	 * @param string            $control Control token.
	 * @return \WP_REST_Response The answer, which the cookie goes with.
	 */
	private static function controlled( \WP_REST_Response $response, string $control ): \WP_REST_Response {
		if ( ! headers_sent() ) {
			setcookie(
				'bfr_file_control',
				$control,
				[
					'expires'  => time() + DAY_IN_SECONDS,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Strict',
				]
			);
		}
		return $response;
	}

	/**
	 * What the review of a database apply answers for the restore that a refused confirmation
	 * names, where it refuses that restore: the confirmation of a restore that cannot be reviewed
	 * says what is the case, as the review route does. A review that fails is answered as the
	 * review route answers it (database_failure()); until 2026-11-30 such a failure was answered
	 * with the code of its class, as the review route was until 2026-11-28.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_Error|null The review's refusal or failure, or null where the review accepts the restore.
	 */
	private function unreviewable( \WP_REST_Request $request ): ?\WP_Error {
		try {
			$this->container->database_changes()->preview( Decoded::string( $request->get_url_params()['id'] ?? null ), get_current_user_id() );
		} catch ( InvalidArgument | JobConflict $refused ) {
			return $this->plan_error( $refused );
		} catch ( PluginException $failure ) {
			return $this->database_failure( $failure );
		}
		return null;
	}

	/**
	 * Lists the finished database restores whose private tables the connected server positively
	 * places on another server or in another database: the bindings that the Restores tab offers
	 * to discard. `complete` is false where a server could not be asked or identified.
	 * `discarded` lists the bindings discarded before whose tables are still to be removed by
	 * hand, with their names, `left` the private tables that cleanups left on the server and
	 * that their jobs still name, and `write_allowed` whether this account may discard a binding
	 * and mark such tables as taken care of.
	 *
	 * @return \WP_REST_Response|\WP_Error The bindings, or the failure to read the jobs.
	 */
	public function database_foreign(): \WP_REST_Response|\WP_Error {
		// Both lists from one reading of the jobs, so that a discard meanwhile shows in one of them.
		try {
			$lists = $this->container->database_changes()->foreign_bindings();
		} catch ( PluginException $refused ) {
			return $this->discard_error( $refused );
		}
		return $this->respond( $lists + [ 'write_allowed' => self::database_writes_allowed() ] + self::discard_lacking() );
	}

	/**
	 * Ends the listing of the private tables of a discarded binding: the administrator says that
	 * they are taken care of. Afterwards the job history prunes that job as any other.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error The entry that is no longer listed, or a refusal.
	 */
	public function discarded_done( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = Decoded::string( $request->get_url_params()['id'] ?? null );
		// Under the runner lock, as every write of a job document: the pruning of the job history,
		// which runs under it, cannot remove the job between the check and the save.
		$lock = $this->container->runner_lock();
		if ( ! $lock->acquire() ) {
			return $this->error( 'database_discarded_busy', 409 );
		}
		try {
			$entry = $this->container->database_changes()->discarded_done( $id, get_current_user_id(), 'rest' );
		} catch ( PluginException $refused ) {
			return $this->discard_error( $refused );
		} finally {
			$lock->release();
		}
		return $this->respond( [ 'done' => $entry ], 200, true );
	}

	/**
	 * Ends the listing of the private tables that the cleanup of a database restore left: the
	 * administrator says that they are taken care of. Afterwards the job history prunes that job
	 * as any other. The request names the digest of the entry that the list showed (`digest`);
	 * where the entry is no longer that one, or no digest is given, the mark is refused
	 * (database_left_changed), and the page reads the list again.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error The entry that is no longer listed, or a refusal.
	 */
	public function left_done( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = Decoded::string( $request->get_url_params()['id'] ?? null );
		$digest = Decoded::string( $request->get_json_params()['digest'] ?? null );
		// Under the runner lock, as discarded_done().
		$lock = $this->container->runner_lock();
		if ( ! $lock->acquire() ) {
			return $this->error( 'database_discarded_busy', 409 );
		}
		try {
			$entry = $this->container->database_changes()->left_done( $id, get_current_user_id(), 'rest', $digest );
		} catch ( PluginException $refused ) {
			return $this->discard_error( $refused );
		} finally {
			$lock->release();
		}
		return $this->respond( [ 'done' => $entry ], 200, true );
	}

	/**
	 * Reviews the discard of a binding whose private tables are on another database server or
	 * in another database: what it forgets, what stays, and a digest over all of it, with a
	 * review token for the confirmation as the review of an undo has one.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Review or refusal.
	 */
	public function database_discard_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = Decoded::string( $request->get_url_params()['id'] ?? null );
		try {
			$review = $this->container->database_changes()->discard_review( $id, get_current_user_id() );
		} catch ( PluginException $refused ) {
			return $this->discard_error( $refused );
		}
		return $this->reviewed_response( $review + self::discard_lacking(), $id, 'discard', false, true );
	}

	/**
	 * Forgets a database restore binding whose private tables are on another database
	 * server or in another database, confirmed as an undo is (confirmed_plan()): the
	 * acknowledgement, the typed site address, the digest and token of the review and the
	 * current user's WordPress password in the JSON body. Under the runner lock the service
	 * checks that the binding is still the reviewed one. Nothing is dropped; the answer names
	 * the tables that a database administrator removes by hand where they are.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error The discarded binding, or a refusal.
	 */
	public function discard_database( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$review = $this->confirmed_plan( $request, 'discard', true );
		if ( $review instanceof \WP_Error ) {
			return $review;
		}
		[ $id, $digest ] = $review;
		$lock            = $this->container->runner_lock();
		if ( ! $lock->acquire() ) {
			return $this->error( 'database_discard_busy', 409 );
		}
		try {
			$binding = $this->container->database_changes()->discard( $id, get_current_user_id(), 'rest', $digest );
		} catch ( PluginException $refused ) {
			return $this->discard_error( $refused );
		} finally {
			$lock->release();
		}
		return $this->respond( [ 'discarded' => $binding ], 200, true );
	}

	/**
	 * Answers a refused or failed review or discard of a database binding with what is the case.
	 * The discard has no job of its own: no answer points to the log of a job that does not
	 * exist, and a database failure names the log of the job that holds the binding, where the
	 * service wrote it. A failure that the service does not name is unexpected, and its answer
	 * says that nothing recorded it.
	 *
	 * @param PluginException $refused Refusal or failure.
	 * @return \WP_Error Error.
	 */
	private function discard_error( PluginException $refused ): \WP_Error {
		$code = JobError::from_throwable( $refused )->code;
		if ( $refused instanceof JobConflict && in_array( $code, self::STORED_JOB_CODES, true ) ) {
			// A stored job that cannot be read is answered with the texts that name it.
			return $this->conflict( $refused );
		}
		return match ( true ) {
			in_array( $code, DatabaseChanges::DISCARD_REFUSALS, true ) => $this->error( $code, 409 ),
			in_array( $code, DatabaseChanges::DISCARD_FAILURES, true ) => $this->error( $code, 500 ),
			default => $this->error( 'database_discard_unexpected', 500 ),
		};
	}

	/**
	 * Previews the live destinations of a staged restore.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Plan or refusal.
	 */
	public function apply_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->live_preview( $request, false );
	}

	/**
	 * Previews reversing the changes a previous apply made.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Plan or refusal.
	 */
	public function undo_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->live_preview( $request, true );
	}

	/**
	 * Builds a read-only plan. Only an applicable plan gets a proof of review bound to
	 * these operations, the authenticated session and the selected configuration scope.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param bool                                   $undo    Whether to inspect an undo.
	 * @return \WP_REST_Response|\WP_Error Plan or refusal.
	 */
	private function live_preview( \WP_REST_Request $request, bool $undo ): \WP_REST_Response|\WP_Error {
		$id             = Decoded::string( $request->get_url_params()['id'] ?? null );
		$include_config = $request->get_param( 'include_config' ) ?? false;
		if ( ! is_bool( $include_config ) || ( $undo && $include_config ) ) {
			return $this->error( 'invalid_config_choice', 400 );
		}
		$plan_job = $request->get_param( 'plan_job' );
		$offset   = $request->get_param( 'offset' ) ?? 0;
		if ( ( null !== $plan_job && ( ! is_string( $plan_job ) || 1 !== preg_match( JobStore::ID_PATTERN, $plan_job ) ) ) || ! is_int( $offset ) || $offset < 0 || ( $offset > 0 && null === $plan_job ) ) {
			return $this->error( 'invalid_plan_page', 400 );
		}
		try {
			$plan = $this->container->file_changes()->request_preview( $id, $undo, $include_config, $plan_job, $offset );
		} catch ( PluginException $refused ) {
			return $this->file_error( $refused );
		}
		if ( $plan instanceof Job ) {
			Cron::chain( $this->container );
			return $this->respond( [ 'job' => $this->job_summary( $plan ) ], 202, true );
		}
		return $this->reviewed_response( $plan, $id, $undo ? 'undo' : 'apply', $include_config, false );
	}

	/**
	 * Provides a confirmation token only for an applicable plan this user may write.
	 *
	 * @param LiveReview $plan Inspected plan.
	 * @param string     $id Source restore or prior apply job.
	 * @param string     $operation What a confirmation does: apply, undo, or for a database binding discard.
	 * @param bool       $include_config Whether the file review includes wp-config.php.
	 * @param bool       $database Whether the review concerns database tables.
	 * @return \WP_REST_Response Reviewed plan.
	 */
	private function reviewed_response( array $plan, string $id, string $operation, bool $include_config, bool $database ): \WP_REST_Response {
		$plan['site_url']      = home_url();
		$plan['write_allowed'] = $database ? self::database_writes_allowed() : self::live_writes_allowed();
		$plan['review_token']  = $plan['applicable'] && $plan['write_allowed'] ? wp_create_nonce( self::review_action( $operation, $id, $include_config, $plan['digest'], $plan['plan_job'] ?? null, $database ) ) : null;
		// A job that a confirmation of this review starts is created at this time or later: the
		// page looks for it by its type, the review's digest and this time when the answer to the
		// confirmation is lost.
		$plan['reviewed_at'] = time();
		$response            = $this->respond( $database ? self::utf8( $plan ) : $plan, 200, true );
		// The control with which this browser passes the maintenance of the job that a confirmation
		// of this review starts: set before the confirmation is sent, so that an answer to the
		// confirmation that is lost does not take it along (control()). A discard starts no job.
		$control = null === $plan['review_token'] || 'discard' === $operation ? null : $this->review_control();
		return null === $control ? $response : self::controlled( $response, $control );
	}

	/**
	 * The control that a review sets as the browser's cookie: the control of the login session
	 * whose cookies authenticated the request (session_control()), the same for every review and
	 * every confirmation of the session, so that no answer of the session, also one that arrives
	 * late, contradicts another. None for a client without a login session; none where the cookie
	 * that the request presents is another value and the control of the job that is queued or
	 * running, which the browser would lose: the control of a login session before this one, or
	 * the token that a confirmation made for its client; and none where the jobs cannot be read.
	 *
	 * @return string|null The control, or null where the review sets none.
	 */
	private function review_control(): ?string {
		$control   = $this->session_control();
		$presented = self::presented_control();
		if ( null === $control || null === $presented || hash_equals( $control, $presented ) ) {
			return $control;
		}
		try {
			return $this->controls_job_at_work( $presented ) ? null : $control;
		} catch ( PluginException ) {
			return null;
		}
	}

	/**
	 * Whether a cookie that a request presents is the control of the job that is queued or
	 * running: the job's maintenance grant is the cookie's hash, as the gate compares it
	 * (FileMaintenanceGate::admitted()). There is one such job at most: a job is created only
	 * where none is (JobStore::create()).
	 *
	 * @param string $presented The request's control cookie.
	 * @return bool Whether it is.
	 * @throws PluginException If the jobs cannot be read.
	 */
	private function controls_job_at_work( string $presented ): bool {
		$grant = $this->container->jobs()->active()?->data['maintenance_grant'] ?? null;
		return is_string( $grant ) && '' !== $grant && hash_equals( $grant, hash( 'sha256', $presented ) );
	}

	/**
	 * The control cookie that this request presents, as the browser holds it: the control of a
	 * login session, or the token of a job.
	 *
	 * @return string|null Its value, or null for none.
	 */
	private static function presented_control(): ?string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared: with the session's control (hash_equals()), or by its hash with a job's grant (controls_job_at_work()).
		$cookie = $_COOKIE['bfr_file_control'] ?? null;
		return is_string( $cookie ) ? $cookie : null;
	}

	/**
	 * The control of the login session whose cookies authenticated this request (SessionControl):
	 * derived from the key material of the plugin's secret store, the user and the session's
	 * token, so that it is the same for every request of the session and of no other. Null for a
	 * request without such a session: one that an application password authenticated, whatever
	 * cookies its client keeps from a login before, and one whose logged-in cookie names no live
	 * session of the user, as where something other than that cookie authenticated it. Such a
	 * client gets its job's token in the answer to its confirmation.
	 *
	 * @return string|null The control, or null.
	 */
	private function session_control(): ?string {
		$user = get_current_user_id();
		if ( $user < 1 || null !== rest_get_authenticated_app_password() ) {
			return null;
		}
		$session = wp_get_session_token();
		if ( '' === $session || ! \WP_Session_Tokens::get_instance( $user )->verify( $session ) ) {
			return null;
		}
		return SessionControl::derive( $this->container->key_material(), SessionControl::LABEL, $user, $session );
	}

	/**
	 * The control of the job that a confirmation starts, which the job's maintenance admits to the
	 * job's routes (FileMaintenanceGate::admitted()). Where the answer can set a cookie, it is the
	 * control of the login session whose cookies authenticated the confirmation, whether or not
	 * the request presents it, and the answer sets it as the cookie again. Where output has begun
	 * already (headers_sent()), so that no cookie can be sent, it is the session's control only
	 * where the request presents it, compared in constant time with the value derived for this
	 * session: the browser holds it already, from an answer of the session. Otherwise, and for a
	 * client without a login session, it is a new token of the job, which only the answer to this
	 * confirmation carries, as control_token: with the session's control and no cookie, nobody
	 * would hold the control of the job; with a token in every case, the browser whose review
	 * did set the cookie would be shut out of its own job. The session's control goes into no
	 * body of an answer, no URL and no log.
	 *
	 * @return array{string, bool} The control, and whether it is the control of the login session.
	 */
	private function control(): array {
		$session = $this->session_control();
		if ( null !== $session && headers_sent() ) {
			$presented = self::presented_control();
			$session   = null !== $presented && hash_equals( $session, $presented ) ? $session : null;
		}
		return null === $session ? [ bin2hex( $this->container->random()->bytes( 32 ) ), false ] : [ $session, true ];
	}

	/**
	 * Data from a database as the REST API answers it. A name that is not UTF-8, such as that of
	 * a database which a connection in latin1 reports, has U+FFFD in place of each byte that is
	 * not part of a valid sequence, as the snapshot routes answer names; the review's digest is
	 * that of the bytes.
	 *
	 * @param array<string, mixed> $data Answer.
	 * @return array<string, mixed> The answer in UTF-8.
	 */
	private static function utf8( array $data ): array {
		array_walk_recursive(
			$data,
			static function ( mixed &$value ): void {
				if ( is_string( $value ) ) {
					$value = SnapshotBrowser::text( $value );
				}
			}
		);
		return $data;
	}

	/**
	 * Queues the reviewed file changes for a staged restore.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error New job or refusal.
	 */
	public function apply_files( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->start_live_change( $request, false );
	}

	/**
	 * Queues undo for one apply job.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error New job or refusal.
	 */
	public function undo_files( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		return $this->start_live_change( $request, true );
	}

	/**
	 * Re-authenticates the administrator and checks the reviewed plan. Sensitive values
	 * must come in the JSON body. The job only receives its source and plan digest.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param bool                                   $undo    Whether to undo changes.
	 * @return \WP_REST_Response|\WP_Error New job or refusal.
	 */
	private function start_live_change( \WP_REST_Request $request, bool $undo ): \WP_REST_Response|\WP_Error {
		$review = $this->confirmed_plan( $request, $undo ? 'undo' : 'apply', false );
		if ( $review instanceof \WP_Error ) {
			return $review;
		}
		[ $id, $digest, $include_config, $plan_job ] = $review;
		[ $control, $session ]                       = $this->control();
		$hash                                        = hash( 'sha256', $control );
		try {
			$service = $this->container->file_changes();
			$job     = $undo ? $service->start_undo( $id, $digest, $hash, $plan_job, get_current_user_id() ) : $service->start_apply( $id, $include_config, $digest, $hash, $plan_job, get_current_user_id() );
		} catch ( PluginException $refused ) {
			return $this->file_error( $refused );
		}
		Cron::chain( $this->container );
		return self::controlled( $this->respond( self::started( $this->job_summary( $job ), $control, $session ), 201, true ), $control );
	}

	/**
	 * Checks an explicit JSON-body confirmation against the signed review and the current user:
	 * the acknowledgement and the typed site address, the digest and the review token, which binds
	 * the review to this session, the site, the operation and the job, and last the WordPress
	 * password through the one throttled check.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $operation What the confirmation does: apply, undo, or for a database binding discard.
	 * @param bool                                   $database Whether the operation changes database tables or their binding.
	 * @return array{string, string, bool, string|null}|\WP_Error Source, digest, configuration scope and background plan, or refusal.
	 */
	private function confirmed_plan( \WP_REST_Request $request, string $operation, bool $database ): array|\WP_Error {
		$id   = Decoded::string( $request->get_url_params()['id'] ?? null );
		$body = $request->get_json_params();
		if ( true !== ( $body['reviewed'] ?? null ) || home_url() !== ( $body['site_url'] ?? null ) ) {
			return $this->error( 'live_confirmation', 400 );
		}
		$include_config = $body['include_config'] ?? false;
		$digest         = $body['digest'] ?? null;
		$token          = $body['review_token'] ?? null;
		$plan_job       = $body['plan_job'] ?? null;
		$changed        = 'discard' === $operation ? 'database_discard_changed' : ( $database ? 'database_exchange_changed' : 'live_plan_changed' );
		if ( null !== $plan_job && ( $database || ! is_string( $plan_job ) || 1 !== preg_match( JobStore::ID_PATTERN, $plan_job ) ) ) {
			return $this->error( $changed, 409 );
		}
		if ( ! is_bool( $include_config ) || ( ( 'apply' !== $operation || $database ) && $include_config ) || ! is_string( $digest ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $digest ) || ! is_string( $token ) || false === wp_verify_nonce( $token, self::review_action( $operation, $id, $include_config, $digest, $plan_job, $database ) ) ) {
			return $this->error( $changed, 409 );
		}
		$refusal = $this->password_refusal( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}
		return [ $id, $digest, $include_config, $plan_job ];
	}

	/**
	 * Binds a preview to the site, operation, originating job, file scope and inspected data.
	 *
	 * @param string      $operation apply, undo, or for a database binding discard.
	 * @param string      $id      Source job.
	 * @param bool        $include_config Include wp-config.php.
	 * @param string      $digest  Fingerprint of the inspected changes.
	 * @param string|null $plan_job Reviewed background plan, if the selection needed one.
	 * @param bool        $database Whether the review concerns database tables or their binding.
	 * @return string WordPress nonce action.
	 */
	private static function review_action( string $operation, string $id, bool $include_config, string $digest, ?string $plan_job, bool $database ): string {
		return implode( '|', [ 'backups_for_restic_live', home_url(), $database ? 'tables' : 'files', $operation, $id, $include_config ? 'with-config' : 'default', $digest, $plan_job ?? '' ] );
	}

	/**
	 * Reports a refused database review or confirmation without returning details from an
	 * exception.
	 *
	 * @param InvalidArgument|JobConflict $refused Reason.
	 * @return \WP_Error Error.
	 */
	private function plan_error( InvalidArgument|JobConflict $refused ): \WP_Error {
		if ( $refused instanceof JobConflict ) {
			return $this->conflict( $refused );
		}
		return $this->error( 'database_review_required', 400 );
	}

	/**
	 * Answers a review or confirmation of a database apply or undo that failed, as the routes of
	 * a discard answer a failure (discard_error()): with 500 and the code that names what
	 * happened, where the failure carries one with texts of its own (JobError), such as
	 * `database_binding_unasked`, the refusals of the importer's session, a record of the
	 * approving account that cannot be read, or `database_exchange_foreign`, for which the page
	 * offers the discard of the binding. Any other failure is `database_review_failed`, whose
	 * texts say that nothing recorded it: a review has no job and no log. So is
	 * `database_restore_busy`, which on this path means that the database connection could not
	 * be opened again, and whose texts tell of a job that tried again. Until 2026-11-28 these
	 * failures left the route as a database failure without a code, with the texts of a failed
	 * backup, "The log of the job contains the database error", or as the code of their class,
	 * `repository_damaged` for a staged manifest that could not be read and `environment` for the
	 * private directory, which named a repository check or a backup. A staged dump that names a
	 * table which the plugin does not restore (`database_restore_name`) is answered with texts of
	 * a review (refused_name()). A server older than the oldest releases that the exchange runs on
	 * (`database_server_unsupported`) is a refusal, 409, whose texts name the version that the
	 * server reports.
	 *
	 * @param PluginException $failure Failure of the review or of the service under it.
	 * @return \WP_Error Error.
	 */
	private function database_failure( PluginException $failure ): \WP_Error {
		$code = JobError::from_throwable( $failure )->code;
		$own  = $code === ( $failure->context()['code'] ?? null ) && 'database_restore_busy' !== $code;
		if ( 'database_restore_name' === $code ) {
			return $this->refused_name( $failure->context()['table'] ?? null );
		}
		if ( 'database_server_unsupported' === $code ) {
			$texts = Messages::unsupported_server( Decoded::string( $failure->context()['server'] ?? null ) );
			return new \WP_Error(
				'backups_for_restic_' . $code,
				$texts['message'],
				[
					'status' => 409,
					'hint'   => $texts['hint'],
				]
			);
		}
		return $this->error( $own ? $code : 'database_review_failed', 500 );
	}

	/**
	 * The answer of a review or confirmation of a database apply whose staged dump names a table
	 * or view that the plugin does not restore (`database_restore_name`). The texts of that code
	 * are those of the rehearsal's job, whose log names the table; a review has neither a job nor
	 * a log, so this answer names the table itself, escaped as the manifest's check gives it, and
	 * says what changed since the rehearsal, which found no such name. Until 2026-11-29 it said
	 * that the job log named the table.
	 *
	 * @param mixed $table The name in double quotes with what does not print escaped, as the manifest's check gives it.
	 * @return \WP_Error Error.
	 */
	private function refused_name( mixed $table ): \WP_Error {
		if ( is_string( $table ) ) {
			/* translators: %s: name of a database table in double quotes, with what does not print escaped, such as "wp_po\u202ests". */
			$message = sprintf( __( 'The staged database dump of this restore has a table or view named %s, with a character that does not print as itself or with a dot, a slash or a backslash, so the plugin does not import it.', 'backups-for-restic' ), $table );
		} else {
			$message = __( 'The staged database dump of this restore has a table or view whose name has a character that does not print as itself, or a dot, a slash or a backslash, so the plugin does not import it.', 'backups-for-restic' );
		}
		return new \WP_Error(
			'backups_for_restic_database_restore_name',
			$message,
			[
				'status' => 500,
				'hint'   => __( 'Nothing was changed, and nothing recorded this: a review has no job and no log. The rehearsal of this restore found no such name, so its staged files changed since, or this version of the plugin refuses a name that the version of the rehearsal took. Restore the snapshot to staging again and rehearse its database. If the site needs that table, restore the database by hand with the command-line client, as the recovery guide describes; otherwise rename the table on the site, or leave it out of the backup in the database settings, so that later backups can be restored here.', 'backups-for-restic' ),
			]
		);
	}

	/**
	 * Reports a refused or failed file preview or confirmation without returning filesystem
	 * details from an exception. A file that changed after the review asks for a new preview;
	 * a refusal with a code of its own keeps it; a private record of the restore or apply that
	 * cannot be read or written is a failure of its own (`live_plan_failed`), not a backup that
	 * this server cannot run.
	 *
	 * @param PluginException $refused Reason.
	 * @return \WP_Error Error.
	 */
	private function file_error( PluginException $refused ): \WP_Error {
		[ $code, $status ] = self::file_refusal( $refused );
		return $refused instanceof JobConflict && in_array( $code, self::STORED_JOB_CODES, true ) ? $this->conflict( $refused ) : $this->error( $code, $status );
	}

	/**
	 * The code and status with which the file routes answer a refused or failed file preview or
	 * confirmation (file_error()). WP-CLI prints the texts of the same code (texts()).
	 *
	 * @param PluginException $refused Reason.
	 * @return array{0: string, 1: int} Code and HTTP status.
	 */
	public static function file_refusal( PluginException $refused ): array {
		$code = JobError::from_throwable( $refused )->code;
		if ( 'file_changed_after_review' === $code ) {
			return [ 'live_plan_changed', 409 ];
		}
		if ( $refused instanceof JobConflict ) {
			return [ in_array( $code, [ 'file_space', 'file_writes_refused', 'undo_nothing_to_revert', 'undo_unavailable', 'undo_records_unreadable', 'file_preview_expired', ...self::STORED_JOB_CODES ], true ) ? $code : 'live_plan_conflict', 409 ];
		}
		if ( $refused instanceof InvalidArgument ) {
			return [ in_array( $code, [ 'protected_path_invalid', 'file_staging_gone' ], true ) ? $code : 'live_plan_unavailable', 400 ];
		}
		return [ 'live_plan_failed', 500 ];
	}

	/**
	 * What GET /restores answers.
	 *
	 * @return array{restores: list<array<string, bool|int|string|null>>, removing: int, expiry_hours: int} The list, the number of directories on their way out, and the setting.
	 */
	private function staged(): array {
		$hours   = $this->container->settings()->int( 'restore.staging_expiry_hours' );
		$staging = $this->container->staging();
		return [
			'restores'     => array_map( static fn ( StagedRestore $restore ): array => $restore->to_array(), $staging->listing( $hours ) ),
			'removing'     => $staging->removing( $hours ),
			'expiry_hours' => $hours,
		];
	}

	/**
	 * Settings, with which fields wp-config.php sets and whether secrets exist.
	 *
	 * @return \WP_REST_Response Response.
	 */
	public function settings(): \WP_REST_Response {
		$settings = $this->container->settings();
		$secrets  = [];
		foreach ( [ SecretName::RepositoryPassword, SecretName::RestPassword ] as $name ) {
			try {
				$set = null !== $this->container->secrets()->get( $name );
			} catch ( PluginException ) {
				$set = false;
			}
			$secrets[ $name->value ] = [
				'set'        => $set,
				'overridden' => $this->container->secrets()->is_overridden( $name ),
			];
		}
		return $this->respond(
			[
				'values'      => $settings->to_array(),
				'overridden'  => $settings->overridden,
				'secrets'     => $secrets,
				'private_dir' => $this->container->private_dir()->path,
				'cache_bytes' => $this->container->cache()->size(),
				'kit_views'   => $this->kit_views(),
				'downloads'   => $this->download_grants(),
			]
		);
	}

	/**
	 * Saves settings from the settings page.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function update_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$values  = $request->get_param( 'values' );
		$changes = [];
		foreach ( is_array( $values ) ? $values : [] as $path => $value ) {
			$path = (string) $path;
			if ( ! Schema::editable( $path ) ) {
				return $this->error( 'not_editable', 400 );
			}
			$changes[ $path ] = $value;
		}
		try {
			$this->container->save_settings( $changes );
		} catch ( ValidationFailed $e ) {
			return $this->validation_error( $e );
		}
		return $this->settings();
	}

	/**
	 * Deletes the local cache; the next job rebuilds it from the repository. The runner lock is
	 * held from the check for jobs to the end of the deletion, so no tick can start in between
	 * and write to the cache while it is removed.
	 *
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function clear_cache(): \WP_REST_Response|\WP_Error {
		$lock = $this->container->runner_lock();
		if ( ! $lock->acquire() ) {
			return $this->error( 'job_conflict', 409 );
		}
		try {
			if ( null !== $this->container->jobs()->active() ) {
				return $this->error( 'job_conflict', 409 );
			}
			$this->container->cache()->clear();
		} finally {
			$lock->release();
		}
		return $this->respond( [ 'cache_bytes' => $this->container->cache()->size() ] );
	}

	/**
	 * Tests a repository server without saving anything.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function test_repository( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$report = $this->run_test( $request );
		return $report instanceof \WP_Error ? $report : $this->respond( [ 'report' => $report->to_array() ] );
	}

	/**
	 * Tests and saves a repository server.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function save_repository( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$report = $this->run_test( $request );
		if ( $report instanceof \WP_Error ) {
			return $report;
		}
		try {
			// The certificate the test just used becomes the saved server's with the server, under
			// the same lock, and is put back as it was should the save fail: a saved server
			// never has a certificate that is not its own. Nor does a server that wp-config.php
			// names get the certificate of another address that was tested.
			$this->setup()->save_server( self::text( $request, 'server' ), $report, self::text( $request, 'username' ), $this->secret_param( $request, 'password' ), fn ( string $url ): \Closure => $this->keep_candidate_ca( $request, $url === $report->url ) );
		} catch ( JobConflict $conflict ) {
			return $this->conflict( $conflict );
		} catch ( ValidationFailed $e ) {
			return $this->validation_error( $e );
		} catch ( InvalidArgument $e ) {
			return $this->server_error( $e );
		} catch ( PluginException $e ) {
			// The REST password did not survive being stored.
			return $this->error( JobError::from_throwable( $e )->code, 500 );
		}
		$this->container->refresh();
		delete_transient( 'backups_for_restic_snapshots' );
		return $this->respond( [ 'report' => $report->to_array() ] );
	}

	/**
	 * The CA certificate a request to test or save a server brings along, for an own server
	 * with a certificate of its own authority.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return string|\WP_Error|null PEM text, null if the request brings none, or the error for one that is no certificate.
	 */
	private function candidate_ca( \WP_REST_Request $request ): string|\WP_Error|null {
		$pem = trim( self::text( $request, 'ca_certificate' ) );
		if ( '' === $pem || 'rest-server' !== self::text( $request, 'server' ) ) {
			return null;
		}
		return $this->certificate( $pem );
	}

	/**
	 * A CA certificate as it is to be used and stored: its certificate blocks alone, each read
	 * by OpenSSL (Connection\CaCertificate). Before 2026-12-07 a text was taken whose first
	 * certificate OpenSSL could read, whatever stood around it, a private key included.
	 *
	 * @param string $pem Text as given.
	 * @return string|\WP_Error The certificate blocks, or the refusal, which names what the text holds and never a part of it.
	 */
	private function certificate( string $pem ): string|\WP_Error {
		try {
			return implode( '', CaCertificate::certificates( $pem ) );
		} catch ( InvalidArgument $refusal ) {
			$code = $refusal->context()['code'] ?? null;
			return $this->error( is_string( $code ) ? $code : 'invalid_certificate', 400 );
		}
	}

	/**
	 * While a server is being saved: stores the certificate the request brought as the
	 * server's, and removes a stored one for a server of the preset, which has a public
	 * certificate.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param bool                                   $tested  Whether the address the jobs will use is the one the request tested. With an
	 *                                                        address from wp-config.php it may not be; then the stored certificate
	 *                                                        belongs to that address and stays as it is.
	 * @return \Closure(): void What puts certificate and setting back as they were.
	 * @throws PluginException If the certificate cannot be written.
	 * @throws \Throwable Whatever else stopped the change, after the certificate was put back.
	 */
	private function keep_candidate_ca( \WP_REST_Request $request, bool $tested ): \Closure {
		if ( ! $tested ) {
			return static function (): void {};
		}
		$pem = $this->candidate_ca( $request );
		if ( is_string( $pem ) ) {
			return $this->change_ca( $pem );
		}
		if ( 'rest-server' !== self::text( $request, 'server' ) ) {
			return $this->change_ca( null );
		}
		return static function (): void {};
	}

	/**
	 * Updates the certificate file and its setting together, while the job store holds
	 * the configuration lock. A server save can undo this change if a later write fails.
	 *
	 * @param string|null $pem New certificate, or null to remove it.
	 * @return \Closure(): void Restores the previous file and setting.
	 * @throws StorageFailed If the certificate or setting cannot be changed.
	 * @throws \Throwable On a failed settings write, after restoring the previous certificate.
	 */
	private function change_ca( ?string $pem ): \Closure {
		$directory = $this->container->private_dir();
		$file      = $directory->path . '/ca.pem';
		$store     = $this->container->settings_store();
		$setting   = $store->load( true )->string( 'repository.ca_certificate' );
		$stored    = is_file( $file ) ? file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preserve the local file byte for byte during rollback.
		if ( false === $stored ) {
			StorageFailed::raise( 'The previous CA certificate could not be read.' );
		}
		$write = static function ( ?string $contents ) use ( $file ): void {
			if ( null !== $contents ) {
				Files::write_atomic( $file, $contents );
			} else {
				wp_delete_file( $file );
				if ( file_exists( $file ) || is_link( $file ) ) {
					StorageFailed::raise( 'The CA certificate could not be removed.' );
				}
			}
		};
		$write( $pem );
		try {
			$store->update( [ 'repository.ca_certificate' => null === $pem ? 'none' : 'uploaded' ] );
		} catch ( \Throwable $failure ) {
			$write( $stored );
			throw $failure;
		}
		return static function () use ( $write, $stored, $store, $setting ): void {
			$write( $stored );
			$store->update( [ 'repository.ca_certificate' => $setting ] );
		};
	}

	/**
	 * Creates a new repository and returns the recovery kit once.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function create_repository( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$refusal = $this->kit_refusal( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			// The answer is the recovery kit: what the kit needs has to be there before a repository exists.
			RecoveryKit::ca_certificate( $this->container );
			$this->setup()->create( $this->secret_param( $request, 'password' ) );
			$this->container->refresh();
			delete_transient( 'backups_for_restic_snapshots' );
			$kit = RecoveryKit::deliver( $this->container, 'create' );
		} catch ( JobConflict $conflict ) {
			return $this->conflict( $conflict );
		} catch ( PluginException $e ) {
			if ( 'password_too_short' === ( $e->context()['code'] ?? null ) ) {
				return $this->error( 'password_too_short', 400 );
			}
			return $this->kit_error( $e, 409 );
		}
		return $this->respond( [ 'recovery_kit' => $kit ], 201, true );
	}

	/**
	 * Connects to an existing repository; the key derivation runs as an unlock job.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function connect_repository( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$refusal = $this->kit_refusal( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			// The answer contains the recovery kit: what the kit needs has to be there first.
			RecoveryKit::ca_certificate( $this->container );
			$job = $this->setup()->connect( $this->secret_param( $request, 'password' ), time() );
		} catch ( JobConflict $conflict ) {
			return $this->conflict( $conflict );
		} catch ( InvalidArgument $refused ) {
			// A wp-config.php constant that fails its checks is answered as the job routes answer
			// it (JobType::refusal()): nothing was stored and no job was created.
			return 'constant_invalid' === ( $refused->context()['code'] ?? null ) ? $this->error( 'constant_invalid', 409 ) : $this->error( 'configuration', 400 );
		} catch ( PluginException $e ) {
			// The CA certificate is missing, or the repository password did not survive being stored.
			return $this->kit_error( $e, 500 );
		}
		$this->container->refresh();
		delete_transient( 'backups_for_restic_snapshots' );
		Cron::chain( $this->container );
		try {
			$kit = RecoveryKit::deliver( $this->container, 'connect' );
		} catch ( PluginException $e ) {
			return $this->kit_error( $e, 409 );
		}
		return $this->respond(
			[
				'job'          => $this->job_summary( $job ),
				'recovery_kit' => $kit,
			],
			201,
			true
		);
	}

	/**
	 * Stores a CA certificate for a self-hosted server with a self-signed certificate.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function upload_ca( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$pem = $this->certificate( self::text( $request, 'pem' ) );
		if ( $pem instanceof \WP_Error ) {
			return $pem;
		}
		return $this->save_ca( $pem );
	}

	/**
	 * Removes the CA certificate.
	 *
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function delete_ca(): \WP_REST_Response|\WP_Error {
		return $this->save_ca( null );
	}

	/**
	 * Changes the configured trust bundle between jobs, under the same lock as a server save.
	 *
	 * @param string|null $pem Certificate, or null for the public authorities.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	private function save_ca( ?string $pem ): \WP_REST_Response|\WP_Error {
		try {
			$this->container->jobs()->while_idle( fn () => $this->change_ca( $pem ) );
		} catch ( JobConflict $conflict ) {
			return $this->conflict( $conflict );
		}
		$this->container->refresh();
		return $this->respond( [ 'ca_certificate' => null === $pem ? 'none' : 'uploaded' ] );
	}

	/**
	 * Finishes the wizard once the recovery kit is acknowledged.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function complete_setup( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! self::flag( $request, 'recovery_kit_acknowledged' ) ) {
			return $this->error( 'recovery_kit_not_acknowledged', 400 );
		}
		if ( null === $this->container->access()->open_cached() ) {
			return $this->error( 'configuration', 409 );
		}
		// The wizard's script stops at a critical finding of the Doctor; a request must not get past it either.
		if ( Doctor::blocked( $this->container->doctor() ) ) {
			return $this->error( 'environment_blocked', 409 );
		}
		$this->container->settings_store()->update(
			[
				'setup.completed'                    => true,
				'setup.recovery_kit_acknowledged_at' => gmdate( 'c' ),
			]
		);
		$this->container->refresh();
		return $this->respond( [ 'setup_completed' => true ] );
	}

	/**
	 * Shows the recovery kit after the administrator re-enters their password.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error Response.
	 */
	public function recovery_kit( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$refusal = $this->password_refusal( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			$kit = RecoveryKit::deliver( $this->container, 'settings' );
		} catch ( PluginException $e ) {
			return $this->kit_error( $e, 409 );
		}
		return $this->respond( [ 'recovery_kit' => $kit ], 200, true );
	}

	/**
	 * The latest deliveries of the recovery kit, for the Settings tab.
	 *
	 * @return list<array{at: int, login: string, via: string}> Newest first.
	 */
	private function kit_views(): array {
		$views = [];
		foreach ( Decoded::arrays( $this->container->state()->get( 'recovery_kit' )['views'] ?? null ) as $view ) {
			$views[] = [
				'at'    => Decoded::int( $view['at'] ?? null ),
				'login' => Decoded::string( $view['login'] ?? null ),
				'via'   => Decoded::string( $view['via'] ?? null ),
			];
		}
		return array_slice( $views, 0, 5 );
	}

	/**
	 * The latest grants to download restored files and archives, for the Settings tab next to
	 * the deliveries of the recovery kit.
	 *
	 * @return list<array{at: int, login: string, job: string, kind: string, path: string}> Newest first.
	 */
	private function download_grants(): array {
		$grants = [];
		foreach ( Decoded::arrays( $this->container->state()->get( Downloads::AUDIT )['grants'] ?? null ) as $grant ) {
			$grants[] = [
				'at'    => Decoded::int( $grant['at'] ?? null ),
				'login' => Decoded::string( $grant['login'] ?? null ),
				'job'   => Decoded::string( $grant['job'] ?? null ),
				'kind'  => Decoded::string( $grant['kind'] ?? null ),
				'path'  => Decoded::string( $grant['path'] ?? null ),
			];
		}
		return array_slice( $grants, 0, 5 );
	}

	/**
	 * The error for a recovery kit that cannot be complete, or for another failure on the way
	 * to it.
	 *
	 * @param PluginException $failure Failure.
	 * @param int             $status  HTTP status of any other failure.
	 * @return \WP_Error Error.
	 */
	private function kit_error( PluginException $failure, int $status ): \WP_Error {
		$code = $failure->context()['code'] ?? null;
		if ( 'ca_certificate_missing' === $code || 'ca_certificate_not_only' === $code ) {
			return $this->error( $code, 409 );
		}
		return $this->error( JobError::from_throwable( $failure )->code, $status );
	}

	/**
	 * Checks the WordPress password of the current user, as proof that the administrator is
	 * present and not only a session of theirs. Every route that asks for the password asks
	 * here (docs/03-security-and-threat-model.md §5.5). The password is taken from the JSON
	 * body only, never from the address, which access logs keep. Wrong passwords are counted
	 * per user; after too many the password is not checked for a while (PasswordConfirmation).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_Error|null Null if the password is right, otherwise the refusal.
	 */
	private function password_refusal( \WP_REST_Request $request ): ?\WP_Error {
		$checker = new PasswordConfirmation( new ConfirmationThrottle( $this->container->state(), $this->container->clock() ) );
		$refusal = $checker->check( $request->get_json_params()['user_password'] ?? null );
		if ( null === $refusal ) {
			return null;
		}
		if ( 'user_password_throttled' !== $refusal['code'] ) {
			return $this->error( 'wrong_user_password', 403 );
		}
		$texts = Messages::password_throttled( $refusal['wait'] );
		return new \WP_Error(
			'backups_for_restic_user_password_throttled',
			$texts['message'],
			[
				'status'      => 429,
				'hint'        => $texts['hint'],
				'retry_after' => $refusal['wait'],
			]
		);
	}

	/**
	 * Whether a request may get the recovery kit as part of its answer: freely during the
	 * setup, when the wizard shows the kit once; after it only with the WordPress password, as
	 * for the recovery kit route (docs/03-security-and-threat-model.md §5.5).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_Error|null Null if allowed, otherwise the refusal.
	 */
	private function kit_refusal( \WP_REST_Request $request ): ?\WP_Error {
		return $this->container->settings()->bool( 'setup.completed' ) ? $this->password_refusal( $request ) : null;
	}

	/**
	 * Runs the connection test from request parameters. Without a password in the request the
	 * stored one is used, but only for the server and user name it is stored for; for any
	 * other the request is refused before anything is sent.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \BackupsForRestic\Connection\ConnectionReport|\WP_Error Report or error.
	 */
	private function run_test( \WP_REST_Request $request ): \BackupsForRestic\Connection\ConnectionReport|\WP_Error {
		$server   = self::text( $request, 'server' );
		$url      = self::text( $request, 'url' );
		$username = self::text( $request, 'username' );
		$pem      = $this->candidate_ca( $request );
		if ( $pem instanceof \WP_Error ) {
			return $pem;
		}
		// A certificate that comes with the request is used for this test only, from a
		// file of its own in the private directory. A server of the preset is tested against the public authorities,
		// whatever certificate is stored for the server that was saved before.
		$file = null;
		$http = null;
		try {
			if ( is_string( $pem ) ) {
				// In the private directory like every file the plugin writes; a certificate is
				// no secret, and the name is of this request alone.
				$directory = $this->container->private_dir();
				try {
					$directory->ensure();
					$file = $directory->subdirectory( 'tmp' ) . '/ca-' . bin2hex( $this->container->random()->bytes( 8 ) ) . '.pem';
					Files::write_atomic( $file, $pem );
				} catch ( PluginException $e ) {
					return $this->error( JobError::from_throwable( $e )->code, 500 );
				}
			}
			if ( null !== $file || 'rest-server' !== $server ) {
				$http = new WpHttpClient( $this->container->settings()->int( 'advanced.upload_timeout_seconds' ), $file );
			}
			$password = $this->setup()->rest_password( $server, $url, $username, $this->secret_param( $request, 'password' ) );
			return $this->container->tester( $http )->test( $server, $url, $username, $password );
		} catch ( InvalidArgument $e ) {
			return $this->server_error( $e );
		} catch ( PluginException $e ) {
			return $this->error( JobError::from_throwable( $e )->code, 502 );
		} finally {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * The error for a server that a request names and the core refused: a missing REST
	 * password, or an address that breaks the rules.
	 *
	 * @param InvalidArgument $refusal Refusal with its code.
	 * @return \WP_Error Error.
	 */
	private function server_error( InvalidArgument $refusal ): \WP_Error {
		if ( 'password_required' === ( $refusal->context()['code'] ?? null ) ) {
			return $this->error( 'password_required', 400 );
		}
		return new \WP_Error(
			'backups_for_restic_invalid_url',
			Messages::validation( $refusal->context() ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * The wizard's setup service.
	 *
	 * @return Setup Setup.
	 */
	private function setup(): Setup {
		return new Setup(
			$this->container->settings_store(),
			$this->container->secrets(),
			function () {
				$this->container->refresh();
				return $this->container->access();
			},
			$this->container->random(),
			$this->container->identity(),
			$this->container->repository_record(),
			$this->container->jobs()
		);
	}

	/**
	 * A text request parameter.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $name    Parameter.
	 * @return string Value, or an empty string.
	 */
	private static function text( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * A boolean request parameter: true, 1, "1", "true", "yes" or "on".
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $name    Parameter.
	 * @return bool Value.
	 */
	private static function flag( \WP_REST_Request $request, string $name ): bool {
		$value = $request->get_param( $name );
		return true === filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * A secret request parameter.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $name    Parameter.
	 * @return Secret|null Secret, or null if missing or empty.
	 */
	private function secret_param( \WP_REST_Request $request, string $name ): ?Secret {
		$value = $request->get_param( $name );
		return is_string( $value ) && '' !== $value ? new Secret( $value ) : null;
	}

	/**
	 * A job as the UI needs it: no lease and no step data.
	 *
	 * @param Job $job Job.
	 * @return array<string, mixed> Fields.
	 */
	private function job_summary( Job $job ): array {
		$database = in_array( $job->type, [ JobType::DatabaseApply, JobType::DatabaseUndo ], true );
		$error    = null;
		if ( null !== $job->error ) {
			$error = [ 'code' => $job->error->code ] + Messages::job_failure( $job );
		}
		return [
			'id'               => $job->id,
			'type'             => $job->type->value,
			'type_label'       => Messages::job_type( $job->type->value ),
			'trigger'          => $job->trigger,
			'state'            => $job->state->value,
			'state_label'      => Messages::state( $job->state->value ),
			'step'             => $job->step,
			'step_label'       => Messages::job_step( $job ),
			// For the page: waiting, with the site up, for a request that can run the exchange, or
			// in maintenance while it is on its way, which the page's next tick is where it holds
			// the job's control token.
			'exchange'         => DatabaseChanges::exchange( $job ),
			// For the page's advice on a database change: whether a request that the site sent to
			// itself arrived during the job (null where none did and none went missing), and
			// whether this request carries the job's control token, whose tab can run its exchange.
			'requests_itself'  => $database ? Cron::requests_itself( $this->container, DatabaseChanges::since( $job ) ) : null,
			'control'          => $database ? $this->container->controls( $job ) : null,
			'created_at'       => $job->created_at,
			'started_at'       => $job->started_at,
			'finished_at'      => $job->finished_at,
			'cancel_requested' => $job->cancel_requested,
			'ticks'            => $job->ticks,
			'progress'         => $job->progress,
			'result'           => $job->result,
			'warnings'         => $job->warnings,
			'error'            => $error,
			'user'             => self::job_user( $job ),
			'digest'           => self::job_digest( $job ),
		];
	}

	/**
	 * The digest that the confirmation of a live change carried, which its job records: a page
	 * whose answer to the confirmation was lost tells the job of that confirmation by it. Of the
	 * job's data the summary gives this and the user (job_user()), nothing else, such as the
	 * hash of a maintenance grant.
	 *
	 * @param Job $job Job.
	 * @return string|null SHA-256 in hex; null for a job that records none.
	 */
	private static function job_digest( Job $job ): ?string {
		$digest = $job->data['digest'] ?? null;
		return is_string( $digest ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/', $digest ) ? $digest : null;
	}

	/**
	 * Who started a job that records it: a restore, or a live change of files or the database
	 * that its administrator confirmed.
	 *
	 * @param Job $job Job.
	 * @return array{id: int, login: string}|null User ID and login, '' for a deleted account; null if the job records none.
	 */
	private static function job_user( Job $job ): ?array {
		$id = $job->data['user'] ?? null;
		if ( ! is_int( $id ) || $id < 1 ) {
			return null;
		}
		$user = get_userdata( $id );
		return [
			'id'    => $id,
			'login' => $user instanceof \WP_User ? $user->user_login : '',
		];
	}

	/**
	 * A JSON response with explicit cache policy.
	 *
	 * @param array<string, mixed> $data      Data.
	 * @param int                  $status    HTTP status.
	 * @param bool                 $sensitive Whether the response carries credentials or a temporary grant.
	 * @return \WP_REST_Response Response.
	 */
	private function respond( array $data, int $status = 200, bool $sensitive = false ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', $sensitive ? 'no-store' : 'no-cache' );
		return $response;
	}

	/**
	 * The answer to a refused request: its code with the code's texts, and for a stored job
	 * that cannot be read (JobStore::refuse_unreadable()) the texts that name that job, with
	 * its ID as `job`. Where another job is active and is a database apply or undo at its
	 * exchange, which may wait for minutes, the texts say what it is and what it waits for
	 * (Messages::job_conflict()).
	 *
	 * @param JobConflict $conflict Refusal.
	 * @return \WP_Error Error.
	 */
	private function conflict( JobConflict $conflict ): \WP_Error {
		$code = JobError::from_throwable( $conflict )->code;
		$job  = $conflict->context()['job'] ?? null;
		if ( in_array( $code, self::STORED_JOB_CODES, true ) && is_string( $job ) ) {
			return $this->stored_job_error( $code, $job );
		}
		if ( 'job_conflict' !== $code || ! is_string( $job ) ) {
			return $this->error( $code, 409 );
		}
		$texts = Messages::job_conflict( $this->container->jobs()->get( $job ) );
		return new \WP_Error(
			'backups_for_restic_job_conflict',
			$texts['message'],
			[
				'status' => 409,
				'hint'   => $texts['hint'],
			]
		);
	}

	/**
	 * The answer for a job ID that JobStore::get() does not load: 404 `not_found` where no job
	 * has it, and the refusal of a stored job that cannot be read where its document is there
	 * or cannot be ruled out (JobStore::has_document()), so that every route says of that job
	 * what the refusal of a new job says.
	 *
	 * @param string $id Job ID of the request.
	 * @return \WP_Error Error.
	 */
	private function missing_job( string $id ): \WP_Error {
		$jobs = $this->container->jobs();
		return $jobs->has_document( $id ) ? $this->stored_job_error( $jobs->unreadable_code( $id ), $id ) : $this->error( 'not_found', 404 );
	}

	/**
	 * The 409 of a stored job that cannot be read, with texts that name it (Messages::stored_job())
	 * and its ID as `job`.
	 *
	 * @param string $code job_inaccessible or job_unreadable.
	 * @param string $id   Job ID.
	 * @return \WP_Error Error.
	 */
	private function stored_job_error( string $code, string $id ): \WP_Error {
		$texts = Messages::stored_job( $code, $id );
		return new \WP_Error(
			'backups_for_restic_' . $code,
			$texts['message'],
			[
				'status' => 409,
				'hint'   => $texts['hint'],
				'job'    => $id,
			]
		);
	}

	/**
	 * An error with a translated message and hint; one about a folder listing that did not fit
	 * into PHP's memory names the listing in its message (Messages::snapshot_error()).
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status.
	 * @param string $tree   ID of the tree that the error is about, or ''.
	 * @return \WP_Error Error.
	 */
	private function error( string $code, int $status, string $tree = '' ): \WP_Error {
		$texts = '' === $tree ? self::texts( $code ) : Messages::snapshot_error( $code, $tree );
		return new \WP_Error(
			'backups_for_restic_' . $code,
			$texts['message'],
			[
				'status' => $status,
				'hint'   => $texts['hint'],
			]
		);
	}

	/**
	 * The translated message and hint of a code that a route answers with: those of the routes
	 * themselves, and otherwise those of Messages::snapshot_error(). WP-CLI prints the same.
	 *
	 * @param string $code Error code.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function texts( string $code ): array {
		return match ( $code ) {
			'not_found'                     => [
				'message' => __( 'The job does not exist.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'not_an_undo'                   => [
				'message' => __( 'This job is not an undo of live file changes.', 'backups-for-restic' ),
				'hint'    => __( 'Only an undo keeps entries that it could not revert, and it lists them once it has ended.', 'backups-for-restic' ),
			],
			'undo_not_ended'                => [
				'message' => __( 'This undo has not ended yet.', 'backups-for-restic' ),
				'hint'    => __( 'The entries that it keeps are listed once it has ended.', 'backups-for-restic' ),
			],
			'kept_list_unavailable'         => [
				'message' => __( 'The list of the entries that this undo kept is not available.', 'backups-for-restic' ),
				'hint'    => __( 'The undo recorded what it did, and its result has the counts. The list of the entries it kept could not be sealed, or a part of it is missing or was changed since; if it could not be sealed, the job\'s log says why. Why that undo kept each entry is recorded nowhere else. While the recovery window of the apply lasts, a new undo preview shows what can be reverted now.', 'backups-for-restic' ),
			],
			'not_editable'                  => [
				'message' => __( 'This setting cannot be changed here.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_certificate'           => [
				'message' => __( 'This is not a valid PEM certificate.', 'backups-for-restic' ),
				'hint'    => __( 'Paste the certificate of the authority that signed the server\'s certificate: each block from -----BEGIN CERTIFICATE----- to -----END CERTIFICATE-----, at most 64 KiB.', 'backups-for-restic' ),
			],
			'certificate_private_key'       => [
				'message' => __( 'The text holds a private key, so it was not taken.', 'backups-for-restic' ),
				'hint'    => __( 'Paste only the certificate of the authority: each block from -----BEGIN CERTIFICATE----- to -----END CERTIFICATE-----. A private key belongs on the repository server alone.', 'backups-for-restic' ),
			],
			'certificate_not_only'          => [
				'message' => __( 'The text holds more than certificates, so it was not taken.', 'backups-for-restic' ),
				'hint'    => __( 'Remove blocks of other kinds, such as a certificate request or a public key, and any text outside the blocks, such as the attributes that openssl prints: only blocks from -----BEGIN CERTIFICATE----- to -----END CERTIFICATE----- may remain, with nothing but line breaks between them.', 'backups-for-restic' ),
			],
			'certificate_too_many'          => [
				/* translators: %d: number of certificates. */
				'message' => sprintf( __( 'The text holds more than %d certificates, so it was not taken.', 'backups-for-restic' ), CaCertificate::MAX_CERTIFICATES ),
				'hint'    => __( 'Paste the certificate of the authority that signed the server\'s certificate, and those of the authorities in between.', 'backups-for-restic' ),
			],
			'recovery_kit_not_acknowledged' => [
				'message' => __( 'Please confirm that you stored the recovery kit.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'wrong_user_password'           => [
				'message' => __( 'Your WordPress password was not correct.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_job_type'              => [
				'message' => __( 'Jobs can be of type backup, forget, prune, check or restore.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_snapshot'              => [
				'message' => __( 'A restore needs the full ID of a snapshot.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_plan_page'             => [
				'message' => __( 'This file preview page is invalid.', 'backups-for-restic' ),
				'hint'    => __( 'Open the preview again.', 'backups-for-restic' ),
			],
			'invalid_config_choice'         => [
				'message' => __( 'Choose whether to include wp-config.php.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'live_plan_unavailable'         => [
				'message' => __( 'A file change plan is unavailable for this job.', 'backups-for-restic' ),
				'hint'    => __( 'Check the source job and its expiry, then open the preview again.', 'backups-for-restic' ),
			],
			'live_plan_conflict'            => [
				'message' => __( 'The file change cannot start in the current state.', 'backups-for-restic' ),
				'hint'    => __( 'Wait for active work to finish and review a fresh preview.', 'backups-for-restic' ),
			],
			'live_plan_changed'             => [
				'message' => __( 'Review a fresh preview of these file changes.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'live_plan_failed'              => [
				'message' => __( 'The plugin could not finish this file preview or confirmation.', 'backups-for-restic' ),
				'hint'    => __( 'A file may have changed while it was read, or a private record of this restore or apply could not be read or written. Open the preview again. If it fails again, check the working directory and the free disk space on the Environment tab.', 'backups-for-restic' ),
			],
			'database_review_failed'        => [
				'message' => __( 'The plugin could not finish this review or confirmation of a database change, so nothing was changed.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing recorded what failed: a review has no job and no log. The database server refused a statement of the review or did not answer, or the staged database files or a private record of the restore could not be read. Open the review again. If it fails again, check the working directory and the free disk space on the Environment tab; if they are in order, ask the host whether the database server refuses or drops the site\'s connections.', 'backups-for-restic' ),
			],
			'live_confirmation'             => [
				'message' => __( 'Review the listed changes, acknowledge them and type the exact site address.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_job_id'                => [
				'message' => __( 'This is not the ID of a job.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_database_preview'      => [
				'message' => __( 'The database rehearsal option must be true or false.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'invalid_fresh_install'         => [
				'message' => __( 'A fresh-install restore uses the site manifest to select files and requires a database rehearsal.', 'backups-for-restic' ),
				'hint'    => __( 'Choose a site snapshot containing the database.', 'backups-for-restic' ),
			],
			'invalid_archive'               => [
				'message' => __( 'The archive option must be true or false.', 'backups-for-restic' ),
				'hint'    => '',
			],
			'download_not_found'            => [
				'message' => __( 'This staged download is unavailable.', 'backups-for-restic' ),
				'hint'    => __( 'Check the file path and whether the restore has expired.', 'backups-for-restic' ),
			],
			'restore_not_found'             => [
				'message' => __( 'No restored files are kept for this job.', 'backups-for-restic' ),
				'hint'    => __( 'They were removed already, or the restore did not succeed.', 'backups-for-restic' ),
			],
			'restore_active'                => [
				'message' => __( 'This restore is still running.', 'backups-for-restic' ),
				'hint'    => __( 'Wait for it to finish or cancel it. A cancelled restore keeps no files.', 'backups-for-restic' ),
			],
			'restore_in_use'                => [
				'message' => __( 'A job that uses these staged files is still running.', 'backups-for-restic' ),
				'hint'    => __( 'Wait for it to finish or cancel it, then delete the files.', 'backups-for-restic' ),
			],
			'invalid_paths'                 => [
				'message' => __( 'The paths to restore are not valid.', 'backups-for-restic' ),
				'hint'    => __( 'Name up to 256 paths as the snapshot holds them, each starting with a slash, or none for the whole snapshot.', 'backups-for-restic' ),
			],
			'ca_certificate_missing'        => [
				'message' => __( 'The CA certificate of the repository server is missing.', 'backups-for-restic' ),
				'hint'    => __( 'Without it restic cannot reach the server, so the recovery kit would be useless. Upload the certificate again.', 'backups-for-restic' ),
			],
			'ca_certificate_not_only'       => [
				'message' => __( 'The stored CA certificate of the repository server holds more than certificates.', 'backups-for-restic' ),
				'hint'    => __( 'The recovery kit is not shown, so that it does not print the rest of the file, which can be a private key. Upload the certificate of the authority again on the Settings tab: the upload takes certificates alone and replaces the file. A private key in the file was also printed in earlier recovery kits.', 'backups-for-restic' ),
			],
			'password_too_short'            => [
				/* translators: %d: number of characters. */
				'message' => sprintf( __( 'The repository password must have at least %d characters.', 'backups-for-restic' ), Setup::MIN_PASSWORD_LENGTH ),
				'hint'    => __( 'Leave it empty and the plugin creates a strong one. A password set in wp-config.php has to be changed there.', 'backups-for-restic' ),
			],
			'environment_blocked'           => [
				'message' => __( 'This server does not meet a requirement for backups yet.', 'backups-for-restic' ),
				'hint'    => __( 'Open the first step of the setup again, or the Site Health screen, and fix what is marked as critical.', 'backups-for-restic' ),
			],
			'password_required'             => [
				'message' => __( 'Enter the REST password for this server.', 'backups-for-restic' ),
				'hint'    => __( 'The stored password is only sent to the server and user name it was saved for. If wp-config.php defines the password, enter that one.', 'backups-for-restic' ),
			],
			default                         => Messages::snapshot_error( $code ),
		};
	}

	/**
	 * A validation error with one translated message per field.
	 *
	 * @param ValidationFailed $failure Failure.
	 * @return \WP_Error Error.
	 */
	private function validation_error( ValidationFailed $failure ): \WP_Error {
		$fields = [];
		foreach ( $failure->errors() as $path => $error ) {
			$fields[ $path ] = Messages::validation( $error );
		}
		return new \WP_Error(
			'backups_for_restic_invalid_settings',
			__( 'Some settings are not valid.', 'backups-for-restic' ),
			[
				'status' => 400,
				'fields' => $fields,
			]
		);
	}
}
