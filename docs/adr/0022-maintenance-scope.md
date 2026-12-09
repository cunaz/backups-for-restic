# 0022 · Maintenance in PHP: forget with restic's semantics, prune without repacking, structural check with sampled data
Status: accepted
Date: 2026-11-09

## Context
restic's `forget` is a pure policy computation over snapshot metadata. `prune` downloads
partially used packs, repacks live blobs and rewrites the index, which is bandwidth- and
CPU-heavy. `check` verifies structure cheaply and data expensively. The native engine must
offer maintenance that fits bounded ticks on shared hosting while keeping the repository in
a state every restic tool understands.

## Decision
- **Forget** reimplements restic's `ApplyPolicy` exactly (newest first; `last`, `hourly`,
  `daily`, `weekly` with ISO weeks, `monthly`, `yearly` buckets keeping the first snapshot of
  each new bucket value and the oldest while counts remain; `keep-within` relative to the
  latest snapshot; `keep-tag`). Parity is tested against `restic forget --dry-run --json`.
- **Prune-lite**: mark the packs that hold a blob used by any snapshot, write the index files
  that list an unused pack again without it, delete the superseded index files, and delete
  the unused packs last, so that every state in between is a repository restic accepts.
  Packs with a mix of used and unused blobs are left alone; the dashboard reports the space
  they hold and the guide explains `restic prune` from any computer. The run holds an
  exclusive lock from the first tree it reads to the last pack it deletes; if the lock
  disappeared or was not refreshed within 25 minutes, other clients may have written
  in the meantime, so the run looks whether the repository changed and starts marking again
  if it did (see "As built"). If marking meets a used blob or tree
  that the index does not lead to, or planning finds a used pack that no index file lists,
  the index was read before another client changed the repository: marking runs again once
  with the index as it is under the lock. Prune refuses without deleting anything when that
  does not help, when the repository lists no snapshots, and when the server is append-only
  or the probe cannot tell. Verified against restic 0.19.1: it deletes exactly the packs that
  `restic prune -v` counts as unused, and `restic check --read-data` passes afterwards
  (`Engine\Prune\PruneRun`).
