# 03 · Security design and threat model

Security is a design input, not a review step. This document lists what we protect, from
whom, and which control addresses each threat. Every control has an owner in the module map
of [`02-architecture.md`](02-architecture.md). The controls of the WordPress-free core have
tests in the unit and conformance suites. The WordPress integration suite enumerates the registered REST routes and their
capability checks. Packaged browser tests cover staged downloads, reviewed live changes,
cancellation, undo and recovery across independently installed sites.

Contents: 1 Principles · 2 Assets · 3 Actors and trust boundaries · 4 Threats and controls ·
5 Secrets · 6 Cryptography and format implementation · 7 Network · 8 Filesystem ·
9 WordPress layer · 10 Backup integrity and ransomware resistance · 11 Supply chain ·
12 Logging and redaction · 13 Secure defaults enforced by the wizard · 14 Disclosure policy ·
15 Pre-release checklist

## 1. Principles

1. **Least exposure**: a secret exists in as few places, for as short a time, and in as few
   representations as possible. Every deliberate exposure is listed in §5.4.
2. **Least privilege**: only administrators act; repository credentials get only what the
   chosen retention mode needs (append-only when the plugin does not prune).
3. **No home-made cryptography, no shell.** AES, SHA-256 and PBKDF2 come from PHP
   extensions. Poly1305, scrypt's core and the chunker, which PHP lacks, are textbook
   algorithms checked against reference implementations (§6). The plugin starts no
   processes at all.
4. **Fail closed**: a failed precondition blocks the operation; an authentication failure
   on any repository object is an error, never a warning. One precondition that cannot be
   verified does not block yet: the HTTP probe of the private directory when it cannot run
   (T-05).
5. **Same-user compromise is game over, and we say so**: code running as the PHP user can
   read `wp-config.php` and therefore everything derived from it. Controls target the layers
   below that: database-only leaks, web-exposed files, other users on the host, network
   attackers, and attackers who try to destroy backups from the server.
6. **Recoverability is a security property**: a backup that cannot be restored, or that an
   attacker can erase, protects nobody. Every snapshot must be restorable with the plain
   restic CLI from the recovery kit alone.

## 2. Assets

| Asset | C | I | A | Notes |
| --- | --- | --- | --- | --- |
| **Repository password** | critical | — | critical | Unrecoverable if lost; unlocks every backup |
| **Repository master key** (cached after unlock) | critical | — | high | Equivalent to the password; stored encrypted at rest |
| **REST credentials** (rest-server or BorgBase) | high | — | medium | Read/write (or append-only) access to the repository; regenerable on the server |
| Site files incl. `wp-config.php` (in snapshots) | high | high | high | DB credentials, salts |
| Database content (in snapshots, in restore staging) | high | high | — | user data, hashed passwords, sessions |
| Snapshots and packs in the repository | high (ciphertext) | critical | critical | Ransomware target |
| Local cache (the merged index) | medium | high | — | Encrypted and authenticated with the master key; integrity matters for dedup decisions |
| Job state, checkpoints and logs | medium | — | — | Paths, sizes, timings |
| Server resources (CPU seconds, memory, disk quota) | — | — | medium | Backups must not take the site down |
| Recovery kit (outside the server) | critical | — | critical | Operator's password manager |

## 3. Actors and trust boundaries

```
 Internet ─┐  B1: HTTPS edge
           ▼
 Visitor │ Low-privileged user │ Administrator (trusted, phishable)
 ───────────────────────────────────────────────────────── B2: capability + nonce + REST permission
 Plugin code (PHP user) ◀─ B3 ─▶ other plugins/themes (same user) ◀─ B4 ─▶ database
           │ B5: filesystem modes (other OS users on the host)
           │ B6: TLS (network attacker)
           ▼
 Repository server: own rest-server or BorgBase (ciphertext, sizes, timings; enforces append-only)
```

| Actor | Capability | Trusted? |
| --- | --- | --- |
| Unauthenticated visitor | HTTP requests to any web-reachable file | no |
| Low-privileged WordPress user | authenticated, no `manage_options` | no |
| Administrator | everything in wp-admin | yes, but phishable and fallible |
| Code running as the PHP user | read `wp-config.php`, files, memory of the same process | **no**, but beyond our control; we limit blast radius |
| Other OS users on a shared host | depends on file modes; cannot read our `0700` directory | no |
| Database-only attacker | reads/writes the options table | no |
| Network attacker | observes or modifies traffic to the repository server | no |
| Repository server operator (self-hoster or BorgBase) | stores ciphertext; could delete or withhold data; enforces append-only | partially (availability), not for confidentiality |
| Supply chain (our dependencies, CI, WordPress.org credentials) | could inject code | must be verified |

## 4. Threats and controls

STRIDE class in brackets. "Residual" is what remains after the control.

