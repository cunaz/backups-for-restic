# 0019 · Repository format version 1 for new repositories; exact restic chunker
Status: accepted (revised after the Milestone 0 measurements)
Date: 2026-11-09

## Context
Repository format version 2 adds zstd compression for blobs and for index, snapshot and lock
files. PHP has no zstd support without the rare `ext-zstd` extension, so a version-2
repository written by restic cannot be read by the native engine. Milestone 0 showed that
this holds even with `restic backup --compression off`: in format 2, restic compresses
index and snapshot files unconditionally (restic 0.19.1, `SaveUnpacked`). A version-2
repository without compressed files does not occur in practice. For chunking, restic uses a Rabin content-defined chunker with a
per-repository polynomial; any split into blobs ≤ 8 MiB is format-valid, but only the exact
algorithm deduplicates against snapshots written by restic.

## Decision
- The plugin **creates repositories with format version 1**: no compression anywhere; every
  file remains readable by the plugin and by every restic release since 0.9.
- Connecting to an existing repository is allowed for version 1, and for version 2 only when
  `ext-zstd` is available; otherwise the wizard refuses with an explanation. In version 2
  the plugin writes uncompressed blobs and plain-JSON unpacked files, which restic accepts;
  the conformance suite verifies this in its zstd job.
- The documentation states plainly: **do not run `restic migrate upgrade_repo_v2` or
  `prune --repack-uncompressed` on a repository used by the plugin** unless `ext-zstd` is
  installed; the Doctor checks the repository version on every unlock.
- The chunker is restic's: Rabin fingerprint, 64-byte window, degree-53 polynomial from the
  repository config, minimum 512 KiB, maximum 8 MiB, split mask `(1 << 20) − 1`; the
  polynomial for new repositories is generated with the same GF(2) arithmetic and Ben-Or test.
- A benchmark gate in Milestone 0 (≥ 5 MB/s without JIT) decides whether a documented
  fallback is enabled: chunk only files larger than 8 MiB and the database stream, store
  smaller files as one blob each. The fallback is format-valid and costs only cross-engine
  deduplication of mid-sized files. Measured: 24 MB/s without JIT, so the fallback stays
  off (docs/benchmarks/2026-11-milestone-0.md).

## Consequences
- Database dumps and PHP code are stored uncompressed (uploads are already compressed
  media). Deduplication still removes unchanged content.
- Operators who later move to the restic CLI can upgrade the repository format once they no
  longer use the native engine.
- Chunk-boundary parity with restic is testable and tested.

## Alternatives considered
- **Version 2 with uncompressed writes**: valid, but one CLI command away from an
  unreadable repository.
- **Implementing zstd in PHP**: out of scope by an order of magnitude.
- **A simpler chunker (fixed-size or Gear)**: faster, but loses deduplication parity with
  restic and complicates the fallback story; kept only as the measured fallback above.

## As built (2026-11)
- The refusal is in the unlock step, which the wizard's unlock job and every other job
  run (`Jobs\Backup\BackupSteps::unlock()`): a repository of format 2 on a server without
  `ext-zstd` ends the job with `repository_unsupported_version` once its key is known,
  before anything else is read or written. The wizard shows that error and cannot be
  completed, because the Doctor is then critical.
- The Doctor does not read the repository itself. Its `zstd` check uses the setting
  `repository.format_version`, which the unlock step writes from the repository's config
  every time a job opens it (`Connection\RepositoryRecord`), also right before the refusal.
  A repository that is upgraded to format 2 from another computer is therefore noticed by
  the next job. The recovery kit and the site manifest name the same version.
- The fallback chunking rule was never written, and no switch for it exists. The gate that
  would have called for it was met with 24 MB/s.
