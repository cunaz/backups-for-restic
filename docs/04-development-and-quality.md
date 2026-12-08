# 04 · Development, tooling and quality

How the repository is organised, which tools guard it, how tests are layered, and how a
release reaches WordPress.org. A contributor should clone, run `composer install`,
`composer check` and get a green result in minutes. The conformance suite needs the restic
CLI and rest-server, which `bin/install-test-tools.sh` downloads and verifies; no Docker.
The linter of the admin script needs Node.js and `npm ci`.

## 1. Repository layout

```
backups-for-restic/
├── backups-for-restic.php   plugin header, constants, autoloader include, Plugin::boot()
├── uninstall.php
├── readme.txt                       WordPress.org readme: the listing's source of truth (description, installation, FAQ, external services, changelog)
├── README.md, CHANGELOG.md, LICENSE, SECURITY.md, CONTRIBUTING.md
├── composer.json / composer.lock    dev tooling only; PSR-4 for tests
├── package.json / package-lock.json ESLint and its WordPress rulesets, dev tooling only; nothing from npm ships
├── phpcs.xml.dist, phpstan.neon.dist, phpunit.xml.dist, phpunit-integration.xml.dist, infection.json5.dist, eslint.config.mjs, .editorconfig, .gitattributes, .distignore, .coderabbit.yaml
├── .wordpress-org/                  listing assets synced to SVN `assets/`: banners, icon, screenshots
├── src/                             production code (see 02-architecture §3); src/WordPress/ is the only WordPress-facing part
│   └── autoload.php                 ~20-line PSR-4 autoloader for the BackupsForRestic\ namespace
├── assets/js/, assets/css/          admin.js (classic script on wp-api-fetch, no bundler) and a scoped stylesheet
├── languages/                       not in Git: `composer pot` writes backups-for-restic.pot here (§5.8); language packs come from translate.wordpress.org
├── build/                           not in Git: bin/build-package.sh writes the package here (§5.8)
├── tests/
│   ├── Unit/                        PHPUnit, no WordPress, no database, no network
│   ├── Conformance/                 PHPUnit + restic CLI + rest-server: format parity, server behaviour, whole jobs without WordPress
│   ├── Fuzz/                        built-in fuzzer and its targets, one per parser (ADR 0028)
│   ├── Mutation/                    PHPUnit configuration of the mutation run
│   ├── Support/                     test doubles, the restic and rest-server harness, fixture generators
│   ├── PHPStan/                     PHPStan extensions for the analysis of src/
│   ├── Database/                    the dump against a real MySQL or MariaDB, imported with the mariadb client
│   ├── Integration/                 a real WordPress from bin/test-site.sh: who may call the routes, wizard over REST, backups through wp-cron.php, a killed tick, cancelling, deactivation, schedules, an append-only server, WP-CLI, the multisite refusal, uninstall
│   ├── E2E/                         browser tests with Playwright against the test site: wizard, first backup, dashboard, settings, recovery kit, cancel
│   └── Fixtures/                    restic vectors per version, Go and libsodium vectors, fuzz regressions
├── bin/                             install-test-tools.sh, test-site.sh with its router, diagnostics and the filters that switch TLS verification off for a test, record-vectors.sh, record-forget-vectors.sh, bench.php, fuzz.php, build-package.sh
├── docs/                            design documents, ADRs, guides/, benchmarks/
└── .github/                         workflows ci.yml, conformance.yml, integration.yml, fuzz.yml; dependabot.yml; pull_request_template.md; ISSUE_TEMPLATE/bug_report.md; codeql.yml; live-servers.yml; deploy-wordpress-org.yml
```

The [release-candidate report](benchmarks/2026-11-20-release-candidate.md) records the local test results. The [roadmap](05-roadmap.md) tracks the hosted provider and directory approval gates.

## 2. Toolchain (development only)

| Tool | Purpose |
| --- | --- |
| PHP 8.3, 8.4, 8.5 and 8.6 (CI matrix, performance baseline on PHP 8.3 without JIT) | runtime floor 8.3 ([ADR 0003](adr/0003-version-floors.md)) |
| Composer 2 | Installs the development dependencies and checks for native Sodium, which the unit suite uses outside WordPress. The release package omits `vendor/`. |
| `wp-coding-standards/wpcs` 3, PHP_CodeSniffer | WordPress Coding Standards |
| `phpstan/phpstan` 2 + `szepeviktor/phpstan-wordpress` + strict rules | static analysis at level `max`, with three rules of the project: the WordPress-free core, the dependencies of the engine and the `reveal()` allow-list (§4) |
| `phpunit/phpunit` 12, from 12.5.25 | unit, database, conformance and integration tests; the floor is the release from which a suite's own bootstrap is loaded in the process of a single test (§5.1) |
| Node.js 22 with npm | runs ESLint; `node --check assets/js/admin.js` stays as a syntax check that needs no packages |
| ESLint 10 with `@wordpress/eslint-plugin` 28 (two packages with exact versions in `package.json`; `package-lock.json` pins the about 400 packages they bring) | lints `assets/js` with the rulesets `esnext`, `custom` and `i18n` (§3); development only, nothing from npm ships |
| Infection 0.35 (PHAR, pinned and checksum-verified by `bin/install-test-tools.sh`) with pcov | mutation testing in six gates (§5.6): `Crypto`, `Format`, `Engine\Forget` and the database import filter as the merge gate ([ADR 0024](adr/0024-governance-and-quality-assurance.md)), the file restore code, ZIP downloads and, with a database, the import and exchange |
| Built-in fuzzer (`bin/fuzz.php`, `tests/Fuzz/`) | structure-aware fuzzing of every parser that reads server data ([ADR 0028](adr/0028-built-in-fuzzer.md)) |
| **restic CLI** 0.20.0, 0.19.1, 0.18.1 and 0.14.0 (upstream releases, checksum-verified by `bin/install-test-tools.sh`) | conformance oracle ([ADR 0023](adr/0023-restic-cli-as-conformance-oracle.md)); never shipped |
| **rest-server** 0.14.0 (upstream release, checksum-verified), with TLS, normal, `--append-only` and `--max-size` | local repository server for conformance and integration tests |
| WordPress 7.1.5, 7.0.9 and 6.7.12 (checksum-pinned in `bin/test-site.sh`, selectable with `BFR_WP_VERSION`) | the real WordPress of the integration suite, served by PHP's built-in server. The project uses no WordPress test library, no function mocking and no `@wordpress/env`: the adapters are tested against a running WordPress or not at all ([ADR 0029](adr/0029-wordpress-free-core.md)) |
| Plugin Check 2.2.0 (pinned and checked file by file by `.github/actions/check-package`) | the WordPress.org review team's scanner, in CI on the built package, through WP-CLI in a test site (§5.8) |
| WP-CLI 2.12.0 (PHAR, pinned and checksum-verified by `bin/install-test-tools.sh wp-cli`) | `wp i18n make-pot` for the translation template (§5.8); it needs no WordPress for that |
| `@playwright/test` 1.63.0 (pinned in `package.json`) | the browser tests of §5.5; its browser is installed in CI by the same version |
| CodeQL | JavaScript analysis of the shipped admin interface on changes and weekly |
| Git, GnuPG and Subversion | Verify the release signature, deploy the package and compare the exported SVN tree with the artifact |

Composer scripts: `lint`, `fix`, `analyse`, `test:unit`, `test:database`,
`test:conformance`, `test:integration`, `test` (unit, database and conformance), `check`
(lint + analyse + unit), `mutation`, `fuzz`, `bench`, `pot` (builds the package and the
translation template). The one npm script is `lint:js`; `npm ci` installs what it needs.
`composer check` does not run it, so that the PHP checks need no Node.js. pcov slows
every PHP process it is loaded into, roughly threefold for the unit suite, so enable it only
for coverage and mutation runs.

## 3. Coding standards

- **WordPress Coding Standards** (`WordPress-Extra` and `WordPress-Docs`) for `src/`,
  `tests/` and `bin/`, with documented deviations in `phpcs.xml.dist`: PSR-4 file and class
  naming, short arrays, no Yoda conditions, `declare(strict_types=1)`, and native filesystem
  functions: the WordPress-free namespaces are exempt from the `AlternativeFunctions` sniff,
  and the few call sites in `src/WordPress` carry a comment.
- **Tab indentation** as WordPress prescribes (`.editorconfig` sets it, PHPCS checks it).
  No line length is enforced: neither `phpcs.xml.dist` nor `.editorconfig` has a limit, and
  564 of the 20 461 lines in `src/` are longer than 100 characters. Whether to enforce one
  is not decided. Markdown is wrapped by hand at about 100 characters.
- **Naming** as WordPress prescribes: `snake_case` for functions, methods, variables and
  properties, `PascalCase` for classes and enums, `UPPER_CASE` for constants. Parameter names
  avoid reserved words (`$parent_id`, not `$parent`).
- **Banned functions** in production code: `exec`, `shell_exec`, `system`, `passthru`,
  `popen`, `proc_open`, `unserialize`, `extract` and `create_function` through
  `Generic.PHP.ForbiddenFunctions` in `phpcs.xml.dist`, `eval` through `Squiz.PHP.Eval`, and
  backticks through `Generic.PHP.BacktickOperator`. Tests and `bin/` are exempt from the
  function list, because they start restic and rest-server.
  Base64 for restic's key files goes through `Support\Bytes`, which decodes strictly.
- **Sorting in tests and scripts** names its flag. With the default flag, `sort()` compares
  two numeric strings as numbers and every other pair as strings: a short ID such as
  `053e4943` is a number to PHP, and the order then depends on the order of the input. Every
  call of `sort()`, `rsort()`, `asort()`, `arsort()`, `ksort()`, `krsort()` and
  `array_multisort()` in `tests/` and `bin/` therefore says `SORT_STRING` for IDs, names and
  paths and `SORT_NUMERIC` for numbers. `tests/Unit/Tooling/SortFlagsTest.php` checks it, also
  in PHP code that a test hands to a site as a string. It reads tokens, not values, so it
  cannot tell whether the flag fits, and it leaves `usort()` callbacks and
  `assertEqualsCanonicalizing()` alone, whose `<=>` is right for numbers. Not checked are
  `tests/Fixtures`, whose stand-ins copy WordPress, and `src/`, where eight calls sort without
  a flag: on integers, fixed names, absolute paths or IDs of 64 hexadecimal digits.
