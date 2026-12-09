# 0036 · Plan selected files before restoring into an owned staging directory
Status: accepted
Date: 2026-11-12

## Context
The first engine restore has one selected subpath and writes files while traversing the
snapshot. It does not hold a repository lock, require an empty target, estimate the disk
space needed, or record links separately. The browser needs several paths without basename
collisions, useful progress, and recovery after a killed request.

## Decision
- A selection contains one to 256 absolute snapshot paths, each bounded to 4096 bytes and
  256 components. Validate all inputs before removing duplicates and descendants of an
  already selected path. Preserve each selected entry's original path below staging;
  two files with the same basename in different directories must remain distinct.
- `start()` records the run identity locally before its first repository lock. Planning
  and restore read under a shared lock, kept as backups keep theirs: the server is asked
  for the lock once per `advance()` call, at its start, and before and after a refresh.
  Inside the call only the clock is compared with the time the lock was taken or
  refreshed: a lock that is due is refreshed, and a lapsed one stops the call. A lock that
  falls due inside a call is asked for before it is replaced, and a missing one stops the
  call: a refresh writes a new lock whether or not the old one is still there, so it would
  otherwise hide a removal by another client from every later call. After a lock gap,
  reacquire it at the start of a call, verify that the snapshot remains, and load the
  current index: cooperating prune may have moved blobs to different packs without
  changing their content IDs. The checkpoint names the new lock only after the snapshot
  was seen under it, so a call that ends in between is followed by one that looks again.
- A first resumable traversal validates the selected entries and counts files and bytes.
  It must also find every requested path. It writes no restored file until the complete
  selection and available space have been checked. Throttle applies during both traversals.
- The caller supplies an empty job-owned target and a separate private work directory.
  Bind resumed work to the target's canonical path and identity; refuse symlinks and
  unexpected replacements. The canonical path is read with PHP's whole cache of real paths
  cleared (2026-12-02): each tick checks the bound directories first, and a parent that
  another process replaced with a link went unseen before, as device and inode stay. All
  writes, seeks, truncations and checkpoint publications are checked. A local nonblocking
  lock must serialize requests, with the checkpoint reread after acquiring it so an older
  PHP object cannot overwrite newer progress.
- Before a file's first write, persist its intent. Resume truncates only that owned partial
  file to its committed byte offset. A completed file must match its declared size and
  every blob must authenticate and match its ID. Checkpoints advance only after successful
  writes. Recorded metadata must remain available for the separate apply planner.
- Staging is owner-only. A staged file is `0600` and a staged directory `0700`, whatever
  mode the snapshot recorded; the original mode is kept in the report for the apply step.
- Links and special nodes are report entries, never created in staging. Report appends
  need a committed offset so a killed request cannot duplicate entries. Completion,
  cancellation and failure release the repository lock, including a lock left by a killed
  acquire or refresh. Expiry and removal belong to the staging job layer in phase 2.3.

## Components
- `Selection` validates the complete path list and removes overlapping selections. It
  tests component boundaries: `/a` does not select `/another`, and `/a-b` sorting between
  `/a` and `/a/child` cannot make the child a second independent restore.