- Before calling ext-zstd, the reader checks frame boundaries, block sizes, the decoding
  window and the declared output size. For frames without a declared size it bounds the
  output from their blocks. It accepts concatenated frames and skips complete padding
  frames. Pack entries must also decode to the size in the pack header and match their
  SHA-256. The absolute limit is 128 MiB per object. On a host with a PHP memory limit,
  what decoding a frame takes must also fit into the memory that the limit leaves, less
  2 MiB for allocation rounding and for reporting the refusal.
  A job that reaches either limit reports `decompression_limit`. The exception is an index
  file that cannot be decoded beside the memory in use: the job's memory budget reports it
  as `index_too_large` ([ADR 0031](0031-compact-index-and-memory-budget.md)). Since
  2026-11-26 a refusal for the memory left is an `InsufficientDecodingMemory`, which restore
  and check keep apart from damage: a restore reports a data blob that it cannot decode as
  `restore_blob_memory`, and a check leaves the blob unverified and reports the warning
  `pack_memory` for a pack whose name and header are right; a backup that cannot decode a
  folder of the parent snapshot says so and reads its files again
  ([ADR 0036](0036-selected-file-staging.md)). Before the decoder measures, PHP gives back
  the pages that freed strings keep only when the decoder would otherwise find too little
  free (2026-11-27). The readers of a restore and of a check give back earlier as well since
  2026-12: with less than a block of room they have PHP give back before they ask it whether a
  blob fits ([ADR 0036](0036-selected-file-staging.md), "As built").
- What decoding takes was measured with ext-zstd 0.18.0 and libzstd 1.5.7 on PHP 8.3.36
  and 8.3.37. A frame that declares its size, as restic writes every object of 256 bytes or
  more, is decoded in one pass into a buffer of that size. The buffer is then copied into
  the returned string. At 8, 21.7 and 64 MiB the peak was exactly twice the size, and the
  size remained afterwards; there is no third copy. A frame without a declared size goes
  through a 128 KiB buffer into a string that grows by reallocation. From 1 to 64 MiB its
  peak in use was 1.06 to 1.50 times the output. In reserved memory it varied from run to
  run and reached 1.86 times, when the string could not grow in place. libzstd allocates
  the window of such a frame outside PHP's limit.
  The reader therefore counts twice a declared size, and for a frame without one, four
  times the larger of its window and the output its blocks allow. A frame that is not the
  whole input is copied out first. The output of a later frame is appended to what came
  before, which can copy that once. Both count as well.
- The first version of this check divided the memory left by four for every frame, while
  the sealed file, its plaintext and a copy without the encoding byte were still in memory.
  That refused the index files that restic 0.14.0 to 0.16.x write in compressed
  repositories. These releases close an index file at 150,000 blobs
  (`indexMaxBlobsCompressed`), 21.7 MiB of JSON and 7.5 MiB as zstd at level 3. Now the
  sealed file and the plaintext are let go before decoding, and the decoder works beside
  one copy of the compressed bytes. Such files were loaded through `Repository::load_index()`
  with the job's budget under `memory_limit=128M` on PHP 8.3.37, with memory filled to a
  baseline first.
  The baselines move in steps of 2 MiB, as PHP reserves memory. In every tick of the CI
  memory runs, WordPress 7.1.5 had reserved 34 MiB once it was loaded.

  | Version | One file: loads up to a baseline of | Peak at 34 MiB | Two files: loads up to |
  | --- | --- | --- | --- |
  | Before the frame check (`9bb0902`) | 62 MiB; a fatal out-of-memory error from 64 MiB | 100.0 MiB | 48 MiB; fatal from 50 MiB |
  | First frame check (`acaecdc`) | 16 MiB; `decompression_limit` from 18 MiB | refused | refused at every baseline down to 4 MiB |
  | Now | 62 MiB; `index_too_large` from 64 MiB | 84.9 MiB | 52 MiB; `index_too_large` from 54 MiB |

