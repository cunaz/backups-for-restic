# 0011 · Scheduling and progress on shared hosting: WP-Cron, loopback chaining, external ping
Status: accepted (revised for 0018)
Date: 2026-11-09

## Context
Shared hosting offers no system cron for WP-CLI; at best a control-panel cron that can fetch
a URL. WP-Cron runs inside web requests and only when the site has visitors. Some hosts block
loopback requests. The native engine needs many short slices of work (ticks) per backup.

## Decision
- The runner advances jobs in bounded ticks (default 20 s, capped by `max_execution_time`).
- **Loopback chaining**: while work remains, the runner schedules `backups_for_restic_tick` for
  now and calls `spawn_cron()`, so the next tick starts within a second. WordPress' own
  `doing_cron` lock and the plugin's `flock` prevent overlap. Chaining can be disabled.
  Only a tick that advanced a job which still has work chains (`TickReport::should_chain`).
  A tick that found the runner busy, or a job waiting out its back-off after a retryable
  error (30 s, doubling up to five failures), does not chain: otherwise every request would
  start the next one until the lease or the back-off ends, which a host can count as a
  request flood.
- **Resuming**: a job that no request carries on is never lost. Its state is saved after
  every tick, and a tick holds the job's lease for its budget plus 60 s. When a chain breaks
  (a killed request, a blocked loopback, a back-off), the next heartbeat, admin poll or cron
  ping takes the job up again once the lease has expired or the back-off has passed.
- **External cron ping**: the documentation and the Doctor recommend a control-panel or
  external cron fetching `wp-cron.php?doing_wp_cron` every 1–5 minutes, optionally with
  `DISABLE_WP_CRON`. No plugin-specific URL or token exists.
- **Admin polling** performs short ticks while an administrator watches a job.
- A recurring heartbeat (5 minutes) creates due jobs, detects expired leases, refreshes
  repository locks and sends stale notifications.
- WP-CLI (`tick`, `backup --wait`) is supported where available but never required.
- **Gentle CPU mode** (`advanced.cpu_throttle = gentle`, for hosts that limit CPU time per
  request or per minute): each tick gets half the budget, and the engine rests a tenth of a
  second after every quarter second of work, between units of work and inside the long
  ones (the chunks of a large file, the pieces of a large pack). Rests lower the average
  load; they cap no single stretch of work, so a host's per-request limits still apply.
  Jobs take longer and resume as above.

## Consequences
- Works everywhere WordPress works; fastest with chaining or a cron ping.
- No new public surface: `wp-cron.php` is WordPress' own.
- Long first backups are expected and explained in the wizard.

## Alternatives considered
- **Secret trigger URL**: a long-lived bearer secret in URLs for little benefit over
  `wp-cron.php`.
- **Requiring system cron and WP-CLI**: excludes the target audience.
- **Action Scheduler**: see ADR 0002.

## As built (2026-11)
- Chaining does not call `spawn_cron()`. `WordPress\Cron::chain()` schedules
  `backups_for_restic_tick` for now, writes WordPress' `doing_cron` lock itself and sends a
  non-blocking request to `wp-cron.php`. Unlike `spawn_cron()`, that also works from inside
  a `wp-cron.php` request and more than once a minute; the running cron request sees the new
  lock holder and stops after its current event.
- Disabling chaining (`advanced.loopback_chaining: off`) turns `Cron::chain()` off in every
  place: after a tick, and after a job was created through REST or WP-CLI. No tick event is
  scheduled then and `wp-cron.php` is not requested. A job advances with one tick per
  heartbeat, every five minutes, and with the ticks of an open admin page; an external cron
  ping makes the heartbeat fire on time but starts no tick of its own.
- The heartbeat runs the append-only probe when it is due, starts the jobs that are due,
  runs one tick when a job is active and hands waiting notices to the mailer. It refreshes
  no repository lock.
- The wizard says that the first backup uploads everything once and names no expected
  duration: the plugin does not know the size of a site before it has walked it. From the
  second backup on the progress is measured against the bytes the last backup of the
  repository went through, and the admin page shows a bar and the minutes left at the
  speed so far (since 2026-11-11). A walk of the site before the first backup, only to
  have an estimate, was rejected: on shared hosting it costs ticks that the backup needs.
- Since 2026-11-11 the tick deadline holds back regular steps only. The cleanup steps of a
  job (release the repository lock, remove working files) run in the tick that reaches
  them, also past the deadline, and a request to cancel that arrives while a step ends or
  fails is turned into the cleanup by the same tick. The reason is deactivation: it asks
  the job to cancel and no later tick comes, so a job left between its cleanup steps would
  keep its lock in the repository for half an hour and stay active with nobody to finish
  it. The price is a request that can outlast its budget by the time limits of the
  cleanup's own requests. The same holds when the request finds the work done and only the
  result left to record: the tick records it and cleans up, also past the deadline.
  Recording asks the server for nothing it could not do without: a check keeps its counts
  and first findings with the job when it ends, and the size of the repository is left out
  when the listing fails.