- **Prefixes**: everything global uses `backups_for_restic_` / `backups-for-restic`; classes live in
  `BackupsForRestic\`; `PrefixAllGlobals` configured accordingly.
- **Cryptography and format code**: `Crypto` and `Format` are `final`, dependency-free,
  documented with the byte layouts they implement and, where one exists, the name of the
  restic type they mirror. Changes follow the solo-maintainer regime of
  [ADR 0024](adr/0024-governance-and-quality-assurance.md): self-review checklist (§9.1),
  24-hour cooling-off before merge, unless an entry of ADR 0024's "As built" list waives
  it for a stated time, green conformance run and mutation gate.
- `final` by default, immutable value objects, enums for closed sets, one exception base
  class, no static mutable state, docblocks explain *why*.
- JavaScript: one classic script in ES2020, `assets/js/admin.js`; no modules, no frameworks,
  no build step ([ADR 0012](adr/0012-admin-ui-without-build-step.md)). ESLint checks it with
  the rulesets `esnext`, `custom` and `i18n` of `@wordpress/eslint-plugin`
  (`eslint.config.mjs`, `npm run lint:js`), and a warning fails like an error. What the
  configuration decides beyond the rulesets, each with its reason in the file:
  - Every translation call names the text domain as the literal `backups-for-restic`. The
    `i18n` ruleset also asks for translator comments, for literal strings instead of
    variables and for placeholders that match.
  - Syntax newer than ES2020 is a parse error, the file is read as a classic script, and
    only `wp`, `window`, `document`, `Blob`, `Node` and `URL` are known globals.
  - The preset `recommended` is not used: it runs Prettier whenever that package is
    installed, which npm always does for two packages the plugin depends on, and Prettier
    would rewrite about two thirds of the script. The rulesets `react` and `jsx-a11y` and
    the import rules have no subject in a script without JSX and modules.
  - One rule differs from the ruleset: the script writes `function () {` with a space, as
    the PHP code writes its closures, not `function() {`.

## 4. Static analysis configuration

PHPStan level `max`, strict rules, WordPress stubs, no baseline (`phpstan.neon.dist`). The
project adds three rules in `tests/PHPStan/`:

- `WordPressFreeCoreRule`: no namespace except `WordPress` may call a WordPress function or
  use a WordPress class with `new`, a static call, a class constant or `instanceof`
  ([ADR 0029](adr/0029-wordpress-free-core.md)).
- `EngineDependencyRule`: the stack `Exception`, `Support`, `Crypto`, `Format`, `Backend`,
  `Engine` depends in one direction only. A layer may use itself and the layers before it
  in this list, and nothing else of the plugin: not `Jobs`, not the adapters in `WordPress`,
  not `Settings`. Two classes outside the stack are on the rule's list: `Secrets\Secret`,
  used in `Support` (`Redactor`), in `Backend` (`RestBackend`) and in `Engine`
  (`KeyUnlock`), and `Storage\Files`, used in `Engine`. The list allows a helper for the
  whole layer, so another class of `Support` may take a `Secret` without a change of the
  list; where a secret is revealed stays the business of `SecretRevealRule`. The two
  classes are held to the rule themselves: `Secret` may use nothing of the plugin, `Files`
  only `Exception`. The rule reads the `use` statements of a file and every name in its
  code; a name that stands only in a comment and needs no import is not seen. A new
  dependency needs a reviewed change of the list ([architecture](02-architecture.md) §3).
- `SecretRevealRule`: `Secret::reveal()` only in the classes on its list.

A fourth extension, `UnpackReturnTypeExtension`, only gives `unpack()` a precise return type
for integer formats. None of the rules has a unit test.

One rule of the first design does not exist: a rule between `Admin`, `Rest` and `Cli` has
no subject any more, because all adapters live in the one namespace `WordPress`.

## 5. Tests as specification

### 5.1 Unit tests (fast, pure, no WordPress)

| Area | What is asserted |
| --- | --- |
| `Crypto\Cipher` | seal/open round trip; a file that restic encrypted opens; every modified byte, a short input and a zero nonce are rejected; nonces are fresh for every object |
| `Crypto\Poly1305` | RFC 8439 vectors and 400 libsodium vectors |
| `Crypto\Scrypt` | RFC 7914 vectors; the key of the restic 0.19.1 fixture opens; parameters beyond the limits are refused; checkpoint/resume yields the same key as a single pass; a lost table file stops the derivation; the file-backed table is deleted afterwards |
| `Format\KeyFile`, `Config`, `Snapshot`, `Lock` | the restic 0.19.1 fixtures round-trip byte for byte; unknown versions, other KDFs, short salts and mistyped fields are rejected; a lock is stale after 30 minutes |
| `Format\Chunker` | the 17 boundaries of a 24 MiB stream equal a vector from restic's chunker library (`tests/Fixtures/vectors/generate-go-vectors.go.txt`); boundaries do not depend on read sizes; irreducibility and polynomial generation match recorded vectors. Parity with `restic backup` itself is tested in the conformance suite, indirectly (§5.2) |
| `Format\Pack` | writer/reader round trip; the headers of the fixture's packs match its index and every blob verifies; all four entry types; limits on blob and header length; corrupted packs rejected |
| `Format\Index` | JSON ⇄ entries byte for byte; merge and lookup; the binary form of the cache round-trips and a damaged cache is refused. The split of index files at 50 000 blobs has no test |
| `Format\Tree` | ordering and uniqueness enforced when a tree is written; Go quoting of names (control characters, quotes, backslashes, invalid UTF-8); mode bit mapping for files, dirs, symlinks, setuid/setgid/sticky; every tree of the restic fixture re-encodes byte for byte |
| `Engine\Forget` | parity with 11 recorded `restic forget --dry-run --json` results over 150 snapshots in four time zones. The recorded policies use `--keep-last`, `--keep-hourly`, `--keep-daily`, `--keep-weekly`, `--keep-monthly`, `--keep-yearly`, `--keep-within`, `--keep-within-daily`, `--keep-within-weekly` and `--keep-tag`. `--keep-within-hourly` has a hand-written case; `--keep-within-monthly` and `--keep-within-yearly` have none |
| `Engine\Prune`, `Engine\Check` | against `InMemoryBackend`: unreferenced packs deleted, index rewritten, partially used packs kept; corrupted pack detected |
| `Engine\Backup` and `Restore` | an interrupted backup produces the same snapshot tree as an uninterrupted one; unchanged files are reused, changed ones read again, identical files share blobs; restore refuses names that leave the target |
| `Engine\Locking`, `KeyUnlock`, `IndexCache` | leftovers of a dead refresh, conflicts between runs and hosts; unlock resumed across ticks and key files; the cache fetches only new index files and respects its limit |
| `Backend\RestBackend` | request methods, paths, headers and ranges, status mapping, credential handling, retry of reads and streamed listings, identical upload bytes across five attempts and delays of 0.5, 1, 2 and 4 seconds. Ambiguous uploads, configuration writes and quota errors are checked for a single attempt |
| `Jobs\Runner`, `JobType`, `JobError`, `TickReport`, `RetentionGuard` | steps in order across ticks; cleanup after success, failure and cancellation; back-off of retryable errors; lease and runner lock; one active job; redacted job files; the error codes; which ticks chain; the switching rules of the retention modes |
| `Storage\Zip\ZipWriter`, `ZipRecords`, `Crc32`, `Storage\DownloadTokens` | archives read back by `unzip -t`, `unzip -l` and an unpacking where `unzip` is installed, by `ZipArchive` where the extension is loaded, and always by a reader of the central directory in the test; the same bytes whether written in one call, in calls that stop at once, by a new object per call or after a kill between two checkpoints; zip64 with lowered limits; links, second hard links and unsafe names refused. Tokens: redeemed once, wrong token or subject, expiry, a full and a damaged store, no token in the file, every access under the lock |
| `Secrets`, `Settings`, `Storage`, `Support`, `Doctor`, `Scheduling\SchedulePolicy`, `Notifications\Notifier`, `Connection\ServerProfile` | their own test classes under `tests/Unit/` |
| Fuzz targets | 2000 deterministic inputs per parser and the saved regression inputs (§5.6) |

`Support\Redactor` has dedicated tests for raw, URL-encoded and Base64-encoded
credentials, including Basic authentication. The conformance and database suites cover
backup roots, exclusions and the database dump. The database suite also imports into
shadow tables. The file-plan tests exercise path policy and preconditions, and the
WordPress integration suite verifies live application and undo (§5.2–5.3).

Names that a file system takes for one entry (ADR 0041, ADR 0036) are tested twice. On a real
file system, the `EquatingFolder…Test` classes and `EquatingStagingTest` run in the folder that
`BFR_TEST_EQUATING_DIR` names (`tests/Support/EquatingFolder.php`): a folder with the casefold
attribute on ext4 made with `-O casefold`, whose parent, on the same file system, keeps every
spelling apart. Every unit job of CI prepares one, a 64 MiB image on a loop device
(`.github/actions/equating-folder`), so they skip nowhere in CI; on a machine without such a
folder they skip with their reason. As root, where the kernel has `CONFIG_UNICODE`:
`mkfs.ext4 -O casefold -E encoding=utf8` on an image, `mount -o loop`, `mkdir folded`,
`chattr +F folded` while it is empty, and hand both folders to the user that runs the tests.
On any file system, `tests/Support/EquatingHost.php` stands in for the lookups of the review
and of the staging with the rules of casefold, NTFS (with its short names) and APFS: it
defines functions of the same names in the namespaces of that code, which PHP binds at their
first call, so those tests (`EquatingHost…Test`, `PlannerEquatingHostTest`) each run in a
process of their own.

The suite runs in one process, and with opcache off that process keeps the compiled code of
every class it has loaded: about 50 MiB before the first test, and more with every test class
that is added. Until 2026-11-28 it ran under the 128 MiB of `phpunit.xml.dist`. The steps of a
job take their memory budget from PHP's limit and from the memory that the process has
reserved (`Engine\MemoryBudget`), so late in the suite they measured the suite, not a request:
with 92 to 94 MiB reserved, their index had the last 2 to 4 MiB of the 96 that the budget
allows, and one more test class before them made 25 of them refuse it as too large for the
host, on PHP 8.3 and not on 8.4 (2026-11-27); the tests of the job steps got twice that limit
(`tests/Support/RoomOfARequest`). A day later tests that build a few dozen MiB, the state of
ten thousand tables or an index of 200,000 blobs, ended in PHP's fatal error on PHP 8.4 in CI
and nowhere else, in branches that had not touched them: the process itself had outgrown the
limit. Since then the unit suite has a bootstrap of its own (`tests/bootstrap-unit.php`, the
`bootstrap` attribute of its `<testsuite>`), which gives its process, and the process of each
of its tests that runs by itself, 256 MiB (`Tooling\UnitSuiteRoomTest`). PHPUnit loads a
suite's bootstrap in the process of a single test from 12.5.25 on, which is therefore the floor
in `composer.json`. The database and the conformance suite, whose processes hold little
besides their tests, keep 128 MiB where a suite runs by itself, which is how CI and the
scripts of `composer.json` run them; `phpunit` with no suite chosen runs all three in one
process, and that process has the room of the unit suite throughout. Tests about a limit set
one of their own, relative to the memory in use or in a process of their own.

### 5.2 Conformance suite (restic CLI + rest-server)

Defined in [ADR 0023](adr/0023-restic-cli-as-conformance-oracle.md): PHP-written
repositories must pass `restic check --read-data` on all four releases and restore
byte-identically, including a 300 MB streamed database dump. PHP also reads, restores
and deduplicates against repositories written by each pinned restic release. Format 2 repositories
need `ext-zstd`, which a second CI job installs; a key calibrated by restic unlocks; restic
respects the plugin's lock; append-only behaviour and every server status code of
[ADR 0025](adr/0025-repository-servers.md) are asserted against a running rest-server.
"Byte-identically" means: for every file the SHA-256 of its content, its permission bits and
its modification time to the second; for every directory its permission bits; for every
link its target. Ownership and directory times are not compared.

Prune and check are compared with restic as well: the plugin deletes the packs that
`restic prune` counts as unused, and its check reports the damaged and the deleted pack that
`restic check` reports. `BackupJobTest`, `MaintenanceJobTest` and `RetentionSimulationTest`
run whole jobs (settings, encrypted secrets, runner, many short ticks) without WordPress
against a TLS rest-server.

Chunk-boundary and forget parity run in the unit suite against recorded vectors (§5.1). The
chunker's parity with the restic CLI is tested here indirectly: after restic backed up the
fixture, a plugin backup of the same files must add no data blob, which holds only if both
cut the same chunks. Runs on every change under `src/` and `tests/`, and nightly. Vectors
recorded with restic 0.19.1 can be regenerated with `bin/record-vectors.sh` and
`bin/record-forget-vectors.sh`. The live conformance matrix uses the versions pinned in
`bin/install-test-tools.sh`.

### 5.3 Database and integration tests

Set `BFR_SITE_MEMORY_MIB=96` for both `bin/test-site.sh install` and `start` to run
the HTTP fixture at the supported minimum. The default is 128 MiB. When running multiple fixtures, pass the same `BFR_SITE_TOOLS_DIR` and `BFR_SITE_PORT` to the installer, server and PHPUnit, and give each fixture its own `BFR_DB_NAME`. The launcher sets
both the PHP ceiling and WordPress's administrative ceiling, so cron uses the same limit.

The **database suite** dumps tables that exercise every code path (keyset and offset
paging, composite and missing keys, binary data, `BIT`, a latin1 column, NUL bytes, line
breaks, quotes, emoji, a generated column, a view) with forced stops between pages, imports
the files with the `mariadb` client exactly as the disaster-recovery guide says, and compares
`CHECKSUM TABLE` results. It also changes tables while they are dumped: rows deleted and
inserted before the cursor for keys of every comparable type, a row deleted and inserted
again within one tick, a table without a key, a column added between ticks and during one,
and DDL that waits for the tick's metadata lock. It checks TIMESTAMP values across daylight
saving time, a latin1 connection, definitions with Cyrillic, CJK and Nordic text and a row
above 16 MiB. Each test names the connection it reads through. On the site's connection and
on the dump's own run the import of every code path, a column added between ticks, a table
without a key, the TIMESTAMP values, the latin1 connection, column names of digits only, a
row limit left on the session, a table that another connection keeps locked and a table of
rows of 3 MiB. Only on the dump's own run a row deleted and inserted again within one tick,
DDL that waits for the metadata lock, a definition that changes at every tick and a row too
large for the memory limit, which depend on its snapshot or its single read of a table
without a key. Only on the site's connection run keys of every type and rows changed
before the cursor, a DOUBLE key in exponent notation, resumed against uninterrupted dumps, a
change within one tick, the row above 16 MiB and the definitions in other scripts.
`DedicatedConnectionTest` checks the opening of the dump's own connection against a
stand-in for `wpdb`, its encryption, the end of a table's transaction under every
`completion_type`, a lock wait and an abandoned read. The conformance suite's
`BackupJobTest` runs the whole backup job without WordPress against a TLS rest-server and
the database.

The CI database matrix uses MySQL 8.4.13 and MariaDB 11.4.13, pinned by image digest. Every
test of the suite skips when no server answers, so CI compares the skipped tests with
`tests/Skips` (§6): none may skip on MySQL, and on MariaDB exactly the cases that
`tests/Skips/database-mariadb.txt` lists, which need the atomic exchange, MySQL-only by
design. Shadow-import tests compare table
checksums, including invisible columns and expression defaults, and check that live tables
stay unchanged. A parent sends SIGKILL at six DDL/transaction boundaries, then resumes the
import and verifies duplicate rows exactly once. Foreign table collisions, an active
transaction, session restoration, truncation warnings and wrong INSERT destinations are
also exercised ([ADR 0035](adr/0035-transactional-shadow-import.md)), and so are the
settings that a server, its `init_connect` or earlier code can leave on the site's
session: a row limit, also of 0, through rehearsal, review, exchange, undo and expiry, a
completion type that chains or releases, notes that do not count as warnings (switched off
with each server's own variable, `sql_notes` off on MariaDB as well, which the restore
switches on), `explicit_defaults_for_timestamp` off, also on a connection that refuses its
switch as MariaDB 10.6.8 does (`tests/Support/RefusesTimestampSwitch.php`), the safe-updates
mode and a latin1 connection; a rehearsal under a condition that refuses its import ends
before it records its binding, and its cleanup and the next backup job go through
([ADR 0043](adr/0043-atomic-mysql-database-exchange.md), "Session settings", "A condition
that lasts"). A test that needs to switch a variable that the server does not let its account
switch skips there and says why. A dump whose largest statement the server cannot take is
refused before the progress table exists, one of whose CREATE statements it cannot take at
that table, after which a run with a larger limit imports it; and a duplicate key names its
table.

The **integration suite** (`phpunit-integration.xml.dist`) uses real WordPress installations.
`bin/test-site.sh install` downloads a pinned, checksum-verified WordPress, creates its
database and writes an application password. The CI matrix sets `BFR_TEST_PLUGIN_DIR`
to the built package and installs a physical copy in both the single site and the multisite
network. A local run without the variable links the checkout. `bin/test-site.sh start`
serves it with PHP's built-in server and several workers, `max_execution_time = 30`,
`memory_limit = 128M` and `set_time_limit()` disabled. A router script enforces "deny all"
`.htaccess` files as Apache would. Two notes on that server:

- The JIT is switched off (`opcache.jit=disable`). With PHP 8.3's tracing JIT, which
  `setup-php` turns on in CI, the server's processes died with SIGSEGV in backup ticks.
- A tick raises its own memory limit to `WP_MAX_MEMORY_LIMIT` (architecture §4.2). The test
  site's `wp-config.php` therefore sets that constant to 128M; without it ticks would run
  with 256M and the 128M of the acceptance criterion would not be in force.

The current WordPress row on PHP 8.3 also runs `tests/Hosting/private-directory.sh`.
It serves only a temporary document root on loopback. The packaged plugin checks its
private directory through WordPress HTTP on Apache with and without working overrides,
and on nginx with and without an explicit deny rule. The test checks the staging decision
and removal of probe files after each request.

The tests reach the site over HTTP, as a browser and a cron service do. Where an
administrator acts outside the plugin's own interface (deactivating or deleting it, creating
a user) they run PHP inside the site's WordPress on the command line, and for what only the
files show (a job's lease, its log) they read the private directory. `tests/Support/TestSite.php`
is that access. The classes share one site and one repository, so
`phpunit-integration.xml.dist` names the files in order. A class whose tool or site is not
installed, or does not answer, skips in `setUpBeforeClass()`. No skip is expected in this
suite: the configuration fails a run in which a test skips (`failOnSkipped`), and because
PHPUnit does not count a class that skips in `setUpBeforeClass()` there, CI also compares the
JUnit log with the empty list `tests/Skips/integration.txt` (§6). After the suite, and after the
browser tests of §5.5, `bin/test-site.sh check-logs` fails the job when `.tools/php-errors.log`
or the site's `wp-content/debug.log` holds an entry that names a file of the plugin: a notice,
warning or deprecation reaches neither a response nor a test, only these logs. The classes:

- **`AccessTest`**: every route without credentials and as an editor; its list of routes is
  compared with what WordPress has registered, so a new route cannot go untested; the files
  of the private directory are not served. The download of restored content needs the
  WordPress password in the JSON body and the reports do not; wrong passwords of one user
  are counted, slowed down, locked and reported to `wp_login_failed` while another user is
  unaffected. The discard of a database binding is refused without the acknowledgement, the
  exact site address, a review token and digest of its own review or the right password,
  while another request holds the runner lock and after the binding changed; its review names
  a binding of this database, a damaged record and a database failure with codes of their own,
  and the failure's error in the log of the job that holds the binding. A discard that meets
  the runner lock keeps the binding and its review; the confirmed one records its digest, and
  its tables stay listed, read from answers that succeeded, until they are marked as taken care
  of, which needs the runner lock as well. A stopped apply and its undo answer with their
  state, their counts and their error.
- **`WordPressSiteTest`**: the wizard through the REST API against a TLS rest-server with its
  CA certificate, then a backup driven only by requests to `wp-cron.php`, `restic check
  --read-data`, a restore of the fixture's uploads directory, a database import with
  identical checksums of three tables, and a search for both passwords in the files under
  `jobs/` and in four REST responses; a tick that is killed in the backup step, shown by
  the lease it left in the job document, after which the backup goes on from its
  checkpoint; refused settings; prune and check jobs with the dashboard data and the cache
  route.
- **`JobControlTest`**: the recovery kit only with the WordPress password; a running backup
  that refuses a new server, a new repository, another password, clearing the cache and a
  second job, and is cancelled with its lock released; deactivation, which ends the running
  backup without any further tick; a wrong repository password and its repair; a security
  key replaced in `wp-config.php` and the two passwords entered again; repository
  requests that verify certificates while a must-use plugin switches verification off for
  the site (`bin/test-site-hostile-filters.php`); the probe of the private directory as a
  browser makes it, on a site that the same file keeps from requesting itself, where a
  refusal counts only with the plugin's stylesheet requested beside it; a setup
  that is not completed, and a backup that does not run, while the private directory is
  served.
- **`RestoreJobTest`**: after a backup of its own, a restore job started with `POST /jobs`
  stages one directory with bytes identical to the source, leaves no lock in the repository
  and nothing that the web server hands out; invalid snapshot IDs and paths are refused
  with 400 and a code; a schedule slot that comes due while a restore is active stays
  unhandled and starts its backup once the restore has ended.
- **`RestoreStagingTest`**: single-use downloads of a staged file, ZIP and report, the first
  two only with the WordPress password and each recorded with user, job, kind and path; the
  user that the restore job records; the deny files of `restores/` and of a staging
  directory; a finished restore is listed by `GET /restores` with what its
  job recorded and `DELETE /restores/{id}` removes it, with 400, 404 and 409 for a name
  that is no job ID, a job without staging and a restore that has not ended; staging whose
  job document says it ended before the configured hours leaves the list, and a heartbeat
  deletes it.
- **`ScheduleTest`**: the heartbeat, run through `wp-cron.php`, records the first slot,
  starts a backup whose slot has come and forget after it, prune and check on their slots,
  and nothing for manual schedules.
- **`AppendOnlyTest`**: the rest-server restarted in append-only mode and back: the switch
  to retention mode external without a deletion, backups that go on, the proposal to switch
  back, and no deletion until an administrator decides.
- **`CliTest`**: the WP-CLI commands with a real, pinned WP-CLI
  (`bin/install-test-tools.sh wp-cli`): `doctor`, `status`, `snapshots` (with a host name of
  control characters, which it quotes), `backup`, `forget`,
  `prune` and `check` with `--wait`, `tick --until-idle`, a second job that is refused,
  forget and prune that are refused in retention mode external, `settings` with the
  refusals of the settings page, and `cancel` and `logs` on a backup that is at work;
  `database-discard`, which prints its review and digest, refuses `--yes`, a missing or wrong
  site address, a digest of another review, `--site-url` without `--digest`, a `--digest`
  without a value or an empty one, and a prompt without a terminal, and discards once the
  address is typed on a terminal (`TestSite::wp_terminal()`, through the script(1) of
  util-linux, without which the test skips and so fails the suite) or passed with
  `--site-url` and the digest of an earlier run; `database-discarded`, which lists the tables
  of a discarded binding and ends that listing with `--done`.
- **`MultisiteTest`**: on a second WordPress that is a multisite network
  (`bin/test-site.sh install-multisite`, never served, reached through WP-CLI): activation
  is refused for the network and for one site, and a plugin that is active all the same
  registers no route, no cron event and no command, and shows its notice.
- **`UninstallTest`**: what the Plugins screen runs on "Delete" leaves no option, transient,
  cron event or file of the plugin, and the repository unchanged; on a PHP older than 8.3
  it refuses and removes nothing.

`BFR_SITE_FIXTURE_MB` and `BFR_DB_FIXTURE_MB` set the fixture sizes (64 and 32 by default);
the nightly CI run uses 2048 and 300. The tests that catch a backup in the middle add
256 or 512 MiB of random data of their own.

The integration tests request `wp-cron.php` directly to control the timing of jobs.
A separate acceptance run on 2026-11-20 exercised visitor-triggered cron with the
release ZIP (SHA-256 `2416473f698ec9ff3a07494a934bce217abe522efec4db18140bf1964e09fde2`,
the package of the commits from `5b9dbea` to `eec2a46`, not the one of `acaecdc` on `main`).
It was a manual, one-off run that no workflow or script of the repository reproduces.
It used WordPress 7.1.5, PHP 8.3.36, a 128 MiB memory limit, a 30-second request
limit, a five-second tick budget and automatic loopback chaining. The fixture marked
the previous daily backup slot as missed and waited for the heartbeat already on
WordPress's schedule. One anonymous `GET /` triggered WordPress to send the heartbeat
request. The plugin then sent three loopback requests. A passive observer matched each
outbound request to the receiving cron hook. The scheduled backup finished in four
ticks and 23.92 seconds from the page visit, with zero warnings.

Native restic 0.20.0 verified all repository data before and after the scheduled
backup. Restoring the baseline and the changed WordPress files reproduced the expected
SHA-256 hashes, modes and modification times for a 32 MiB upload and its marker file.
The restored SQL imported into a separate database and matched the source checksums
for `wp_posts`, `wp_postmeta` and `wp_users`. The local repository contained both
snapshots and zero locks. The restored SQL and the job and server logs contained no
matches for the test credentials across 18 files (124,828 bytes).

The browser tests in §5.5 cover the admin page. The suite has no Site Health test.

### 5.4 Benchmarks

`bin/bench.php` measures the chunker, Poly1305, sealing (AES-256-CTR plus Poly1305),
SHA-256, scrypt for keys the plugin creates and, with `--slow`, for a key restic
calibrated, and the CPU time of an end-to-end backup of a 256 MB tree into an in-memory
repository. The baseline is PHP 8.3 without OPcache and JIT; a JIT run is recorded for
comparison. Results are committed to `docs/benchmarks/`; the gates in architecture §16 are
checked in CI and the script exits with status 1 when one fails.

What the figures do not cover: both scrypt figures come from `Scrypt::derive()`, which keeps
its table in memory, while the unlock of a job keeps the table in a file; nothing times that
path. The backup figure is the user CPU time of one process that is never interrupted,
measured for 256 MB and extrapolated to 1 GB, without network and without writes to a
server. No other test measures CPU time: the nightly integration run backs up 2 GB in ticks
to a rest-server and times nothing.

### 5.5 End-to-end (Playwright)

`tests/E2E/admin.spec.js` drives the admin page in Chromium against the test site of §5.3,
with the installed distribution at its normal path. Build it with `bin/build-package.sh`,
then run `BFR_TEST_PLUGIN_DIR="$PWD/build/backups-for-restic" bin/test-site.sh install`,
`bin/test-site.sh start` and `npm run test:e2e`. CI uses the same sequence in the
"Admin page in a browser" job. The tests click and read what an administrator clicks and
reads, and send no request of their own. `tests/E2E/global-setup.js` starts a TLS
rest-server with a certificate of its own authority for them. They run one after the other
on one site, without retries:

- the setup wizard: the environment checks; a connection test that fails until the
  server's CA certificate is entered; a new repository and its recovery kit, which has to
  be acknowledged; the schedule; the first backup with its progress to "Finished
  successfully";
- the dashboard with the last backup, the repository and the recent jobs, and the snapshot
  list with that one snapshot;
- the snapshot browser: the retention preview of the list, the switch to the whole
  repository and back, the newest snapshot with its manifest, the walk from the top
  directory down to the one of WordPress, a file that is ticked and stays selected while
  another directory is open, and the selection cleared;
- settings that are saved and still there after a reload, an invalid retention window that
  is refused with a message at its field, and the recovery kit, which needs the WordPress
  password;
- the forms of the Settings tab for the REST password, the CA certificate and the
  repository password, each with the refusal of a wrong value;
- the Environment tab on a site that cannot request itself: the browser makes the probe
  of the working directory, and the check says "protected";
- a backup of 1 GiB of new data that is cancelled from the dashboard while it runs;
- a database restore whose private tables are on another database server: the undo card and
  the list on the Restores tab offer the review of its discard, which shows the table names and
  the name of the site's database with a right-to-left override escaped (a binding never names
  such a database); a wrong site address, a wrong
  password and a lost answer discard nothing, and the confirmed discard says what it forgot,
  also when an older answer to the lists arrives after it; a log that cannot be read is
  announced, and a lost answer to marking the tables as taken care of reads the lists again.
  The review whose answer was lost offers nothing until the lists show its outcome, and after
  a few readings that do not, it says that the page cannot tell; the outcome of each of two
  discards whose answers were lost or arrived in between is shown once the lists show it, also
  where the first request reaches the server only after a reading; an older answer to the list
  of database changes does not put back the undo of a binding that a discard forgot; and a
  second click on "Show the log of this job" while a read is on its way starts no read;
- the private tables that a cleanup left: the card says what the mark gives up and offers it
  once they are confirmed as taken care of, and a mark of a job that named another table since
  the card was read is refused, the card read again shows that table and why nothing was
  marked, and the confirmed mark of the card as it is now ends the listing;
- the readings of the Restores tab after a lost answer to a discard, on the page's clock: a
  reading that never answers holds the next one for thirty seconds; a refusal of access ends the
  readings; ten failed readings in a row end them with what to do; and a list of bindings that
  answers after a newer reading failed is shown, with the outcome of the discard. These tests,
  the one of an older answer of the list of database changes and those of the lookup for the
  job of a lost confirmation (below), install Playwright's clock before the page opens and pause
  it where it stands before they confirm (`pauseClock()`).
  Until the pause arrives, the clock runs on in real time and catches up whenever the page
  reads it or one of its timers comes due, so a pause one millisecond after the test's reading
  can come too late; Playwright refuses it, but has stopped the clock by then. The test then
  reads the clock again, which now stands still, and pauses one millisecond after that, and it
  notes on the test that it did ("clock" in the annotations of a report); a third refusal in a
  row fails the test.

The restore tests download the selected file, ZIP and report, and a restore of a snapshot
that another client forgot after the page listed it says so in the restore's own words. On a
disposable site they
exercise rejected and accepted live-file confirmations, a stale preview, undo and staged
deletion. After a confirmation whose answer is lost, the page looks for the job again while
its lookups get no list of jobs: once while the apply keeps the site in maintenance, which a
process of the test holds there with the runner lock from the moment the marker appears, until
the page follows the job when the maintenance has ended; and on the page's clock, where every
lookup gets WordPress's maintenance page, until the page says after eleven minutes that it
could not read the list of jobs and asks no more, also where the last lookup before that fails
only a second before it. On the page's clock too: where no lookup ever answers, each is given
up after thirty seconds and the next one sent, up to the same end, and so is one whose renewal
of the REST nonce never answers; an answer that comes after the page said that it could not
read the list changes nothing, even where the page cannot abort its request; a list without a
job of the confirmation ends the search at once; where the system time jumps past the end while
the timers stand still, as while the computer sleeps, the page looks again and follows the job;
it follows the job with the review's digest, not one of the same type and time with another;
and once "Inspect again" of a stored preview has replaced the review, the search ends without a
word. Where the server accepted the apply and the test does not reach its end, its clean-up
leaves the site without an apply to undo, as the server has it, before it puts the file back:
it takes the test's own undo to its end with that undo's control token where the server
accepted one, and otherwise takes the apply to its end and, once no job is at work, reviews and
confirms the undo through the REST API unless the apply's summary says that it is undone. The
two-installation test uses a second real WordPress, database, URL and content directory,
created for that test from the same package. Where the database exchange is
expected, its review must say what the exchange keeps from the site and that roles, plugins
and scheduled events come from the backup, or with the undo from the earlier database.

Every wait has a bound (`playwright.config.js`): a test 10 minutes and the two-installation
test 20, an expectation and an action 30 seconds, a navigation 60, and the whole run 40
minutes, so that it ends before the 45 minutes of the CI job and the job still collects its
logs. A step that waits for a backup, a restore or an exchange names a longer timeout of its
own. A command that a test or the global setup runs (PHP, `bin/test-site.sh`, `openssl`) is
stopped after a bound of its own, together with what it started and still waits for, and
fails the test with an error that names it (`runCommand()` in `tests/E2E/site.js`, which runs
the command in a process group of its own through `tests/E2E/bounded-command.js`): while the
worker waits for it, not even the test's timeout fires. What a command leaves in the
background when it ends in time, the site's server, keeps running.

### 5.6 Mutation testing and fuzzing

Infection runs in six gates, each with its own code, its own tests from
`tests/Mutation/phpunit.xml.dist` and its own thresholds. The database gate's tests have a
configuration of their own, `tests/Mutation/database/phpunit.xml.dist`, with a memory limit of
256M instead of 128M: the initial run of a gate keeps the coverage of every test in one
process, and beside it the 16 MiB row of `DatabaseDumpTest` does not always fit into 128M. Its
bootstrap gives each mutant process a database server of its own ("One server per process",
below). From 2026-11-23 until then the gate left out the test of a batch beyond
`max_allowed_packet` in `DatabaseExchangeTest`, which lowers the server's limit for a moment: a
mutant process stopped inside it at the timeout, or one that connected meanwhile, left or met a
server on which large statements failed whatever the mutation, and on 2026-11-23 188 mutants
counted as killed that way. The gate runs that test again.

| Gate (Composer script, configuration) | Mutated code | Runs in | MSI floor | Covered MSI |
| --- | --- | --- | ---: | ---: |
| Core (`mutation`, `infection.json5.dist`) | `Crypto`, `Format`, `Engine\Forget` and `Database\Restore` without the ten classes whose tests need the database server | `ci.yml` | 89 % | 92 % |
| Planner (`mutation:planner`) | `Restore\ApplyPlan`, `Restore\SiteLayout` | `ci.yml` | 96 % | 96 % |
| File restore (`mutation:restore`) | the rest of `src/Restore` | `ci.yml` | 93 % | 94 % |
| File apply jobs (`mutation:apply`) | `src/Jobs/Apply` without its database half: the three `Database*` classes and `ExchangeSite` | `ci.yml` | 94 % | 94 % |
| ZIP downloads (`mutation:zip`) | `src/Storage/Zip` and, since 2026-12-01, `Storage\Files`: the atomic and durable writes, the markers and the removal of trees in the private directory | `ci.yml` | 83 % | 85 % |
| Database (`mutation:database`) | all of `Database\Restore` and the database half of `src/Jobs/Apply`, killed by `tests/Unit/Database`, the unit tests of `DatabaseChanges` and `DatabaseReview`, and `tests/Database` against MySQL | `database-mutation.yml` | 80 % | 84 % |

Every script passes `--with-uncovered`. Without it Infection mutates only lines that a test
covers, so code that no test reaches produced no mutant and counted nowhere: before
2026-11-22 the core gate listed `Database\Restore`, but ten of its classes, reached only by
the database suite, created no mutant at all. The MSI counts such code as not killed.
Every threshold is a floor: the score measured on 2026-11-23 with `main` at `e40ab18` (below),
or for the database gate on 2026-11-26 with one server per process on the same code, rounded
down, and never above the score over the mutants that every run of the gate killed.
Since 2026-12-01 a pull request that raises a floor sets it to the whole percent below the
measured score that leaves at least five mutants to spare, or to the percent below that where it
would leave fewer: one mutant that flips between runs must not fail a required check of a pull
request that changed nothing of the gate's. A detected mutant is to spare when the gate would
meet its floor without it; Infection 0.35.10 rounds a score half up to hundredths before it
compares it with the floor, so that 3,520 detected of 3,785 mutants, 92.9987 %, meet 93 %, and
file restore's 3,534 leave 14 (`ceil()` of the floor's share would ask for 3,521). The file
restore floor of 89 % left one mutant (3,370 detected, 3,369 needed). On 2026-12-02 the floors
set before that rule were aligned to it once, with the figures of CI's runs of `main` at
`8b77cfd` and, for file restore and ZIP downloads, whose floors the tests of 2026-12-01 raised,
of #83's head: the core's 89 % and 92 % leave 92 and 43 mutants to spare; the planner's 96 %
leaves 6, and its covered floor went from 97 %, which left none (731 detected of 753 covered
mutants, 731 needed), to 96 %, which leaves 8; file restore's 93 % and 94 % leave 14 and 31; the
apply gate's 94 % leaves 14, and its covered floor went from 95 %, which left four (1,708 of
1,793, 1,704 needed), to 94 %, which leaves 22; ZIP downloads' 83 % and 85 % leave 8 and 14; and
the database gate's 80 % and 84 % leave 263 and 193 of its 5,052 mutants. From then on floors
only rise, each by the rule, but for the one way down that ADR 0024 names: a change of its own
that measures the same commit again and shows that the measurement was at fault.
Pull requests merged after that keep them: a floor may only rise, and the pull request that adds
the tests raises it, as for the apply jobs on 2026-11-27, the planner and file restore on
2026-11-30 and file restore and the ZIP downloads on 2026-12-01 (below). ADR 0024's 90 % is the
minimum that the core's covered MSI may never fall below, and the goal for the other gates; the
core's covered floor is its measured 92 %. The planner had a covered threshold of 90 % as well;
it scored 88.99 % on 2026-11-23 and got a floor like the others, and with its tests of
2026-11-30 it scores 97.08 %. Each gate's suite in
`tests/Mutation` holds the unit tests of the classes it mutates, and a new one belongs there
too: on 2026-11-23 three that `main` had gained since the gates were set up were missing
(`PlanBuildTest`, `DatabaseChangesTest`, `DatabaseReviewTest`). Tests that reach the code from
further away, such as the engine's, stay with the main configuration. The file restore and apply
gates shared the suite `restore`; since 2026-11-27 the apply gate runs the suite `apply`, which
adds the tests of the apply jobs in `tests/Unit/Jobs/Apply`. They reach much of `src/Restore`
too, and the file restore gate, whose CI job took 118 of its 150 minutes on `5308b0b`, runs
without them.

**What a mutant process measures.** Infection runs each mutant in a PHPUnit process of its
own and serves the mutated class there through a user-space `file://` stream wrapper in place
of PHP's own. Until 2026-11-23 the tests ran under that wrapper, which differs from PHP's in
two ways that fail tests whatever the mutation, and every mutant that such a test covers
counted as killed:

- `fsync()` fails on every stream it opens. Since 2026-11-22 every job document and journal
  record is written durably ([ADR 0041](adr/0041-guarded-file-changes.md)), so each test that
  saves one failed. The file restore gate reported 98 % covered and the apply gate 100 %.
- Its `url_stat()` reports a path that it cannot read as missing: an unreadable file, or a
  link whose target has been removed. Tests of unreadable files failed, and cleanups left
  links and their directories behind and warned, which fails a run under `failOnWarning`.
  The planner gate reported 98.48 % covered on `main` and the ZIP gate 99.87 %.

Since then the mutation suites start with `tests/Mutation/bootstrap.php`
(`tests/Support/MutationProcess.php`). In a mutant process it loads every class below the
gates' source directories while the wrapper is in place, so that the mutated class is the one
in memory, and then restores PHP's own wrapper. That costs about 16 ms and 3 MiB per process.
A class first loaded after the restore is the original, so a gap in the list lowers a score
instead of raising it. A mutated copy that does not compile keeps the wrapper, and the tests
meet its syntax error as before. The initial test run has no such wrapper, and the bootstrap
loads nothing there.

The bootstrap never fails a mutant process, because Infection would count that as a kill.
Silence fails the gate instead. Before it loads anything, every mutant process under Infection's
interceptor reports in with a new file in a directory that `bin/mutation-gate.sh`, through which
the Composer scripts and so CI run Infection, names in `BFR_MUTATION_REPORTS`, and each check
then states there that it passed. After the restore the process states that it can write
durably. When the mutated copy does not compile, it states which way: "does not compile" when
the bootstrap caught the error and the tests go on to meet it, which Infection counts as killed
or as a syntax error depending on which test meets it first; or "ended while the classes loaded"
when a compile error that no catch sees ends the process with 255, which Infection counts as
errored. When the process ends, its shutdown function states that it ended with PHP's own file
wrapper, and after a fatal error whether PHPUnit was running a test: if it was, a shutdown
function of PHPUnit's ends the process with status 2 and Infection counts the mutant as killed,
as it did for three mutants of the ZIP gate whose tests ran out of memory; if not, the process
exits with 255 and Infection counts it as errored. The bootstrap reads that from PHPUnit's own
record of the running test, a private property of `PHPUnit\Runner\ShutdownHandler`; should that
change, a fatal error counts as one in a test, the direction that passes, and the bootstrap's
tests fail. After the run the script compares these with Infection's summary log. Reports, and
lines that the process can write durably or that its copy does not compile, must each reach the
mutants that Infection ran a test process for: killed, escaped, errored, timed out and syntax
errors. Mutants that are not covered, skipped or ignored get no process, and Infection's initial
test run has no interceptor and reports nothing. End lines, plain or after a fatal error in a
test, must reach the killed and escaped mutants less the caught compile errors among them:
Infection 0.35.10 counts a process that exits above 100 as errored and one that it stopped as
timed out, so killed processes (exit 1 to 100, or 0 without PHPUnit's "OK") and escaped ones (0
with it) ran their shutdown functions, while an end line after a fatal error outside a test
comes from an errored process and does not count; and every syntax error comes from a caught
copy, since no test of the gates prints a ParseError of its own, so the caught copies among the
killed and escaped are the caught ones less the syntax errors:
`needed = killed + escaped - max(0, caught - syntax errors)`. An errored process and a syntax
error can therefore excuse no killed mutant without its end line, which the first version of the
count let them do. A test that PHPUnit runs in a process of its own (`#[RunInSeparateProcess]`,
as in `IndexTest`, `IndexFilePacksTest` and `DumpLimitsTest`) inherits the report of its mutant
process and states nothing; before that, the core gate counted 4,764 reports for 4,630
processes, and extra reports could stand in for missing ones. Each short count fails the gate
with its own message, and so do a missing or unreadable summary and a configuration that names
none; more lines than needed pass. On 2026-11-25 the counts matched Infection's exactly, and the
end lines equalled what was needed: the planner gate had 736 reports and 736 statements that the
process can write durably or that its copy does not compile, for 736 processes, and 733 end
lines for 733 needed, its syntax error a caught copy; ZIP downloads 779, 779 and 765 for 765,
three of them after a fatal error in a test; the apply gate 1,657, 1,657 and 1,655 for 1,655;
file restore 3,529, 3,529 and 3,498 for 3,498, with three caught copies, two of them syntax
errors, its errored mutant of `FileChange.php:427` ending while the classes loaded and three end
lines after a fatal error in a test; the core 4,630, 4,630 and 4,561 for 4,561, with its errored
mutant of `ZstdFrame.php:72` ending while the classes loaded and 19 end lines after a fatal
error in a test. In CI the same day, under the first version of the count, the reports and
statements of all six gates matched Infection's summary too, among them the first runs of the
file restore gate (3,529 reports and 3,529 statements for 3,529 processes) and the database gate
(4,081 reports and 4,081 statements for 4,081 processes) with these statements, and the end
lines exceeded what that version needed by exactly the copies it deducted wrongly: the core had
4,563 for 4,562, the planner 733 for 732 and file restore 3,498 for 3,495, while the database
gate, with neither an errored mutant nor a syntax error, had 3,665 for 3,665. Under the present
count each of them needs exactly the end lines it had. When `fsync()` still fails after the
restore, or the user-space wrapper is back when the process ends, the process appends a line to
its report, or when that cannot take it to a marker file, the one next to the reports or else
`.tools/mutation-canary` on the disk of the checkout, and the script fails the gate on any such
line whatever the score. A process whose report directory cannot take a new file is missing, and
one whose check fails while neither its report nor a marker can take the line lacks the
statement that the check passed. `tests/Unit/Tooling/MutationGatesTest.php` checks outside any
mutant process that the bootstrap of every gate loads every directory the gate mutates, that
loading them prints and defines nothing, that the canary fires under a user-space wrapper, what
a mutant process states for a copy that compiles, one that does not parse, one that fails with a
compile error that no catch sees, and one that ends with a fatal error in a test or outside one,
that its isolated tests state nothing, and how the script decides on reports, statements,
summaries and markers, with a real process whose report and markers cannot be written.

The jobs keep the tests' temporary files on tmpfs (`.github/actions/mutation-tmpdir`): a gate
measures the tests, not the disk, and on the runner's ext4 every `fsync()` of a durable write
costs milliseconds, so the file restore gate would not finish within its job limit. Locally it
took 55.5 minutes on ext4 against 15.0 on tmpfs, on the code of 2026-11-22.

Measured on 2026-11-23 with `main` at `e40ab18` merged into the pull request that set these
floors: PHP 8.3.37 with ext-zstd and pcov, 8 threads, the tests' temporary files on tmpfs as in
CI, and MySQL 8.4.11 for the database gate. CI ran every gate on the same state (`210629e`) on
four cores; its minutes are those of the Infection step.

| Gate | Runs | Mutants | Not covered | Escaped | Timed out | MSI | Covered MSI | Minutes | CI: covered MSI, minutes |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Core | 2 | 4,748 | 118 | 360 | 65 | 89.93 % | 92.22 % | 15.4, 15.7 | 92.22 %, 62.9 |
| Planner | 1 | 755 | 2 | 22 | 2 | 96.82 % | 97.08 % | 1.9 | 97.08 %, 3.3 |
| File restore | 1 | 3,785 | 59 | 192 | 21 | 93.37 % | 94.85 % | 47.8 | – |
| File apply jobs | 1 | 1,798 | 9 | 85 | 3 | 94.77 % | 95.25 % | 14.0 | 95.25 %, 15.6 |
| ZIP downloads | 1 | 957 | 29 | 125 | 14 | 83.91 % | 86.53 % | 1.3 | – |
| Database | 2 | 4,278 | 197 | 566, 567 | 9 | 82.16 %, 82.14 % | 86.13 %, 86.11 % | 52.5, 48.5 | 85.98 %, 107.3 |

The file apply jobs were measured again on 2026-11-27, with `main` at `3651682` and the tests of
`tests/Unit/Jobs/Apply`, on three threads instead of eight: their row gives that run, and its
last column CI's run of the same tests (`799b180`), which left the same mutants escaped, not
covered and timed out. The floors were those scores rounded down, the covered one until the
alignment of 2026-12-02 (above). Before those tests, the same code had 1,798 mutants, 75 of them
not covered, 274 escaped and 3 timed out: 80.59 % and 84.10 % covered in 27.8 minutes on three
threads, and 80.65 % and 84.16 % in CI's run of `5308b0b` (27 minutes). The gate takes less time
with the tests: a mutant that a test kills stops at that test, while an escaped one runs every
test that covers it.

The planner gate was measured again on 2026-11-30, with `main` at `177d10d` and the tests of
`PlannerAdmissionTest`, `PlannerFreshReadingTest`, `PlannerHostTest`, `PlannerSpellingIndexTest`
and `PlannerSpoolTest`, on three threads: its row gives that run. CI's run on `main` at
`328bd5e` (2026-11-30, three threads, the job "Mutation testing (file apply planner)") left the
same mutants escaped, not covered and timed out: 755 mutants, 728 killed, one syntax error, 2
timed out, 22 escaped and 2 not covered, none skipped, 96.82 % and 97.08 % covered, in 3.3
minutes. The floors were those scores rounded down, the covered one until the alignment of
2026-12-02 (above). Before those tests the same code had 755 mutants, 13 of them not covered, 81
escaped and 2 timed out: 87.55 % and 89.08 % covered in 2.4 minutes on three threads. Ten of the
new tests need a second process. Five run in a process of their own, where
`tests/Fixtures/restore-host.php` stands in for `function_exists()`, `defined()` and
`posix_geteuid()` as the classes of `BackupsForRestic\Restore` call them, since PHP looks up a
function of the caller's namespace first: a host that disables a POSIX function, a PHP that runs
as root, and an intl without NFKC_Casefold. Five make a change in another process, as a deploy
script or another request would: for two minutes PHP keeps what `realpath()` found for every
folder on the way, and only `clearstatcache()` and PHP's own `rename()`, `unlink()` and
`rmdir()` make the process that looked forget it. The gate's suite takes 7.0 s instead of 4.6 s:
one test waits for two seconds to pass, as a review keeps the names of a folder only after the
second of its last change, and the bounds of 2,048 and 16,384 entries and of 32,768 names take
up to 37,000 files.

The file restore gate was measured again on 2026-11-30, with `main` at `ed09a55` and the tests
of the code that changes live files (`FileChange`, `DiskFilePlan`, `ApplyManifest`, `KeptList`,
`FileVerification`, `ChunkDigest` and `FileSpace`), fifteen test classes in `tests/Unit/Restore`
whose names begin with those of the classes, on three threads: 3,785 mutants, 87 of them not
covered, 328 escaped and 22 timed out, 89.04 % and 91.13 % covered in 56.5 minutes. CI's run of
that pull request's head (#78, 2026-11-30, three threads) gave the same figures: 3,345 killed,
one errored, two syntax errors and 22 timed out (3,370 detected), 328 escaped and 87 not
covered, none skipped, in 64 minutes; its run on `main` at `328bd5e`, the same code, gave them
again in 76 minutes. The floors were those scores rounded down. Before those tests, CI's run of
the same code with the planner tests of 2026-11-30 had 3,785 mutants, 171 of them not covered,
607 escaped and 23 timed out: 79.44 % and 83.20 % covered in 85.9 minutes; locally, on `50269dd`
without the planner tests, 608 escaped, 79.42 % and 83.18 % covered in 100.6 minutes on three
threads. In the seven classes 369 mutants escaped and 106 were not covered; 90 and 23 are left.
Of the other classes, `LiveSpellings` has one escaped mutant fewer, which the new tests kill,
and `Staging` one more: the `break` of `expire()` once its deadline has passed (line 417), which
no run before had covered, as only a pass that runs out of time reaches it. The `Plus` mutant of
`DirectorySpellings::slot()` (line 386), which of the suite only the large apply into one wide
folder of `FileChangesTest` kills, escaped in a run of the tests before the merge of `main` and
was killed in this one, as in the runs before the tests. Six of the new tests run in a process
of their own, where `tests/Fixtures/restore-file-host.php` stands in for `function_exists()`,
`opcache_invalidate()`, `disk_free_space()` and `time()` as the classes of
`BackupsForRestic\Restore` call them: a host with and without an opcode cache, one that disables
`link()` or the free-space probe, a probe that reports what the test says, and a worker clock
behind the file system's. Infection ends a mutant's PHPUnit process at its timeout, but not such
a process of a test's own, so these end themselves after 10 s of CPU time: before they did, one
ran on for 73 minutes under a mutant that made a loop endless, which now counts as killed
instead of timed out. The planner's host tests (`PlannerHostTest`), which run in processes of
their own in this gate's suite and in the planner gate's, set the same limit. Four make a change
in another process, as another request would: PHP keeps the status of the last file that it
looked at and what `realpath()` found, and a change by another process does not reach them. One
needs a folder on another file system than the temporary directory's, `/dev/shm`, `/tmp` or
`/var/tmp`, to show that a journal there is refused. Without coverage the gate's suite took
89.1 s instead of 87.6 s. The apply gate's suite holds `tests/Unit/Restore` as well; the new
tests reach no class of `src/Jobs/Apply`, so they add only to its initial run: JUnit gives them
1.9 s of the 142.8 s that the suite took with the coverage of that folder (143.1 s without
them).

The file restore gate was measured again on 2026-12-01, with `main` at `8b77cfd` and the tests of
the code that stages a restore and reads a folder's names (`Staging`, `StagedRestore`,
`DirectorySpellings`, `LiveSpellings` and `SnapshotBrowser`), nine test classes in
`tests/Unit/Restore` whose names begin with those of the classes, on three threads: its row gives
that run, and the floors follow the rule above. Before those tests it scored the 89.04 % and
91.13 % above. In the five classes 187 mutants had escaped and 33 were not covered in CI's run of
`main`; 51 and 5 are left, and one that no test had covered times out now. Two mutants had come out
differently from run to run. The `Plus` mutant of `DirectorySpellings::slot()` (line 386) gives a
negative offset only for a name whose keyed digest begins with a zero byte and goes on with
another, about one name in 257, and the salt of that digest is new for every reading of a folder;
the apply into one wide folder of `FileChangesTest` looks up 300 names, so that it met none in
about one run of three. A test now reads the salt from the index's checkpoint and looks up such
names. The `Plus` mutant of `LiveSpellings::settled()` (line 267) came out by the real clock
against a folder's change time; a test in a process of its own now sets the worker's clock to the
microsecond. The `break` of `Staging::expire()` once its deadline has passed (line 417), which only
some runs covered, is killed by a pass whose clock runs out at its second file job. Nine of the new
tests run in a process of their own, where `tests/Fixtures/restore-file-host.php` now stands in for
`microtime()` and `random_bytes()` too. Two let another process change a path after this one looked
at it: PHP keeps the status of the last path that it looked at and the real paths that it resolved,
and forgets the status when it reads a pipe or opens a file, so the other process writes to the
test's own output instead of a pipe. Seven act at the moment that matters through the test wrapper
of `tests/Support/UserSpaceFiles.php`, which can now also run a callback right before a file is
opened and right after a path was looked at, and one lists a folder's names through it in an order
of the test's. The gate took 47.8 minutes on three threads instead of the 56.5 of 2026-11-30, as a
killed mutant stops at its first failing test and an escaped one runs every test that covers it;
the mutants of the other classes came out as in CI's run of `main`, mutant for mutant. Without
coverage the gate's suite took 92.9 s instead of 89.9 s, 3.5 s of it in the new classes. The apply
gate's suite holds `tests/Unit/Restore` as well; the new tests reach no line of `src/Jobs/Apply`,
so they add only to its initial run, 5.9 s by JUnit with the coverage of that folder.

`src/Storage/Files.php`, the atomic and durable writes, the markers and the removal of trees in the
private directory, was mutated by no gate until 2026-12-01. The ZIP downloads gate mutates it since
then, beside `src/Storage/Zip`: `composer mutation:zip` selects both from the source root
`src/Storage`, `MutationProcess` preloads that folder, and `MutationGatesTest` checks that each
path that a gate's script selects exists in the source of its configuration and outside what it
excludes. The ZIP gate's suite is fast and the ZIP writer's checkpoint goes through `Files`, while
in the file restore gate, whose every test writes a journal record through it, each mutant of
`Files` that escapes would run hundreds of tests. With `Files` the gate had 957 mutants, 163 of
them of `Files`: its old tests, `FilesTest` and `FilesRemovalTest`, left 17 of those escaped and 18
not covered, 82.55 % and 85.50 % covered, below the floor of 83 %. With `FilesWriteTest`,
`FilesMarkerTest` and a test of a folder that cannot be listed in `FilesRemovalTest`, 8 escape, all
equivalent, and 14 are not covered: failures of system calls on a file that this process has just
created, which no test can cause, and the parent of `/`. The row of the table gives that run. Four
of the new tests let another process change a path after `Files` looked at it, and one adds a name
through the wrapper's callback after a look. The gate took 1.3 minutes on three threads instead of
1.1.

The database gate's figures in this table come from one server that all its processes shared;
with a server per process the same code scores 80.69 % and 84.59 % ("One server per process",
below). Under Infection's wrapper the gates had reported 90.39 % covered for the core and
79.20 % for the database gate on 2026-11-20, and 98.36 % for the planner, 98 % for file restore,
100 % for the apply jobs and 99.87 % for ZIP downloads on 2026-11-22.

On the code of 2026-11-23 the planner and ZIP gates gave the same figures in every run, the local
ones on three states of `main` and CI's two, mutant for mutant. The core and the apply gate gave
the same figures in their two final runs, and CI's run on the final state gave the core's too,
with five mutants of `Polynomial` timed out instead of killed. Two mutants of `PlanBuild` (the
`0` of `$this->counts['rows'] ?? 0`, lowered) were killed in some runs and not in others, CI's
included (on `5308b0b` the one in `PlanBuild::apply()` escaped locally and was killed in CI's
run; since the tests of `tests/Unit/Jobs/Apply` a report that names its first path again in a
later tick kills it whatever the run: the lowered claim is read back from its bucket and refused),
and so were one mutant of `ApplyManifest` between two local runs of the file restore
gate (it orders the rows by snapshot path instead of destination; since 2026-11-30 a test of
two links that a fresh site maps in the other order kills it in every run) and one of
`DirectorySpellings` (line 304) in CI's. So CI scored 79.31 % and 83.52 % for
the apply gate and 77.88 % and 81.81 % for file restore, which are also the scores over the
mutants that every run on the same code killed. On `662c8b1` CI scored the same for the planner,
ZIP and core gates, 79.37 % and 83.58 % for the apply gate and 77.93 % and 81.86 % for file
restore. The floors were the final figures rounded down, and none was above those.

**One server per process.** Until 2026-11-26 Infection ran the database gate's processes against
one MySQL server and account, and the exchange's tests look at the whole server: `SwapCatalog`
compares the server's `Threads_connected` with the sessions that the Performance Schema lists,
the session drain waits for a quiet interval of the account, and one test lowers the global
`max_allowed_packet`. A test could therefore fail through what another process did at that
moment, whatever the mutation, and its mutant counted as killed. The two final runs of
2026-11-23 differed in 101 mutants that one run killed and the other did not, 100 of them
through `DatabaseExchangeTest`: the killing run failed on the session list (`performance_schema`,
14 mutants), a dependency or grant refusal (17), a reviewed plan that changed or kept blockers
(20), a table definition or identity that changed after the review (7), the exchange's check of
the reviewed database (5), `database_exchange_changed` (4) and other assertions (34). Three CI
runs of the same code on 2026-11-26, on runners of usual speed, differed in 127. So the scores of
that time, and the floors set from them, were an upper bound.

Now `BFR_TEST_MYSQL_HOSTS` names one server per Infection thread, as `host:port` separated by
spaces, and `composer mutation:database` runs the gate through `bin/database-servers.sh`, which
runs as many threads as it names and refuses a thread count of its own. Infection numbers its
threads from 1 and gives each mutant process the number of its thread in `TEST_TOKEN`, and a
thread starts its next process only when the last one has ended. The gate's bootstrap
(`tests/Mutation/database/bootstrap.php`, `tests/Support/DatabaseServers.php`) points
`BFR_TEST_MYSQL_HOST`, through which the database suite connects, at the server of the process's
thread, for the process and for the programs it starts. Before any test it ends every other
session on that server and sets `max_allowed_packet` back to the default: a process that
Infection stopped at its timeout can leave behind sessions of the programs it started, which
outlive it, and the lowered limit of the test it was in. A test that PHPUnit runs in a process of
its own uses the same server and clears nothing, as its mutant process still holds its sessions.
A process whose thread has no server reaches none: its tests skip, and the line that it leaves in
its report fails the gate (`bin/mutation-gate.sh`), so nothing falls back to a shared server.
Infection's initial test run, which runs alone and without `TEST_TOKEN`, uses the first server,
and the plain database suite reads only `BFR_TEST_MYSQL_HOST`, as before.

`bin/check-database-servers.php` checks the servers before the gate: every one answers, no two
are one server (`server_uuid`), all run the version of the first, and their Performance Schema
is on. It then clears the first server as a mutant process clears its own, because the initial
test run has no such process: a gate that was stopped while a test had lowered
`max_allowed_packet` would otherwise fail the next one's initial run. After the gate, a failed
one too, it checks that every server ran through it without a restart (`Uptime`, held to the
time at which that server's own question began, `DatabaseServers::asked()`: the uptime is read
after that moment, and the time after the whole answer could be later than it by what the
questions about the Performance Schema took), which would have failed or skipped the tests on
it and reset its counters,
and that its Performance Schema could instrument every thread: a server out of thread instances
leaves connections out of `performance_schema.processlist` while `Threads_connected` counts
them, and the exchange's session check (`SwapCatalog::complete()`) then fails whatever the
mutation. Both counters start at zero with the server, so the check asks the gate's own servers,
and `FLUSH STATUS` would reset them; no test runs it. Each failed check fails the gate. In CI,
`database-mutation.yml` starts four services of the MySQL image of the database job in `ci.yml`,
by digest, each with its data on tmpfs, and `DatabaseServersTest` checks that the services and
the list agree.

Measured so on 2026-11-26 with `main` at `932d979`, whose code under mutation and whose tests
are those of `e40ab18`: PHP 8.3.37 with ext-zstd and pcov, three threads on three MySQL 8.4.11
servers, the tests' temporary files on tmpfs, and a machine that other work loaded to a load
average of 5 to 15. All 4,081 mutant processes reported in and passed, and no server restarted
or lost a thread. The gate killed 3,444 mutants, timed out 8 and let 629 escape: 80.69 % and
84.59 % covered, where CI's three runs of the same code on one shared server that day scored
81.58 % to 81.86 % and 85.52 % to 85.81 %, letting 579 to 591 escape. Between them those three
runs let 630 mutants escape, 506 of them in all three. The run with a server per process let
escape all of the 630 but two, and one more:

- `TableImporter.php:142` (MethodCallRemoval) is killed by the test of a batch beyond
  `max_allowed_packet`, which the gate runs again.
- `WordPressState.php:124` (ConcatOperandRemoval) was killed by
  `test_killing_the_worker_on_either_side_of_rename_resumes_from_the_physical_witness`, whose
  worker, a program of its own that runs the unmutated code, did not reach its `RENAME` within
  the test's 30 seconds. Of the 2,079 processes that ran this test it failed in this one. Since
  then the test follows what its worker says it does, and gives up only when the worker says
  nothing for a minute, or after four minutes in all.
- `DatabaseReview.php:136` (DecrementInteger: the review reads 10,000 tables instead of 10,001,
  so it never sees more than the limit) escaped, which all three shared runs had killed; no test
  reaches 10,000 tables.

So each run on the shared server had killed 40 to 52 mutants that its tests let escape, and the
80.67 % and 84.56 % over the mutants that all three runs of 2026-11-23 killed came within 0.03
points of the scores of the tests alone. A second run of the 423 mutants of `SwapCatalog`,
`WriteBarrier` and `SessionDrain`, with the tests' files on ext4 and the machine at a load of 2
to 5, came out as the full run for every one of them; on these files the runs with a server per
process let escape exactly the mutants that at least one of CI's three runs let escape. On one
shared server, with the same timeout of 600 s and `main`'s code, the same 423 mutants came out
with 3 kills more (82.98 % against 82.27 %): `SwapCatalog.php:70` and `:118` and
`WriteBarrier.php:42`, which two of CI's three runs had let escape. Two runs of the same code
differed only where a test kept a deadline of its own that a heavily loaded machine can miss,
as the worker's 30 seconds above, in one process of 4,081 there. The floors stay at the whole
numbers below, 80 % and 84 %, but now below what the tests kill, not below an upper bound.

Infection gives each mutant a timeout of five seconds plus five times what its covering test
classes took in the initial run, at most the configured timeout; a mutant that runs into it
counts as killed. It skips a mutant without running it when the quickest test class that covers
it took at least the configured timeout in the initial run, which collects coverage and is
slower. With 30 s that left all 255 mutants of `Restore\SnapshotBrowser` unmeasured: its tests
take about 45 s with coverage and 6 s without. The file restore gate now allows 120 s and the
apply gate 60 s, and no gate skipped a mutant on 2026-11-23.

The database gate allowed 60 s until 2026-11-26, and there the limit, not the tests, set the
timeout of 3,863 of its 4,081 tested mutants: `DatabaseExchangeTest`, which covers most of them,
takes about 31 s with coverage on a runner, and five times that is far above 60 s. So a run on a
loaded machine timed out mutants that the tests let escape. On 2026-11-20 a run during other
test runs counted 530 timeouts instead of 8; CI's runs of `662c8b1` and `06a00d4` counted 414
and 390 and took 3 h 21 min and 3 h 18 min, where the runs with 9 to 11 timeouts took 1 h 51 min
to 2 h 25 min. Of the 390, 277 were mutants that all three runs of the same code on runners of
usual speed let escape, and on `662c8b1` 218 mutants escaped instead of 572: its 90.30 % and
94.66 % measured the runner, not the tests. On a machine twice as slow as a runner, where the
exchange's class took 65 s with coverage, Infection skipped 1,297 mutants without running them,
as their quickest covering class took longer than the limit; a skipped mutant leaves the scores
altogether. Since 2026-11-26 the database gate allows 600 s, above five times the covering
classes of every mutant even on a runner at half its usual speed (about 260 s): the timeout of
each mutant follows the time that its tests took on the machine that runs them, and a slower
machine gives them more time. In the run with a server per process above, at a load of 5 to 15,
the initial run took 162 s and the exchange's class 89.5 s, so the timeouts went up to 489 s;
the 8 mutants that timed out are the ones that loop for good (`WriteBarrier` 5, `SqlLexer` 2,
`DatabaseChanges` 1), and of the 4,068 other processes whose covering classes are known none
used more than 31 % of its timeout. Of the 629 escaped mutants 333 had run longer than 60 s
there. Under a CPU quota of 40 % for the gate and its servers, which slowed the initial run 1.5
times and the mutant processes 3.5 times, the 423 mutants of `SwapCatalog`, `WriteBarrier` and
`SessionDrain` came out as in the full run, every one of them, in 2 h 1 min instead of 42 min:
the longest escaped process ran 364 s of its 450, where it had run 105 s.

Mutation testing is a merge gate for measured code
([ADR 0024](adr/0024-governance-and-quality-assurance.md), point 3), so such a score must not
pass a floor. When more than 5 % of the mutant processes timed out, `bin/mutation-gate.sh`
therefore computes the scores again with every timed-out mutant counted as not detected, and
otherwise as Infection 0.35.10 does: the mutants killed by the tests or by static analysis, the
errored ones and the syntax errors, over all mutants less the skipped and ignored ones, and for
the covered code MSI less those not covered as well, rounded half up to hundredths. It lets the
run count only if that lower bound meets both floors too, `minMsi` and `minCoveredMsi` of the
configuration or `--min-msi` and `--min-covered-msi`, and says so in a notice with both bounds;
otherwise it fails the gate, as the score cannot be trusted on that machine, and the gate has to
run again on a faster one. It reads the floors before Infection starts and fails when it cannot.
It reads the configuration as JSON once JSON5's comments are taken out, and a floor counts as
read only when it is a number with at most two decimals whose name is set once: `8e1`, which is
80 to Infection, is read as 80 and not as 8, and a floor that is set twice, on two lines or on
one, is refused, as is a configuration that is not JSON apart from its comments.
Up to 5 % Infection's verdict stands: healthy runs of the six gates, locally and in CI, timed
out 0.1 % to 1.8 % of their mutant processes, among them mutants that loop for good, whose
timeout is a detection, and on such runs the lower bound lies below the floors of the ZIP and
core gates (81.61 % against 83 %, 88.50 % against 89 %). The slow run of `662c8b1` timed out
10.1 %, and its bounds, 80.62 % to 90.30 % and 84.51 % to 94.66 % covered, meet the database
gate's floors of 80 % and 84 %: it would have counted on the mutants that its tests killed. On
the last runs of the six gates, locally and in CI on `662c8b1`, the script's arithmetic gave
Infection's scores to the hundredth. One mutant of the ZIP writer writes its checkpoint files
into the working directory, and so do mutants of the file restore gate; delete `.head`, `.names`
and `.state` there after a local run.

A skipped mutant lifts a score as well, and since 2026-11-26 the script holds a run with one to
the same bound: Infection leaves out of both scores a mutant whose quickest covering class took
at least the configured timeout in the initial run, and one that ran into a timeout which its
covering classes' time already reached. Healthy runs of the six gates skip none. With the
database gate's former 60 s on a machine twice as slow as a runner, at the load of that evening,
the 423 mutants of `SwapCatalog`, `WriteBarrier` and `SessionDrain` came out so, where the run
with servers of their own and 600 s kills 82.27 % and 84.47 % covered with 5 timeouts:

| Run | Servers | Killed | Escaped | Timed out | Skipped | MSI | Covered MSI | Bound of the script |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| 60 s | one per process | 280 | 1 | 0 | 131 | 95.89 % | 99.64 % | 66.19 %, 67.96 %: fails |
| 60 s, `main` | one shared | 348 | 8 | 22 | 34 | 95.12 % | 97.88 % | 82.27 %, 84.47 %: counts |

The first run did not time out a single mutant, so the 5 % rule alone would have passed its
95.89 %. When a run has a skipped mutant, the script therefore computes the lower bound with the
skipped mutants counted as tested and not detected, beside the timed-out ones beyond 5 %, and
the run counts only if that bound meets both floors too. Separate servers did not remove these
timeouts and skips, nor reliably reduce them: which mutants a fixed limit times out or skips
follows the speed of the machine. The exchange's class took 69.0 s in the first run's initial
run and 58.3 s in the second's, so the first skipped 94 mutants without running them and 37
after they ran into the limit, and the second none without running them and 34 after it.

The escaped mutants by class with `main` at `e40ab18`, the work of a later package:

- Core: `Database\Restore\CreateStatement` 77, `Database\Restore\TableFile` 63,
  `Engine\Forget\ForgetRun` 35, `Database\Restore\Manifest` 24, `Database\Restore\Session` 23,
  `Format\Index\IndexSet` 22, `Engine\Forget\Forget` 20, `Crypto\Scrypt` 16,
  `Format\ZstdFrame` 14, `Format\Index\IndexFile` 13 and 53 in fifteen other classes.
- Planner, with `main` at `177d10d` and the tests of 2026-11-30: `ApplyPlan` 21, `SiteLayout` 1,
  and 2 of `ApplyPlan` that no test covers. The pull request that added those tests names each
  with the reason why no test can kill it, or with what a test would need.
- File restore, with `main` at `8b77cfd` and the tests of 2026-12-01: `FileMaintenance` 51,
  `FileChange` 37, `Staging` 21, `DiskFilePlan` 20, `DirectorySpellings` 10, `KeptList` 10,
  `LiveSpellings` 9, `SnapshotBrowser` 9, `ApplyManifest` 8, `FileVerification` 7,
  `ChunkDigest` 5, `FileSpace` 3, `StagedRestore` 2; no test covers 59 more, 31 of them in
  `FileMaintenance`, 23 in `FileChange`, `DiskFilePlan`, `ApplyManifest` and `ChunkDigest`, and
  5 in `DirectorySpellings` and `SnapshotBrowser`. The pull requests that added the tests of
  2026-11-30 and 2026-12-01 name each mutant of their classes that is left with the reason why
  no test can kill it, or with what a test would need; `FileMaintenance` is the work of a later
  package.
- File apply jobs, with `main` at `3651682` and the tests of `tests/Unit/Jobs/Apply`
  (2026-11-27): `FileChanges` 40, `FilePlans` 22, `PlanBuild` 18, `ApplyJournal` 5. The pull
  request that added those tests names each with the reason why no test can kill it, or with
  what a test would need.
- ZIP downloads, with `main` at `8b77cfd` and `Storage\Files` (2026-12-01): `ZipWriter` 87,
  `ZipRecords` 29, `Files` 8, `Crc32` 1; no test covers 29 more, 15 of `ZipWriter` and 14 of
  `Files`. The one of `Crc32` is equivalent: a 33rd row of the matrix in `Crc32::power()`, which
  no 32-bit vector reads. The pull request that brought `Files` into the gate names each of its
  22 with the reason why no test can kill it.
- Database, with one server per process (2026-11-26, the same code): `Jobs\Apply\DatabaseChanges`
  100, `Jobs\Apply\DatabaseGeneration` 54, `Jobs\Apply\DatabaseReview` 47, and in
  `Database\Restore` `CreateStatement` 67, `SwapCatalog` 46, `RehearsalReport` 40,
  `TableExchange` 36, `Manifest` 34, `OwnedTables` 33, `TableFile` 33, `WordPressState` 29,
  `Ledger` 26, `TableImporter` 18, `WriteBarrier` 16, `ExchangePlan` 12, `InsertStatement` 10,
  `Session` 10, `SqlLexer` 7, `MysqliConnection` 6, `PluginList` 2, `SessionDrain` 2,
  `SerializedValue` 1: 629, where the run of 2026-11-23 on one shared server let 567 escape.

The core job runs with ext-zstd since 2026-11-22, so the native decompression of format 2 is
mutated and tested too. With it, 78 mutants of `Format\Compression` were covered on 2026-11-22
and 44 of them escaped, and the covered MSI of the core fell from 91.21 % (4,210 covered
mutants, the CI run of `acaecdc`) to 90.39 % (4,285), both under Infection's wrapper. Since the
tests of #52, 105 of its mutants are covered and 5 escape. The run took 40 minutes on a runner
on 2026-11-23. The core and the four restore gates run on every push to `main`, and on every
pull request that changes a file their result can depend on (`.github/actions/mutation-scope`):
for the core anything under `src/Crypto`, `src/Format`, `src/Engine`, `src/Support`,
`src/Exception`, `src/Backend`, `src/Storage`, `src/Secrets`, `src/Database`, `src/Restore`,
`src/Jobs` (whose classes every mutant process loads first) or `tests/`, or one of
`infection.json5.dist`, `composer.json`, `composer.lock`, `phpunit.xml.dist`,
`bin/install-test-tools.sh`, `bin/mutation-gate.sh`, the actions `mutation-scope` and
`mutation-tmpdir` and `.github/workflows/ci.yml`; for the restore gates anything under `src/` or
`tests/`, their configurations and the same tool files. The list is wider than the mutated code
on purpose, and `tests/Unit/Tooling/MutationJobScopeTest.php` checks that it holds every file
that the job's steps, gates, PHPUnit configurations and preloaded classes name. On any other
pull request a job says in a notice that it skipped the run, and ends green, so that it can stay
a required check. When the job cannot list the files of a pull request, or cannot match them
against the list, it runs. Each job checks for a nonempty report and uploads its logs.

The database gate needs one server per thread and takes longer than a pull request should
wait: on a runner with three threads on one server it took 1 h 51 min to 2 h 25 min on
2026-11-26, and 3 h 18 min on a slow one; on the machine of the measurement above, three threads
on three servers took 4 h 14 min. In CI it runs four threads on four servers: 2 h 13 min on
2026-12-02 with 5,052 mutants, and since the database exchange runs in a request of its own
(5,395 mutants, and tests that take longer) about 4 h 10 min, 4 h 56 min on a slow runner. The
gate's step has a limit of 340 minutes and the job one of 350, as GitHub ends a job after 360:
the step's limit fails the step and lets the steps after it print the summary and upload the
logs, where the job's limit would cancel them with it. A run that ends at a limit has measured
nothing and is run again. It runs in
`database-mutation.yml` on every push to `main`, on pull requests that change `src/`, `tests/`
or a file the job reads (its configuration, `phpunit.xml.dist`, the scripts it runs, Composer's
files and the workflow; the same test checks that list), and on request. It is not a required
check of a pull request; the release gate requires a successful run for the release commit (§7).

The [built-in fuzzer](adr/0028-built-in-fuzzer.md) exercises 29 parsers. It covers
repository metadata, pack framing and decryption, REST listings, persisted listings and
chunks, Go quoting, timestamps, durations and IDs. Restore targets cover selections,
snapshot paths, manifest locators, site manifests, SQL dump schemas, rows and manifests,
and the serialized values, roles and active plugins that a database exchange reads from the
backup. The unit suite runs 2,000 deterministic inputs per target. The nightly
workflow runs each target for two minutes. It saves each finding with a replay command
so that a reproducible input can be added to `tests/Fixtures/fuzz/<target>/`. The job's name
states the seconds per target, and a run seeds the fuzzer with its run ID, so re-running a
run that found a crash finds it again. The release gate requires a run of at least 120
seconds per target for the release commit, and no run of that commit with a finding (§7).

### 5.7 Live smoke tests

The private smoke workflow runs on Monday at 04:43 UTC and on manual dispatch from
`main`. Its first job starts two disposable TLS rest-server 0.14.0 instances with
`--private-repos` and self-signed certificates, one with append-only access. Using the
plugin's core it creates a backup under a lock, checks v2 listing sizes and ranged pack
bytes, restores the canary and compares its contents. It confirms that deleting its own
snapshot fails on the append-only server. A second append-only run verifies earlier
test snapshots can remain in place. These checks have passed locally; the workflow had not run
yet on 2026-11-22.

The hosted job runs only after the local job passes and the operator enables
`BFR_LIVE_SMOKE_ENABLED` as a repository variable. Configure the protected
`live-smoke` environment with the `BFR_LIVE_REPOSITORIES` secret. Each provider needs
a pair of dedicated, initialized repositories and the expected authenticated repository
IDs. The job removes only objects it created in the normal fixture and leaves the
append-only history in place. The release gate requires a run for the release commit whose
hosted job succeeded, not skipped (§7): dispatch the workflow on `main` before tagging. On
2026-11-20 the same hosted command passed directly on the owner's normal and append-only
BorgBase fixtures, in a manual run that no workflow recorded. [Operator setup](../tests/Live/README.md) · [Server evidence](adr/0025-repository-servers.md)

### 5.8 Checks on the package

`bin/build-package.sh` builds what would ship into `build/backups-for-restic/`: the files
that Git tracks, without the paths in `.distignore`, with the modes 0644 and 0755. A file
that Git does not track cannot reach the package. Two CI jobs work on that directory.

**Plugin Check.** The scanner of the WordPress.org review team runs through WP-CLI in a test
site of `bin/test-site.sh` (`.github/actions/check-package`), with the package installed as a
copy. Every part is pinned and checked: WordPress 7.1.5 by the checksum in `bin/test-site.sh`,
WP-CLI 2.12.0 by the checksum in `bin/install-test-tools.sh`, and Plugin Check 2.2.0 by a
digest of its 3,039 files, recorded after comparing each with the checksums that WordPress.org
publishes for that version. Until 2026-11-22 the job used `wordpress/plugin-check-action`,
which installs the latest `@wordpress/env` from npm and the latest WordPress and Plugin Check,
unverified. A new version of each is a reviewed change now, as for restic. On 2026-12-08,
2.2.0 was still the newest version of Plugin Check.

The job runs the scanner three times, and `report.py` beside the action reads each result:

- **With nothing set aside**, as Plugin Check runs by default: every file of the package and
  every check, 37 of them in five categories in 2.2.0, the five runtime checks included. Each
  finding has a type, `ERROR` or `WARNING`, and a severity, which is 5 unless its check sets
  another.
- **As WordPress.org runs it on a submitted ZIP**, with the command line of
  `Plugin_Scan::run_plugin_check()` in `jobs/class-plugin-scan.php` of the plugin directory
  (WordPress.org's meta repository, `sites/trunk/wordpress.org/public_html/wp-content/plugins/plugin-directory`,
  read at r15761 of 2026-12-04). It runs the checks of the `plugin_repo` category without the
  `prefixing` one, with `--error-severity=7 --warning-severity=6
  --include-low-severity-errors`. An error of severity 7 or more stays an `ERROR`, and one of
  them refuses the upload (`Upload_Handler::process_upload()` in
  `shortcodes/class-upload-handler.php`). An error below 7 comes as `ERROR_LOW_SEVERITY`,
  which the submission's results show as "ERROR*" with the note that it may be a false
  positive and will be checked by a reviewer. Warnings below 6 are dropped, and so are the
  codes `readme_parser_warnings_*`. The job fails on an `ERROR`.
- **With the annotations switched off**, with the options of the first scan, on a copy of the
  package that `bin/copy-without-annotations.php` makes. PHP_CodeSniffer, which runs Plugin
  Check's static checks, honours `phpcs:` annotations in comments, and so does WordPress.org's
  scan: nothing in Plugin Check 2.2.0 or in the plugin directory's code turns them off. The
  script reads each PHP file with PHP's tokenizer and changes one byte of every marker in a
  comment, `phpcs:` into `phpcs-` and `@codingStandards` into `-codingStandards`, which covers
  every form that PHP_CodeSniffer 3.13.6 (the version in Plugin Check 2.2.0) reads: `ignore`,
  `disable`, `enable`, `ignoreFile` and `set`, and the older `@codingStandardsIgnoreLine`,
  `IgnoreStart`, `IgnoreEnd`, `IgnoreFile` and `ChangeSetting`. The package holds three of
  them: 83 `phpcs:ignore`, 6 `phpcs:disable` and 5 `phpcs:enable`, in 38 files. Strings,
  heredocs and text outside the PHP tags stay, as PHP_CodeSniffer reads no annotation there;
  every line keeps its length, so every finding keeps its place. The script fails where the
  package holds no annotation, and its `--check` checks the copy without trusting the copy it
  made: the same files and folders, each of the same size and with as many lines, the same
  code, comments that differ only in those bytes, and no marker left in a comment or, for an
  ignored file, in the first two lines, where PHP_CodeSniffer reads it even outside a comment.
  `CopyWithoutAnnotationsTest` runs the repository's PHP_CodeSniffer, also 3.13.6, on a
  package with every form in each kind of comment and on its copy.

The first two scans must report exactly the findings in `findings.txt` beside the action: one
line per file and code, with the number of times that the scanner reports that code in that
file, and no line numbers. A finding that the list does not name fails the job, and so do a
different number and a line that the scanner no longer reports. The scan of the copy must
report every finding of the first scan at the same place, or the copy differs in more than its
annotations; what it reports beyond them is what the annotations hide, and that must be
exactly what `annotated.txt` beside the action lists, one line per file, code, type and
severity, with a number. Output that does not read as Plugin Check's results fails as well: a
check that did not run must not pass. `tests/Unit/Tooling/PluginCheckReportTest.php` runs
`report.py` on each case, and `PluginCheckStepTest` runs the scripts of the three steps and
checks their command lines.

WordPress.org ends its scan after 45 seconds (`timeout -k 15s 45s`). Plugin Check prints its
results only once every check has run (`Plugin_Check_Command::check()`), so a scan that takes
longer prints nothing: the upload then passes, and its results list no finding at all. The
job sets no such limit, since its runners are not WordPress.org's machine; it prints how long
the scan took. Locally the command took 41.9 s on the package of 2026-12-08 before
`Support\Utf8` (below) and 36.0 s after it. WordPress.org runs the checks that use PHPCS in
one pass since r15320 (2026-10-13, `plugin-check/class-batched-check.php`), where Plugin
Check alone runs PHPCS once for each of them.

The first run, with Plugin Check 2.2.0 on 2026-11-10, reported 63 errors and 2 warnings. Two
findings were fixed in the plugin. `readme.txt` said `Stable tag: trunk`; it now names the
version of the plugin header, and the scanner reports it when the two differ. And the
`ABSPATH` guard of `WordPress\Container` stood after 39 imports, where the scanner does not
look for it; it stands before the imports now. Until 2026-12-08 the workflow then ignored
twelve codes of `WordPress.WP.AlternativeFunctions`, and it left `src/Support/GoQuote.php` and
`src/Backup/ExcludePattern.php` out of the scan. There the scanner reported `mb_chr()` and
`mb_ord()` as functions that need WordPress 7.1 (`wp_function_not_compatible_with_requires_wp`):
WordPress 7.1 defines both in `wp-includes/compat.php` where mbstring is missing, so the
check's list dates them to 7.1.0, after the plugin's `Requires at least: 6.7`.
`Support\Utf8` now does what the two functions did for UTF-8, and `Utf8Test` compares it
with mbstring for every code point and for invalid input. A `function_exists()` guard would
have let the check pass too, but it would have guarded nothing: mbstring stays a requirement
of the plugin (`readme.txt`, the Doctor), and 17 other calls of four of its functions
(`mb_check_encoding()`, `mb_convert_case()`, `mb_convert_encoding()`, `mb_strcut()`) have no
WordPress stand-in. `Support\Utf8` is there so that no finding of that code is left for a
reviewer to ask about, not so that the plugin runs without the extension.

On 2026-12-08 the scan with nothing set aside reported 182 findings in 43 files, all errors
of severity 5, all of `WordPress.WP.AlternativeFunctions`, all in the WordPress-free core, and
none in `src/WordPress`, `src/Plugin.php` or the files at the top of the package. WordPress.org's
scan reported the same 182 as `ERROR_LOW_SEVERITY`: it would not refuse the package, and the
reviewers will see each of them.

| Code (`WordPress.WP.AlternativeFunctions.`) | Findings |
| --- | ---: |
| `file_system_operations_fclose` | 44 |
| `unlink_unlink` | 26 |
| `file_system_operations_fopen` | 25 |
| `file_system_operations_mkdir` | 18 |
| `file_system_operations_chmod` | 15 |
| `rename_rename` | 13 |
| `file_system_operations_fread` | 9 |
| `file_system_operations_fwrite` | 8 |
| `parse_url_parse_url` | 8 |
| `file_system_operations_is_writable` | 6 |
| `file_system_operations_rmdir` | 6 |
| `file_system_operations_touch` | 4 |

They stay, in the groups of `findings.txt`. The core must not call WordPress
([ADR 0029](adr/0029-wordpress-free-core.md)), and `phpcs.xml.dist` exempts the same
namespaces from the same sniff and keeps it for `src/WordPress` and `src/Plugin.php` (§3).
Beyond that rule, WordPress's alternatives do not do what the code needs:

- **Streams**: `fopen()`, `fread()`, `fwrite()` and `fclose()`, 86 findings in 24 files. The
  engine works on open files: it locks them with `flock()`, makes a write durable with
  `fflush()` and `fsync()` before it renames the file into place, reads ranges of pack and
  index files, and streams data through hashes, ciphers and the ZIP writer. WP_Filesystem has
  no handle: `get_contents()` and `put_contents()` read and write whole files, with neither a
  lock nor `fsync()`.
- **Replacement in one step**: `rename()`, 13 findings in 11 files. A durable write ends with
  a `rename()` over the old file, which replaces it at once. `WP_Filesystem_Direct::move()`
  deletes an existing destination first and falls back to a copy and a deletion where
  `rename()` fails (WordPress 7.1.5): a crash in between leaves neither file.
- **Removal, folders, modes, times and checks**: `unlink()`, `rmdir()`, `mkdir()`, `chmod()`,
  `touch()` and `is_writable()`, 75 findings in 30 files. WP_Filesystem has a method for each,
  and ADR 0029 alone rules them out. Its `mkdir()` would also create a folder with PHP's
  default mode and narrow the mode afterwards, where the engine creates its private folders
  with mode 0700 in one call.
- **URLs**: `parse_url()`, 8 findings in 4 files. `wp_parse_url()` exists to give
  `parse_url()` the same results on PHP before 5.4.7; the plugin requires PHP 8.3.

**Annotations.** The package holds 94 annotations of PHP_CodeSniffer: 83 `phpcs:ignore`, 6
`phpcs:disable` and 5 `phpcs:enable`. Each `ignore` and `disable` names the codes that it
hides and gives its reason where it stands. On 2026-12-08, 27 of these 89, in 17 files, hid
68 findings of Plugin Check, which `annotated.txt` lists. The other 62 hide findings that only
the project's own PHPCS run reports: 57 of `WordPress.PHP.NoSilencedErrors`, and 5 of
`WordPress.WP.CronInterval` (the five-minute heartbeat, [ADR 0011](adr/0011-scheduling.md)),
`file_get_contents()` on two local files, and `base64_decode()` and `base64_encode()` for
restic's keys and salts. One more, on a `throw` in `Exception\ValidationFailed`, hid nothing
in either run and was removed on 2026-12-08.

Without its annotation, WordPress.org's scan of a submission would refuse the upload for one
of the 68 findings, show 34 to the reviewers as "ERROR*", and leave out the 33 warnings: 28 of
severity 5, and the 5 of `PrefixAllGlobals`, whose check it does not run. WordPress.org's
command on the copy without annotations reported exactly that.

| Code | Type, severity | Findings | WordPress.org without the annotation | Where |
| --- | --- | ---: | --- | --- |
| `WordPress.Security.EscapeOutput.OutputNotEscaped` | error, 5 | 13 | ERROR* | `uninstall.php` |
| `WordPress.Security.NonceVerification.Recommended` | warning, 5 | 9 | left out | `WordPress\AdminPage`, `Container`, `Cron`, `FileMaintenanceGate` |
| `WordPress.Security.NonceVerification.Missing` | warning, 5 | 8 | left out | `WordPress\Container`, `Downloads`, `FileMaintenanceGate` |
| `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound` | warning, 6 | 5 | not run | `WordPress\Cron`, `PasswordConfirmation`, `WpExposureCheck` |
| `WordPress.Security.EscapeOutput.ExceptionNotEscaped` | error, 5 | 4 | ERROR* | `Exception\PluginException`, `Jobs\Apply\DatabaseReview` |
| `WordPress.Security.ValidatedSanitizedInput.InputNotSanitized` | warning, 5 | 4 | left out | `WordPress\Cron`, `Downloads`, `WpExposureCheck` |
| `WordPress.WP.AlternativeFunctions.curl_curl_setopt` | error, 5 | 4 | ERROR* | `WordPress\WpHttpClient` |
| `WordPress.WP.AlternativeFunctions.file_system_operations_fclose` | error, 5 | 4 | ERROR* | `WordPress\CliCommand`, `Downloads` |
| `WordPress.WP.AlternativeFunctions.parse_url_parse_url` | error, 5 | 4 | ERROR* | `WordPress\FileMaintenanceGate` |
| `WordPress.PHP.DevelopmentFunctions.error_log_var_export` | warning, 5 | 3 | left out | `Restore\FileMaintenance` |
| `WordPress.DB.PreparedSQL.NotPrepared` | error, 5 | 2 | ERROR* | `WordPress\WpOptions`, `WpdbConnection` |
| `WordPress.WP.AlternativeFunctions.file_system_operations_chgrp` | error, 5 | 2 | ERROR* | `Restore\FileChange` |
| `PluginCheck.Security.DirectDB.UnescapedDBParameter` | error, 5 | 1 | ERROR* | `WordPress\WpdbConnection` |
| `Squiz.PHP.DiscouragedFunctions.Discouraged` | warning, 5 | 1 | left out | `WordPress\Cron` |
| `WordPress.DB.DirectDatabaseQuery.DirectQuery` | warning, 5 | 1 | left out | `WordPress\WpOptions` |
| `WordPress.DB.RestrictedFunctions.mysql_mysqli_init` | error, 7 | 1 | refused | `WordPress\WpdbConnection` |
| `WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler` | warning, 5 | 1 | left out | `Format\Compression` |
| `WordPress.Security.ValidatedSanitizedInput.MissingUnslash` | warning, 5 | 1 | left out | `WordPress\Cron` |

The reasons, by group:

- **The database dump's own connection**: `mysqli_init()` in `WordPress\WpdbConnection`, the
  finding of severity 7. The dump reads each table of a tick in one `READ ONLY` transaction, so
  that InnoDB serves the whole table from one snapshot ([ADR 0021](adr/0021-database-streaming.md)).
  `$wpdb`'s connection cannot hold that transaction: WordPress and other plugins share it in the
  same request, and their queries would run inside it. The dump's connection uses the settings
  that `$wpdb` connected with, and the dump uses it only once checks show that it reaches the
  same server and database, encrypted where `$wpdb`'s connection is; otherwise it reads through
  `$wpdb`, without snapshots.
- **Queries that `prepare()` does not build**: `WordPress\WpdbConnection` passes to `$wpdb` the
  SQL of the dump code in `Database\Dump`, which belongs to the WordPress-free core and cannot
  call `prepare()`; that code quotes identifiers, hex-encodes string literals and validates
  every numeric seek key. `WordPress\WpOptions` inserts an option with a duplicate-key clause
  that leaves an existing row unchanged, where `add_option()` would update it. It prepares the
  statement into a variable and checks it for null before `query()`, as PHPStan requires, and
  the scanner does not follow the variable.
- **Escaping**: `uninstall.php` stops a deletion with `wp_die()` and a text that a closure
  escapes for where it is shown: `esc_html()` for an HTML page, and only stripped tags for the
  Plugins page, which deletes by AJAX and escapes the answer itself, and for WP-CLI, which
  prints it as text. With `esc_html()` for all of them, apostrophes showed there as `&#039;`
  until 2026-11-30.
  The two exceptions, in `Exception\PluginException` and `Jobs\Apply\DatabaseReview`, carry
  constant messages and are never output; both are in the core, which cannot call
  `esc_html()`.
- **Request data without a nonce or a sanitizer**: the choice of the visible tab, which only
  reads (`WordPress\AdminPage`); the download, whose single-use token is bound to the exact
  subject, which a sanitizer would change (`WordPress\Downloads`); the maintenance gate's
  reading of a request in early boot, which checks a token of its own and the exact route,
  while WordPress verifies the REST nonce at the route (`WordPress\Container`,
  `FileMaintenanceGate`); the key that the plugin's own requests to `wp-cron.php` carry, which
  the code only compares with the keys that it sent (`WordPress\Cron`); and the server's
  document root, which the code checks as a filesystem path (`WordPress\WpExposureCheck`).
- **WordPress's own hooks**: `cron_request`, so that what a site changes in the request with
  which `spawn_cron()` starts WP-Cron applies to the plugin's own start of WP-Cron for its next
  tick; `https_local_ssl_verify` on the plugin's three requests to the site itself (that start,
  the check that the site reaches its own `wp-cron.php`, and the probe of whether the web
  server serves the private directory), as WordPress applies it to its own; and
  `wp_login_failed`, fired as `wp_authenticate()` fires it, so that login limiters and
  security logs count a wrong password given to confirm a backup action. A prefix would make
  them other hooks.