- `Names` applies destination rules. Unix retains ordinary raw filename bytes, including
  names that Windows cannot represent. Windows rejects invalid characters, alternate data
  streams, leading ASCII spaces, trailing spaces/dots, invalid Unicode, long components
  and reserved device names, including superscript COM/LPT digits and the `CONIN$`/`CONOUT$`
  [console handles](https://learn.microsoft.com/en-us/windows/win32/api/fileapi/nf-fileapi-createfilea#consoles).
  Device names with spaces before an extension, console names with extensions and names
  containing `~` are conservatively refused on Windows to avoid device/short-name aliases.
  A key made with simple, one-to-one case folding supports collision checks: Windows
  compares names character by character, so a sharp s and "ss" stay distinct there.
  Every node of a visited directory must be a safe path component (not empty, `.`, `..`,
  and without `/` or NUL). The limits of the destination, such as the component length,
  apply only to entries that are visited, by the rules of the destination platform: an
  unselected sibling is never written and cannot exceed them.
  These rules follow [Microsoft's filename documentation](https://learn.microsoft.com/en-us/windows/win32/fileio/naming-a-file).
  Leading ASCII spaces follow [Microsoft's whitespace rules](https://learn.microsoft.com/en-us/troubleshoot/windows-client/shell-experience/file-folder-name-whitespace-characters);
  padded devices follow the conservative [CPython reserved-name check](https://github.com/python/cpython/blob/main/Lib/ntpath.py).
  They are unit-tested without claiming a real Windows filesystem acceptance run.
- `BlobBatch` groups consecutive, contiguous ranges of the same pack in file order,
  limited to 16 MiB and 128 blobs, and to what the memory left can take (As built below).
  Repeated, reordered, separated or cross-pack blobs end the group. Each result separately
  authenticates and matches its content hash. Data chunks retain restic's 8 MiB maximum;
  metadata is checked before a download, and a response must have exactly the requested
  length. One downloaded group is held at a time, and its blobs are handed to the writer
  one at a time, each let go once it is written.
- A compressed chunk may be stored larger than its content, up to libzstd's bound for
  8 MiB (`Compression::bound()`) and the 32 bytes of encryption (`BlobBatch::max_length()`).
  restic compresses every data blob of a compressed repository, also data that does not
  compress, and stores a full chunk of such data in raw zstd blocks, 202 bytes longer than
  itself. Planning and reading refused that length until 2026-11; it occurs in about one
  chunk in 1,800 of random data, so in about one conformance run in 200.

## Run state, reports and recovery
`RestoreRun` checkpoint version 2 has `plan`, `restore`, `complete` and `aborted` phases.
Old version 1 checkpoints are refused. A legacy single-string selection is still accepted,
but now preserves its absolute snapshot layout like a list of paths. `State` validates
required fields and integer counters and refuses checkpoints above 4 MiB. Raw path bytes
are Go-quoted before JSON encoding.

The first traversal also checks each file's declared size against its indexed data blobs,
refuses recorded backup errors, and finds every selected path. It counts at most 128 blobs
per step, persisting the current file path, blob ordinal and accumulated size. A file's
totals and traversal position advance together only after all its blobs are counted. A
lease refresh cannot publish a half-counted batch, and an interrupted batch replays from
its last committed ordinal. Free-space checks cover the target and work filesystems,
with per-entry rounding and a 16 MiB reserve. They are an
estimate, not a reservation: every later write is still checked. One decoded tree is cached
at a time and its names are validated once per path, avoiding a directory-wide scan for
every file. Unselected siblings are passed over inside one step and do not get a
checkpoint each. Index loading compares the clock with the lease between index documents
and refreshes a lock that is due; it sends no lock request otherwise. An ordinary tick
sends one lock request, a tick that refreshes at its start two, and a tick that refreshes
later three: its start, the lock that is due and the lock that replaced it.

`Files` checks directory identity, parent components and regular-file identity, rejects
symbolic and hard links, completes short writes and checks seeks/truncation/flush/close.
A persisted directory or file creation intent allows the narrow gap between creating an
entry and saving its identity to be replayed. A committed partial file binds device/inode
and cannot silently grow missing bytes with a sparse truncate. This relies on a private
job-owned directory: PHP has no portable openat/no-follow primitive protecting against
another local process that controls those directories. `Files::open()` creates files
under a umask of `077` and sets `0600` on every open, so no staged file, report or
checkpoint exists with a wider mode, also when a request is killed right after creating it.
A `start()` that was killed while it published its first checkpoint leaves only
`restore.json.tmp`; the next `start()` removes it, because without `restore.json` no run
exists. Beside a published checkpoint the directory belongs to a run and is refused.

Aborting still attempts repository-lock cleanup if publishing the aborted checkpoint fails;
even a second cleanup failure cannot replace the original checkpoint error.

`entries.jsonl` stays beside `restore.json`, outside the payload. Each selected node has
its original path, type, mode, mtime, size and raw link target; every entry is committed
once. Payload modes are fixed: `0600` for files and `0700` for directories. They never
carry the group, other or special bits of the snapshot, and they keep the owner access
that checkpoints, downloads and the later apply need. Original modes remain
in the report for the separate apply operation. Uncommitted report suffixes are truncated
on resume; the report is never accumulated in checkpoint memory.

Unit tests resume after each unit, replay creation and write gaps, and cover stale objects,
replaced destinations, lost/repacked repository state, lock gaps during reads, throttling,
low disk space, exactly-once report entries, bounded/interrupted per-file planning and
cleanup of unrecorded locks or a failed abort checkpoint. They pin the owner-only modes,
the number of lock requests per tick, a lock removed before a refresh inside a tick and
the repeated start after a killed one. The conformance suite compares restic-created
full and selected restores, including raw names and links represented only in the report,
for the current and minimum supported restic versions: names, types, times and content
come from staging, modes from the report.
Final-head CI remains the merge gate.

## As built (2026-11)
- Free space that the host does not report, or reports as no number, is unknown, not too
  little: the run notes it in its checkpoint (`space_unknown`, absent from older
  checkpoints) and goes on, and the restore job says so in a warning. Every write is
  checked all the same. The default probe looks for `disk_free_space()` when the space is
  checked: PHP treats a function in `disable_functions` as undefined, and taking it as a
  callable in the constructor ended every restore on such a host. Free space known to be
  too little raises `StorageFailed` with the code `staging_space`.
- A file operation in the staging or working directory that the file system refuses (an
  open, write, flush, close, truncation, `mkdir`, `chmod`, `touch`, rename or removal, or an
  entry that cannot be inspected) raises `StorageFailed` with the code `staging_write`
  (`Files::WRITE_FAILED`), not a format error: the job layer reported those as damage in
  the repository. A selected path that the snapshot does not hold carries
  `restore_path_missing`. An entry that changed or is not what the run left there, and data
  from the repository that does not add up, stay format errors.
- An entry that a destination finds before the run created it, under a name that its folder
  does not list, is another entry of the snapshot, which the file system of the working
  directory takes for the same name, as casefolding and Unicode normalization do:
  `Files::alias()` reads the folder to its end and finds the entry by device and inode. The run
  stops with `StorageFailed` and the code `staging_names_equated` (`RestoreRun::NAMES_EQUATED`)
  before it writes over the first entry, and its message names both snapshot paths with every
  character outside ASCII escaped. Names that the snapshot keeps apart are not compared in PHP
  for this: only the file system knows its rule. Before, such a restore stopped with a format
  error, which the job layer reported as damage in the repository (`repository_damaged`)
  without either path (2026-12-07, issue #90). The folder is read only until the deadline of
  the tick: a reading that the deadline ends names no entry, also one that it found, and the
  run stops with `StorageFailed` and the code `staging_folder_unread`
  (`RestoreRun::FOLDER_UNREAD`), whose message names the path; it neither reads on nor writes
  over the entry. Before, the reading had no bound: a tick that PHP or the host ended in it
  recorded nothing, not even a failure, and each tick after its lease ran out read the folder
  again, without end (2026-12-07). A folder that lists the name itself keeps the
  format error, also where the file system stored an earlier entry's name in these bytes, as
  HFS+, which decomposes names, does: finding that would take a reading of the folder after
  each entry it creates. On Windows, which is not tested (docs/01), the `Names` key still
  refuses two names that differ only in simple case folding before either is written, as a
  format error.
- `start()` and `resume()` take the index cache of the jobs, as backup and check do. Only
  the index files that the cache does not cover are downloaded, and the lease is compared
  with the clock around every one of them (`IndexCache::load()` takes the callback that
  `Repository::load_index()` takes). After a lock gap the run drops its index as before
  and loads it through the cache, which is not used when an index file it covers is gone.
- A range of a pack is never a PHP string (since 2026-11-29). A restore downloads the range of
  a group, at most `BlobBatch::MAX_BYTES` (16 MiB) and `MAX_BLOBS` (128) of consecutive blobs of
  one pack, into a private file of the run in one request, and opens one blob at a time from
  that file; a check does the same with each piece of a sampled pack. Memory decides only
  whether one blob can be opened. Until then a group, and a check's piece, arrived as a PHP
  string through WordPress' HTTP API, which holds it three times, and the budget counted the
  whole range (below, and why that was given up).
  - `Backend::load_to_file()` downloads exactly the bytes of a range into a file, beside
    `list_to_file()`. `RestBackend` sends the ranged request through `HttpClient::request()`
    with the file, as for a listing: the client empties the file before each attempt, also a
    retried one, and WordPress' transports, cURL and fsockopen, write the answer into it in
    pieces of 1,160 bytes as it arrives (`WpHttpClient` with `stream` and `filename`). The
    client reads no more than the range, a byte, 4 KiB and a 64th of the range, room for the
    framing of a chunked answer (for a range of 16 MiB, 17,043,457 bytes). An answer that is
    not exactly the range is refused, a short one, a longer one and the whole object of a server
    that ignores the range alike (`BackendException`), and so are an answer whose
    `Content-Range` names another part of the object (since 2026-11-29, as for `load()`; an
    answer that names the range and holds other bytes is told by a restore when it opens its
    blobs, and by a check by the pack's hash, also for a blob that it does not open), an answer
    that does not show that it holds the range (since 2026-12, as for `load()`: only a 206 whose
    `Content-Range` names the range is read, and from offset 0 also a 200; the whole object of a
    server that ignores the range, from another offset and exactly as long as the range, was
    read until then, #95; `range_unverified`), a status that is not a success and a write that
    the disk refuses (`StorageFailed`). Every test
    double implements it, the in-memory backend in the pieces that WordPress writes.
    Measured through the integration site with both transports: a range of 16 MiB takes no
    memory that grows with it (`HttpStreamingTest`).
    `Backend::load()`, which holds a range as a string, takes a length with every offset other
    than 0 (since 2026-12): for the rest of an object from an offset no length tells whether an
    answer holds all of it, and an answer without `Content-Range`, with a value in no form of
    RFC 9110, or with `*` for the object's length took a short rest for whole (the sixth
    review's note 1). No caller asked for such a rest; an implementation refuses the call before
    any request as a programming error (`InvalidArgument`), and `RestBackend::expect_range()`
    compares a value with the range asked for alone. Until then it took for the rest only a
    partial answer (206) whose value, where it was in such a form, named an interval as long as
    the body and, where it gave the object's length, ending at its last byte. Since #95 it also
    reads a range only from a 206 whose value names it, and from offset 0 also from a 200.
  - `RangeFile` is that file: `pack-range` in the run's working directory, which is owner-only
    like the run's other files (a restore's working directory, a check's work directory). One
    file serves every range of a request and is made anew for each: what stands at its path is
    removed first, a link too, which is removed and not followed, and the copy that a chunked
    answer is decoded into; the file is created exclusively (`fopen( 'x+b' )` under
    `umask( 0077 )`) and made `0600`. It holds sealed bytes only, never a plaintext. The
    download then opens the path by name, as WordPress' transports take a file's name:
    `WpHttpClient` empties it, and the transport opens it to write, for each attempt. A link put
    at the path in that moment is followed by the transport, which writes the range into the
    file the link names (shown by the fourth review); only the site's own user can write the
    run's directory, and that user can write such a file anyway, so this grants nothing, but it
    is what lies between the removal and the read. The read refuses it: the file is read only
    once the download returned and the path is a regular file, not a link, with one name, that
    holds exactly the range (its type told from `lstat()` before it is opened, so that a FIFO is
    refused without waiting for a writer, and `lstat()` and `fstat()` compared after); nothing
    is read from a file shorter or longer than asked. A blob is read with `fread()` without
    PHP's read buffer, one string of its stored length; a check adds a piece to the pack's hash
    from the file (`hash_update_stream()`), without a string of it. The run removes the file
    when its request ends, complete or failed, and when it is cancelled; what a killed request
    left is removed by the next download, by the end of the next request, or by the
    cancellation.
  - Free space that the host reports as less than twice the range, its framing beside, refuses
    the download before it starts (`RangeFile::room()`): through the fsockopen transport a
    chunked answer is decoded into a copy beside the downloaded file, so a range takes about
    twice its size for a moment. Free space that the host does not report, or reports as no
    number, is unknown, as for staging. A range that cannot be written, a file that is not the
    one written, a file that cannot be read back, and a file that cannot be removed end the step
    with `StorageFailed` and the code `download_write` (`RangeFile::WRITE_FAILED`), with a text
    of its own that names the disk, the quota and the working directory: a problem of the site's
    disk, not of the repository, also in a check, which reports no blob as damaged for it. A
    removal that fails after another failure of the step does not replace that failure (a
    transport error stays one that the job tries again); the next request removes what is left
    before it downloads.

- What memory decides is whether one blob can be opened (`MemoryBudget::blob()`), measured
  right before the blob (`MemoryBudget::measure()`). The bound is the count and the block kept
  free beside it (below) together: the count is what the strings of opening the blob take, the
  block what the count leaves out. The count:
  - the strings of opening it: its stored bytes from the file, its ciphertext without nonce
    and tag, Poly1305's pages (a slice of 4 KiB and two arrays of its 1,024 words, the next
    made before the last is let go, twenty pages) and its plaintext, all at once while it is
    decrypted (`Crypto\Cipher::open()`); for a compressed blob then its frame beside what
    decoding takes, once the stored bytes and the ciphertext are let go
    (`PackReader::open_blob()`). Each string counts as its length and 32 bytes, the most that
    PHP 8.3 to 8.6 ask for it (`substr()` and `str_repeat()` ask for the length and 32 bytes,
    `zend_string_alloc()` for the length and 25 bytes aligned to eight), and a plaintext as
    one byte longer than its ciphertext, as `openssl_decrypt()` makes it
    (`MemoryBudget::string_size()`; `MemoryBudgetTest` measures every way at the edges of a
    page and a block);
  - a string of more than 2 MiB less 4 KiB has memory of its own, its count rounded up to the
    page that the system gives PHP (4 KiB on x86-64 Linux, 16 or 64 KiB on some arm64 and
    ppc64 kernels; read with `posix_sysconf()`, or measured once without the POSIX
    extension; PHP on Windows rounds to 2 MiB). The smaller strings go into new blocks of
    2 MiB, in the order they are made and together where they fit into 503 of the 511 pages of
    one (`PageSpace`): each new block leaves 8 pages (`MemoryBudget::BIN_PAGES`) to the small
    allocations that can land in it between the strings, a bin without a free slot taking a run
    of up to seven pages. Poly1305's pages count as kept until the plaintext is made, although
    PHP lets them go before: a small allocation in between can cut the run they leave. Those
    blocks stay counted while the blob is opened: PHP keeps a block that it emptied in a cache
    of its own, counted in its reserved memory, which it does not give back when asked
    (`gc_mem_caches()`) and from which it takes before its limit is checked;
  - decoding takes the larger of what the decoder requires free (the copies of the content that
    the loaded zstd extension holds at once, which `Format\Compression::requires()` returns,
    and the 2 MiB that the decoder keeps free beside them, which `Engine\MemoryBudget` adds to
    that figure) and what the buffers of the zstd extension that PHP has loaded take
    (`Format\Compression::buffers()`, for the version that `phpversion( 'zstd' )` reports, the one
    place that knows the versions since 2026-12): ext-zstd 0.16 to 0.18 grow a first output buffer
    of 128 KiB to the content and append it to a `smart_str` of whole pages, about twice the
    content; 0.15 appends to a `smart_string` and copies the result into a string of its own,
    three times the content (24.0 MiB for 8 MiB of content, where the decoder requires 26.0 MiB
    with its reserve since 2026-12 and required 18.0 MiB before); measured with both,
    `MemoryBudgetTest` and the boundary cases below. A buffer that goes into a block takes the
    run that the stored bytes or the ciphertext left where that is as long, as PHP then has a
    free run of it. The decoder's own guard, which cannot see those runs, counts the buffers
    that go into blocks in new blocks where that is more than their copies
    (`Compression::decoding()`, ADR 0019, As built 2026-12); the block that a read keeps free
    covers that difference, at most about 1 MiB;
  - with less room than that but at least a block, PHP is asked whether the free pages of its
    blocks take the blob's strings: they are made in the order opening makes them and at
    least as long, Poly1305's three as one run of their pages, and let go again, and the asking
    stops at the first one for which PHP takes a block, which the room has. The strings made
    before that take no new block; the others count as before. Asking costs a few allocations,
    and only when the count does not fit.

  So counted, a full chunk stored uncompressed takes 26.0 MiB (three copies of 2,049 pages
  and the block of Poly1305's pages), a full chunk that restic stored compressed in 2.5 MiB
  22.5 MiB (30.5 MiB with ext-zstd 0.15), and a blob of a few kilobytes a block, or about
  4 MiB when it is compressed, less where PHP's free pages take its strings. The index budget
  leaves at least 32 MiB once the index has loaded, more than a full chunk takes.

  Beside what it counts, a read keeps one block free (`MemoryBudget::MARGIN`, since
  2026-11-28, as the index budget and `Compression::RESERVE` keep 2 MiB): room for what the
  count leaves out: the engine's own code compiled while it reads with opcache off, the small
  allocations of a blob (its nonce and tag, Poly1305's key, objects, the small allocation in
  which PHP lists each allocation with memory of its own, 24 bytes on PHP 8.3 to 8.5 and 32 on
  8.6), the runs that PHP takes for them when a bin has no free slot outside the count's new
  blocks, and other code. Without it, any of them at the boundary ends the request with PHP's
  fatal error and no message. The price is the last block below the limit, in the windows below.

  Until 2026-11-29 the count put a blob's strings back to back into 511 pages and gave
  Poly1305's pages back before the plaintext. The fourth review read one blob in 19,007 runs at
  the production boundary (678,276 stored bytes, 166 pages for each string, in a heap whose
  free pages were used up, PHP 8.3) whose peak was a block above its count and used the block
  kept free to the byte: an allocation that the count does not see had cut the run in the block
  that the count gave the plaintext. Poly1305's pages kept and the 8 pages for bins cost a block
  for stored lengths of 659,425 to 696,319, 1,028,097 to 1,044,480 and 1,978,369 to 2,093,055
  bytes, measured over the review's sweep of 115,765 index entries (no entry counts less than
  before); full chunks, which have memory of their own, and small blobs cost nothing more. The
  fifth review's sweep found 49 entries more: compressed blobs with about 1 MB of content count
  25,216 to 169,120 bytes more (stored 120,534 bytes, content 964,016: 6,122,336 before,
  6,291,456 now), because the decoder's buffers no longer share the pages of one block.

  With memory enough a restore takes 3 to 21 % longer than before this change and a check 4 to
  14 % (the fifth review's benchmark, median of three, alternating with the version before):
  each range goes through the private file, about 0.19 ms a range for removing the old file,
  asking for the free space, creating the file and reading it back, which shows most where many
  small files take a range each (2,000 files of one blob of 4 KiB: +10 % in format 1, +16 % in
  format 2) and where blobs alternate between two packs (+19 % and +21 %).

  The count stays this detailed, and is no plain bound: the review measured three copies of the
  stored length, or the frame beside the decoder's need where that is more, and two blocks, and
  that refuses every restore row of the windows below 2 to 4 MiB earlier than this count, and in
  three rows more than a block below `main` (format 1's full chunks up to 96 MiB in use, `main`
  102; format 2's compressed full chunk up to 100, `main` 104; restic's small files up to 118,
  `main` 124).

- What the budget counted from 2026-11-26 to 2026-11-28, and why it was given up. The budget
  counted a whole range: three copies of the response while it arrived (the body that
  WordPress' Requests collects, the raw response with the headers in front, the body cut out
  of that), and every blob before the last of a group or a piece opened beside the whole range
  (`RangePlan`, since 2026-11-28). Three reviews found that count below what PHP reserves in
  some heaps: a blob before the last could take more beside the range than the blob that takes
  the most by itself; a block that PHP kept from an earlier read in the same process was not
  counted, and a restore of six blobs of an ordinary file ran into PHP's limit at the plan and
  the block kept (the third review, on 21f70ed; the same on 7fde8d9 after one earlier read).
  The analysis that followed found five more places, in the read path and in none of the
  tests:
  - the body that WordPress' Requests collects grows by appending pieces of 1,160 bytes, so a
    body of more than about 2 MiB passes through a block of its own, which PHP can keep after
    the body has moved to memory of its own: one block beside the three copies, 2,093,056
    bytes more for a response of 6 MB. The test double made the body in one allocation;
  - ext-zstd 0.15 copies its output once more (above);
  - a range in a block is a run between free runs: counting the pages of a block was not safe
    for a blob before the last of more than half the range (a range of 150 pages and a blob of
    120 needed a new block where the count said it fitted);
  - Poly1305 takes twenty pages of large allocations while it authenticates a blob, a slice of
    4 KiB and two arrays of its words (measured again for this round: 82,440 bytes beside the
    message; the analysis had said seven);
  - a bin without a free slot takes a run of up to seven pages, which cuts the free runs.
  A count that holds for a range needs a model of PHP's page allocator to be believed, and it
  cost another block or two where `main` completes a restore. A range in a file needs neither:
  what memory holds is one blob, bounded by its count and the block kept free above. Replaced
  with it: `RangePlan`, the copies of a response (`MemoryBudget::RESPONSE_COPIES`,
  `RESPONSE_HEAD`), the measure of what arrived with a range (`arrived_alone()`, `rest()`,
  `slice()`), the pieces of a check by memory (`CheckRun::SMALLEST_PIECE`) and the warning
  `pack_unread`.

- A restore with memory enough sends the requests it sent before, and with memory short the
  same while every blob fits: a group is as large as the transfer allows. With a budget each
  blob is counted against the memory left, measured right before: a first blob
  that does not fit is refused before anything is downloaded, with `IndexTooLarge` and the code
  `restore_blob_memory`, and a later one that does not fit ends the group before it, so that it
  is the first of the next group, which is then refused before its download unless memory was
  freed meanwhile. Once a group has arrived, each blob is counted again before it is opened,
  and a blob that no longer fits, because other code took memory while the group arrived or
  while the blobs before it were written, is refused the same way, after the download, instead
  of running into PHP's limit. A block that the group's own earlier blobs emptied is not such
  memory: PHP keeps an emptied block in its cache, counted in its reserved memory, and takes it
  for the next blob's strings that go into blocks, never for one with memory of its own. Where
  PHP's reserved memory grew by whole blocks since the plan and the memory in use by less than a
  block (`MemoryBudget::kept()`), the budget asks PHP whether its free pages take the blob's
  strings (`MemoryBudget::blob()`) also with less than a block of room: the strings that PHP
  places without reserving more count no block, and the asking stops at the first one for which
  it takes a block, which the block kept free then holds, below PHP's limit. Since 2026-12 a
  reader with less than a block of room has PHP give back first, and asks after that
  (`BlobBatch::still_fits()`, and `CheckRun::fits()` once for a piece): pages that PHP keeps
  after other code let small strings go are growth that `kept()` takes for such a block, and in
  a heap with no free slot in the bins of the count's own small allocations and no free page
  those allocations took the block kept free before the asking took one more. Built on PHP
  8.3.31 with four blocks of other code's strings let go (package I, the sixth review's note 2),
  both readers ended in PHP's fatal error in `MemoryBudget::placed()` for blobs of 1 and 1.9 MB;
  giving back first lets go of those pages, and the same heaps read the blobs. Counted without
  PHP's free pages every blob opens a block (Poly1305's pages), so with less than a block of
  room none fitted without the asking: where `kept()` finds no block, a reader gave back for
  such a blob before as well, and only the order changed; where it finds one, PHP now gives back
  once more, once a piece of a check and once a blob of a restore, about 1 ms in a heap of
  100,000 freed small strings. Pages of small strings still in use stay through the giving back,
  and `kept()` can still take them for a block: the corner stays possible where such a heap also
  has no free slot in those bins and no free page, which was not built. Until 2026-11-29 a
  group at the boundary of its largest blob could be refused after its download because of that
  block: the fourth review measured it in heaps whose free pages were used up (8 blobs of
  600,000 bytes, 16 of 300,000), and on some builds of PHP 8.4 to 8.6 in this repository's own
  boundary case; a check left those blobs unverified. Until 2026-11-30 the same happened where
  the plan, or a check at a piece's first blob, fitted only once PHP gave back: the read's mark
  was taken before, the giving back lowered the reserved memory below it, and a block that a
  blob of the group then emptied and PHP kept brought it back only to the mark (the fifth
  review: 7 to 8 of 34 such restores refused after the download, 1 to 8 of 34 checks with
  blobs unverified). Every giving back now lowers the mark to what PHP reserves afterwards
  (`MemoryBudget::lowered()`); `ReadMemoryTest` makes that history in 16 cases (the fixture's
  `freed`), which on PHP 8.3 to 8.6 read in one request or are refused before the download, and
  verify every blob or open none (the sixth review saw two of the eight check cases open none in
  some runs on PHP 8.3, where the giving back reached only what PHP reserved as the read began).
  A check measures each blob the same way (`CheckRun::fits()`), and opens a blob only where its
  count and the block kept free fit what PHP has left after the piece's one giving back: in a
  pack of blobs of different sizes, where that lies between their counts, it verifies the
  smaller ones and reports the others as not verified (`pack_memory`). That needs no memory
  kept by other code: any limit that leaves the room between their counts does it, and so does
  the check's own data where, made after other code let small strings go, it took slots among
  them, so that PHP keeps their block through the giving back: the fifth review's case on
  PHP 8.6 (4 MiB left after the giving back, two blobs of 1.5 MB counting 6 MiB each left
  unverified beside two of 100,000 bytes). The decoder still measures before it
  decodes, and its refusal is `restore_blob_memory` as well, the third moment of that code
  with no other code involved: the count is that of a blob as restic writes it, one frame that
  declares its size, and for any other frame the decoder's own guard decides once the range is
  there, as for a frame without a declared size whose window takes more than its content (restic
  writes one only below 256 bytes, with a window of 1 KiB) or a blob of several frames
  (`RestoreBlobBatchTest`, `CheckTest`: a second frame of 64 MiB window refused, a check's
  `pack_memory`, no damage). The job's log names the moment of a refusal (`moment`:
  `before_download`, `after_download` or `decoding`, 2026-11-30). Only when a blob would not
  fit does PHP first give back the pages
  that freed strings keep for reuse (`gc_mem_caches()`), as it does itself before it refuses an
  allocation: that call walks every free slot of the heap and took up to 5 ms in a heap that
  many small strings had cut up. The plaintext of a blob is handed to the writer, which keeps no
  reference to it, and is let go before the next blob is opened; until 2026-11 a generator
  yielded it, and its value and the caller's loop variable kept it while the next blob was
  decoded. The staged files are the same byte for byte.

  Each term of the count has a test that fails without it, at the boundary that a job meets on
  a host (`ReadMemoryTest`, `tests/Fixtures/memory/boundary.php`): after an earlier read of the
  same blobs in the same process, PHP's limit, which the budget takes as its own, leaves the
  count of the blob that takes the most and the block kept free, and the read must open every
  blob without PHP's fatal error and with no more than that at its peak, in a quiet heap, with
  small strings made and let go while a range arrives, in blocks cut up by strings of 1 MiB,
  and in blocks without a free run of the longest blob's size: the six blobs of the third
  review; a full chunk stored, compressed and in raw zstd blocks; stored bytes 1, 4 and 7 bytes
  beyond a page, in blocks and with memory of their own; frames of 4,071 bytes beyond a page,
  whose plaintext `openssl_decrypt()` makes a byte longer; a compressed blob that fits only
  because PHP's free pages take its strings. They run with ext-zstd 0.18 and, on PHP 8.3.31,
  with 0.15.2. Memory that other code keeps once a range has arrived ends a restore with
  `restore_blob_memory` and leaves the blobs of a check that no longer fit unverified.

  In the windows, measured on 2026-11-29 on the head that merges `main`, and again on 2026-11-30
  after the fourth review with the same outcome and requests in each of the 280 runs
  (`windows.py` with `tests/Fixtures/memory/read.php`, and `restic_window.php` on a repository
  that restic 0.20.0 wrote in format 2), a restore that `main` completes is refused only in the
  block kept free: a file of full chunks in format 1 at 102 MiB, and the small files of restic's
  repository at 124 MiB, with `restore_blob_memory`. Every row that reads groups of several
  blobs completes wherever `main` completes, and in the requests that it sends with memory
  enough, where 7fde8d9 sent up to 200 for a file of 200 blobs. The windows fill the memory to a given
  reserved figure once the restore has planned, in steps of 2 MiB from 88 to 126 MiB, under
  `memory_limit = 128M` with opcache off, and read with every response but a range of a pack
  held three times as WordPress holds it; each cell is the largest figure at which the restore
  completed, what came above it, and the requests for the file where it completed. Every file
  was restored byte for byte wherever it completed, and `decompression_limit` at 126 MiB is a
  tree or a snapshot that does not decode beside so much memory in use, on every tree.

  | Row, 128 MiB | `main` (177d10d) | 7fde8d9 | Now |
  | --- | --- | --- | --- |
  | Format 1, two full chunks | up to 102 MiB; fatal error from 104 (2 requests) | up to 100 MiB; `restore_blob_memory` from 102 (2 requests) | up to 100 MiB; `restore_blob_memory` from 102 (2 requests) |
  | Format 1, one full chunk | up to 102 MiB; fatal error from 104 (1 request) | up to 100 MiB; `restore_blob_memory` from 102 (1 request) | up to 100 MiB; `restore_blob_memory` from 102 (1 request) |
  | Format 1, two chunks just under 8 MiB, one group of 16 MiB | fatal error from 88 | up to 100 MiB; `restore_blob_memory` from 102 (2 requests) | up to 100 MiB; `restore_blob_memory` from 102 (1 request) |
  | Format 1, 200 small blobs | up to 112 MiB; fatal error from 114 (2 requests) | up to 120 MiB; `restore_blob_memory` from 122 (2–8 requests) | up to 122 MiB; `restore_blob_memory` from 124 (2 requests) |
  | Format 2, two full chunks that do not compress | up to 92 MiB; `decompression_limit` 94–102; fatal error from 104 (2 requests) | up to 98 MiB; `restore_blob_memory` from 100 (2 requests) | up to 98 MiB; `restore_blob_memory` from 100 (2 requests) |
  | Format 2, one full chunk that does not compress | up to 92 MiB; `decompression_limit` 94–102; fatal error from 104 (1 request) | up to 98 MiB; `restore_blob_memory` from 100 (1 request) | up to 98 MiB; `restore_blob_memory` from 100 (1 request) |
  | Format 2, three full chunks that compress, one group | up to 88 MiB; `decompression_limit` 90–104; fatal error from 106 (1 request) | up to 104 MiB; `restore_blob_memory` from 106 (1–3 requests) | up to 104 MiB; `restore_blob_memory` from 106 (1 request) |
  | Format 2, one full chunk that compresses | up to 104 MiB; `decompression_limit` 106–120; fatal error from 122 (1 request) | up to 104 MiB; `restore_blob_memory` from 106 (1 request) | up to 104 MiB; `restore_blob_memory` from 106 (1 request) |
  | Format 2, 200 small blobs | up to 120 MiB; fatal error from 122 (2 requests) | up to 122 MiB; `restore_blob_memory` from 124 (2–200 requests) | up to 122 MiB; `restore_blob_memory` from 124 (2 requests) |
  | Format 2, 128 blobs of 100 KiB, one group | up to 114 MiB; fatal error from 116 (1 request) | up to 122 MiB; `restore_blob_memory` from 124 (1–128 requests) | up to 122 MiB; `restore_blob_memory` from 124 (1 request) |
  | restic 0.20.0, 250 small files | up to 124 MiB; `decompression_limit` at 126 | up to 122 MiB; `restore_blob_memory` at 124; `decompression_limit` at 126 | up to 122 MiB; `restore_blob_memory` at 124; `decompression_limit` at 126 |
  | restic 0.20.0, files of 24 MiB, 30 MiB of text and 8 MiB | up to 110 MiB; `decompression_limit` 112–118; fatal error 120–124; `decompression_limit` at 126 | up to 112 MiB; `restore_blob_memory` 114–124; `decompression_limit` at 126 | up to 110 MiB; `restore_blob_memory` 112–124; `decompression_limit` at 126 |
  | Check, format 1 | up to 94 MiB; `index_too_large` from 96 | up to 94 MiB; `index_too_large` from 96 | up to 94 MiB; `index_too_large` from 96 |
  | Check, format 2 | up to 92 MiB; fatal error at 94; `index_too_large` from 96 | up to 94 MiB; `index_too_large` from 96 | up to 94 MiB; `index_too_large` from 96 |

- What the budget lets through is decoded without a refusal for memory (2026-11-26), unless
  other code took memory while it arrived, or a frame needs more than its size says, as below.
  Until then the budget counted lengths. The decoder, which measures the memory left once more
  before it decodes (ADR 0019), could then find less than the budget had left for it: PHP had
  reserved more for the copies than their lengths, kept the pages of small strings that the
  request had let go, or put a string of about 1 MiB into a block of its own. A blob read with
  exactly what the budget says it takes left beside the memory in use (`ReadMemoryTest`,
  `tests/Fixtures/memory/boundary.php`) ended a restore after its download, and a check
  reported it as damage:

  | Blob read at the boundary of the budget | Restore before | Check before | Both now |
  | --- | --- | --- | --- |
  | Full chunk in raw zstd blocks | `decompression_limit` | `blob_corrupt` | read |
  | The same, small strings made and let go while it arrives | fatal error in `Cipher::open()` | `blob_corrupt` | read |
  | Full chunk that compresses three times | `decompression_limit` | `blob_corrupt` | read |
  | The same, small strings while it arrives | `decompression_limit` | `blob_corrupt` | read |
  | 1.5 MiB that compresses, small strings while it arrives | `decompression_limit` | `blob_corrupt` | read |
  | 1.5 MiB that compresses, blocks cut up by strings of 1 MiB | read | read | read |
  | 1.1 MiB uncompressed, blocks cut up | fatal error in `Cipher::open()` | fatal error | read |
  | 200 bytes in a frame without a declared size, as restic writes it | `decompression_limit` | `blob_corrupt` | read |

  Now the budget counts what PHP reserves, and the decoder finds what the budget found
  before the download, less what is alive now. A refusal that the decoder still makes is an
  `InsufficientDecodingMemory`, a limit of the host and not damage. A restore reports it as
  `restore_blob_memory`, after the download. A check leaves that blob unverified and goes on
  reading the pack (below). An index file, a snapshot or a tree that a check cannot decode
  in the memory left stops it with `decompression_limit`, as an index that does not fit
  stops it, instead of a finding of damage; an index file is not left out of the index
  either, which would report its blobs as missing. The decompression limit of ADR 0019 is
  unchanged: content beyond 128 MiB, and a frame that declares more, are refused before they
  are decoded. A data blob whose header entry claims more than restic's chunks of 8 MiB is
  damage: the restore refuses it before the download (`repository_damaged`), and a check
  reports it as `blob_corrupt` (2026-11-27; it was counted as a blob too large for the
  memory left). Since 2026-12 a tree that a check cannot read in the memory left stops it
  with `tree_memory` instead of `decompression_limit` (ADR 0031).

- A check reads its sampled packs in the same budget, and memory keeps a blob from being
  opened, never a pack from being read (2026-11-27). Since 2026-11-29 the pack goes into the
  check's private file: the length of its header and its header first, as before, then every
  byte of it in pieces of 8 MiB (`CheckRun::READ_PIECE`) that hold whole blobs, a blob larger
  than a piece in a piece of its own, and the rest of the pack after its blobs in one more;
  the pieces are the same whatever memory is left. Each piece is added to the pack's hash from
  the file and its blobs are opened from the file one at a time; a blob that does not fit,
  measured right before it, or that the decoder cannot decode in the memory left, is hashed
  with its piece but not opened. The pack stays in pieces rather than one request because a
  long request is what a host and the HTTP layer's time limit cut, and a slow connection
  takes a pack of 16 MiB in pieces where it could not in one request; the pieces cost no
  memory now, and their number is the one of a check with memory enough. The findings are the
  ones of before, in their order: `pack_hash` alone when the content does not match the
  pack's name, then a header that cannot be read, then what the header and the blobs show,
  each blob that failed as `blob_corrupt`. Only a pack whose name and header are right
  reports the blobs it did not open, as the warning `pack_memory` ("1 of the 21 blobs of the
  pack could not be opened in the memory that PHP has left and was not verified"); those
  blobs may still be damaged, and the text names raising PHP's memory limit and checking
  again first, and restic on another computer second. Its header is compared with the index
  entry by entry, the content length of a compressed blob included, as restic compares them
  (since 2026-11-28; a header and an index that gave a blob different content lengths passed
  the check with memory enough and, with memory short, became `pack_memory`, which says that
  the header matches the index): such an entry is `pack_header` whatever memory is left, and
  its blob is not opened. Since 2026-12 the header and the index's entries for the pack are
  also compared as sets, from both sides: while the check walks the index file by file it takes
  for each pack the sum, modulo 2^56, of the first seven bytes of the SHA-256 of each entry's
  type, ID, place and lengths, which does not depend on the entries' order, and the header's
  entries must give the same sum and number. Until then an entry was compared only where the
  location that the index keeps for its blob is this pack: a header that listed a blob that the
  index has in another pack, while the index listed another blob at its place, passed (the third
  review's finding 5), and a blob in two packs was compared in one. A pack that several index
  files list is compared with the first of them, as its number of entries is
  (`pack_in_several_indexes`). The sum adds about 18 bytes to each pack of the check's state:
  about 180 KB for a repository of 10,000 packs, where the packs took about 850 KB. From 2026-11-27 to 2026-11-28 the pieces were halved while three
  copies of one did not fit, down to 512 KiB, and a pack of which not even that fitted was
  the warning `pack_unread`; the warning is gone. Until 2026-11-27 a check that found a blob,
  or the rest of the pack after its blobs, too large for the memory left reported the pack as
  `pack_memory` before reading it, and the rest grows with damage: a pack whose header could
  not be read, or whose length was wrong, was read as one rest, so with 12 MiB left a damaged
  pack became the warning where the same pack undamaged was verified.

  What reading a pack's header takes is counted before it is read (since 2026-12, the third
  review's finding 3; `CheckRun::header_fits()`): the sealed header opened as a blob of that
  length is (`MemoryBudget::blob()`: the header read from the file, its ciphertext, Poly1305's
  pages and its plaintext), and beside it 352 bytes for each entry that so many bytes can hold
  (`CheckRun::ENTRY_MEMORY`, at least 37 bytes an entry) in small allocations, which take the
  pages that the opening's strings leave in their new blocks and count page by page beyond them
  (`PageSpace::fill()`), against the memory left beside the block kept free, measured right
  then, and once more after PHP gave back what it keeps. A header of a few entries so counts what
  its opening does, a block where PHP's free pages do not take its strings, and with less than a
  block left a header is not read, as no blob is opened then. What the
  check holds for an entry was measured on PHP 8.3.37, 8.4.28, 8.5.13 and 8.6.0 with headers of
  100,000 and 400,000 entries: 332 bytes in use, and no more reserved, for the entry, its status
  and its place among the blobs not opened, the same on every version; a place among the failed
  blobs takes 16 bytes more. Where the header does not fit, it is neither downloaded nor read:
  the pack is read for its hash alone, in the pieces of a header that cannot be read, so that a
  damaged pack is still `pack_hash`, and a sound one is the warning `pack_header_memory` ("The
  header of the pack does not fit into the memory that PHP has left and was not read, so the
  blobs of the pack were not verified; the pack matches its name. …"). The length of the header
  comes from the last four bytes of the pack, before anything is authenticated, and a damaged
  pack can claim up to 16 MiB: such a claim is counted like any other.

  Until then the header and its entries were read outside the budget, as before #69: its length
  and its bytes went through the file, but the decrypted header and the entries were held in
  memory, about 280 bytes an entry, and they set the peak (`header_memory.php` of the third
  review):

  | Entries of the header | Header | Peak while it is read |
  | ---: | ---: | ---: |
  | 15,000 | 0.53 MiB | 4.0 MiB |
  | 50,000 | 1.76 MiB | 16.0 MiB |
  | 100,000 | 3.53 MiB | 33.1 MiB |

  Measured with PHP's real limit of 128 MiB in a process of its own, a check of a pack of 50,000
  blobs of 100 bytes, with other code's small strings filling the memory to a baseline once the
  index has loaded (`ReadMemoryTest`, `tests/Fixtures/memory/header.php`): before 2026-12 the
  pack was verified up to a baseline of 106 MiB, read with no blob opened (`pack_memory`) at 108
  and 110 MiB, and ended in PHP's fatal error from 112 MiB; now it is verified up to 104 MiB and
  is `pack_header_memory` from 106 MiB, with no fatal error, in two runs. The count is above the
  peak, as the ciphertext and Poly1305's pages, counted beside the entries, are let go before the
  entries are made: 22.3 MiB for that header, whose reading took 16.5 MiB. The same pack cut short
  so that its last four bytes claim a header of 6 to 10 MiB ended in the fatal error from a
  baseline of 114 MiB in one run and of 116 MiB in another (the cut, and so the claim, is drawn
  anew for each run); now it is `pack_size` and `pack_hash` at every baseline from 96 to
  116 MiB. Until 2026-12 a default pack of the plugin's writer of files of 100 bytes held
  99,273 entries; such a pack did not reach its check: under 128 MiB beside what WordPress had
  reserved (34 MiB), decoding its record in the index file ended the loading of the index in
  PHP's fatal error before the budget measured again, also under 96 MiB; under 160 MiB the
  index was `index_too_large`, and from 192 MiB it loaded and the check verified the pack.
  Since then the writer closes a pack at 2,000 blobs, whose header a check counts as about
  1 MB (ADR 0031, As built 2026-12).

  The second review's damage matrix, run again on 2026-11-29 on this head: one sampled pack in
  four shapes (40 blobs of 400 KiB; 20 of 400 KiB and a full chunk; 200 of 3 KB; format 2, 20
  random blobs in raw zstd blocks and 8 MiB of text), 17 kinds of damage (none; a bit in the
  sealed header; the header length 0xffffffff, +1 and −1; cut short by 64 bytes, by 1 byte and by
  half; 8 MiB and 1 byte appended; a bit in the first, middle and last blob; 4 KiB of zeros
  across two blobs; and as a writer's faults a wrong ID, a stored length 16 bytes short, and
  9 MiB of content claimed), 9 rooms from 0.5 to 40 MiB, with the budget alone and with PHP's
  own limit at the budget's: 1,224 runs, none of them ended by PHP's fatal error, no error on a
  sound pack, and an error on every damaged pack whatever room was left, but for the wrong ID
  where the room leaves less than a block beside the block kept free (up to 3 MiB): that damage
  shows only when the blob is opened, and the pack is `pack_memory`, which says that its blobs
  were not verified and may still be damaged (32 runs). Each pack was read in the same requests
  at every room. On 7fde8d9, in the same matrix, a damaged pack had no error behind
  `pack_unread` in 160 runs, wherever the room left less than a block beside the block kept,
  and a pack took from 3 to 53 requests depending on the room.

## Remaining release work
This engine is not yet a WordPress restore feature. Jobs, the browser, downloads and expiry
follow in phases 2.2–2.5. Full-job memory under 128 MiB remains a separate release gate;
bounded blob groups do not bound every decoded index/tree document or the decompressor's
allocation before checking its output size. Windows name rules are unit-tested, not a
claim of real Windows filesystem acceptance.

One known cost remains for later work; the other one of phase 2.2, the index loaded again
in every tick, is gone since the restore job hands in the index cache (As built above):

- One decoded tree is kept at a time. After the traversal returns from a child directory
  the parent's tree is downloaded, decrypted and decoded again, so a directory with N
  subdirectories is fetched N + 1 times in each of the two passes.

Two packages remain from the reads of 2026-11-29 (As built above):

- A blob is opened whole: a full chunk takes its stored bytes, its ciphertext and its
  plaintext at once while it is decrypted, 26.0 MiB as counted. Decrypting and authenticating
  it from the private file in pieces, as AES-CTR and Poly1305 both allow, and writing its
  plaintext out in pieces would bound a read by a piece and what decoding needs; that changes
  `src/Crypto`.
- A tree, and a data blob that the snapshot browser reads, are loaded by
  `Repository::load_blob()` as a string through the HTTP API, three copies while they arrive,
  and opened without asking the budget.

## Alternatives considered
- Flatten selected basenames: unrelated selections can overwrite each other.
- Keep every file's complete contents in memory: memory grows with the file size.
- Hold the range of a group in memory and count what reading it takes (2026-11-26 to
  2026-11-28): the count needs a model of PHP's page allocator to hold, and it cost a block or
  two where the version before restored; a range in a private file needs neither (As built).
- Download a check's pack in one request into the file: a long request is what a host and the
  HTTP layer's time limit cut, and a slow connection takes a pack of 16 MiB in pieces where it
  could not in one request; the pieces of 8 MiB cost no memory now.
- Coalesce every location of one pack regardless of file order: requires reordering or
  retaining unrelated plaintext, complicating bounded resumable writes.
- Create snapshot links while staging: later code could follow them outside the target.
- Reuse an index after a lock gap: a concurrent prune can invalidate its pack locations.