- A data blob of nearly 8 MiB that does not compress was decoded beside an index of 500,000
  blobs, as restore and check read it, with the memory reserved before the read as the
  measure. The first frame check refused it from 78.5 MiB, which that index and the 34 MiB
  baseline reach. The code before the frame check decoded it up to 94.5 MiB and ended with a
  fatal error from 96.5 MiB. Now it decodes up to 92.5 MiB and is refused with
  `decompression_limit` above that. From 104.5 MiB, decrypting the blob alone exhausts the
  limit in all three versions. Since 2026-11-26 restore and check ask the job's budget
  before they download a blob, and such a blob is refused before its download
  (`restore_blob_memory`) or left unverified, its pack still read (`pack_memory`); ADR 0036
  has the measurements.

## As built (2026-12)
- What decoding takes follows the version of the zstd extension that PHP has loaded, and one
  place knows it (`Format\Compression::buffers()`, `copies()`): the decoder's guard, the index
  budget's check of a compressed index file, which hears the guard's figure, and the engine's
  count of a blob read it. Read in the extension's sources (`zstd_uncompress()`): 0.16 to 0.18
  grow a first output buffer of 128 KiB to the declared content and append it to a `smart_str`
  of whole pages, which they return, two copies of the content; 0.15 appends to a
  `smart_string` and copies the result into a string of its own, three copies; 0.13 decodes
  into one string of the content, which the later versions' count covers. Measured at the
  reserved peak of one frame in a process of its own: 8 MiB of content took 16,781,312 bytes
  with ext-zstd 0.18.0 (PHP 8.3.37; the same on 8.4.28, 8.5.13 and 8.6.0) and 25,174,016 with
  0.15.2 (PHP 8.3.31), where the guard asked for 16,777,216 beside its reserve of 2 MiB.
- In a heap whose blocks have no free page left, the buffers that go into a block take new
  blocks of 2 MiB, together where they fit (`Support\PageSpace`, the rule of the engine's
  count): from 1,044,481 bytes of content the two buffers of 0.18 take two blocks, up to 8,190
  bytes more than twice the content and the reserve, and the three of 0.15 three, up to about
  1 MiB more than three copies. The guard asks for the copies, or for those blocks less its
  reserve where they are more (`Compression::decoding()`; 4,194,304 bytes for 1,929,217 bytes
  of content with 0.18, where twice the content is 3,858,434). The blob count keeps its first
  term at what the decoder requires for the loaded version (`Compression::requires()`, the
  copies) and places the buffers as before, where PHP's free pages and the runs that the
  blob's strings left take them; the block that it keeps free beside its count covers the
  difference to the guard, at most about 1 MiB.
- Measured at the guard's exact figure, PHP's limit set so that the memory left beside the
  reserve is what the guard asks for, in a process of each case: contents of 255 bytes to
  21 MiB and the edges of a block, as frames that declare their size, as restic stores data
  that does not compress (raw blocks) and as two frames, in a quiet heap, in one without a free
  run of 16 pages, in one that keeps the next block it empties and in one that holds an emptied
  block, 132 cases a build. Before this change PHP ended the request with its fatal error in 6
  of them with ext-zstd 0.18.0 on PHP 8.3.37, 8.4.28, 8.5.13 and 8.6.0 (contents of 1,044,481
  to 1,048,575 bytes without free pages) and in 65 with 0.15.2 on PHP 8.3.31 (from 1 MiB of
  content without free pages, from 2 MiB in every heap); now none, and one byte less is
  refused in every case on every build. With ext-zstd 0.13.3 on PHP 8.3.22 both counts held,
  and the reserved peak of 88 measured frames stayed below the guard's figure and its reserve.
  A frame without a declared size keeps its bound of four times the larger of its window and
  the output its blocks allow: its peak stayed below it with every version.