| ID | Threat | Control(s) | Residual |
| --- | --- | --- | --- |
| T-01 | Unauthorised user starts a backup/restore, changes settings or downloads staged files [E, T] | The menu and every REST route enforce the configured backup capability. Live file writes also require `update_core` and permission under the host file modification policy, both checked again for the confirming user, read from the database, on every tick of the job. Live database writes require `manage_options`, `edit_users`, `promote_users` and `update_core` alongside the backup capability, and the approving administrator's own roles and capabilities must still give all five under the roles of the generation that the exchange brings live (T-29). A download grant authorizes one exact staged subject; a grant of a restored file or archive also needs the user's WordPress password and is recorded (§5.5). Staging itself needs the capability alone, because the staged copy stays in the private directory (§8). | Compromised administrator account or unredeemed download grant; a holder of the capability can stage any path of a snapshot and read the reports |
| T-02 | CSRF on destructive actions [T] | WordPress authenticates REST requests with its cookie nonce or an Application Password. File and database apply/undo each require an operation-specific signed review, explicit acknowledgment, the exact home URL and the confirming user’s WordPress password in the JSON body. Discarding the binding of a database restore whose private tables are on another database server or in another database needs the same as an undo: a signed review of its own, whose digest binds the job, the databases, the servers and the table names that it shows and the binding's saved table prefix and fingerprint, which it does not show in full, the acknowledgment, the exact home URL and the WordPress password in the JSON body; it is refused while the connected server can verify the binding, for a binding whose saved server UUID or database name is missing or malformed, which nothing can tell apart from this server's, and when the binding changed after the review, and drops nothing. WP-CLI shows the same review and needs the typed home URL, not the password. The names of the tables that a discard leaves on the other server, which hold copies of the site's users among others, stay listed on the Restores tab and in WP-CLI, and the job that records them stays out of the pruning of the job history, for 90 days or until an administrator with the same capabilities marks them as taken care of (ADR 0043). The download form uses a one-time POST token. Wrong WordPress passwords are counted per user and slowed down, and reported to login limiters (§5.5). | An authenticated administrator can intentionally authorize a destructive change. |
| T-03 | Secrets leak through the database (SQL injection elsewhere, leaked DB dump) [I] | repository password, REST password and cached master key encrypted with a key derived from `wp-config.php` salts (§5); `autoload = no`; constants in `wp-config.php` as an alternative | attacker with DB **and** `wp-config.php` |
| T-04 | Secrets leak via logs, notices, e-mails, REST responses, HTML forms [I] | `Secret` type redacts itself; `Redactor` masks the registered secret values in job files and event lines (§12); REST errors and e-mails are built from codes, not from log lines; secret fields are write-only; after the setup the recovery kit is sent only with the administrator's WordPress password (§5.5); the stored REST password goes only to the server it was saved for (T-28); tests search the files under `jobs/` and four REST responses for both passwords | browser extensions on the admin's machine |
| T-05 | Web access to the private directory (caches, checkpoints, staging, KDF checkpoint) [I, T] | directory outside the web root recommended and supported; otherwise `.htaccess`, `web.config`, `index.php`, `0700`; **active HTTP probe**: if it reads its file back, the Doctor is critical and backups stop; the cache is encrypted with the master key; from Milestone 3 staging and import files `0600` and short-lived | servers that serve dotfiles and ignore modes, caught by the probe when it can run. A refusal (403, 404 or 410) counts as a denial only when the same check also gets the plugin's stylesheet back byte for byte from the same scheme, host and port, with a random query past any cache: a firewall, a CDN challenge or another virtual host that refuses the probe fails that control, and the finding stays `unverified`. Where the site cannot request itself, the administrator's browser makes both requests and reports the answers; until one has, the finding is `unverified`; a restore requires a verified denial before it stages plaintext under a public path. `restores/` and every staging directory carry the deny files and the `index.php` of the root, against servers that list directories. A challenge that lets a cached stylesheet through but stops the probe, or a server that serves the directory only to others, still passes |
| T-06 | Nonce reuse or weak randomness breaks confidentiality of AES-CTR [I] | nonces, salts, ids and passwords from `random_bytes()` (CSPRNG) only; one nonce per sealed object; unit test asserts distinct nonces across a batch; no deterministic nonce derivation anywhere | OS CSPRNG failure |
| T-07 | Tampered or corrupted repository objects accepted (malicious server, MITM, disk error) [T] | Poly1305 tag verified before any decryption (constant time); blob id (SHA-256 of plaintext) verified after decryption; the names of index, snapshot and lock files verified against their content on download, the name of a pack when the check reads the whole pack; a range read only from an answer that shows that it holds it, a 206 whose `Content-Range` names it or, from offset 0, a 200, so that a server or proxy that ignores the range does not pass an object's first bytes off as the range, and refused otherwise with `range_unverified`, a fault of the transport and not damage of the repository; index and tree JSON validated against expected shapes; a failed tag aborts the job with `authentication_failed`, a wrong id or shape with `repository_damaged` | — |
| T-08 | Weak password brute-forced from a leaked key file [I] | generated passwords are 192-bit random; a password that somebody chose for a new repository, in the request or in `wp-config.php`, must have at least 12 characters, which the core enforces (`Connection\Setup::create()` refuses a shorter one with `password_too_short`); scrypt with `N ≥ 16384, r = 8` (restic's default); key files live only on the repository server | weak user passwords remain weak; the password of an existing repository is taken as it is |
| T-09 | Cached master key or KDF checkpoint read from disk [I] | master key only in the encrypted secret store (DB), never on disk; the scrypt ROMix table is written to the private directory only during an unlock, created with mode `0600` under a umask of `077` (`Crypto\Scrypt::open_table()`), and deleted afterwards; the table alone does not reveal the password | same-user attacker during an unlock |
| T-10 | Path traversal or symlink attack during restore/apply [T] | Private staging, verified parent directories, live-root containment, checked source and destination identities, reviewed file hashes and an undo journal. The controller excludes its own plugin and private state. Core startup paths, configuration, must-use plugins and drop-ins require offline recovery. Protected locations are compared in every spelling a live target can have: through symbolic links, with repeated slashes, and in the case and Unicode variants that case-insensitive filesystems equate. A destination whose name its folder does not list with these bytes, while the file system finds an entry under it, is refused as another entry's spelling and named by that entry's device and inode; two new destinations that some file system could take for one are refused, both in a preview, each naming the other, the later in a background preview, naming the earlier, and no apply can be confirmed from either; a staging folder that takes two snapshot names for one stops the restore (`staging_names_equated`) before it writes over the first (ADR 0041, ADR 0036). No apply writes a snapshot's database spool, wherever the snapshot recorded it. | Malicious content in a legitimately authorized backup. Without the intl extension, a name that only Unicode normalization could tell apart from a protected name is refused. Two new names are compared under the stricter key, so a filesystem that keeps them apart cannot receive both in one apply (without intl also names such as `Müller.pdf` and `Möller.pdf`); a short name of NTFS that one new entry receives and another spells stops the apply under maintenance before that entry, with the first created. In a folder of more than 2,048 names, a refusal names the other spelling only where its key is the name's and the review's tick has time left to find it. A staging filesystem that stores names in other bytes than it was given (HFS+ decomposes them) fails the restore or its review with generic codes, without writing over an entry. |
| T-11 | Attacker on the server deletes or corrupts backups (ransomware) [T, D] | recommend **append-only** on the repository server (rest-server `--append-only`, or the repository option of BorgBase) with retention mode `external`; `--keep-within` guard; prune-lite and forget only in `plugin` mode; stale-backup alerts of the server's operator, where offered, as independent monitoring | in `plugin` mode the credentials can delete; operator's documented choice |
| T-12 | Fake snapshots injected to expire real ones through count-based retention [T] | `keep-within 2d` default, and a floor the core enforces: `keep-within` of at least one day or `keep-last` of at least 1 (§13); forget selects only the snapshots with this site's host name that carry the tags `backups-for-restic` and `site:<hash>` and treats them as one group ([ADR 0010](adr/0010-retention-and-append-only.md)); monthly check | noise within the window |
| T-13 | Network attacker intercepts or modifies traffic [I, T] | only `https://`; TLS verified against WordPress' CA bundle or an uploaded CA certificate for a self-hosted server, never disabled; redirects disabled so credentials never follow a redirect to another host; every object is encrypted and authenticated end-to-end anyway | — |
| T-14 | Malicious or buggy format implementation corrupts the repository [T, D] | no home-made cryptography; differential tests against the restic CLI on every change (`restic check --read-data`, byte-identical restores, chunk boundary parity); known-answer vectors from `restic cat`, RFC 7914, RFC 8439 and libsodium; property tests for pack/index round trips; mutation testing as a merge gate and nightly fuzzing of every parser; self-review checklist and 24-hour cooling-off for `Crypto`, `Format` and `Engine`, unless an entry of ADR 0024's "As built" list waives the 24 hours for a stated time ([ADR 0024](adr/0024-governance-and-quality-assurance.md)) | **accepted**: no independent review before 1.0; design or side-channel flaws that differential tests cannot see. Safety nets: monthly checks and the plugin-independent CLI recovery path |
| T-15 | Resource exhaustion: CPU-second quotas, memory limits, disk quotas, request limits [D] | bounded ticks; streaming; packs built in memory up to the pack size (16 MiB by default, one open pack per blob type) or up to 2,000 blobs, whose record in the index and whose header the plugin's jobs read under 96 MiB beside WordPress (`Engine\BlobStore::MAX_PACK_ENTRIES`); cache cap; `cpu_throttle: gentle`; preflight checks free space and memory; one job at a time; sequential uploads; compact index records (about 50 to 80 bytes per blob), pack-by-pack index decoding and a cache read in authenticated pieces; a memory budget stops index loading with `index_too_large` and reduces backup packs to fit, down to 4 MiB ([ADR 0031](adr/0031-compact-index-and-memory-budget.md)) | hosts with extreme limits — surfaced by the Doctor. The index still grows with the number of blobs; raw index JSON and individual packs are decoded before the budget is checked. Packs that restic or a version before 2026-12 wrote can hold far more blobs (restic up to 409,199; this plugin's writer about 99,000 of files of 100 bytes, more of smaller ones), for which the [disaster-recovery guide](06-disaster-recovery.md#index-memory-limit) says what to do. The separate lists built by prune and check still need bounded memory (phase 0.9, second part) |
| T-16 | Stale or foreign repository locks block backups [D] | locks refreshed every 5 minutes by the ticks of the job that holds them, and taken again when they are older than 25 minutes or gone; a backup or check then makes sure that no other client removed what it relies on, or starts over ([ADR 0030](adr/0030-lock-continuity.md)); own stale locks removed as restic does; a stale lock of another host blocks nothing, because stale locks are ignored when the plugin looks for conflicts, and it is never removed by the plugin: `restic unlock` from any computer removes it. An admin action for that (`unlock --yes`) is on the list without a milestone | other clients writing to the same repository |
| T-17 | Secrets undecryptable after salt rotation [D] | detected on load (`undecryptable`); the Doctor and Site Health turn critical and jobs fail with `secrets_undecryptable`. The way back is the Settings tab, where both passwords can be entered again: the REST password is tested against the server and saved, the repository password is checked by an unlock job. A site that defines both passwords in `wp-config.php` goes on by itself, because the cached key is derived again (§5.2) | operators without a stored kit — mandatory acknowledgement |
| T-18 | Salts not defined as constants (WordPress stores them in the DB) [I] | Doctor warning with instructions | — |
| T-19 | Malicious data from the server exhausts memory or time (huge index/tree JSON, deep nesting) [D] | limits that exist: JSON depth 64 (`Support\GoJson`), stored length ≤ 64 MiB for a data blob and ≤ 128 MiB for a tree, the listing of a folder, which restic bounds only by the 32-bit length of a pack header entry, and pack header ≤ 16 MiB (`Format\Pack\PackReader`; an index entry beyond these is refused before the blob is asked for, `blob_too_large`). With the job's memory budget a blob is downloaded and opened only where that fits into the memory left, and a tree's nodes are decoded one after the other, each only where what decoding it takes fits (`Engine\Repository::tree_guard()`, `tree_memory`, naming the tree), so that no listing the server sends ends a job in PHP's fatal error; zstd frame windows (at most 128 MiB) and the decoded size (what a frame declares, or for a frame without a declared size what its blocks allow, all frames of an object together) are checked before invoking the native decoder. The decoded object is limited to 128 MiB, and what decoding it takes (the copies of a declared size that the loaded zstd extension holds at once, two with ext-zstd 0.16 to 0.18 and three with 0.15, or where that is more the new blocks that its buffers take; four times the bound of a frame without one) must fit into the remaining PHP memory (`Format\Compression`), scrypt parameters (`Crypto\ScryptParameters`; a key file beyond them is skipped, not derived), at most the first 20 key files that the server lists tried by an unlock, as restic tries them, the names of those 20 the only ones that an unlock's state keeps (`Engine\KeySearch`, `Engine\KeyUnlock`), listing entries that are not object ids skipped; a parse error aborts with `repository_damaged`. The size of every answer is capped before it is read (`Backend\RestBackend`, enforced by the HTTP client): a whole file by its kind (config and key 64 KiB, lock 1 MiB, snapshot 16 MiB, index 128 MiB, pack 128 MiB), a range by the length that was asked for, which is refused before it is asked for where it is longer than a whole file of its kind, so that no caller's length widens the cap, a listing 128 MiB, any other answer 64 KiB. A longer file is refused with `repository_damaged` | Index files are decoded one pack at a time and the accumulated index is checked against the memory budget. An index of up to 128 MiB is still read in full, and one pack may contain enough entries to exhaust a small host before the next budget check: the plugin's own packs hold at most 2,000 blobs since 2026-12, but the server, restic or an older version can present a pack of far more; phase 0.9, second part remains open. The cap counts bytes as they arrive: the plugin asks for uncompressed answers (`Accept-Encoding: identity`), but WordPress' HTTP library unpacks an answer that is compressed all the same, without a limit of its own. A hostile server can end a tick that way; it can also simply not answer, so it gains nothing beyond that. The library also goes on reading an answer that is longer than the cap and throws the rest away, so the cap bounds the memory for a body, not the time or traffic of such a request, and not the headers, which the library collects before any cap applies. The request's time limit ends a server that stops sending; one that keeps sending a little can hold a request open longer on the transport without cURL |
| T-20 | Information disclosure to low-privileged users via Site Health or REST [I] | admin-only by core and by capability checks; generic errors elsewhere | — |
| T-21 | On multisite, a site administrator backs up or restores the whole network [E] | activation refused on multisite in 1.0, network-wide and per site; runtime guard keeps the plugin inert if activated otherwise ([ADR 0026](adr/0026-multisite-deferred.md)) | — |
| T-22 | Races: two ticks, two jobs, two uploads of the same pack [T, D] | `flock` on `runner.lock` for ticks; lease with expiry; single-active-job invariant: the check for an active job and the write of a new one happen under an exclusive `flock` on `jobs/create.lock`; after its creation only the holder of `runner.lock` writes a job's `job.json`, and a request to cancel is a marker file of its own, `jobs/<id>/cancel-requested`, which a tick reads before every step, so neither can overwrite or lose the other; content-addressed names make duplicate uploads harmless (server answers 403 for an existing object, treated as success after a `HEAD` size check) | NFS without `flock` (documented) |
| T-23 | Plugin update introduces malicious code (maintainer account, CI, WordPress.org credentials) [T] | signed tags; SVN deployment only from CI in a protected environment that the owner approves per release; dedicated WordPress.org SVN password as an environment secret, rotated yearly and on suspicion; 2FA on the owner's WordPress.org and GitHub accounts; no runtime third-party code; Dependabot; post-deploy diff of the SVN tag against the built package | compromise of GitHub or WordPress.org infrastructure; **accepted**: bus factor 1 for releases ([ADR 0024](adr/0024-governance-and-quality-assurance.md)) |
| T-24 | WP-CLI `recovery-kit` output captured in shell history or logs [I] | interactive terminal required unless the operator passes `--force`. An explicitly selected user needs the backup-management capability. Delivery requires a successful audit write (§5.5) | shell access as the PHP user already implies full access |
| T-25 | Timing side channels in PHP code touching secrets [I] | Poly1305 without secret-dependent branches or table lookups, tags compared with `hash_equals` ([ADR 0027](adr/0027-poly1305-in-pure-php.md)); comparisons of ids with `hash_equals`; scrypt's Salsa20/8 is add-rotate-xor only; table lookups in the chunker depend on file data, not secrets | PHP's own variability — no known practical attack |
| T-26 | An administrator-configured server URL makes the site send requests to internal services (SSRF) [I, T] | only administrators configure the URL; HTTPS only; redirects disabled; responses are parsed as restic objects and never shown raw; errors show status codes only; the BorgBase preset restricts the host to `*.repo.borgbase.com` ([ADR 0025](adr/0025-repository-servers.md)) | administrators can usually run arbitrary code anyway |
| T-27 | An uploaded CA certificate weakens TLS for other requests [I, T] | the certificate applies only to requests to the configured repository server (per-request `sslcertificates`), never globally; PEM validated with `openssl_x509_parse`; stored in the private directory | — |
| T-28 | A request to test or save a server names another host, and the site sends the stored REST password there [I] | the stored REST password is used only for the host, port and user name it was saved for (`Connection\Setup::rest_password()`); a request for another server or user name has to carry the password, otherwise it is refused with `password_required` before anything is sent; a REST password defined in `wp-config.php` goes to another server only if the request carries that same password; saving a server without a user name deletes a stored REST password | an administrator who types the password for another server sends it there, which is the purpose of the form |
| T-29 | A live database exchange carries state of the running site into the restored database, so that a change made after the backup survives the restore: a capability given to a role reaches every restored account, a plugin activated since stays active [E, T] | The exchange keeps only the site address, the WordPress database version, WP-Cron's lock, this plugin's options and transients and the approving administrator's account; the roles, the active plugins and the scheduled events are the backup's ([ADR 0043](adr/0043-atomic-mysql-database-exchange.md), decision 5). The review compares the roles and active plugins of both generations and shows the differences before the confirmation: roles that only one generation has, the capabilities each role grants and the denials it stores only afterwards or only now, and the plugins that stop or start; each list shows at most 50 entries and counts the rest. Its digest binds all of it, and the exchange binds the live role map and list of active plugins under its write locks. The running site's role map and list are read for the comparison only: one that cannot be read does not block the restore, the review says so and lists all of the backup's. Under the backup's roles the administrator's own roles and capabilities must still give the five capabilities of T-01, at the review and under the write locks (`database_admin_capabilities`); the exchange checks the capabilities that the review checked and stops if the site requires others by then (`database_exchange_changed`); an unreadable record of them is refused as such (`database_admin_capabilities_unreadable`), and one that the site's database connection cannot carry as stored is refused at the review and again under the write locks (`database_charset_lossy`). The backup's values are read without `unserialize()`, bounded (role map 1 MiB, list 256 KiB), and refused unless in the form WordPress writes (`database_roles_invalid`, `database_plugins_invalid`, `database_roles_too_large`, `database_plugins_too_large`), or where the site's database connection cannot carry them as stored (`database_charset_lossy`): MySQL turns a character that the connection's character set lacks into a question mark without a warning, which the read counts in the same statement, and the exchange reads the list again before it writes it. This plugin is added to the backup's list of active plugins, on the private copy before the exchange; a list that its entry would take beyond 256 KiB is refused at the review and before the write (`database_plugins_too_large`) | The approving administrator's account and user meta, and this plugin's options, come from the running site. A plugin active now and not in the backup stops without its deactivation routine; WordPress skips a plugin of the backup whose file is missing; the review shows both. Filters that grant or deny capabilities do not take part in the check, and a plugin that the backup activates can change what an account may do afterwards, also which capability this plugin's pages require (`backups_for_restic_capability`) or whether `update_core` is granted (`file_mod_allowed`); the review says so for plugins that start, and deactivating such a plugin undoes it. A restore whose running site's role map or list cannot be read cannot be undone through the plugin; the review says so and the earlier tables stay retained for the window |
| T-30 | A table name in a backup reads as another one: a right-to-left override, a zero-width or another invisible character makes a review, a rehearsal report, a log or a terminal show a name that is not the table's [S, T] | A restore accepts a table or view name only if every character prints as itself: a letter, mark, number, punctuation, symbol or the ASCII space, none of the default-ignorable characters that render as nothing, nothing beyond the Basic Multilingual Plane, and no space at the end; a name with a dot, a slash or a backslash, which MySQL accepts, is refused as well. A dump with another name is refused before a statement is sent (`database_restore_name`); the job log and the rehearsal's texts name the table escaped. The admin page shows every name as text, escaped where it does not print and isolated in its writing direction (§9, [ADR 0035](adr/0035-transactional-shadow-import.md)) | Letters of different scripts that look alike, a Cyrillic "а" for a Latin "a", print as themselves and are accepted, and so are two names that differ only in their Unicode normalisation, such as `wp_café` with a precomposed "é" and with an "e" and a combining accent: the server keeps two tables, and the page shows two names that look the same. A site that needs a refused table restores its database by hand with the command-line client (docs/06) |
| T-31 | Settings that the server, its `init_connect` or code that ran earlier in the request leave on the site's database session change what the restore reads or does without an error: a row limit hides grants, session settings or live tables from the review and the exchange, a completion type leaves the site's session in a transaction, notes that do not count as warnings let a value that the server changed be imported [T, D] | These parts of the restore run in one `Session`: the import, the rehearsal's report, the destination that a rehearsal records and compares, the review's inspection of the server (`SwapCatalog::review()`), the plan of the exchange, the exchange and its undo, cleanup and expiry. It sets the row limit, the completion type, whether notes count as warnings (on MariaDB through `note_verbosity` as well, and `sql_notes` where it is off; an import that cannot make notes count is refused with `database_restore_notes` before a rehearsal records its binding), the safe-updates mode and, for an import, `explicit_defaults_for_timestamp` where the server lets the session switch it, together with the character set, SQL mode, time zone and checks of the import, and gives the session its own values back. A warning of the statement that sets one of these is accepted only for a variable that the server deprecates and only once it reads back as set; a cleanup, a review, an exchange, an undo and an expiry do not refuse for what only an import needs, so that a setting that lasts cannot keep a rehearsal's tables and the binding that holds every later job. Outside it run reads that return one row or have a `LIMIT` of their own, so that a row limit of 1 or more cuts none of them: the review's list of live tables and its reads of the running site's roles, active plugins and the administrator's capabilities and authority (`DatabaseReview::state()`, `WordPressState::authority()`, which the exchange reads again in its `Session` under the write lock), the facts behind a stored binding, the importer's packet limit and the release of its lock, and the drain's account and session list; names among them are read as bytes ([ADR 0043](adr/0043-atomic-mysql-database-exchange.md), "Session settings") | Settings that stop a statement with an error, such as a statement time limit, are left to the server; the operation then ends with that error. Under a row limit of 0 the single-row reads of the running site's authority find nothing, and the review blocks with `database_admin_collision`, which is closed but names the wrong cause. A server that adds invisible primary keys (`sql_generate_invisible_primary_key`) gives a table of the backup without a primary key a column `my_row_id`, which the site's account cannot prevent; the review says so (`invisible_primary_key`). A server that does not let the session switch `explicit_defaults_for_timestamp` on (MariaDB 10.6.8, MySQL 5.7.37 for an account without SUPER) gives a `TIMESTAMP` column that is NOT NULL without a default an implicit one, as an import by hand there would; the rehearsal's log and report and the review say so (`implicit_timestamp_defaults`) |
| T-32 | A name in the site's database runs as SQL when the dump is imported by hand: a table name with a line break ended the comment that starts the table's file, so that the command-line client ran the rest of the name, with the rights of the account that imports, often an administrator of the database server; a definer or a name that the dump changed made the import stop or restore other names [E, T] | The dump reads what the server writes with `SqlScanner`, as the server does: a line break between tokens becomes a space, one inside a string its escape, a name stays as it is up to its closing backtick, which the client follows as well, and the file's heading writes a line break of the table's name as `\n` or `\r`. The definer of a view goes whatever its quoted names hold. The recovery guide imports with `--binary-mode`, so that the client sends each statement as the file has it ([ADR 0021](adr/0021-database-streaming.md), "Statements over several lines"). The plugin's own restore refuses such a table name (`database_restore_name`, T-30) and a table whose statements span lines (`database_restore_line_break`) | A dump written before 2026-12-07 can still hold such a heading; docs/06 says how to find it from the names in the dump's manifest, and requires that before each import by hand that it describes: with the recovery kit's command, in Scenario B and in Scenario D. The kit's own text does not say it: a kit is printed by a version that writes the heading on one line. A name with a line break restores only by hand, and the backup warns about its table |

## 5. Secrets

### 5.1 Inventory

| Secret | Source | Rotation | Where used |
| --- | --- | --- | --- |
| Repository password | generated by the wizard (32 chars, CSPRNG, 192 bits) or entered for an existing repository | `restic key add`/`key remove` from any computer. The cached master key keeps working; the stored password, which the recovery kit prints, is then outdated. After setup it is replaced under Settings → Repository, confirmed with the administrator's WordPress password and checked by an unlock job, or through the constant `BACKUPS_FOR_RESTIC_REPOSITORY_PASSWORD`. An entered password is kept apart (`repository_password_candidate`, encrypted like the others) until the unlock job has opened the repository with it; a wrong one is dropped when that job ends, and the stored password and the cached key stay as they were | scrypt input during unlock; recovery kit |
| Repository master key | derived once from the password via the key file | changes only with `restic copy` to a new repository | every seal/open; cached in the secret store |
| REST password | the `.htpasswd` of the rest-server, or the BorgBase control panel | change it on the server. After setup the plugin takes the new one under Settings → Repository, where it is tested against the server before it is saved, or through the constant `BACKUPS_FOR_RESTIC_REST_PASSWORD` | `Authorization` header |
| REST username | the `.htpasswd` of the rest-server, or the BorgBase control panel; stored as a plain setting, not as a secret, and not masked in logs | with the password; after setup through the constant `BACKUPS_FOR_RESTIC_REST_USERNAME` | `Authorization` header |
| Download tokens | 256 random bits per download from `Storage\DownloadTokens` | Single use, one hour, at most 256 outstanding | An authenticated REST request issues a grant for the exact job, download kind and file path; for a restored file or archive only with the WordPress password and after an audit entry (§5.5). Only token and subject hashes plus expiry are stored in an owner-only file. The POST download redeems the grant atomically and reopens the checked staged file. Token and file name stay out of the URL. |

### 5.2 Storage: encrypted option, or constants

`EncryptedOptionStore` keeps a single option `backups_for_restic_secrets` (`autoload = no`)
with `name → ciphertext`. Ciphertext format
`v1.<base64url(nonce 24 B)>.<base64url(sodium_crypto_secretbox output)>`; the key is
`hash_hkdf('sha256', ikm, 32, 'backups-for-restic/secrets/v1', salt)` with `ikm` = the eight key
and salt constants read directly (not `wp_salt()`, which silently generates database-stored values)
and `salt` a random 32-byte value stored next to the ciphertext. `ConstantOverrideStore`
wins when `BACKUPS_FOR_RESTIC_REPOSITORY_PASSWORD` or `BACKUPS_FOR_RESTIC_REST_PASSWORD` is
defined. The cached master key is always in the option store (there is no constant for it),
and so is a repository password that was entered and is not confirmed yet.
Decryption failure yields `undecryptable` (`SecretsUndecryptable`), never an empty secret
([ADR 0006](adr/0006-secrets-at-rest.md)). After a salt change that also holds for the
cached master key. It is a cache: `RepositoryAccess::open_cached()` forgets an entry that
no longer decrypts, and the unlock step derives the key again from the password. With both
password constants defined the next job therefore goes on by itself. Stored passwords do
not come back: the job ends with `secrets_undecryptable` until both are entered again under
Settings → Repository ([disaster-recovery guide](06-disaster-recovery.md)).

### 5.3 In memory and in code

- `Secrets\Secret` is `final`, redacts itself in `__toString` and `__debugInfo`, and its
  `jsonSerialize` throws. `Crypto\MasterKey` is `final`, redacts itself in `__debugInfo`
  and refuses `serialize()`. `Secret` keeps its value inside
  a closure, so `var_export()` shows nothing and `serialize()` fails. The raw value is only
  available through `reveal()`, whose call sites are allow-listed by
  `tests/PHPStan/SecretRevealRule.php`: `Secrets\Secret`, `Secrets\EncryptedOptionStore`,
  `Backend\RestBackend` (basic auth header), `Connection\RepositoryAccess`,
  `Connection\ConnectionTester`, `Connection\Setup`, `Engine\KeyUnlock`,
  `Secrets\SessionControl` (keys the control of a login session, §9), `Support\Redactor` and
  `WordPress\RecoveryKit`. A new call site fails CI until the list
  is changed in a reviewed pull request.
- `RestBackend` keeps the REST password as a `Secret`; job files and event lines pass
  through a `Redactor` that masks the registered secret values (§12).
- Functions taking raw secret strings are annotated `#[\SensitiveParameter]`, so PHP redacts
  them from stack traces on every supported version (floor 8.3,
  [ADR 0003](adr/0003-version-floors.md)). This matters on shared hosting, where PHP error
  logs often land inside the web root.
- Revealed copies are not wiped: `sodium_memzero()` is not called anywhere in the plugin.
  They live until PHP frees the string.
- The scrypt table file is created with mode `0600` in `kdf/<job-id>/`, a `0700` directory,
  is never the password itself, and is deleted when the derivation finishes; the job's
  `cleaning_up` step removes the whole directory on every path to the end.

### 5.4 Deliberate exposure points (complete list)

1. The `Authorization` header of HTTPS requests to the repository host (TLS protected). The
   stored REST password is sent only to the host, port and user name it was saved for
   (T-28).
2. The recovery kit, in the answers of three REST routes and on explicit WP-CLI export (§5.5, T-24).
3. The fields of the setup wizard in which an administrator types the REST password or the
   password of an existing repository, and the requests that carry them to the site. After
   the setup the Settings tab has the same two fields, to enter the passwords again; the
   repository password is accepted only together with the administrator's WordPress
   password. Neither field ever shows a stored value.
4. The `wp-config.php` constants, if the operator chose them.

Anything else that contains a secret is a bug.

### 5.5 Recovery kit

Site address, date, plugin version, repository URL, REST username and password, repository
password, repository format version, the restore recipe (four `export` lines and two restic
commands), a note on importing the database, and the CA certificate if one was uploaded
(`WordPress\RecoveryKit`). It is built for each request and never stored, and its response
carries `Cache-Control: no-store`.

- **During the setup** the answers of `POST /repository/create` and
  `POST /repository/connect` contain the kit, and the wizard shows it once with copy and
  download (`text/plain`). `POST /setup/complete` requires the checkbox "I have stored the
  recovery kit outside this server"; until then no backup and no maintenance job can be
  started, neither by the heartbeat nor through REST or WP-CLI (`setup_incomplete`).
- **In the admin area after setup**, the kit is shown only to an administrator who sends the WordPress
  password of the current user with the request (`wp_check_password`): through
  `POST /recovery-kit`, which the Settings tab uses, and equally through `create` and
  `connect`, which otherwise answer 403 `wrong_user_password`. The password is asked for in
  every request.
- If the settings name an uploaded CA certificate that is missing from the private
  directory, the kit is refused with `ca_certificate_missing`: without the certificate
  restic could not reach the server, and the kit would be useless.
- The kit prints the stored CA certificate only while the file holds certificate blocks and
  nothing else. Before 2026-12-07 the upload took a text whose first certificate OpenSSL
  could read, so a certificate pasted with its private key was stored and printed in the kit
  with the key. Such a file refuses the kit with `ca_certificate_not_only` until the
  certificate is uploaded again; the upload now takes certificate blocks alone and names a
  private key, another kind of block or text around the blocks as what it refuses.
- The local WP-CLI command requires completed setup. A selected WordPress user needs the
  backup-management capability. An invocation by the shell operator without a selected
  user is recorded as WP-CLI (user ID 0). A pipe or redirected file requires `--force`.
- Every delivery requires a durable audit entry with time, user and method (`create`, `connect`,
  `settings` or `cli`), the last twenty in the state option, and the action
  `backups_for_restic_recovery_kit_shown` fires for audit plugins. The Settings tab shows
  the latest one, so an administrator sees when somebody else looked at the kit. A refused
  request is not recorded.
- Not built, on purpose: a validity of five minutes after the WordPress password was
  entered. The kit's view has copy and download, so no second request is needed, and a
  window in which a session gets the kit without the password would only help whoever
  took the session over.

The same secrets can be taken from restored content: the eight salt constants in
`wp-config.php` are the key material of the secret store (§5.2), and the dump of the options
table holds its ciphertexts. The download of a restored file or of a restore's ZIP is
therefore guarded like the kit:

- Its grant (`POST /restores/{id}/download` with `kind` `file` or `archive`) needs the
  WordPress password of the current user in the JSON body of the same request. An
  application password, which authenticates the request, is not enough.
- Every grant requires a durable audit entry with time, user, the restore job, the kind
  and the path before the token is issued. The path is kept in Go's quoting, so that a line
  break, a control character or bytes that are not UTF-8 in a snapshot name cannot break
  the list or a log line; a path longer than 1 KiB is cut and marked. The last twenty stay
  in the state option, the Settings tab shows the latest five beside the deliveries of the
  kit, and the action `backups_for_restic_download_granted` fires for audit plugins. A
  refused request and a file that the restore does not hold are not recorded.
- What stays behind the capability alone: staging itself (`POST /jobs` with `type: restore`),
  which only writes the copy into the private directory (§8), and the two reports, the
  restore report (`entries.jsonl`: names, types, modes, times, sizes and link targets, which
  the snapshot routes show anyway) and the database rehearsal's report (table names, row
  counts, engines, collations, privileges, server versions and a digest of the content; of
  the rows only the snapshot's role map and list of active plugins, which the review of a
  live exchange compares with the site and the admin page shows anyway). The admin page
  fetches the rehearsal's report by itself for its preview. A download kind that is neither
  report counts as content.
