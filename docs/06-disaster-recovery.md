# 06 · Disaster recovery

If WordPress still runs, restore files to private staging from the Backups page and
download them there. If the server is gone, use the recovery kit and the public restic
command line on another computer. The kit's commands require restic 0.16.1 or newer for
the REST credential environment variables. Repositories created by the plugin use format 1.

## The recovery kit

Produced by the setup wizard, stored outside the server (password manager, printed in a
safe). The examples in this guide use a rest-server of your own at `backup.example.net`:

```
Backup recovery kit
========================================
Site: https://example.com
Created: 2026-11-09 14:05 UTC
Plugin version: 0.1.0

Repository: rest:https://backup.example.net:8000/site/
REST username: site
REST password: <REST password>
Repository password: <repository password>
Repository format: 1

Restore without WordPress, on any computer with restic 0.16.1 or newer:
  export RESTIC_REPOSITORY='rest:https://backup.example.net:8000/site/'
  export RESTIC_REST_USERNAME='site'
  export RESTIC_REST_PASSWORD='<REST password>'
  export RESTIC_PASSWORD='<repository password>'
  restic snapshots --host 'example.com' --tag 'backups-for-restic,site:100680ad546c'
  restic restore latest --host 'example.com' --tag 'backups-for-restic,site:100680ad546c' --target ./restore

The database is in the snapshot under the plugin's spool/database folder. In that directory, import the .sql files into an empty database in name order. Replace recovered_site with its name: cat ./*.sql | mariadb --binary-mode recovered_site
Keep this kit away from the website, for example in a password manager.
```