- **Native functions that WordPress's own cannot replace here**: `curl_setopt()` in a
  callback of `http_api_curl`, whose purpose is to set cURL options, here to undo what an
  earlier callback may have set (`WordPress\WpHttpClient`); `fclose()` on native streams that
  the core hands over, which WP_Filesystem cannot stream or close (`WordPress\CliCommand`,
  `Downloads`); `parse_url()` in the maintenance gate, which WordPress runs from its
  `.maintenance` file before it loads `wp_parse_url()` (`WordPress\FileMaintenanceGate`); and
  `chgrp()` in `Restore\FileChange`, in the core, where a restored file takes the group of the
  live one before it is renamed into place.
- **Functions that the scanner discourages, used on purpose**: `var_export()` writes PHP
  literals into the `.maintenance` file, also for a path with quotes in it
  (`Restore\FileMaintenance`); `set_error_handler()` turns the warnings with which the zstd
  decoder reports invalid input into a format error (`Format\Compression`); and
  `set_time_limit()` gives a worker a bounded grace period to checkpoint and release its lock
  after the tick's budget (`WordPress\Cron`).

None of the 27 hides a finding that the code could avoid by simply doing what the sniff asks.
The closest are `WordPress\WpOptions`, whose statement could go from `prepare()` straight into
`query()` if PHPStan accepted the null that `prepare()` can return, and the probe's key in
`WordPress\Cron`, which the code compares exactly as it came: `wp_unslash()` would not change
it, but the annotation would stay for the nonce and the sanitizer. The two of `chgrp()` hide
findings of the kind that `findings.txt` lists for the rest of the core; they date from the
time when the workflow ignored twelve codes of the sniff, `chgrp` not among them, and the
project's PHPCS run, which leaves the sniff out for the core (§3), does not need them. A new
annotation that hides a finding of Plugin Check needs a reason of the same kind and a line in
`annotated.txt`, or the job fails. The FAQ in `readme.txt` explains direct filesystem access
for directory reviewers, and §7.2 holds the note on the remaining findings for the submission.

