# 0031 · A compact index and a memory budget
Status: accepted
Date: 2026-11-10

## Context
Every job holds the index of the whole repository in memory: backups to find what is
stored already, prune and check to find the pack of every tree. The index was a PHP array
with one element per blob. The documents put that at about 100 bytes per blob and derived
that 640 000 blobs fit into the 64 MB of NFR-03; nothing had been measured, and no test
used more than a few thousand blobs.

Measured on PHP 8.3 ([benchmark](../benchmarks/2026-11-index-memory.md)):

- The array cost 157 bytes per blob: 75 MB for 500 000 blobs, 150 MB for a million.
- Reading the index cache needed far more for a moment: the sealed file, its plaintext, a
  copy without the header and the array, about 316 bytes per blob. Under a limit of 128 MB
  the plugin stopped working at roughly 300 000 blobs.
- One index file of 50 000 blobs, the size at which restic starts a new one, is 6 MB of
  JSON and took 46 MB to decode.
- A backup needs room besides the index: about 20 MiB for the file being read, and three
  times the size of a pack, which exists as its blobs, as the finished pack and as the
  request that uploads it. With packs of 16 MiB that is 55 MB.

A site with 150 000 files and some history has more than 300 000 blobs. When PHP's memory
limit is reached, the request ends at once: no checkpoint, no message, and the next tick
ends the same way.

## Decision
1. **The index is kept as fixed-size records in buckets** (`Format\Index\IndexSet`). A
   record is the 32 bytes of the blob ID and four unsigned 32-bit numbers: pack number,
   offset, length and uncompressed length. Records are concatenated in one string per
   bucket; there are 65 536 buckets for data blobs and as many for tree blobs. Two bytes of
   the ID choose the bucket, `strpos()` finds the ID in it, and a match counts only where a
   record starts. This costs 60 to 80 bytes per blob and is as fast as the array.
2. **Which two bytes choose the bucket is random for every index** and stored with its
   cached form. Someone who can place files on the site can choose a few bits of their blob
   IDs by trial. With fixed bytes they could put thousands of blobs into one bucket and make
   every lookup and addition slow; with unknown positions they would have to fix whole IDs.
3. **Offsets and lengths are 32-bit.** restic's largest pack is 4 GiB. An index entry beyond
   that is refused as a damaged index instead of stored.
4. **The cache file is a row of sealed pieces** of about one megabyte
   (`Engine\IndexCache`), each with its sealed length in front. The first holds the names
   of the covered index files, the others the index as `IndexSet::export()` gives it: a
   head with the numbers of packs and blobs, the pack IDs, then whole buckets. Reading and
   writing need one piece besides the index. Every piece is sealed with the repository key
   like before, and its plaintext starts with a random mark, the same in all pieces of one
   file, and the number of the piece. A file whose pieces were dropped, repeated, reordered
   or mixed with another file's, or whose totals do not match, is thrown away and the index
   read from the repository again. The covered index names are compared with the current
   listing before any cached entries are imported. If a file disappeared, the stale
   entries cannot consume the budget of the smaller index that replaced them.
   A replacement that exceeds the disk cap leaves an older in-limit cache intact, so the
   next load can reuse its valid coverage and download only newer index files. A cache
   already larger than the configured cap is removed before loading.
5. **Index files are decoded pack by pack** (`IndexFile::packs()`). The text is cut into
   the elements of its `packs` list by looking only at quotes, backslashes and brackets.
   What is left, with a placeholder for each element, and each element by itself go through
   the same strict JSON decoder as every other repository file, so nothing is accepted that
   the decoder would refuse in the whole document. The fuzzer compares both ways of
   decoding on every input.
6. **A job has a memory budget** (`Engine\MemoryBudget`, from PHP's `memory_limit` as it is
   during the tick). The index stops loading with the error `index_too_large` once it
   leaves less than 20 MiB and three packs of 4 MiB, the smallest pack size. A backup makes
   its packs smaller than configured when three of them do not fit beside the index, down
   to 4 MiB, and says so in the job's log. Before appending another blob, the writer checks
   the resulting pack size including encryption and the header entry; a nonempty pack is
   uploaded first when the addition would reach the target. One indivisible blob can be
   larger than the target and is uploaded alone.

   The backup preflight uses the same limit parser as the budget. A check propagates a
   memory refusal instead of treating it as index damage and trying again without the
   cache. Its fallback for genuinely damaged index files enforces the budget too, both
   after adding each pack and after the readable index has loaded.

   PHP holds against its limit the memory it has reserved from the system, not the memory
   in use: it reserves blocks of 2 MiB and keeps a block as long as anything in it is in
   use. The records of an index are small and fit into the free parts of such blocks; a
   pack of several megabytes needs memory of its own. So the budget reads the memory in
   use for every pack while an index loads, which costs nothing and stops an index that is
   far too large early. Once the index has loaded, and when it chooses the pack size, it
   reads the reserved memory, after PHP has given back the blocks that are free altogether.
   In a process that has run for a while the two figures differ by tens of megabytes: the
   unit suite showed 24 MiB in use and 36 to 62 MiB reserved.