- A restore job records the user who started it, and the job view shows it.

Every route that asks for the WordPress password asks through one check
(`WordPress\PasswordConfirmation`), and wrong passwords are counted per user
(`Storage\ConfirmationThrottle`):

- The first three wrong passwords in a row cost nothing but the refusal. After the fourth
  the next attempt waits one minute, and every further wrong password doubles the wait: 1,
  2, 4, 8, 16 and 32 minutes. From the tenth on, every wrong password locks the
  confirmation of that user for an hour. The right password forgets the count, and so does
  a day without an attempt.
- While a user waits, no password of theirs is checked at all, so the answer during a wait
  says nothing about the password. It is 429 `user_password_throttled` with a `Retry-After`
  header.
- An attempt is counted before its password is checked, in the state option under its
  file lock, so that requests sent at the same moment cannot share one try; the right
  password takes its count back. Where the count cannot be stored, no password is checked.
- The count is the user's own: what one account sends changes the count of no other, and
  only the right password, or a day of quiet, ends it early. A stolen session can lock its
  own account's confirmation for an hour at a time, not its login, and not anybody else's.
- Each wrong password fires core's `wp_login_failed` action with the login and a `WP_Error`
  of the code `incorrect_password`, as core's login does, so that login limiters and
  fail2ban rules count these attempts. An attempt without a password is refused and not
  counted, as by core.