**Translation template.** `composer pot` builds the package and runs `wp i18n make-pot` on
it. The result, `languages/backups-for-restic.pot`, holds the strings of the PHP files and
of the admin script, 395 of them on 2026-11-10. The CI job uploads it as an artifact. It
fails when WP-CLI reports an error or a warning: WP-CLI warns, for example, about one
string with two different translator comments, which the first run found in
`WordPress\SiteHealth`. It also fails when one of three known strings is missing: a string
that only `admin.js` has, one that only `src/` has, and the translator comment of a
JavaScript string. They guard against a file that make-pot cannot parse, which it leaves
out without failing. The template is neither committed nor shipped: translate.wordpress.org
reads the strings from the released code and delivers the language packs, and a committed
copy would only go stale.

## 6. Continuous integration

| Workflow | Trigger | Jobs |
| --- | --- | --- |
| `ci.yml` | push to `main`, pull request | PHPCS and `node --check assets/js/admin.js`; ESLint for `assets/js` and the browser tests; PHPStan with the project's three rules; Plugin Check on the built package with the release rehearsal and the tests of the release gate, and the translation template built from the package (§5.8); on pull requests the check that the commits are signed off; unit tests on PHP 8.3, 8.4, 8.5 and 8.6 with CLI OPcache and JIT disabled, and twice more on PHP 8.3 with ext-zstd: with the version that setup-php provides and with 0.15.2, pinned and built from PECL, whose decoder copies its output once more ([ADR 0019](adr/0019-repository-format-and-chunker.md), As built 2026-12); each prints the version it loaded; the database suite against MySQL and MariaDB; the core mutation gate and the four restore gates (§5.6) |
| `conformance.yml` | push to `main` and pull requests that change `src/`, `tests/`, `bin/install-test-tools.sh`, `bin/bench.php`, `composer.lock` or the workflow; nightly; manual dispatch | oracle suite with the restic CLI and rest-server; the format 2 tests again with `ext-zstd`; benchmarks with gates |
| `database-mutation.yml` | push to `main`, pull requests that change `src/`, `tests/` or a file the job reads, manual dispatch | the database mutation gate against one MySQL server per thread (§5.6) |
| `fuzz.yml` | nightly, manual dispatch | fuzzing per parser, two minutes each unless the dispatch says otherwise; the job's name states the seconds; findings uploaded as an artifact |
| `integration.yml` | push to `main`, pull request, nightly, manual dispatch | three groups of jobs, each on a site of its own. **WordPress compatibility** runs 7.1.5, 7.0.9 and 6.7.12 on both PHP 8.3 and 8.5, with a 96 MiB job on 6.7.12. It also runs WordPress 7.1.5 on PHP 8.6 with 128 MiB. That job lints every packaged PHP file with all diagnostics enabled and fails on deprecations. Three combinations repeat the large fixture nightly and on request; their job names then end in "(acceptance size)". Records with `strace` and core dumps how the server's PHP processes ended, and fails when the PHP or WordPress log holds an entry from the plugin's files (§5.3). **WordPress memory**, a matrix of three sizes (500,000, 1,000,000 and 2,000,000 blobs) that runs with every trigger: `bin/bench-wordpress-memory.php` builds a repository history of that size, then drives a complete backup, check and prune job of the plugin, every tick in a new PHP process with `memory_limit=128M`, `max_execution_time=30`, `set_time_limit()` disabled and a full WordPress. The site is installed with `BFR_DISABLE_WP_CRON=1`, so that no request starts a tick that is not measured; the script refuses any other site. A size passes if no tick crashes, changes these limits or reserves more than 128 MiB, every job ends within 600 ticks and leaves no repository lock, a prune that succeeds deletes a pack, a check that succeeds finds no error, and `restic check --read-data` accepts the repository before and after. At 500,000 blobs all three jobs must succeed; at the larger sizes each must succeed or fail with `index_too_large`. The reports of every tick and the logs are uploaded as the artifact `wordpress-memory-<blobs>`, also when the job fails ([measurements](benchmarks/2026-11-12-job-memory.md)). **Admin page in a browser** runs the browser tests (§5.5) and the same log check. |
| `live-servers.yml` | weekly and manual dispatch on main, manual pre-release verification | disposable TLS rest-server pair and opt-in operator-configured repository pairs (§5.7) |
| `codeql.yml` | every push to `main`, admin script changes in pull requests, weekly, manual dispatch | CodeQL against the shipped JavaScript in `assets/js` |
| `deploy-wordpress-org.yml` | a pushed tag `vX.Y.Z`; a retry by re-running the tag's run, or by a dispatch on the tag | verification of the tag, the repository's protections and the test results of the tagged commit, the versions and changelogs, the package and Plugin Check (§7); the owner's approval; SVN deploy (`trunk`, `tags/x.y.z`, `assets/`); post-deploy diff; GitHub release notes, once the tag is shown to name the deployed commit |

