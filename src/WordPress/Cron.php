<?php
/**
 * Ticks and the heartbeat.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\WordPress;

use BackupsForRestic\Backend\AppendOnlyProbe;
use BackupsForRestic\Backend\AppendOnlyStatus;
use BackupsForRestic\Exception\JobConflict;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\SelfRequests;
use BackupsForRestic\Jobs\TickReport;
use BackupsForRestic\Scheduling\SchedulePolicy;
use BackupsForRestic\Support\Decoded;

defined( 'ABSPATH' ) || exit;

/**
 * Drives jobs with WP-Cron (ADR 0011): a tick event that the runner chains with loopback
 * requests while work remains, and a five-minute heartbeat that starts scheduled backups and
 * picks up stalled jobs.
 */
final class Cron {

	public const string TICK      = 'backups_for_restic_tick';
	public const string HEARTBEAT = 'backups_for_restic_heartbeat';
	public const string INTERVAL  = 'backups_for_restic_five_minutes';

	/** Seconds the deactivation may spend on ending the active job. */
	private const float STOP_SECONDS = 10.0;

	/** Seconds a heartbeat may spend on deleting restore staging that is due (ADR 0040). */
	private const float STAGING_SECONDS = 5.0;

	/** Seconds for which a review looks, once it is made, for the request that it sent to the site itself (asked()). */
	private const float ASKED_SECONDS = 2.0;

	/** The states of a database exchange in which no request of the plugin's goes to the site itself but the entry's: the site is in maintenance for it, or its attempt has begun. */
	private const array ENTRY_ONLY = [ 'maintenance', 'exchanging' ];

	/** The key under which WordPress's queue files an event without arguments: md5( serialize( [] ) ). */
	private const string NO_ARGUMENTS = '40cd750bba9870f18aada2478b24840a';