- Residual: a limiter that blocks on the `authenticate` filter does not stop these checks
  (the plugin's own count does), and a two-factor plugin does not take part, because only
  the password is asked for. At the rates above a stolen session gets 32 guesses in the
  first day and 24 in each day after.

## 6. Cryptography and format implementation

- **Primitives**: `openssl_encrypt`/`openssl_decrypt` with `aes-256-ctr` and `aes-128-ecb`
  (for the Poly1305-AES nonce block only), `hash('sha256')`, `hash_pbkdf2('sha256')`,
  `random_bytes`, `hash_equals`. If `ext-openssl` is missing the plugin refuses to run; it
  is universal on hosting. The engine uses nothing from sodium.
- **Hand-written code** is limited to three algorithms PHP does not offer, all pure integer
  arithmetic:
  - Poly1305 ([ADR 0027](adr/0027-poly1305-in-pure-php.md)): poly1305-donna with 26-bit
    limbs, no secret-dependent branches or lookups; verified against RFC 8439 and 400
    libsodium vectors.
  - scrypt's ROMix/Salsa20/8: verified against RFC 7914 vectors and against key files that
    restic created and calibrated.
  - The Rabin chunker plus GF(2) polynomial arithmetic: verified against a vector from
    restic's chunker library and, indirectly, against `restic backup` (a plugin backup of
    files that restic backed up adds no data blob); not security critical.