**Runs on `main` never cancel each other.** Pull requests cancel their superseded runs, but a
push to `main` cancels neither the nightly runs nor the runs of the commit before it: the
concurrency group of a run on `main` is the run itself. Until 2026-11-22 a push could cancel
the nightly acceptance run and the release commit's own runs, and the release gate then
refused the release.

**A skip cannot turn a job green.** Every PHPUnit configuration fails a run that selected no
test (`failOnEmptyTestSuite`). After each PHPUnit run CI compares the skipped tests of its
JUnit log with a list in `tests/Skips` (`bin/check-skipped-tests.php`): the unit tests without
ext-zstd (`unit.txt`) and with it (`unit-zstd.txt`, for both of its versions), the database
suite on MySQL (`database-mysql.txt`, empty) and on MariaDB (`database-mariadb.txt`), the two
conformance jobs, and the integration suite (`integration.txt`, empty). A skip that is not listed fails the
job, and so does a listed test that ran or no longer exists. A class that skips in
`setUpBeforeClass()`, as the database and integration classes do without their server or site,
runs none of its tests and fails the job whatever the list says; PHPUnit's own
`failOnSkipped` counts only tests that skip one by one and would miss it. Change a list only
together with the test, and say why in the pull request.

**What is pinned.** Actions are pinned to commit SHAs. Composer is 2.11.2, checked by setup-php
against the SHA-256 of its PHAR; the PHAR's OpenPGP signature by Composer's release key
`161D FBE3 4288 9F01 DDAC 4E61 CBB3 D576 F2A0 946F` was checked when the pin was recorded. The
PHPStan PHAR is checked by Composer against the SHA-1 in `composer.json` and `composer.lock`,
the only checksum Composer offers for a package repository; its signature by PHPStan's release
key `CA7C 2C7A 30C8 E8E1 274A 8476 51C6 7305 FFC2 E5C0` was checked when it was recorded, and
the release asset equals the PHAR in PHPStan's repository at tag 2.3.5. The MySQL and MariaDB
service images are pinned by digest (MySQL 8.4.13, MariaDB 11.4.13). WordPress, WP-CLI, Plugin
Check, restic, rest-server and Infection are checked against checksums in the repository.
PyYAML, which the test of the release gates reads the workflows with, is pinned in
`tests/Release/requirements.txt` by version and by the SHA-256 digests that PyPI lists for the
files of the release; CI installs it with `pip --require-hashes --only-binary=:all:` into a
virtual environment, so only a wheel with one of those digests is installed and nothing is
built. Dependabot proposes updates of the actions, of the Composer and npm lock files and of
PyYAML every week; `package.json` names exact versions, so a new version of ESLint or of its
WordPress plugin is a change by hand, like a new PHPStan, Composer, image, Plugin Check or
restic. Not pinned: the runner image and the packages that jobs install with apt (Subversion,
strace, gdb, Apache, nginx), the Python of the runner image, the patch release of PHP that
setup-php installs, the patch release of Node.js 22, the browser that Playwright downloads for
its pinned version, and the CodeQL bundle that `github/codeql-action` selects. CI installs the
npm packages with `npm ci --ignore-scripts`, so only what the lock file names is installed and
no package runs a script while it is installed.