- **Check**: structural (index ↔ listed packs with sizes, snapshot tree walks resolve, no
  duplicate ids) plus a random sample of packs (`read_data_subset_percent`, default 2)
  downloaded and fully verified (header, blob tags, blob ids). A pack is downloaded into a
  private file of the check in ranged pieces of 8 MiB that never split a blob (a larger blob
  is a piece of its own), each added to the pack's hash from the file and its blobs opened
  from the file one at a time, so memory is bounded by the largest blob, not by the piece or
  the pack (restic allows packs of up to 128 MiB), and the pieces are the same whatever memory
  is left (2026-11-29, ADR 0036). Memory keeps a blob from being opened, never the pack from
  being read (2026-11-27): after the length of the header and the header, every byte of the
  pack is read, and the hash is compared whatever memory is left then. Damage is reported as
  before. A blob that does not fit, or that cannot be decoded in the memory left, is hashed
  but not opened; a pack whose name and header are right then reports the warning
  `pack_memory`, which says how many of its blobs were not verified (they may still be
  damaged), not `blob_corrupt`. What reading the header takes is counted before it is read
  (2026-12, ADR 0036): where it does not fit, the header is not read, the pack is read for its
  hash alone, and a sound pack is the warning `pack_header_memory`; until then the header and its
  entries were read outside the budget, about 280 bytes an entry, a peak of 33 MiB for a header
  of 100,000 entries, and a header that the memory left did not take ended the request with PHP's
  fatal error before the pieces. A pack whose reading ends three requests is `pack_unverified`
  (below). From
  2026-11-27 to 2026-11-28 the pieces were halved while three copies of one did not fit, down
  to 512 KiB, and a pack of which not even that piece fitted was the warning `pack_unread`;
  since the pieces go into the file, that warning is gone. Until 2026-11-27 a pack with a
  blob, or a rest after its blobs, that did not fit became `pack_memory` before it was read,
  so a pack whose header damage made the rest larger could come out as that warning. An index
  file or a snapshot that cannot be decoded in the memory left stops the check with
  `decompression_limit` (2026-11-26); a tree that does not fit stops it with `tree_memory`
  since 2026-12 (ADR 0031). Beside 94 MiB in use, the check before 2026-11-26 ended with PHP's
  fatal error on a pack of full chunks in format 2. PHP cannot carry a SHA-256 state into the
  next request without `unserialize()`, which the plugin does not use, so one pack is verified
  within one request; a marker written before the read counts requests that end during it, and
  after three the pack becomes the warning `pack_unverified` instead of stopping the check for
  good. Errors raise a persistent critical notice; warnings are kept with the result but raise
  no notice, because they call for no action on the site: restic itself only prints them as
  hints (for example a pack no index lists, which the next `restic prune` removes, or a
  sampled pack that could not be read within a request). Sampled packs that memory kept from
  being verified, `pack_memory` and `pack_header_memory`, are the exception (2026-12, see "As
  built"): the check did not look at their blobs, and the way out lies with the site's
  administrator. Repairs are never automatic. The
  check holds a shared lock, as restic's does, so backups may run meanwhile. Damage becomes a
  finding and the check goes on; transport errors end the tick and the job retries. Errors are
  what restic check reports as errors; warnings are its hints. Verified against restic 0.19.1:
  on a repository with one damaged and one deleted pack, both report the same packs
  (`Engine\Check\CheckRun`).
- All three are resumable steps under the tick model and respect append-only mode (403 →
  `repository_append_only`; lock handling unaffected).

## Consequences
- Repositories stay fully consistent for restic; nothing the plugin does needs a later repair.
- Space from partially used packs is reclaimed only by a full prune elsewhere; growth is
  bounded in practice because WordPress media rarely changes and database dumps deduplicate.
- A full "prune with repack" in PHP remains possible as a later enhancement (download pack,
  rewrite live blobs into a new pack, upload, delete) and is on the backlog.

## Alternatives considered
- **Full prune in PHP in 1.0**: feasible but slow and risky under tick limits; deferred.
- **No retention at all in the plugin**: leaves every user with unbounded growth.

## As built (2026-11)
- The check reports a tree with duplicate or out-of-order entry names as the error
  `tree_unreadable`. Both encoding and decoding require strictly increasing raw filename
  bytes, including names represented with Go escapes. An ambiguous directory is rejected
  before any caller receives its entries. This adds a stricter finding than restic 0.19.1:
  its [tree iterator](https://github.com/restic/restic/blob/v0.19.1/internal/data/tree.go)
  and [checker](https://github.com/restic/restic/blob/v0.19.1/internal/checker/checker.go)
  do not compare adjacent names. A clean restic check therefore does not clear this error.
- The check has no finding for a blob id that occurs twice. Duplicates are legal in a restic
  repository, and the index keeps the first location. What the check reports is a whole
  pack that more than one index file lists, as the warning `pack_in_several_indexes`.
- A pack that no index file lists is the warning `pack_unindexed`. Until 2026-11 prune-lite
  did not delete such packs, because it took its candidates from the index files only; what
  a cancelled or failed backup left behind stayed until a `restic prune` from another
  computer. Since then the plan phase lists the packs on the server and adds those that no
  index file lists to the packs to delete, as restic's prune does. That is safe for the
  same reasons as the rest: marking ends with an error when a snapshot uses a blob the
  index does not lead to, every used pack must be among the listed ones before anything is
  deleted, and under the exclusive lock no client uploads packs. A backup of this plugin
  that was paused for longer than its lock lasts loses its unindexed packs to such a prune,
  notices it and starts over ([ADR 0030](0030-lock-continuity.md)). Verified against restic
  0.19.1: `restic check` counts the same packs as additional files before, and none after.
- After a time without a valid lock, prune no longer starts marking again in every case. It
  takes the lock again and compares the snapshots with those it marked, and the index files
  with those it read apart from the ones it has written or deleted itself. If both are the
  same, no client added a snapshot, repacked or pruned, so what the run found still holds
  and it goes on where it was. Before, a site whose ticks were more than 25 minutes apart
  marked again at every tick and never finished a prune that needed more than one. If
  something changed, marking starts over, at most three times; then the job fails with
  `repository_changed`. A restart while deleting used to leave behind the packs whose index
  entries were already removed; the next plan now finds them as packs that no index file
  lists.
- The setting for the sample is `schedule.check.read_data_subset_percent`.
- A check whose sampled packs ended as `pack_memory` or `pack_header_memory` passed everywhere
  until 2026-12: its log said "The check found no errors.", the dashboard "N packs with … were
  downloaded and verified.", Site Health that the repository passed its last check, no notice
  went out, and only the command line's "0 blobs verified" hinted at it. The reason for silence
  on warnings, that they call for no action, does not hold for these: the administrator raises
  PHP's memory limit and checks again, or verifies the repository with `restic check
  --read-data` on another computer. The check counts them apart from the other warnings:
  `packs_unverified_memory`, counted from those findings, so that a checkpoint or a record of an
  earlier version counts them too, and `blobs_unverified_memory`, the blobs not opened in them
  (for `pack_header_memory` every blob that the index lists for the pack), given only where
  every such pack's blobs were counted, not for a check that an earlier version began and that
  met such a pack before it was resumed. No surface says or implies "verified" for them: the
  log line is a warning with the numbers and the two ways out; the status answer gives both
  numbers with the last check (`Jobs\Maintenance\CheckUnverified`); the dashboard's card says
  how many packs were downloaded and how many of them could not be verified; Site Health's
  check test is `recommended`, with what to do, until a check verifies all it samples; the
  command line ends such a check with that warning instead of success. The notice
  `check_unverified` goes out under the setting for failure notices with the first such check
  and does not repeat until a check has verified all it sampled, or the jobs turn to another
  repository: the cause, PHP's memory limit against the packs of the repository, stays until
  the administrator acts, and an e-mail at every scheduled check would say nothing new. A check
  that fails ends nothing; damage that the same check found is reported each time, as before.
  A check that verified all it sampled reads as before.
- The new pack listing is streamed to a private working file, parsed in bounded batches,
  and deduplicated in a disk-backed table. No index rewrite or deletion starts before the
  entire listing has been validated. Unindexed IDs stay out of the checkpoint; their
  deletion resumes by table slot ([ADR 0033](0033-prune-listing-on-disk.md)).