For a rest-server with its own certificate authority, the kit also contains the CA
certificate: save it as `ca.pem` and add `--cacert ca.pem` to every restic command, as the
kit's recipe does. The kit carries the certificate of the saved server; one that was only
used for a connection test is not in it until that server is saved. A site whose stored
certificate file holds more than certificate blocks, as one uploaded before 2026-12-07 with
its private key, shows no kit ("The stored CA certificate of the repository server holds
more than certificates.") until the certificate is uploaded again under
**Backups → Settings**.

The kit's import command is for a dump as the plugin writes it since 2026-12-07. In an earlier
one, a table's name with a line break runs as SQL at the import: before you import such a
dump, with the kit's command as with any other, run the check of the table names in step 5 of
Scenario B in the directory of the files, and do what that step says for each file that it
lists.

After setup, a shell operator can display another copy with
`wp backups-for-restic recovery-kit`. Use a private terminal. To export a new file,
choose a previously unused path outside the website, on storage you control:

```sh
(umask 077 && set -C && wp backups-for-restic recovery-kit --force > /private/path/recovery-kit.txt)
```

The site records each delivery. Store the file with the other offline recovery material.

| Lost item | Recoverable? | How |
| --- | --- | --- |
| REST username/password | yes | add a new `.htpasswd` entry on your rest-server; a hosted service such as BorgBase issues new ones in its control panel |
| Repository URL | yes | on rest-server it is your server URL plus the repository path; a hosted service shows it in its control panel |
| Repository password | **no** | restic's encryption is end-to-end; neither the storage provider nor the plugin author can help. If the WordPress site still works, the plugin shows the kit again after re-authentication |

## Scenario A — the site is damaged, WordPress and the plugin still work

1. Open **Backups → Snapshots**, select the snapshot and tick the files or directories
   you need. **Select entire snapshot** includes every path.
2. Choose **Build a ZIP for download** if you want one archive. Its size is about the
   total size of the staged files. It is built only if the disk has room for it beside
   them and 64 MiB more; otherwise the job says so, and the files can be downloaded one by
   one. Select **Restore to staging** to start the job. Cancelling the job after every
   file is staged ends only the ZIP or the database rehearsal; the staged files stay.
3. Follow progress under **Backups → Restores**. Download a file by its absolute path
   in the snapshot, or download the ZIP you requested. Both ask for your WordPress
   password, because a restored `wp-config.php` and database dump together unlock the
   stored passwords; each such download is recorded under **Settings**. After several
   wrong passwords the next attempt waits, up to an hour. The restore report lists skipped
   entries such as symbolic links and needs no password.
4. To put the staged files back, expand **Restore files to the live site** and choose
   **Preview live file changes**. Read the actions and live paths. A site administrator
   who can update WordPress core can acknowledge the preview, type the site's address and
   enter their WordPress password to apply the files. The site's file modification policy
   must permit this operation. If the answer to the confirmation does not arrive, for example
   because a proxy timed out, the page looks for the job that it may have started and follows
   it, also while that job keeps the site in maintenance, where this browser holds the
   control of the job: the answer to a review sets it as a cookie, the same for every review
   of one login session, and the confirmation gives the job the same value, so the page shows
   the job's progress and its **Cancel** button. The browser holds no control of the job
   where no answer of this login session set the cookie, as after a review made before an
   update of the plugin, after a review that found the browser holding the control of another
   job at work, which it left in place, or on a site that prints something before the
   plugin's answers, so that they cannot set cookies; nor where the cookie was removed since,
   or replaced by the late answer to a review from an earlier login session in this browser.
   Then, while the job keeps the site in maintenance, the page gets WordPress's maintenance
   page instead of the list of jobs and asks again every few seconds, for up to eleven
   minutes. If the page then says that it could not read the list of jobs, the change may
   have run: once the site answers again (until then it shows WordPress's maintenance page),
   load the page again or look at the **Logs** tab, where every job is listed, and confirm
   again only if no job of that confirmation is listed. The
   same holds for the undo and for a database exchange. A large selection gets a background
   preview. Keep the tab
   open to advance it, or reopen the preview in the same tab to resume. Use **Next file
   changes** and **Previous file changes** to inspect the pages. A single review accepts
   up to one million entries. Stage larger selections as separate restore jobs. A finished
   background preview is available for one hour while its source remains available. Review a fresh
   preview if the files changed. For a folder with more than 2,048 names the preview reads all
   of them in one reading during which the folder does not change. If the folder changes before
   such a reading is complete five times in a row, the preview stops and says that a folder
   kept changing, and the job's log names the folder: pause what writes into it, for example
   uploads, a cache plugin or a synchronisation, and open the preview again. The apply reads
   such folders again before it changes a file and stops the same way, before maintenance and
   without a change; open a new preview and confirm it again. Use the recovery kit offline for WordPress core,
   configuration, must-use plugins and early-loaded drop-ins. The preview identifies
   these startup paths. It never applies the backup's private database dump. The database
   is restored separately: a database rehearsal imports the dump into temporary tables and
   checks it, and a separately confirmed exchange then makes it live on an eligible MySQL
   server; on MariaDB and with incompatible schemas, import the SQL files by hand
   (Scenario B). Where PHP can tell which user and groups it runs as, the preview refuses
   to replace a file that belongs to another user than PHP, or whose group a file written
   by PHP cannot have: have the owner changed to the PHP user, or the group to one PHP
   belongs to, or restore that file offline. PHP cannot tell when its POSIX extension is
   missing or the host has disabled one of its functions; the preview then does not check
   owner and group, and the apply stops before it replaces such a file. Without the PHP
   intl extension the preview also refuses a name that might match a protected path once
   Unicode is normalized.
   Some file systems take several spellings for one name: NTFS and APFS, and folders with
   case folding on Linux, compare names without their case; APFS and those folders also take
   an accent written as one character or as two for one, and those folders also ignore a
   character that does not print. The preview refuses an entry whose name the live folder
   holds in another spelling ("The file system takes this path for one that the live site
   holds in another spelling") and shows both paths with every character outside ASCII
   escaped, so that `stra\u00dfe.jpg` and `strasse.jpg` differ on screen. It shows the
   refused path alone where it does not find the entry that the folder lists: in a folder of
   more than 2,048 names it looks only among the names that differ from the refused one in
   case, in an accent written as one character or as two, or in a character that does not
   print, so not for a short name of NTFS, and a background preview reads such a folder for
   this only until the end of a run of the worker; nor where the folder changed since it was
   read. The advice is the same. Nothing changes: rename or remove the live entry if the
   snapshot's spelling is the one to keep, or download the snapshot's file instead, and open a
   new preview. Two new entries that differ
   only in such a way are refused ("Another new path of this restore differs only in a way
   that some file systems ignore"), on any file system, since no folder can be asked about a
   name before the first is created: a preview refuses both, each naming the other, and a
   background preview the later of the two, naming the earlier, which it lists as **Create
   file** or **Create directory**. Neither preview can be applied. Restore one of them in a
   restore of its own, apply it, and then the other: its preview asks the file system about
   the first. Where the live folder takes the two names for one, that preview refuses the
   second as a path that the live site holds in another spelling (`equated_destination`):
   the folder cannot hold both. Keep one of them there, and download the other.
   Without the intl extension this also refuses two new names that differ only in letters
   outside ASCII, such as `Müller.pdf` and `Möller.pdf`.
5. The **Restores** tab lists available undo jobs and their expiry times. Choose
   **Preview undo** and review the actions: the undo decides for every entry on its own.
   An entry that is still as the apply left it is reverted: a replaced file gets its
   original back, and a file or directory that the apply created is removed. An entry that
   changed after the apply is kept, and the preview gives the reason: for example a file
   that was edited or updated since, or deleted and uploaded again, also with the same
   content, a replaced file that was deleted, or a directory the apply created into which
   something was uploaded since (the other files the apply put there are still removed).
   Files and directories that the apply created and that were deleted since, such as a
   removed plugin, need nothing. The preview counts what it restores, removes and keeps;
   confirm to revert the listed entries. The undo checks every entry again just before it
   changes it and keeps one that changed after your review. Its result counts what it did
   and lists every kept entry with its reason, also when the undo was cancelled or failed.
   An undo that was cancelled or failed after it had gone through every entry is recorded
   as one that finished. One that stopped earlier leaves the apply listed, as partly undone
   once it reverted an entry: preview the undo again to revert the rest. What an undo did is
   recorded also when the site could not leave maintenance mode at its end, which the undo
   then reports: delete the file `.maintenance` in the WordPress directory if no update is
   running. An entry in a folder with more than 2,048 names that keeps changing while the
   preview reads it is kept with "The folder kept changing while the review read its names"
   (WP-CLI: reason `destination_changing`, "the folder that holds it kept changing while the
   review read its names"); preview the undo again once the folder is quiet, before the expiry
   time.
   An apply whose undo records the plugin cannot read, for example after the permissions of
   its private directory were changed, is listed with a notice and without **Preview undo**.
   Its saved original files and staged files are kept until the expiry time. Give the PHP user
   back the ownership of the private directory and the right to read and open every folder in
   it, and the undo is offered again.
   Kept entries stay undoable until the expiry time, and the apply stays listed as partly
   undone: if a kept entry is put back as the apply left it, for example by undoing a later
   apply over the same files, preview the undo again. When nothing is left to revert, the
   preview says so and the apply is no longer listed; an undo that could only keep changed
   entries is refused. Restore files that should not stay as they are offline as in
   step 4. Use **Delete staged files** to remove the private downloads when you are
   finished. While a stored job cannot be read, the plugin refuses that and keeps them past
   their expiry; Scenario J says what to do.

Through WP-CLI, list snapshots and stage the paths you need. Replace the example
snapshot ID and file path with the ones from your backup.

```bash
wp backups-for-restic snapshots
wp backups-for-restic restore 0123abcd /var/www/html/index.php --wait
```

If a restored plugin prevents WordPress from starting, run WP-CLI from the destination.
Use the affected plugin's slug and the ID of the file apply job. Keep Backups for restic
loaded. The command reviews the undo entry by entry and prints the review, its totals and the
review's digest.

1. On a terminal, run it, read the review, and answer `y` to the question that follows it.
   Any other answer ends the command without an error, and nothing is undone:

   ```sh
   wp --skip-plugins=affected-plugin --skip-themes backups-for-restic undo APPLY_JOB_ID
   ```

2. Where there is no terminal, for example in a hosting panel's command runner or a script,
   the same command prints the review and stops without undoing anything: a piped `y` and
   `--yes` do not confirm it. Read the review, then run the command again with the digest
   that it printed (`Digest of this review: …`):

   ```sh
   wp --skip-plugins=affected-plugin --skip-themes backups-for-restic undo APPLY_JOB_ID --digest=DIGEST
   ```

   The second run reviews again and undoes only while it decides every entry as the review
   that you read did, which then has the same digest; otherwise it prints the current review
   and stops, and you confirm that one the same way.

Afterwards the command lists the entries it kept, with their reasons.

If the database or a worker goes away during a confirmed operation, restore service and
resume the same job with `wp backups-for-restic tick --until-idle`. Its journal records
completed changes and checks their identities during recovery.

While a file job keeps the site in maintenance, the commands of Backups for restic load
only this plugin and no theme. Other WP-CLI commands, such as `wp plugin` or
`wp cron event run`, load the site's plugins as during a WordPress update. A restored
plugin that stops WordPress from starting stops them as well; skip it with
`--skip-plugins`.

## Scenario B — the server is gone

1. **Provision** a new server or hosting account with PHP, a web server and MariaDB/MySQL.
   On any computer with restic installed (your laptop is fine), **export the kit** in a shell:

   ```bash
   export RESTIC_REPOSITORY='rest:https://backup.example.net:8000/site/'
   export RESTIC_REST_USERNAME='site'
   export RESTIC_REST_PASSWORD='…'
   export RESTIC_PASSWORD='…'
   ```

   For a self-hosted rest-server with a self-signed certificate, add `--cacert /path/to/ca.pem`
   to every restic command below.

2. **Find the snapshot**:

   ```bash
   restic snapshots --host example.com --tag 'backups-for-restic,site:100680ad546c'
   ```

   Use the host and tag from the original site's kit. If you connected the repository from a
   new address and only have its kit, list the whole repository with `restic snapshots`.
   Verify the source hostname, site tag, backup time and paths, then use the full snapshot ID.

3. **Restore everything to a scratch directory**:

   ```bash
   restic restore <snapshot-id> --target /srv/restore --verify
   ```

   Inside `/srv/restore` you find the original absolute paths, for example
   `/srv/restore/var/www/html/…`, plus the virtual spool directory
   `…/wp-content/backups-for-restic/spool/` containing `manifest.json` and the
   `database/` directory with one SQL file per table.

4. **Put the files in place**: upload the WordPress root (and `wp-content` or uploads if they
   lived elsewhere; `manifest.json` names them as `abspath`, `content`, `uploads` and
   `roots`) to the new web root; fix ownership. Leave out the restored `spool` directory: it
   holds the database dump as plain SQL, which must not lie in a web root.
5. **Create the database** and import the dump files in name order (the header file first,
   views last):

   ```bash
   cat /srv/restore/…/spool/database/*.sql | mariadb --binary-mode -u <user> -p <database>
   ```

   `--binary-mode`, which the `mysql` client has as well, makes the client send each
   statement as the file has it. A name, of a table, a column, a key or a constraint, or of a
   view's column, can hold a line break, which SQL can only write as it is: the statement then
   goes on over the next lines, and the client reads it up to the backtick that closes the
   name. Without the option the client turns a carriage return before a line break into a
   plain line break, also inside a name.

   A dump written before 2026-12-07 has a space in place of each such line break in its
   `CREATE TABLE` and `CREATE VIEW` statements, while its `INSERT` statements name the
   columns as they are. The client then stops at that table's first `INSERT` with
   `ERROR 1054 … Unknown column`, and the name in the message spans two lines. Copy the
   table's file, write each such column's name in the copy's `CREATE TABLE` statement as the
   `INSERT` statements write it, with its line break, in an editor that keeps line breaks as
   they are, and import all files again into an empty database, with the copy in place of the
   original file. The name of a key, a constraint, a view or a view's column, and a column of
   a table without rows, comes back with the space, without an error; so does a partition's
   comment with a line break on MySQL. A view whose definer has a space in its user or host
   name, or is a role on MariaDB, stops the import of `900-views.sql` with `ERROR 1064`:
   delete what is left of the definer in that view's statement, up to `SQL SECURITY`, and
   import `900-views.sql` again.

   Such a dump also ends the comment on the first line of a table's file at a line break in
   the table's own name, and the client runs the rest of the name as SQL, with your rights
   on the new server. A name is whatever the one who created the table wrote, so the lines of
   the file cannot tell where the name ends: a name can hold a line that reads like the
   file's next one. `manifest.json` in the directory of the files writes every name as a JSON
   string, which shows each line break. Before you import a dump written before 2026-12-07,
   let it list the tables whose names hold one, in that directory:

   ```bash
   php -r '
   $manifest = json_decode( (string) file_get_contents( "manifest.json" ), true );
   if ( ! is_array( $manifest["tables"] ?? null ) ) {
       fwrite( STDERR, "manifest.json has no list of tables\n" );
       exit( 1 );
   }
   foreach ( $manifest["tables"] as $table ) {
       $lines = 1 + substr_count( $table["name"], "\n" );
       if ( $lines > 1 ) {
           echo $lines, " ", $table["file"], "\n";
       }
   }
   echo count( $manifest["tables"] ), " tables read\n";'
   ```

   Its last line counts the tables that it read, which is the number of the table files
   (`ls 010-*.sql | wc -l`): do not import the dump if the two differ or the command fails.
   Each line before it gives a number and a file. The comment and the rest of the table's
   name are that many lines at the top of that file, whatever they say. No table of WordPress
   has such a name: leave the file out if you do not know the table. Otherwise delete these
   lines, three of them in this example:

   ```bash
   sed '1,3d' '010-<table>.sql' > table.tmp && mv table.tmp '010-<table>.sql'
   ```

   Then write the table's name in the `CREATE TABLE` statement as the `DROP TABLE` statement
   before it writes it.

   On MariaDB, a column can take its default from a sequence, which the dump does not hold.
   Its table's `CREATE TABLE` line names the sequence with the database of the site, and the
   import needs that sequence before it reaches the line. List such lines with
   `grep -m 1 -H '^CREATE TABLE' 010-*.sql | grep -F 'nextval('`, and see
   "A default that the import does not read" under
   [When a rehearsal refuses the dump](#when-a-rehearsal-refuses-the-dump).

   Every table's file (`010-<table>.sql`) ends with a trailer line
   `-- end table rows=… bytes=…`; a file without it was truncated and that snapshot should
   not be used for the database.

   TIMESTAMP values are in UTC; every file sets the session time zone it needs. A row can
   make a statement larger than the client's default `max_allowed_packet` of 16 MiB:
   `manifest.json` lists each table's `largest_statement` in bytes. Then pass a larger value
   to the client, for example `--max-allowed-packet=1G`, and set the server's
   `max_allowed_packet` at least as high. The manifest of a database with thousands of
   tables can leave out `largest_statement`, `snapshot`, `key` and `restarts` to stay within
   what the plugin's restore reads; pass the larger value then if the client stops with
   `ERROR 2020` or `Got a packet bigger than 'max_allowed_packet'`.

   If the import stops with `ERROR 1062 … Duplicate entry` in a table that `manifest.json`
   marks with `"snapshot": false`, the backup read that table at more than one moment. One
   way to such a duplicate is a row that was deleted and inserted again with a new key in
   between: it is in the dump twice, with its old key and with its new one. The mark alone
   does not prove that this is what happened; the conflicting rows show it. The client
   stopped at that statement: the tables after it in name order are missing as well. Do
   not turn the file's `INSERT` statements into `REPLACE`: a row that `REPLACE` writes
   deletes every row it conflicts with in any unique key, which can take two rows away for
   one. Reconcile the table in a scratch copy:

   1. Copy `010-<table>.sql`. In the copy's `CREATE TABLE` line, turn `PRIMARY KEY (…)` into
      `KEY relaxed_primary (…)` and every `UNIQUE KEY` into a plain `KEY`, with the same
      column lists, whichever key the error names: a row can conflict in several keys, and
      a table that the backup read by position because it could not page by its primary key,
      for example one over a prefix of a BLOB, can also hold one row twice with the same
      primary key. A plain key keeps the index that an `AUTO_INCREMENT` column needs; the
      name `PRIMARY` is reserved for the primary key. Import the copy into an empty scratch
      database.
   2. For each key you changed, find the groups of rows that the original key does not
      allow. Group by exactly what the key indexes: a whole column, `LEFT(<column>, <n>)`
      for a part with a length such as `<column>(<n>)`, or the expression of a functional
      key part. Leave out rows in which one of these values is NULL: a unique key allows
      any number of those, and a primary key has none.

      ```sql
      SELECT <indexed parts>, COUNT(*) FROM <table>
      WHERE <first part> IS NOT NULL AND <second part> IS NOT NULL
      GROUP BY <indexed parts> HAVING COUNT(*) > 1;
      ```

      Look at the rows of each group and decide which one the site had last; with a row
      that was inserted again that is usually the one with the newer primary key, and rows
      that are equal in every column are one row read twice. Delete the others, one at a
      time, for example `DELETE FROM <table> WHERE <the row's values> LIMIT 1`.
   3. Make the keys what the original `CREATE TABLE` has, in one statement, for example
      `ALTER TABLE <table> DROP KEY relaxed_primary, ADD PRIMARY KEY (…), DROP KEY <name>,
      ADD UNIQUE KEY <name> (…)`. A key that the server refuses to add names a group that
      is still to be decided.
   4. Export the reconciled table with the dump tool of the client you import with:
      `mysqldump --set-gtid-purged=OFF <scratch> <table>` for `mysql`,
      `mariadb-dump <scratch> <table>` for `mariadb`. Where the scratch server uses GTIDs,
      `mysqldump` otherwise also writes `SET @@SESSION.SQL_LOG_BIN` and `GTID_PURGED`, which
      an account limited to the recovery database may not run; `mariadb-dump` writes such
      statements only when asked to, with `--gtid`, `--master-data` or `--dump-slave`. A
      recent `mariadb-dump` begins its file with a line that `mysql` refuses. Save the export
      as `reconciled/010-<table>.sql` beside the original files, which you keep unchanged; it
      ends with `-- Dump completed` instead of the trailer line.
   5. Import all files again, in name order, into an empty database, with the export in
      place of the original file, as the script of Scenario D does: it checks the trailer
      of every original table file and the last line of every export. Check that the client
      ends without an `ERROR` line and with exit status 0 before you use that database. If
      it stops with `ERROR 1062` in another table, repeat these steps for it.

   A table marked `"key": []` was read without a key to order its pages: none of its
   primary and unique keys consists only of stored NOT NULL columns of types that compare
   exactly; TEXT, BLOB, JSON and spatial columns and functional key parts do not. It can
   still have other unique keys. If it is also marked `"snapshot": false`, rows that changed
   while it was read can be missing or repeated; the backup's job named it in a warning.

6. **Adjust `wp-config.php`** for the new database credentials. If the domain changed, run
   `wp search-replace` afterwards.
7. **Check the plugin**: the restored files contain the plugin, and the imported database
   contains its settings and its encrypted passwords. With the security keys of the restored
   `wp-config.php` it needs no new setup: open **Backups**, start **Back up now**, and the
   series continues. Two things can be missing:

   - The CA certificate of a server with its own certificate authority. The plugin keeps it
     in its private directory. Under **Backups → Settings**, upload the PEM certificate from
     the recovery kit using **Upload certificate**. The upload takes certificate blocks and
     nothing else, each from its line `-----BEGIN CERTIFICATE-----` to its line
     `-----END CERTIFICATE-----`. A kit shown before 2026-12-07 can hold more, such as the
     server's private key, where the certificate was uploaded together with it: put only the
     certificate blocks into the file that you upload, and treat a key that a kit showed as
     known to everyone who saw that kit.
   - The security keys. If jobs fail with "The stored passwords can no longer be decrypted.",
     `wp-config.php` has other keys than before: see Scenario E.

   On a WordPress whose database does not come from the snapshot, activate the plugin and
   enter the kit's repository address, REST username and REST password in the setup wizard.
   The connection test finds the existing repository, and the wizard then asks for the
   repository password instead of creating a repository. The plugin unlocks the repository
   in the background (this can take a few minutes on shared hosting) and lists the old
   snapshots under **Backups → Snapshots**.

To recover content onto a newly installed WordPress, connect the existing repository in
the setup wizard. After saving the recovery kit, choose **Restore from an existing site
snapshot**. The same action is available under **Backups → Restores**.

1. Choose the source site's snapshot from the whole repository. Verify its site address,
   date and content path. This flow requires a backup that includes a site manifest and
   database dump.
2. Choose **Stage site files and rehearse the database restore**. The rehearsal imports
   base tables into temporary tables and verifies them. Inspect the database rehearsal to
   see verified rows, live estimates, engines, collations and compatibility findings. Select
   the optional ZIP before staging to obtain the source SQL files for manual recovery.
   MariaDB installations that refuse the protected live rename require a manual database
   import as described in Scenario D.
3. Preview the staged files. The **Snapshot path** and **Live path** columns show how the
   source content and uploads map to this installation. Review and confirm the file apply
   as in Scenario A. The background job hashes large files in chunks and presents
   up to 100 actions per page.
4. Expand **Restore tables to the live database** and choose **Preview live database
   changes**. Review each table marked for replacement or creation and any compatibility
   findings. The review lists what the exchange keeps from this site: its address, the
   WordPress database version, WP-Cron's lock, the settings and state of Backups for restic,
   and your account with all of its user metadata and active sessions. Everything else
   comes from the backup, the user roles, the active plugins and the scheduled events among
   it. The review shows the plugins that are active now and will not be afterwards and the
   other way round, each with whether its file is on this site, and the roles whose
   capabilities change for every account that has them. Read them before you confirm. On
   an eligible MySQL installation, acknowledge the plan, type the destination home URL,
   enter your WordPress password and choose **Apply database restore**. Open the site and
   verify its content after the job succeeds.
5. **Undo live database changes** lists the previous table generations and their expiry.
   Choose **Preview database undo**, review the tables and confirm with the site's URL and
   your WordPress password. Reverting returns the earlier generation to service. Changes
   visitors made to the replaced tables after the apply belong to the generation being
   taken out of service. Keep any new data you need before undoing.
6. If the preview reports a blocker, use the staged SQL dump and the manual import
   procedure in Scenario D. MariaDB's write-lock behavior requires manual import.
   An automatic exchange requires the configured backup capability and all four WordPress
   capabilities `manage_options`, `edit_users`, `promote_users` and `update_core`: now, and
   under the roles of the backup, because the exchange keeps your account with its own
   roles and capabilities but takes the roles themselves from the backup. If the backup's
   roles would not give them to you, for example because your role was created after the
   backup, the review refuses and names the capabilities. Confirm with an administrator
   account whose role has them in the backup, or restore by hand. The limits of what the
   review reads are listed under "Applying a rehearsed database on a running installation"
   below.

## Scenario C — a single file or folder

```bash
restic ls <snapshot-id> /var/www/html/wp-content/uploads/2026/11/
```

```bash
restic dump <snapshot-id> /var/www/html/wp-content/uploads/2026/11/photo.jpg > photo.jpg
```

```bash
restic dump -a zip <snapshot-id> /var/www/html/wp-content/uploads/2026/11 > nov.zip
```

## Scenario D — only the database

```bash
restic dump -a tar <snapshot-id> /var/www/html/wp-content/backups-for-restic/spool/database > database.tar
```

Extract the archive into a private directory outside the web root, or unpack the
database directory from the staging ZIP there. Create an empty recovery database and
give its account access only to that database. Each table dump starts with a
`DROP TABLE IF EXISTS` statement. Keep the current live database available for rollback.

A snapshot made before 2026-11-27 of a site with a table whose name is long in another
script, more than 40 Cyrillic or 27 Chinese letters after `wp_`, holds that table's file
under a name of more than 255 bytes, which no filesystem takes. The plugin cannot stage the
database directory of such a snapshot: a restore of the whole snapshot stops with "The
repository contains data the plugin cannot read", although the repository is intact. Restore
the site's files with a selection that leaves out the plugin's `spool` folder, and the
database as this scenario describes. `tar -xf` writes every other file of the archive and
stops at that one with "File name too long"; write it under a shorter name, which the import
below takes as it takes the others:

```bash
tar -xf database.tar || true
tar -tf database.tar | grep -E '/[^/]{256,}$' | while IFS= read -r member; do
    short="$(dirname -- "$member")/010-long-$(printf '%s' "$member" | sha256sum | cut -c1-16).sql"
    tar -xOf database.tar -- "$member" > "$short"
    echo "$member -> $short"
done
```

Later backups give such a table a file name of at most 255 bytes, which the plugin stages and
restores ([ADR 0021](adr/0021-database-streaming.md)).

In Bash, change into the directory containing `000-header.sql` and `manifest.json`.
Check the table file names against the manifest, then import in name order using one
database connection. Replace `recovery_user` and `recovery_database` with the account
and new database you created. A table that you reconciled after a duplicate key (step 5 of
Scenario B) is imported from its export in `reconciled/` instead of its original file; every
original file must still end with its trailer. Before you import a dump written before
2026-12-07, run the check of the table names in step 5 of Scenario B here first, and do what
that step says for each file that it lists: a table's name with a line break runs as SQL
otherwise.

```bash
set -euo pipefail
files=()
for table in 010-*.sql; do
    tail -n 1 -- "$table" | grep -Eq '^-- end table rows=[0-9]+ bytes=[0-9]+$' || {
        echo "Incomplete table dump: $table" >&2
        exit 1
    }
    if [ -e "reconciled/$table" ]; then
        tail -n 1 -- "reconciled/$table" | grep -q '^-- Dump completed' || {
            echo "Incomplete reconciled export: reconciled/$table" >&2
            exit 1
        }
        files+=("reconciled/$table")
    else
        files+=("$table")
    fi
done
cat -- 000-header.sql "${files[@]}" 900-views.sql |
    mariadb --binary-mode --user=recovery_user --password recovery_database
```

Use the `mysql` client for MySQL. The notes in step 5 of Scenario B on large statements, on
duplicate keys and on a dump written before 2026-12-07 apply here as well. Check the imported
table counts against the rehearsal or dump manifest, and start a private WordPress copy against
the recovered database with the snapshot's table prefix. Confirm its home URL, administrator
login and content before switching production. A manual SQL import restores the source accounts
and options. Use the destination's recovery kit to reconnect backups if its salts differ.

### When a rehearsal refuses the dump

A rehearsal checks the dump before it imports a row, and it refuses some dumps. Its check of
the statements' sizes needs the sizes that the dump's manifest records: a manifest without
them, from an earlier version or of a database with very many tables, is checked batch by
batch, and such a refusal can then come after earlier tables were imported, as can one for a
table's definition, which is checked just before it is sent. The restore job says why, and its
log has the details; the rehearsal's cleanup removes what it imported. Each case has a way on:

- **No database in the snapshot** (`database_not_in_snapshot`): the backup ran with the
  database switched off in its settings, or another program made the snapshot. The job stops
  before it stages a file. The details of a snapshot on the Snapshots tab say whether it
  includes the database. Restore its files without the rehearsal, or choose a snapshot that
  includes the database.
- **A database server older than MySQL 8.0 and MariaDB 10.6** (`database_server_unsupported`):
  the plugin rehearses and exchanges a database from MySQL 8.0 and MariaDB 10.6 on, and the
  table exchange needs MySQL 8.0.22 or later ([ADR 0044](adr/0044-oldest-supported-database-servers.md)).
  On an older server the rehearsal stops before it stages a file, and the review of a
  rehearsal made elsewhere stops before it asks the server anything else; nothing is written
  to the database, and the message names the version that the server reports. Backups go on
  there and keep the database as plain SQL files; each backup's result says so, as do
  **Backups > Environment**, Site Health and `wp backups-for-restic status`. The dump is tested
  from MySQL 5.7 and MariaDB 10.6 on; on older releases it runs untested. Import the database
  by hand as above: open the snapshot again, stage its database directory with the rehearsal
  switched off, and download the SQL files or request a ZIP. On such a server the import
  needs the server's own `max_allowed_packet` beside the client's: MySQL 5.7 starts with
  4 MiB, MariaDB with 16 MiB, MySQL 8.0 with 64 MiB, and the clients with 16 MiB. Compare the
  largest `largest_statement` in `manifest.json` with `SELECT @@GLOBAL.max_allowed_packet;`;
  where it is larger, ask the host to raise the server's setting, or import on another server,
  and pass the client a value at least as large (step 5 of Scenario B). Or move the site to
  MySQL 8.0 or MariaDB 10.6 or later, where the rehearsal runs.
- **A table name that does not print as itself** (`database_restore_name`): a table or view
  name with a right-to-left override, a zero-width space or another invisible character, a
  control character, a space other than the ordinary one, a character beyond the Basic
  Multilingual Plane, or a space at its end. Such a name can read as another one wherever it
  is shown, so since 2026-11-27 the plugin does not import such a dump; earlier versions did.
  A name with a dot, a slash or a backslash, which MySQL accepts as well, is refused the same
  way; earlier versions refused it as a dump that they could not read.
  The job's message and its log name the table in double quotes with escapes such as
  `\u202e`. Names in other scripts, with their accents and marks, are not affected. If the
  site needs that table, import the database by hand as above: open the snapshot again,
  stage its database directory with the rehearsal switched off, and download the SQL files
  or request a ZIP; the command-line client imports any name that MySQL accepts. Otherwise
  rename the table on the site, or leave it out of backups under **Settings → Tables to leave
  out, one per line**, so that later backups can be rehearsed and applied. To rename it, find
  its name by its beginning, before the first escaped character, and by its bytes, then
  rename it through a prepared statement, which needs no typing of the invisible character:

  ```sql
  SELECT TABLE_NAME, HEX(TABLE_NAME) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'wp\_po%';
  SET @old = (SELECT TABLE_NAME FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND HEX(TABLE_NAME) = '77705F706FE280AE737473');
  SET @rename = CONCAT('RENAME TABLE `', REPLACE(@old, '`', '``'), '` TO `wp_posts_archive`');
  PREPARE rename_table FROM @rename;
  EXECUTE rename_table;
  DEALLOCATE PREPARE rename_table;
  ```

  Replace the beginning, the hex value from the first query and the new name with your own.
  A plugin that created the table under that name expects it there: rename it only when you
  know what uses it.
- **A line break in a name** (`database_restore_line_break`): a table has a column, a key or a
  constraint whose name holds a line break, which SQL can only write as it is. The table's
  statements then span lines, and the plugin's import reads one statement per line, so it
  stops at that table; a backup since 2026-12-07 warned about it. The job's log names the
  table. Import the database by hand: open the snapshot again, stage its database directory
  with the rehearsal switched off, download the SQL files or request a ZIP, and import them as
  step 5 of Scenario B describes, which also says how to import a dump written before
  2026-12-07. Then rename the column, key or constraint on the site, so that later backups
  can be rehearsed and applied.
- **A default that the import does not read** (`database_restore_default`): a column's default
  reads the session that inserts a row, such as the account (`CURRENT_USER()`, `USER()`), the
  database, the connection or a variable, or takes the next value of a sequence on MariaDB. In
  the restore's session it would give another value than on the site, so the import stops at
  that table; a backup since 2026-12-07 named it in its warnings. The import reads a default
  that is a value, or an expression of the table's columns, of the clock (`NOW()`,
  `CURDATE()` and the like) or of chance (`RAND()`, `UUID()`). The job's log names the table
  and the column. Import the database by hand, as for a line break in a name (for a sequence,
  as the next paragraphs say), then change the column's default on the site, so that later
  backups can be rehearsed and applied.

  The backup does not hold a sequence: the dump holds the site's tables and views, and the
  table's `CREATE TABLE` line in its file names the sequence with the database of the site,
  as in ``DEFAULT nextval(`site_db`.`wp_items_seq`)``. Where the server of the import has no
  sequence of that name, the client stops at that line with
  `ERROR 1146 … Table 'site_db.wp_items_seq' doesn't exist`, and the tables after it in name
  order are missing as well. Where it has one, as on the site's server under another database
  name, the import goes through, and the copy takes the values of its new rows from the
  site's sequence. Before the import, do one of these, with your names in place of the
  examples:

  - Import under the site's database name, and create the sequence in the new database
    first: `CREATE DATABASE site_db; CREATE SEQUENCE site_db.wp_items_seq;`
  - Change the database's name in that one line to the database of the import, and create the
    sequence there (`CREATE SEQUENCE new_db.wp_items_seq;`):

    ```bash
    sed -i '/^CREATE TABLE/s/nextval(`site_db`\./nextval(`new_db`./' 010-wp_items.sql
    ```

  - Take the default out of that line, and after the import create the sequence and give the
    column its default again
    (`ALTER TABLE wp_items ALTER COLUMN id SET DEFAULT nextval(wp_items_seq);`):

    ```bash
    sed -i '/^CREATE TABLE/s/ DEFAULT nextval([^)]*)//' 010-wp_items.sql
    ```

  A new sequence starts at 1 and knows nothing of the values that the import brings back: a
  row that takes the default can get one that the column already holds, which a unique key
  refuses with `ERROR 1062 … Duplicate entry`. After the import, find the highest value,
  `SELECT MAX(id) FROM wp_items;`, and restart the sequence beyond it,
  `ALTER SEQUENCE wp_items_seq RESTART WITH 4;` for a highest value of 3, or, where you took
  the default out, create it with `START WITH 4`. If the site's sequence had other options,
  another increment among them, `SHOW CREATE SEQUENCE` on the site's server shows them.
- **A definition that the import does not read** (`database_restore_format`): among others, a
  partitioned table, MySQL's attributes of a secondary engine, and on MariaDB a table with
  system versioning, whose history the dump does not hold, or with an option of an engine
  that the server's plugins provide, such as page compression or encryption. A backup since
  2026-12-07 named such a table in its warnings, with the reason. Import the database by hand,
  as for a line break in a name.
- **A statement too large for the import** (`database_restore_too_large`): the backup holds
  a row whose statement is larger than the 16 MiB that the plugin's import reads. The log
  names the table and the size. No setting of the server changes that limit: import the
  database by hand with a client (step 5 of Scenario B), which takes a statement of any size
  that the server's `max_allowed_packet` allows.
- **A statement too large for the server** (`database_restore_packet_limit`): a row's
  statement, or a table's definition (its CREATE), is larger than the database server's
  `max_allowed_packet` allows. The log names the table, the size and the `max_allowed_packet`
  that the import needs. Ask the host to raise `max_allowed_packet` and rehearse again, or
  import by hand with a client and a server whose packet limit is at least as large (step 5
  of Scenario B).
- **A duplicate key** (`database_restore_duplicate`): two rows of a table have the same value
  in a unique key. The log names the table and says whether the backup read it at more than
  one moment; a row that was deleted and inserted again with a new key in between is then in
  the dump twice. Import by hand and reconcile that table first, as step 5 of Scenario B
  describes.
- **Notes that cannot be switched on** (`database_restore_notes`): a note is how the server
  reports a value that it changed, as a time that a date column drops, and the import refuses
  such a value. The plugin switches notes on for its own statements, `sql_notes` and on
  MariaDB `note_verbosity` as well, wherever the site's session has them off; it refuses only
  when the server does not say how, or when `sql_notes` does not read back as on. A
  rehearsal then stops before it records anything; one that stops later removes what it
  imported, and other jobs, scheduled backups included, run meanwhile. Ask the host to let
  the connection record notes (`sql_notes` on, in the server's configuration or its
  `init_connect`: `SELECT @@GLOBAL.init_connect;` shows it), then start the restore again;
  or import the database by hand as above.

The rehearsal's report also marks a table that the backup read without a key at more than one
moment (`read_by_position`): rows that were added or removed while it was read can be missing
from it or be in it twice; the backup job warned about it when it ran. This does not stop the
rehearsal or the exchange. Check that table after the restore.

The report and the job log can also say that the database server creates TIMESTAMP columns
with implicit defaults (`implicit_timestamp_defaults`): `explicit_defaults_for_timestamp` is off
on the server, and the server did not let the plugin switch it on for its session, as MariaDB
10.6.8 (read only) and MySQL 5.7.37 (for an account without SUPER) do with their default
settings. A TIMESTAMP column of the backup that is NOT NULL without a default then has
`DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`, the first one of a table, or a zero
default in the rehearsal's tables, as an import by hand with the command-line client on that
server gives it; the backup's definition is in the CREATE line of the table's file. This stops
nothing. Where the database change is available, its review says the same. To keep the
definitions exactly, ask the host to start the server with `explicit_defaults_for_timestamp`
on, or restore onto another server.

### Applying a rehearsed database on a running installation

Open the successful database rehearsal under **Backups > Restores** and review the
database table plan. It distinguishes replacement, creation and tables kept on the
destination. On a compatible host the initiating WordPress administrator confirms the
current site address and password. The job imports verified data into private tables
first. WordPress enters maintenance during the final write-locked exchange, and the
exchange itself runs only in a request that WordPress starts in that maintenance, which
loads Backups for restic as its only regular plugin; must-use plugins, drop-ins and
`wp-config.php` load there as in every request. The site goes into maintenance only when the
plugin brings
that request at once: where a request that the plugin sent to the site's own address arrived
during the restore, the next WP-Cron run, which the plugin requests itself as it enters
maintenance; the Restores tab kept open in the browser that confirmed the restore, whose next
tick follows at once; or the command at a terminal: `wp backups-for-restic tick --until-idle`
runs the restore up to its exchange and puts the site into maintenance, and then says to run
`wp backups-for-restic tick`, which WordPress starts in that maintenance and which runs the
exchange. No other regular plugin of either database runs after the exchange in that request,
whose must-use plugins, drop-ins and `wp-config.php` load as in every request. Where the
site cannot request itself, or such requests do not arrive, keep the tab open until the exchange
has run, or run the commands; the review says so before you confirm. A cron service alone, as on such a site with the tab closed, does not
take the site into maintenance: the restore waits with the site up, and once it has waited for
15 minutes its next run stops it before it changes the live tables (until then it keeps other
jobs out; cancel it to start one), and the next review says that the site does not request
itself. If the request that the plugin brings does not come, as when the browser is closed in
that moment on a site that cannot request itself, the marker stops holding the site after a
minute, and the site is up again; the restore's next run stops it before it changes the live
tables, with a message that says what to do (until then it keeps other jobs out; cancel it to
start one). If the
request that runs the exchange stops before MySQL committed the exchange, or is held up for longer
than that minute before its last check that the site is still in maintenance, which it makes right
before the exchange, the site leaves maintenance without the exchange and the restore tries again
by itself. A request that is held up after that check still exchanges: requests that arrive
meanwhile wait for its lock on the tables and then read the restored ones. One that stopped after
the commit and before the job recorded it is recognised by the next tick, which completes the
restore without a second exchange. The restore tries again too where the
request that put the site into maintenance dies after it sent the one that runs the exchange, and
a request that finds that an earlier one began the exchange in that maintenance and stopped ends
that maintenance rather than beginning another attempt in it.
Before it takes the locks, the job waits until requests that started before maintenance have
ended: the site's database account must have had no other connection to the site database for a
second, so a request that reconnected in between is waited for as well. The wait is over as soon
as that second has passed, and it gives up after what is left of the tick of the request that
runs the exchange (20 seconds by default), at least five seconds and at most a minute.
Persistent database connections, long-running WP-CLI processes or another application using
the same database account keep it waiting; it then leaves maintenance and tries again later,
at most five times, before the restore stops. Each driver kept the site in maintenance for
about three seconds in measurements on an idle test site (ADR 0043); a request that the host or
WordPress's cURL transport holds up, a filter's longer timeout (about six seconds with one of
ten, taken as five) and earlier database sessions that the exchange waits for make it longer. The
current home and site URLs, the
WordPress database version, WP-Cron's lock, the backup configuration and state of Backups
for restic and the confirming administrator with all of their user metadata and sessions
carry across. The roles, the active plugins and the scheduled events are those of the
backup; Backups for restic is added to the backup's active plugins if they lack it. A plugin
that is active now and not in the backup stops without its deactivation routine, and
WordPress skips a plugin of the backup whose file is missing on this site; the review lists
both. Install the plugins that you need before the restore. Another copy of Backups for restic
that the backup lists as active, for example one in the folder of an earlier installation,
stays inactive, also where its main file is not on this site, as long as that file is named
`backups-for-restic.php`: the review names it. A copy whose main file had another name and is not
on this site, with or without its folder, cannot be told from another plugin: its entry stays in
the restored list, WordPress skips it while the file is missing, and it starts beside this one once
the file is put back. The same holds after an undo of the exchange, which brings the earlier list
back. Before you put such a file back, open **Plugins** once: WordPress removes an active plugin
whose file is missing from the list, and says so.

**What the review reads, and its limits.** The review reads the backup's user roles (at most
1 MiB), its list of active plugins (at most 256 KiB, also with Backups for restic added to it)
and your account's own record of roles and capabilities on this site (at most 64 KiB), as
WordPress reads them on this site, also where the database and its connection use latin1. A larger
value, or one that is not stored the way WordPress stores it, refuses the exchange with a
message that names it: use the manual
SQL import of Scenario D for such a backup, or repair your account's record, which WordPress
reads from the first of several entries, and review again. The roles and the list of active
plugins of the running site are only compared, because the exchange replaces them. If they
cannot be read, the review says so and lists all of the backup's roles or plugins instead; the
restore can go ahead, but its undo would bring those values back and could not check them,
so it would be refused: only a database administrator could then bring back the earlier
tables before the undo window ends. The review lists, for every role that differs, the
capabilities it grants and the denials it stores only afterwards or only now, each list under
its own label. A denial takes the capability from an account that holds this role together
with another role that grants it, unless that other role comes after it in the account's roles
or the capability is granted to the account itself. If the capability that Backups for restic
requires is configured differently between your confirmation and the exchange, the exchange
stops before it changes anything; review and confirm again.

**What the review cannot show.** A plugin that the backup starts can change what an account
may do once it runs: it can filter capabilities, change the capability that the pages of
Backups for restic require (the filter `backups_for_restic_capability`) or forbid file
changes, which takes `update_core` away. The review checks your account twice, and both must
pass: WordPress must give it the capabilities of a database restore on this site now, filters
of the active plugins included, so that a filter that takes one away refuses your account;
and the roles of the backup as they are stored must give them too, without any filter, so
that a capability that only a filter grants counts as missing. A plugin that the backup
starts is not active at the review, so neither check sees its filters. If your account lacks
access after the restore, deactivate that plugin on the Plugins screen; if your account can
no longer open that screen, rename the plugin's folder on the server, which deactivates it.
While the site is in maintenance for the exchange, only filters in `wp-config.php` and
must-use plugins apply: a capability that only a regular plugin or the theme grants your
account stops the restore before it changes the tables, and so does a capability for
Backups for restic that only such code configures.

The automatic exchange supports writable MySQL 8.0.22 or later with the Performance
Schema enabled and enough of its thread instances to list every connection, InnoDB tables with InnoDB table locks, binary logging in the row or mixed
format where it is on, no Galera cluster, a matching prefix and WordPress schema version,
and a standard single-site connection with a local object cache. MariaDB supports the rehearsal and the manual recovery
procedure above. Missing source trigger information, views, foreign keys, triggers,
CHECK constraints, incompatible accounts or unsupported database permissions can also
require that procedure. The MySQL account needs direct access to the affected schema
with SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, LOCK TABLES and TRIGGER, and
global PROCESS for the physical table dictionary. A schema containing views also needs
SHOW VIEW so MySQL can reveal their dependencies. If external applications or cross-schema
views depend on the WordPress tables, use a database administrator for recovery. On shared hosting, ask the database
administrator to perform a manual import where these grants are unavailable.
[Full compatibility conditions](adr/0043-atomic-mysql-database-exchange.md).

**Undo and edits made after apply.** An apply job records a 24-hour undo deadline.
Within it, review and confirm the undo on the Restores screen. Undo brings the original
generation live, with its own roles, active plugins and scheduled events, and copies across
the same state from the running site as the apply. Like the apply, it runs its exchange in a
request that WordPress starts in maintenance, and another copy of Backups for restic that the
earlier database lists as active, for example in a folder from which the plugin was moved,
stays inactive. Its review compares the two generations
in the same way. If the undo is refused because your account would lack a capability under
the earlier roles, give your account on this site a role that the earlier database also has,
for example Administrator, and review again; the staged SQL files hold the backup, which is
live already, not the earlier database.
New posts, users and ordinary settings created in the intervening live generation then
remain in private database tables for a further 24 hours. Export any required newer
data before the undo job's reported retention deadline. The plugin's heartbeat expires
those private copies. Uninstall also removes them.

**Table maintenance during the window.** `OPTIMIZE TABLE`, `ALTER TABLE … FORCE` and
`TRUNCATE TABLE` give a table a new internal identity. An undo still works after live
tables were rebuilt; the review binds to the tables it finds. If a retained copy of the
original generation was rebuilt, the undo review refuses with a note about a rebuilt
table, and expiry keeps that table and names it on the apply job. It is listed as a table
that the cleanup leaves, below.

**When the record of a database restore cannot be read.** The job document of a database
restore in the private working directory names its private tables. Where it was changed or
damaged outside the plugin, so that the plugin can no longer read the binding of those tables
or how far their cleanup got, the plugin can neither remove the tables nor discard the binding:
its tables may be on this server. The heartbeat then adds a warning to that job, once. From then
on backups and other jobs go on, but no other database restore can start (its review names the
record), and deleting the plugin is refused.

If you have an unchanged copy of the job document, `job.json` in the job's folder, put it back:
the heartbeat then goes on removing the tables itself, and it drops nothing that it cannot
prove. This is the way that drops nothing by hand.

The same holds where the record no longer matches its tables: where the witness of an exchange,
the table whose name ends in `_p`, `_a` or `_u` and that says which of the tables are live, is no
longer the restore's own, because the fingerprint in the job document was changed or the witness
was converted to another engine. A witness that was converted goes back with
`ALTER TABLE … ENGINE=InnoDB`, which keeps its comment: the heartbeat then goes on removing the
tables itself.

Otherwise the warning names the tables where the binding can be read, and otherwise the
restore's token, 32 characters: the names of its private tables begin with `_bfr_r_` or `bfr_r_`
and that token. Find them by their names, on the server and in the database that held them,
with the token of the warning in place of `<token>`:

```sql
SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE()
   AND (TABLE_NAME LIKE '\_bfr\_r\_<token>\_%' OR TABLE_NAME LIKE 'bfr\_r\_<token>\_%');
```

What the end of a name says:

- `_p`, `_a` or `_u`: the ledger or the witness of the import or of its exchange;
- `_t` and a number: the import's copy of a table of the backup, or, after an undo, a table
  that was live between the exchange and the undo, with what was changed in it meanwhile;
- `_b` and a number: after an applied exchange, a table of the site's earlier database, kept
  for the undo. These keep the site's own comments.

The others carry the ownership comment `backups-for-restic-restore/1:<token>:<fingerprint>`
unless it was changed since. The comment tells an import's tables apart, but it does not find
them: the tables that an exchange kept have none, and the comment of another restore's tables
begins the same. Do not search by the comment alone; it lists other restores' private tables,
which their own cleanup and undo need, and misses the earlier database. Where the warning names
no token, the record lost it: leave alone the tables of every token that another stored job
names (`"token"` in the documents under `jobs/`), a rehearsal's or another database restore's.

A database administrator drops by hand only the tables that they have verified to be this
restore's. Then move the job's folder, which has its ID as its name, out of `jobs/` in the
private working directory and keep that copy: another database restore can start again, and the
plugin can be deleted.

**Tables that the cleanup leaves.** The heartbeat drops only the private tables that it can
prove to be a restore's. Where tables carry the restore's token in their names or their comment,
or are tables of its saved exchange plan, but the record no longer gives that proof, for
example after the job document or a table's comment was changed, and where a retained table was
rebuilt, the heartbeat keeps them and names them in a warning on the job. The Restores tab lists
them under **Private tables left by a cleanup**, with the database and the server UUID that held
them, and `wp backups-for-restic database-left` prints them; the job history keeps the job, with
its warnings and its log, as long as they are listed. Drop by hand only those that you have
verified to be the restore's copies: a table with one of these names may be another one. The
listing ends by itself once the heartbeat sees none of them in that database on that server any
more. Mark them as taken care of for tables that you keep, and for those that you dropped on a
server that the site no longer uses: the plugin cannot see them gone there, and their absence
from the server that the site uses now proves nothing. Afterwards the plugin can be deleted
while they are in the database, and the job history deletes the job with its log, the only
record of their names. On the Restores tab, confirm that you have taken care of them, then
choose **Mark these tables as taken care of**. On the command line,
`wp backups-for-restic database-left <apply-job-id>` prints the digest of the listing, and
`wp backups-for-restic database-left <apply-job-id> --done --digest=<digest>` marks them. The
mark covers the tables that were shown: where a cleanup that was still running named more
since, it is refused, nothing is marked, and the tab reads the list again; list them again on
the command line for the new digest. Deleting the
plugin is refused while one of them is in the database that the site uses, also after the
heartbeat has forgotten their binding, since afterwards no record would name them: drop them, or
mark those that you keep, then retry. A table counts as gone only where the database server says
that it does not exist: an account whose grants are on single tables sees none of the others,
so where the site's account has such grants, the listing stays and deleting the plugin is
refused until you mark the tables, which is needed also after you dropped them, or give the
account the privileges on its database again. That holds for tables that were left in the
database that the site uses, for those whose job does not say where, and where the server does
not tell its identity, so that it cannot be told apart from the one that held them. Where the
site uses another database, or another database server, than the one that holds them, uninstall
does not ask about them and goes on, also with such an account, and their names are deleted with
the plugin's files: drop them on that server first. A table with one of the listed names that is
visible in the database that the site uses still refuses the deletion there, as after a
migration that copied the private tables along: drop it, or mark the tables, then retry.

**After the database moved to another server.** A migration, a failover to a replica or a
restore of the database server's data directory gives the server a new identity, and a site
that was pointed at another database has moved as well. A database restore that still keeps
private tables then reports on its job that they are on another server or in another database.
Backups go on. Another database restore waits until you decide, and the undo of that restore
cannot be reviewed while the site uses the other database. If you connect the site to the
original database again instead, nothing waits for a decision: the review of a new database
restore asks the server each time, and the heartbeat cleans up as usual. On the Restores tab, under
**Private tables on another database server**, review the discard of its binding. The review
names the database and the server UUID of the private tables, the database and server that the
site uses now, the table names, whether the discard ends an undo that would still be possible
once the site uses the old database again, and what stays. Confirm it as an undo, with the
site address and your WordPress password. On the command line,
`wp backups-for-restic database-discard <apply-job-id>` prints the same review with its
digest and asks you to type the site address on a terminal, with its output not redirected
into a file: otherwise it refuses, as it does without a terminal. A script runs it once to read the
digest, which that run prints before it stops for want of a terminal, and again with both
`--site-url` and that `--digest`; it refuses one without the other. The discard drops nothing.

**Where the names of those tables are afterwards.** For 90 days after the discard, the
Restores tab lists the binding under **Discarded bindings** with the database, the server UUID
and the table names, and `wp backups-for-restic database-discarded` prints them. Until then the
job history keeps the job of that restore, with its record of the discard and its log, however
many newer jobs there are; **Show the log of this job** on its card opens the log, and so does
`wp backups-for-restic logs <apply-job-id>`. When the tables are taken care of, choose **Mark
these tables as taken care of**, or run
`wp backups-for-restic database-discarded <apply-job-id> --done`: the binding is no longer
listed, and the job history prunes its job as any other. While another request is working on
the plugin's jobs, both say so and change nothing; try again in a moment. After 90 days the
listing ends by itself. If you have not removed the tables by then, note their names before
that date.
Deleting the plugin forgets the listing with everything else.

Drop the tables by hand only on the server and in the database where you can verify them:
tables with these names in the database that the site uses now, for example after its data
directory was copied to a new server, cannot be proven to be the restore's copies. If the
review or the discard says that the database server could not be asked, nothing was discarded:
the binding stays, and with it the private tables wherever they are, and no other database
restore can start while it is there. The log of that restore job names the database error,
unless the log has reached its size limit of 1 MiB, after which it records nothing more;
`wp backups-for-restic database-discard <apply-job-id>` prints the error itself in any case.
Open the review of the discard again once the site reaches its database server. Deleting the
plugin forgets such a binding as well,
without dropping anything; the leftover tables have names that begin with `_bfr_r_` or
`bfr_r_`.

**Selective recovery by a database administrator.** Use the original database apply job
ID to open its private `jobs/<apply-job-id>/job.json`. The following command prints the
logical name, retained physical name and expected InnoDB table ID. It reads the stored
generation because undo changes which set of tables is retained.

```bash
jq -r '
  .data as $d
  | select($d.database_generation == "applied" or $d.database_generation == "undone")
  | ($d.database_owner.prefix | startswith("_")) as $underscore
  | ((if $underscore then "bfr_r_" else "_bfr_r_" end) + $d.database_owner.token) as $base
  | $d.exchange_plan.pairs | to_entries[]
  | (if $d.database_generation == "applied"
     then [.value.before, "_b"]
     else [.value.after, "_t"] end) as $kept
  | select($kept[0] != null)
  | [.value.name, ($base + $kept[1] + (.key | tostring)), $kept[0]]
  | @tsv
' /private/path/jobs/APPLY_JOB_ID/job.json
```

Check the original schema name and server UUID in `data.exchange_plan` against
`SELECT DATABASE(), @@server_uuid`. For each retained name, verify its physical
`TABLE_ID` in `information_schema.INNODB_TABLES` under `database/retained_name`.
Export the verified tables to private storage before the retention deadline. For
example, substitute the verified schema and physical name below. The command prompts
for a password.

```bash
mysqldump --user=recovery_user --password --single-transaction --no-tablespaces --set-gtid-purged=OFF \
    --skip-triggers recovery_source_database retained_table_name > retained-table.sql
```

Import the exported files into an isolated recovery database and select the rows that
must be reconciled. Keep the job's logical-to-physical mapping with the export.
Deleting or renaming live tables manually would bypass the plugin's generation checks.

## Scenario E — "secrets cannot be decrypted"

The security keys (salts) in `wp-config.php` changed, or the database moved to a site with
other keys. The stored passwords and the cached repository key no longer decrypt, and jobs
fail with "The stored passwords can no longer be decrypted." Nothing is lost: the repository
and the recovery kit are not affected. A site that defines both passwords in `wp-config.php`
is not affected either: its jobs derive the repository key again and go on. There are two
ways back:

- **Through the admin area**: open **Backups → Settings** and go to **Repository**. Enter
  the kit's REST password under "REST password" and choose "Test and save". Then enter the
  kit's repository password and your WordPress password under "Repository password" and
  choose "Unlock with this password"; the plugin derives the key in the background, which
  can take a few minutes on shared hosting. A password that does not open the repository
  changes nothing: the plugin goes on with what it had. Schedule, retention and exclusions
  stay as they are. A password that `wp-config.php` defines has no field to fill in: the
  form says so, that password was never lost, and only the other one is entered.
- **In `wp-config.php`**: define both passwords from the kit there,

  ```php
  define( 'BACKUPS_FOR_RESTIC_REST_PASSWORD', '…' );
  define( 'BACKUPS_FOR_RESTIC_REPOSITORY_PASSWORD', '…' );
  ```

  The next job derives the key from the repository password again and caches it; that can
  take a few minutes on shared hosting. The values in the database that no longer decrypt
  are not used any more. To remove them:

  ```bash
  wp option delete backups_for_restic_secrets
  ```

## Scenario F — the repository is locked

A job was killed hard. The plugin removes its own stale locks (older than 30 minutes) before
the next job. If a lock from another machine blocks the plugin and you are sure no restic
process is running there, remove it from any computer:

```bash
restic unlock
```

Lock removal works even on append-only repositories.

A backup of the plugin that is paused between two steps holds a lock as well, and after 30
minutes without a step restic calls that lock stale. If you remove it and then run `restic
prune`, the prune deletes what the unfinished backup has uploaded so far, because no
snapshot uses it yet. The plugin notices this when the backup goes on: it starts the backup
over, says so in the job's log, and uploads again what is missing. Nothing is lost, the
backup only takes longer. If this happens more than three times in one backup, the job
fails with the error `repository_changed`; the next scheduled backup runs normally. To
avoid it, do not prune from another computer while the dashboard shows a backup in
progress ([ADR 0030](adr/0030-lock-continuity.md)).

The plugin can release its own run's lock even when an upgrade makes that run's checkpoint
version unreadable or its saved directory entries are damaged. Cleanup reads the stable
run number, without loading the repository index or resuming the backup. It does not
remove another run's or another host's locks. If the ownership record itself is unreadable
or the server is unreachable, the stale-lock procedure above still applies.

### Local restore staging failures

A restore that stops with "There is too little free disk space for the files of this
restore" (`staging_space`) knew the free space and found it short of the selected files and
a reserve of 16 MiB and 8 KiB per entry. One that stops with "The restore could not write its
files to the working directory" (`staging_write`) met a write, a directory or a permission
that the file system refused: often a full disk or an account over its quota whose free
space the host does not report. Check free disk space, the quota and the directory's
permissions, or restore fewer files; the repository is not damaged and needs no check.
Where the host does not report the free space at all, the restore goes on with a warning
and stops only if a write fails. A failed restore removes what it staged.

A restore that stops with "The restore stopped because the file system of the working
directory takes two paths of the snapshot for one" (`staging_names_equated`) met two entries
of one snapshot folder that differ only in case, in an accent written as one character or
as two, or in a character that does not print, on a file system that holds such names to
be the same, such as a folder with case folding on Linux. The job's log names both paths,
with every character outside ASCII escaped. Nothing was written over the first of them, and
the repository is not damaged and needs no check. Restore each of the two paths in a restore
of its own: each can then be downloaded and, where the live folder keeps the two names apart,
applied (step 4 of Scenario A says what the preview of the second shows where it does not).
Until 2026-12 such a restore stopped as damage in the repository (`repository_damaged`).

A working directory on a file system that keeps such names apart, set with
`BACKUPS_FOR_RESTIC_PRIVATE_DIR`, would stage both paths in one restore. Its conditions weigh
more than the restore it saves:

- An apply needs the working directory on the file system of the live site. From another
  one the preview refuses every change ("The live directory is on another file system than
  the plugin's private directory", `different_filesystem`), and the staged files serve only
  for a download. On Linux, case folding is a property of a folder, and a folder without it
  on the site's file system keeps such names apart; NTFS, APFS and HFS+ compare names alike
  in the whole volume.
- The plugin reads its jobs, staged restores, undo records and logs only in the directory
  that the constant names now, and claims an empty one at its first request without looking
  at the old one. Change it only while no job runs or waits, no apply's undo is still wanted,
  and no database restore lies between its rehearsal and the end of its undo window. Else a
  running job stops where it is (an apply under maintenance leaves its changes half made and
  the site in maintenance for up to ten minutes), the undo of an apply is no longer offered,
  a database exchange and its undo can no longer run, and the tables that a rehearsal
  imported or that an exchange kept for its undo stay in the database with no job that names
  them, also after the plugin is deleted: its uninstall cleans only the directory that the
  constant names then.
- What the change costs: the Restores tab, the job history and `wp backups-for-restic status`
  show none of the old jobs and staged restores (the last backup, which the site's options
  record, still shows); an uploaded CA certificate (`ca.pem`) stays in the old directory and
  has to be uploaded again; the caches are built again by the next backup and the next look
  into a snapshot.
- Afterwards remove the old directory: it holds the staged files of every restore in plain
  text and the original copies of the files that applies replaced, and neither the plugin nor
  its uninstall touches it again. To go back, set the constant to it again before then.

The directory can also be moved with its content, which keeps all of this: job documents name
their files relative to it, and the marker of its ownership moves along. Rename it within its
file system while no request of the site runs, and set the constant to the new path at once;
a rename keeps the identities of the files, which reviewed previews and undo records hold. A
copy, or a move to another file system, gives every file a new identity: a reviewed preview
then stops at the apply (`file_changed_after_review`), and the undo of an apply keeps every
file that it replaced ("The saved original copy is damaged", `original_unavailable`).

A restore that stops with "The restore stopped at an entry in its working directory that it
had not written, in a folder that it could not read to its end in time"
(`staging_folder_unread`) found an entry at a path of the snapshot before it wrote that path,
in a folder with too many entries to read to its end within one run of the worker on this
host. The job's log names the path. The usual cause is the one above, whose second path the
restore could not name: look in the snapshot for another path in that folder that differs
only in case, in an accent written as one character or as two, or in a character that does
not print, and restore each of the two in a restore of its own. Nothing was written over the
entry, and the repository is not damaged and needs no check.

### Local backup working-file failures

An environment error naming a backup working file means that PHP could not create, read,
write, truncate or remove a file in the plugin's private directory. Check free disk space,
the hosting account's quota and the directory's ownership and permissions; the PHP process
must be able to write there. Keep the directory private and do not make it world-writable.
After correcting the cause, start a new backup and confirm that it succeeds. A partial
checkpoint or an unreadable saved directory is refused, so missing bytes cannot silently
become an empty directory in a successful snapshot. This local failure alone is not a
reason to repair or prune the repository ([ADR 0032](adr/0032-run-checkpoint-files-and-cleanup.md)).
Cleanup of a job or an old cache reports the same local storage error if its files cannot
be removed. The job records the error and continues its remaining cleanup steps.

## Scenario G — reclaiming space (full prune)

The plugin deletes snapshots according to the retention policy and removes packs that no
snapshot references, and packs that an interrupted backup left behind. Packs that still
contain some live data are not repacked by the plugin.

A plugin prune paused for more than 25 minutes takes its lock again and checks whether the
snapshots or indexes changed. If they did, it starts its scan over; otherwise it continues
from its saved position. After three restarts, another change ends the job with
`repository_changed`. Let other computers finish using the repository before retrying.

Run a full prune from any computer when the dashboard shows a large reclaimable amount:

```bash
restic forget --host example.com --tag backups-for-restic --group-by host --keep-last 2 --keep-daily 7 --keep-weekly 4 --keep-monthly 6 --keep-within 2d --dry-run
```

Check the list, then run the command again with `--prune` in place of `--dry-run`. Without
`--group-by host`, restic also groups by paths, and with `--group-by host,tags` every snapshot
is a group of its own, because each carries the tag of the job that wrote it, and nothing is
removed. If several sites with the same host name share the repository, select one site with
`--tag backups-for-restic,site:<hash>`; `restic snapshots` shows each site's tag.

For a site of very many small files, add `--repack-cacheable-only` to the prune on a host
with less than 128 MiB for PHP. Without it, restic writes the blobs of the plugin's small
packs again into packs of its own size (16 MiB, or `--pack-size`) once ten of them are smaller
than 80 % of 4 MiB, so that a pack holds tens of thousands of small blobs, more than the plugin
reads under 96 MiB (25 packs of 2,000 files of 100 bytes became one of 50,000; see Index
memory limit). With it, restic still deletes the packs that no snapshot uses, but keeps every
data pack that is still in use as the plugin wrote it, and so reclaims less space. Tree packs
are still repacked with this option, so on a site with many directories a tree pack can exceed
2,000 blobs; after the prune, list any such packs with the command under Index memory limit.

With append-only enabled, temporarily disable it first (rest-server: restart without
`--append-only`; BorgBase: repository settings) and re-enable it afterwards. The plugin notices
both changes, but it never starts deleting on its own after append-only was turned off. **Do not** run
`restic migrate upgrade_repo_v2` or `prune --repack-uncompressed` while the plugin uses the
repository: after the upgrade, restic compresses every index and snapshot file it writes,
even with `--compression off`, and the plugin cannot read compressed data unless the server
has the `zstd` PHP extension ([ADR 0019](adr/0019-repository-format-and-chunker.md)).

## Scenario H — the first backup seems to take forever

On shared hosting the first backup of a large site runs in many short slices and can take
hours. Where the site can call itself, each slice starts the next one. Where it cannot,
progress continues while the dashboard tab is open, with every visit to the site, and with a
control-panel cron that fetches `wp-cron.php`
([Running backups with a real cron job](guides/cron.md)). The dashboard shows how many files
and how much data the backup has processed and how much new data it has uploaded. The first
backup shows no estimate of the remaining time, because the plugin does not know the size
of the site before it has gone through it. Later backups are measured against the last one,
with a bar and the minutes left at the speed so far; they touch only changed files and
finish in minutes.

## Scenario I — the check found damage

The dashboard, Site Health and an e-mail report that the repository check found errors. Some
snapshots may then not restore completely. **Do not delete anything and do not prune** until
the cause is clear.

An error with code `tree_unreadable` can mean that a directory's entry names are duplicated
or out of order, even when the encrypted data authenticates correctly. The plugin refuses
that directory because its listing is ambiguous. The full restic check below helps find
other damage. Both restic 0.19.1 and 0.20.0 can report a clean check on a directory with
duplicate names. Rebuilding the index leaves those directory entries in place. Follow the
[tree-name recovery procedure](#duplicate-or-unordered-tree-names) to identify the affected
snapshots and paths. Starting with restic 0.20.0, the CLI's
restore operation also reports an error for duplicate or unordered names. [restic 0.20.0 release notes](https://github.com/restic/restic/releases/tag/v0.20.0)

1. Stop every automatic deletion: set **Backups → Settings → Old snapshots → Who removes old
   snapshots** to *Another computer*, so that this site starts no forget or prune, and pause
   maintenance jobs on any other computer that uses the repository. Note what the setting
   was. The setting does not stop a job that is already running: if the dashboard shows a
   job that removes old snapshots or unused data, cancel it there and wait until it has
   stopped.

   If a finding says that a pack is missing or damaged (for example "A pack that the index
   lists is missing on the server."), pause the scheduled backups as well, until the index
   is repaired in step 3: set **Settings → Schedule → Back up** to *Only manually*. While
   the index lists data that is gone, a backup takes that data as stored and does not upload
   it again, so its snapshot would be damaged too. With other findings backups may go on.
2. On any computer with restic and the recovery kit, check everything:

   ```bash
   restic check --read-data
   ```

   If this check is clean but the plugin still reports `tree_unreadable`, use the
   [tree-name recovery path below](#duplicate-or-unordered-tree-names) instead of steps 3
   to 5. Do not repair the index or disable append-only protection to try to clear that
   finding. If restic reports separate pack or index damage, the following steps address
   that damage only.

3. Follow restic's [troubleshooting guide](https://restic.readthedocs.io/en/stable/077_troubleshooting.html)
   and repair the index first. In short: `restic repair packs <pack-id>` saves what is
   intact in a damaged pack that the check names and removes the pack; `restic repair index`
   builds a new index from the packs that exist, so that it no longer lists lost data.
   Repairs delete files, so on an append-only server they need deletions allowed, as in
   Scenario G.
4. Start **Back up now**, wait until the dashboard shows that the backup succeeded, and
   set the backup schedule back. With a correct index the backup uploads again whatever
   went missing and still exists on the site, which also heals older snapshots that use the
   same data. While the backup runs it holds a lock, and the check of the next step would
   refuse to start.
5. Run `restic check --read-data` again. If it still names snapshots that refer to lost
   data, that data no longer exists on the site. Only then run
   `restic repair snapshots --forget`: it replaces those snapshots with copies without the
   damaged files and directories, which is a loss that cannot be undone. Check once more.
6. Require both a clean `restic check --read-data` and a clean plugin check before resuming
   automatic deletion. The full restic check verifies all data; the plugin reads a sample
   (2 % by default) and also checks tree names for duplicates and incorrect order. Start **Check now** on the dashboard and confirm that it clears the
   error notice. Then set retention back to what it was in step 1. Leave it at *Another
   computer* if that was your choice or if the server is append-only.

### Duplicate or unordered tree names

Keep automatic deletion paused as in step 1 above. A tree with duplicate names cannot tell
the plugin unambiguously which file belongs at a path. Index repair does not change tree
contents, and this guide provides no automatic lossless repair for that ambiguity.

1. Obtain the **full 64-character tree ID** from the saved check report. The dashboard shows
   only its first eight characters, which are not sufficient for the commands below. On
   the WordPress installation, in its directory, run:

   ```bash
   wp option get backups_for_restic_state --format=json
   ```

   In `check_alert.findings`, find each entry whose `code` is `tree_unreadable` and copy its
   complete `object` value. Check `check_alert.job` and `check_alert.at` to make sure this is
   the check you are investigating; `last_check.findings` also retains the full IDs from the
   latest check. The option stores the check's original IDs; only the dashboard response
   truncates them. If the report is absent or no longer matches, run a new plugin check
   before continuing. Do not guess missing ID characters or derive them from a short match.

   Use each complete ID to locate candidate snapshots:

   ```bash
   restic find --tree <tree-id>
   ```

   Repeat for each reported tree to identify candidate snapshots. In restic 0.19.1 and
   0.20.0, this command reports the first matching path in each snapshot. The same tree
   can occur at additional paths. To inspect the stored entries directly, use
   `restic cat blob <tree-id>`. Alternatively, `restic cat tree '<snapshot-id>:<path>'`
   reads the tree at a snapshot path; it does not accept a tree ID.

   Before deciding that data is recovered, inventory every reference to each reported tree.
   This read-only walk also covers trees reused at several paths:

   ```bash
   restic snapshots --json
   restic cat snapshot <snapshot-id>
   restic cat blob <root-tree-id>
   ```

   For **every** snapshot in the first output, take its `tree` field from `cat snapshot`
   as the root tree at `/`. Record a match if this ID is the reported tree ID. Read its
   `nodes` array with `cat blob`; for each entry whose `type` is `dir`, append its `name`
   to the current path, record a match if its `subtree` is the reported ID, and read that
   subtree with `restic cat blob <subtree-id>`. Repeat until every directory entry has been
   visited. Visit a reused subtree at **each** path, even if its ID was seen before. Keep
   duplicate names as separate entries, recording their positions in the parent `nodes`
   array; collapsing them into a map would hide data. Record the snapshot ID with every
   matching path, including `/` when the snapshot root matches.

   Do not proceed to forgetting snapshots if any tree cannot be read, the inventory is
   incomplete, or duplicate entries remain unclear. Keep the repository unchanged and seek
   help with the report. These commands diagnose the contents; they do not repair them.
2. Preserve the original repository and recovery kit. Recover required files to a separate
   empty directory from unaffected snapshots or another backup, and verify their contents.
   Do not rely on a restore of duplicate entries to preserve every version of a file.
3. If an affected snapshot contains data you still need, leave it in place and keep automatic
   deletion paused. Only after the required data is independently recovered and verified,
   and you accept losing those snapshot records, remove the specifically identified
   snapshots with `restic forget <snapshot-id>` **without `--prune`**. On an append-only
   server, leave them in place unless you have deliberately arranged that maintenance
   exception; a clean restic check alone is no reason to allow deletions.
4. Run the full restic check and the plugin check again. Other affected snapshots can keep
   the finding active, and resolving one tree can expose further findings. Repeat the
   diagnosis as needed. Resume automatic retention only when both checks pass, as in step 6.

## Index memory limit

`index_too_large` means the repository index and the job's working buffers do not fit in
the memory available to PHP. It is a local capacity limit, not a finding that the repository
is damaged. A backup first tries smaller packs, down to 4 MiB, and records that adjustment
in the job log. If the budget still does not fit, the job stops.

The budget is checked after each pack in an index has been decoded. A compressed index file
is also checked before it is decoded, against what decoding it takes. That depends on the
version of PHP's zstd extension: version 0.15, which the ondrej/php packages for Ubuntu ship
(2026-12), holds three copies of the decoded file at once, later versions two. Under 128 MiB,
an index file of 150,000 blobs, as restic 0.14 to 0.16 write it in a compressed repository,
therefore loads while up to 52 MiB are in use with version 0.15 and up to 74 MiB with later
versions; above that it is `index_too_large`. A newer zstd extension needs less memory for the
same repository. A single large index file or pack can exhaust PHP memory before these checks,
so a PHP out-of-memory error is also possible. The same capacity guidance below applies;
neither error proves repository damage.

Ask the host to increase PHP's `memory_limit`, then confirm the effective value under
**Backups → Environment** and start the job again. WordPress and other active plugins also
use that allowance, so a given limit does not guarantee a fixed number of blobs. If the
host cannot supply enough memory, use restic and the recovery kit on another computer to
check and restore the repository. Do not prune or repair it merely because of this error;
packs of very many small blobs, below, are the one case where rewriting part of it helps.
The index measurements and their limits are documented in
[ADR 0031](adr/0031-compact-index-and-memory-budget.md).

A pack of many small blobs takes more memory to read than its size suggests: every job decodes
its entries in the index at once, and a check reads every entry of its header. Since 2026-12
the plugin closes a pack at 2,000 blobs, which its jobs read under 96 MiB beside WordPress. A
repository that an earlier version wrote for a site of very many small files, or that restic
wrote, can hold packs of far more: the earlier version put about 99,000 files of 100 bytes
into one pack, and restic puts up to 409,199 blobs into one. Measured beside the 34 MiB that
WordPress takes, the index and a check of packs of up to 50,000 such blobs completed under
128 MiB and were `index_too_large` under 96 MiB; a pack of 99,273 ended the request in PHP's
fatal error under 128 MiB, was `index_too_large` under 160 MiB and was read from 192 MiB. To
list the packs of more than 2,000 blobs with their number, run on a computer with restic, `jq`
and the recovery kit:

```bash
(set -eo pipefail; restic list index | while IFS= read -r id; do restic cat index "$id" || exit 1; done | jq -r '.packs[] | select((.blobs | length) > 2000) | "\(.id) \(.blobs | length)"')
```

Then either raise the memory limit for WordPress (`WP_MAX_MEMORY_LIMIT`) or PHP's
`memory_limit` as far as the largest of them needs, or have restic write those packs again in
packs of 4 MiB, its smallest size. For that, no job of the plugin may run, append-only must be
off (Scenario G), and `restic check --read-data` must report no errors first, as `repair packs`
keeps only the blobs that it can read. Run it in an empty folder with room for a copy of the
packs:

```bash
restic --pack-size 4 repair packs <pack ID> <pack ID>
restic check --read-data
```

`repair packs` saves a copy of each pack in the current folder (`pack-<ID>`), writes its blobs
into new packs and removes it from the repository; delete the copies once the second check
reports no errors. Its closing hint about `restic repair snapshots --forget` concerns blobs that
could not be read; where the check reports no errors, there is nothing to forget. A pack of
4 MiB holds about 32,000 files of 100 bytes, more of smaller ones: rewritten so, the pack of
99,273 became four of 17,647 to 31,776 blobs, which the plugin read under 128 MiB and refused
with `index_too_large` under 96 MiB. On a host that cannot give more than 96 MiB, a new
repository, whose packs this version writes, has no such packs; keep the old one and its
recovery kit to restore from it with restic.

A restore reads a file in parts of up to 8 MiB. It downloads a group of parts, up to 16 MiB and
128 parts of one pack, into a private file in its working directory in one request, and opens one
part at a time from there, so no group is held in memory. Opening a part takes, beside the index,
its stored bytes, its ciphertext and its plaintext at once, and for a part that restic stored
compressed also its frame beside twice its decoded size and 2 MiB that the decompressor keeps
free (three times the decoded size with version 0.15 of PHP's zstd extension). Counted at most as
PHP reserves memory, a full part that is not compressed takes 26.0 MiB, and a full part of 8 MiB
that restic stored compressed in 2.5 MiB takes 22.5 MiB, most of it for the decoded size. PHP
takes memory for smaller strings in blocks of 2 MiB, so even a part of a few kilobytes can need
2 MiB, or about 4 MiB when it is compressed, unless PHP has room in the blocks it already holds.
Beside what it counts, the restore keeps one block of 2 MiB free, for what PHP and other code
take meanwhile. Under 128 MiB, with every other response held as WordPress holds it, a file of
full chunks is restored while up to 100 MiB are in use when the restore starts reading (98 MiB in
a compressed repository), a file of chunks that compress up to 104 MiB, and a file of small blobs
up to 122 MiB, in the requests that it sends with memory enough; above these figures the restore
stops with `restore_blob_memory`, where the version before ended with PHP's fatal error or refused
with `decompression_limit`. In the last 2 MiB below what that version completed, which the restore
keeps free, it stops with `restore_blob_memory` where that version completed: a file of full
chunks at 102 MiB, and the small files of a repository that restic wrote at 124 MiB
([ADR 0036](adr/0036-selected-file-staging.md) has the measurements).

`restore_blob_memory` means that a part does not fit into what PHP has left; the restore stops
before the group of that part is downloaded and keeps no files. The same code can come at two
more moments once a group is downloaded: when the memory left no longer takes what opening a
part takes, because other code took memory meanwhile, and when the decompressor finds that a part
needs more than counted for it, with no other code involved. The count is that of a part as
restic writes it, one compressed frame that declares its size; for any other part the
decompressor's own check decides, such as a frame without a declared size that decodes through
a larger window (restic declares the size of every part of 256 bytes or more) or a part of
several frames. The restore then stops in the same way, and the job's log says at which moment
(`before_download`, `after_download` or `decoding`). It is the
same capacity limit as `index_too_large`, not damage, and the same guidance applies: raise the
memory limit for WordPress (`WP_MAX_MEMORY_LIMIT`) or PHP's `memory_limit`, deactivate plugins
that hold much memory, or restore the snapshot with restic and the recovery kit on another
computer (Scenario B, steps 1 to 3).

`download_write` means that a group that a restore downloaded, or a piece of a pack that a check
downloaded, could not be written to the private file in the working directory, read back from it,
or removed from it afterwards (a file that an earlier request left included): the disk is full,
the account is over its quota, or PHP may not write, read or delete there. Where the download
itself failed first, that failure is the one reported, and the next request removes the file. A
restore's group is up to 16 MiB, a check's piece about 8 MiB, or one blob where a blob is larger:
up to 64 MiB of a file's data, up to 128 MiB of a folder's listing. Before every download, whichever way the answer then comes, the plugin asks that
the working directory has free space for twice the part, a 64th of it, 4 KiB and two bytes more, beside what
the restore stages: for a group of 16 MiB that is 32 MiB and about 260 KiB. An answer that the
server sends in chunks (WordPress' fsockopen transport) is decoded into a second copy, so a part
takes about twice its size for a moment, and whether an answer comes so is not known beforehand.
A file system takes some space of its own for a file besides, so leave more than that free. Free
disk space, ask the host about the quota, check the working directory on the Environment tab,
and start the job again.

A check downloads every sampled pack completely into its private file, in pieces of 8 MiB that
never split a blob, whatever memory is left, and compares its content with its name and its
header with the index: the header and the index's entries for the pack must be the same blobs
at the same places with the same lengths, the content length of every compressed blob
included, also for a blob that the index lists in more than one pack; damage is reported as
errors, as before. Memory keeps the check from reading a pack's header and from opening a blob,
which it does only where they fit what PHP has left: in a pack of blobs of different sizes it can
verify the smaller ones and not the larger ones. When blobs of a pack whose name and header are
right could not be opened, the check reports the warning `pack_memory`: those blobs were not
verified, and they may still be damaged. A pack whose header does not fit is read for its hash
alone and is the warning `pack_header_memory` when it matches its name: none of its blobs was
verified. A pack of 50,000 small blobs takes about 17 MB while its header is read, and the check
counts about 23 MB for it before it reads the header: under 128 MiB its header is read while up to
104 MiB are in use. Raise the memory limit for WordPress or
PHP's `memory_limit` and check again; or verify such a pack with `restic check --read-data` on
another computer ([ADR 0036](adr/0036-selected-file-staging.md)). Such a check does not pass
(since 2026-12): its log line, the dashboard's check card, Site Health (recommended) and `wp
backups-for-restic check`, which ends with a warning, say how many sampled packs, and blobs where
known, could not be verified, and one e-mail goes out; none goes out again until a check has
verified everything it sampled. Until then the plugin has not verified those packs: treat them as
unchecked, not as sound ([ADR 0022](adr/0022-maintenance-scope.md)). A pack whose reading ends the
request three times is the warning `pack_unverified`. An index file or a snapshot that the check
cannot decode in the memory left stops the check with `decompression_limit`, and the listing of a
folder that does not fit with `tree_memory` (below), since it cannot go on without them; the same
guidance applies: raise the memory limit, or check the repository with restic on another
computer.

### Folder listings

restic stores the listing of a folder, its tree, as one part however many entries the folder has.
The plugin reads such a part whole: an entry takes about 400 bytes in it and about 1.5 KiB of
PHP's memory while the listing is read, and downloading and decrypting it takes about three times
its size for a moment. `tree_memory` means that a listing does not fit into what PHP has left,
found before the memory is taken; the job's log, or the message of the snapshot browser, names
the listing by its ID. A restore, a check and a prune stop. A backup reads the files of a folder
whose listing in its parent snapshot does not fit again instead, which takes longer but stores
nothing twice, and its log says which folder; it reads such a listing only where the packs of the
folder's files still fit beside it. It is a capacity limit, not damage: raise the memory limit for
WordPress (`WP_MAX_MEMORY_LIMIT`) or PHP's `memory_limit`, or restore or check the snapshot with
restic and the recovery kit on another computer (Scenario B, steps 1 to 3).

A backup writes the listing of each folder whole, once the folder's files are saved, and writing
and uploading it takes about four times its size for a moment. `backup_folder_memory` means that
the listing of a folder does not fit into what PHP has left, and the job's log names the folder:
raise the memory limit, leave the folder out with an exclude pattern in the backup settings, or
back it up with restic on another computer. `backup_folder_too_large` means that a folder has more
entries than the plugin lists in one snapshot: its listing would be longer than 128 MiB, some
300,000 entries, the most that the plugin reads back. Leave the folder out, spread its files over
several folders, or back it up with restic, which has no such limit. Both are found before the
listing is made, so nothing of it is written.

`blob_too_large` means that the repository's index names a part longer than the plugin reads: 64
MiB of a file's data as stored, of which restic makes parts of at most 8 MiB, 128 MiB of a folder's
listing, which restic does not bound, or 128 MiB decompressed. Either the repository is damaged,
or it holds the listing of a folder of some 300,000 entries or more. Run `restic check` on another
computer to find out which; restic there also reads such a listing. Do not prune or repair the
repository because of this error alone.

## Scenario J — the plugin is inactive after a downgrade

An older plugin can find settings written in a layout it does not understand. It then
shows an update notice and registers no backup page, REST route, scheduled callback or
WP-CLI command. No plugin backup or maintenance job runs in this state. Install the version
that wrote the settings, or a newer version that supports them. Do not lower or delete the
stored layout number to bypass the refusal: an older version could misread retention
settings and delete snapshots that should be kept.

A malformed layout number causes the same refusal. Only a missing option is treated as a
legacy installation; an empty, zero, negative or non-numeric stored value is preserved and
keeps the plugin inactive. Keep a copy of the database when investigating damaged settings,
then restore the settings and their layout number together from a verified database backup
with a compatible plugin version. Do not invent a replacement number. The first recording
of a missing number never replaces a value another request has inserted in the meantime.

Deactivating with a newer or malformed layout removes scheduled events but leaves existing
jobs and repository locks untouched. Install a compatible version to handle them. Repository
data and the recovery kit remain usable with restic independently of the plugin; the lock
guidance in Scenario F still applies.

The options and job documents have separate layout numbers. An unreadable job produces
`job_unreadable` when a new job or a repository change is requested, even if the options
are compatible, and when the discard of a database restore's binding is reviewed or
confirmed, since that job may be a queued undo that needs the binding. The plugin keeps
every unreadable job document, including one whose raw status looks finished, because it
cannot safely interpret that status: it may be an apply within its recovery window whose
undo needs the staged files of its restore. While such a job is stored, new jobs and
scheduled backups wait, and so do the removal of staged files, both **Delete staged files**
on the Restores tab and their expiry, and the pruning of the job history. Staged files, which
can hold `wp-config.php` and database dumps, then stay past their expiry.

A newer version of the plugin may have written the job: install that version. If no version
reads it, the document is damaged, for example cut off or emptied by a failure of the disk or
the file system, without its type, or filed under another job's ID. Do not delete it, and do
not remove a job just to unblock changes while it may still be running: move its folder out
of `jobs/` once the job cannot be running any more, and keep that copy. A job runs only in a
tick, which holds the runner lock, and no tick takes up a job whose document it cannot read:
only a tick that was working on the job when its document became unreadable can still be
running it. So stop any `wp backups-for-restic` command that still runs, then, as the PHP user
and in the private working directory (`BACKUPS_FOR_RESTIC_PRIVATE_DIR`, by default
`wp-content/backups-for-restic/`), move the folder while holding the runner lock:

```sh
cd /path/to/private-working-directory
sudo -u www-data flock --nonblock runner.lock \
  mv jobs/<job-id> /path/outside/the/private-working-directory/
```

While a tick holds the lock, `flock` fails and moves nothing; run it again a little later.
Keep the copy: the folder holds the job's log and, for an apply, the journal with the saved
original files. Once no stored job is left that cannot be read, new jobs start again, and the
next heartbeat removes the staged files that expired meanwhile.

A job that the PHP user cannot open blocks new jobs, repository changes and the discard of a
binding in the same way, with `job_inaccessible`, whatever the plugin version. The refusal
names the job; its ID is
the name of its folder under `jobs/` in the private working directory. The usual cause is a
WP-CLI command that ran as root or as another user: the job folder that it created belongs
to that user, with mode 0700, so the web server's PHP user cannot search it. Give the PHP
user back ownership of that folder and of everything in it, with permission to read and
search them, for example with `chown -R` to the web server's user. Run WP-CLI as that user
from then on (`sudo -u www-data wp …`) rather than with `--allow-root`. If ownership and
permissions are in order, a link is in the place of the folder, or something other than a
regular file in the place of its `job.json`: put the job's own files back, or where they
cannot be put back, move what is in their place out of `jobs/` as above, once the job cannot
be running any more, and keep that copy. Uninstalling is refused for the same job until it
can be read or is moved. `GET /jobs/{id}`, its log and
`wp backups-for-restic logs <id>` answer for that job with the same code and texts, and the
dashboard, the Logs tab and `wp backups-for-restic status` name the newest five such jobs while
it lasts, and say how many more there are, with what waits meanwhile: new jobs and scheduled backups, the removal of staged files, on
request and at their expiry, and the pruning of the job history. The same holds for a
document that this version cannot read (`job_unreadable`), whose texts name the job too.

A different notice says that the first settings layout number could not be saved. Check
the database's write access and storage availability. The plugin retries recording the
number on the next request and starts normally once that write succeeds.

## Restore drills

Quarterly, restore the latest snapshot to a scratch directory on any computer and open the
manifest; once a year, rebuild a staging copy of the site from it. The plugin does not
remind you of this yet: a reminder on the dashboard is planned for Milestone 3, and an
automated drill job is on the backlog.