- A compressed index file under `memory_limit=128M`, loaded through `Repository::load_index()`
  with the job's budget after PHP's reserved memory was filled with strings of 1 MiB to a
  baseline, in steps of 2 MiB: a file of 150,000 blobs as restic 0.14 to 0.16 write (22.7 MB of
  JSON) loads with ext-zstd 0.18 up to a baseline of 74 MiB and is `index_too_large` from
  76 MiB, as before this change, with a peak of 84.9 MiB from a baseline of 34 MiB. With 0.15.2
  it took 106.6 MiB from 34 MiB; before this change it loaded up to 54 MiB and ended in PHP's
  fatal error from 56 to 74 MiB, now it loads up to 52 MiB and is `index_too_large` from
  54 MiB, where the decoder's three copies would have left less than its reserve. A file of
  50,000 blobs, as restic 0.17 and later write, loads with both versions at every baseline up to
  90 MiB, where the sweep ended, before and after this change; from 34 MiB its peak was 51.0 MiB
  with 0.18 and 58.2 MiB with 0.15.
- What RFC 8878 bounds (2026-12-07). The window (Window_Descriptor, 1 KiB to 3.75 TB, or in a
  single segment the declared size) is the history a decoder keeps; the RFC lets a decoder refuse
  a window beyond its limit. libzstd refuses one beyond 128 MiB by default where it streams a
  frame (`ZSTD_WINDOWLOG_LIMIT_DEFAULT`), as it does a frame without a declared size; a frame
  that declares its size it decodes in one pass, whatever its window. A block regenerates at most
  the smaller of the window and 128 KiB, and a compressed block more bytes than it holds. A
  declared size (Frame_Content_Size) is exact: libzstd ends a frame whose blocks go beyond it or
  fall short. The reader (`Format\ZstdFrame`) bounds a frame that declares its size by that size,
  one without by its blocks, and compares the window of every frame with 128 MiB: no object needs
  a larger one, and libzstd fits its window to a declared size (at level 22 it wrote 16 and
  64 MiB in a single segment). Before, it added up the limits of the blocks for every frame and
  compared the window with what the frames before it had left of 128 MiB, which refused a frame
  of more than 1,024 compressed blocks under a window of 128 KiB or more whatever it declared,
  and a last frame whose window exceeded what was left (#91).
- What the extension takes for these frames, measured as above, in a process of each case with
  ext-zstd 0.18.0 (PHP 8.3.37), 0.15.2 (8.3.31) and 0.13.3 (8.3.22), 552 cases. The extension
  sizes its output buffer by the declared size of the first frame of its input and decodes only
  that frame, so the reader hands it one frame at a time. libzstd decodes a frame that declares
  its size in one pass into that buffer and keeps no window: five bytes under a declared window
  of 128 MiB grew the process by nothing, and a frame of 1,100 to 32,000 compressed blocks of
  4,000 bytes took the reserved peak of a frame of the same size from libzstd at level 3, at
  4.4 to 128 MB. Under windows of 144 MiB, 256 MiB and 2 GiB such a frame decoded all the same.
  Without a declared size libzstd allocates the window, two blocks and its context outside
  PHP's limit: 128 MiB grew the process by 134,615,040 bytes, 8 MiB by 8,785,920; under the
  three larger windows it refused the frame. The guard asks for a last frame under a window of
  128 MiB what its content takes when it declares it and four times the window when not; at
  that figure every frame decoded, and a byte less was refused, in every heap and with every
  build.
- Who writes these frames. restic 0.14.0, 0.18.1 and 0.20.0 at `--compression max` write one
  frame per object and 128 KiB in every block but its last (a tree of 24.6 MB in 188 blocks, an
  index file of 8.6 MB in 66), so neither refusal met an object restic wrote. libzstd 1.5.7 wrote
  more than 1,024 compressed blocks for 80 MiB of mixed content at its default level (1,062) and
  for a JSON tree of 123 MB at level 19 (1,066). The count follows the content: where every
  other piece of 4 KiB repeated one JSON text, libzstd split hardly any block at the default
  level and wrote 641 for 80 MiB and 1,025 for 128 MiB. The frames that restic 0.20.0 writes at
  `--compression max` are in `tests/Fixtures/restic-0.20.0-zstd-max/`
  (`bin/record-zstd-vectors.sh`), and the fuzz target `zstd-frame` starts from them and from
  frames built for these edges.