Whether Dependabot's security updates, which can replace a vulnerable package in a lock file,
are switched on is a setting of the repository that no file here records. The quality jobs use
read-only repository access. CodeQL publishes its analysis to code scanning. The release
workflow uses its protected environment for SVN and a separate write token for release notes.

Checks that must be green before a merge are listed in `.github/required-checks.txt`, as
GitHub names the jobs of a pull request: coding standards, ESLint, static analysis, Plugin
Check, the translation template, the sign-off check, the unit tests, the database suite on
MySQL and MariaDB, mutation testing (core and the four restore gates), and the WordPress
compatibility, memory and browser jobs of `integration.yml`; conformance when `Crypto`,
`Format`, `Backend` or `Engine` are touched. The ruleset on `main` of §7.1 requires that list,
and the release gate names every check of it that the ruleset does not require;
`tests/Release/test_release_gates.py` checks that every line names a job of `ci.yml` or
`integration.yml`. GitHub enforces this only through that ruleset: until the owner has created
it, these checks are advice, and the release workflow refuses to deploy. Conformance cannot be a required check,
because its path filter leaves a pull request without its result; the release gate requires it
for the release commit instead, as it does the database mutation gate, which runs only on some
pull requests. A `readme.txt` that names another version than the plugin header fails Plugin
Check, which is the consistency check planned earlier; the check for a stale template has no
subject, because the template is not committed.