- **Verification order** on read: object id (SHA-256 of ciphertext file) → Poly1305 tag →
  decrypt → blob id (SHA-256 of plaintext) → JSON shape and the limits of T-19. A failed
  tag aborts the job with `authentication_failed`, a wrong id or a malformed object with
  `repository_damaged`; the UI explains that the repository may be damaged and points to
  `restic check`. In a check job the same failures become findings and the check goes on.
- **Write order** on backup: encrypt → append to pack → upload pack (server verifies the
  SHA-256 name) → record pack in the checkpoint → write index → reference blobs in trees → write
  snapshot. A crash at any point leaves at most unreferenced data, never a snapshot that
  references missing blobs.
- **Conformance** ([ADR 0023](adr/0023-restic-cli-as-conformance-oracle.md)): every change to
  `Crypto`, `Format`, `Engine` runs the oracle suite: PHP-written repositories pass
  `restic check --read-data`; `restic restore` reproduces the fixture byte for byte; PHP reads
  and restores repositories written by restic (format version 1, and version 2 with
  `ext-zstd`);
  the unit suite decodes vectors recorded with restic 0.19.1 (`bin/record-vectors.sh`: the
  raw repository files, and the master key, config, snapshot, index and root tree as
  `restic cat` prints them).
- **Review** ([ADR 0024](adr/0024-governance-and-quality-assurance.md)): the project has one
  maintainer and no external audit before 1.0. Compensating controls: differential tests
  against the restic CLI, known-answer vectors, mutation testing as a merge gate, nightly
  fuzzing of every parser, a self-review checklist and a 24-hour cooling-off period for
  `Crypto`, `Format` and `Engine` changes, unless an entry of ADR 0024's "As built" list
  waives the 24 hours for a stated time: such an exception is recorded there with its date
  and its end, and a pull request that uses it says so in its checklist. The residual risk is
  accepted (T-14).

## 7. Network

- Only `https://` repository URLs. The rest-server option accepts any host, port and path;
  the BorgBase preset requires a `*.repo.borgbase.com` host
  ([ADR 0025](adr/0025-repository-servers.md)).
- WordPress HTTP API with `sslverify => true`, `redirection => 0`, explicit timeouts, basic
  auth via header, plugin User-Agent, no cookies (`WordPress\WpHttpClient`). `sslverify` is
  passed as a request argument on every repository request, and the plugin has no setting
  that turns it off. Other code on the site can change request arguments through WordPress'
  HTTP filters, and snippets that switch certificate verification off for a whole site are
  common. While a repository request is under way, the client therefore registers its own
  callbacks last on `http_request_args`, `https_ssl_verify`, `https_local_ssl_verify` and
  the `http_api_curl` action, for this request's URL only, and puts verification, the
  certificate bundle and the ban on redirects back. The integration suite switches
  verification off in all three ways and expects the connection to a server with an
  unknown certificate to fail. This holds against careless code, not against code that
  means harm: such code runs in the same process and could read the passwords as well (§3).
- Reads, listings and deletions are retried on network errors, on 429 and on 5xx other than
  507; uploads on 429 and such 5xx, but not on network errors. Every other 4xx is final and
  mapped to a dedicated error (401/403 → credentials or append-only; 404 → missing; 400 →
  upload rejected), as is 507 (quota).
- A CA certificate can be uploaded for a self-hosted server with self-signed TLS; it applies
  only to requests to that server, and only certificate blocks are taken (§5.5). Disabling verification has no equivalent in the plugin.
- Requests from the site to itself (the exposure probe, the loopback check and loopback
  chaining) follow core's `https_local_ssl_verify` filter, as core's own loopback requests
  do. They carry no secrets and never reach the repository server.
- The database dump opens a connection of its own to the site's database server, with the
  host, user, password and database that `$wpdb` connected with, or those of the `DB_HOST`,
  `DB_USER`, `DB_PASSWORD` and `DB_NAME` constants in `wp-config.php` where `$wpdb` does not
  expose them, and with the client flags of `MYSQL_CLIENT_FLAGS`
  (`WordPress\WpdbConnection::dedicated()`, [ADR 0021](adr/0021-database-streaming.md)).
  The plugin does not store the database password, and an error of that connection carries
  the server's error number, never its text. Before it connects, the adapter reads the TLS
  cipher of the site's connection. Where that connection is encrypted and the client flags do
  not ask for TLS (`MYSQLI_CLIENT_SSL`), for example because a database drop-in sets up the
  encryption itself, or where the cipher cannot be read because the status query returns no
  row, it opens no second connection, so that the account does not authenticate in the clear
  beside an encrypted site. An empty cipher means that the site's own connection is not
  encrypted: the adapter then tries to open the second connection with the same client
  flags, which encrypt it only if they ask for TLS. The dump reads through a second
  connection only if it could be opened and is shown to reach the same server and database
  as the site's and to be encrypted if the site's connection is. A connection that fails
  one of these checks is closed, and the dump then reads through `$wpdb`, as it does when no
  second connection was opened. With `MYSQLI_CLIENT_SSL` in the flags, the dump's connection
  verifies the server's certificate as those flags say, which can differ from TLS settings
  that a drop-in makes itself.

## 8. Filesystem

- The private directory and every directory below it are `0700`. `umask(077)` is in force
  only while `PrivateDirectory::ensure()` creates the directory, its deny files and its
  subdirectories; afterwards the previous umask is restored. Files get explicit modes where
  the plugin sets them: `Files::write_atomic()` (a temporary file in the same directory,
  `chmod 0600`, then `rename`) writes `job.json`, the dump state, the index cache and the
  checkpoints of unlock, forget, prune and check, and the CA certificate gets `0600` after it
  is written. Backup checkpoints and node files get `0600` before their content is written
  ([ADR 0032](adr/0032-run-checkpoint-files-and-cleanup.md)). The event log is created with
  the mode that the process umask gives; it relies on its `0700` directory. Nothing is
  written to the system temp directory.
- Besides the live files it changes, a live apply or undo writes one file outside the
  private directory, its maintenance marker: `.maintenance` in the WordPress root, a hard
  link to `maintenance.php` in the job's `0700` directory. The inode has mode `0644`, as
  core gives its own marker, because PHP processes of other system users read it in every
  request. It names the job, the plugin, two URLs and the SHA-256 of the control token; it
  holds no secret. Its content proof, `maintenance.sha256`, is `0600`. Every tick checks
  the private copy against the proof before it renews the marker, and cleanup removes the
  marker only while it is that inode with that content (ADR 0041). Where OPcache refuses to
  drop the compiled marker (`opcache.restrict_api`) on a server without timestamp checks,
  the job stops before its next change.
