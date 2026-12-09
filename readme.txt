=== Backups for restic ===
Contributors: cunaz
Tags: backup, restic, encryption, database backup, restore
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 0.3.0-rc.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Encrypted, deduplicated backups of files and database in the restic format. Pure PHP: no shell, no programs to install.

== Description ==

Backups for restic backs up your whole site, files and database, into an end-to-end encrypted [restic](https://restic.net) repository on a restic REST server over HTTPS. It implements restic's repository format in PHP, so it runs on ordinary shared hosting: no restic program, no shell access and no server configuration are needed.

What it writes is a normal restic repository. You can list, check and restore every backup with the `restic` command line on any computer, without WordPress and without this plugin.

= Features =

* **Encrypted before it leaves the server.** The repository password stays on your site; the storage provider sees only encrypted data.
* **Deduplicated.** Only changed data is uploaded. Daily backups of a site whose media rarely change take seconds to minutes.
* **Files and database.** The database is streamed table by table into the snapshot as plain SQL that imports with the `mysql` or `mariadb` client.
* **Built for shared hosting.** Every job runs in short, resumable slices that fit PHP time and memory limits. A request that is killed loses at most one slice.
* **Retention and maintenance.** Old snapshots are removed by a restic-compatible policy, data that no snapshot uses any more is deleted weekly, and a monthly check downloads and verifies a share of the stored data. Data in packs that still hold used data stays until a full `restic prune` from another computer; the dashboard shows how much that is.
* **Append-only aware.** If your server is append-only, nobody who takes over the website can delete your backups. The plugin notices it, stops deleting, and tells you how to clean up from another computer.
* **E-mail notifications** when a backup or a maintenance job (removing old snapshots, deleting unused data, the check) fails, when no backup succeeded for too long, when it works again, when a check finds damage, when the plugin stops removing old snapshots because the server became append-only, and when the server's clock was set back after it had been ahead.
* **Restore selected files.** Browse a snapshot and stage files in a private directory. Download a file, a ZIP archive or the restore report; a restored file or ZIP asks for your WordPress password, and each such download is recorded. Staging expires after 24 hours by default.
* **Review before live changes.** Compare staged files with the receiving site, confirm the exact changes and undo eligible changes for 24 hours. WordPress startup files and configuration have a separate offline recovery procedure.
* **Rehearse the database.** Verify snapshot tables in private shadow tables. On an eligible MySQL installation, confirm the table exchange and keep the destination administrator, site address and backup settings; roles, active plugins and scheduled events come from the snapshot, and the review shows how they differ. MariaDB and incompatible schemas use the manual SQL import guide.
* **Recovery kit.** One page with everything needed to restore without the website: repository address, passwords, the CA certificate of a server with its own certificate authority, and the exact restic commands.
* **WP-CLI** commands that check the server, start backups and maintenance jobs, run their work in the terminal, show the status and list snapshots (`doctor`, `backup`, `forget`, `prune`, `check`, `tick`, `status`, `snapshots`, `ls`, `restore`, `apply-plan`). Use `undo` for a reviewed file reversal, `database-discard` to forget the private tables of a database restore that stayed on another database server, and `recovery-kit` for offline credentials. Setup and settings are done in the admin area.
* **Site Health** checks and debug information.

= Requirements =

* 64-bit PHP 8.3 or newer with the OpenSSL, JSON and mbstring extensions, and a PHP memory limit of at least 96 MB.
* At least 128 MB of free disk space for the plugin's working files.
* Outbound HTTPS to the repository server.
* For an existing repository in restic's format 2 with compressed data, the zstd PHP extension. Repositories that the plugin creates do not need it.
* For applying restored files to the live site, the POSIX and intl PHP extensions are recommended: with them, the review checks file ownership and Unicode file names before any file is changed.
* A restic REST server: your own [rest-server](https://github.com/restic/rest-server), or a hosted one.
* For the database rehearsal and the table exchange, MySQL 8.0 or MariaDB 10.6 or newer; the table exchange needs MySQL 8.0.22 or newer. On older database servers, backups keep the database as plain SQL that you import by hand as the recovery guide describes.
* Multisite networks are not supported yet.

= Your data, your storage =

The plugin talks only to the repository server you configure. It has no account system, no telemetry and no service of its own.

The project is independent and not affiliated with restic or BorgBase. Both names are marks of their respective owners and are used here only to say what the plugin works with.

== Installation ==

1. Install and activate the plugin.
2. Open **Backups** in the admin menu. The setup wizard checks the server environment first.
3. Choose your repository server: your own restic REST server, or a hosted service such as BorgBase, for which the wizard has a preset. Enter the repository address and credentials, and for a server with a self-signed certificate its CA certificate. The wizard tests the connection and whether the server is append-only.
4. Create a new repository (the plugin generates a strong password) or connect to an existing one with its password.
5. Store the recovery kit outside the website, for example in a password manager.
6. Choose the schedule and run the first backup.

On hosts where WordPress cannot call itself, or that disable WP-Cron, set up a cron job in the hosting control panel that requests `wp-cron.php` every five minutes: see [Running backups with a real cron job](https://github.com/cunaz/backups-for-restic/blob/main/docs/guides/cron.md). On a site that cannot call itself, a live database restore also needs the Restores tab kept open until it has run, or `wp backups-for-restic tick` at a terminal.

== Screenshots ==

1. The dashboard shows the last successful snapshot, the next scheduled backup and repository maintenance.
2. The snapshot list shows the files and size of each backup and whether the retention policy will keep it.
3. The database rehearsal compares verified snapshot row counts, table engines and collations with the live database before changes are approved.

== Frequently Asked Questions ==

= Do I need the restic program or shell access? =

No. The plugin implements restic's repository format in PHP. You need the restic program only on the computer where you restore without WordPress.

= Can I restore without WordPress and without this plugin? =

Yes. Every backup is a normal restic repository. The recovery kit lists the commands, and the [disaster-recovery guide](https://github.com/cunaz/backups-for-restic/blob/main/docs/06-disaster-recovery.md) walks through each case. You need restic 0.16.1 or newer for them.

= Can I restore from the WordPress admin area? =

Yes. In **Backups > Snapshots**, select the files or directories you need. Download them from private staging, or review the file changes and confirm your site address and password to apply them. You can review an undo for 24 hours: it reverts every file that is still as the apply left it and keeps the files changed since. On a replacement WordPress installation, connect with the recovery kit and select **Restore from an existing snapshot** to stage content, map uploads to their new location and rehearse the database import. The database report shows whether the destination supports a confirmed live table exchange and undo. MariaDB users can import the verified SQL into a separate database using the recovery guide. The recovery kit also works on a separate computer with the restic CLI.

= Which database servers are supported? =

MySQL 8.0 or newer and MariaDB 10.6 or newer, the first releases whose table changes are atomic and survive a crash of the server. On them the plugin backs up the database and rehearses its import in private tables; on MySQL 8.0.22 or newer it can also exchange the live database in one step, and on MariaDB you import the rehearsed SQL by hand. On an older server, backups go on and keep the database as plain SQL files, and the plugin refuses a rehearsal and an exchange before it writes anything: restore such a database by hand with the command-line client, as the recovery guide describes, or move the site to a newer server. **Backups > Environment** shows the version your server reports. The database dump is tested from MySQL 5.7 and MariaDB 10.6 on.

= Why does the plugin use direct filesystem access? =

Backups read files in chunks. Restores write each selection to a private directory, verify its contents and stream large downloads. Applying an approved file change uses a same-filesystem atomic operation and retains the original for undo. These operations require local file handles. The receiving site must permit WordPress file modifications for live changes. Staging requires a verified private location.

= Why does this plugin contain encryption code? =

It implements restic's published repository format. AES and SHA-256 come from PHP's OpenSSL and hash extensions. Three algorithms that PHP does not offer (Poly1305, scrypt and restic's content-defined chunker) are textbook implementations, tested against reference vectors and the restic program itself.

= What is append-only mode, and should I use it? =

An append-only server accepts new backups but refuses to delete them. Then nobody who takes over the website can destroy the backups, which is the main protection against ransomware. It is recommended. The price: old snapshots must be removed from another computer, which the [disaster-recovery guide](https://github.com/cunaz/backups-for-restic/blob/main/docs/06-disaster-recovery.md) explains. The plugin detects append-only servers by itself.

= My site has few visitors, or the host disables WP-Cron. Do backups still run? =

Yes, if a cron job of your host requests `wp-cron.php` every few minutes. [Running backups with a real cron job](https://github.com/cunaz/backups-for-restic/blob/main/docs/guides/cron.md) shows how in cPanel, Plesk and similar panels. While the dashboard is open in a browser tab, jobs also advance from there. A live database restore on a site that cannot call itself, or whose calls to itself do not arrive, is the exception: its exchange of tables runs only in a request that the plugin starts at once, so keep the Restores tab open in the browser that confirmed it until it has run, or run `wp backups-for-restic tick --until-idle` at a terminal and `wp backups-for-restic tick` again when it says so. The same holds where a `cron_request` filter sends the site's calls to itself to a host that is neither the site's nor a loopback address (`localhost`, 127.0.0.0/8, `::1`), as to a container's name: the plugin follows such a filter only to the site's own host or a loopback address. A cron job alone does not put the site into maintenance for it; the restore then waits, and once it has waited for 15 minutes its next run stops it without changing the live database.

= How do I run my own restic REST server? =

See [Your own restic REST server](https://github.com/cunaz/backups-for-restic/blob/main/docs/guides/rest-server.md): installation, TLS, users, append-only mode and cleaning up old snapshots.

= My host limits CPU time. What can I do? =

Set **Settings > Advanced > Processor use** to "Gentle". Jobs then work in shorter slices with short rests, so they use less CPU time at once and take longer.

= Where are the passwords stored? =

Encrypted in the database with a key derived from the security keys in `wp-config.php`, or, if you prefer, as constants in `wp-config.php`. They never appear in logs or URLs. The setup wizard shows the recovery kit once, right after it creates or connects the repository; later, viewing it in the admin area requires your WordPress password, and so does downloading restored files, which can contain `wp-config.php` and the database. Repeated wrong passwords make the next attempt wait, up to an hour, and are reported to login limiters as failed logins. A shell operator can export the kit with `wp backups-for-restic recovery-kit`. Each delivery and each download of restored files records the time and account.

= What happens to my backups when I uninstall the plugin? =

Nothing. Uninstalling removes the plugin's settings, passwords and working files from the website, also from a working directory that was chosen with the `BACKUPS_FOR_RESTIC_PRIVATE_DIR` constant or the `backups_for_restic_private_dir` filter. The repository on the server is never touched and stays restorable with the recovery kit. On a PHP version older than 8.3 the plugin cannot clean up, so deleting it stops with a message: switch back to PHP 8.3 or later first.

= Is multisite supported? =

Not yet. Network support is planned for version 1.1.

= My hosting runs an older PHP version. How do I switch? =

The plugin needs 64-bit PHP 8.3 or newer. Most hosts let you choose the PHP version per site in the control panel: in cPanel under **MultiPHP Manager** or **Select PHP Version**, in Plesk under **PHP Settings** of the domain. Other panels have a similar page, and your host's support can switch it for you. **Tools > Site Health > Info > Server** shows the version your site runs now.

= Where do I get help, and where do I report a bug? =

Ask questions about using the plugin in its support forum on WordPress.org. Report bugs and propose changes on [GitHub](https://github.com/cunaz/backups-for-restic/issues). Please add the list from **Backups > Environment** to a bug report, and never post your recovery kit or a password.

= How do I report a security problem? =

Privately, as the [security policy](https://github.com/cunaz/backups-for-restic/blob/main/SECURITY.md) describes: with **Report a vulnerability** on the Security tab of the GitHub repository. Please do not use the support forum or a public issue for it.

== External services ==

This plugin connects to a restic REST server that you configure, to store and read your backups. It is required for the plugin to work. Nothing is sent before you enter a server address in the setup wizard.

What is sent and when: encrypted repository files (file contents, directory listings, the database dump, snapshot records, index files and lock files) when backups and maintenance jobs run, and requests to list, read and delete those files. All file contents are encrypted on your site before they are sent; the server sees the file sizes, the times of the requests and your site's IP address. The REST username and password are sent to authenticate each request.

**Your own restic REST server** (for example [rest-server](https://github.com/restic/rest-server)): the data goes only to the server you run.

**BorgBase** (a hosted repository service, offered as a preset in the setup wizard): if you choose it, the data described above goes to your BorgBase repository at an address of the form `xxxxxxxx.repo.borgbase.com`. BorgBase is operated by Peakford Ltd; see the [terms of service](https://www.borgbase.com/tos/) and the [privacy policy](https://www.borgbase.com/privacy/).

== Changelog ==

= Unreleased =

* Release candidate 0.3.0-rc.1 adds guarded file restore and undo, fresh-site path mapping, database rehearsal and confirmed live database exchange on eligible MySQL installations. See the [full changelog](https://github.com/cunaz/backups-for-restic/blob/main/CHANGELOG.md).
* The oldest supported database servers are MySQL 8.0 and MariaDB 10.6. On older servers, backups keep the database as plain SQL for the import by hand, and the database rehearsal and exchange are refused before anything is written.