## Consequences
- Measured after the change: 33 MB for 500 000 blobs, 61 MB for a million, 115 MB for two
  million; loading from the cache peaks 4 MB above that and takes 0.5, 0.9 and 1.7 seconds.
  The [repeat measurement](../benchmarks/2026-11-12-index-memory.md) agrees on memory use.
  With a WordPress baseline of 30 to 40 MiB, the estimated capacity under 128 MiB is roughly
  a million blobs with small packs. The [full-engine measurement](../benchmarks/2026-11-12-job-memory.md)
  includes valid history and fresh processes; the WordPress matrix records actual capacity
  separately. Neither the index-only numbers nor the standalone runs establish WordPress capacity.
- An accumulated index beyond the budget ends the job with a message an administrator can
  act on. Before an index download, the reserved-memory budget is checked again, and the
  object's advertised size must leave room for four input copies and 2 MiB of allocation
  overhead. A zero-byte index is rejected before download; the download is bounded to a
  positive advertised size. Cache piece lengths must first fit in the remaining file bytes,
  so a truncated cache is rebuilt instead of producing a persistent capacity refusal.
  Complete pieces receive the same input check before reading. This prevents the measured
  failure while opening the next normal index file. An unusually large decoded pack still
  needs a separate allocation bound; the input check does not establish it. A compressed
  index file is checked once more before it is decoded. The decoder says what decoding
  takes: for the frames restic writes the copies of the declared size that the loaded zstd
  extension holds at once, two, or three with ext-zstd 0.15, or the new blocks of 2 MiB that
  its buffers take where that is more (since 2026-12, `Format\Compression::decoding()`; until
  then twice the size for every version). A file that does
  not fit beside the memory in use is refused with `index_too_large`
  (`MemoryBudget::check_index_decoding()`). The sealed file and its plaintext are let go
  before decoding starts, so the decoder works beside one copy of the compressed bytes.
  restic 0.14 to 0.16 write index files of 150,000 blobs. Under 128 MiB with WordPress
  loaded (34 MiB), such a file loads with a peak of 84.9 MiB; from a baseline of 64 MiB the
  budget refuses it ([ADR 0019](0019-repository-format-and-chunker.md) has the
  measurements).
- Restore and check read stored blobs beside the index within the same budget
  (2026-11-26, ADR 0036). Since 2026-11-29 a range of a pack goes from the server into a
  private file of the job and is never held in memory, and the budget decides only whether
  one blob can be opened from that file: `MemoryBudget::blob()` counts its stored bytes, its
  ciphertext, Poly1305's pages and its plaintext, and for a compressed blob its frame beside
  what decoding takes, the larger of what the decoder requires and what the buffers of the
  loaded zstd extension take; each string at most what PHP asks for, the smaller ones in new
  blocks of 2 MiB that leave 8 of their pages to the read's small allocations and stay counted
  while the blob is opened, Poly1305's pages as kept until the plaintext is made (2026-11-29).
  `MemoryBudget::measure()` says what the limit leaves beside the reserved memory and one
  block that a read keeps free (2026-11-28): the count and that block together bound what PHP
  reserves for the blob. Where the room holds a plain bound of four times each string, at
  least a block each, the blob is not counted (2026-11-29). A full chunk stored uncompressed
  takes 26.0 MiB so counted, a full chunk that restic stored compressed in 2.5 MiB 22.5 MiB
  (30.5 MiB with ext-zstd 0.15, which copies its output once more), and the budget for the
  index leaves at least 32 MiB. A restore whose next blob does not fit is refused with
  `restore_blob_memory` at one of three moments, which the job's log names (`moment`, since
  2026-11-30): before its group is downloaded (`before_download`); once it is, where other code
  took memory meanwhile (`after_download`): a block that the group's own earlier blobs emptied
  is free for the next blob's strings that go into blocks (2026-11-29, `MemoryBudget::kept()`),
  also where the plan fitted only once PHP gave back, which lowers the read's mark to what PHP
  reserves afterwards (2026-11-30, `MemoryBudget::lowered()`); and where the decoder finds that
  a frame takes more than the count of its entry (`decoding`), with no other code involved: the
  count is that of a blob as restic writes it, one frame that declares its size, and a frame
  without a declared size and with a large window, or a blob of several frames, is the
  decoder's own guard's to decide. A check hashes such a blob with its piece of the pack but
  does not open it (`pack_memory`). A pack's header and the index's entries for that pack must
  be the same set (2026-12): the check takes, while it walks the index file by file, the number
  of each pack's entries and a digest of them that does not depend on their order, and compares
  both with its header, so that a blob that the index lists in more than one pack is compared in
  each; until then the header's entry of such a blob was compared only in the pack of the
  location that the index keeps, and an index entry was compared only by the number of the
  pack's entries. From 2026-11-26 to
  2026-11-28 the budget counted a whole range instead, three copies of the response and every
  blob before the last beside it (`RangePlan`); ADR 0036 says why that was given up. Until
  2026-12 what decoded outside the reads of blobs did not count ext-zstd 0.15's third copy:
  the decoding check of the index budget and `Compression`'s own check of a frame counted
  twice the content, where 0.15 takes three times, and a compressed index file of 150,000
  blobs that the budget let through ended in PHP's fatal error from a baseline of 56 MiB under
  128 MiB. Since then one place knows what the loaded version takes
  (`Format\Compression::buffers()`, `copies()`), which the guard, the index budget's check and
  the count of a blob read; with 0.15 such a file loads up to a baseline of 52 MiB and is
  `index_too_large` above (ADR 0019, As built 2026-12).