- The cache holds one file per repository, the merged index, sealed with the master key
  (encrypted and authenticated). A cache that fails authentication is ignored and rebuilt
  from the repository. The lengths between its sealed pieces are not authenticated; a
  length that no piece can have is treated the same way, before any memory is reserved
  for it.
- Packs are built in memory, not in files. The KDF table is the one sensitive temporary file
  and is deleted when the derivation finishes.
- Restore staging is plaintext by necessity. A restore job
  ([ADR 0037](adr/0037-restore-job.md)) stages into `restores/<job-id>/` of the private
  directory, after a preflight that refuses a directory that is served. The staging
  directory, `files/` in it and every entry below are owner-only
  ([ADR 0036](adr/0036-selected-file-staging.md), next point); a job that fails or is
  cancelled removes what it staged. A request to cancel that comes after the last file is
  staged ends only the archive or the database rehearsal, and the job keeps its complete
  staging until it expires like any other. The staged files of a finished restore expire
  ([ADR 0040](adr/0040-restore-staging-expiry.md)): `restore.staging_expiry_hours` after
  the job finished, 24 by default and 168 at most, they leave the list, and the next
  heartbeat deletes them, as it deletes at once what a job that did not succeed left
  behind. An administrator can remove them earlier (`DELETE /restores/{id}`). The removal
  takes a job ID and nothing else as a name, renames the directory before it deletes, and
  removes symbolic links without following them. Residual risk: until then an exposure of
  the private directory exposes the staged files too, for the configured hours and, where
  WP-Cron does not run, until the next request brings a heartbeat; a tree that the file
  system refuses to delete stays, unlisted, and is tried again at every heartbeat. So do
  the preview data and undo workspaces that the file system refuses to remove; neither
  keeps other staging from expiring, and a private directory that the configuration names
  through a symbolic link is used by its real path, so that its checks hold. Two
  states keep staged files past their expiry with no heartbeat to end them. A deactivated
  plugin has no heartbeat: what is staged stays until the plugin is activated again, whose
  first heartbeat removes what is due, or uninstalled. A staging directory whose job
  document this version cannot read, for example after a downgrade, is neither listed nor
  removed, because nothing proves that its job has ended; it goes with a version that can
  read the document, or with the uninstall. A document that cannot be looked up, below a job
  directory that the PHP user cannot search, counts as one that cannot be read, and the
  staging of a pruned job whose report cannot be looked up is not touched either. While any
  stored job cannot be read, no staging and no sealed review expires, no undo journal is
  deleted, and no staging is removed on request: that job may be an apply whose undo needs
  them, or an undo that still runs. Every new job is refused meanwhile with a code that names
  the job, and so is the removal of a staging.
  Active review, apply and undo jobs can pin their source while they run. An apply keeps
  its staging, its sealed review and its undo journal for its 24-hour recovery window, also
  while the records of its undo (`undo/attempted`, `undo/reverted`) cannot be looked up or are
  not regular files; its undo is refused until they can be read. A record counts
  as missing only where its name is missing from a directory that the PHP user can search.
  Database rehearsal reports and ZIP downloads share staging's ownership and expiry rules.
- Who may do what with staging: staging needs the backup capability alone, because the
  staged copy stays in the private directory, readable by the PHP user only. Taking it out
  of there is guarded: the download of a restored file or ZIP needs the WordPress password
  and is recorded (§5.5); the restore report and the rehearsal's report hold metadata and
  need the capability alone. Applying files or tables to the live site needs the checks of
  T-01 and T-02.
- `restores/` and every staging directory in it (`restores/<job-id>/`) carry the deny files
  and the empty `index.php` of the private root. The restore job writes them when it creates
  the directory, and every request that prepares the private directory adds those that are
  missing, for staging from before; a directory set aside for removal and a link are left
  alone. They are defence in depth: where a web server ignores the deny files but lists
  directories, `index.php` keeps it from listing the job IDs and what a restore staged.
  The staged tree itself gets no such file, because it is the snapshot's content.
- Restore staging is owner-only whatever the snapshot recorded: every staged file is `0600`
  and every staged directory `0700`. A snapshot's `0644` or `0666` file and its `0755` or
  `0777` directory are never staged with those modes; the original mode is kept in the
  report (`entries.jsonl`) for the later apply step. `Restore\Files::open()` creates staged
  files, the report, the checkpoint and the local lock file under a umask of `077`, so that
  a request killed right after creating one leaves nothing wider, and sets `0600` again on
  every open, which also covers a filesystem whose default ACL overrides the umask.
- The request of a restore job is validated before the job exists: the snapshot ID is 64
  hexadecimal characters and never part of a local path, and the selected paths are
  snapshot paths, checked by the engine's `Selection`, that only choose entries of the
  snapshot. The staging directory is named by the job ID alone.
- The version 2 restore engine validates selected paths in a first pass, requires empty
  private staging, binds directory/file identities and checks parent components. It
  refuses existing symbolic/hard links and unexpected entries, and an entry that the
  filesystem finds under a name its folder does not list is another snapshot entry, which
  that filesystem takes for the same name: the restore stops with `staging_names_equated`
  and its log names both paths, or, where it cannot read the folder to its end before the
  deadline of its tick, with `staging_folder_unread`; snapshot links and special
  nodes are recorded outside the payload, never created. Local flock, creation intents and
  committed file/report offsets make interrupted ticks repeatable (ADR 0036). These checks
  rely on the caller keeping staging private; portable PHP cannot eliminate races with a
  local process that controls those directories. The live planner binds each operation
  to the verified source and destination. The worker rechecks the reviewed state before
  writing. PHP keeps the real path of every folder that a process resolved for two minutes
  (`realpath_cache_ttl`), in a PHP-FPM worker across requests, and clearing that cache for
  one path leaves those of its parents. (PHP keeps no such cache where it starts with
  `open_basedir` set, as in `php.ini`; an `open_basedir` that is set later, measured with
  `ini_set()`, leaves the cache on.) Until 2026-12-02, 23 checks that read or compare
  real paths answered from that cache, seven after clearing it for their own path and
  sixteen without clearing it, so that a parent that another process had replaced with a
  link after the worker resolved it still counted as a folder: the markers of an undo window
  and of a stored job, the private files of a file plan, of the kept entries and of the
  spelling index and the working directories that hold them, the live files of a
  verification and the folders that an undo review would remove, the restore engine's
  directories, the staging of a database import, the removal of a preview, the job folder
  and root of maintenance, the private directory's own canonical path, its place below a web
  root, a probe's observation and what a backup leaves out, and the zip writer's place for
  an archive. They read the real path with the whole cache cleared now
  (`Files::real_path()`). Every other call of `realpath()` comes after such a clearing in
  the same step, or its answer is checked again after one, or it compares two real paths of
  one request with what WordPress loaded in it (`Container::listed_plugin()`). Browser
  downloads require a single-use grant and a still-eligible staged file.
- A live file apply synchronises each journal record to disk before the live change it
  authorises, and each private copy before the record that names it (ADR 0041). Every job
  document is synchronised too, and a new job directory in `jobs/` before its first
  document, so that a power loss cannot leave a partial apply without the record of its
  undo journal. What a process of the same user changes in a live entry between the
  worker's last check and the rename or unlink is lost, and such a rename can replace an
  empty directory created at the same name in that moment. In a folder of more than 2,048
  names, a second spelling of a name that another process creates in the same second as
  one of the worker's own changes can stay hidden from the worker's rechecks for up to
  about one and a quarter seconds. A background review, and the apply's check before
  maintenance, read the names of such a folder only in one reading during which the folder
  did not change; after five readings in a row that changes cut short, a preview and the
  apply stop, and an undo review keeps the folder's entries.
- The zip writer for downloads (`Storage\Zip\ZipWriter`, ADR 0038) reads staging the same
  way: it inspects every entry with `lstat()` and ends on a symbolic link, a second hard
  link or a special file. It refuses names that are not valid UTF-8 or that could leave the
  directory an archive is unpacked to (`..`, an absolute name, a drive letter, a backslash,
  a NUL). The unfinished archive, its checkpoint and the finished archive are `0600`.
- The private directory is excluded from backups except the virtual `spool/` paths. File
  apply never writes a snapshot's `spool/` to the live site, also after the private
  directory has moved; the database rehearsal reads the dump from staging.

## 9. WordPress layer

