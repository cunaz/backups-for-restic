# 0009 · One snapshot per run with files, database directory and manifest; stable host and tags
Status: accepted (revised for 0021)
Date: 2026-11-09

## Context
restic snapshots are per run. Files and database could be separate snapshots or one. Snapshot
grouping for retention depends on host name and paths; container and shared-hosting host
names are not meaningful.

## Decision
- One snapshot per run covering the distinct site roots plus a virtual
  `<private>/spool/` tree that contains `manifest.json` and `database/` (one SQL file per
  table plus header, views and a database manifest, ADR 0021). Files and database are always
  restored as a pair from one snapshot id.
- Snapshot `hostname` is the site's host name (from `home_url()`); tags are
  `backups-for-restic`, `site:<12 hex of sha256(home_url)>`, `run:<job-id>`. Forget selects
  the snapshots with this host name that carry the first two tags and treats them as one
  group ([ADR 0010](0010-retention-and-append-only.md)). The `run:` tag only names the job
  that wrote a snapshot; it is different on every snapshot, so nothing may group by it.
- `manifest.json` records plugin/WordPress/PHP/DB versions, repository format version,
  roots, excludes, table prefix, table list and per-file hashes, so a restore on a different
  layout can map paths.
- Every scheduled run produces a snapshot even when nothing changed (BorgBase's freshness
  monitoring relies on repository activity); an option to skip unchanged runs exists.

## Consequences
- The `site:` tag is computed from the site address. After the address changes (another
  domain, `http` to `https`), earlier snapshots carry another tag and no longer fall under
  this site's retention: they stay until someone removes them with restic. That is the safe
  direction; a site never removes snapshots it cannot tell from another site's.
- Simplest possible restore semantics; the database is found at a stable virtual path.
- Several sites may share a repository (distinct host/tags), but one repository per site
  remains the recommendation.

## Alternatives considered
- **Separate snapshots for files and database**: pairs must be reconstructed by tag.
- **Single `database.sql` file**: no per-table resumability; an interrupted dump restarts
  from zero; worse deduplication of large unchanged tables.

## As built (2026-11)
- New snapshots also carry `backups-for-restic-manifest:<base64 path>`, an encrypted
  locator for the manifest's original snapshot path. It survives a site move and is not
  a retention grouping key. Older snapshots are searched for a unique manifest, within
  the limits of [ADR 0034](0034-snapshot-reader.md).
- `spool/manifest.json` has the format `backups-for-restic-site/1` and records the time, the
  site address, `abspath`, `content`, `uploads`, `roots`, `excludes`, the table prefix,
  whether the database is included, the versions of the plugin, WordPress and PHP, and the
  repository format. The table list with rows and bytes per table and the version of the
  database server are in a second manifest, `spool/database/manifest.json`
  ([ADR 0021](0021-database-streaming.md)). Neither holds hashes per file: the trees of the
  snapshot already carry the id of every blob.
- Every run writes a snapshot. No option skips a run without changes; one is not planned
  yet.
- The snapshot list of the admin page and of WP-CLI shows every snapshot in the repository,
  whatever its host name and tags. A list limited to this site is planned for Milestone 3.
- Since 2026-12-07 the paths of a snapshot are the roots that lie inside no other root,
  whatever sorts between them (`BackupPlan::normalize()`, issue #92). Before, a root inside
  another one stayed a path of its own where the name of a third root, or of the private
  working directory set outside the site, started with the outer root's name and went on
  with a byte below `/`, such as `-`, `.` or a space: `/var/www/html-shared` beside
  `/var/www/html` kept `/var/www/html/wp-content` in the list. The files were read and
  stored once either way, and a restore restores each once. A backup's parent is the newest
  snapshot of the same paths, so the first backup of such a site after the update has none
  and reads every file again. Where another computer runs `restic forget` with its default
  grouping by host and paths, the earlier snapshots form a group of their own; the plugin's
  own forget treats the site's snapshots as one group (above). The manifest's `roots` are
  the configured directories, as before.
- Since 2026-12-07 a backup does not run with an exclude pattern that would leave out a
  root, or everything in one (docs/02-architecture.md §6.1, issue #92): it fails with
  `exclude_too_broad`, before it reads a file and without a snapshot where the pattern is
  there when the backup starts, and at its next tick where a filter brings the pattern in
  while the backup runs, after the files that the ticks before it read. Before, such a pattern
  gave a snapshot with the database and the manifest but without one file of the site.
  "Every run writes a snapshot" above is about runs without changes, not about runs that
  fail: such a run writes none, but for a tick that was ended between saving the snapshot and
  recording it in the job, whose job can still fail at its next tick (docs/02-architecture.md
  §6.1). The manifest's `excludes` list the folders left out by default as
  patterns that match each folder alone, with `\`, `*`, `?`, `[` and `]` escaped, and then
  the patterns of the settings and of the filter.