	/**
	 * Registers the hooks.
	 *
	 * @param Container $container Services.
	 */
	public static function register( Container $container ): void {
		// A review's probe arrived: it runs no event, so it is noted as it boots (note_probe()).
		// Every other request of the plugin's is noted when its tick or heartbeat begins.
		self::note_probe();
		self::entry_request( $container );
		add_filter( 'cron_schedules', [ self::class, 'schedules' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- The heartbeat runs every five minutes on purpose (ADR 0011).
		$workers = [
			self::TICK      => self::tick( ... ),
			self::HEARTBEAT => self::heartbeat( ... ),
		];
		foreach ( $workers as $hook => $worker ) {
			add_action(
				$hook,
				static function () use ( $worker, $container ): void {
					try {
						$worker( $container );
					} catch ( StorageFailed ) {
						// Keep unrelated WP-Cron events running. The heartbeat retries from durable state.
						return;
					}
				}
			);
		}
		add_action( 'init', [ self::class, 'ensure_heartbeat' ] );
	}

	/**
	 * Adds the five-minute interval.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Schedules.
	 * @return array<string, array{interval: int, display: string}> Schedules.
	 */
	public static function schedules( array $schedules ): array {
		$schedules[ self::INTERVAL ] = [
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (backups)', 'backups-for-restic' ),
		];
		return $schedules;
	}

	/**
	 * Schedules the heartbeat if it is missing, for example after a migration.
	 */
	public static function ensure_heartbeat(): void {
		if ( false === wp_next_scheduled( self::HEARTBEAT ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HEARTBEAT );
		}
	}

	/**
	 * Removes the scheduled events, on deactivation and uninstall.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HEARTBEAT );
		wp_clear_scheduled_hook( self::TICK );
	}

	/**
	 * Ends the active job when the plugin is deactivated: no tick will come to finish it, and
	 * its lock would keep other clients of the repository waiting until it is stale. Nothing
	 * is chained. What does not get done in this request is done by the first tick after the
	 * plugin is activated again.
	 *
	 * @param Container $container Services.
	 */
	public static function stop( Container $container ): void {
		if ( ! $container->private_dir()->owns_contents() || ! is_dir( $container->private_dir()->subdirectory( 'jobs' ) ) ) {
			// Never set up: no job, and no reason to create the private directory now.
			return;
		}
		ignore_user_abort( true );
		$container->runner()->stop( $container->tick_budget( self::STOP_SECONDS ), [ 'reason' => 'deactivation' ] );
	}

	/**
	 * Runs one tick and chains the next one while work remains. While the site is in maintenance
	 * for a database exchange, or its attempt has begun, no tick chains (chain()): the entry into
	 * maintenance sends the one request that WordPress starts in it for the exchange
	 * (DatabaseChanges::swap()), whatever this caller asks. A tick of a job that waits at its
	 * exchange with the site up chains as at any other step.
	 *
	 * @param Container              $container Services.
	 * @param float|null             $budget    Shorter budget, for example for admin polling.
	 * @param bool                   $chain     Whether to start the next tick with a loopback request.
	 * @param (\Closure():void)|null $waiting   Called once where this request, which the maintenance of a database exchange admitted, waits for the runner (run()).
	 * @return TickReport What happened.
	 */
	public static function tick( Container $container, ?float $budget = null, bool $chain = true, ?\Closure $waiting = null ): TickReport {
		self::note_chain();
		wp_raise_memory_limit( 'backups_for_restic' );
		ignore_user_abort( true );
		$budget = $container->tick_budget( $budget );
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A worker needs a bounded grace period to checkpoint and release its lock after the tick budget expires; an admitted request may wait for the runner for the window of its maintenance first.
			set_time_limit( (int) ceil( $budget ) + ( null === FileMaintenanceGate::admitted_for() ? 0 : DatabaseChanges::WINDOW ) + 30 );
		}
		$report = self::run( $container, $budget, $waiting );
		if ( $chain && $report->should_chain() ) {
			self::chain( $container );
		}
		return $report;
	}

	/**
	 * Runs one tick of the runner. A request that the maintenance of a job's database exchange
	 * admitted (FileMaintenanceGate::admitted_for()) is there to run its attempt, and it may be
	 * the only one that comes. Another tick can hold the runner meanwhile: the tick that entered
	 * maintenance until it ends, a tick of a request from before maintenance, which finds the job
	 * in maintenance and ends, or work under the runner lock after a tick, as the heartbeat's
	 * notifier and cleanup of previews (which a heartbeat whose tick left the site in maintenance
	 * leaves for the next one). So the admitted request asks again every 50 milliseconds for as
	 * long as the job awaits an attempt (DatabaseChanges::awaits_attempt()) and its marker holds
	 * the site: at most the window of the maintenance, after which no attempt could begin. No
	 * attempt runs while it waits, so its session holds nothing up; its time limit covers the
	 * wait (tick()). Once an attempt has begun or the marker is gone, it ends within the next of
	 * those 50 milliseconds, and its session does not keep that attempt's wait for earlier
	 * requests going. It does not ask again where the runner tells it to wait: a tick that fails
	 * in the maintenance before an attempt ends that maintenance before the runner's back-off
	 * begins (DatabaseChanges::unentered()), so no back-off stands in one, and a wait through a
	 * back-off of minutes would hold this request's PHP worker for as long. The one path left is a
	 * host where the runner lock does not hold: a tick held up beyond its lease that fails then
	 * writes its back-off while the marker of a later entry holds the site, and the request that
	 * entry admitted ends at once; that maintenance ends with its window, and the job enters again
	 * after the back-off.
	 *
	 * @param Container              $container Services.
	 * @param float                  $budget    Seconds of the tick.
	 * @param (\Closure():void)|null $waiting   Called once where this request begins to wait for the runner.
	 * @return TickReport What happened.
	 */
	public static function run( Container $container, float $budget, ?\Closure $waiting = null ): TickReport {
		$runner   = $container->runner();
		$report   = $runner->tick( $budget );
		$admitted = FileMaintenanceGate::admitted_for();
		if ( null === $admitted ) {
			return $report;
		}
		$told = false;
		while ( 'busy' === $report->status && self::awaited( $container, $admitted ) ) {
			if ( ! $told && null !== $waiting ) {
				$waiting();
				$told = true;
			}
			usleep( 50000 );
			$report = $runner->tick( $budget );
		}
		return $report;
	}

	/**
	 * Whether the job that this request's maintenance admitted it for awaits an attempt of its
	 * exchange, and its marker holds the site.
	 *
	 * @param Container $container Services.
	 * @param string    $id The job.
	 * @return bool Whether an attempt can still begin.
	 */
	private static function awaited( Container $container, string $id ): bool {
		$job = $container->jobs()->get( $id );
		if ( null === $job || ! DatabaseChanges::awaits_attempt( $job ) ) {
			return false;
		}
		try {
			return $container->maintenance_holds( $job );
		} catch ( PluginException ) {
			// Another marker took the place of the job's: the tick that the request runs says so.
			return false;
		}
	}

	/**
	 * Starts the next tick soon: schedules the tick event and requests wp-cron.php without
	 * waiting. Unlike spawn_cron(), this also works from inside a wp-cron.php request and more
	 * than once a minute; the running cron request notices the new lock holder and stops
	 * after the current event, as WordPress intends. The request goes through the cron_request
	 * filter as WordPress's own spawn does, so that it reaches wp-cron.php wherever the spawn
	 * does; where the filter points it away from this site's wp-cron.php, nothing is sent
	 * (SelfRequests::accepted()). Nor is anything where WordPress answers with an error, as for a
	 * request that a filter refused, or a connection that failed with the streams transport. Either
	 * is recorded as a request that did not come: until one arrives again, no tick counts on one
	 * (requests_itself()). The answer is never read, but with cURL, WordPress's transport where PHP
	 * has the extension, the sending holds this request until wp-cron.php ends its answer or the
	 * timeout passes, at least a second there and up to the five that SelfRequests takes from a
	 * filter, and a connection that fails is not reported: such a request counts as sent, and where
	 * an entry into maintenance counted on it, its miss is found by its key when that ends.
	 *
	 * With advanced.loopback_chaining off this does nothing, wherever it is called from: after
	 * a tick, and after a job was created. The heartbeat and the polling of an open admin page
	 * then advance the job. Nor does it while the site is in maintenance for the active job's
	 * database exchange, or the exchange's attempt has begun (DatabaseChanges::exchange(),
	 * maintenance or exchanging), unless the request is the one that the entry into maintenance
	 * sends, whose key the job holds: for every caller, the connect route, the file preview, the
	 * creation of a job and a tick, and without recording anything for it. A request sent between
	 * the entry's and that one's arrival would take WordPress's lock and boot in the maintenance as
	 * well. A job that waits at its exchange with the site up has no such request on its way: there a
	 * tick chains as at any other step, and the arrival of that request is what lets the next tick
	 * take the site into maintenance. The entry schedules the tick and writes the lock through the
	 * copies of the options that its request loaded as it booted, which another request can have
	 * changed since: a request of the chain from before the maintenance that ends in the same moment
	 * can have run the event that the copy still shows and deleted the lock, so that this write
	 * stores nothing, and a sender that is already past this check in the same milliseconds as the
	 * entry takes the lock after it. So the request that the entry sends runs its tick whatever the
	 * queue and the lock hold when it arrives (entry_request()). Until 2026-12-07 it ran nothing
	 * then, and where no other request came in the maintenance, the job ended as unadmitted.
	 *
	 * @param Container   $container Services.
	 * @param string|null $key The key of the request, as WordPress makes one, where the caller made it first: the entry into a database exchange's maintenance saves it with the job before the request goes.
	 * @return string|null The key of the request that was sent, or null if none was.
	 */
	public static function chain( Container $container, ?string $key = null ): ?string {
		if ( ! self::may_send( $container, $key, self::ENTRY_ONLY ) ) {
			return null;
		}
		if ( false === wp_next_scheduled( self::TICK ) ) {
			wp_schedule_single_event( time(), self::TICK );
		}
		$entry    = null !== $key;
		$key    ??= SelfRequests::key( microtime( true ) );
		$request  = self::filtered( $key );
		$requests = self::requests();
		if ( null === $request ) {
			$requests->unsent( null, microtime( true ) );
			return null;
		}
		set_transient( 'doing_cron', $key );
		if ( $entry ) {
			$requests->entry_sent( $key );
		}
		$requests->sent( $key );
		if ( is_wp_error( wp_remote_post( $request['url'], $request['args'] ) ) ) {
			$requests->unsent( $key, microtime( true ) );
			if ( get_transient( 'doing_cron' ) === $key ) {
				// The lock would keep WordPress's own spawn out for a minute for a request that did not go.
				delete_transient( 'doing_cron' );
			}
			return null;
		}
		return $key;
	}

	/**
	 * Whether the plugin may send a request to the site itself now (chain(), ask()): not with
	 * advanced.loopback_chaining off, and, while the active job's database exchange stands in one
	 * of the given states (DatabaseChanges::exchange()), only the request with the key that the
	 * entry into maintenance saved with the job. Where the jobs cannot be read, none: the active
	 * job may be in maintenance, and the next tick that reads them advances the job.
	 *
	 * @param Container    $container Services.
	 * @param string|null  $key The key of the request, where the caller made it: the entry's.
	 * @param list<string> $held The states of the exchange in which no other request goes.
	 * @return bool Whether it may.
	 */
	private static function may_send( Container $container, ?string $key, array $held ): bool {
		if ( 'off' === $container->settings()->string( 'advanced.loopback_chaining' ) ) {
			return false;
		}
		try {
			$active = $container->jobs()->active();
		} catch ( PluginException ) {
			return false;
		}
		if ( null === $active || ! in_array( DatabaseChanges::exchange( $active ), $held, true ) ) {
			return null === $key;
		}
		return null !== $key && ( $active->data['database_chain'] ?? null ) === $key;
	}

	/**
	 * The request to the site's own wp-cron.php with the given key, as WordPress builds its own
	 * spawn and as the cron_request filter leaves it (SelfRequests::accepted()).
	 *
	 * @param string $key The request's key.
	 * @return array{url:string,args:array{timeout:float,headers?:array<mixed>|string,cookies?:array<mixed>,sslverify?:bool,user-agent?:string,blocking:false,redirection:0}}|null The address and the arguments, or null if nothing is to be sent.
	 */
	private static function filtered( string $key ): ?array {
		$cron = site_url( 'wp-cron.php' );
		return SelfRequests::accepted(
			/** This filter is documented in wp-includes/cron.php */
			apply_filters(
				'cron_request', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter for the request that starts WP-Cron.
				[
					'url'  => add_query_arg( 'doing_wp_cron', $key, $cron ),
					'key'  => $key,
					'args' => [
						'timeout'   => 0.01,
						'blocking'  => false,
						/** This filter is documented in wp-includes/class-wp-http-streams.php */
						'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter for requests to the site itself.
					],
				],
				$key
			),
			$key,
			$cron
		);
	}

	/**
	 * What is known of the requests that the plugin sends to the site itself, kept in transients
	 * for a day.
	 *
	 * @return SelfRequests Record.
	 */
	private static function requests(): SelfRequests {
		return new SelfRequests(
			static fn ( string $name ): mixed => get_transient( $name ),
			static function ( string $name, ?string $value ): bool {
				// A removal answers whether this request took the value away (SelfRequests::probed()).
				return null === $value ? delete_transient( $name ) : set_transient( $name, $value, DAY_IN_SECONDS );
			}
		);
	}

	/**
	 * Probes for append-only mode once a day, starts scheduled jobs, advances jobs whose chain
	 * broke, sends the stale notice when it is due, and removes restore staging that expired.
	 *
	 * @param Container $container Services.
	 */
	public static function heartbeat( Container $container ): void {
		self::note_chain();
		if ( $container->settings()->bool( 'setup.completed' ) ) {
			self::exclusively( $container, static fn () => self::probe_append_only( $container, time() ) );
			self::start_due( $container, time() );
		}
		$active = $container->jobs()->active();
		if ( null !== $active ) {
			self::tick( $container );
			$after = $container->jobs()->get( $active->id );
			if ( null !== $after && in_array( DatabaseChanges::exchange( $after ), [ 'maintenance', 'exchanging' ], true ) ) {
				// The site is in maintenance for a database exchange, and the request that WordPress
				// starts in it waits for the runner. The work below takes it again, the notifier
				// with mail and webhooks, the previews with tables to drop, and keeps this request's
				// session open, which the attempt waits for: it waits for the next heartbeat. Before
				// the tick it would hold up the job instead, and the notifier would report the state
				// from before the tick.
				return;
			}
		}
		self::exclusively( $container, static fn () => $container->notifier()->heartbeat( time() ) );
		self::expire_staging( $container );
		try {
			$container->clean_database_previews( false, microtime( true ) + self::STAGING_SECONDS );
		} catch ( PluginException ) {
			// The job retains the ownership evidence until the database accepts cleanup.
			return;
		}
	}

	/**
	 * Removes the restore staging that is due: what expired, and what jobs that did not
	 * succeed left behind (ADR 0040). It comes last and has a few seconds, so it neither
	 * delays a scheduled job nor a notice; what a large tree needs beyond that, the next
	 * heartbeats do.
	 *
	 * It does not wait for the runner lock, which a long backup holds tick after tick while
	 * staged plaintext would stay past its time. It needs none: the directory of a job that
	 * has not ended is never touched, and a job's document says that it ended only after its
	 * last step.
	 *
	 * @param Container $container Services.
	 */
	private static function expire_staging( Container $container ): void {
		try {
			$container->staging()->remove_due( $container->settings()->int( 'restore.staging_expiry_hours' ), microtime( true ) + self::STAGING_SECONDS );
		} catch ( PluginException ) {
			// The directory could not be listed. The next heartbeat tries again.
			return;
		}
	}

	/**
	 * Runs work under the runner lock: the probe and the notifier write the same state as a
	 * tick that reports a finished job, and must not race with it. When a tick holds the lock,
	 * the work waits for the next heartbeat.
	 *
	 * @param Container $container Services.
	 * @param \Closure  $work      Work.
	 */
	private static function exclusively( Container $container, \Closure $work ): void {
		$lock = $container->runner_lock();
		if ( ! $lock->acquire() ) {
			return;
		}
		try {
			$work();
		} finally {
			$lock->release();
		}
	}

	/**
	 * The daily append-only probe of ADR 0010. Forget and prune jobs probe as well, so this
	 * matters when neither runs: weekly backups, or retention mode external, where only the
	 * probe can notice that deletions became possible again. After an inconclusive answer it
	 * probes again an hour later, and after the repository changed at the next heartbeat; the
	 * retention guard knows when.
	 *
	 * @param Container $container Services.
	 * @param int       $now       Unix time.
	 */
	private static function probe_append_only( Container $container, int $now ): void {
		$guard = $container->retention_guard();
		if ( ! $guard->probe_due() ) {
			return;
		}
		try {
			$status = AppendOnlyProbe::detect( $container->access()->backend(), $container->random() );
		} catch ( PluginException ) {
			// Wrong credentials or no repository: the next job reports that with a hint.
			$status = AppendOnlyStatus::Unknown;
		}
		try {
			$switched = $guard->detected( $status );
		} catch ( PluginException ) {
			// The switch could not be stored; the heartbeat goes on, and the next probe finds
			// the same and tries again.
			return;
		}
		if ( $switched ) {
			$container->notifier()->retention_switched( $now );
		}
	}

	/**
	 * Starts the job that is due, if any: a scheduled backup first, then forget after a
	 * successful backup, then prune and check. One job at a time; whatever cannot start now
	 * starts at a later heartbeat. The first slot of each schedule after setup is only recorded.
	 *
	 * A handled slot that lies ahead of the clock (SchedulePolicy::handled()) is put back to
	 * the current slot of its schedule first, and the notifier reports it once: until the
	 * clock reached it, no job of that schedule would start.
	 *
	 * @param Container $container Services.
	 * @param int       $now       Unix time.
	 */
	private static function start_due( Container $container, int $now ): void {
		$settings = $container->settings();
		$state    = $container->state();
		$zone     = wp_timezone();
		self::correct_slots( $container, $now, $zone );
		$schedule = $state->get( 'schedule' );
		$plugin   = 'plugin' === $settings->string( 'retention.mode' );

		$slot    = SchedulePolicy::last_backup_slot( $settings, $zone, $now );
		$handled = Decoded::int( $schedule['backup_slot'] ?? null );
		if ( null !== $slot && $slot > $handled ) {
			// The first slot after setup is only recorded: the wizard ran the first backup.
			if ( 0 === $handled || self::start( $container, JobType::Backup, 'schedule', $now ) ) {
				$state->update( 'schedule', static fn ( array $stored ): array => [ 'backup_slot' => max( $slot, Decoded::int( $stored['backup_slot'] ?? null ) ) ] + $stored );
			}
			return;
		}

		$last_backup = Decoded::string( $state->get( 'last_backup' )['job'] ?? null );
		if ( $plugin && $settings->bool( 'retention.run_forget_after_backup' ) && '' !== $last_backup && Decoded::string( $schedule['forget_for'] ?? null ) !== $last_backup ) {
			if ( self::start( $container, JobType::Forget, 'after_backup', $now ) ) {
				$state->update( 'schedule', static fn ( array $stored ): array => [ 'forget_for' => $last_backup ] + $stored );
			}
			return;
		}

		foreach ( [ JobType::Prune, JobType::Check ] as $type ) {
			if ( JobType::Prune === $type && ! $plugin ) {
				continue;
			}
			$key     = $type->value . '_slot';
			$slot    = SchedulePolicy::last_maintenance_slot( $settings, $zone, $now, $type->value );
			$handled = Decoded::int( $schedule[ $key ] ?? null );
			if ( null === $slot || $slot <= $handled ) {
				continue;
			}
			if ( 0 === $handled || self::start( $container, $type, 'schedule', $now ) ) {
				$state->update( 'schedule', static fn ( array $stored ): array => [ $key => max( $slot, Decoded::int( $stored[ $key ] ?? null ) ) ] + $stored );
			}
			return;
		}
	}

	/**
	 * Puts every handled slot that lies ahead of the clock back to the current slot of its
	 * schedule, in one change of the state, and reports it once.
	 *
	 * @param Container     $container Services.
	 * @param int           $now       Unix time.
	 * @param \DateTimeZone $zone      Site time zone.
	 */
	private static function correct_slots( Container $container, int $now, \DateTimeZone $zone ): void {
		$settings = $container->settings();
		$current  = [
			'backup_slot' => SchedulePolicy::last_backup_slot( $settings, $zone, $now ),
			'prune_slot'  => SchedulePolicy::last_maintenance_slot( $settings, $zone, $now, 'prune' ),
			'check_slot'  => SchedulePolicy::last_maintenance_slot( $settings, $zone, $now, 'check' ),
		];
		$ahead    = 0;
		$schedule = $container->state()->get( 'schedule' );
		foreach ( $current as $key => $slot ) {
			$stored = Decoded::int( $schedule[ $key ] ?? null );
			if ( SchedulePolicy::handled( $stored, $slot, $now ) !== $stored ) {
				$ahead = max( $ahead, $stored );
			}
		}
		if ( 0 === $ahead ) {
			return;
		}
		$container->state()->update(
			'schedule',
			static function ( array $stored ) use ( $current, $now ): array {
				foreach ( $current as $key => $slot ) {
					$handled = Decoded::int( $stored[ $key ] ?? null );
					if ( SchedulePolicy::handled( $handled, $slot, $now ) !== $handled ) {
						$stored[ $key ] = $slot;
					}
				}
				return $stored;
			}
		);
		$container->notifier()->clock_set_back( $now, $ahead );
	}

	/**
	 * Creates a job unless another one is active.
	 *
	 * @param Container $container Services.
	 * @param JobType   $type      Job type.
	 * @param string    $trigger   Why the job starts.
	 * @param int       $now       Unix time.
	 * @return bool True if the job was created; false means the next heartbeat tries again.
	 */
	private static function start( Container $container, JobType $type, string $trigger, int $now ): bool {
		try {
			$container->jobs()->create( $type, $trigger, $now );
			return true;
		} catch ( JobConflict | StorageFailed ) {
			// Leave the slot due so a later heartbeat can retry once storage is writable.
			return false;
		}
	}

	/**
	 * Whether the site's requests to itself carry its ticks: whether a request that the plugin
	 * sends to the site itself without waiting for the answer (chain()) arrives. Known from the
	 * plugin's own requests only (SelfRequests): not from the probe (loopback_works()), whose
	 * request waits for its answer and is answered where a host drops one that does not wait, nor
	 * from WordPress's own spawn, whose route a cron_request filter can give what the plugin's
	 * request would lack. True where one of them arrived since the given time, at most a day ago,
	 * this request among them where it is one, which note_chain() recorded when its tick began,
	 * and none went missing since (missed()). False where chaining is switched off or the last
	 * that went missing did so after the last arrival. Null where neither is known: none arrived
	 * since the given time, as for a request that arrived before the job was confirmed and ticks it
	 * now.
	 *
	 * @param Container $container Services.
	 * @param float     $since Unix time from which on an arrival counts, as the start of a job; by default a day ago.
	 * @return bool|null Whether requests that the site sends to itself carry the next tick, or null if that is not known.
	 */
	public static function requests_itself( Container $container, float $since = 0.0 ): ?bool {
		if ( 'off' === $container->settings()->string( 'advanced.loopback_chaining' ) ) {
			return false;
		}
		return self::requests()->requests_itself( $since );
	}

	/**
	 * Sends a probe to the site itself for a review of a database change that says whether the
	 * site requests itself, where nothing is known of it: as between jobs on a site that runs
	 * WP-Cron from a cron service (DISABLE_WP_CRON), where WordPress never spawns and only the
	 * plugin's requests during a job are seen. The probe goes to wp-cron.php by the route of every
	 * request of the plugin's (the cron_request filter, SelfRequests::accepted()), but schedules no
	 * event and leaves WordPress's lock alone: wp-cron.php boots WordPress and the plugin, which
	 * notes the probe's arrival (note_probe()), and returns at its lock, running nothing: its key
	 * has 21 decimals (SelfRequests::probe_key()), where every key of that lock has 22, so that the
	 * lock can never hold it. It has a record of its own, apart from the key of the plugin's last
	 * request, and counts once and only within a minute of its sending. None is sent while a job is at its exchange, waiting
	 * with the site up, in maintenance or exchanging (may_send()): its own requests show what a
	 * probe would, and its entry sends the one request for the exchange; nor within an hour after
	 * the last probe (SelfRequests::asked(), noted before the probe goes), unless a request of the
	 * plugin's arrived since: on a host that drops such requests only the first review of the hour
	 * waits for one. A probe that is not sent counts as a request that did not come, as every
	 * request of the plugin's that could not be sent: the site counts as one that does not request
	 * itself, and the reviews send no probe, until a request of the plugin's arrives again
	 * (SelfRequests::unsent()); it leaves no note that a review asked.
	 *
	 * @param Container $container Services.
	 * @return string|null The key of the probe that it sent, or null where it sent none.
	 */
	public static function ask( Container $container ): ?string {
		$requests = self::requests();
		$now      = microtime( true );
		if ( null !== self::requests_itself( $container ) || ! $requests->may_ask( $now ) || ! self::may_send( $container, null, [ 'waiting', ...self::ENTRY_ONLY ] ) ) {
			return null;
		}
		$key = SelfRequests::probe_key( $now );
		$requests->asked( $now );
		$requests->probe( $key, $now );
		$request = self::filtered( $key );
		if ( null === $request || is_wp_error( wp_remote_post( $request['url'], $request['args'] ) ) ) {
			$requests->unsent( $key, microtime( true ) );
			return null;
		}
		return $key;
	}

	/**
	 * Whether the site requests itself, as a review answers it once it is made: as
	 * requests_itself(), and where the review sent a probe (ask()) and nothing is known yet, after
	 * looking for its arrival for up to ASKED_SECONDS. That arrival is recorded by another request,
	 * so each look reads the record again past this request's cache. No miss is recorded where it
	 * was not seen within the look: the probe still counts where it comes within a minute of its
	 * sending, and the reviews of the hour after it send none (SelfRequests::asked()).
	 *
	 * @param Container   $container Services.
	 * @param string|null $key The key of the probe that the review sent, or null for none.
	 * @return bool|null Whether requests that the site sends to itself carry the next tick, or null if that is not known.
	 */
	public static function asked( Container $container, ?string $key ): ?bool {
		$known = self::requests_itself( $container );
		$until = microtime( true ) + self::ASKED_SECONDS;
		while ( null !== $key && null === $known && microtime( true ) < $until ) {
			usleep( 100000 );
			foreach ( [ SelfRequests::ARRIVED, SelfRequests::MISSED ] as $name ) {
				wp_cache_delete( '_transient_' . $name, 'options' );
				wp_cache_delete( '_transient_timeout_' . $name, 'options' );
			}
			wp_cache_delete( 'notoptions', 'options' );
			$known = self::requests_itself( $container );
		}
		return $known;
	}

	/**
	 * Records that a request that the plugin sent to the site itself for a database exchange did
	 * not come where that is so: the one with the given key, which the entry into maintenance
	 * sent, where the entry's own record does not show its arrival, whatever else the plugin sent
	 * or arrived meanwhile and whatever chaining is set to now; or, without a key, those that it
	 * sent since the given time, where none arrived since. The job ended without a request that
	 * could run its exchange (DatabaseChanges, database_exchange_unadmitted). Until one arrives
	 * again no tick counts on such a request (requests_itself()), and the next review says so.
	 * Without a key nothing is recorded while chaining is off: no such request was sent. With the
	 * entry's key its record answers also where chaining was switched off after that request
	 * arrived, so that a request that came and began no attempt counts as one that came, and the
	 * job counts the lapse and tries again. Until 2026-11-30 every lookup while chaining was off
	 * answered that none came.
	 *
	 * @param Container   $container Services.
	 * @param string|null $key The key of the request that the entry sent, or null for every one since the time.
	 * @param float       $since Unix time from which on the plugin sent them.
	 * @return bool Whether it did not come, as far as is known; true without a key while chaining is off.
	 */
	public static function missed( Container $container, ?string $key, float $since ): bool {
		if ( null === $key && 'off' === $container->settings()->string( 'advanced.loopback_chaining' ) ) {
			return true;
		}
		return self::requests()->missed( $key, $since, microtime( true ) );
	}

	/**
	 * The key that this request to wp-cron.php carries, empty for none.
	 *
	 * @return string Key.
	 */
	private static function key_here(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared with the keys of the plugin's last request to the site itself and of the entry's.
		$key = isset( $_GET['doing_wp_cron'] ) && is_string( $_GET['doing_wp_cron'] ) ? sanitize_text_field( wp_unslash( $_GET['doing_wp_cron'] ) ) : '';
		return wp_doing_cron() ? $key : '';
	}

	/**
	 * Records the arrival of this request where it carries the key of the last request that the
	 * plugin sent to the site itself, or of the one that the last entry into maintenance sent, when
	 * its tick or its heartbeat begins, before anything in it sends the next one: in wp-cron.php
	 * that is only where WordPress's lock holds the request's key, or in the first request with the
	 * key of the entry's request that the maintenance admitted (entry_request()). At the time at
	 * which the request began, which is the same at its heartbeat and at its tick, and once for its
	 * key (SelfRequests::arrived()); where that time is not known, not at all. A version of
	 * 2026-11-30 noted every request as it booted, so that one from outside that carried the key of
	 * the plugin's last request counted whatever WordPress's lock held.
	 */
	private static function note_chain(): void {
		$began = SelfRequests::began( $_SERVER );
		if ( null !== $began ) {
			self::requests()->arrived( self::key_here(), $began );
		}
	}

	/**
	 * Records the arrival of a review's probe (ask()) as its request boots, since it runs no
	 * event: where this request is one to wp-cron.php whose doing_wp_cron is exactly the probe's
	 * key, as it came, without unslashing or trimming, and began within a minute of the probe's
	 * sending; once (SelfRequests::probed()). Every other request reads nothing here.
	 */
	private static function note_probe(): void {
		if ( ! wp_doing_cron() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared, as it came, with the key of the review's last probe.
		$key   = $_GET['doing_wp_cron'] ?? null;
		$began = SelfRequests::began( $_SERVER );
		if ( is_string( $key ) && '' !== $key && null !== $began ) {
			self::requests()->probed( $key, $began );
		}
	}

	/**
	 * Lets the request that the entry into a database exchange's maintenance sent (chain()) run its
	 * tick whatever WordPress's queue and lock hold when it arrives: the request to wp-cron.php that
	 * the job's marker admitted (FileMaintenanceGate::admitted_for()), that carries the key that the
	 * entry saved with the job, and that is the first with that key to arrive
	 * (SelfRequests::entry_awaited()). wp-cron.php runs nothing where no event of the plugin's is
	 * due, nor where its lock does not hold the request's key, and both are shared with every request
	 * of the site. The entering tick schedules the tick event only where its copy of the queue,
	 * loaded as it booted, shows none, and writes its key into the lock through its copy of the
	 * options, which stores nothing where another request deleted the lock since: a request of the
	 * chain from before the maintenance that ends in that moment does both, as it runs the event and
	 * deletes its own lock at its end; and a sender past may_send() in the same milliseconds takes
	 * the lock after the entry. The entry's request then ran nothing, no other request came in the
	 * maintenance, and the job ended as unadmitted, as on CI on 2026-12-07.
	 *
	 * In that request wp-cron.php gets a tick due at the second in which the request booted where no
	 * tick of the plugin's is due (with_tick()), whose unscheduling writes nothing (unscheduled()),
	 * and WordPress's lock reads as the request's key until the first of the plugin's events begins.
	 * wp-cron.php's own looks at the lock after each event and at its end read it from the database,
	 * so the request stops after its tick where the lock is another's, and deletes no lock but its
	 * own. Nothing more runs than before: the maintenance releases only the plugin's events in a
	 * request that it admitted, any such request runs the due ones where the lock holds its key, and
	 * the runner lock lets one tick run at a time, whichever request runs it (run()). Where the record
	 * or the job cannot be read, wp-cron.php runs what it finds, as before.
	 *
	 * @param Container $container Services.
	 */
	private static function entry_request( Container $container ): void {
		$id  = FileMaintenanceGate::admitted_for();
		$key = self::key_here();
		if ( null === $id || '' === $key || ! self::requests()->entry_awaited( $key ) ) {
			return;
		}
		try {
			$job = $container->jobs()->get( $id );
		} catch ( PluginException ) {
			return;
		}
		if ( null === $job || ( $job->data['database_chain'] ?? null ) !== $key ) {
			return;
		}
		$now = time();
		// After FileMaintenanceGate's filter of the same priority, which the request has from its boot.
		add_filter( 'pre_get_ready_cron_jobs', static fn ( mixed $ready ): array => self::with_tick( is_array( $ready ) ? $ready : FileMaintenanceGate::ready_events(), $now ), PHP_INT_MAX );
		add_filter( 'pre_unschedule_event', self::unscheduled( ... ), 10, 4 );
		add_filter( 'pre_transient_doing_cron', static fn ( mixed $lock ): mixed => 0 === did_action( self::TICK ) && 0 === did_action( self::HEARTBEAT ) ? $key : $lock );
	}

	/**
	 * The plugin's due events in the request that the entry sent (entry_request()), as the
	 * maintenance releases them (FileMaintenanceGate::ready_events()), with a tick due at the given
	 * second where they hold none.
	 *
	 * @param array<mixed> $ready Due events by time.
	 * @param int          $at    Unix time of the tick, where one is added.
	 * @return array<mixed> Due events by time.
	 */
	private static function with_tick( array $ready, int $at ): array {
		foreach ( $ready as $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ self::TICK ] ) ) {
				return $ready;
			}
		}
		$hooks               = is_array( $ready[ $at ] ?? null ) ? $ready[ $at ] : [];
		$hooks[ self::TICK ] = [
			self::NO_ARGUMENTS => [
				'schedule' => false,
				'args'     => [],
			],
		];
		$ready[ $at ]        = $hooks;
		ksort( $ready, SORT_NUMERIC );
		return $ready;
	}

	/**
	 * Lets wp-cron.php unschedule a tick that WordPress's queue does not hold, as the one that the
	 * request that the entry sent got (with_tick()): there is nothing to remove, and WordPress would
	 * write the unchanged queue, answer that it could not be saved, and log that. A tick that the
	 * queue holds is unscheduled as WordPress does it.
	 *
	 * @param mixed $pre       What an earlier filter answered, null for nothing.
	 * @param mixed $timestamp The event's time.
	 * @param mixed $hook      The event's hook.
	 * @param mixed $args      The event's arguments.
	 * @return mixed True where the queue holds no such tick, otherwise what came.
	 */
	private static function unscheduled( mixed $pre, mixed $timestamp, mixed $hook, mixed $args ): mixed {
		if ( null !== $pre || self::TICK !== $hook || [] !== $args || ! is_int( $timestamp ) ) {
			return $pre;
		}
		$queue = _get_cron_array();
		return isset( $queue[ $timestamp ][ self::TICK ][ self::NO_ARGUMENTS ] ) ? null : true;
	}

	/**
	 * Whether the site can request its own wp-cron.php, cached for a day.
	 *
	 * @param bool $fresh Ignore the cache.
	 * @return bool|null True if it works, false if blocked, null if not yet known.
	 */
	public static function loopback_works( bool $fresh = false ): ?bool {
		$cached = get_transient( 'backups_for_restic_loopback' );
		if ( ! $fresh && in_array( $cached, [ 'yes', 'no' ], true ) ) {
			return 'yes' === $cached;
		}
		if ( ! $fresh ) {
			return null;
		}
		$response = wp_remote_get(
			site_url( 'wp-cron.php' ),
			[
				'timeout'   => 10,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter for requests to the site itself.
			]
		);
		$works    = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		set_transient( 'backups_for_restic_loopback', $works ? 'yes' : 'no', DAY_IN_SECONDS );
		return $works;
	}
}