The admin menu, REST routes and worker authorization share the configured backup
capability (default `manage_options`). Live file and database operations apply the
additional checks in T-01 and T-02. Staging and rehearsal use the backup capability.
Every route that asks for the WordPress password asks through one check, which counts
wrong passwords per user, slows them down and reports them to `wp_login_failed` (§5.5).
Multisite is refused. The download handler accepts a one-time bearer grant issued through
the authenticated REST API; the grant of a restored file or ZIP also needs the WordPress
password and is recorded (§5.5). It uses POST, streams the verified descriptor and disables
caching. The maintenance of a live file change or database exchange admits the initiating
control cookie or header to the ordinary WordPress authorization checks for that job; a
`rest_route` in a form body, by which WordPress would route the request elsewhere, is
refused. The browser gets that cookie with the review, before it confirms (ADR 0041): the
control of its login session, HttpOnly, SameSite=Strict and Secure over HTTPS, derived and
stored nowhere: an HMAC-SHA256 over a label of its own, the user ID and the session token,
keyed with the key material of the secret store, so that every answer of one session sets
the same value and none, also one that arrives late, can contradict another. Its secrecy
rests on the session token, which only the browser's HttpOnly login cookies hold;
WordPress stores the token's SHA-256 only, from which the value cannot be computed, and
the key material, empty where `wp-config.php` defines no salt, is a second factor where it
exists. A confirmation by that session takes it as the job's grant, whether or not the
request presents it, where its answer can set the cookie; where output has begun before
the answer (`headers_sent()`), only where the request presents it, compared in constant
time with the value derived for the session, and otherwise the job gets a token of its
own, which the answer carries as `control_token`, as before. The session's value goes into
no body of an answer, no URL and no log. With it and nothing else, a request passes the
maintenance gate of a job that this session confirmed, while that job's marker holds the
site, and then meets WordPress's own authentication; between two jobs it admits nothing.
Where the token of a confirmation was good for one job, the value is good for every job
that the session confirms, for the session's lifetime (a logout ends the session token);
and since the cookie's path is `/`, another application on the same host receives it,
where it buys that passage and nothing else. A client that an application password or
anything other than the cookies of its login session authenticated gets none: its
confirmation makes a token of its job, which only its answer carries. A review never
replaces a cookie that is another value and the control of the job at work. Salts that
change while a job runs, at a rotation of the constants of `wp-config.php` or where a
database exchange brings back other salts that WordPress keeps in the database, leave the
job the control that its confirmation fixed, and later reviews derive the value anew, from
the new key material or in the next login session where the change ended the session (ADR
0041, ADR 0043). From `ddfc9737` to `919b89fa` the review drew a random credential, which
a file in the private directory bound to the session and its reviews: two answers of one
session could set different values, and one that arrived late could take the control of a
running job from its browser. The maintenance also
admits `wp-cron.php` and the plugin's own WP-CLI command. Any other WP-CLI
command runs with the site's plugins, as during core's maintenance. An admitted request loads
only this plugin, releases only its cron events and cannot store the plugin list it booted
with. The gate decides when WordPress boots the request, before the must-use plugins load; an
evaluation of the marker after that, as WordPress's fatal error handler makes at the end of
every request, admits nothing and adds no filter. During maintenance the worker sees filters only from `wp-config.php` and must-use
plugins, so a `file_mod_allowed` or capability filter in a regular plugin or the theme applies
at confirmation and preflight only (ADR 0041); for a database exchange, a capability that only
such code grants stops the job at the exchange. A database exchange runs only in such an
admitted request, so that no plugin of the generation that was live goes on after the RENAME
against the one that is live then; the tick that enters maintenance ends there, and enters it
only where the plugin brings that request at once: one of the plugin's own requests to the site
itself arrived after the job was confirmed, the tick is the job's tick from the admin page with
its control token, or the plugin's command runs at a terminal; where the site requests itself, the
entry sends that request whatever the driver, and it asks once whether it does. The plugin starts
no process for it (principle 3). The plugin's request to the site's `wp-cron.php` goes through
WordPress's `cron_request` filter, as WordPress's own spawn does, so that it takes the route that
a filter gives the spawn. Of what the filter returns the plugin takes the address only where it
names this site's `wp-cron.php` and still carries the request's key: http or https, the host of
the site's address or a loopback address (`localhost`, 127.0.0.0/8, `::1`) with any port, the path
of the site's `wp-cron.php` and the key as `doing_wp_cron`; and of the arguments the headers, the
cookies, `sslverify`, `user-agent` and a timeout of at most five seconds, each of the type that
WordPress takes (not `httpversion`, which WordPress does not pass on to the transport). It never
reads the answer, whatever the filter says, and takes no other argument; with cURL, WordPress's
transport where PHP has the extension, the sending still holds the tick until `wp-cron.php` ends its
answer or the timeout passes, at least a second there, and a connection that fails is seen only with
the streams transport: with cURL such a request counts as sent, and its miss is found by its key a
minute later. A request that the filter points anywhere else, or whose key it changes, is not sent:
the plugin sends its key to no other host, and the site then counts as one that does not request
itself, so that such a site, as one whose filter names a container's web server, needs the tab or
the command. What WordPress itself does holds as before: it sends its own spawn, with its own key,
wherever the filter points, also to run the plugin's tick event that a refused request scheduled;
and on a site with an HTTP proxy it sends a request to a loopback address, or to the site's host
spelt otherwise than in the site's address, through the proxy, which then sees the key, the plugin's
too (`WP_HTTP_Proxy::send_through_proxy()` exempts only `localhost` and the site's host as written).
Only the plugin's own requests count as evidence that the site requests itself, and only where
WordPress runs them: a request to `wp-cron.php` that carries the key of the last one that it sent,
or of the one that the last entry into maintenance sent, counts when its tick or heartbeat begins,
which `wp-cron.php` runs only while WordPress's lock holds that key; it is noted at the time at
which the request began, and once for its key, where PHP gives that time. WordPress's spawn, whose
key is WordPress's, does not count, nor a cron service's request, which carries none. A review
where nothing is known sends a probe, only where it is applicable: a request to `wp-cron.php` by
the same route, with a key and a record of its own, which schedules no event and leaves WordPress's
lock alone, so that it runs nothing: its key has 21 decimals, a shape that no key of the lock has. It is noted as its request boots, where `doing_wp_cron` is
exactly its key, once, and only within a minute of its sending. The review notes that it asked
before the probe goes and looks for it for two seconds; the reviews of the next hour send none
unless a request of the plugin's arrived since, and none while a job is at its exchange. While
the site is in maintenance for a database exchange, or its attempt has begun, the plugin sends no
request to the site itself but the entry's.

Who can know a key: a key is the time of its sending to 22 decimals, a probe's to 21, so that a
second of uncertainty leaves about a million values, each a WordPress boot to try. It is in no answer of the
plugin's and not in the job's log, but it is in the site's database (the plugin's transients and
WordPress's `doing_cron`), in the job's document, in the access log of the web server that the
request reached, at an HTTP proxy (above), and in the hands of other plugins' `cron_request` or
HTTP-logging filters: with whoever can read one of them. What such a one can do with requests from
outside at most: with a probe's key, within a minute of the probe and once, make the site count as
one that requests itself, as the next review then says; with the key of another request of the
plugin's, only while WordPress's lock still holds it (WordPress's next spawn takes the lock over
once it is a minute old and an event is due), the same. Where the plugin's own requests do not
arrive, that gives a job one entry into maintenance for a minute for a request that does not come,
after which that request is recorded as missed and the job ends as unadmitted; the key of an
entry's own request, replayed after its maintenance lapsed while the lock still holds it, lets the
job try again with a new entry, one more minute for each such key, up to the job's attempts.
Nothing else changes by it: a request from outside with the entry's key, while the lock still
holds that key and the marker the site, is admitted and runs the job's confirmed exchange, as the
entry's own request would. Two interleavings are left, and neither gives more than the above
(ADR 0043): where two requests with a probe's key overlap with a review that writes the next
probe's record, the second, between its reading of the record and its removal, can take that
record and count once more, by its own start within the first probe's minute, and that review
learns nothing from its own probe and can take that arrival for its answer; and two arrivals
whose notes overlap can leave the earlier one in the record, after which a job that needed the
later one waits for a driver or for the next arrival.

A database marker stops holding the site and admitting requests a minute after its last renewal.
The admitted request saves that its attempt began, then renews it, and renews it every second while
it waits, and once more before it accepts a quiet interval and under the write barrier right before
the RENAME, each time in one step with a look at it: the step reads the time of the last renewal,
renews the marker, reads the clock again, and answers that the marker held only where that reading
is still within the window of the time read first, and only while the job's maintenance is still
the entry that the attempt began in. The look takes the marker for the job's only where it is the
job's file with the job's bytes (`maintenance.sha256`), so that a marker changed in place, which
keeps its file and gets a fresh time, stops the attempt as another marker does
(`maintenance_failed`), and the step looks again after its renewal, so that a marker removed in
between counts as one that did not hold. Where each step answers that it held, the marker held the
site without a gap from the entry to the last step, so no ordinary request boots between the entry
and the last step; a hold-up of the admitted request for longer than the minute, between two steps
or within one, ends its attempt without the exchange at its next step, and the job tries again
with a new entry. A request in the maintenance that fails before its attempt begins, as for a lost
connection, ends that entry as well: the site leaves maintenance at the failure and the job enters
again after the pause before its retry, so that no such pause keeps the site in maintenance; on a
host where the runner lock does not hold, a tick held up beyond its lease can still fail into a
later entry's maintenance, which then ends with its window (ADR 0043). After the last step no look
follows: a request that boots in the few statements
to the RENAME, or after it, reads the site's options first, waits for the write barrier, and reads
the generation that the RENAME brings live. That holds because the plugin refuses an exchange where
a persistent object cache is in use (`persistent_object_cache`, at the review, at the entry and
when the admitted request begins), from which such a request could read the earlier generation
instead. Accepted: clocks that differ between web servers that share the site's files, and a
filesystem whose clock runs behind PHP's by more than the minute, which fails closed. Where no such
request comes, the job stops before it changes a table (ADR 0043). The control token of a database
apply and undo is issued and scoped as that of a file change: to the reviewing and confirming
client only, and
the gate admits a request that carries it while the job's marker holds the site to two kinds of
route only, the job's own, which carry its ID (`GET /jobs/{id}`, `GET /jobs/{id}/log`,
`POST /jobs/{id}/cancel`), and the plugin's own screen with the shared reading routes that it
needs (`GET /status`, `GET /restores`, `GET /undo`). That is the gate's admission alone:
WordPress's authentication and the capability check of the route apply to each such request as to
any other; one authenticated by the administrator's cookie needs the REST nonce besides, one with an
Application Password needs none. The plugin enqueues admin assets
only on its own screen and uses local WordPress scripts.

