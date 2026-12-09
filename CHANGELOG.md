# Changelog

All notable changes are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[semantic versioning](https://semver.org/).

## [Unreleased]

### Added
- The oldest supported database servers are MySQL 8.0 and MariaDB 10.6, the first releases
  with atomic, crash-safe DDL ([ADR 0044](docs/adr/0044-oldest-supported-database-servers.md)).
  On an older server a database rehearsal and the review of a table exchange are refused
  before anything is written, with the code `database_server_unsupported` and a text that
  names the server's version, the oldest supported releases and the manual SQL import of the
  recovery guide. Backups go on there and keep the database as plain SQL, and each backup's
  result says so. The Environment tab, Site Health and `wp backups-for-restic status` name the
  server's version and say where it stands before a restore is asked for. The table exchange
  still needs MySQL 8.0.22 or later, and its review now names what it needs from the server.
  CI runs the database suite on MySQL 8.0.46 and MariaDB 10.6.28 and 10.11.20, whose jobs give
  the server a certificate, and the dump's tests on MySQL 5.7.44.
- Eligible MySQL installations can exchange a reviewed snapshot database in one atomic operation, preserve the destination administrator, address and backup configuration, bring back the snapshot's roles, active plugins and scheduled events, and undo the exchange for 24 hours. The database report explains manual recovery on MariaDB and other incompatible installations.
- File review runs as a resumable job, serves entries in pages, and checks identities and contents before applying or reversing an approved change. WP-CLI can resume an interrupted job and undo file changes if an installed plugin breaks WordPress.
- `wp backups-for-restic recovery-kit` exports an audited copy of the recovery instructions. Writing credentials to a file or pipe requires `--force`.
- Selected files can be staged from the snapshot browser or WP-CLI and downloaded through single-use forms. Completed restores can include ZIP archives and a database rehearsal report.
- Administrators can preview and confirm live file changes and review an undo within 24 hours. The fresh-install wizard maps verified snapshot content and uploads to the receiving site's paths.
- The package builder can produce a reproducible ZIP for installation from the WordPress dashboard.
- A snapshot reader for the upcoming restore browser: filter by site, read one directory
  without following links, and read the site's manifest under a shared repository lock.
  Encrypted tree caches share the existing cache limit with the index. New backups record
  where their manifest lives so that a different installation can find it after a move.
  Long snapshot lists refresh their shared lock while reading and keep only matching site
  metadata. Repeated tree-cache reads avoid rescanning the cache directory. The search for
  the manifest of an older snapshot stops after five seconds per call, not counting the
  time to load the index, and continues from the tree cache on the next one. An index too
  large for the cache limit no longer removes the cached trees, and temporary tree and
  index files of ended requests are removed after a minute. A private directory reached
  through a symbolic link is backed up under its real path, so that the manifest and the
  database dump are in the snapshot and the recorded location names them.
- Snapshot details report damaged repository trees. The command-line listing preserves
  original link-target bytes and omits malformed modification times.
- REST routes and a command that read snapshots: `GET /snapshots` takes a scope (this
  site's snapshots by default, or all of the repository), `GET /snapshots/<id>` answers
  one snapshot with the site's manifest, and `GET /snapshots/<id>/tree` answers one
  directory in pages of at most 1000 entries. Names that are not valid UTF-8 are shown
  with replacement characters, and every entry carries a token that names its path byte
  for byte. `wp backups-for-restic ls <snapshot> [<path>]` prints a directory and quotes
  names that could control the terminal.
- A snapshot browser in the Snapshots tab: this site's snapshots or the whole repository,
  a snapshot's details and the site it holds, and its directories one at a time with
  further pages and a path back up. Links are shown with their target and are not
  followed, and a name that cannot be shown exactly is marked. Files and directories can
  be ticked; the selection is listed and kept for the restore that follows in a later
  version. What lies in a ticked directory is shown as ticked with it and counted once, and
  the selection ends at the 256 paths that a restore takes. A locked repository gets its
  own message and a button to try again.
- The list of this site's snapshots says for each one whether the next cleanup keeps or
  removes it (`retention` in `GET /snapshots`). The preview uses the policy and the
  grouping of the forget job, removes nothing, and is renewed when a retention setting is
  saved: a cached list is only used under the retention settings it was read with.
- Restore engine foundation: several selected paths retain their original layout in empty
  private staging, with resumable planning and disk-space checks before writing. Reads hold
  a shared repository lock, grouped downloads authenticate every blob, and links/special
  files are recorded instead of created. Staged files are `0600` and staged directories
  `0700` whatever the snapshot recorded; the original modes are kept in the report. The
  repository lock is asked for once per tick and before and after a refresh, as backups do,
  so a refresh never replaces a lock that another client removed. WordPress restore jobs
  and screens still follow.
- Restore jobs: `POST /jobs` with `type: restore`, a snapshot ID and optional paths restores
  the selection into a staging directory of the job in the private directory, with
  progress, in resumable steps like a backup. A restore that fails or is cancelled removes
  what it staged and releases its repository lock. While a restore runs, scheduled jobs
  wait. Screens, the WP-CLI command and the download of staged files still follow.
- Restored files do not stay: they are removed 24 hours after the restore finished, or
  after the number of hours set under Settings → Restore (1 to 168). The heartbeat removes
  them, and also what a restore that did not succeed left behind. `GET /restores` lists
  what is staged with its size and time of expiry, and `DELETE /restores/{id}` removes one
  directory at once.
- Building blocks for downloading restored files, without a visible function yet: a zip
  writer of the plugin's own that needs no PHP extension and continues after an interrupted
  request, and download tokens that are valid once and for one hour.
- The dump catalog temporarily requests quoted table/view definitions, including when the
  server disables `sql_quote_show_create`, and restores the site's session setting afterwards.
  It reads schema under the dump's SQL mode so compatibility modes cannot omit table options.
  Database imports also enable quoting for their ownership checks and restore it after each tick.
- Database rehearsal imports staged table data into separate InnoDB tables, with checked
  SQL and resumable transactions. The administrator can download its comparison report.
  It also handles tables containing only generated columns and fixed-format MyISAM
  sources. It reads SQL statements up to 16 MiB; a larger one, which a backup writes for a
  row too large to share a statement, is restored with a command-line client.
- The stored settings and every job carry a layout number, so that later versions can
  convert them. A version installed over a newer one stays inactive and says so instead of
  acting on settings it may misread. The plugin also stays inactive if the database refuses
  to record the first layout number. Unreadable job documents are kept and block new jobs
  and repository changes until a compatible version can read them.
- A running backup shows a progress bar and the minutes left, measured against the last
  backup.
- The dashboard shows how much the repository holds, measured after every backup and
  every prune.
- WP-CLI: `settings list`, `settings get` and `settings set`, `cancel` and `logs`.
- The plugin records when the recovery kit was shown and to whom; the Settings tab shows
  the latest time, and the action `backups_for_restic_recovery_kit_shown` fires.
- The environment checks and Site Health point out a JIT compiler that is switched on,
  and a repository server that does not answer from this host.
- Settings → Repository: forms to enter the REST password and the repository password
  again, for example after the security keys in `wp-config.php` changed, and to upload or
  remove the CA certificate of the server. Values that `wp-config.php` defines are marked.
- On hosts where a site cannot request its own address, the browser of the administrator
  checks that the working directory is not served, in the setup wizard and on the
  Environment tab. Before, the check stayed "could not be verified" on such hosts.
- E-mail notifications: the first failure of a backup, forget, prune or check, once when
  backups become stale (36 hours by default, at least one and a half backup intervals), once
  when they work again, every check that finds damage, and an automatic switch to retention
  mode external. Unsent notices are retried.
- Dashboard cards for old snapshots, unused data and the repository check, with buttons;
  notices for check findings, the switch to external retention and the proposal to switch
  back. A check with findings is also shown on every admin screen and in Site Health.
- Prune estimates the space that only a full `restic prune` from another computer reclaims.
- A daily append-only probe by the heartbeat, so a switch back is proposed even when no
  forget or prune job runs.
- Settings for old snapshots, maintenance and notifications; a gentle CPU mode for hosts
  with CPU limits; a cache size limit, a cache size display and a button to clear the cache.
- `readme.txt` for WordPress.org and guides for cron jobs and for an own rest-server.
- Maintenance jobs: forget after every successful backup, prune and check on their schedules,
  and on demand from the REST API and WP-CLI (`forget`, `prune`, `check`). Forget and prune
  detect append-only servers first and then switch retention to external without deleting
  anything; switching back needs an administrator. A check with errors raises a lasting alert.
- Repository check: index files, packs, snapshot trees and a random share of packs downloaded
  and verified completely, resumable in short ticks; it reports the damage `restic check`
  reports.
- Prune without repacking: deletes the packs no snapshot uses, resumable in short ticks under
  an exclusive lock, verified against `restic prune` and `restic check --read-data`.
- First backup in WordPress (Milestone 1): setup wizard for an own restic REST server or a
  hosted one such as BorgBase, with connection test, append-only detection and an optional CA certificate; a new
  repository with a generated password or an existing one unlocked in the background; a
  recovery kit shown once and later only after re-entering the WordPress password.
- Backup jobs in resumable ticks on WP-Cron with loopback chaining, admin polling and a
  five-minute heartbeat that starts scheduled backups; one job at a time; cancellation.
- Database dump streamed into the snapshot per table, resumable per page, importable with
  `cat *.sql | mariadb`; site manifest; default excludes for caches and other backup
  plugins' archives.
- Encrypted secret store keyed by the salts in `wp-config.php`, with constants that override
  it; settings schema with validation; private working directory with an HTTP exposure
  check; local encrypted index cache.
- Dashboard, snapshots, settings, environment checks and logs in the admin area; Site Health
  tests; WP-CLI commands `doctor`, `backup`, `tick`, `status` and `snapshots`; uninstall
  removes everything except the repository.
- Database and WordPress integration test suites, a disposable test site script, and PHPStan
  rules that keep the core free of WordPress and `Secret::reveal()` on a reviewed list.
- Engine core (Milestone 0): pure-PHP implementation of the restic repository format
  (format 1, and format 2 when PHP has `ext-zstd`), REST backend with
  append-only detection, resumable backup and restore, forget with restic's policy
  semantics, and locking that restic respects.
- Poly1305 in pure PHP: the engine needs nothing from sodium.
- Conformance suite with the restic CLI (0.19.1, 0.18.1, 0.14.0) and rest-server as oracle,
  including a 300 MB streamed database dump and every server status code the plugin maps.
- Built-in structure-aware fuzzer for every parser that reads server data.
- Benchmarks with the Milestone 0 gates, mutation testing configuration, a PHPStan rule
  that keeps the engine core free of WordPress, and CI workflows.

### Changed
- Exclude patterns are compared name by name, as restic compares them: each name of a pattern
  with one name of a path, by the plugin's own comparison, which answers the same on every
  server, where `fnmatch()` compared the whole path. `*` and `?` no longer reach across a `/`:
  `wp-content/*.log` leaves out the logs directly in a `wp-content` folder and no longer those
  of every plugin below it, and `themes/*/cache` the `cache` folder of each theme, not every
  `cache` folder at any depth below `themes`. `**` stands for any number of folders, none
  included, so `uploads/**/tmp` now also leaves out `uploads/tmp`. `?` stands for one character,
  also where it takes more than one byte in UTF-8. Classes such as `[[:digit:]]` are not known
  (write `[0-9]`), and a `/` between brackets ends a name. Patterns that name files or folders,
  such as `cache`, `*.log`, `.htaccess`, `wp-content/cache` or a path from `/`, leave out what
  they left out before. The settings page explains the patterns under the field, and
  docs/02-architecture.md §6.1 describes them and how they differ from restic's `--exclude`
  (issue #92).
- The answer to the confirmation of a live file change or database exchange by a login session
  no longer carries `control_token`: the cookie `bfr_file_control` carries the control of the
  job, the control of the browser's login session (docs/02 §13.2). A client without a login
  session, such as one with an application password, still gets the token in `control_token`,
  and so does a confirmation whose answer cannot set a cookie, as output has begun before it,
  where the request does not present the control of its login session.
- The Restores tab lists the database restores whose private tables are on another database
  server or in another database (`GET /database-changes/foreign`) and offers the review and
  discard of their binding, also from the undo of such a restore, so that a site that moved to
  another database can start a database restore again without shell access. Every name is
  shown as text, escaped where it does not print. After a discard, the Restores tab lists the
  binding under "Discarded bindings" with the private tables that are left to remove by hand,
  and `wp backups-for-restic database-discarded` prints them, for 90 days or until they are
  marked as taken care of; until then the job history keeps that job and its log, which its
  card opens. While another request holds the lock of the job runner, marking them changes
  nothing and says so. After a lost answer to the confirmation, the page shows the result of a
  discard that the server recorded, also of several and also where the server records it after
  the page has read the lists once, and where the lists answer more slowly than the page
  reads them: it reads them again only once its last reading has answered, or thirty seconds
  after it began where it has not. Until it knows,
  that review offers nothing, and after four readings that answered without the outcome it says
  so and how to find it out. It stops asking, and says why and what to do, where the list of
  bindings says that the account may no longer read it, and after ten readings in a row whose list
  of bindings failed or did not answer. Each outcome stays on the page beside the others, a
  discard of a binding that the site's database holds again closes its review, and a discarded
  binding gets no undo card from an older answer of the list of undoable changes. When a review or a confirmation is refused because another session
  discarded the binding, or the binding changed, and when the preview of an undo says that the
  exchange is no longer available, the tab reads its lists again, so that no card goes on
  offering what is gone. After a lost answer to marking the tables it reads the lists
  again; an older answer to any list of the Restores tab that arrives after the list of a newer
  one was shown, or to a reading sent before the page read the lists again after a change,
  changes nothing, while a list that answers after a newer reading failed is shown, with the
  outcome that it carries, and
  "Show the log of this job" reads the log once at a time. So does a row of the Logs tab, where
  a failed read showed nothing; it now says so in place of the log.
- An end that does not fit into an integer, which only a change of a job document leaves, was
  shown as "Invalid Date" on the Restores tab and as the year 292277026596 in WP-CLI; both say
  now that there is no end. A time of a discard past every date, the record behind such an end,
  is left out instead of shown as "Invalid Date" or the year 292277026596.
  On a site under `DISALLOW_FILE_MODS`, where WordPress gives no
  account the capability `update_core` that a discard needs, the page says so and names the
  WP-CLI command that can, instead of only saying that the account cannot. A discard that meets
  another request's lock of the job runner keeps its confirmation form and says that the review
  is still valid.
- Backups for restic requires 64-bit PHP. On 32-bit PHP, activation stops before the
  first backup. Existing installations retain their settings and local restore data.
- The snapshot list of the admin page shows the snapshots of this site; those of other
  sites and clients in the same repository are listed with `scope=repository`. Listing
  snapshots now takes a shared repository lock, so it answers "repository locked" while a
  prune holds its exclusive lock.
- Prune and check examine index files one pack at a time, and prune rewrites them without
  retaining every decoded blob. Prune loads its index cache under the repository lock and
  releases the blob index after marking. Check streams the server's pack listing to a
  private disk table and compares it in resumable batches.
- Index downloads and cache reads check the space needed for encrypted input before
  allocating it, so the next index file can be refused with `index_too_large` before
  decryption exhausts the process. Truncated cache pieces are rebuilt instead of causing
  repeated capacity refusals, and a zero-byte index is rejected before download.
  The check checkpoint layout is now version 3; an older in-progress check must be cancelled
  and started again.
- The list of everything in the repository takes less than half the memory it took, and
  reading it from the local cache a fifth. Index-only measurements suggest that roughly a
  million stored pieces could fit under a PHP memory limit of 128 MB, depending on the
  site's baseline memory use; complete WordPress backups at that size remain to be
  measured. When memory is tight, the backup uploads smaller packs than configured. A
  repository that is still too large ends the job with a clear message.
- The setup wizard lists an own restic REST server first and preselects it; BorgBase is the
  second option, and `repository.server` defaults to `rest-server`.
- Retention needs `keep.within` of at least one day or `keep.last` of at least 1. The
  settings refuse anything below (`retention_floor`), and a forget job that finds such a
  pair stored fails without deleting anything.
- A notification that could not be sent is tried again after 15 minutes, 1 hour, 6 hours
  and 24 hours, not at the next four heartbeats. It is dropped after the fifth refusal or
  after two days.
- With `advanced.loopback_chaining` off, creating a job no longer requests `wp-cron.php`;
  the heartbeat and an open admin page advance the job.
- Prune streams its pack listing to a private file and processes it in resumable batches.
  Unindexed pack IDs stay on disk, so a large listing cannot exhaust PHP memory by itself.
  The complete listing is validated before any index rewrite or deletion begins.
  A live pack missing from that listing stops prune before it can remove an unindexed
  recovery copy of the missing data.
- Prune also deletes the data that a cancelled or failed backup left on the server without
  ever listing it, as `restic prune` does. Until now only a prune from another computer
  removed it.
- `BACKUPS_FOR_RESTIC_REPOSITORY_URL` and `BACKUPS_FOR_RESTIC_REST_USERNAME` in `wp-config.php`
  pass the checks of their settings, as a value saved on the settings page does: a text of at
  most 2,048 or 255 bytes, valid UTF-8 without a line break or another control character. One
  that fails them still wins over the stored setting, which then stays empty: until the
  constant is corrected or removed, a job that needs the repository is refused (a backup,
  forget, prune, check, restore to staging or unlock; entering the repository password is
  refused before anything is stored), a job that the schedule starts stops at its first step
  with "A constant in wp-config.php is not valid.", as does a job that reaches the repository,
  the recovery kit is not shown and the setup cannot be completed. The preview, the apply and the undo of the live changes of a staged restore need
  neither setting and still run. The Environment tab, `wp backups-for-restic doctor` and Site
  Health name the constant and what is wrong with it, never its value. Before, the value was
  used as it was, and one that is neither a text nor a number counted as not defined, so the
  stored setting applied (issue #96).

### Security
- On a file system that takes several spellings for one name (a folder with case folding on
  Linux, NTFS, APFS), the review of live file changes asks the file system whether a name is
  the entry it claims to be: an entry whose name the live folder holds only in another
  spelling is refused (`equated_destination`) and the preview shows both paths with every
  character outside ASCII escaped, or the refused path alone, with the same advice, where it
  does not find the other: in a folder of more than 2,048 names, which it searches only among
  the names that differ in case, in an accent or in a character that does not print, and a
  background preview only until the end of a run of the worker, or in a folder that changed
  since it was read. Two new paths of one restore that differ only in a way
  that some file systems ignore are refused (`equatable_destinations`), on every file system:
  a preview refuses both, each naming the other, a background preview and the listing of
  `wp backups-for-restic apply-plan` the later, naming the earlier, and neither preview can be
  applied. The listing compares the new entries of each folder as it prints them, up to 16,384
  of a folder and the folders above it at a time, and refuses a further one
  (`uncompared_destination`). A restore whose working directory takes two
  paths of the snapshot for one stops with `staging_names_equated`, names both paths in the
  job's log, and writes over neither (issue #90); where it cannot read the folder to its end
  within one run of the worker, it stops with `staging_folder_unread` and names the one path.
  Before, a preview of `straße.jpg` into a casefolded folder that
  held `strasse.jpg` planned a replacement, and the apply wrote the snapshot's file over
  `strasse.jpg`; two new names such as `café.jpg` composed and decomposed were both planned,
  and the apply stopped under maintenance at the second with `file_changed_after_review`;
  and such a restore stopped as `repository_damaged`. Where an earlier version applied files
  to such a file system, look for live files whose name is another spelling of a path that
  the apply restored, such as `strasse.jpg` where the snapshot held `straße.jpg`: such a file
  may hold the snapshot's content. Within 24 hours the undo of that apply restores it where it
  is still as the apply left it; the undo keeps a file that changed since. Take such a file,
  and any file after those 24 hours, from a backup made before the apply. An apply that
  stopped with `file_changed_after_review` left the entries that it had changed, which its
  undo reverts. The cost: on a file system that keeps such names apart, two new names in one
  folder that only such a difference separates, and without the intl extension also two new
  names that differ only in letters outside ASCII, such as `Müller.pdf` and `Möller.pdf`, now
  need a restore of each.
- An unlock derives a key for at most 20 key files, the first that the server lists, as restic
  does. It derived one for every key file listed, so a server that listed many key files with
  the most costly parameters that the plugin computes kept an unlock busy for as long as it
  listed them. Where none of the 20 opens and the server lists more, the job ends with
  `too_many_keys`; remove keys that are no longer used with `restic key remove` (#95).
- The undo of live file changes through WP-CLI is bound to a review that the command printed,
  on a terminal or by its digest: on a terminal, `wp backups-for-restic undo` prints the review
  and asks; without one it undoes only with `--digest` and the digest of a review that an
  earlier run printed, and only while the review made again has that digest, which it keeps
  while every entry is decided as before. Before, `--yes` or a piped `y` confirmed it, bound to
  no review: a script undid whatever the review said. For a script: `--yes` is
  refused and the command undoes nothing; run it once, take the digest that the review prints
  (`Digest of this review: …`), and run it again with `--digest=<digest>`. A bare or empty
  `--digest` is refused too. It asks only where its input and its output are both a terminal,
  and so does `wp backups-for-restic database-discard` for the typed site address: with the
  output redirected into a file, the review and the prompt went into the file unseen, and a `y`
  or the site address typed on the terminal still undid the apply or discarded the binding.
- A live database exchange runs only in a request that WordPress started in its maintenance
  and that the maintenance gate admitted, which loads this plugin as its only regular plugin
  (must-use plugins, drop-ins and `wp-config.php` load as in every request): the job's WP-Cron
  tick, a tick of the admin page with the job's control token, which a database apply and undo
  now get as a file change does, or the plugin's WP-CLI command. Before, the request that
  entered maintenance ran the exchange and went on with the code of every plugin that was
  active when it started: WP-Cron ran the other due events of its list against the restored
  database and rescheduled them into its cron array, and every request ran its plugins'
  shutdown hooks there. The tick that enters maintenance now ends there, and enters it only
  where the plugin brings that request at once: on a site whose request to itself arrived during
  the job, the entry sends that request itself, whatever request entered and once; the Restores
  tab with the job's control token sends its next tick at once; and the plugin's WP-CLI command
  at a terminal says to run it again. A request that the maintenance admitted waits for the
  runner as long as no attempt has begun and the marker holds the site, and ends at once when
  another one has begun, a second run of the command too; a heartbeat whose tick put the site
  into maintenance leaves its notifier and cleanup for the next heartbeat. Whether the site
  requests itself rests on the plugin's own requests to itself that arrived after the job was
  confirmed: not on a probe that waits for its answer, which hosts that drop the site's requests
  that do not wait pass, nor on WordPress's own spawn; on such a host the job waits with the site
  up. The plugin's requests to the site itself go through WordPress's `cron_request` filter, so
  that they take the route that a filter gives WordPress's spawn, such as the credentials of HTTP
  authentication; a request that the filter points away from the site's `wp-cron.php` is not
  sent, and none follows a redirect. A request counts from the moment at which it began, and
  only where `wp-cron.php` ran its tick or heartbeat, which needs WordPress's lock of WP-Cron to
  hold its key; a review's probe, which runs nothing, counts by its own key without that lock,
  once and within a minute of its sending. The entry into maintenance asks once whether the site requests itself,
  saves the key of the request that it sends with the job before the request goes, so that a
  tick that dies after the sending is counted and tried again, keeps that key in a record of its
  own, whatever the plugin sends or what arrives after it, and where that request could not be
  sent and the entry counted on it alone, the site leaves maintenance at once (where the tab with
  the job's token or the command entered maintenance, their next request runs the exchange);
  while the site is in maintenance for an exchange the
  plugin sends no other request to the site itself. Any other tick, such as a cron
  service's request to a site that does not request itself while the tab is closed, leaves the
  site up: the job waits, says what for, and once it has waited for 15 minutes its next tick
  stops it with `database_exchange_unadmitted`, after which the next review says that the site
  does not request itself. Where the
  site is not known to request itself, the review says before the confirmation that the tab has
  to stay open until the exchange has run, or that `wp backups-for-restic tick --until-idle` has
  to run at a terminal and `wp backups-for-restic tick` again when it says so, and the tab with
  the job's token says so while the job runs, until the site is known to request itself; where
  nothing is known, an applicable review sends a probe to the site itself, which runs nothing and
  leaves WordPress's lock of WP-Cron alone and counts once, within a minute; where none comes, the
  reviews of the next hour send none. A database marker stops
  holding the site a minute after its last renewal; the request that runs the exchange renews it,
  every second while it waits for earlier requests, once more before it accepts a quiet interval
  and under the write barrier before the RENAME, each time in one step with a look that answers
  whether the marker held until the renewal, and only while the job's maintenance is still the
  entry that its attempt began in: no ordinary request boots before the last look, and one that
  boots after it waits for the write barrier and reads the restored generation, since no exchange
  runs where a persistent object cache is in use. Where the marker lapsed while that request was
  held up before its last look at it, under the write barrier right before the RENAME, or the
  request stopped in its attempt before its RENAME, or came and began none, the site leaves
  maintenance without the exchange and the job tries again (`database_exchange_lapsed`, whose hint
  points to the job's log for the cause); so does a request that finds an attempt begun in its
  maintenance, which is the only attempt of it, also one that stopped in its first renewal, since
  an attempt is recorded before it, and one that cannot read the job when it is to renew the
  marker; an attempt whose RENAME committed and whose reply was lost changed the tables, and the
  next tick recognises that exchange and completes the job (below); where no
  request comes, the next tick leaves maintenance and stops the job before it changes a table. While a database apply or
  undo waits for its exchange, another job is refused with a text that names it and what it
  waits for, not as if a backup were running; that text and the job's step say that it waits for
  the request that WordPress starts in maintenance until that request began the exchange. The
  maintenance gate decides when WordPress boots a
  request: a later look at the marker, as WordPress's fatal error handler takes at the end of
  every request, admits nothing. A session that stays still ends the job after its first
  attempt and five more, each in a maintenance of its own after a back-off of 30 seconds,
  doubling. The wait for earlier requests begins in the request that WordPress started in
  maintenance, however late in the window it comes. It is over once the site's database
  account has had no other session for a second, and it gives up after what is left of that
  request's tick (20 seconds by default), at least five seconds and at most a minute. A
  request whose exchange may have committed and failed afterwards, as after a lost reply,
  drops what it cached of the options, so that it writes no cron array of the earlier
  database back. A capability that only a regular plugin or the theme grants the confirming
  administrator now stops the job at the exchange, as for a file change.
- The discard of a database restore binding whose private tables are on another database
  server or in another database is reviewed and confirmed as an undo is. Before, the REST
  route forgot the binding, and with it the undo of that restore, after the WordPress password
  alone, and WP-CLI after a prompt or `--yes`: nothing bound the decision to what the
  administrator had seen, and no site address was typed. Now
  `POST /database-changes/<id>/discard-review` says what the discard forgets and what stays:
  the database and server of the private tables and those that the site uses now, the table
  names, and whether the undo ends with it. Its digest and review token have to be confirmed
  with the typed site address and the WordPress password, and a binding that changed after the
  review is not discarded. The digest also covers the binding's saved table prefix and
  fingerprint, which the review does not show in full: before, a fingerprint changed to another
  valid one after the review left the digest as it was, and the discard of that review was
  accepted. A review of a discard made before this update, open on a page or printed for a
  script, is refused as one of a binding that changed: open it again, or let the script read the
  new digest. `wp backups-for-restic database-discard` prints the same review and
  asks for the site address on a terminal; a script passes both `--site-url` and the `--digest`
  of a review that an earlier run printed, and one without the other, or a digest without a
  value, is refused. `--yes` is refused, so a script of the earlier form stops with an error and
  discards nothing. The discard still drops nothing.
- A database restore binding whose saved server UUID or database name is missing or malformed,
  which only a change outside the plugin leaves, was counted as one of another server, so its
  discard was offered and would have forgotten private tables on this very server. Nothing
  can tell such a binding apart from this server's: its discard and its undo are refused
  (`database_binding_unreadable`), it is not listed for a discard, and a new database restore
  waits with that blocker. The same holds for a binding of fields that the plugin does not save,
  for one whose token or fingerprint cannot name its tables, which the list of bindings to
  discard offered although its review refused it, and for one whose saved exchange plan is not
  one that the plugin saves for it: of another database, server, table prefix or number of
  tables, or whose tables are not those of its prefix. Where the plan's database was connected
  and the binding named another, the discard was offered and would have forgotten both; on
  another server the review of a binding whose plan named another prefix, or whose binding and
  plan named one prefix while the plan's tables were those of another, listed private table
  names of another form than those of the plan's exchange (`bfr_r_` in place of `_bfr_r_`), and
  its discard forgot the binding of the tables that were there; on its own server such a record
  ended every backup of all tables, and a new database restore did not wait for it. A saved database name counts as malformed unless it has the
  form that the exchange takes (letters, digits and underscores, at most 64), the only form that
  the review of a database restore lets the plugin save: a name such as `site/` beside the
  connected `site` made the binding of this database another database's, and its discard was
  offered for the private tables here. A saved cleanup cursor past the binding's last table,
  which the plugin never saves either, made the expiry forget the binding without dropping
  anything, so that its tables stayed on the server named nowhere; it is refused with
  `database_cleanup_unreadable`, as are the other records of a cleanup that the plugin does not
  save.
- An interrupted database restore whose record the plugin cannot read, the binding or how far
  its cleanup got, held every new job for good, scheduled backups included: no heartbeat could
  remove its tables, its discard was refused, the plugin could not be deleted, and every text
  sent the administrator to the database connection. The heartbeat now records that once on the
  job, with a warning that names the tables, or how to find them, and the way out: drop them by
  hand, then move the job's folder out of `jobs/` and keep that copy. From then on backups and
  other jobs go on; a new database restore waits, the review of the discard and uninstall say
  what is the case, and uninstall refuses with a text that says what to do.
- The cleanup of an applied database restore whose recorded fingerprint was changed failed on
  every heartbeat as a database failure, with texts that sent the administrator to the database
  connection, and deleting the plugin was refused with the text of a cleanup that could not
  finish. Its witness carries the comment of another owner than the record names; the heartbeat
  now records it once as a cleanup that cannot go on from its record, as above.
- The cleanup of a database restore whose witness, the table that says which of its tables are
  live, was converted to another engine after the apply failed on every heartbeat as a database
  failure, with texts that sent the administrator to the database connection, and one that
  stopped before its exchange held every backup and every other job for good. The heartbeat now
  sees a witness of any engine and records it once as a cleanup that cannot go on from its
  record, as above; converting the witness back to InnoDB lets the cleanup go on.
- The expiry of a database restore forgot its binding when it could not prove the tables that
  were still there to be the binding's, for example after its fingerprint or its token was
  changed, or a cleanup cursor skipped tables, and the tables stayed on the server named
  nowhere. Before it forgets a binding, it now looks for the tables whose names or ownership
  comments carry the binding's token, and for those of its saved plan, and names what it finds on
  the job; it drops none of them. A binding without a plan whose token was changed names other
  tables than its own, and those stay unnamed.
- The names of private tables that a cleanup kept, because it could not prove them or because
  they were rebuilt after the exchange, were lost: the job history pruned the job that named
  them after `keep_jobs` later jobs, and deleting the plugin went on once the heartbeat had
  forgotten their binding. The job is now kept while it names such tables, the Restores tab
  lists them under "Private tables left by a cleanup" and `wp backups-for-restic database-left`
  prints them, and deleting the plugin is refused while one of them is in the database. The
  names are let go once the heartbeat sees the tables gone from the database and the server that
  held them, which the server has to say of each, or once the administrator marks them as taken
  care of; their absence from another server proves nothing, and so does a listing of the tables
  that shows none of them to an account whose grants are on single tables, for which deleting
  the plugin is refused as well where the tables were left in the database that the site uses,
  their job does not say where, or the server does not tell its identity. The mark covers the tables that were shown: the list gives each entry
  a digest, which the Restores tab sends with the mark and `--done` takes as `--digest`, and a
  mark of an entry that a cleanup has added names to since is refused. The tab and the command
  say beside the mark that afterwards the plugin can be deleted while the tables are there and
  that the job history deletes the job with its log, and the tab asks for a confirmation.
- A live database restore brings back the roles, the active plugins and the scheduled events
  of the backup. Before, it kept those of the running site, so a change made after the
  backup survived the restore: a capability given to a role reached every restored account,
  and a plugin activated since stayed active, which the review did not show. The exchange now
  keeps from the running site only its address, the WordPress database version, WP-Cron's
  lock, the settings and state of Backups for restic and the approving administrator's
  account with its user metadata and sessions, and adds Backups for restic to the backup's
  active plugins if they lack it. An undo brings back the earlier database's own roles,
  plugins and events. The review lists what is kept, the plugins that stop or start, each
  with whether its file is on the site, and the roles whose capabilities change; a plugin
  that stops does so without its deactivation routine, and WordPress skips a plugin of the
  backup whose file is missing. If the backup's roles would leave your account without the
  backup capability, `manage_options`, `edit_users`, `promote_users` or `update_core`, the
  review and the exchange refuse with `database_admin_capabilities`, and an unreadable record
  of your account's own capabilities with `database_admin_capabilities_unreadable`. The
  backup's roles (up to 1 MiB) and list of active plugins (up to 256 KiB, also with
  Backups for restic added) are refused if WordPress did not write them that way or the
  backup lacks them (`database_roles_invalid`, `database_plugins_invalid`) or if they are
  larger (`database_roles_too_large`, `database_plugins_too_large`); the running site's are
  only compared, and the review says so where they cannot be read. The review also shows
  stored denials that differ. A change of the backup capability after the review stops the
  exchange before it writes anything (`database_exchange_changed`). An undo's
  refusals point to a role on the running site and to the retained tables. Rehearse a staged
  database again before you review it, and review and confirm again a database change that
  was confirmed before this version: it stops with `database_exchange_changed`.
- Compressed repository objects have their zstd frame sizes, windows and cumulative output checked before allocation. Verified pack data must also match its expected size and SHA-256.
- Uninstall checks all plugin-owned recovery records before deleting local data, including records in the default working directory after a change of configuration.
- The plugin reads no more of a server's answer than a repository file of that kind can
  hold. Before, a broken or malicious server could answer the request for a lock or a
  snapshot with a body larger than PHP's memory.
- Repository requests verify the server's certificate even when other code on the site
  switches certificate verification off for all requests (a filter on `https_ssl_verify` or
  on the request arguments, or the `http_api_curl` action).
- After the setup, `POST /repository/connect` and `POST /repository/create` answer with the
  recovery kit only if the request carries the administrator's WordPress password, like
  the recovery kit route; before, any session with the plugin's capability got the
  repository password and the REST credentials from them. A refused connect no longer
  replaces the stored password or drops the cached key.
- The stored REST password is only sent to the host, port and user name it was saved for.
  A connection test or a save for another server must carry the password
  (`password_required`); before, a request that named another host got the stored password
  sent there.
- Backup, forget, prune and check jobs cannot start before the setup is completed and the
  recovery kit acknowledged (`setup_incomplete`), neither through the REST API nor WP-CLI.
- A repository password chosen by the administrator must have at least 12 characters
  (`password_too_short`); a secret is read back after it is stored, and saving fails if the
  options table did not keep it.
- Job files and logs also redact the REST credentials in the form the `Authorization`
  header carries them.
- File apply no longer writes a snapshot's private database dump and site manifest to the
  live site. After the private directory had moved, applying `wp-content` from an older
  snapshot recreated `spool/database/*.sql` in the web root without its deny files. A
  directory named `spool` that holds a backup's site manifest or database dump is now
  skipped in every apply (`snapshot_spool`); it is recognized by the format line that the
  backup writes at the start of these files, so another directory with that name is
  applied as usual. The database rehearsal reads the dump from staging.
- Must-use plugins, drop-ins and the other startup and private locations stay protected
  when they are configured with repeated or trailing slashes or through a symbolic link, for
  example below a `WP_CONTENT_DIR` that ends in a slash. A location that is not an absolute
  path without `.` or `..` segments makes file apply unavailable (`protected_path_invalid`)
  instead of leaving it unprotected.
- Protected names are compared the way case-insensitive filesystems compare them: with full
  case folding, without invisible characters and, with the intl extension, after Unicode
  normalization. A name such as `wp-conﬁg.php` with a ligature no longer passes for an
  ordinary file. Without intl, a name that only normalization could tell apart from a
  protected one is refused (`unverified_name`).
- While a live file change holds the site in maintenance, a request that the job's control
  token admits can no longer reach another REST route through a `rest_route` field in its
  form body, and no admitted request can store the shortened list of active plugins that
  it starts with. Every tick of a file apply or undo checks again that the administrator
  who confirmed it still has the backup capability and `update_core`
  (`file_writes_refused`). The check reads the account from the database, so a role taken
  away also stops a running `wp backups-for-restic tick --until-idle`.
- Downloading a restored file or a restore's ZIP asks for the WordPress password, as the
  recovery kit does, and every grant is recorded with time, account, restore job, kind and
  path; the Settings tab lists the latest beside the deliveries of the recovery kit, and
  the action `backups_for_restic_download_granted` fires. A restored `wp-config.php` and
  database dump together decrypt the stored passwords; before, any session or application
  password with the plugin's capability could download them without a trace. Staging and
  the two reports still need the capability alone. Restore jobs record who started them,
  and the job view shows it.
- Wrong WordPress passwords at the recovery kit, at creating and connecting a repository,
  at live file and database changes and at downloads are counted per account. The first
  three cost nothing; then each makes the next attempt wait longer, from one minute
  doubling up to 32, and from the tenth on each locks the confirmation of that account for
  an hour (HTTP 429 `user_password_throttled` with `Retry-After`). Each fires core's
  `wp_login_failed` action, so that login limiters and fail2ban rules count it. The
  password is read from the JSON body of a request only.
- A refusal of the probe of the private directory counts as protection only when the same
  check also gets the plugin's own stylesheet back from the site. A 403 or 404 from a
  firewall, a CDN challenge or another virtual host no longer allows plaintext restore
  staging; the probe says it could not be verified instead. `restores/` and every staging
  directory get the deny files and `index.php` of the private directory, so that a server
  that lists directories does not list the restores.
- Deleting the plugin on a PHP older than 8.3 stops with a message that asks to switch
  back first. Before, the uninstall did nothing there and WordPress deleted the plugin,
  leaving staged files, retained database tables and the encrypted secrets behind with
  nothing left to expire them.
- `wp backups-for-restic snapshots` prints host names with control characters quoted, as
  `ls` prints names; a client of a shared repository could send escape sequences to the
  terminal through the host name of a snapshot.
- A database restore refuses a dump whose table or view names have a character that does not
  print as itself: a right-to-left override, a zero-width space or another invisible
  character, a control character, a space other than the ordinary one, a character beyond the
  Basic Multilingual Plane or a space at the end (`database_restore_name`). Such a name can
  read as another one in a terminal, a log or another tool; the admin page already showed it
  escaped. This changes what a restore accepts: earlier versions rehearsed and applied such a
  dump. The job and its log name the table escaped. A site that needs such a table restores
  its database by hand with the command-line client, or renames the table or leaves it out of
  its backups before the next one (docs/06). Names in other scripts are not affected. A
  name with a dot, a slash or a backslash, which MySQL accepts as well, is refused with the
  same code and named the same way; earlier versions refused it without a code, and the job
  said that the repository contained data that the plugin could not read.
- The CA certificate of an own server takes certificate blocks alone: at most 64 KiB and 64
  blocks from `-----BEGIN CERTIFICATE-----` to `-----END CERTIFICATE-----`, with nothing but
  blank lines between them, each read on its own. A text with a private key, a block of
  another kind, such as a certificate request, or text outside the blocks, such as the
  attributes that `openssl pkcs12` prints, is refused with a message that says which, and
  nothing is stored. Before, the plugin read only the first certificate of the text, so a
  certificate pasted with its private key was stored with it and printed in the recovery
  kit. A file stored that way no longer reaches the kit: the kit is refused until the
  certificate is uploaded again, and a private key in the file was also in the kits shown
  before (issue #96).
- A number from the repository no longer makes the plugin take memory before it is checked. An
  index entry whose blob is longer than the plugin reads, 64 MiB of a file's data or 128 MiB of a
  folder's listing as stored, or that claims more than 128 MiB decompressed, is refused with the
  new code `blob_too_large` and the blob's ID before the blob is asked for; before, a restore, a
  check, a prune and the snapshot browser asked for whatever length the index gave, up to 4 GiB,
  and the server's answer was read up to that length, also beyond the 128 MiB of a whole pack. A
  range longer than a whole file of its kind is now refused before it is asked for, whoever asks.
  The listing of a folder, a tree, is downloaded and opened only where that fits into the memory
  left, as the data of a file is, and its entries are then decoded one after the other, each only
  where it fits; a listing that does not fit is refused with the new code `tree_memory` and the
  listing's ID, where a restore, a check, a prune or the snapshot browser ended in PHP's fatal
  error. Under 128 MiB beside WordPress, measured in steps of 2 MiB of memory in use, a folder of
  20,000 files is restored, checked, pruned and browsed with up to 70 MiB in use (before: 68 MiB,
  66 MiB in a compressed repository), of 30,000 files up to 64 MiB (before: 40 MiB; in a
  compressed repository 60 to 62 MiB, before: 36 MiB), and of 50,000 files up to 36 to 40 MiB,
  where each path ended in the fatal error with WordPress alone (34 MiB); above that they stop
  with `index_too_large`. A listing takes about 1.5 KiB of memory for each entry, about 3.3 KiB
  before. The snapshot browser's cache of listings keeps to the request's memory as well, and the
  browser and `wp backups-for-restic ls` name a listing that does not fit. A tree's text decides
  what it holds: a list at its top and a node list that is an object, which were read as an empty
  tree or as a list, and an integer beyond 64 bits where a name belongs, which is no JSON, are
  refused, as restic refuses them; an object without a node list is an empty tree as before, also
  where it has a member named 0, which was refused.

### Fixed
- A database rehearsal now imports the tables that MySQL 8.0 and 8.4 and MariaDB 10.6, 10.11 and
  11.4 write, as far as a restore can give them back, and a backup says when it is taken which
  table the plugin's restore will not read, and why. Before, the rehearsal stopped with
  `database_restore_format` at a table with MySQL's invisible key, a CHECK that is not enforced,
  a column with an SRID, a tablespace's growth (`AUTOEXTEND_SIZE`) or a geometry collection;
  with MariaDB's compressed columns, ignored keys or `UUID`, `INET4` or `INET6` columns; with
  one of the table options `MIN_ROWS`, `MAX_ROWS`, `AVG_ROW_LENGTH`, `PACK_KEYS`,
  `PAGE_CHECKSUM`, `TRANSACTIONAL` or `COMPRESSION`; or with a default of the clock or of
  chance, such as `DEFAULT (uuid())` or `DEFAULT (now() + INTERVAL 1 DAY)`. It stopped with
  `database_restore_failed` at every table that the server warns of when it creates it as its
  own SHOW CREATE TABLE wrote it: on MySQL 8 a BOOLEAN column, a ZEROFILL integer, utf8mb3 or a
  spatial index without an SRID, and on both a second index on the same columns. A table's
  `CHECKSUM` and `DELAY_KEY_WRITE` were dropped without a word and now come back. A default that
  reads the session that inserts a row (the account, the database, the connection or a variable)
  or takes a sequence's next value would give another value in the restore's session, so the
  rehearsal stops at it with `database_restore_default`, and the job's log names the table and
  the column. Such a table, and one that the restore does not read on purpose (partitioned, with
  MySQL's attributes of a secondary engine, or with MariaDB's system versioning or options of an
  engine that the server's plugins provide), is named in the backup's warnings, so that it can
  be changed on the site, or restored with a database client as the recovery guide describes
  (docs/06). The backup does not hold a sequence: for a default that takes its next value, the
  guide says how to create it before such an import and restart it beyond the column's highest
  value. The dump writes MySQL 8's geometry collections as binary, as it writes the other
  geometries; a dump of an earlier version holds the same bytes. If a database restore was
  reviewed before this update and a table of the site has the option `CHECKSUM` or
  `DELAY_KEY_WRITE`, applying it stops before anything is changed, and its log says that a
  table definition changed after the database review: rehearse the database restore again and
  review it again. A database restore whose exchange was prepared or applied before this update
  is not affected: the plugin reads its tables as the version that prepared it did, so its
  exchange goes on, and it can still be undone in its 24 hours.
- A database table whose column, key or constraint has a line break in its name now comes back
  from the database dump as it was, through a database client. SQL has no escape for such a
  line break, so the dump writes the name as it is and the table's statements span lines.
  Before, the dump put a space in its place in the `CREATE TABLE` statement but not in the
  `INSERT` statements, so that importing the dump by hand stopped at that table with
  `ERROR 1054 … Unknown column`, and the name of a key, a constraint, a view or a view's
  column, and a column of a table without rows, came back changed without an error. The
  plugin's own restore reads one statement per line: the backup now warns about such a table,
  and a rehearsal stops at it with `database_restore_line_break` and says how to import the
  database by hand, where it stopped with `database_restore_format` or, for a table without
  rows, restored the changed names. Import a dump by hand with `--binary-mode`, as the dump's
  header, the recovery kit and the recovery guide now say: without it the client turns a
  carriage return before a line break into a plain line break, also inside a name. The same
  reading of what the database server writes fixes four more cases: the comment that starts a
  table's file ended at a line break in the table's own name, so that a client ran the rest of
  the name as SQL, and it now writes the line break as `\n`; on MySQL a partition's comment
  with a line break came back with a space in its place; a column named like `) ENGINE=MyISAM`
  after a line break, or MySQL's `AUTOEXTEND_SIZE`, made the dump read an InnoDB table without
  its snapshot and mark it as read at more than one moment; and a view whose definer has a
  space in its user or host name, or is a role on MariaDB, stopped the import of the views
  with `ERROR 1064`. Line breaks in strings, in defaults, comments and expressions, were not
  affected: the servers write them escaped. The recovery guide says how to import a dump of
  an earlier version with such a name (docs/06).
- A backup no longer runs with an exclude pattern that leaves out the WordPress folder, the
  content or uploads folder or an additional directory, or everything in one of them. Before, a
  pattern such as `/`, `/*`, `*` or `**`, in the settings or from a plugin's filter, made every
  backup succeed with the database and the site manifest but without one file of the site.
  Saving such a pattern is refused now, with a message that names the pattern and the folder;
  a backup that meets one anyway, from the filter or stored before, fails with
  `exclude_too_broad`, before it reads a file and without a snapshot where the pattern is
  there when the backup starts, and its log names the pattern and the folder
  (issue #92). Snapshots written while such a pattern was in effect hold no file of the site:
  the Snapshots tab counts for them only the files of the database dump and the site manifest,
  and lists the pattern under "Site in this snapshot". Keep an earlier snapshot for the site's
  files until new backups have run.
- The folders that a backup leaves out by default, `cache`, `upgrade`, `upgrade-temp-backup`
  and the folders of other backup plugins (`updraft`, `ai1wm-backups`, `backups-dup-lite`,
  `backups-dup-pro`) directly in the content folder, are compared as paths. Before, the path of
  the content folder (`WP_CONTENT_DIR`) went into patterns as it is: spelled with a double
  slash, as `ABSPATH . '/wp-content'` gives it, or with `[`, `]` or `\` in it, it made the
  backup keep these folders, so that snapshots may hold caches and other plugins' backup
  archives; nothing is missing from them. A `*` or `?` in that path also left out folders
  elsewhere whose paths the pattern happened to match, such as the `cache` folder of an
  additional directory; they are backed up now. Each snapshot's manifest lists under "Exclude
  patterns" the default folders as the backup compared them (issue #92).
- A root of a backup that lies inside another root is no longer listed as a path of its own in
  the snapshot. Where the name of another root, or of the private working directory set
  outside the site, starts with the name of the site's folder and goes on with a character such
  as `-`, `.` or a space, as `/var/www/html-shared` beside `/var/www/html`, the content folder
  was listed beside the site's folder. The files were read and stored once, and a restore
  restores each once; only the list of paths was longer. A backup's parent is the newest
  snapshot of the same paths, so the first backup after the update reads every file of such a
  site again, which takes longer, and uploads only what changed. Where another computer runs
  `restic forget` with its default grouping by host and paths, the snapshots from before the
  update form a group of their own there, whose newest snapshots a rule such as `--keep-last`
  keeps until they are forgotten by hand (issue #92).
- During a backup, the working file of each finished folder is removed again where the path of
  the private directory holds `[`, `]` or `\`. Before, these files were looked for with a
  pattern of that path, found none, and stayed in the private directory until the job ended.
- A repository check whose sampled packs could not be verified in the memory that PHP had left
  (the warnings `pack_memory` and `pack_header_memory`) no longer passes as verified. It logged
  "The check found no errors.", the dashboard said that its packs "were downloaded and verified",
  Site Health said that the repository passed its check, and no notice went out. Such a check now
  counts those packs, and the blobs in them that were not opened where they are known, apart
  from its other warnings; its log line is a warning, the dashboard's card and the status answer
  say how many packs could not be verified, Site Health recommends acting, the command line ends
  with a warning instead of success, and one e-mail goes out, not again until a check verifies
  all it samples. Each says what to do: raise PHP's memory limit and check again, or verify the
  repository with `restic check --read-data` on another computer (ADR 0022). A check that
  verified all it sampled reads as before.
- A compressed object is read where its zstd frame declares its size and holds more than 1,024
  small compressed blocks, or where its last frame declares a window larger than what the frames
  before it left of 128 MiB. Both were refused with `decompression_limit`. restic writes neither,
  as it writes one frame per object and 128 KiB in every block but the last; libzstd can write
  the first for objects from about 80 MiB, depending on their content. A frame that declares its
  size is now bounded by it, and every window by 128 MiB, the largest that libzstd decodes by
  default in a frame without a declared size (#91).
- The browser that confirms a live file change or database exchange holds the control of its job
  before the answer arrives: the review sets the control of the browser's login session as an
  HttpOnly cookie, the same value for every review and confirmation of that session, so that a
  browser that previews the database and the files of a restore, or several restores, before it
  confirms holds the control of each job that it starts, and a late answer of that session
  cannot take it away. Where a proxy lost the answer while the job held the site in
  maintenance, the Restores tab finds the job at once, shows its progress and can cancel it,
  and on a site that does not request itself its ticks run the database exchange.
  Before, the control came only with the answer to the confirmation: the tab got WordPress's
  maintenance page until the maintenance ended, could neither follow nor cancel the job, and
  such an exchange waited until it ended without changing a table (GitHub issue #93).
- The cookie with which the browser controls a live change no longer takes the place of a cookie
  that another plugin sets in the same answer, such as the session cookie of a shop: it was sent
  as a header that replaces every cookie set before it.
- The check that the administrator who confirmed a live change still may reads the account and
  the roles as the database holds them, also in a worker that runs many ticks
  (`wp backups-for-restic tick --until-idle`): a role taken from the account, an account deleted,
  a capability taken from its role, or a role map emptied, deleted or damaged stops the job at
  its next check. Before, the check of a database exchange read the account from WordPress's
  object cache, and both checks kept the role map that the worker had built. The request that
  exchanges the tables makes that check after it waited for the requests from before
  maintenance, right before the exchange, and no longer up to a minute earlier (GitHub issue
  #94).
- The repository password is tried on every key file that the plugin can use. A key file whose
  scrypt parameters are beyond what the plugin computes ended the unlock with
  `repository_unsupported_version`, which spoke of compression, and a damaged one with
  `repository_damaged`, though another key file might have opened with the password. Such a
  key file is now skipped and counted. Where no key file opens, the job says what it met:
  `keys_untried` where it skipped key files, and `wrong_password` as before otherwise; the log
  counts the key files listed, tried, skipped and not read. An unlock that was under way when
  the plugin was updated goes on from its checkpoint (#95).
- A range of a repository file is read only from an answer that shows that it holds the range:
  a partial answer (206) whose `Content-Range` names it, or, for a range from the first byte,
  the whole object (200). A server or a proxy that ignores ranges answers with the whole
  object, and where the object was exactly as long as the range, a restore or a check took its
  first bytes for the range and reported the blobs in them as damaged. Such an answer, a partial
  one that names no part and any other success now end the job as a fault of the transport,
  `range_unverified`, which the runner tries again as a network error; rest-server and rclone
  serve restic answer as required. The connection test of the setup wizard refuses such a
  server as not supporting partial downloads, as it refused a server that ignores ranges
  (#95).
- A database restore and its undo no longer leave active another copy of Backups for restic that
  they can recognise. A list of active plugins that named a copy in another folder started it
  next to the running one, and the copy first in the list gave every class to both. Every such
  entry now stays inactive: a file on the site whose plugin header has this plugin's text
  domain, also in a renamed folder or under a renamed main file, or, without a file, a main file
  named as this plugin's. One copy cannot be recognised: a main file under another name that is
  not on the site is not told from another plugin's, so its entry stays in the list, and the
  copy starts beside this one once the file is put back; the recovery guide says what to do
  before that (docs/06). The review lists the recognised copies apart, with whether each file is
  on the site, before the administrator confirms, its digest binds every one of them, and the
  exchange stops where the list names a copy that the review did not find, also under its write
  barrier, where a folder could have received this plugin's header while the site waited in
  maintenance.
- On a site whose database tables and connection use latin1, the review, the exchange and the
  undo read the backup's and the earlier database's roles, active plugins and the
  administrator's record as WordPress reads them. Before, they were read in utf8mb4, and a
  role or capability whose name is not ASCII refused the restore as a role map that WordPress
  does not write; where the connection converts into latin1 tables, the list of active plugins
  that the exchange wrote held bytes that WordPress read as others. A value that the site's
  connection cannot receive as stored, a character of four bytes for a connection in utf8mb3 or
  one that the site's character set lacks, is refused, as WordPress cannot read it as stored
  either.
- A stored role map, list of active plugins or administrator's record that the site's database
  connection cannot carry as stored is refused with a code of its own,
  `database_charset_lossy`, at the review of a database restore or undo, and an exchange whose
  site can no longer carry the list stops before it writes it. Where it is the confirming
  administrator's own record, a review with another administrator account does not meet it; a
  role map or a list of the running site that the connection cannot carry is shown as one that
  the review cannot compare. On MySQL, which turns a character that the site's character set
  lacks into a question mark without a warning, such a value was read with the question marks:
  in a character set of one byte for each character the review accepted a plugin's changed
  path, and the exchange wrote it into the restored list. A character of four bytes for a
  connection in utf8mb3, and a character that MariaDB refuses to convert, were refused with the
  code of the value.
- A database exchange whose request in maintenance fails before its attempt begins, as for a
  lost database connection, leaves maintenance at once, counts the attempt and enters
  maintenance again after the pause before its retry. Before, the site stayed in maintenance
  through that pause, and with loopback chaining off a second such failure in a row ended the
  job as if no request had come (`database_exchange_unadmitted`).
- A database exchange takes WordPress's maintenance marker changed in place, which keeps its
  file and gets a fresh time while WordPress runs what was written into it, for a marker of
  another, and stops with `maintenance_failed`; and each renewal of the marker looks at it again
  afterwards, so that a marker removed in that moment no longer counts as one that held the
  site. Before, both counted as the job's maintenance.
- The review of a database undo that the site's policy blocks answers with its blockers, as the
  review of the restore does. Before, it compared the two generations first, and another request
  working on the private tables ended it with an error that hid the blockers.
- The confirmation of a live database restore without the digest and token of a review, for the
  rehearsal of a snapshot that holds no database dump, is answered with what the review answers
  for that restore. Before, it was answered as a review that changed
  (`database_exchange_changed`).
- The review's note on plugins that start says what the check of the confirming account reads:
  the roles as stored, without the filters of any plugin, so that a capability that only a filter
  grants counts as missing, while a filter of an active plugin that takes one away refuses the
  account; and what to do where the account can no longer open the Plugins screen.
- Decoding compressed data counts what the version of PHP's zstd extension takes. Version 0.15
  holds three copies of the decoded content at once, where the decoder, the check of a
  compressed index file and the count of a blob before a restore or a check opened it counted
  two: with it, a compressed index file, snapshot or tree, or a blob of a megabyte or more,
  could end the request in PHP's fatal error at the memory the decoder had asked for. Where
  PHP's blocks of 2 MiB have no free page left, the decoder now also counts the new blocks that
  its buffers take, so that content of 1,044,481 to 1,048,575 bytes no longer ends a request
  there with later versions either. Under 128 MiB, an index file of 150,000 blobs, as restic 0.14
  to 0.16 write it, loads with version 0.15 while up to 52 MiB are in use and is
  `index_too_large` above, where it ended in the fatal error from 56 MiB; with later versions
  nothing changes (up to 74 MiB).
- With less than 2 MiB of memory left beside the block that a read keeps free, a restore and a
  check have PHP give back what it keeps before they ask PHP about the blocks it holds. Where other
  code had made small strings and let them go, the asking took their pages for a free block, and
  in a heap with no free slot and no free page left, the count's own small allocations took the
  block kept free first: PHP ended the request with its fatal error. Such a heap was built on
  purpose; no measured history of the reviews reached it.
- A check no longer reads a pack's header outside its memory budget. The header and its
  entries take about 330 bytes an entry while they are read, and a pack of many small files
  that the plugin writes holds tens of thousands of them: with less memory left than they take,
  PHP ended the request, and after three requests the pack was the warning `pack_unverified`.
  Now a header that does not fit is not read, the pack is still read for its hash, so that
  damage is still `pack_hash`, and a sound pack is the warning `pack_header_memory`, which says
  that its blobs were not verified and what to do. Under 128 MiB a pack of 50,000 small blobs is
  verified while up to 104 MiB are in use and is the warning above that, where PHP ended the
  request from 112 MiB.
- A check compares a pack's header with all of the index's entries for that pack, from both
  sides, as restic does: a header that listed a blob that the index has in another pack, while
  the index listed another blob at its place, passed the check, and a blob in two packs was
  compared in one of them. Such a pack is now the error `pack_header`.
- The plugin no longer writes packs that its own jobs cannot read. A pack closed only at its
  size, 16 MiB by default, and a site of very many small files filled one with about 99,000
  files of 100 bytes. Every job decodes a pack's entries in the index at once: beside WordPress,
  loading the index of such a pack ended the request in PHP's fatal error under 128 MiB, for a
  backup, a check, a prune and a restore alike, and under 160 MiB it was still
  `index_too_large`. A pack now closes at 2,000 blobs as at its size; the index, a check and a
  prune of a site of 60,000 such files complete under 96 MiB beside 44 MiB of other memory,
  with a sixth of the limit left. A site of a million files of 100 bytes now has 500 packs
  instead of 11, and a check of every pack sends about 500 requests instead of 22. Packs that
  an earlier version or restic wrote stay as they are and are read as far as PHP's memory
  allows; the recovery guide says how to find them, what to do (more memory, or restic's
  `repair packs` with packs of 4 MiB on another computer), and why a prune with restic needs
  `--repack-cacheable-only` for such a site on a host with less than 128 MiB (docs/06).
- An entry whose staged files went away while an undo or its review ran is kept with the reason
  `staging_unavailable` ("Staging is unavailable"). Before, it was kept with
  `destination_changed` ("The site now maps this snapshot path to another live path"), although
  the site still mapped its snapshot path to the same live path: every entry of a job names its
  snapshot path, and the check took the refusal of a staging that is gone, which names no
  destination, for a path that the site maps to none. The entry stayed as it was either way.
- The checks that read or compare the real path of a folder see a parent folder that another
  process replaced with a link. PHP keeps the real path of every folder that it resolved for
  two minutes, in a PHP-FPM worker across requests, and 23 checks answered from that cache:
  seven cleared it for their own path only, sixteen not at all. A parent replaced in the
  meantime still counted as a folder, so that a file below it counted as there and a name as
  missing in the markers of an undo window and of a stored job; the file plan, the kept entries
  of an undo, the spelling index of a wide folder, the verification of live files, the restore
  engine's directories and the tables of a database import read their files through the link; a
  preview's removal deleted through it, an undo review could remove a created folder through
  it, and maintenance could put its marker into another root; the private directory kept its
  old real path, so that a backup could take in the directory it should leave out, a check of
  its exposure could miss it below a web root and a probe's observation stayed with the old
  path; and the zip writer could put an archive into the tree it reads. They now read the real
  path with the whole cache cleared and refuse such a path. A site whose PHP starts with
  `open_basedir` set (in `php.ini`) was not affected: PHP keeps no such cache there.
- A restore and a check no longer hold a range of a pack in memory. A restore downloads each
  group of blobs of a file, up to 16 MiB and 128 blobs of one pack, into a private file in its
  working directory in one request, a check each piece of a sampled pack, and both open one blob
  at a time from that file. Memory decides only whether a blob can be opened: what opening it
  takes, counted at most as PHP reserves it, beside one block of 2 MiB kept free. Beside
  WordPress and an index of 1,000,000 blobs under 128 MiB, a restore of chunks of nearly 8 MiB
  ended with PHP's fatal error, a restore of full chunks in a compressed repository refused them
  with `decompression_limit` after the download, and a check ended with the fatal error on a
  pack of full chunks. With memory short, a restore and a check now send the requests that they
  send with memory enough, and staged files are unchanged. A blob that does not fit ends the
  restore with `restore_blob_memory` and its own text, before its group is downloaded, or once
  it is when other code took memory meanwhile or the decoder finds a frame that takes more than
  its entry's count (one without a declared size, or a blob of several frames, which restic does
  not write); the job's log names the moment; the text says to raise the memory limit or to
  restore with restic on another computer. A range that cannot be written to the private file,
  for want of free space or because the disk refuses the write, or that cannot be read back from
  it, and a private file that cannot be removed, end the job with the new code `download_write`;
  a check reports no blob as damaged for it. A failure of the download itself stays the one
  reported where the file cannot be removed after it either, so the job tries it again.
  The free space is asked for twice the range before it is downloaded, as an answer that the server
  sends in chunks is decoded into a copy beside it. Under 128 MiB beside WordPress, measured in
  steps of 2 MiB of memory in use,
  a file of full chunks is restored up to 100 MiB in use (98 MiB in a compressed repository;
  before: 102 and 92 MiB), of chunks that compress up to 104 MiB (before: 88 MiB), of small
  blobs up to 122 MiB (before: 112 or 120 MiB) and of 128 blobs of 100 KiB up to 122 MiB
  (before: 114 MiB); above that the restore stops with `restore_blob_memory` where it ended with
  PHP's fatal error or `decompression_limit`. The block kept free costs the last 2 MiB: a file
  of full chunks that the version before restored with 102 MiB in use, and the small files of a
  repository that restic wrote with 124 MiB, now stop with `restore_blob_memory`.
- An answer of the repository server, or of a proxy before it, whose `Content-Range` names
  another part of an object than was requested is refused as a fault of the answer, which the
  next request asks for again. It was taken, and a restore reported its blobs as damaged and a
  check the pack. The header is read value by value, as a header sent twice arrives with its
  values joined by commas, and one value in the form of RFC 9110 that names other bytes refuses
  the answer; a value in no such form tells nothing, and the answer is judged by its length as
  before. A range from an offset other than 0 gives its length: for the rest of an object from an
  offset no length tells whether an answer holds all of it, and an answer without
  `Content-Range`, with a value in no form of RFC 9110 or with `*` for the object's length took a
  short rest for whole. No part of the plugin asked for such a rest; `Backend::load()` now
  refuses the call before any request as a programming error. Nothing else changed for answers
  that the version before read: an answer that names
  the part asked for, in any case and form of the RFC, one without the header, and a 200 that holds
  exactly the part are read as before. An answer that names the part asked for and holds other
  bytes is still told when a restore opens its blobs, and by a check also by the pack's hash.
- A check reads every sampled pack whole, whatever memory is left, and so reports damage to the
  pack's bytes at any memory. It downloads the pack into its
  private file in pieces of 8 MiB, compares the content with the pack's name from that file, and
  leaves only the blobs that cannot be opened in the memory left unopened: a pack whose name and
  header are right reports them as the warning `pack_memory`, which says how many blobs were not
  verified (they may still be damaged: a blob stored under an ID that is not its content's is
  found only when it is opened), and to raise PHP's memory limit and check again or to verify
  the pack with restic on another computer. What reading the pack's header takes is counted
  before it is read: a header that does not fit into the memory left is not read, the pack is
  read for its hash alone, and a sound pack is the warning `pack_header_memory`, whose blobs were
  not verified. A pack header that gives a compressed blob another content length than the
  index is the error `pack_header`, as restic reports it; the check compared offset and stored
  length only.
- What the memory budget lets a restore or a check open is no longer refused for memory once it
  is downloaded, unless other code took memory meanwhile, also where PHP had to give back memory
  before the group fitted (the read's mark is lowered then). The budget counted lengths, and a blob
  read with that much left could end a restore with `decompression_limit` after the download or
  with PHP's fatal error, and a check reported it as damaged (`blob_corrupt`). The budget now
  counts each string of opening a blob at most as PHP reserves it: whole pages of the system for
  a string larger than a block of 2 MiB, a share of a new block for a smaller one, or nothing
  where PHP has free pages for it in the blocks it holds; for a compressed blob, what the decoder
  requires or what the buffers of PHP's zstd extension take, three times the content with
  version 0.15 of the extension. A refusal that the decoder still makes, for a frame without a
  declared size and with a large window, ends a restore with `restore_blob_memory` and leaves the
  blob unverified in a check (`pack_memory`); an index file or a snapshot that a check cannot
  decode in the memory left stops it with `decompression_limit`, and a tree with `tree_memory`
  (see Security), instead of being reported as unreadable or its blobs as missing. A backup that
  cannot read a folder of the parent snapshot in the memory left says so, instead of calling the
  parent snapshot incomplete, and reads the folder's files again as before.
- A backup of a folder with very many files no longer ends in PHP's fatal error while it writes
  the folder's listing. Before it reads the folder's entries, it uploads an open pack of listings
  that the listing would not join and counts what writing the listing takes, about four times its
  length for a moment, and stops with the new code `backup_folder_memory` and the folder's path
  where that does not fit, or with `backup_folder_too_large` where the listing would be longer
  than the 128 MiB that the plugin reads back, some 300,000 entries; the texts say to raise the
  memory limit, to leave the folder out or to back it up with restic. Before, the folder's
  entries, their lines and the listing were held at once while it was sealed. Under 128 MiB
  beside WordPress, a folder of 20,000 files is backed up with up to 84 MiB in use (before:
  80 MiB) and of 30,000 files up to 68 MiB (before: 60 MiB); a first backup of one of 50,000
  files, which ended in the fatal error with WordPress alone (34 MiB), now stops there with
  `backup_folder_memory`. A backup reads a folder's listing in the parent snapshot only where
  three packs of its size still fit beside it, and lets it go once the folder is written; before,
  it kept up to 65 listings at once. A parent listing that does not fit is no listing: the
  folder's files are read again and the warning names the folder. Such a listing, or a damaged
  one, is read once for its folder: the next slices of the run neither download it again nor
  warn again, where before a damaged one was downloaded and warned of in each slice of the
  folder. With a parent snapshot, a folder of 20,000 files is backed up with up to 70 MiB in use
  (before: 46 MiB, 36 MiB in a compressed repository), one of 30,000 files up to 64 MiB (60 MiB
  in a compressed repository) and one of 50,000 files up to 36 MiB, where both ended in the fatal
  error with WordPress alone.
- The check that an apply reviewed in the background makes before maintenance counts the space
  of each entry once when its job document no longer says how far the check went, or says that
  it is at the first entry. It begins again with the first entry, and before, it added the
  space of the entries again to what the document had counted so far, so that it refused the
  apply for lack of space on a volume with the room that its review found needed. Only a
  damaged document has that shape.
- After a confirmation of a live file change or a database exchange whose answer was lost, as
  behind a proxy that timed out, the Restores tab looks for the job that it may have started
  again while it gets no list of jobs, every three seconds for up to eleven minutes: while that
  job keeps the site in maintenance, WordPress answers each request of the page with its
  maintenance page, since the page's control token came with the lost answer. A lookup that has
  not answered within thirty seconds is given up and the next one sent, also where the renewal
  of the page's REST nonce does not answer. The tab follows the job once the site answers, and
  only a job with the digest of the confirmed review, which job summaries in the REST API now
  give as `digest`: before, it took any job of the same type created since the review, also one
  that another session had started from another review. Where no lookup gets the list before
  the end, it says that it could not read the list of jobs and that the change may have been
  started, and an answer that comes after it said so changes nothing. A search whose review
  "Inspect again" replaced ends without a word. Before, the tab looked once and then said that
  no job of the confirmation was listed, although the job was running.
- The review and the discard of a database binding answer what is the case: a binding that was
  discarded already, one whose job or undo has not ended, a server that reports no server UUID,
  a damaged record and an unreadable job document each have a code and text of their own, and a
  database failure says that nothing was discarded and that the log of that database restore
  job names the error, where it is written, unless the log has reached its size limit of 1 MiB,
  after which it records nothing more, and that `wp backups-for-restic database-discard` prints
  the error itself in any case; it says too that the binding and its tables stay meanwhile and
  that no other database restore starts while it is there. Before, the route answered with a
  backup's text that pointed to "the log of the job", which a discard does not have. A private
  directory
  whose jobs cannot be read is answered as such (`database_discard_storage`), and any other
  failure as unexpected, recorded nowhere, with its details in WP-CLI
  (`database_discard_unexpected`). While a stored job cannot be read, no binding is reviewed or
  discarded: that job may be a queued undo of the binding (`job_unreadable` or
  `job_inaccessible`, with its ID).
- The review and the confirmation of a database restore or its undo answer a failure that has
  no refusal of its own with 500 `database_review_failed`, which says that nothing was changed
  and that nothing recorded the error, since a review has no job and no log, and what may have
  failed. Before, a database statement that the server refused or did not answer was answered
  with the text of a failed backup, "The log of the job contains the database error", a lost
  connection with that of a job that tried again, and a staged database manifest that could not
  be read with the advice to check the repository. A failure with a code and text of its own,
  such as `database_binding_unasked`, keeps them. A staged dump that names a table or view that
  the plugin does not restore (`database_restore_name`) is answered with that name, escaped, and
  with what changed since the rehearsal; before, its texts said that the job log named the
  table, which a review does not have. So is a failure of the review that a confirmation without
  a review's digest and token makes to say what is the case, and one of the request that a review
  sends to the site itself, which reads the jobs; before, both got the code of the failure's
  class, `repository_damaged` or `environment`.
- A time in a job document so late that a span no longer fits into an integer after it, which
  only a change outside the plugin leaves, gives no end wherever the plugin adds a span to it:
  the end of a staging, of an apply's undo window in what keeps its staging and in the list of
  applies to undo, and of a database restore's window in its record. Before, PHP's sum was a
  float: the list of stagings and the heartbeat's expiry ended at such a restore with a
  `TypeError`, the refusal to delete a staging that an undo still needs was answered as a
  restore that is still running, the list of applies to undo gave no date, and a database
  window could neither be offered nor expire.
- A refused deletion of the plugin showed each apostrophe of its text as `&#039;` on the
  Plugins page, which deletes by AJAX and escapes the answer itself, and in what
  `wp plugin uninstall` prints, whose handler decodes double quotes and not apostrophes. Both
  now get the text as it is; a page that shows the refusal as HTML gets it escaped, as before.
- After a staged restore was deleted on the Restores tab, a list of staged restores that the tab
  had asked for before the deletion answered could put the deleted restore back, and its Delete
  then answered that the restore was not found. The tab now reads its lists again after a
  deletion, as after a discard, and an answer to an earlier reading changes nothing.
- The review and the discard of a database binding ask the server who it is once. Before, they
  asked once for the answer and the check of the binding asked again, so a connection that
  answered the first time and failed the second ended the review with `database_discard_failed`,
  and one whose second answer named no database with `database_binding_unreadable`, as if the
  record of the binding were damaged.
- After the site's original database was connected again, a new database restore stayed
  blocked with the advice to discard a binding that the Restores tab did not list and whose
  review said that the connected database holds its tables, until a heartbeat had cleaned it
  up. The review of a new database restore now asks the server what is the case each time, as
  the list and the review of a discard do: another server, a server that does not say which
  one it is, a record that cannot be read and an interrupted import on this server each block
  with a text of their own, and nothing else blocks. A server that cannot be asked who it is
  ends that review with a text of its own (`database_binding_unasked`); before, the review
  answered with the text of a failed dump, which points to the log of a job that a review
  does not have.
- The review of a discard, and that of a database restore into such a database, no longer end
  in a fatal error on a site whose connection reports its database name in bytes that are not
  UTF-8, such as a connection in latin1 to a database named `möbel`. The REST API answers such a
  name with U+FFFD in place of each of those bytes, and WP-CLI prints it with Go's escapes; the
  digest of the review covers the bytes, and that of every review that could be made before
  stays the same.
- A failed job is described as the kind of job it is, on the admin page, in the job list, in
  WP-CLI and in the failure e-mail. Before, every job got the texts of a backup: a restore
  that lost its repository key, or found the setup incomplete, said "The backup is not
  configured completely", a restore that could not write in the private directory "This
  server cannot run the backup right now", a restore of a snapshot that is gone that the
  repository kept changing while it "started over three times", a prune "The next backup
  tries again", and an undo that its reverts "can be undone". A restore or maintenance job
  whose key is gone now ends with `key_missing`, a restore before the completed setup with
  `setup_incomplete`, and a restore of a missing snapshot with `restore_snapshot_missing`,
  each with its own text; where a general text names the backup or an action that the job
  does not have, the job's kind has texts of its own. No retry changes. The preflight that
  forget, prune and check share with backups no longer logs "for the backup".
- `GET /jobs/{id}/kept-entries` answers "The job does not exist." only for an ID that no job
  has. A job of another type answers 404 `not_an_undo`, an undo that is queued or running
  409 `undo_not_ended`, and a document that cannot be read 409 `job_unreadable`.
- An undo that is cancelled after it counted every entry is recorded as a finished undo:
  undone when it kept nothing, which ends the recovery window as such an undo does, and
  partly undone with the number of kept entries otherwise. Before, it was recorded as partly
  undone without a number, also when it had reverted everything, and the Restores tab
  offered to revert the rest until a review retired the apply. If the apply cannot be marked
  as undone then, it stays open for a later undo and the job's log says why.
- A background file review of a folder with more than 2,048 names ends when the folder keeps
  changing. The review needs one reading of all the folder's names during which the folder
  does not change; a reading that a change cuts short, between two ticks or during one, is
  begun again, and after five such readings in a row a preview stops with
  `file_folder_changing`, whose log line names the folder, and so does the check that an
  apply makes before maintenance, before it changes a file. An undo review keeps the entries
  of that folder, with the reason `destination_changing` ("The folder kept changing while the
  review read its names"), and goes on. Before, the reading began again at every tick for as long as the folder changed
  between ticks, so that such a review never ended, and a change during a tick failed a
  preview at once, as did a change that removed or renamed names after a tick looked at the
  folder and before it resumed its reading.
- The recovery window of an apply is decided only from undo records that can be
  established. A count of attempted changes or an undone marker that cannot be looked up,
  below a folder that the PHP user cannot search, or that is not a regular file, such as a
  directory or a link, keeps the saved original files, the journal, the staged files and the sealed review
  until the window ends, as an open window does. The Restores tab lists the apply with a
  notice and without **Preview undo**, and an undo or its preview is refused with
  `undo_records_unreadable`. Before, such a record counted as missing: the heartbeat deleted
  the journal and the saved copies, the staged files expired with their own hours, the apply
  left the list, and a stopped apply recorded that it had attempted no change. A link at the
  name of the undone marker counted as an apply undone completely. By the same rule a job
  document that cannot be looked up counts as stored: it blocks new jobs, keeps the staging
  of its restore and stops an uninstall, where it counted as gone before; and the staging of
  a pruned job is not removed as a leftover while its report cannot be looked up. Such a job
  has a code of its own, `job_inaccessible`, whose texts name the job and ask for ownership
  and permissions of its folder to be put right, for example after a WP-CLI command that ran
  as root; `job_unreadable`, whose texts ask for another plugin version, stays for a document
  that this version reads but cannot parse. Every refusal for either names the job, which the
  REST API returns as `job`, and `GET /jobs/{id}`, its log, its cancellation and the
  WP-CLI commands `logs` and `cancel` answer for that job as the refusal does, where they
  said that it did not exist. So do an undo and its reviews of an apply whose document cannot
  be read, which were refused as for an apply past its window (`undo_unavailable`).
- A heartbeat that stops while it deletes the journal of an apply that was undone completely
  leaves the apply's window closed: the count of attempted changes goes first, and its removal
  is synchronised. Before, the journal went in the order that the file system lists it, and on
  tmpfs, which lists the newest entry first, a deadline between the undone marker and the
  count left an attempted change that no undo had reverted: the apply was listed for undo
  again until its 24 hours ended.
- A cancelled apply or undo whose cleanup failed afterwards, for example because the site
  could not leave maintenance mode, shows that failure on the admin page beside its state and
  its counts, and WP-CLI's report of a cancelled undo names it too. Before, only a failed job
  showed its error, and the page said "Cancelled" while the maintenance page stayed up.
- `wp backups-for-restic apply-plan` and `undo` print the texts of a refusal's code, as the
  page shows them, where they printed the exception's technical message, such as "This apply
  has no available undo.". `undo` answers an ID that no job has as `logs` and `cancel` do,
  "The job does not exist.", and says so of a job that is not an apply of staged files and of
  an apply that has not ended, where it said of each that the apply can no longer be undone.
- A stored job that cannot be read is shown on the dashboard and in the Logs tab, and
  `wp backups-for-restic status` lists it, each with the texts that name the job, and they say
  what waits meanwhile: new jobs and scheduled backups, the removal of staged files, on request
  and at their expiry, and the pruning of the job history. The page and `status` name the
  newest five and say how many more there are; `GET /status` and `GET /jobs` return the newest
  hundred as `unreadable_jobs`, with their number as `unreadable_total`, from the same reading
  of the job documents as their lists of recent jobs, so that a document that turns readable
  meanwhile is in one of the two lists (until 2026-11-28 the job list read them twice and had
  such a job in neither, and the dashboard in both). The texts of
  `job_unreadable` name the job as well. Before,
  only the refusal of a new job named one, no list of jobs showed it, and a scheduled backup
  that it kept from starting was reported only by the stale notice once no backup had
  succeeded for long enough.
- The texts of `job_unreadable` and `job_inaccessible`, and the refusal of uninstalling, say
  what to do with a job document that no version reads, such as one cut off or filed under
  another job's ID, and with job files that cannot be put back: once the job cannot be running
  any more, move its folder out of `jobs/` and keep that copy. Scenario J of the recovery
  guide gives the commands. Before, they named only a version that can read the job, or
  putting the job's files back, and neither exists for such a document.
- A staging, preview or undo workspace with a folder that the PHP user can list but not
  search is counted as a removal that failed, and the heartbeat moves on. Before, every name
  in that folder counted as removed without a removal being tried, because it could not be
  looked up, and the folder was read again until the heartbeat's time was up, every time. A
  file apply or undo whose verification folder holds such a folder now ends, as failed with
  the code of its type (`file_apply_failed`, `file_undo_failed`), and its log says that an
  entry could not be looked up in the private working directory. Before, it stayed in its
  cleanup at every tick, as the active job, and no other job could start, scheduled backups
  included.
- While a stored job cannot be read, no staging and no sealed review expires, no undo
  journal of an apply is deleted, and no staging is removed on request either
  (`DELETE /restores/{id}` answers with the code and ID of that job, before anything is
  renamed), and the job history is not pruned, which a backup that was already running would
  do at its end, so that the document of the restore that such an apply's undo needs stays.
  The heartbeat decides all of this from one reading of the job documents, so that
  a job that becomes readable or unreadable meanwhile is either held or kept, not missed. Such
  a job may be an undo that still runs, whose apply's
  journal must stay beyond the window, or an apply within its recovery window: before, the staging of its restore expired with its
  own hours and its sealed review after one, while its journal stayed, so that once the job
  could be read again the apply was offered for undo and the undo refused with
  `file_staging_gone`.
- A stopped apply or undo records what it did also when another part of its cleanup fails:
  when the site cannot leave maintenance mode, when its verification data cannot be removed,
  and when that removal has to wait for a later tick, which a deactivation may never give.
  The failure is still reported and the other parts still run. Before, the cleanup ended
  there, and an undo that had reverted files recorded nothing of it, in its result or in its
  apply.
- A file preview, apply or undo that stops says what stopped it, on the admin page, in the
  job list, in the failure e-mail and in WP-CLI. Before, a file that changed after the
  review was reported as "Another backup job is still running", and a refused or damaged
  private file as "This server cannot run the backup right now", which sent the
  administrator to an Environment tab that was all green. A file that changed after the
  review now asks for a new preview (`file_changed_after_review`); staged files that are
  gone, a preview past its hour, an apply past its recovery window and the maintenance mode
  have codes and texts of their own, and anything else ends the job with the code of the
  preview, apply or undo and the reason in its log. A failed or cancelled apply shows how
  many changes it completed of those it attempted, and that they can be undone. The file
  routes of the REST API answer an expired preview with `file_preview_expired`, an apply
  past its window with `undo_unavailable` and a private record that cannot be read with
  `live_plan_failed` instead of `live_plan_conflict` or `environment`.
- Deleting staged files that the undo of an apply still needs says until when they are kept
  and why (`restore_kept_for_undo`, with `until`); a staging that a running job uses says
  so (`restore_in_use`). Both were "This restore is still running".
- After a reload, the first preview of live file changes no longer shows a finished
  background preview as if it were new: it is shown with the time it was finished, beside
  a button that inspects the live site again and the confirmation. A preview that is still
  queued or running is followed as before.
- A confirmation whose answer is lost or is not JSON, as behind a proxy that timed out, is
  no longer shown as refused while its job runs: the page looks for the job and follows
  it, and otherwise says that the request may have been accepted and where to check.
  Reviews carry `reviewed_at` for this.
- Reading the lists of the Restores tab again, as when a followed job ends, keeps every
  card whose entry did not change, with an open review, what was typed into it and an
  answer that is still on its way. Before, every undo card was built anew.
- Names, link targets, paths, host names, tags, manifest fields and table names from a
  snapshot or a database are shown apart from the writing direction of the text around
  them, and one that holds a control, zero-width or right-to-left character is shown
  quoted with Go's escapes, as `wp backups-for-restic ls` prints it. A file named with a
  right-to-left override no longer reads as another name. The documentation of `exact`
  says that it means valid UTF-8 and nothing more.
- "Select entire snapshot" shows every entry of the snapshot browser as selected; before,
  the entries stayed unticked and could be added to the selection a second time.
- A file preview shows its entries by action above the confirmation. A preview of more
  than 100 entries is read one page at a time, so the confirmation could come long before
  its last page.
- Every reason of the file review and of the undo review has a text: `identical_contents`,
  `different_filesystem`, `overlapping_destinations`, `parent_excluded` and
  `staged_type_changed` were shown as codes, and so were the database review blockers
  `database_exchange_foreign` and `database_exchange_rebuilt`. A unit test reads the codes
  from the code that gives them and fails on one without a text.
- The hints of a locked or unreachable repository no longer say that the plugin tries
  again: the job that they belong to has stopped. A request, such as reading snapshots or
  testing a server, says to try again.
- A live database exchange waits, for at most a minute, until requests that started before maintenance have ended: the site's database account must have had no other connection to the site database for a second, so a request that reconnected in between is waited for as well. Such a request could otherwise write a post or an order into one database generation and its metadata into the other. Connections that stay open, such as persistent database connections or long-running WP-CLI processes, make the exchange try again later. The exchange now needs MySQL 8.0.22 or later with the Performance Schema enabled and listing every connection; the review reports a server that leaves connections out.
- After a database migration or a failover to another server, a database restore that kept private tables no longer stops backups and all other jobs. Only another database restore waits. The new `wp backups-for-restic database-discard` command and REST action list those tables for removal on the old server and forget them without dropping anything. Uninstall no longer fails on such a restore, and all-tables backups no longer fail because of it.
- A database undo whose reply was lost is recorded by a later tick or by the heartbeat, which then expires the replaced tables. Before, the heartbeat stopped at that undo for good.
- `OPTIMIZE TABLE` and other table rebuilds after a database exchange no longer cost the undo of a rebuilt live table, and a rebuilt witness no longer stops expiry and uninstall. A rebuilt retained table is kept and listed on the job instead of being left behind unnoticed.
- One database restore whose cleanup keeps failing no longer stops older ones from expiring.
- The database review reports disabled InnoDB table locks, statement-based binary logging and a Galera node before the import starts, instead of failing after it.
- A row batch larger than the server's `max_allowed_packet` is refused with its own message before it is sent, and the job log names its size, the limit it needs and the server's limit. It was reported as a busy database and retried.
- A file in a compressed repository can be restored when restic stored one of its chunks as a full 8 MiB of data that does not compress, such as part of a photo or a video. Such a chunk is stored 202 bytes longer than itself, and restore refused it as an oversized blob.
- A compressed index file is decoded beside one copy of itself, and the check before decoding counts what the zstd extension allocates: twice a declared size. Index files of 150,000 blobs, as restic 0.14 to 0.16 write them in compressed repositories, load under 128 MiB with WordPress loaded, and so do 8 MiB data blobs beside a large index in restore and check. An index file that cannot be decoded in the memory left stops the job with `index_too_large` instead of a PHP out-of-memory error.
- When the private directory runs out of space during job creation, WP-CLI reports how to retry. Scheduled backups keep their due time and retry on the next heartbeat after space becomes available.
- Registering the REST API routes no longer emits a PHP 8.6 deprecation notice.
- A pack listing that the server answered with something else, such as the error page of a
  proxy, is downloaded again when a check or prune is retried; before, every retry read the
  same stored answer and failed. A server that keeps answering so is asked at most four
  times; then the job ends with the error instead of downloading the listing without end.
  A damaged length in the local index cache makes the cache
  be rebuilt instead of ending every backup, check and prune with `index_too_large`. A
  settings layout number whose stored value is a serialized null counts as malformed and
  keeps the plugin inactive, as other malformed numbers do, instead of passing for an
  installation without a number.
- A file name that ends in a line break is written to a snapshot's tree with the break
  escaped, as restic writes it. It was written unescaped before.
- Initial layout recording no longer overwrites a number another request has inserted.
  Newer and malformed settings layout numbers are preserved and keep the plugin inactive;
  deactivation leaves their jobs and repository locks alone. Only a missing layout option
  is treated as a legacy installation.
- Database backups preserve invisible columns and columns with expression defaults such
  as `CURRENT_TIMESTAMP`. They were previously emitted as NULL or omitted from INSERTs;
  values already missing from old snapshots cannot be recovered by this correction.
- Reading a snapshot now refuses directory listings with duplicate or out-of-order names,
  including differently escaped copies of the same name. The repository check reports
  these trees as damaged before a restore can use their entries.
- An index file that holds an object where the restic format has the list of packs or the
  list of a pack's blobs is now refused, as restic refuses it. An empty object was read as
  an empty list before, and an object of blobs as a list of them. Where a member name is
  repeated, the last member decides, which is more lenient than restic.
- Local backup working-file failures now stop the job with an environment error. Refused
  creation, incomplete writes and failed truncation cannot advance a checkpoint, and an
  unreadable saved directory cannot silently become empty in a snapshot.
- Job cleanup releases locks by the checkpoint's run number without resuming the engine.
  It works with unknown checkpoint versions and damaged node files, and needs no backup
  plan or repository index. Other hosts' and other runs' locks are kept.
- Failed recursive cleanup of private working files or caches is reported as a local
  storage error instead of silently leaving files behind. Other cleanup actions still run,
  including removal of an unconfirmed password. If the server refuses deletion, retention
  switches to external even when local cleanup fails.
- A backup that was paused for longer than its repository lock lasts could end with a
  snapshot that referred to data a `restic prune` on another computer had removed in the
  meantime. The backup now checks after such a pause that everything it relies on is still
  in the repository, and starts over if not. It does the same when its lock is removed
  while it works, before it writes an index file or the snapshot. A check starts over
  instead of reporting as damage what another computer pruned or forgot during its pause.
- A request that ended at the very start of a backup, check or forget could leave a
  repository lock that blocked other programs for 30 minutes. Every run now records its
  number first and removes such a lock itself.
- On a site whose scheduled requests were more than 25 minutes apart, a prune that needed
  more than one request started from the beginning every time and never finished. It now
  goes on where it was unless another program changed the repository in the meantime, and
  gives up with `repository_changed` after starting over three times.
- A prune that had to start over while it was deleting left data behind that nothing
  removed later. The next pass now finds and deletes it.
- Settings that the database refused to store no longer pass for saved: the request answers
  with an error, and saving a server puts back what it had changed. WordPress reports such a
  refusal the same way as an unchanged value, so it went unnoticed before.
- Saving a server that fails half way, for example because the database refuses a write,
  leaves the site with the server, the REST password and the key it had. Before, the new
  address could stay with the old password or without the certificate that belongs to it.
- Where `wp-config.php` defines the repository address, testing another address with a
  certificate of its own no longer replaces the stored certificate.
- What the plugin remembers between requests (last results, handled schedule slots, who
  looked at the recovery kit, waiting notices) is no longer overwritten when two requests
  change it at the same time, for example a running backup and the admin page. A notice is
  not sent twice when two requests try to deliver it at once.
- Deactivating the plugin just as a backup or a check finishes no longer leaves the job
  active and its lock in the repository: the result is recorded and the job cleaned up in
  the same request, and recording the result of a check no longer needs the server.
- A wrong repository password entered under Settings → Repository no longer replaces the
  stored one. Before, the stored password and the cached key were gone as soon as the form
  was sent, and backups failed until the right password was entered. Now the entered
  password is kept apart and takes effect only once the unlock job has opened the
  repository with it.
- The setup wizard sends the CA certificate along with the connection test. Before, the
  test ran without it and a server with a certificate of its own authority could not be
  set up. The test stores nothing; the certificate is kept when the server is saved.
- Connecting to an existing repository now records its ID and format version. Before, the
  settings kept format 1, so the Doctor did not ask for the zstd extension, and the recovery
  kit and the site manifest named the wrong format.
- A repository of format version 2 is refused when a job unlocks it on a server without the
  zstd extension, instead of failing later in the first backup.
- After a change of the salts in `wp-config.php`, a site that defines both passwords there
  goes on backing up: the cached repository key is derived again. Before, every job failed
  until the stored secrets were deleted by hand.
- Creating a repository stores its password before the repository exists. Before, a failure
  between the two left a repository that nobody could open.
- The last backup, the last forget, prune and check and the check alert belong to one
  repository and are dropped when the jobs turn to another one. The stale notice then counts
  from that day.
- Saving another server or creating a repository is refused while a job is running.
- Saving a new REST password for the same address keeps the cached repository key.
- Deactivating the plugin ends the running job and releases its lock in the repository.
- The setup cannot be completed by a request while the Doctor reports a critical finding.
- A request to cancel that arrives while a step is running is honoured by the same tick.
- A request to cancel that arrives just after a backup wrote its snapshot no longer ends
  the job as cancelled with the snapshot left unrecorded; the job ends as succeeded.
- A CA certificate that could not be written to disk is no longer announced as uploaded.
- `wp backups-for-restic tick --until-idle` and the commands with `--wait` returned at once
  when another tick was working on the job. They now wait for it.
- A cancel request that arrived while a tick was running could be lost, or overwrite the
  progress the tick had just saved, and two requests at the same moment could both start a
  job. A cancel request is now a marker file that the runner reads before every step, and
  jobs are created under a lock.
- The check alert lists errors before warnings; many warnings of an early phase can no
  longer push the errors off the list.
- The dashboard's append-only line shows the latest conclusive probe of the current
  repository. An inconclusive probe no longer replaces it with the wizard's answer, and a
  result for another repository is ignored.
- Uninstalling also removes the working directory selected with the
  `backups_for_restic_private_dir` filter.
- The recovery kit is refused (`ca_certificate_missing`) when the settings name an uploaded
  CA certificate that is missing, instead of leaving the certificate out silently.
- The texts of the admin page can be extracted for translation: every call passes the text
  domain as a literal. The settings page no longer claims that repeated checks read the
  whole repository; each check reads a random sample.
- Retention removes old snapshots again. Forget grouped snapshots by all their tags, and
  every snapshot carries the tag of the job that wrote it, so each was the newest of a group
  of its own and none was ever removed. Forget now selects this site's snapshots by host
  name, the plugin's tag and the site's tag and applies the policy to them as one group
  (`restic forget --host <host> --tag backups-for-restic,site:<hash> --group-by host`).
- Prune stays safe when requests fail or end at the wrong moment: a tree that was missing
  once is still walked when marking could not start over, so its packs are not taken for
  unused ones. An interrupted deletion resumes from its saved plan. After a lock gap, prune
  checks snapshots and indexes and starts marking over only if they changed; the next pass
  also finds packs whose index entries were already removed. An interrupted start no
  longer leaves an exclusive lock that blocks every client for 30 minutes.
- After the site was connected to an existing repository, the cleanup after each job
  removed the index cache of the repository in use, or left the caches of earlier
  repositories, because it went by a setting that only a newly created repository sets. It
  now goes by the repository whose key is cached.
- A check keeps what it has checked when a request fails (it writes its checkpoint at every
  change of phase and every five seconds), and a repository that this PHP cannot read
  (format 2 with compression, no zstd extension) is reported as that, not as damaged.
- A check no longer hangs on a pack that the host cannot read within one request: the
  requests that end while reading it are counted also when they read other packs first,
  and after three the pack is reported as unverified.
- A backup, check or forget that no request advanced for more than 30 minutes takes its
  repository lock again instead of refreshing a lock other clients no longer honour, and
  waits for a client that holds a conflicting lock by then.
- A backup or forget whose start fails after it took its lock releases the lock.
- The key derivation table is created with mode 0600.
- The test site of the integration suite runs without PHP's JIT, with which PHP 8.3
  crashed in backup ticks, and with WordPress's memory ceiling at the 128M of the
  acceptance criteria.
- A request that died while refreshing a repository lock no longer leaves the new lock
  behind; leftovers of the same run are removed and never block it.
- Forget counts `keep-within` back from the newest snapshot that is not in the future, as
  restic does; a snapshot from a wrong clock no longer makes it remove snapshots that
  restic keeps.
- Timestamps before the year 100, such as Go's zero time, are read exactly instead of as
  two-digit years, and dates that do not exist are refused.
- Pack headers longer than restic allows are refused.
- A prune that is retried after a failed read keeps every pack that a snapshot uses, and
  a long prune or check refreshes its lock while it works.
- Cancelling a forget releases its lock even when the retention settings became unusable.
- A `keep-within` value that is not a non-zero duration, and notification recipients that are
  not e-mail addresses, are rejected when the settings are saved instead of failing later.
- The file review refuses a replacement that the apply could not finish: a file owned by
  another user than PHP (`foreign_owner`), with a group that a file written by PHP cannot
  have (`foreign_group`), or with setuid, setgid or sticky bits (`special_permissions`). Before,
  the review called such a plan applicable, and the apply stopped at the first such file
  after earlier changes were made. Without the POSIX extension the review cannot check the
  owner, and the apply still stops before it replaces such a file.
- Undo of a file apply works after a directory that the apply created was deleted, for
  example a removed plugin: its entries are kept and the replaced files are restored.
  Before, the review stopped at the first entry below the deleted directory, and nothing
  could be undone.
- File apply and undo put each journal record and private copy on disk before the live
  change that depends on it, and each live change on disk before recording it, so that a
  power loss or a crash of the server during an apply leaves a state that the next attempt
  and the undo recognise, as a stopped request already did. Every job document and each
  new job directory are now put on disk as well, so that a power loss cannot bring back a
  document that lost what a running apply, undo or database exchange had recorded. Each
  saved job document waits for the disk, which on slow storage adds a few hundredths of a
  second to a backup step and to each file of an apply.
- A file apply stopped right after it created a directory can be resumed and undone:
  directories are prepared privately and renamed into place. Before, the retry could not
  prove that it had created the directory, so every entry below it failed and undo left it.
- Applying many files into one large folder no longer lists the folder several times for
  every file while the site is in maintenance: 500 new files beside 20,000 others needed
  27 seconds of checks before and less than half a second now.
- Undo of a file apply works entry by entry. It reverts every entry that is still as the
  apply left it and keeps every entry that changed since, with the reason, instead of
  refusing the whole undo for one changed entry. Before, one upload into a folder that a
  partial apply had created, or an update of one replaced file, made the apply impossible
  to undo, and after 24 hours the only copies of the original files expired with it. A
  file with another inode counts as unchanged when its content, size, type, permissions,
  owner, group and modification time are those the apply installed, so an apply can be
  undone after a later apply over the same files was undone, while a file written after
  the apply with the same bytes is kept. Kept entries stay undoable until the recovery
  window ends, and the apply is listed as partly undone. The undo checks every entry again
  just before it changes it and keeps, rather than fails on, one that changed after the
  review. Its result counts the entries by outcome, only what the undo itself reverted,
  and lists the kept ones with their reasons, also in `wp backups-for-restic undo` and for
  an undo that was cancelled or failed; a list that cannot be sealed, for example because a
  page of it changed on disk, is reported as unavailable while the counts are still
  recorded. A review that finds nothing left to revert records
  the apply as undone. An undo that could only keep changed entries is refused with its own
  message, and so is an undo confirmed before this version, which is reviewed again
  (`undo_review_required`). An undo step now advances at least one entry when it starts
  late, as an apply step does.
- While a live file change holds the site in maintenance, WP-CLI commands other than the
  plugin's own run with the site's plugins, as during a WordPress update. Before, every
  command started with this plugin alone: `wp plugin activate`, or deactivating this
  plugin, could leave every other plugin inactive, and `wp cron event run --due-now`
  dropped other plugins' due events. Requests that run cron themselves, as with
  `ALTERNATE_WP_CRON`, release only this plugin's events during the job.
- A file apply or undo keeps the maintenance marker that its first tick wrote and the
  uploads directory it was confirmed with. URL and upload-directory filters in the theme or
  a regular plugin, which do not load during maintenance, made its first change fail or
  refused uploads after other files had changed.
- The maintenance marker is readable like WordPress's own, so PHP processes of other
  system users show the maintenance page instead of a fatal error. It is also cleared from
  OPcache, so hosts without timestamp checks run the current job's marker. Where
  `opcache.restrict_api` keeps the plugin from clearing it, a host without timestamp checks
  stops the change before it touches a file (`maintenance_opcache`), and a host with them
  waits until OPcache has seen the new marker.
- A file job that the site's file modification policy stops reports `file_writes_refused`
  instead of "Another backup job is still running". A confirmation that finds the
  permission gone just before the job would start reports it too, instead of asking the
  administrator to wait for active work to finish.
- The database backup reads every table along its whole primary key, or a unique key over
  NOT NULL columns. Before, a table without a single-column integer key, such as
  `wp_term_relationships`, was read by position: a row added or removed while the backup
  ran made it skip a row that existed all along, or write one twice, which stopped the
  import with a duplicate key.
- The database backup reads each table's part of a backup step from one consistent
  snapshot, on a database connection of its own that it opens with the site's settings and
  checks before it uses it. A transient that is renewed while a table is read is no longer
  in the backup twice. Where no such connection can be opened, the backup reads through the
  site's connection as before, with its own settings around every query. A database drop-in
  that sends those queries, or the reads of a table, to another connection than the settings
  stops the backup with its own message instead of writing values in another time zone or
  character set. A table without a key is read with one statement, or marked in the
  database manifest and named in a warning of the job when it could not be.
- A table whose structure changes while it is backed up, for example by a plugin update, is
  backed up again from its beginning instead of producing a file that cannot be imported.
  A table that keeps changing stops the backup with its own message.
- TIMESTAMP values keep their instant: the database is read and written in UTC. Before,
  values from the other half of the year moved by the daylight saving hour on import.
- Text is read in utf8mb4 whatever `DB_CHARSET` is, so a site with a latin1 connection
  gets its stored bytes back and no longer loses characters outside latin1 as `?`.
- Table definitions with characters such as "х", "内" or "Å" in a comment, a default, an
  ENUM value or a column name are no longer damaged in the backup.
- FLOAT columns are backed up with every digit they hold.
- A row larger than 16 MiB as SQL no longer fails every backup: it is written as a statement
  of its own, and the database manifest records each table's largest statement. A table of
  large rows is read only as many rows at a time as fit into the PHP memory limit, so that
  every row that fits on its own is backed up; before, a page of such rows could end the
  request. A row too large for the PHP memory limit stops the backup with its own message,
  before it is read, and the log of the job names the table of a failed database dump.
- A table that another connection keeps locked, for example with `LOCK TABLES` or during
  a long `ALTER TABLE`, no longer holds a backup step for as long as the server lets a
  query wait for a lock, a year on MySQL and a day on MariaDB by default. The backup waits
  five seconds and then tries again later, with growing pauses; a table that stays locked
  stops the backup at the sixth try with its own message, which names the table.
- A row limit (`sql_select_limit`) that the server's settings or a plugin left on the
  database session no longer cuts the database backup short. It could leave out tables,
  columns, parts of a key or rows without an error.
- A private directory that `BACKUPS_FOR_RESTIC_PRIVATE_DIR` names through a symbolic link,
  as some hosts mount their data volume, is used by its real path. Large file previews failed there,
  and after one had failed, no restore staging expired any more. Expiry also goes on when
  the preview data or the undo workspace of one job cannot be removed.
- Restores run on hosts that disable `disk_free_space()` or do not report the free space:
  the job says so in a warning and stops only if a write fails. Releasing the lock of a
  finished restore can no longer cost its staged files, whatever goes wrong there.
- A full disk, a quota or missing permissions during a restore are reported as such
  (`staging_space`, `staging_write`), with what to do, instead of as damage in the
  repository; a selected path that the snapshot lacks has a message of its own
  (`restore_path_missing`).
- After the server clock was ahead and was set back, scheduled backups, prune and check
  go on at their next time instead of waiting until the clock catches up, and the notice
  about old backups comes again when it is due. One e-mail reports that the clock was set
  back, if failure notices are on.
- Cancelling a restore, or deactivating the plugin, while its ZIP is built or its
  database rehearsed ends only that work and keeps the staged files.
- A restore builds its ZIP only when the disk has room for it beside the staged files and
  a reserve; otherwise it says so, and the files can be downloaded one by one.
- The ticks of a restore use the index cache and no longer download the whole repository
  index again in every tick.
- The mutation gates counted mutants as killed that no test killed. Infection serves the
  mutated class through a file wrapper of its own, and the tests ran under it: `fsync()` fails
  on that wrapper, and it reports unreadable files and links to removed files as missing. So
  every test that writes a job document or journal record durably, reads an unreadable file or
  removes a dangling link failed or warned whatever the mutation. On `main` the file planner
  gate reported 98.48 % of its covered mutants killed (the CI run of `f0ea681`). With PHP's
  own wrapper it killed 88.99 %, and 87.45 % counting code that no test reaches: below the
  90 % it was meant to hold. With the planner tests that this release adds it kills 97.08 %,
  and 96.82 % counting code that no test reaches. The gates
  added in this release reported 98 % covered for file restore, 100 % for the apply jobs and
  99.87 % for ZIP downloads; they killed 81.84 %, 83.58 % and 84.98 %, and the database gate
  about 86 %, which varies between runs. With the tests that this release adds for the code that
  changes live files, file restore kills 91.13 %, and 89.04 % counting code that no test
  reaches; with those for the code that stages a restore and reads a folder's names, 94.85 %
  and 93.37 %. The ZIP gate now mutates the private directory's writes, markers and removals
  too and kills 86.53 %, and 83.91 % counting code that no test reaches. The tests of a mutant
  now run with PHP's own wrapper, a canary fails a gate whose mutant processes cannot write
  durably, and the floors follow the measured scores. Section 5.6 of
  `docs/04-development-and-quality.md` lists the escaped mutants by class.
- The database mutation gate counted mutants as killed that its tests did not kill. Its
  processes shared one database server, and the tests of the database exchange, which look at
  the whole server, could fail through what another process did there; on a slow runner its
  fixed limit of 60 seconds also timed out mutants that the tests let escape, and Infection
  counts a timeout as detected. Each process now runs against a server of its own, the test of
  a row batch beyond `max_allowed_packet` runs in the gate again, and the timeouts follow the
  time of the tests. On the same code the gate kills 80.69 % of its mutants and 84.59 % of the
  covered ones, where it reported 81.58 % to 81.86 % and 85.52 % to 85.81 %.
- The database restore sets what the site's database session could otherwise change without
  an error. A row limit that the server's settings, its `init_connect` or code earlier in
  the request left on the session cut what the review, the exchange and expiry read: the
  review named missing privileges and InnoDB table locks that were there, and the
  rehearsal's report lost the backup's role map; under a row limit of 0 every restore
  stopped with a text about autocommit. A completion type of `CHAIN` left the site's session
  in a transaction after a rehearsal tick, so that WordPress's later writes in that request
  were not committed, and `RELEASE` closed the connection. Notes that did not count as
  warnings let a value that the server changed be imported: the restore now switches
  `sql_notes` on where it is off, and on MariaDB sets `note_verbosity` as well, and accepts
  the warning of MariaDB 11.4 and 11.8 that `sql_notes` is deprecated once it reads back as
  on. An import that cannot make notes count stops with `database_restore_notes`; a
  cleanup, a review, an exchange, an undo or an expiry does not stop for notes, and a lost
  connection while the notes are set reads as one (`database_restore_busy`). The
  safe-updates mode refused the exchange's copy of the protected options. The review and the
  wait for other connections read table and account names as bytes, so that a latin1
  connection no longer turns a name in another script into question marks.
- A restore that fails or is cancelled removes its partial staging directory also while
  another request runs. Any request gives a staging directory the deny files that it lacks, and
  one that came during the removal put such a file back: PHP warned "Directory not empty", the
  cleanup of the job ended with an error, and the directory stayed until the next heartbeat
  removed it. The cleanup now sets the directory aside first, under the name that a removal
  on request uses.
- A database rehearsal opens the session of its import before it records anything, so that a
  setting of the server that refuses the import ends the rehearsal with nothing to clean up.
  Before, such a setting could also refuse the cleanup, and the finished rehearsal then held
  every later job, scheduled backups included, for as long as the setting lasted.
- The database import creates `TIMESTAMP` columns as the dump defines them where the server
  lets the session switch `explicit_defaults_for_timestamp` on. With it off, as MariaDB
  10.6.8, 10.6.23 and MySQL 5.7.37 have it by default, the server gave the first `TIMESTAMP
  NOT NULL` column without a default `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`,
  without a warning, and after an exchange the live table changed that column on every
  update. The import switches it on for its own session. A server that does not let the
  session do so, MariaDB 10.6.8 for every account and MySQL 5.7.37 for an account without
  SUPER, keeps its implicit defaults for the import, as an import by hand there would: the
  rehearsal goes on, and its log and report say so (`implicit_timestamp_defaults`), as does
  the review of a database apply; nothing is refused for it.
- The review of a database apply says when the server gives every table that it creates
  without a primary key an invisible one (`sql_generate_invisible_primary_key`,
  `invisible_primary_key`), which the site's account cannot switch off: a table of the
  backup without a primary key then comes live with a column `my_row_id`. It blocks nothing.
- The database dump gives every table a file name of at most 255 bytes. A table name of more
  than 40 Cyrillic or 27 Chinese letters after the prefix gave a longer one, which no
  filesystem takes: the backup succeeded, but no restore of the whole snapshot could stage
  it, and the job said that the repository contained data that the plugin could not read. A
  name whose file name fits keeps it; a longer one is cut between its characters and ends
  with a hash of the whole name. A snapshot made before still holds the long name, and
  docs/06 describes how to restore its database.
- The database import uses what the dump's manifest records about each table. A dump with a
  statement larger than the 16 MiB that the import reads, or than the database server's
  `max_allowed_packet` takes, is refused before the first statement
  (`database_restore_too_large`, `database_restore_packet_limit`), with the limit that the
  largest statement needs, instead of stopping in the middle of the rehearsal. Every request
  of the import makes that check again before its first statement, against the limit that
  the session has then: a limit that the server lowers while an import runs stops it at the
  next request, after the tables imported until then. A table whose
  definition (CREATE) does not fit `max_allowed_packet` is refused with the same code just
  before it is sent, instead of with the server's error 1153: the manifest records the size
  of INSERT statements only, so the tables before it are imported, and the rehearsal's
  cleanup removes them. A
  duplicate key names its table and says whether the backup read it at more than one moment
  (`database_restore_duplicate`), and the rehearsal's report marks a table that the backup
  read by position at more than one moment. A backup made before the manifest recorded this
  imports as before, with every batch checked before it is sent.
- A database rehearsal of a snapshot without a database dump says so
  (`database_not_in_snapshot`) before it stages a file, on the admin page, in REST and in
  WP-CLI. Before, it staged the whole selection and then said that the job log contained the
  database error, which there was not. The review of such a restore gives the same answer
  instead of asking for a new rehearsal.
- Removing a folder in the private directory, such as the staging of a restore, the working
  directory of a job or the cache of another repository, no longer fails at a FIFO or a socket
  in it, which stayed and kept the folder from being removed. Every entry that is not a folder
  is now unlinked, which opens nothing: a FIFO is not read and a device node is not touched.
  Each entry is looked at afresh before it is removed, so a link that another process had put
  in the place of a folder by then is not followed: the link alone is removed. A link that
  takes a folder's place between that look and the listing of the folder is still followed, as
  PHP cannot list a folder without following a link in its place (issue #96).
