# 0020 · Unlocking: resumable pure-PHP scrypt once, then a cached master key
Status: accepted
Date: 2026-11-09

## Context
restic key files derive the user key with scrypt (`N`, `r`, `p` stored in the key file, 64-byte
salt). PHP's high-level `sodium_crypto_pwhash_scryptsalsa208sha256` requires a 32-byte salt
and hides `N`, `r`, `p`, so it cannot be used. A pure-PHP scrypt with restic's typical
`N = 32768…131072, r = 8` needs 32–128 MiB of table memory and tens of seconds to minutes of
CPU on shared hosting, far beyond one request.

## Decision
- `Crypto\Scrypt` implements scrypt with `hash_pbkdf2('sha256')` for the outer steps and a
  hand-written ROMix/Salsa20/8 loop; the `V` table is **file-backed** in the private
  directory (`0600`), so memory stays small regardless of `N`; the loop is **resumable**: the
  job checkpoints `(phase, i, X)` at the end of each tick and continues in the next one.
- The derivation runs **once** per repository password. The resulting master key is cached
  in the encrypted secret store (ADR 0006); later operations skip the KDF entirely. The cache
  is replaced when another password has opened the repository, and forgotten when it becomes
  undecryptable. A password that somebody enters is tried by an unlock job first; until it
  has opened the repository, the stored password and the cached key stay in force.
- Repositories created by the plugin use `N = 16384, r = 8, p = 1` (restic's own defaults
  when calibration is unavailable; accepted by restic). Existing repositories keep their
  parameters; the UI shows unlock progress and an estimate.
- Test vectors: RFC 7914 scrypt vectors and key files produced by `restic init` on the CI
  matrix must open in PHP.

## Consequences
- The first unlock may take seconds (plugin-created repositories) to several minutes
  (repositories created by restic on fast machines); afterwards there is no KDF cost.
- The master key is a stored secret of the same class as the password; it lives only in the
  encrypted option, never on disk.
- A temporary table file of 16–128 MiB exists during an unlock; deleted afterwards.

## Alternatives considered
- **Adding a plugin-owned key with cheap parameters to the repository**: modifies the
  repository, equal security to caching, more moving parts.
- **`ext-scrypt`** (PECL): practically never installed on shared hosting.
- **Asking for the password on every run**: unattended backups would be impossible.
- **Lower `N` for new repositories**: pointless security loss for a two-second gain; passwords
  the plugin generates are random anyway.

## As built (2026-11)
- `Crypto\ScryptParameters` refuses a key file whose `N` is above 2^20, whose `r` is above
  32, whose `p` is above 16 or whose table (128 · `N` · `r` bytes) is above 1 GiB; the job
  ended with `repository_unsupported_version` (until 2026-12, see below). Within these limits
  the table file can reach 1 GiB, not 128 MiB.
- The interface shows the progress of an unlock as a bar and no estimate of the remaining
  time; estimates are planned for Milestone 3.
- A cached master key that no longer decrypts is forgotten and derived again from the
  repository password ([ADR 0006](0006-secrets-at-rest.md), As built).
- Vectors as built: the RFC 7914 vectors and the key file of the recorded restic 0.19.1
  repository in the unit suite, and a key that restic 0.19.1 calibrated in the conformance
  suite. There is not one key file per restic version of the matrix.

## As built (2026-12)
- The search for the key file that opens is bounded and goes past a key file that it cannot
  use (`Engine\KeySearch`, #95). restic 0.20.0 tries at most 20 key files, after the one that
  `--key-hint` names, in the order in which the server lists them, and stops at the first one
  that it cannot read or derive a key for (`maxKeys` in `internal/global/global.go`,
  `searchKey()` in `internal/repository/key.go`); it ends with "maximum number of keys
  reached" where none of the 20 opens and the server lists more. Both unlocks, `KeyUnlock`
  across ticks and `Repository::unlock()` in one call, try the same 20 key files in that
  order; the plugin has no key hint. Until then they tried every key file listed and ended
  at the first one whose parameters were beyond the limits above, or that was damaged.
- A key file that the plugin cannot use is skipped and counted: one whose parameters are
  beyond the limits, and a damaged one, which is not of restic's form (not JSON, a field
  missing or of another type, a salt that is not 64 bytes long, sealed data too short for a
  key, another key derivation than scrypt) or whose parameters scrypt does not allow
  (`ScryptParameters::valid()`: `N` a power of two above 1, `r` and `p` at least 1,
  `r · p` below 2^30). Where none opens, the refusal is a `WrongPassword` with the counts in
  its message and context: `too_many_keys` where the server lists more than 20,
  `keys_untried` where a key file was skipped, and `wrong_password` otherwise. The counts
  come from the key files, which anyone who may read the repository reads without the
  password, and from whether a key opened, which restic tells as well.
- `KeyUnlock`'s state holds the names of the key files to try, how many the server listed
  and the counts, saved after each key file. A state of an earlier version holds every name
  listed and no counts: it goes on as the search of the first 20, with the key files before
  its index tried with the password (that version stopped at a key file that it could not
  use), and the checkpoint of the key file at its index keeps its meaning. Where its index has
  passed 20, the search is over.
- A try keeps scrypt's table in its file and holds in memory only the `p` blocks and what is
  derived from them: a peak of 286,608 bytes on PHP 8.3 with `r = 32` and `p = 16`, whatever
  `N` is, and 18,480 bytes with restic's `r = 8, p = 1` (`KeySearchTest` keeps a try with a
  table of 1 MiB below 64 KiB).