The routes and the command that read snapshots (`GET /snapshots…`, `ls`) treat every name,
link target, time and tag of a snapshot as untrusted: another client of the repository, or
whoever holds its password, chose them. A snapshot ID is 64 hex digits and a path passes
`Engine\Snapshot\Path::parts()` before the repository is asked; a path token is bounded
before it is decoded, and a path only ever selects entries inside the snapshot, never a
file of the site. A directory is answered in pages of at most 1000 entries. Text that is
not valid UTF-8 reaches a response only with replacement characters, and the command line
prints names, link targets and the host names of `snapshots` with control characters
quoted, so that a stored name cannot send escape sequences to a terminal ([ADR 0039](adr/0039-snapshot-routes.md)). The answers hold file
names and the site's manifest, no secret; like every route they need the capability. A
read creates a shared lock in the repository and removes it, which is its only write there;
on the site it writes encrypted trees and the index into the cache of the private directory.
The retention preview of the snapshot list decides with the policy of the forget job and
deletes nothing. The Snapshots tab of the admin page inserts every name, tag, link target
and manifest field as a text node, shows a link only as text, and asks for a directory by
the token the server issued. Each such text stands in an element that isolates its writing
direction, and one with a control, zero-width or right-to-left character is shown in
double quotes with Go's escapes, as the command line prints it, so that a name cannot pass
for another one; the reviews of a restore show table names the same way, and the review of the
discard of a database binding and the list of discarded bindings the names of their databases,
servers and tables. A name that a database reports in bytes that are not UTF-8 is answered with
U+FFFD in place of each such byte, and its review's digest covers the bytes. A valid name is
`exact` all the same: the flag says that the text is the stored name, not how it looks.
A database restore goes further for table and view names, which a review, a report, a log
and other tools show: it refuses a dump with a name that does not print as itself (T-30). The paths ticked for a restore are kept in the page alone;
what a restore accepts is checked on the server when one is started.

## 10. Backup integrity and ransomware resistance

- Detect **append-only** automatically and recommend it; with append-only the retention mode
  is `external` ([ADR 0010](adr/0010-retention-and-append-only.md)). When the connection
  test finds that deletions are allowed, the wizard recommends to turn on append-only on the
  server: *"Then nobody who takes over this website can delete your backups."* On an
  append-only server it says: *"this site will never be able to delete backups."*
- `keep-within` default; monthly structural check with sampled data verification; a failed
  check blocks nothing but raises a persistent critical notice.
- Manifest records what was backed up. A reminder for restore drills does not exist yet and
  is planned for Milestone 3; an automated drill is on the backlog.
- Repository format version 1 for plugin-created repositories: no compression means no
  ambiguity about what the plugin can read back.

## 11. Supply chain

- **Runtime**: zero third-party PHP or JavaScript packages, no binaries, no downloads.
- **Development dependencies**: Composer packages are pinned by `composer.lock` and updated
  by Dependabot with CI gates, as are the GitHub Actions. PHPStan is the exception: it is
  installed from its release PHAR through an inline Composer package without a checksum,
  which Dependabot cannot update. The tools outside Composer are pinned by hand with SHA-256
  checksums: the restic CLI (0.20.0, 0.19.1, 0.18.1, 0.14.0), rest-server, Infection and WP-CLI in
  `bin/install-test-tools.sh`, WordPress for the test site in `bin/test-site.sh`. A version
  bump is a reviewed pull request; nothing picks up a new release by itself (planned for
  Milestone 3). The linter for the admin script comes from npm: ESLint and
  `@wordpress/eslint-plugin` with exact versions in `package.json`, and the about 400
  packages they bring pinned with their hashes in `package-lock.json`. CI installs them
  with `npm ci --ignore-scripts`, so no package runs a script while it is installed. Their
  versions are raised by hand as well.
- **CI**: actions pinned to commit SHAs, minimal permissions, no secrets for fork PRs; the
  restic CLI used as a test oracle is installed in CI from upstream releases with checksum
  verification. One job runs software that the project does not pin: the Plugin Check
  action itself is pinned, but it installs the current `@wordpress/env`, WordPress and
  Plugin Check when it runs. That job has a read-only token and no secret.
- **Distribution through WordPress.org** ([ADR 0017](adr/0017-distribution-via-wordpress-org.md)):
  updates only via WordPress.org; SVN deployment automated from signed tags in a protected
  environment with manual approval and a dedicated SVN password; 2FA on all committer
  accounts; post-release diff of the SVN tag; no packages on GitHub.
- **Repository hygiene**: branch protection with required status checks and no direct
  pushes, signed commits, `SECURITY.md`. The checks that exist are PHPCS, ESLint for the
  admin script, PHPStan, Plugin Check on the built package, the build of the translation
  template, the check that the commits of a pull request are signed off (it does not run
  on pull requests that Dependabot opened), the unit, database, conformance and
  integration suites and mutation testing
  ([`04-development-and-quality.md`](04-development-and-quality.md) §6). CodeQL for
  JavaScript is not set up yet and is planned for Milestone 3.

## 12. Logging and redaction

`Support\Redactor` masks the secret values it knows in what is written to job files
(`job.json`) and to event lines (`events.log`). It knows three values: the repository
password, the REST password, and the pair `user:password` of the REST credentials. Each is
replaced by `[redacted]` in three forms: as it is, URL-encoded and base64-encoded. The
base64 of the pair is what an `Authorization: Basic` header carries. A value of fewer than
four bytes is not registered, because replacing it would destroy ordinary text. The redactor
has no general pattern for `Authorization` headers or for credentials in a URL: a secret it
does not know passes through.

Diagnostic strings are masked before JSON encoding so that quoting or backslashes cannot
hide a password. The job's schema keys, states, IDs and restore selection must survive
a retry byte for byte. Those fields are operational inputs and must never carry
credentials. Error messages, warnings and current-path diagnostics are redacted.

It is a second line of defence: REST error payloads and e-mails do not pass through it,
because they are built from codes, times and counts, never from log lines or exception
texts. There is no HTTP log. Logs stay in the private directory, are capped at 1 MiB per
job, and are served only through the capability-checked endpoint. No telemetry, no external
logging.

## 13. Secure defaults enforced by the wizard

Three of the defaults are enforced by the core, whatever sends the request: the length of a
chosen repository password, the read-back of stored secrets and the retention floor.

| Default | Enforcement |
| --- | --- |
| HTTPS to the repository server | URL validation: `https://` only, for both server options |
| Strong repository password | generated (32 characters, 192 bits). Enforced by the core: a password that somebody chose for a new repository, in the request or in `wp-config.php`, must have at least 12 characters, else `Setup::create()` refuses with `password_too_short` |
| Recovery kit acknowledged | required before the first backup and before enabling the schedule; enforced by the core: jobs are refused with `setup_incomplete` until the setup is completed |
| Private directory protected | When the probe reads back its random token, the Doctor reports a critical finding, setup refuses with `environment_blocked` and backups stop. If the site cannot reach itself, the wizard requests the probe from the browser. An inconclusive result allows backups. Plaintext staging requires a verified denial at every public URL or verified storage outside the document root. |
| Secrets decryptable | enforced by the core: `EncryptedOptionStore::set()` reads every secret back after it stored it; if the secret is not there or comes back changed, saving fails with `secrets_undecryptable` |
| Retention floor | enforced by the core (`Schema::retention_floor()`): `retention.keep.within` of at least one day, or `retention.keep.last` of at least 1. The settings refuse a change below it with `retention_floor`; a forget job that finds such a pair stored fails with `configuration` and deletes nothing |
| Sensible schedule | daily backup at a randomised minute, weekly prune-lite, monthly check |
| Notifications on | e-mail on failure to `admin_email` |
| Supported repository | version 1, or version 2 with `ext-zstd`. Without the extension a version 2 repository is refused when it is unlocked, in the wizard as in every job, with `repository_unsupported_version`; the Doctor reports the same as a critical finding, which keeps the setup from being completed |
| Append-only | detected automatically and recommended; retention switches to `external` when present |

## 14. Disclosure policy

`SECURITY.md`: private reports via GitHub Security Advisories, acknowledgement within 72
hours, coordinated disclosure, credits in the changelog. Supported versions: the latest minor
release. `readme.txt` links to the policy.

## 15. Pre-release security checklist

- [ ] `reveal(` call sites equal the allow-list.
- [ ] Banned-function sniff passes (`exec`, `shell_exec`, `system`, `passthru`, `popen`,
      `proc_open`, `eval`, `unserialize`, `extract`).
- [ ] The release passes `tests/Integration/AccessTest.php`, including anonymous,
      delegated-role and registered-route coverage, and its packaged download test.
- [ ] Conformance suite green against the pinned restic releases (0.20.0, 0.19.1, 0.18.1, 0.14.0)
      and the latest release at that time.
- [ ] Covered mutation score of `Crypto`, `Format` and `Engine\Forget` at or above 90 %;
      nightly fuzzing without open crashes; self-review checklist
      ([`04-development-and-quality.md`](04-development-and-quality.md) §9.1) completed for
      every security-relevant change.
- [ ] Live smoke tests pass against a TLS rest-server with a private CA and against
      operator-provisioned BorgBase repositories in normal and append-only mode.
      [Operator smoke procedure](../tests/Live/README.md).
- [ ] Nonce-uniqueness and MAC-failure tests green; tests of the size limits green (the
      limits are in T-19).
- [ ] Log fixtures from integration runs contain no secret value.
- [ ] On Apache and nginx the real WordPress HTTP probe identifies both protected and
      exposed storage, removes its temporary file and permits plaintext staging only for
      protected storage. [Native server test](../tests/Hosting/private-directory.sh).
- [ ] The release passes file-plan and apply tests for symlinks, `..`, outside-root destinations and protected startup paths.
- [ ] Append-only run against `rest-server --append-only`: a forget or prune job ends as
      `skipped: append_only`, retention switches to `external`, and lock release still works.
- [ ] Plugin Check reports no errors; remaining warnings are the documented ones.
- [ ] `readme.txt` discloses the external service (the repository server, and BorgBase for
      its preset) accurately; deployed SVN tag matches the built package.
