# 0044 · The oldest supported database servers are MySQL 8.0 and MariaDB 10.6

Accepted 2026-12-08, on the owner's decision of 2026-11-30 that the supported database servers
are settled by best practice before the submission to WordPress.org.

## Context

Until now the plugin named no oldest MySQL or MariaDB release, and CI ran the database suite on
MySQL 8.4 and MariaDB 11.4 only. A change that every tested server allowed was refused by
MariaDB 10.6.8 at its default settings, a release common on shared hosting, and on MySQL 5.7.37
the restore imports nothing: the restore's session sets its `sql_mode`, 5.7 answers with
warning 3090 (`NO_AUTO_CREATE_USER` is deprecated), and the restore refuses every warning.

WordPress recommends MySQL 8.4 or MariaDB 10.11 and still works with MySQL 5.5.5 or newer
(`https://wordpress.org/about/requirements/`, read 2026-12-07 at 23:38 UTC). By WordPress.org's
statistics read at the same time (`https://api.wordpress.org/stats/mysql/1.0/`, shares of sites
in per cent):

| Family | Below MySQL 8.0 and MariaDB 10.6 | At or above |
| --- | --- | --- |
| MySQL | 15.943: 5.7 11.141, 5.6 1.158, 5.5 3.486, older 0.158 | 22.401: 8.0 12.031, 8.4 10.320, others 0.050 |
| MariaDB | 5.265: 10.5 2.873, 10.4 0.358, 10.3 1.397, older 0.637 | 56.339: 10.6 7.563, 10.11 20.057, 11.4 10.638, 11.8 17.286, others 0.795 |
| Together | **21.208**, about one site in five | **78.740** |

0.051 are versions without a family name. On 2026-11-30 the same sources gave 21.56 below and
78.39 at or above, with MySQL 5.7 at 11.567.

The suite was measured on 2026-11-30 on the oldest releases of both families and below them
(the table in "Evidence"): on MySQL 8.0.46, MariaDB 10.6.28 and 10.11.20 no test fails; the
MariaDB 10.x images start without TLS, so one test of the dump's own connection skips there.
On MySQL 5.7.37, 148 tests stop at warning 3090, and with a server mode that avoids it, 85 more
stop at the exchange's deliberate refusal of a server without atomic DDL. The dump itself is
right on MySQL 5.7.37 and MariaDB 10.5.29.

## Decision

1. **Supported means tested.** CI runs the database suite on MySQL 8.0 (the last release,
   8.0.46) and 8.4, and on MariaDB 10.6 (the latest 10.6), 10.11, the release most sites run,
   and 11.4, each image pinned by the digest of its index. The MariaDB 10.x jobs give their
   server a self-signed certificate, so that the test that the dump opens no connection in
   the clear beside an encrypted one runs there too; MariaDB's skip list stays as it is.
2. **The floor is MySQL 8.0 and MariaDB 10.6** for a database rehearsal and a table exchange.
   The reason is in the engine, not in a calendar: they are the first releases with atomic,
   crash-safe changes of table definitions, on which the confirmed table exchange rests on
   MySQL (ADR 0043) and which keep a rehearsal's private tables consistent after a crash of
   the server on both. The exchange keeps its own thresholds inside the floor, which its
   review checks as before: renames under WRITE locks from MySQL 8.0.13 and the list of
   sessions in `performance_schema.processlist` from 8.0.22. The texts say it as "MySQL 8.0;
   the table exchange needs MySQL 8.0.22 or later". On MariaDB the exchange is refused by
   design (ADR 0043); the rehearsal runs from 10.6 on.
3. **One place reads the floor**: `Database\Restore\ServerFloor`, from `VERSION()` as
   `SwapCatalog` and `Catalog` read it. MariaDB where the text names it, with the `5.5.5-`
   prefix of older connectors skipped; any other server is judged by the MySQL release that
   it reports, so a fork that reports itself as one of the two is judged by what it reports.
   A version that cannot be read is not known and refuses nothing.
4. **Below the floor the rehearsal and the exchange are refused before anything is written**,
   with the code `database_server_unsupported` and a text that names the version that the
   server reports, the oldest supported releases, and what the operator can do: the manual
   SQL import of the recovery guide, or a newer server. A rehearsal is refused after its
   job has read the snapshot's database manifest and before it stages a file, and again when
   it binds, for a job that resumed; the review of a table exchange, which the confirmation
   and the exchange's preflight go through, after it has found the rehearsal and its report
   and before it asks the server anything else. No private table is made.