- The listings of folders, trees, are read and written within the same budget since 2026-12
  (#87). restic bounds a tree only by the 32-bit length of its pack header entry. The plugin
  reads a tree of up to 128 MiB as stored and a data blob of up to 64 MiB, and refuses an index
  entry beyond these, or one that claims more than 128 MiB decompressed, with `blob_too_large`
  and the blob's ID before the blob is asked for (`Format\Pack\PackReader::max_length()`);
  `Backend\RestBackend` refuses a range longer than a whole file of its kind, so that no
  caller's length widens the cap of the answer. A tree takes the path of a data blob to be
  downloaded and opened (`MemoryBudget::loaded_blob()`) and a check of its own to be decoded:
  node by node (`Format\Tree\TreeCodec::decode()`), each node only where what decoding it
  takes, counted from its characters (`TreeCodec::parsing()`, measured on PHP 8.3 to 8.6), fits
  beside the memory in use (`Repository::tree_guard()`), since what a tree takes once decoded
  grows with its entries rather than its bytes. Decoded as a whole, a tree held its text, every
  node decoded and every `Node` at once, about 3.3 KiB for an entry of 400 bytes; node by node
  about 1.4 KiB. Either refusal is `tree_memory` with the tree's ID; the snapshot browser keeps
  its cache of trees within the request's memory. A backup counts what writing a folder's
  listing takes, the listing and the three strings of sealing it (`MemoryBudget::tree_write()`),
  once it has uploaded an open pack of listings that the listing would not join
  (`BlobStore::make_room()`), and refuses the folder with `backup_folder_memory`, or with
  `backup_folder_too_large` where its listing would be longer than the plugin reads back, both
  with the folder's path and before its entries are read. It reads the folder's listing in the
  parent snapshot only where three packs of its size fit beside its nodes and lets it go once the
  folder is written; a listing that does not fit is no listing, and the folder's files are read
  again. Under 128 MiB beside WordPress (34 MiB), a folder of 30,000 files is restored, checked,
  pruned and browsed with up to 64 MiB in use, where it ended in PHP's fatal error from 42 MiB,
  and backed up with up to 68 MiB, where the fatal error came from 62 MiB; one of 50,000 files
  ended in the fatal error with WordPress alone on every path, and is now restored, checked,
  pruned and browsed with up to 36 to 40 MiB in use, while a first backup of it, which holds an
  open pack of its files beside the listing, stops with `backup_folder_memory` there.
- The cache file has a new layout. A cache of the old layout is not recognised and is built
  again, once.
- Prune and check now examine and rewrite index files pack by pack. Per-file summaries are
  committed only after the whole file validates; repeated pack records retain all their
  entries. Check validates a damaged-index fallback before adding any of its blobs.
  Prune loads its cache only under its lock and drops the blob index after marking.
- Check downloads the pack listing to the same private disk table used by prune and
  compares it in bounded batches. Duplicate server entries still use their last size.
  This adds phases and raises the check checkpoint version to 3; an earlier in-progress
  check is refused and must be cancelled and restarted. Its lock remains releasable through
  the common checkpoint-owner cleanup.
- The tree and indexed-pack sets in checkpoints still cost about 150 bytes per ID and
  their JSON serialization grows with the repository. Moving these sets and traversal
  state out of memory remains open in package 0.9, along with oversized decoded objects other
  than trees, which the budget covers since 2026-12 (above).
- Pure-PHP sealing of the cache costs about a second per million blobs in every tick. A
  faster cipher for local files is possible later; it would add a second construction to
  review.

## Alternatives considered
- **A sorted file on disk with a sparse table in memory.** Memory would no longer grow
  with the repository, but every lookup would read and authenticate a block from disk,
  tens of seconds of pure-PHP MAC per backup, or the cache would have to stay unencrypted.
- **Shorter records with truncated IDs.** A truncated ID that matches by chance or by
  design makes the backup skip a blob that is not stored.
- **A keyed hash for the bucket.** PHP's fast hashes are not designed against chosen
  inputs, and the one that is, SipHash, needs the sodium extension, which the engine does
  not require ([ADR 0027](0027-poly1305-in-pure-php.md)).
- **Only a preflight estimate.** It would say clearly that a site is too large; it would
  not make the plugin work for it.
