# 0043 · Exchange reviewed WordPress database generations atomically

Accepted 2026-11-20.

## Context

A WordPress restore can span hundreds of requests. A disconnected request may have
already committed its last SQL statement. A user may also edit posts, change credentials
or install an extension between a rehearsal and the final confirmation. A database undo
must identify both the old and current physical tables and preserve newer writes.

## Compatibility

The native exchange requires a single-site WordPress installation, its standard mysqli
database adapter and local users and user metadata tables. External persistent object
caches require a separate recovery procedure. The target must allow the WordPress
maintenance marker on the same filesystem as the private job directory.

The destination must be a writable MySQL server with atomic InnoDB DDL, support for
renaming tables held with WRITE locks (MySQL 8.0.13 or later), a server UUID,
case-sensitive table names and enabled InnoDB table locks. Its Performance Schema must list
every session of the server (`performance_schema.processlist`, new in
[MySQL 8.0.22](https://dev.mysql.com/doc/relnotes/mysql/8.0/en/news-8-0-22.html), with
`performance_schema` enabled and enough thread instances for every connection). Binary logging, where it is on for the session, must not use
the statement format, and the server must not be a Galera node. Source and live tables must
have names the plugin can match exactly to the InnoDB dictionary. Up to 128 tables can
participate. The source prefix must equal the local WordPress prefix. Both generations
must contain compatible options, users and user metadata tables and the same WordPress
database schema version. Views in the source, non-InnoDB source engines, CHECK
constraints, triggers and incoming or outgoing foreign keys on affected tables require a
manual restore. A backup made without verified source trigger visibility also needs the
manual path. Destination views that use affected tables block the exchange when visible
to the WordPress account. Installations sharing tables with external applications or
views outside that account's visibility need a database administrator to plan recovery.
[MySQL view dependency visibility](https://dev.mysql.com/doc/refman/8.4/en/information-schema-view-table-usage-table.html).

The preflight verifies database-wide SELECT, INSERT, UPDATE, DELETE, CREATE, DROP,
ALTER, LOCK TABLES and TRIGGER privileges. If the current database contains a view,
it also requires SHOW VIEW to inspect dependencies created by another account. Overlapping
database grant patterns establish only the rights shared by every matching pattern.
[MySQL database grants](https://dev.mysql.com/doc/refman/8.4/en/grant.html).

The preflight also verifies dictionary access requiring
global PROCESS. PROCESS exposes server-wide metadata, so a shared host may reserve it
for its database administrators. Current verification recognizes direct database grants
and applicable direct global grants. Global grants alone cannot establish schema access
when partial revokes are enabled. MariaDB 11.4.13 rejected the locked RENAME with error
1192. The plugin supports the rehearsal on MariaDB and directs live recovery to the
manual SQL procedure.

## Decision

1. The rehearsal imports checked base tables into a random, private namespace. Each row
   batch commits with its cursor and an ordered digest of the original SQL bytes. The
   report binds the table transcripts to the exact manifest and snapshot. WordPress
   stores the report digest in the successful restore job.
2. The review checks the current destination and describes every table it will replace,
   create or keep. It also says what the exchange keeps from the running site and how the
   roles and active plugins of the two generations differ (decision 5). The confirmation
   binds the restore, report, physical table IDs, schema digests, selected administrator,
   that administrator's current credentials and database-backed permissions, the live list
   of active plugins and those differences. WordPress verifies the current password, typed
   home URL and user/session-bound review proof. The current user must have the configured
   backup capability, manage_options, edit_users, promote_users and update_core.
3. A separate apply job imports again with a new token. Its private job document exists
   before the first SQL mutation. The completed import must reproduce the reviewed
   transcript. The job records each original and shadow InnoDB TABLE_ID, schema digest,
   database, MySQL server UUID and ownership witness. The worker restores each shadow's
   original table comment and verifies that the native ID survived.
4. WordPress enters maintenance for the final exchange. The worker waits until the requests
   that started before maintenance have ended (see "Requests from before maintenance"
   below). It then sets bounded metadata
   and InnoDB lock timeouts, obtains WRITE locks on every existing source and the
   witness, then confirms the identities, schemas, permissions and dependencies again.
   It refreshes protected WordPress state in the destination, commits that copy, and
   moves every table plus the witness in one RENAME TABLE. The witness distinguishes a
   committed rename from a pending one after a lost reply. WordPress then flushes its
   local object cache, reads the roles again and ensures the heartbeat is scheduled.
5. The protected records are the current home and site addresses, the WordPress database
   version, which both generations must share, WP-Cron's lock (the `doing_cron` transient
   and its timeout), this plugin's options and transients, and the approving user's full
   record and user metadata including session tokens. The roles, the list of active plugins
   and the cron array are those of the generation that becomes live: the backup's for an
   apply, the earlier generation's for an undo. That list gets this plugin's entry if it
   lacks it, and under that generation's roles the approving user's own roles and
   capabilities must still give the five capabilities of decision 2 (amended 2026-11-23,
   see "Roles, active plugins and scheduled events" below; until then the running site's
   roles, active plugins and cron array were protected records as well). The account's ID,
   login or email conflicting in the destination stops the job. The SQL copy preserves the
   user ID and allocates local option and user-meta row IDs. A limit of 4,096 rows per
   protected source or destination set bounds the write-lock interval.
6. A confirmed undo uses the same exchange protocol and rechecks the current
   administrator. It binds to the physical tables observed at its review, which a rebuild
   may have renumbered since the apply (see "Table rebuilds" below). The original generation stays available for 24 hours after apply.
   Undo brings that generation live and retains the entire generation it replaced for
   another 24 hours. This preserves posts, accounts and settings changed since the apply
   for selective recovery by a database administrator. The two generations are never
   merged automatically. A deadline applies from the final exchange attempt, including
   after a lost response.
7. Heartbeat expiry checks the private name and native ID under a write lock before
   each DROP, checks at most eight objects per cleanup call, and removes the witness
   last. A rebuilt private table is kept and reported. A generation whose cleanup fails
   does not hold up the others. An interrupted window keeps its owner document through
   history pruning. Staging
   is pinned while an apply uses it and can expire independently afterwards. All-tables
   backups exclude verified physical tables retained by this plugin. Uninstall cleans
   owned generations before deleting their private job records.

## As built after the review of 0.3.0-rc.1

### Requests from before maintenance

WordPress checks its maintenance marker once per request, in `wp-settings.php` before it
loads the database class. A request that passed the check before the marker existed keeps
running. Its statements that wait for the exchange's table locks would run after
`UNLOCK TABLES` against the other generation: a post or an order inserted before the lock
would get its metadata in the restored tables, where its parent does not exist, and a later
row there could reuse its ID.

After entering maintenance, `Database\Restore\SessionDrain` waits two seconds, which covers
the step from WordPress's check to its connection. It then lists the other sessions of the
site's account whose current database is the site's (`performance_schema.processlist`,
columns `USER` and `DB`) five times a second, and the exchange starts only after that list
has stayed empty for one second, the quiet interval. Waiting only for the sessions of a
first listing would miss a request from before maintenance that loses its session, for
example to a proxy or a server timeout, and reconnects under a new connection ID: within
the quiet interval its new session is listed, and the interval starts again. The requests
that the maintenance gate admits on purpose are waited for the same way, because the server
cannot tell them apart: the plugin's cron events, the administration page and its status
poll, which follows three seconds after each answer, the job's control requests, and
WP-CLI. The tick's own WordPress session is the one that takes the locks and is not listed.
The job saves its swap marker, and for an undo the owner's record, before the wait, so
that only a few statements on that session separate the last empty listing from the table
locks.

The list comes from the Performance Schema because MySQL 8.4 raises deprecation warning
1287 for [`INFORMATION_SCHEMA.PROCESSLIST`](https://dev.mysql.com/doc/refman/8.4/en/information-schema-processlist-table.html),
also behind `SHOW PROCESSLIST`, and the restore port refuses warnings.
[`performance_schema.processlist`](https://dev.mysql.com/doc/refman/8.4/en/performance-schema-processlist-table.html)
gives a non-anonymous account its own sessions without PROCESS. On MySQL 8.4.11 with the
Performance Schema disabled it listed nothing, not even the asking session, so the preflight
and every listing require that session to be listed with the site's database (blocker and
code `performance_schema`).

An empty list must also be a complete one. A server that has run out of Performance Schema
thread instances (`performance_schema_max_thread_instances`) leaves further sessions out of
`performance_schema.processlist` for every observer, while `Threads_connected` counts them.
On MySQL 8.4.11 with the limit at 44, five client sessions were connected and three listed:
each listed session saw the other two listed ones and nothing of the remaining two, which
did not see their own rows either. With the limit at 8, none of six sessions was listed.
Neither `setup_actors` nor `setup_threads` hid a session; they change only what is
instrumented. `Performance_schema_thread_instances_lost` cannot prove completeness, because
`FLUSH STATUS` resets it to zero. So every listing compares `Threads_connected` from
`performance_schema.global_status` with the number of listed sessions that are not daemon
threads, and uses the list only when at least as many are listed as are connected; three
readings allow for a connection that opens or closes between the two counts. The comparison
runs before the account's sessions are read and again afterwards: a session that connected
without a thread instance in between is missing from the list, is still connected, and so
shows in the second comparison. Counting the
sessions of other accounts needs PROCESS, which the exchange already needs for the InnoDB
dictionary; without it the preflight reports `dictionary_privilege`. A list that cannot be
shown complete never counts as empty: the preflight reports `performance_schema`, and a wait
that ends with an incomplete list stops the job with that code, which is not retried,
because it names a server setting.
The listing leaves out this session by its connection ID: "Every connection has an ID that
is unique among the set of currently connected clients"
([CONNECTION_ID()](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html)).
The wait compares no other IDs; it only asks whether any other session is listed.

The bound: the wait ends with the tick, after at most 60 seconds and at least 5 seconds even
late in a tick. A tick with less than seven seconds left first defers the swap once to a
fresh tick, before it enters maintenance. If the account has not been quiet for the
interval by then, the job leaves maintenance and fails the step with the retryable code
`database_exchange_sessions`; the
import is kept, and the runner tries again after 30 seconds, doubling, at most five times.
One maintenance window therefore lasts at most about 62 seconds plus the exchange, whose
statements each wait at most three seconds for a lock.

What remains: a request that needs more than two seconds from WordPress's maintenance check
to its first query is not waited for, nor one that stays without a session for longer than
the quiet interval before it reconnects, for example after the server closed its idle
connection, nor a session of the account without a default database. A session that opens
and closes between two listings, within 0.2 seconds, is not seen either. Between the last
empty listing and LOCK TABLES lie a few statements on the exchange's session, a few
milliseconds in which a new session is not seen. Clients that do not stop at the marker,
WP-CLI among them, are waited for only while their sessions are listed; other database
accounts and applications with accounts of their own are not covered. Persistent
connections, long-running WP-CLI processes, another application that uses the same account
and open pages of the plugin whose polls leave no quiet second keep the account busy; the
exchange then refuses until they end.

### A binding of another server or database

`DatabaseGeneration::load()` still refuses a server that does not hold the private tables.
It now reports a different valid server UUID, a MariaDB server or another database name with
the code `database_exchange_foreign`. A server without a readable UUID cannot be told apart
from the original one and counts as unreachable, as before.

The plugin saves a binding with the server UUID and the database name of the server that holds
its tables. A binding whose saved UUID or database name is missing or malformed was changed
outside the plugin, and nothing can tell it apart from this server's. A database name is
malformed unless it has the form that the exchange takes, letters, digits and underscores, at
most 64 (`DatabaseGeneration::NAME`): the review of an apply refuses a database of another name
(`dictionary_names`), so the plugin never saves one, and until 2026-11-28 a name such as `site/`
beside the connected `site` made the binding of this database another database's, so that its
discard was offered for the private tables here. Such a binding is never `foreign`
(`DatabaseGeneration::place()` answers `unknown`), and `load()` refuses it with
`database_binding_unreadable` before it asks the server. Until 2026-11-26 such a binding was
compared with `null`, counted as another server's, and offered for a discard that would have
forgotten private tables on this very server. Now its discard and its undo are refused, the
list of bindings to discard leaves it out, a new database apply waits with the blocker
`database_binding_unreadable`, its expiry records once on its job that it cannot remove the
tables, with how to end that by hand, and the job then holds no other job (see "Records that
the expiry cannot clean up" below), uninstall refuses with the job and the code, and an
all-tables backup excludes none of its tables, as for a binding of another server.

- The job's cleanup and the heartbeat record such a binding once on its job
  (`database_foreign`) with what to do: review its discard on the Restores tab or with the
  command below, which show the database, the server UUID and the table names and drop
  nothing, and drop the tables by hand only where they can be verified. Backups and all other
  jobs start again; only a new database apply waits, as its review's blocker
  `database_exchange_foreign`. A binding whose server answers again is cleaned up as usual.
- The block of a new database apply follows what the connected server says now, not the mark
  of an earlier request: its review (`DatabaseChanges::blockers()`) asks the server once, when
  there is a finished binding, and `start_apply()` makes that review right before it creates
  the job, so that the block, the list of bindings to discard and the review of a discard
  agree in every state. A binding on this server blocks nothing, except an interrupted import,
  whose tables the heartbeat removes first (`database_exchange_cleanup`); one of another server
  or database blocks with `database_exchange_foreign`; one that a server without a readable
  UUID cannot place with `database_binding_unverified`; one whose record cannot be read with
  `database_binding_unreadable`; and a server that cannot be asked who it is ends the review
  with a refusal of its own (`database_binding_unasked`): its tables may be on that server, and
  a review has no job whose log could name the database error, which the text of a failed
  dump that it gave until 2026-11-27 pointed to. The routes of the review and the confirmation
  answer every other failure the same way since 2026-11-28 (`RestRoutes::database_failure()`):
  with the code that names it where it has one with texts of its own, otherwise with
  `database_review_failed`, which says that nothing recorded it; before, a database statement
  that failed without such a code was answered with the text of a failed dump as well, and a
  staged manifest that could not be read with the advice to check the repository. Until
  2026-11-27 the mark alone blocked, in the review and in `JobStore::create()`, which cannot ask
  the server: once the original database was connected again, a new apply was refused with the
  advice to discard a binding that the list did not offer and the review refused as verified,
  until a heartbeat had cleaned it up, which a cleanup that keeps failing never does. The mark
  still lets every other job start, and the list shows a marked binding while the server
  cannot be asked or identified.
- A discard forgets a binding that the connected server positively disowns, after a review
  and a confirmation like those of an undo (below), on the Restores tab, through
  `POST /database-changes/{id}/discard` or with `wp backups-for-restic database-discard
  <apply-job>`. The review names the database, the server UUID and every private table name
  the binding can own (`_p`, `_a`, `_u`, and `_t<n>` and `_b<n>` per table); the discard
  records the decision in the job (`database_discarded`, and the table names in its warning,
  which the limit of 50 warnings neither drops nor counts: `Job::warn_kept()` adds it after
  the limit and takes the place of no other warning, and `Job::warn()` keeps 50 of its own
  besides such warnings, also after a save, as job.json keeps their number as
  `warnings_kept`) and drops nothing. The rebuilt tables that an expiry keeps are named the
  same way. None of these names starts with the site's prefix; a database
  administrator drops those that exist on the server that holds them.
- Uninstall forgets such a binding without dropping anything: its tables are not on this
  server, and a table here with one of its names cannot be proven to be its copy. Private
  tables elsewhere keep names that begin with `_bfr_r_` or `bfr_r_`.
- An all-tables backup excludes only tables it can prove to be private copies. For such a
  binding it excludes nothing, so tables that a migration copied under these names stay in
  the backup. An unfinished import of this server excludes the shadows and the ledger that
  still carry its ownership comment.

### The review and confirmation of a discard

Until 2026-11-26 the discard was confirmed with the WordPress password alone through the REST
route, and with a prompt or `--yes` in WP-CLI: no review bound the decision to what the
administrator had seen, no site address was typed, and no route told the admin page which
binding exists and which tables it names, so the page had no control for it (reported with
pull request 58). An administrator without shell access whose site had moved to another
database could not get rid of the binding. Since then:

- `GET /database-changes/foreign` lists the finished database applies whose binding the
  connected server positively disowns, each asked about as its review asks. Where the server
  cannot be asked or identified, it lists those whose job recorded `database_foreign` and
  says that the list may be incomplete (`complete: false`). A binding whose record its review
  refuses as unreadable is not listed in any case: one of fields that the plugin does not save,
  one without its saved identity, one whose token or fingerprint cannot name its tables, or one
  whose saved exchange plan is not one that the plugin saves for it: a plan of another layout,
  prefix, database, server or number of tables, or whose tables are not those of its prefix
  (`DatabaseGeneration::readable()`, with the rules of `OwnedTables::valid()` and every check of
  `ExchangePlan::load()` that needs no server, `ExchangePlan::checked()`: the forms of the
  database name, server UUID and identities, and the tables as a list of unique names of the
  simple form that begin with the prefix, the WordPress state tables among them). `load()`
  refuses such a record with `database_binding_unreadable` before it reads any field or asks
  the server. The plugin saves a plan only for a binding that `load()` accepted, with the
  identity of the server that it asked then and the binding's prefix, which the source of the
  apply must have, so a plan and a binding that disagree were changed outside the plugin, and
  neither says where the private tables are. Until 2026-11-28 the plan's own tables were
  checked only by `ExchangePlan::load()`, which `load()` reaches only on the binding's own
  server: as another server's binding, a record whose binding and plan said `_wp_` while the
  plan's tables were those of `wp_` was listed, its review named private tables of the form
  `bfr_r_` and its discard forgot the binding of the `_bfr_r_` tables; on its own server the
  plan's check refused it with a FormatException, which ended every backup of all tables, and a
  new database apply did not wait for it. What a record of another server can still state
  without anything to compare it with: its token; a binding without a plan whose database or
  server was changed to another valid place, whose discard then names the right tables in the
  wrong place; and a change of the number of tables together with the pairs of its plan that
  leaves out a table other than a WordPress state table. Until 2026-11-27 the plan was compared with the connected server, and only for a
  binding of that server: a binding that named another database than its plan counted as
  another database's where the plan's was connected, and its discard would have forgotten the
  binding and the plan. Until 2026-11-28 the prefix was not compared: it decides by its first
  character whether the private names begin with `_bfr_r_` or `bfr_r_`, and on another server
  the review of a binding whose plan named another prefix listed the names of the binding's
  prefix while the plan's exchange had made tables of the other form.
- `POST /database-changes/{id}/discard-review` (`DatabaseChanges::discard_review()`) says what
  a discard forgets and what stays: the job and its restore, the database and server UUID that
  the binding names, the database and server UUID that the site uses now (`connected`), the
  private table names, the generation and the end of the window that the job recorded,
  whether the undo of that exchange ends with the discard (`undo_until`: an undo still in its
  window, which the site could review again once it uses the database that holds the tables),
  and what stays (`kept`: the database that the site uses, whose tables the discard does not
  touch; the private tables wherever they are; the job and its log). Nothing is asked of the
  database beyond its identity, and that once: the answer and `DatabaseGeneration::load()` take
  the same reading. Until 2026-11-28 they read it one after the other, so a connection that
  answered the first reading and failed the second ended the review as a database failure, or as
  a record that cannot be read where the second answer named no database. The digest is built as the exchange's
  (`DatabaseReview::digest()`, whose version 2 the exchange and its undo keep): version 2 of
  this review, the kind `discard`, the confirming user, everything that the review shows, and
  the binding's saved table prefix and fingerprint, which it does not show in full: the
  fingerprint is in the comment that proves a table to be the restore's copy and names none, and
  the prefix shows in the names only by whether it begins with an underscore. Version 1, until
  2026-11-28, did not cover them, so a fingerprint changed to another valid one after the review
  left its digest as it was and the discard of a binding that was no longer the reviewed one was
  accepted; a review of version 1 is refused as one that changed (`database_discard_changed`).
  The answer carries a review token bound to the session, the site address, the operation
  `discard`, the job and the digest.
- A connection in latin1 reports the name of a database such as `möbel` as bytes that are not
  UTF-8, which JSON cannot encode; until 2026-11-26 such a name ended the review of a discard,
  and that of an exchange into such a database, in an uncaught `JsonException`. Facts that
  JSON cannot encode are hashed with every key and string as hexadecimal, after the version
  followed by `:hex`, so their digest covers the bytes; every fact that JSON can encode keeps
  the digest that it had, version 2 of the exchange's review included, and a test pins both
  forms. The REST answer of a database review has U+FFFD in place of each byte that is not part
  of a valid sequence, as the snapshot routes answer names (`SnapshotBrowser::text()`); the
  confirmation carries the digest, not the name, so it confirms the review of the bytes. WP-CLI
  prints such a name with Go's escapes. An exchange into such a database is still refused
  (`dictionary_names`).
- The confirmation is that of an undo (`RestRoutes::confirmed_plan()`): `reviewed`, the typed
  `site_url`, the digest and the review token, and last the WordPress password through the one
  throttled check. The route needs `database_writes_allowed`, as the undo does, and takes the
  runner lock. Under it and under staging's guard the service makes the review again, and a
  digest that is not the current review's is refused with `database_discard_changed`: a
  binding whose record changed, a site that moved on to another database, an undo window that
  ended or a review of another user is not discarded. The job records who confirmed it, how
  and with which digest (`database_discarded`; the log line, which is written at best effort,
  names the digest as well), and its warning names the tables, which the limit of a job's
  warnings neither drops nor counts.
- The names of the tables that are left to remove by hand stay available to the
  administrator after the discard, whatever the job history does: for 90 days
  (`JobStore::DISCARD_LISTED_DAYS`, counted from the discard's own time) or until the
  administrator marks them as taken care of (`POST /database-changes/{id}/discarded-done`,
  `wp backups-for-restic database-discarded <apply-job> --done`, which record who did and when
  under `database_discarded.done`, under the runner lock, so that the pruning of the job
  history cannot remove the job between the check and the save). Until then `JobStore::prune()` keeps the job, and the
  Restores tab lists the binding under "Discarded bindings" with its names, from the answer of
  `GET /database-changes/foreign` (`discarded`), as `wp backups-for-restic database-discarded`
  prints them. Both lists of that answer come from one reading of the jobs, made before the
  server is asked, so that a discard that another request records meanwhile leaves its
  binding in one of them, never in neither. A time of the discard that only a change outside
  the plugin leaves, so late that the 90 days no longer fit into an integer after it, lists
  the tables with no end (`PHP_INT_MAX`) until they are marked as taken care of: the job
  stays, and neither list nor the pruning stops at it. The end of a database restore's window
  after such a time of its exchange or of its undo is recorded as no end in the same way
  (`JobStore::later()`); until 2026-11-28 it was a float, which no later reading took as a
  time, so that the window could neither be offered nor expire. The job is kept rather than the names copied into a record of their own,
  because the discard then stays one atomic write of one document: a second record could be
  lost after the binding was forgotten, or written for a discard that did not happen, and it
  would need a cleanup of its own. The texts that send the administrator to that job's log
  point to something that can be opened: its card, and the card of the review, have "Show the
  log of this job", and WP-CLI names `wp backups-for-restic logs`; the Logs tab lists only the
  latest jobs. After a lost answer to a confirmation the page reads the lists again and shows
  the result of a discard that the server recorded. It keeps every discard whose answer was
  lost until an answer or a list shows what became of it: among the discarded bindings, or in
  neither list. Until then that review offers nothing, since a second confirmation could meet
  the first at work. The page reads the lists again three seconds after every list of its
  last reading has answered (nine after a failed list of bindings), never beside a reading that
  has not answered: where the lists answer slowly, each answer can still show the outcome, and a
  host that answers slowly gets no more requests than it answers. A reading that has not
  answered thirty seconds after it began holds the next one no longer: the next starts then (since
  2026-11-29; before, three seconds later), so that a request that never answers does not keep
  the page from asking; its answer is still taken should it come. Once four readings that
  answered have not shown the binding discarded, which a request that did not reach the server or
  has not ended leaves, it says that it cannot tell and to open the review again, which says
  whether the binding was discarded; a reading that failed counts for nothing. It stops asking,
  and says so with what to do, where the list of bindings of the newest reading says that the
  account may no longer read the lists, when that answer arrives (before, only once every list
  of that reading had answered), and after ten readings in a row whose list of bindings failed or
  did not answer in thirty seconds (before, it asked for as long as the tab was open). A
  binding that a complete list neither offers to discard nor lists as discarded, as after the
  site was connected to the database that holds its tables again, closes its review with what to
  do next and offers no confirmation. Where a list that failed took the card of a waiting review
  away, the outcome area says what the page knows, with the job and its log. Each outcome stays
  on the page beside the others, also where one answer shows two (before, the second took the
  place of the first), and no answer of the list of undoable changes, also an older one, puts an
  undo card on the page for a job that an answer showed as discarded. An answer to a
  reading sent before the latest that a change on the page asked for changes nothing, and
  neither does an answer to a list that shows the list of a newer reading already, so that
  an older answer cannot put back the card of a binding that a discard forgot meanwhile, nor
  count as a reading after a lost answer. A newer reading whose list failed or has not answered
  showed nothing of it: a list that answers after it is shown, with the outcome that it may
  carry, and only a list of bindings that is shown ends a row of failed readings (since
  2026-11-30; before, a failure counted as the newer list, and a late list that it made the older
  one set the count back before it was dropped, so that with late and failed lists in turn the
  page asked without end and never showed the outcome). After a refusal of a review or a confirmation that
  says that a binding is gone or not as the lists showed it (`database_binding_discarded`,
  `database_binding_missing`, `database_binding_verified`, `database_discard_changed`, and the
  codes of a record that cannot be read), and after an undo preview or confirmation answered
  with `database_exchange_changed`, the tab reads its lists again, so that no card goes on
  offering the review or the undo of a binding that another session discarded. "Show the log of
  this job", and a row of the Logs tab, read a log once at a time, and a read that failed says
  so in place of the log. An end that does not fit into an integer (`JobStore::later()`) is
  shown as no end, on the page and in WP-CLI, where it was "Invalid Date" and the year
  292277026596, and a time of a discard past every date that a JavaScript Date holds, which only
  a record changed outside the plugin states, is left out of the card and of WP-CLI's listing
  (since 2026-11-29). Until 2026-11-28 the page kept one discard whose answer
  was lost, which the next list or the answer to another discard cleared without its outcome,
  offered the confirmation again at once, checked only the list of bindings for its age, and
  let a failed earlier read of a log replace the one that a later read showed. Uninstall
  forgets the listing with every job.
- A binding that cannot be discarded is answered with what is the case:
  `database_binding_missing` (no database apply with a binding of this ID), `job_unreadable`
  or `job_inaccessible` with the ID of a stored job whose document cannot be read, this one's
  or any other's (`JobStore::active_or_refuse()`: such a job may be a queued undo of this
  binding, which the discard would take away; one pass over the jobs finds both, so that a
  document that becomes readable or unreadable in between is not missed),
  `database_binding_discarded`, `database_binding_busy` (the job or an undo of it has not
  ended), `database_binding_verified` (the connected database holds the tables),
  `database_binding_unverified` (a server without a server UUID, which cannot be told apart
  from the original one) and `database_binding_unreadable` (a damaged record). The discard has
  no job of its own: a database failure during its review or the discard itself is written to
  the log of the job that holds the binding and answered with `database_discard_failed`, which
  points there. The log takes nothing more once it has reached its size limit of 1 MiB
  (`EventLog::write()`), and the job document records nothing of the failure: the answer is
  then all that holds it. Its hint says so, and that WP-CLI, which appends what the database
  raised to the text, prints the error in any case; and that the binding stays meanwhile, with
  its tables, so that no other database restore starts, until the discard is reviewed again
  once the server answers (until 2026-11-28 it said that the log names the error, full or not).
  Until 2026-11-26 such a failure was answered with the text of a failed backup,
  "The log of the job contains the database error". A private directory whose jobs cannot be
  read, or in which the decision cannot be recorded, is answered with
  `database_discard_storage`, a runner lock held by another request with
  `database_discard_busy`. Any other failure is unexpected: nothing records it, and
  `database_discard_unexpected` says so and that WP-CLI prints its details, where it is
  appended to the text.
- WP-CLI prints the same review with its digest and asks for the site address on a terminal; it
  refuses where there is no terminal to ask, after the review, which gives a script its digest.
  Its input and its output both have to be a terminal: with the output redirected into a file,
  the review and the prompt went there unseen, and until 2026-11-28 the address typed on the
  terminal still discarded the binding.
  A script confirms with both `--site-url` and `--digest`, the digest of a review that an
  earlier run printed: `--site-url` without `--digest`, and a `--digest` without a value, empty
  or not 64 lower-case hexadecimal characters, are refused before the review, so a script whose
  digest variable came out empty does not confirm the review of the same run. Both are declared
  with an optional value, so that WP-CLI hands over a bare flag instead of dropping it with a
  warning. It does not ask for the WordPress password: whoever runs it can read and change the
  site's files. A WordPress user selected with `--user` needs the capabilities of
  `database_writes_allowed`. `--yes`, which skipped the only confirmation before, is refused with
  an error that says so.
- The admin page lists these bindings on the Restores tab under "Private tables on another
  database server", and the card of an undo whose review answers `database_exchange_foreign`
  offers the same review. Every name is shown as text, escaped where it does not print.
- The discard needs the capabilities of an undo, `update_core` among them, and WordPress gives
  that capability to no account under `DISALLOW_FILE_MODS` or a `file_mod_allowed` filter that
  refuses it. The guard stays as strong as the undo's. The review and the list say why an
  account may not confirm (`write_lacking`, `file_mods_disallowed`), and the page says it in
  its words and names the WP-CLI command, which needs neither when it runs without `--user`.
- A runner lock held by another request (409 `database_discard_busy`) leaves the review
  valid: the page keeps the confirmation as it was filled in, except the password, and says to
  confirm it again in a moment. Other refusals of the confirmation (409) mean that the review
  changed, and the page removes it.

### Lost replies

After a lost reply to the swap's RENAME, WriteBarrier closes the session. The cleanup of the
same request no longer reads the outcome through the closed handle; it reconciles in a later
tick on a new session. While the outcome cannot be read, because the server is unreachable
or the old session still holds its advisory lock, the cleanup waits for at most ten minutes,
then ends the job. The WordPress connection that the restore port closed is replaced by a
new one before its next use, also right after the loss, so the rest of the request and a
WP-CLI process that runs several ticks go on. Nothing continues the old session's work.

An undo saves its attempt and timestamp on the owning apply before its RENAME
(`database_undo_attempt`). The heartbeat recognises a committed undo from it, as it
recognises a committed apply from the apply's own timestamp, records the 24-hour window from
the attempt and notes the recovered outcome on the undo job if that still exists.

### Table rebuilds

On MySQL 8.4.11 these operations assigned a table a new `TABLE_ID`: `OPTIMIZE TABLE`, which
InnoDB maps to `ALTER TABLE ... FORCE` ([OPTIMIZE TABLE](https://dev.mysql.com/doc/refman/8.4/en/optimize-table.html)),
`ALTER TABLE ... FORCE`, `ALTER TABLE ... ENGINE=InnoDB`, `TRUNCATE TABLE`, a column type
change, `CONVERT TO CHARACTER SET`, a `ROW_FORMAT` change and an `ALTER` that rebuilds in
place, such as `ADD COLUMN ... ALGORITHM=INPLACE`. These kept it: a comment change,
`ADD COLUMN` with the default instant algorithm, `ADD INDEX`, `ANALYZE TABLE`, an
`AUTO_INCREMENT` change, `RENAME TABLE` and `ALTER TABLE ... RENAME`. The name, definition
and comment survive a rebuild; `TRUNCATE` also removes the rows.

- The undo review binds the undo to the tables that hold the applied generation's names
  now, as long as every retained table and the witness are the recorded ones. The
  confirmation digest covers the observed identities. The undo job keeps them and saves
  them on the owning apply before its RENAME, so the generation it replaces expires under
  its new identities.
- A witness whose recorded identity is gone from all three witness names is recognised when
  exactly one of them holds a table with this operation's ownership comment. Cleanup saves
  the new identity in the plan and reports `database_exchange_rebuilt`. The comment binds the
  table to the random token: the same proof that lets cleanup drop the shadows of an
  unfinished import.
- A rebuilt retained table or shadow cannot be proven to be this operation's copy. The undo
  review refuses with `database_exchange_rebuilt`. Expiry keeps such a table, records its
  name on the job (`database_rebuilt`) with a warning, and drops the tables it can prove as
  before; the job keeps the name until the table is seen gone or marked as taken care of (see
  "Tables that the expiry cannot prove"). It looks when it starts and again after its last DROP, before it forgets the
  binding, so a table rebuilt while expiry runs over several ticks is named as well.
- An apply still binds to the live identities confirmed at its review: a live table rebuilt
  during the import makes the apply refuse, and the administrator reviews it again.

### Preflight settings and packet size

The preflight reports `innodb_table_locks` when LOCK TABLES takes no InnoDB table locks,
`binlog_format` when binary logging is on for the session in the statement format, and
`wsrep_on` on a MySQL-family Galera node, which takes LOCK TABLES for itself only. With
statement-based logging MySQL 8.4.11 returned note 1592 for the protected copy's
`INSERT ... SELECT` into AUTO_INCREMENT tables, which the restore port refuses. The values
come from `SHOW SESSION VARIABLES`, because reading `@@binlog_format` raises a deprecation
warning. Expiry needs InnoDB table locks as well: it drops each private table under the
exchange's write barrier, which locks the table, checks its identity and refuses to start
without them. One barrier stays the locking contract for every DDL on private tables; a
generation exists only if the setting was on at the exchange, and when it is switched off
later, the heartbeat retries and the job log names it. Expiry depends neither on the
binary log format nor on Galera or the Performance Schema (`SwapCatalog::EXCHANGE_ONLY`).

The importer reads the session's `max_allowed_packet` once per tick and refuses a batch that
would not fit before sending it (`database_restore_packet`, ADR 0035). The refusal names the
batch's SQL size, the limit it needs and the session's limit. The needed limit is a multiple
of 1024, because MySQL 8.4.11 rounded a larger value down to one without a warning. Since
2026-11-27 it compares the largest statement that the manifest records for each table with
that limit before the first statement of the tick, and refuses with
`database_restore_packet_limit`, which names the limit that the largest one needs; a table
without the record is still checked batch by batch (ADR 0035).

### Session settings

The restore works on the site's own connection, the one that WordPress opened. What the
server's settings, its `init_connect` or code that ran earlier in the request left on that
session can change the result of a statement without an error, or make a statement fail. The
restore sets each setting of the first kind, in one place: the `Session` that these parts of
the restore run in: the import's ticks, the rehearsal's report, the review's inspection
(`SwapCatalog::review()`), the plan of the exchange, the exchange and its undo, cleanup and
expiry; some reads run outside it (below). `Session` saves the session's values first and gives
them back when it ends, so neither WordPress nor other code meets the restore's settings. Until
2026-11-27 it set only the character set, the SQL mode, the time zone and the checks of the
import. On MySQL 8.4.11, with the setting below on the session, the restore without it did
what each line says; the database suite shows each case, on MariaDB 11.4.13 as well where a
line names it. Where the servers differ, `Session` asks the server which variables it has
(`SHOW SESSION VARIABLES`, once the row limit is lifted) instead of trying one and ignoring its
error. A server may warn about the statement that sets a variable that it deprecates: `Session`
accepts that one warning once the variable reads back as set (`sql_mode`, `sql_notes`,
`explicit_defaults_for_timestamp`), and every other warning, of its own statements as of the
dump's, still refuses.

- `sql_select_limit` is set to its largest value, the server's default; `DEFAULT` would be
  the server's own setting again. A limit cuts `SELECT` and, on MySQL 8 and MariaDB, `SHOW`
  short without an error, unless a statement has a `LIMIT` of its own. With a limit of 1 the
  review saw one of the account's grants and one of its session settings and named missing
  privileges and disabled InnoDB table locks that were there; the plan of the exchange, the
  exchange itself and an expiry refused for the same reasons, and the rehearsal's report lost
  the backup's role map and list of active plugins (the columns of its options table were cut
  to the first) and all but one of the tables with a CHECK constraint. The list of live tables
  that the check against the InnoDB dictionary compares had no `LIMIT` either, so a limit above
  the number of grants could hide a live table from it. The reads that run before `Session`
  lifts the limit or after it gives it back have a `LIMIT` of their own: its read of the
  settings, the importer's read of `max_allowed_packet` and the release of the import's lock.
  Under a limit of 0, `Session` refused with the text about autocommit, which was on.
- `completion_type` is set to `NO_CHAIN`, and the `Session`'s own `ROLLBACK` statements say
  `AND NO CHAIN NO RELEASE`. With `CHAIN` the guard's `ROLLBACK` began a new transaction: the
  next `Session` of the same request refused with error 1568, and the site's session stayed
  in a transaction, so that what WordPress wrote afterwards in that request was never
  committed. With `RELEASE` the guard's `ROLLBACK` closed the connection.
- Notes count as warnings. With `sql_notes` at 0 a note does not count as a warning, which
  the restore port refuses: a value that the server changed with a note, as a time that a
  DATE column drops, was imported. MySQL has `sql_notes` only. MariaDB has `note_verbosity` as
  well (from 10.6.16) and records a note only when both let it: with `note_verbosity` empty,
  its documented way to switch notes off, or with `sql_notes` at 0, the restore without these
  settings imported the changed value. `Session` sets `note_verbosity` to `basic` where the
  server has it, the notes that MariaDB gave before it (`unusable_keys` and `explain` add notes
  about keys that a statement cannot use), and switches `sql_notes` on where it is off.
  MariaDB 11.4.13 and 11.8 answer that statement with warning 1287, deprecated, and MariaDB
  10.11.19 with none; the warning is accepted once `sql_notes` reads back as on, and `close()`
  gives the value back the same way. Only a `Session` with the dump's manifest, that of an
  import tick, of the rehearsal's report or of the plan of an exchange, refuses when notes
  cannot be made to count (`database_restore_notes`): a server that reports neither variable,
  a value other than `ON` or `OFF`, or `sql_notes` that does not read back as on. A `Session`
  without one, for cleanup, the review, the exchange, its undo or expiry, does not refuse for
  notes; it still switches them on where it can. A failure of the server or of the connection
  while `Session` sets the notes keeps its own code in every `Session` (a lost connection,
  2006 or 2013, reads as `database_restore_busy`): only the three cases above are a refusal
  for notes. The first version of this, in the same pull
  request, refused `sql_notes` off on MariaDB in every `Session` (below, "A condition that
  lasts").
- `sql_safe_updates` is set to 0. With 1 the copy of the protected options, which selects by a
  part of their names that no key serves, was refused with error 1175 under the write locks.
- `explicit_defaults_for_timestamp` is switched on for an import where it is off and the
  server lets the session do so. Off, the first `TIMESTAMP` column of a CREATE that is not
  declared NULL and has no default got `DEFAULT CURRENT_TIMESTAMP ON UPDATE
  CURRENT_TIMESTAMP`, and later ones a zero default, which the dump's definition has not,
  without a warning, and after an exchange the live table changed that column on every
  UPDATE. Setting it off warns that it is deprecated (1287, MySQL 8.4.11 and MariaDB 11.4.13),
  which `close()` accepts once the value reads back. MariaDB 10.6.8, 10.6.23 and MySQL 5.7.37
  have it off by default. MariaDB 10.6.8 refuses the switch for every account (1238, read
  only), MySQL 5.7.37 for an account without SUPER (1227); MariaDB 10.6.23 lets an ordinary
  account make it, and so does MySQL 8.4.11 with the global value off. Where the server
  refuses the statement with one of these two errors, the import goes on with the server's
  implicit defaults, as without this setting and as an import by hand with the command-line
  client on that server would create the tables, and `Session` records nothing to give back
  for it; any other failure still refuses, with its code. The first version of this, in round
  three of the pull request, refused every import there. `Session::implicit_timestamps()` says
  so: the rehearsal's job log has a warning and its report the finding
  `implicit_timestamp_defaults`, which holds up no exchange. The tables are not named: the
  import reads each definition once, in the tick that creates its table, and keeps nothing of
  it beyond the ledger, so naming them would mean reading every definition again for the
  report or a new column in the ledger.

  The exchange needs MySQL 8.0.22 or later. By MySQL's manual (read, not run), "as of MySQL
  8.0.18, setting the session value of this system variable is no longer a restricted
  operation" ([8.0](https://dev.mysql.com/doc/refman/8.0/en/server-system-variables.html#sysvar_explicit_defaults_for_timestamp));
  the 8.4 manual names no restriction, and the pages of 8.1 to 8.3 lead to it. So no server
  that can exchange is expected to refuse the switch. So that one that does is seen, the
  review of an apply asks its `Session` (which tries the switch once and gives the value back)
  and answers `implicit_timestamp_defaults` as it answers `invisible_primary_key` below: the
  page shows it, the review's digest binds it, and it blocks nothing. A `Session` without the
  dump's manifest leaves the variable alone unless it is asked.

`sql_generate_invisible_primary_key` (MySQL 8.0.30 and later) gives every table that the server
creates without a primary key an invisible one, a column `my_row_id`. Only an account with
`SESSION_VARIABLES_ADMIN` may switch it off for its session, and the site's account cannot (1227
on MySQL 8.4.11), so the restore leaves it alone: the review of an apply reads it inside its
`Session` and answers `invisible_primary_key`, which the page shows and the review's digest
binds, and which blocks nothing. A table of the backup without a primary key then comes live
with that column.

The settings of the second kind stay the server's. A statement that one of them stops ends
the operation with an error, as a lost connection does, and nothing is left half done:
`max_execution_time` (MySQL) and `max_statement_time` (MariaDB), `max_join_size` and
`sql_big_selects`, `group_concat_max_len`, which no statement of the restore uses, and
`lock_wait_timeout` and `innodb_lock_wait_timeout` outside the write barrier, which sets
both to three seconds. Neither kind are the settings that no statement of the restore depends
on, which were checked one by one: `max_sort_length` (on MySQL 8.4.11 the restore's `ORDER BY`
of table names and numbers stayed in order at its minimum of 4; on MariaDB a value below the
length of two names that begin alike can only change the order in which the rehearsal
report lists them), the connection's collation (every comparison of the restore has a column
or a binary string on one side), the transaction isolation level and the time zone outside an
import (no statement of the review or the exchange reads a TIMESTAMP).

Some reads run on the site's session outside a `Session`, with the site's own settings, as
WordPress reads: the review's list of the live tables; the running site's role map, list of
active plugins and the approving administrator's own roles and capabilities
(`DatabaseReview::state()`, in the review of an apply and of an undo); the administrator's
authority (`WordPressState::authority()`), which the exchange reads again inside its
`Session` under the write lock and compares before it changes anything; the server's facts
behind a stored binding (`SwapCatalog::facts()`); the packet limit that the importer reads
before it takes its lock; and the drain's lookup of its own account and its list of sessions
(above). Each returns one row or has a `LIMIT` of its own, so a row limit of 1 or more cuts
none of them, which the review under a limit of 1 shows on both servers. Under a limit of 0
the reads without a `LIMIT` find nothing: the three single-row reads of `authority()` then make
the review block with `database_admin_collision`, which is closed but names the wrong cause.
The live tables and the account are read as bytes (`CAST(… AS BINARY)`): a site whose
connection uses latin1 would otherwise get a table or account name in another script as
question marks, so that the review listed a live table under a name it does not have and the
drain matched no session of an account whose name is not in latin1, and waited for none. The
authority's fingerprints are computed by the server; the role map, the plugins and the
capabilities come in the connection's character set, as WordPress reads them.

### A condition that lasts

A rehearsal records its binding before its first statement (`DatabasePreview::bind()`), and a
finished job with a binding holds every later job, scheduled backups included
(`database_exchange_cleanup`), until its cleanup has removed the tables that it names. A
condition of the server, of its `init_connect` or of its configuration that makes `Session`
refuse, and lasts, must not reach both the import and that cleanup. The first version of the
notes above did: on MariaDB 11.4 and 10.11, with `sql_notes` off, the first tick refused, then
the cleanup, which only drops tables, so that one rehearsal stopped every later job for as long
as the server kept the setting, which a site on shared hosting cannot change.

Two rules hold it now. `bind()` opens and closes a `Session` for the import before it records
anything, so that a condition that refuses an import ends the rehearsal before there is a
binding; and a `Session` without the dump's manifest refuses only for what its own statements
need. Each refusal of `Session`'s constructor, on MySQL 8.4.11 and MariaDB 11.4.13:

- **No row for the settings** (a row limit of 0): not a refusal any more; the read has a
  `LIMIT` of its own, and `Session` lifts the limit. The destination that the binding records
  and that every tick and every cleanup compares is read in a `Session` too. A rehearsal and
  its cleanup run under a row limit of 0 (tested). Before, the first read found no row and
  refused with the text about autocommit, in the first tick and, while the limit lasted, in
  every cleanup.
- **Autocommit off**: refused by every `Session`. With it off, every statement of a request
  opens a transaction that the DROP of a cleanup would commit, and nothing that WordPress
  writes is kept, so it lasts on no site that works. A rehearsal that meets it ends at
  `bind()` and leaves nothing (tested); a cleanup that meets it in one request goes through in
  the heartbeat's next (tested). Before, `bind()` recorded the binding without a `Session`: the
  first tick refused, and while the condition lasted, so did every cleanup.
- **A transaction of someone else** (the guard's `SET TRANSACTION READ WRITE` fails with
  1568): refused, and of the moment: it protects that transaction from the implicit commit of a
  DROP. A rehearsal that meets it ends at `bind()` (tested); before, its first tick refused and
  a later cleanup went through.
- **A setting that cannot be read, or a value that is not a number or a switch**: refused;
  neither server gives one, and the values are written into the statements of `close()`. The
  `Session` before the binding meets it first.
- **A setting that it cannot make**: of what `Session` sets, only `sql_notes` (MariaDB 11.4
  and 11.8), `explicit_defaults_for_timestamp` set off and WordPress's legacy SQL modes warn,
  and those warnings are accepted once the value reads back. Notes that cannot be made to
  count refuse only a `Session` with the dump's manifest, and only such a `Session` sets
  `explicit_defaults_for_timestamp`; a server that does not let it (1238, 1227) refuses
  nothing. The `Session` before the binding meets anything else first. Before this pull
  request, only the SQL mode that `close()` gives back warned, and `close()` accepted that
  warning as it does now.

Every statement that `Session` sends was run as an ordinary account, with `ALL` on its databases
only, on MariaDB 10.6.8 and MySQL 5.7.37 with their default settings: each of them runs there,
but the switch of `explicit_defaults_for_timestamp` above and `note_verbosity`, which neither
server has and which `Session` therefore does not set. MySQL 5.7.37 answers the statement that
sets the SQL mode with warning 3090, a change of the deprecated mode `NO_AUTO_CREATE_USER`, which
its default SQL mode has and WordPress keeps: the port refuses it, so no import runs on that
server with its default settings, also before this pull request.

### Several generations

Expiry visits the owning jobs newest first. A generation whose cleanup fails is reported on
its job, and the older ones are still expired; the first failure is raised after every due
generation had its turn. A generation whose record cannot be read is not such a failure: no
later heartbeat gets further, so the expiry records it once and raises nothing, except for
uninstall (see "Records that the expiry cannot clean up").

The saved cleanup cursor names the next table to drop, at most the binding's number of tables,
which stands for the witness: the call that passes it forgets the binding in the same save, so
the plugin never saves a cursor beyond it. Such a cursor, a generation of the cleanup that no
exchange has, and a generation or a recovery window that the record cannot give where the
witness says that the exchange was made or undone, are refused with
`database_cleanup_unreadable` (`DatabaseGeneration::cleanable()`). Until 2026-11-28 a cursor
beyond the count made the cleanup begin there, drop nothing and forget the binding; its tables
stayed on the server, out of every exclusion of a backup and named nowhere.

### Records that the expiry cannot clean up

A finished apply without a recovery window and without the mark of another server is an
interrupted import or exchange on this server, and it holds every new job until the heartbeat
has removed its tables (`JobStore::require_idle()`). Where its record cannot be read, the
binding (`database_binding_unreadable`) or how far its cleanup got
(`database_cleanup_unreadable`), no heartbeat gets further, and its discard is refused as
well, since its tables may be on this server. The expiry records that once on the job
(`database_unreadable`), with a warning that the limit of a job's warnings keeps: what is the
case; that backups and other jobs go on while no other database restore can start and the
plugin cannot be deleted; the tables by name where the binding can be read, and otherwise how
to find them, by their names, which begin with `_bfr_r_` or `bfr_r_` and the restore's token;
and the ways out. The way that drops nothing comes first: an unchanged copy of the job
document, put back, lets the heartbeat's cleanup go on. Otherwise the one that the texts of
`job_unreadable` name: a database administrator drops by hand only the tables that they have
verified to be this restore's, then the job's folder is moved out of `jobs/` and that copy kept.
The ownership comment is no way to find the tables (since 2026-11-29): the retained tables of an
applied exchange, the site's earlier database, keep the site's own comments, and every other
restore's private tables carry a comment of the same beginning. Before, the texts said to find
the tables by their names and by their comment, and docs/06's query by the comment missed the
earlier database and listed the tables of every other restore, which their own cleanup and undo
need.
From then on the job holds no other job, as one of another server does; a new database apply
waits with the code of its record, the review of its discard names that code, and uninstall
refuses with the job and the code, since the tables would stay behind with no record that names
them. Until 2026-11-28 each expiry was deferred and reported like a database failure: such a
record held every new job for good, with texts that sent the administrator to the database
connection, and nothing in the plugin ended it. A discard of a record that cannot be read, which
would name every table that its token and its ownership comment give, would end it inside the
plugin; it would need a review, a confirmation and texts of its own and is not built.

An applied exchange whose recorded fingerprint was changed is such a record too (since
2026-11-29): its witness, under the binding's name and with the plan's identity, carries the
ownership comment of the original fingerprint, and the exchange refuses every status read of it
("occupied by a table that this import does not own"). Where the cleanup of a binding meets a
database failure, the expiry asks once whether one of its witness names holds a table that the
binding does not own (`DatabaseGeneration::disowned()`, `TableExchange::disowned()`); where one
does, it records the binding as one whose cleanup record cannot be read
(`database_cleanup_unreadable`), as above. Where the question cannot be asked, also because the
connection cannot be opened again, which is the state in which a cleanup fails, the ownership is
unknown: the binding is deferred with the run's first failure, and the expiry goes on with the
older bindings. The cleanup does not skip the
witness as the cleanup of an import skips a table of another owner: the witness says which
generation is live and which one is retained, and without it nothing can be dropped or told
apart. The binding is kept with every name that it can own, and an unchanged copy of the job
document, put back, lets the cleanup go on. Until then each expiry of such a binding was deferred
as a database failure, with the texts of the database connection, on `main` as well. An exchange
whose token was changed before its cleanup began finds no witness under the binding's names; it
is still deferred as a database failure.

So is an exchange whose witness was converted to another engine after the apply (since
2026-11-30). The status read looks the witness up in the InnoDB dictionary, finds none under the
binding's names and refuses ("lost its versioned physical state witness"). `TableExchange::disowned()`
looks the three names up among the tables and views of every engine (`information_schema.TABLES`,
with a limit of its own), so it sees such a table, and `OwnedTables::exists()` finds that the
binding does not own it. The three answers stay apart: a name without a row holds no witness and
names no other owner, a row that the binding does not own makes the cleanup one that cannot go on,
and a lookup that fails leaves the failure as it was. Converting the witness back to InnoDB is a
rebuild that keeps its comment, which the cleanup recognises, so it lets the cleanup go on. Until
then the names were looked up in the InnoDB dictionary alone: each expiry of such a binding was
deferred as a database failure, and an exchange that stopped before its swap held every backup and
every other job for good, on `main` as well.

### Tables that the expiry cannot prove

The cleanup drops only what it can prove to be the binding's: the shadows of an import by their
names and ownership comment, the tables of an exchange by their recorded identities. Where the
record no longer gives that proof, the cleanup reaches its end and leaves tables of the binding
behind: those of an import whose fingerprint was changed, whose comments then name another
owner; those that a cursor beyond them skipped; and the witness and retained tables of an
exchange whose token was changed after its cleanup began. Before it forgets the binding, the
expiry looks once in the connected database for the tables of the plugin's names that still
carry it (`DatabaseGeneration::left()`): those whose name carries the binding's token, those
whose ownership comment names that token, and for a binding with a plan those that are physical
tables of the plan. The tokens of the other records that hold private tables, another apply's
binding or a rehearsal's, are left out as the tables are listed, before any identity is looked
up (since 2026-11-29; before, they were left out afterwards, and their identities were looked up
too); the fingerprint alone does not count, since a rehearsal and a second apply of the same
backup carry it too. The search has no pages and keeps no position: measured on MySQL 8.4 it
takes 3 to 20 ms, and up to 1.6 s only beside thousands of private tables of no stored record.
It runs once, at the end of the cleanup, and does not begin past the end of a tick: the cleanup
then returns unfinished with the cursor at its last ordinal, and the next tick repeats that
ordinal, finds its table gone, and searches. It names what it finds on the job
(`database_left`) with a warning that the limit of warnings keeps, as for rebuilt tables, records
with the names the database and the server UUID of the binding (`database_left_on`), drops none
of it, and forgets the binding. Until 2026-11-28, and on every version before, the binding was
forgotten and the tables stayed on the server named nowhere. A record whose token and
fingerprint were both changed names other tables altogether, which nothing can link to it.

The names live as long as the tables may (since 2026-11-29). `JobStore::left_tables()` gives
the names of `database_left` and of `database_rebuilt`. While a job has any:

- `JobStore::prune()` keeps the job, with its warnings and its log;
- the Restores tab lists them under "Private tables left by a cleanup", from the answer of
  `GET /database-changes/foreign` (`left`), and `wp backups-for-restic database-left` prints
  them;
- uninstall asks once, with one query for the names of every such job, whether one of them is
  in the connected database, and refuses with `database_tables_left` and the job while one is,
  whether or not the binding is still there. Where none is, it goes on, also where the site uses
  another database or server than the one that held them, where it cannot see them: the names
  are then deleted with the plugin's files.

A name that the listing does not show is gone only where the server says so: a query of the
table fails with `ER_NO_SUCH_TABLE` (1146). The listing (`information_schema.TABLES`) shows only
the tables that the session's account has a privilege on, so an account whose grants are on
single tables sees none of the others, and the server refuses it a query of such a table with
`ER_TABLEACCESS_DENIED_ERROR` (1142) whether or not the table is there; any other answer says
nothing either. The heartbeat then keeps the names, and uninstall refuses with
`database_tables_left` (since 2026-11-30; before, a listing that showed none of them let the
names go and uninstall go on while the tables were there). Uninstall asks the question for
every job whose tables are not positively elsewhere (`DatabaseGeneration::left_elsewhere()`,
which tells it as `place()` does of a binding): one whose recorded place is the connected
database and server, one that records none (`left_place()` null), and one on a server whose
UUID cannot be read, which cannot be told apart from the recorded one. In each of them an
account that cannot see the tables may well be in their database. For a job of another database
name or another valid server UUID, and on a MariaDB server, it is not asked, whatever the
account may see, and uninstall goes on as before: absence from another place proves nothing
either way, and such an account would get 1142 there for a table that is not there either. The
listing counts for every job, so a table that is seen in the connected database refuses
uninstall wherever its record puts it. The heartbeat asks only for the jobs whose recorded place
is the connected database and server, since it lets names go on the answer, and only until the
end of its tick: each table that the listing does not show costs a query of its own, a table
that was not asked about is not known to be gone, and the next heartbeat asks again.

The names are let go (`database_left_done`) only when the heartbeat, connected to the database
and the server that held them, sees none of them there, or when the administrator marks them as
taken care of (`POST /database-changes/{id}/left-done`,
`wp backups-for-restic database-left <apply-job> --done`, under the runner lock, as the mark of
a discarded binding). Absence from another server proves nothing: after a migration or a
failover only the mark lets them go. A later cleanup that names more tables lists the job again.

The mark covers what the list showed, as a discard is bound to its review (since 2026-11-30).
Each entry of the list carries a digest over the job, the database and the server that held the
tables, and their names (`DatabaseReview::digest()`, version 1 of its own); the page sends it
with the mark, and `--done` needs it as `--digest`, which the listing prints. The mark compares
it with the entry as it stands, under the runner lock, and refuses one that differs with
`database_left_changed`, marking nothing; the page then reads the list again. A cleanup that
runs over several ticks adds names to its job while the job is listed: `kept()` names the
rebuilt tables when it first reads the generation, and the end of the cleanup adds those that
it found then and those of `left()`. It holds the runner lock while it does, so a digest compared
under that lock covers no name that the request did not show. Until then the mark took the job
alone and covered whatever the job named when it arrived: a list read while a cleanup still ran,
and a mark sent after it ended, let go of names that the page never showed, and uninstall then
went on with those tables there. The page and the command say beside the mark what it gives up,
and the page offers it once the administrator has confirmed that the tables are taken care of.
It asks for no password: it changes nothing in the database, needs the capabilities of a
database write, and the mark of a discarded binding asks for none either.
Names that an earlier version recorded without their place have the place of the binding while
it is there, and none after it: only the mark lets those go.

They have a list and a mark of their own and are not shown among the discarded bindings, for
two reasons. The entries of that list are what tells the page that a discard whose answer was
lost was recorded, and a job that left tables was not discarded. And
a discarded binding's tables are on a server that the site no longer uses, where the plugin can
never see them gone, so they are listed for 90 days; these are listed with no end, because the
plugin can look where they were left. Until 2026-11-29 the expiry named them and forgot the
binding in the same save. Uninstall, which looked only at bindings, then went on, and the job
history pruned the job with the names after `keep_jobs` later jobs; rebuilt tables had the same
gap since they were first named. Uninstall's own cleanup kept the binding of such tables for its
refusal, which held only where uninstall reached the end of the cleanup before the heartbeat.

### Roles, active plugins and scheduled events

Until 2026-11-23 the exchange copied the running site's role map (`{prefix}user_roles`), its
list of active plugins and its cron array into the generation that it brought live. A restore
of a clean backup therefore kept what had changed on the site since the backup: a
capability given to the subscriber role after the backup reached every restored subscriber,
and a plugin activated since stayed active. The review did not show it, and the confirmation
said only that the site address, the administrator's account and sessions and the backup
configuration were kept (finding B1-5 of the review of 2026-11-20). A restore brings back
what the backup holds. The exchange now keeps from the running site only what keeps the site
reachable, the approving administrator in control and this plugin able to finish, report and
undo the exchange:

- `home` and `siteurl`, so that the site answers at its address;
- `db_version`, which both generations must already share (decision 5);
- `_transient_doing_cron` and its timeout: the WP-Cron request that runs the exchange holds
  this lock, and `wp-cron.php` compares it after every event;
- this plugin's options and transients: its settings, its encrypted secrets and its state;
- the approving administrator's user row and all of their user meta, session tokens and their
  own roles and capabilities included.

The roles, the active plugins and the scheduled events stay those of the generation that
becomes live. The three reasons why they were copied are kept as follows.

- **This plugin stays active.** Its job has steps after the RENAME, and its heartbeat expires
  the retained generations and offers the undo. If the generation's list of active plugins
  lacks this plugin's path, as that of a backup made before the plugin was installed does,
  the path is appended to it. That happens on the private target before the exchange takes
  its write barrier over the live tables, under a write lock on that one private table and
  after its identity check, and again on every attempt; a list that has the path is not
  rewritten. A list that the path would take beyond the bound below is not written either:
  it could not be read back, so the review refuses it with `database_plugins_too_large`, and
  so does the exchange before it writes (found in the automated review of pull request 59).
  Under the barrier the exchange checks that the list holds the path
  (`database_plugins_invalid` otherwise). The path is the one that `activate_plugin()`
  stores, `plugin_basename()` of the main file, and only for a copy that WordPress loads from
  the plugins directory; a copy loaded otherwise, for example as a must-use plugin, adds
  nothing. Network activation does not occur: the exchange refuses multisite installations
  (blocker `wordpress_environment`), so `active_sitewide_plugins` never takes part.
- **The heartbeat stays scheduled.** After the exchange WordPress flushes its object cache and
  reads the generation's cron array from the database; `Cron::ensure_heartbeat()` schedules
  the heartbeat if the array lacks it (`Container::after_exchange()`), and it runs again on
  every `init`. A backup's array without the heartbeat gets it; the integration suite checks
  this on a real WordPress with the database changed under its cache.
- **The approving administrator stays in control.** Their own roles and capabilities
  (`{prefix}capabilities`) are kept. Under the roles of the generation that becomes live they
  must still give the configured backup capability, `manage_options`, `edit_users`,
  `promote_users` and `update_core`, evaluated as `WP_User::get_role_caps()` evaluates them:
  every role that the account's list names, in its order, then the list itself. Filters such
  as `user_has_cap` and `map_meta_cap` do not take part, so a capability that only a filter
  grants counts as missing. The review refuses otherwise (`database_admin_capabilities`), and
  the exchange checks it again under the write barrier, where it already rechecks the
  administrator's identity. Nothing grants a capability or changes a role to make it pass.
  The review stores the capabilities it checked in the job, and the exchange checks those;
  if the site requires other capabilities by the time of the exchange, because a filter of the
  backup capability changed, the job stops with `database_exchange_changed` before the private
  target or the live tables are written, and the review has to be repeated. An undo does the
  same.
  A record of the account's own capabilities that is missing, stored more than once, longer
  than 64 KiB or not in the form WordPress writes is refused as such
  (`database_admin_capabilities_unreadable`), not as missing capabilities; WordPress itself
  uses the first of several records. Apply and undo reviews read the record the same way and
  in the same order, so they answer the same for the same account.

The role map, the list of active plugins and the account's own capabilities come from a
backup or from tables that other code can write. `Database\Restore\SerializedValue` reads
them without `unserialize()`: only arrays with integer or string keys, strings, integers,
booleans and null as `serialize()` writes them, nested no deeper than the value needs, no
data after the value. A key written as a string of decimal digits becomes an integer key, as
it does with `unserialize()`. Objects, references, floats and anything else are refused, as
are names that are empty, longer than 1,024 bytes, not UTF-8 or contain control characters.
A role needs exactly a display name and a map of capabilities; a list of active plugins has
integer keys and distinct paths. Such values are refused with `database_roles_invalid` and
`database_plugins_invalid`.

The reads are bounded: a role map at 1 MiB, a list of active plugins at 256 KiB, an account's
capabilities at 64 KiB. A longer value is not transferred from the database; its length is,
and it is refused with a code that names the bound: `database_roles_too_large`,
`database_plugins_too_large`, and for the account's record the code above. The role map's
bound was 512 KiB at first. The checks under the write barrier grow with it: on MySQL 8.4.11
a whole exchange took 70 to 73 ms with WordPress's own roles (3 KiB), 92 to 106 ms with a
512 KiB role map and 118 to 123 ms with a 1 MiB one (52,824 capabilities in one role, three
runs each); with shorter names, about 80,000 capabilities in 1 MiB, one run took 155 ms. That
stays far below the three seconds that each statement under the barrier may wait for a lock,
so the bound is 1 MiB, enough for role maps that `add_role()` and `add_cap()` wrote for sites
with dozens of custom roles. The parser's element bound, 262,144, lies above anything that a
value within these bounds can hold, so it never stands in for them. The rehearsal report
records the snapshot's role map and list of active plugins as stored (base64,
`wordpress_state`), or the length of one beyond its bound, or `null` where the snapshot has
none; its own bound is 3 MiB. A rehearsal from before has no such record and its review is
refused with `database_review_required`; a `null` is refused with the code of the value,
`database_roles_invalid` or `database_plugins_invalid`, because a new rehearsal would find the
same. A review of a site that lacks its live options, users or user meta table reads nothing
from them: it answers the blocker `wordpress_tables` and compares nothing.

The running site's role map and list of active plugins are read for the comparison only: the
exchange discards both, so their form protects nothing. If one of them cannot be read, the
review does not refuse. It says so (`readable: false`), compares against nothing and lists
every role, or every plugin, of the generation that becomes live, and the digest covers that.
At first such a value refused the review with `database_roles_invalid` or
`database_plugins_invalid`, so that whoever could write the option in a form WordPress reads
but the reader refuses could switch off the restore of a clean backup (finding 1 of the
review of pull request 59). The values of the generation that becomes live and the account's
own record still have to be readable. For an undo the generation that is live now plays the
part of the running site: its values are only compared, and those of the earlier generation
have to be readable. A restore whose running site's role map or list cannot be read therefore
cannot be undone through the plugin: the undo would bring that value back and cannot check
it. The review of the restore says so; the earlier tables stay retained for the window
(decision 6).

The review answers what the exchange keeps (`kept`) and takes from the other generation
(`restored`), whether it adds this plugin's path (`plugin`), the plugins active now and not
afterwards and the other way round, each with whether WordPress would find its file on the
site (`plugins`), the roles that differ (`roles`) and the capabilities the administrator would
lack (`missing_capabilities`). A role differs if only one generation has it, or if it grants
or denies other capabilities: for each role the review lists the capabilities granted only
afterwards and only now, and the denials stored only afterwards and only now. A stored denial
matters for an account with several roles, where a later role's `false` takes away what an
earlier one grants. The page shows these four lists of a role under their own labels, each
only when it has entries, and says in one sentence what a denial does. Each list shows at most
50 entries and counts the rest. Every name is
untrusted text: the page shows it as text. The digest (now version 2) covers all of it and the
capabilities checked, so a review from before or with other facts cannot be confirmed
(`database_exchange_changed`). The authority that the exchange compares under its write barrier
(now versioned) covers the live list of active plugins as well as the live role map, each by
its fingerprint or its absence: a plugin activated between the review and the exchange stops
the job with `database_exchange_changed`, and so does a job confirmed before this change, which
has no checked capabilities stored. Whether a plugin's file exists is read at the review only.

An undo uses the same protocol in the other direction. The earlier generation comes back
with its own roles, active plugins and scheduled events, as they were when the apply took it
out of service; this plugin's path is appended to its list if it lacks it, for example after
the plugin moved to another directory; the administrator's own capabilities, kept from the
running site, must still give the five capabilities under its roles. The undo's review shows
the same facts with the earlier generation in place of the backup. Its refusals advise what
an undo allows: a role on the running site that the earlier generation also has, or a
database administrator's recovery of the retained tables before the window ends; not the
staged SQL files, which hold the backup that is live already.

Three consequences are accepted and shown in the review rather than prevented:

- A plugin that is active in the backup but whose file is missing on the site is not loaded:
  `wp_get_active_and_valid_plugins()` skips it, and the Plugins screen removes it from the
  list with a notice. Its scheduled events stay in the restored array and run without a
  callback. The review shows it with "file: no"; installing the plugin before the restore
  avoids it.
- A plugin that is active now and not in the backup stops without its deactivation routine.
  Its scheduled events leave with the running site's cron array; what it keeps outside the
  restored tables stays. Likewise, a plugin that the backup activates runs without its
  activation routine, with the options and tables it had when the backup was made.
- A plugin that the backup activates can change what an account may do afterwards, which the
  review cannot compute from the restored data: it can filter capabilities, filter
  `backups_for_restic_capability`, which names the capability that this plugin's pages and
  routes require, or filter `file_mod_allowed`, which takes `update_core` away. The check of
  the administrator uses the capability that the running site requires, and the roles and
  record as stored. The review's note on plugins that start says this, and that deactivating
  such a plugin on the Plugins screen undoes its effect. WP-CLI offers no database undo.

What remains: a WP-Cron request that runs the exchange goes on with the events that were due
when it started and come after this plugin's tick in its list. WordPress reschedules each of
them in the cron array that is now live before it runs it, so such an event of the running
site can reach the restored array. The request still holds the code and the callbacks of the
plugins that were active when it started, so a due event of a plugin that the exchange has
stopped runs in it once more, against the restored database; later requests no longer load
that plugin. In a request that the maintenance gate admitted, only this plugin's events are
due. A backup whose list names another copy of this plugin in another
directory starts that copy next to this one; the review lists it as a plugin that starts.

## Evidence

The database suite exercises actual MySQL and MariaDB. MySQL tests cover a concurrent
writer queued on a live name, worker processes killed immediately before and after RENAME, changed native
identities, changed administrator authority, original table comments, protected
WordPress state, post-apply writes retained after undo and expiry replay. Since the
amendment of decision 5 they also cover the finding's case end to end (a capability added to
the subscriber role and a plugin activated after the backup are gone after the exchange and
back after its undo), the backup's cron array at the refresh, this plugin's path appended
once on the private target and never written after the exchange or into a replaced table,
an administrator refused at the review, at the exchange and at an undo review, role maps and
plugin lists that WordPress does not write, a fact changed after the review, and a job and a
rehearsal from before the amendment. Unit tests check the reader against `unserialize()`
with mutated input, the role evaluation against WordPress's order rules, and the review's
bounds and digest; a real WordPress shows the review of a rehearsal and the heartbeat after a
cron array without it. After the review of pull request 59 they also cover: a running site's
role map or list of active plugins that the reader refuses or that is absent, which no longer
blocks the restore, in both directions, with the undo of such a restore refused; a record of
the administrator's capabilities stored twice or not at all, named alike by apply and undo
reviews; stored denials that differ; role maps and lists beyond their bounds at the review
and under the barrier; the undo's own texts; and the version prefix of the authority. The
reviewer compared the evaluation with WordPress 7.1.5's `WP_Roles` and `WP_User` on 20,000
random role maps and the reader with `unserialize()` on 60,000 values without a difference. The job tests
exercise the normal filesystem store, timeout, confirmation digest, staging pin, history
pruning and recovery windows. A local real WordPress 7.1.4, PHP 8.4 and MySQL 8.4.11
restore also verified authentication state, addresses, active plugins and the heartbeat.
After the review of 0.3.0-rc.1 the MySQL tests also cover: a second session that keeps a
unit of work open across the swap, the same with a reconnect during maintenance, and one
that outlasts the wait; a binding with another
server UUID during an apply, with a backup, a review, the discard and uninstall; since
2026-11-26 also the review of a discard on MySQL for a binding of another server, one of the
connected database, none, and one that changed after its review, and an unfinished import of
another server on MySQL and MariaDB, each refusal of its routes and of the command against a
real WordPress, and its flow on the admin page in a browser; a lost reply
to the undo's RENAME followed by cleanup in the same request, a later tick and the heartbeat;
`OPTIMIZE TABLE` on a live table, on the witness and on a retained table inside the window;
a stuck newer generation in front of an expired older one; statement-based logging and
disabled InnoDB table locks, for the exchange and for expiry; and a batch beyond
`max_allowed_packet`. Unit tests cover the
drain's grace period, quiet interval and bounds on an injected clock, the session listing
and its completeness check, the setting blockers, the plan's
validation and rebinding, and the job-level handling of foreign bindings and lost sessions.
A separate MySQL 8.4.11 account restricted to the privileges listed above rehearsed,
applied, undid and expired its own private tables; without PROCESS its session list could
not be shown complete. By hand, a MySQL 8.4.11 server with
`performance_schema_max_thread_instances` at 8 and at 44 left sessions out of the list as
described above. Removing PROCESS or withholding
SHOW VIEW on a schema containing a view produced specific preflight blockers.

The server behavior is described in the MySQL manual. [RENAME TABLE](https://dev.mysql.com/doc/refman/8.4/en/rename-table.html), [LOCK TABLES](https://dev.mysql.com/doc/refman/8.4/en/lock-tables.html), [atomic DDL](https://dev.mysql.com/doc/refman/8.4/en/atomic-ddl.html).