5. **The dump stays on every server.** A backup is what the plugin is for, and its dump is
   plain SQL that the command-line client imports. Below the floor each backup's result says
   that the database is kept as plain SQL for the import by hand, and that a rehearsal and an
   exchange need a supported server; the Environment tab, Site Health and
   `wp backups-for-restic status` say the same before a restore is asked for. CI tests the
   dump on MySQL 5.7 too: a job "Database dump only, no restore (MySQL 5.7)" runs the dump's
   tests (`DatabaseDumpTest`, `DedicatedConnectionTest`) on the last 5.7 image with the
   server's `max_allowed_packet` at 64 MiB. So backups of the database are tested from MySQL
   5.7 and MariaDB 10.6 on; below that the dump runs, and the texts say that it is not tested.
6. The four new jobs are required checks (`.github/required-checks.txt`). The database
   mutation gate stays on MySQL 8.4.

## Consequences

- About one site in five can back up its database with the plugin but restores it by hand,
  with the client of the server and the recovery guide; nothing there fails halfway.
- An operator learns it from the Environment tab, Site Health or the CLI's status before the
  first restore, and from each backup's result.
- docs/06 says what the import by hand needs on such a server: the server's own
  `max_allowed_packet`, 4 MiB by default on MySQL 5.7, beside the client's.
- The floor moves only with a new decision. MySQL 8.0's end of life (2026-04-30) does not move
  it by itself: its reason is the engine.
- Not in this decision: making the restore work on MySQL 5.7 (warning 3090 of the session's
  `sql_mode`, then the exchange's refusal of a server without atomic DDL), and the three tests
  of the exchange's review that expect a MariaDB 10.6 review on 10.5.

## Alternatives considered

- **Supporting MySQL 5.7 by accepting warning 3090** for the session's mode: the rehearsal
  would run, but the exchange's promises need atomic DDL, which 5.7 lacks, and a crash of the
  server could leave a rehearsal's private tables half made.
- **Refusing the dump below the floor**: it would take away the backups of one site in five
  although the measured dump is right there; the import by hand needs only the server's
  packet setting.
- **A floor by end of life**, MySQL 8.4 and MariaDB 10.11 as WordPress recommends: it would
  refuse the rehearsal on MySQL 8.0 and MariaDB 10.6 (19.6 % of sites) though their engines
  carry it.
- **A skip list for the encrypted case on MariaDB 10.x** instead of a certificate: shorter,
  but a security test would not run on the floor.

## Evidence

Measured on 2026-11-30 on the tree of `main` at the time (`ed09a55`), PHP 8.3.37, PHPUnit
12.5.43, the whole database suite (212 tests) per server and the skip check against
`tests/Skips`:

| Server, as `VERSION()` reports it | Tests | Failures | Errors | Skipped | Skip check |
| --- | ---: | ---: | ---: | ---: | --- |
| MySQL `8.0.46` (image `mysql:8.0.46`) | 212 | 0 | 0 | 0 | passes |
| MariaDB `10.6.28-MariaDB-ubu2204` (image) | 212 | 0 | 0 | 103 | 1 skip not listed (no TLS) |
| MariaDB `10.6.8-MariaDB` (default settings) | 212 | 0 | 0 | 105 | 3 skips not listed (no TLS; 2 × error 1238, a skip by design) |
| MariaDB `10.11.20-MariaDB-ubu2204` (image) | 212 | 0 | 0 | 103 | 1 skip not listed (no TLS) |
| MySQL `5.7.37`, below the floor | 212 | 9 | 150 | 0 | passes, PHPUnit fails |
| MariaDB `10.5.29-MariaDB-ubu2004`, below the floor | 212 | 3 | 0 | 103 | 1 skip not listed (no TLS) |

With a self-signed certificate `DedicatedConnectionTest` passes whole on 10.6.28 and 10.11.20.
On MySQL 5.7.37 with a 64 MiB `max_allowed_packet` the dump's classes pass (40 of 40 and 11 of
11), as they do on MariaDB 10.5.29 (40 of 40 and 10 of 11, the TLS skip). The refusals run in
`tests/Database/ServerFloorRefusalTest.php` against the real server: in CI the site's connection
reports MySQL 5.7.44 in place of the supported server's version
(`tests/Support/ReportsOlderVersion.php`); on a server below the floor the rehearsal's case runs
against the server's own version.