The job "Commits are signed off" runs on pull requests. It fails when a commit between the
base and the head of the pull request, merge commits included, has no `Signed-off-by`
trailer with a value. Dependabot cannot sign off, so the job does not run on a pull request
that the account `dependabot[bot]` opened. GitHub sets that account; a name in a commit,
which anybody can write, exempts nothing. A commit that someone else pushes onto such a
pull request is not checked either; whoever merges sees it.

## 7. Release process (WordPress.org)

WordPress.org is the only place users obtain the plugin
([ADR 0017](adr/0017-distribution-via-wordpress-org.md)). Git tags are the source of truth
for code; the SVN repository on WordPress.org is the distribution artefact, written only by
CI.

The package builder produces the WordPress.org plugin tree. Run `bin/build-package.sh --zip`
for an installable archive. CI runs Plugin Check against the packaged files. Directory artwork
lives in `.wordpress-org/` and is excluded from the plugin ZIP. The owner approves the
listing artwork, signs the release tag and authorizes deployment to WordPress.org.

A pushed tag `vX.Y.Z` starts `deploy-wordpress-org.yml`; a release candidate such as
`v0.3.0-rc.1` starts nothing. Before the owner is asked to approve, its check job verifies,
with the copies of the scripts on `main`:

1. **The tag** (`bin/verify-release-tag.sh`): a stable version, annotated, its tag object
   named as the tag, on a commit that is on `main`, and signed by the key in the repository
   variable `RELEASE_SIGNING_PUBLIC_KEY`, whose primary fingerprint must be pinned in
   `.github/release-signing-key.txt` as committed on `main`. Replacing the variable alone
   therefore authorises no other key; a new key needs a reviewed pull request. A signature by a
   signing subkey of the pinned key counts; an expired or revoked key does not. The script
   reads GnuPG's status itself and requires `GOODSIG`: Git 2.56 on the runner accepts a
   signature whose key has expired since, which Git 2.53 refused.
2. **The protections** (`bin/check-release-gates.py protections`): an active ruleset on
   `main` that requires pull requests and every check of `.github/required-checks.txt` and
   blocks force pushes and deletion; an active tag ruleset that keeps the release tag from
   being moved or deleted; and the `wordpress-org` environment with the owner as its only
   required reviewer, self-review allowed, without administrator bypass, deploying only tags
   that match `v*`. The job's own token reads these: rulesets
   through the repository's metadata, the environment and its deployment policies with
   `actions: read`. GitHub answers 404 for an environment that does not exist, and creates
   it without protection on its first use; the check fails then too.
3. **The test results** (`bin/check-release-gates.py evidence`): for the exact commit on
   `main`, every run of `ci.yml`, `conformance.yml`, `integration.yml`,
   `database-mutation.yml`, `live-servers.yml`, `fuzz.yml` and `codeql.yml` ended in
   success, and among them are an integration run of the acceptance size, a live smoke whose
   hosted job succeeded, a fuzz run of at least 120 seconds per target and a CodeQL run;
   code scanning shows no open alert on `main`. A failed run is not outweighed by a later
   successful one: re-run the failed run if the failure was not caused by the commit. "For
   this commit" means the run's head commit and branch, its event and its repository; results
   of a commit do not age, so no time limit applies.
4. **Versions and changelogs** (`bin/prepare-wordpress-org.py --check-only`): the plugin
   header, `Stable tag`, `Plugin::VERSION`, the newest entry of `CHANGELOG.md` and of the
   readme's changelog name the release, and `CHANGELOG.md` has no unreleased entries left.
5. **The package**: built from the tagged commit, checked by Plugin Check.

The job lists every requirement that is not met. Then the deploy job waits for the owner's
approval of the protected environment, rebuilds the ZIP and compares its SHA-256 with the
archive that passed Plugin Check. The SVN transaction publishes the package and listing
together. Repeating a successful run verifies the existing tag. A different tag with a lower
version is refused. The notes job publishes the GitHub release only after the API shows that
the tag still names the tag object and the commit that were verified and deployed.