- Since 2026-11-11 notices are handed to the mailer by one request at a time
  (`notify.lock`, [ADR 0014](0014-file-based-job-store.md)). A request that finds another
  one sending leaves its notice in the outbox; a later heartbeat tries it, instead of this
  request at once. How soon that is depends on WP-Cron like every heartbeat.
- Since 2026-11-12 startup first checks the stored options layout number. If it is newer
  than this plugin understands, or recording the initial number fails, no operational
  hooks are registered: cron callbacks, heartbeat processing, REST routes and WP-CLI
  commands remain inactive. An administrator notice explains how to recover. Scheduled
  events left by an earlier version therefore do not advance jobs through this plugin.
  Deactivation always unschedules its events; with a newer options layout it then leaves
  jobs and repository locks alone, because stopping a job would interpret those options.
  Restoring a compatible plugin version resumes normal startup. This exception to cleanup
  on deactivation is covered by the WordPress integration tests; see also the layout
  contract in [architecture §18](../02-architecture.md#18-versioning-upgrades-and-uninstall).
- Initial layout recording inserts only if the option is absent, with a database
  uniqueness check that never updates an existing value. A competing initial writer is
  accepted only if the resulting number is supported. A malformed marker is retained
  and keeps startup inactive; deactivation then leaves jobs and locks alone just as for
  a newer marker. The administrator notice distinguishes these cases from a refused
  first write. Future migrations still need to exclude requests running older code;
  initial recording provides no lock around an entire request.
- Since 2026-11-21 a recorded time that lies more than an hour after the current time
  counts as recorded by a clock that was wrong (`SchedulePolicy::ahead()`). The heartbeat
  only ever raised a handled slot, so after a server clock was ahead, as on a virtual
  machine restored with a wrong clock, and was set back, no scheduled job started until the
  clock caught up, and the stale notice never came because the age of the last backup was
  negative. Now the heartbeat puts a handled backup, prune or check slot that lies ahead
  back to the current slot of its schedule. The current slot counts as handled, because a
  job ran while the clock was ahead; the schedule goes on with its next slot. The notifier
  counts the age of the backups from the moment it finds the time they would count from
  ahead, until a newer backup or another repository replaces that record: the clock
  coming within the hour of the wrong time does not end it, or the age would count from
  the wrong time again. It reports the setting back once by e-mail (§14 of the
  architecture). A handled slot needs no such memory: once it is put back, the wrong
  value is gone. With a
  clock that only moves forward nothing recorded lies ahead of it, so this never happens
  in the normal case, daylight-saving changes included: they move no Unix time. The hour
  keeps what a correction of the clock back by up to an hour leaves ahead (NTP, a leap
  second, servers of one site that differ, a clock kept in local time that steps back the
  hour of a daylight-saving change), so the slot it handled does not run a second time.
  A correction back by more than an hour can run the most recent slot once more.
- Since 2026-12-07 three rules hold for the chain; [ADR
  0043](0043-atomic-mysql-database-exchange.md) gives the reasons. `Cron::chain()` sends its
  request as WordPress sends its spawn, through the `cron_request` filter: where a filter
  points it away from this site's `wp-cron.php`, nothing is sent, and where WordPress answers
  with an error, as for a request that a filter refused, nothing went either; both count as a
  request that did not come. While a job holds the site in maintenance for its database
  exchange, or the exchange's attempt has begun, no chain request goes but the one that the
  entry into maintenance sends, whose key the job holds. A poll of the admin page that this
  maintenance admitted ticks at once, with a whole tick, where other polls tick at most once
  every five seconds, for five seconds.
- Since the evening of 2026-12-07 the request that the entry into maintenance sends runs its tick
  whatever WordPress's queue and lock hold when it arrives (`Cron::entry_request()`): the
  request to `wp-cron.php` that the job's marker admitted, with the key that the entry saved
  with the job, and the first with that key to arrive. `Cron::chain()` schedules the tick event
  where its request's copy of the queue shows none and writes the lock through its copy of the
  options, and both copies are those that the request loaded as it booted. A request of the
  chain from before the maintenance that ends in the same moment runs the event that the copy
  still shows and deletes its own lock, so that the entry's write stores nothing; a sender past
  the check in the same milliseconds takes the lock after the entry. Either way `wp-cron.php`
  ran nothing in the entry's request, and a job whose maintenance no other request came to ended
  as unadmitted, as on CI on 2026-12-07. In that request alone `wp-cron.php` now gets a tick due
  at the second in which the request booted where none of the plugin's is due, which it
  unschedules without a write, and WordPress's lock reads as the request's key until the first of
  the plugin's events begins. Its looks at the lock after each event and at its end read the
  lock as stored, so the request stops after its tick where another holds the lock, and deletes
  no lock but its own. [ADR 0043](0043-atomic-mysql-database-exchange.md) has the reasons.