Before tagging, make sure the release commit has the results that only a schedule or a
dispatch produces: dispatch **Integration** on `main` with *acceptance* (or wait for the
nightly run), **Private repository smoke** and, unless the nightly runs have covered the
commit, **Fuzzing** and, when its path filter left the commit out, **Conformance**. To retry a deployment, re-run the tag's own run; GitHub allows that for 30 days.
After that, dispatch the workflow on the tag itself ("Use workflow from: Tags"); a dispatch on
a branch is refused, and the environment would refuse it too.
[GitHub workflow-run API](https://docs.github.com/en/rest/actions/workflow-runs#list-workflow-runs-for-a-workflow) ·
[GitHub deployment environments](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments)

`tests/Release/test-wordpress-org.sh` rehearses signing and publication with temporary local
Git and SVN repositories, including changes and deletions between releases, and checks every
refusal by its message: release candidates, a missing, unsigned or lightweight tag, a tag
object stored under another name, a commit off `main`, an unpinned, expired or revoked key, a
replaced key variable, a missing or empty fingerprint file, and versions or changelogs that do
not name the release. `tests/Release/test_release_gates.py` checks the release gate against
recorded GitHub responses. Both run in CI. They need Git, GnuPG, Subversion, rsync and Python
3. [WordPress SVN handbook](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/)

What the workflow cannot verify, and the residual risk: GitHub returns the bypass list of a
ruleset only to a caller with write access to it, which the workflow's token never has; the
token cannot list secrets; and nothing on GitHub shows WordPress.org's settings. The owner
checks these by hand (§7.1). Someone who holds the owner's GitHub credentials with
administrator rights can change the rulesets, the environment, the variable and, through a
pull request they merge themselves, the pinned fingerprint, and can approve the deployment.
WordPress.org's release confirmation is the factor outside GitHub: each new release waits for
a link that WordPress.org e-mails to the plugin's committers.

### 7.1 Settings the owner makes

The release workflow refuses to deploy until the first three are in place. They are settings of
the repository, not files, so a pull request cannot make them.

1. **Ruleset for `main`** (Settings → Rules → Rulesets → New branch ruleset): target the
   default branch; enforcement *Active*; bypass list empty. Rules: *Restrict deletions*,
   *Block force pushes*, *Require a pull request before merging* (no approval required: the
   owner is the only maintainer, and the pull request is the record), and *Require status
   checks to pass* with every check listed in `.github/required-checks.txt` (§6). Merge
   through GitHub (the merge button or `gh pr merge`), because a merge pushed from a local
   clone is refused.
2. **Ruleset for release tags** (New tag ruleset): include the pattern `v*`, which GitHub
   stores as `refs/tags/v*`, and exclude nothing; enforcement *Active*; bypass list empty.
   Rules: *Restrict updates* and *Restrict deletions*. A published release tag can then neither
   be moved nor deleted, not even by the owner, without first changing the ruleset. The release
   gate counts a tag ruleset only when an include pattern reaches the tag the way GitHub
   matches it, with `*` and `?` inside one segment of `refs/tags/<tag>`: `refs/tags/v*`,
   `refs/tags/*` or `refs/**/*`, but not `refs/*`. An exclude pattern that could match the tag
   even with `*` across segments takes the ruleset out.
3. **Environment `wordpress-org`** (Settings → Environments), before the first tag: required
   reviewer the owner and nobody else, because GitHub needs the approval of one listed reviewer
   and another one could approve alone; *Prevent self-review* off, because the owner approves
   the releases they tag;
   *Allow administrators to bypass configured protection rules* off; deployment branches and
   tags: *Selected branches and tags*, one rule of type *Tag* with the pattern `v*` and no
   branch rule. Store the WordPress.org user name and a dedicated SVN password (generated in
   the WordPress.org profile, never the account password) as the environment secrets
   `WORDPRESS_ORG_SVN_USERNAME` and `WORDPRESS_ORG_SVN_PASSWORD`, never as repository secrets,
   which every workflow on every branch could read. Rotate the password yearly and on
   suspicion.
4. **Release key**: add the primary key's fingerprint to `.github/release-signing-key.txt` in
   a pull request, and set the repository variable `RELEASE_SIGNING_PUBLIC_KEY` to the
   ASCII-armored public key with its signing subkeys. A renewed expiry date or a new signing
   subkey changes only the variable; another key needs the pull request.
5. **Live smoke**: the repository variable `BFR_LIVE_SMOKE_ENABLED` set to `true`, and the
   `live-smoke` environment with the secret `BFR_LIVE_REPOSITORIES` ([operator
   setup](../tests/Live/README.md)). Without them the hosted job is skipped and the release
   gate refuses.
6. **Tokens on development machines**: fine-grained personal access tokens for this
   repository only, with the permissions daily work needs (for example *Contents* and *Pull
   requests* write, *Actions* read) and no write access to *Administration*, *Actions*,
   *Deployments*, *Environments*, *Secrets*, *Variables* or *Workflows*. No token with the
   classic `repo` scope: the one that `gh auth login` obtains in the browser has it, so give
   `gh auth login --with-token` a fine-grained token instead. A token with that scope can
   replace variables, push to `main` and approve deployments through the API. Change rulesets,
   environments, variables and secrets, and approve deployments, in the browser, with
   two-factor authentication.
7. **WordPress.org release confirmation**: once the plugin is in the directory, turn on
   *Release Confirmation* for it, an opt-in setting of the directory. A new tag in SVN is then
   released only after a committer confirms it on the Release Management dashboard through a
   link that WordPress.org e-mails to all committers; committers must be able to receive
   e-mail directly. The handbook does not describe how to turn it off again, so treat it as
   permanent. After each deployment, confirm the release from that e-mail; an e-mail that no
   deployment of yours explains means someone else published a tag.
   [Release confirmation emails](https://developer.wordpress.org/plugins/wordpress-org/release-confirmation-emails/)
8. **By hand before each release**, because the workflow cannot read them: the bypass lists of
   both rulesets are empty, no repository secret named `WORDPRESS_ORG_SVN_*` exists, and
   release confirmation is on.

### 7.2 Release steps

1. Update `CHANGELOG.md` and the `== Changelog ==` section of `readme.txt`, moving the
   unreleased entries to the new version (the release workflow refuses changelogs that do
   not start with it); bump the version
   in the plugin header, `readme.txt` (`Stable tag`) and `Plugin::VERSION`; verify `Tested up
   to`, `Requires PHP`, `Requires at least`; attach the benchmark results. Between releases
   the three places name the same prerelease version, for example `0.3.0-rc.1`.
2. Pull request "Release x.y.z" with the completed release checklist (self-review, live
   smoke tests green, benchmarks attached); CI runs Plugin Check on the built package and
   the full conformance suite.
3. Signed tag `vx.y.z` on `main`. `deploy-wordpress-org.yml` checks what §7 lists, builds the
   package with `.distignore`, waits for the manual approval of the protected environment,
   then commits
   to SVN `trunk`, creates `tags/x.y.z` and syncs `.wordpress-org/` to `assets/`. Credentials:
   the WordPress.org username and a dedicated SVN password (generated in the WordPress.org
   profile, never the account password), stored as environment secrets.
4. A post-deploy job checks out the SVN tag and diffs it against the built package; any
   difference fails the release and alerts the maintainers.
5. A GitHub release entry carries the notes (supported WordPress/PHP ranges, restic CLI
   versions used as oracle, security notes, upgrade notes) but no package.
6. Semantic versioning: breaking changes to settings, dump format or CLI output are major.
   WordPress.org serves whatever `Stable tag` points to, so a hotfix is a new patch tag.

**First submission.** WordPress.org reviews a complete plugin uploaded as a zip. Expect
several weeks and questions about direct filesystem access, the cryptographic code and the
external service; the answers are prepared in the `readme.txt` FAQ ("why does this plugin
contain encryption code?" → it implements restic's published format with PHP's OpenSSL and
hash functions, plus Poly1305, scrypt and restic's chunker, which PHP does not offer, as
textbook code tested against reference implementations) and in code comments. An answer
about direct filesystem access is in the plugin FAQ. The slug `backups-for-restic`
([ADR 0015](adr/0015-naming-and-license.md)) becomes permanent at approval. Pre-release
builds are never published. Testers copy the directory that `bin/build-package.sh` builds
into `wp-content/plugins/`, or link a checkout of the repository there; the plugin needs no
build step and no `composer install` to run, because `src/autoload.php` loads its classes.

**Plugin Check in the submission.** The release workflow runs the three scans of §5.8 on the
package that it deploys, and fails where a scan does not report exactly what `findings.txt`
and `annotated.txt` list. The scan of the upload shows the reviewers the findings of
`findings.txt` as "ERROR*"; no annotation hides them. The note below answers them and the
annotations, for the submission or for the reply to the review team's first e-mail. Its
numbers are those of 2026-12-08. Before it is sent, `x.y.z` becomes the version, the totals
come from the release workflow's log for the tag ("They are the … findings that findings.txt
lists" of the scan with nothing set aside, "The annotations hide … findings in … files" of
the scan without annotations), and the numbers by function from `findings.txt` at the tag.

```text
Plugin Check findings in Backups for restic x.y.z

Plugin Check reports 182 findings of WordPress.WP.AlternativeFunctions in the plugin, all
errors of severity 5, which the upload shows as "ERROR*". All of them are in the plugin's
WordPress-free core: src/ without src/WordPress and src/Plugin.php. None is in the code that
runs the plugin inside WordPress (src/WordPress, src/Plugin.php and the two files at the top
of the plugin), which is the only code that calls WordPress. The core reads and writes restic
repositories and the site's files, and it calls no WordPress function, so that it can be
tested without WordPress; static analysis enforces that on every change, and the project's
own coding standard leaves out the same sniff for the same folders. WordPress's alternatives
would also not do what the core needs:

- fopen(), fread(), fwrite() and fclose(), 86 findings: the core locks files with flock(),
  makes a write durable with fflush() and fsync() before it renames the file into place,
  reads byte ranges of pack and index files, and streams data through hashes, ciphers and
  the ZIP writer. WP_Filesystem reads and writes whole files, with neither a lock nor
  fsync().
- rename(), 13 findings: a durable write ends with a rename() over the old file, which
  replaces it in one step. WP_Filesystem_Direct::move() deletes an existing destination
  first and falls back to a copy and a deletion where rename() fails, so a crash in between
  can leave neither file.
- unlink(), rmdir(), mkdir(), chmod(), touch() and is_writable(), 75 findings: the core calls
  no WordPress function. It creates its private folders with mode 0700 in one call, where
  WP_Filesystem would create them with PHP's default mode and narrow the mode afterwards.
- parse_url(), 8 findings: wp_parse_url() exists to give parse_url() the same results on PHP
  before 5.4.7; the plugin requires PHP 8.3.

Every finding is listed by file and code, with its number, in
https://github.com/cunaz/backups-for-restic/blob/vx.y.z/.github/actions/check-package/findings.txt
and the reasons are in section 5.8 of
https://github.com/cunaz/backups-for-restic/blob/vx.y.z/docs/04-development-and-quality.md
CI and the release workflow fail when Plugin Check reports anything else.

Annotations in 17 files of the code hide 68 further findings of Plugin Check. Each gives its
reason where it stands, and
https://github.com/cunaz/backups-for-restic/blob/vx.y.z/.github/actions/check-package/annotated.txt
lists every finding that they hide: CI also scans a copy of the plugin with the annotations
switched off and compares. One of those findings is an error of severity 7, which would block
the upload without its annotation: mysqli_init() in src/WordPress/WpdbConnection.php, for a
second database connection. The database backup reads each table in one READ ONLY
transaction, so that InnoDB serves the whole table from one snapshot. $wpdb's connection
cannot hold that transaction: WordPress and other plugins run their queries on it in the same
request, and those queries would run inside the transaction. The second connection uses the
settings with which $wpdb connected, and the plugin uses it only after checking that it
reaches the same server and database, encrypted where $wpdb's connection is; otherwise the
backup reads through $wpdb, without a snapshot.
```

## 8. Documentation standards

- `README.md` (GitHub): what, why, requirements, links; installation points to WordPress.org.
- `readme.txt` (WordPress.org): description, installation, FAQ with review-relevant answers,
  **External services** section (the repository server the user configures, what data is
  sent and when, the user's own rest-server, and for the BorgBase preset its address form
  and the links to its terms and privacy policy), changelog. Reviewed like code. The
  screenshots section captions the packaged UI as shown in the listing assets.
- `docs/`: architecture, security, development, roadmap, disaster recovery, appendix, ADRs,
  benchmarks. Updated in the same pull request as the code they describe.
- Format documentation: the class headers in `Format` and `Crypto` describe the byte layout
  or JSON form they implement and name the restic type they mirror where one exists (for
  example `data.Node`, `crypto.Key.Seal()`). They cite neither a section of restic's design
  document nor a restic version; the version that produced the test vectors is in the
  fixture path (`tests/Fixtures/restic-0.19.1/`). Adding those citations is not planned yet.
- User documentation (`docs/guides/`): running backups with a cron job of the hosting panel
  (cPanel, Plesk and others, as text) and running your own rest-server. The FAQ is in
  `readme.txt`. Panel screenshots, a hosting matrix and a page on what to expect from the
  first backup do not exist and are not planned yet.

## 9. Contribution workflow

Short-lived branches; conventional commit subjects; definition of done: code + tests + docs
+ changelog + green CI. The maintainer works through pull requests and the same checks as
everyone else; nobody pushes to `main` directly. Whether GitHub enforces that (branch
protection, required checks) is a setting of the repository that no file here records.

- The pull request template (`.github/pull_request_template.md`) asks what changes and why
  and for the security impact. Its checklist: tests, documents and decision records, the
  changelog, a green conformance run for changes to `Crypto`, `Format`, `Backend` or
  `Engine`, the cooling-off period for changes to `Crypto`, `Format` or `Engine`, the
  self-review of §9.1 for security-relevant changes, the sign-off of every commit, and no
  personal data.
- Commits are signed off under the Developer Certificate of Origin (`git commit -s`). A CI
  job checks the commits of a pull request for the trailer, except Dependabot's (§6).
- The issue template for bug reports (`.github/ISSUE_TEMPLATE/bug_report.md`) asks for the
  Doctor's output, from `wp backups-for-restic doctor` or **Backups → Environment**, and
  warns against posting a recovery kit or a password.
- CodeRabbit reviews every pull request with the instructions in `.coderabbit.yaml`; its
  comments are answered or resolved before merging
  ([ADR 0024](adr/0024-governance-and-quality-assurance.md)).

### 9.1 Self-review checklist for security-relevant changes

The project has no second reviewer
([ADR 0024](adr/0024-governance-and-quality-assurance.md)), so the author asks what a
reviewer would ask. A change is security-relevant when it touches secrets, cryptography or
the repository format, deletions in the repository, files the plugin writes, HTTP requests,
or what a REST route or a WP-CLI command allows. The author goes through this list before
the merge and writes the result under "Security impact" in the pull request: one sentence
for every point that applies, "not affected" for the others.

1. **Secrets.** No secret can reach a log line, a job file, an exception message, a REST
   response, a URL or an e-mail. A new call of `Secret::reveal()` is on the list of
   `SecretRevealRule`, and the pull request says why it is needed. A new kind of secret is
   added to the `Redactor`.
2. **Cryptography.** No new primitive, no new parameter and no changed order of operations
   without a decision record. The tag is verified before anything is decrypted, and the
   SHA-256 of a blob before its content is used. Random values come from `RandomSource`.
3. **Data from the server.** Everything the repository server returns is untrusted. Lengths,
   counts and names are checked before they size an allocation, bound a loop or become part
   of a path. A new or changed parser has a fuzz target in `tests/Fuzz/Targets.php`.
4. **Deleting and overwriting.** A new `DELETE` or overwrite in the repository happens only
   in a job that holds the lock it needs, never in retention mode `external`, and it stops
   on a 403. When a precondition cannot be verified, the code stops instead of going on. A
   test shows what is not deleted.
5. **Files.** The plugin writes files only inside the private directory, with owner-only
   permissions. A path that comes from the repository, a request or a setting is checked to
   stay inside its root before it is used. No password is written to disk in plain text,
   and backups never spool plaintext database content. Restore staging necessarily holds
   plaintext files under the protected, expiring directory of security §8.
6. **HTTP.** Requests go to the configured repository server only, over HTTPS with
   certificate verification, with the credentials in the `Authorization` header and never
   in the URL. The requests to the site itself (the tick chain, the loopback test and the
   exposure probe) stay the only others.
7. **WordPress surface.** Every REST route has a `permission_callback` that checks the
   capability, and a route that returns a secret, or restored content that can decrypt
   one, asks for the WordPress password again through the one shared check
   (`WordPress\PasswordConfirmation`, [security](03-security-and-threat-model.md) §5.5). Input is validated against
   `Settings\Schema` and output is escaped. WP-CLI restricts recovery-kit delivery to
   the authorised, audited `recovery-kit` command. Redirected output requires `--force`.
8. **Tests and gates.** A test fails without the change. For `Crypto`, `Format`, `Backend`
   or `Engine` the conformance run is green; for `Crypto`, `Format`, `Engine\Forget` and the
   database import filter the covered mutation score stays at or above its floor, 92 % since
   2026-11-23 and never below 90 %, and no mutation gate falls below its floors (§5.6).
   Documents and decision records say what changed.
9. **Cooling-off.** A change to `Crypto`, `Format` or `Engine` is merged no earlier than 24
   hours after the last commit that touches these namespaces, unless an entry of ADR 0024's
   "As built" list waives them for a stated time, and the author reads the whole diff once
   more before merging.

## 10. Licensing and attribution

Plugin GPL-2.0-or-later (`License` / `License URI` in `readme.txt`, header, `LICENSE`).
restic (BSD-2-Clause) and `rest-server` are development dependencies only; trademarks
acknowledged in `readme.txt`. The format implementation is original work that follows a
published specification; it copies no restic source code.
