<?php
/**
 * Translated texts for the codes of the core.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\WordPress;

use BackupsForRestic\Doctor\Check;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;

defined( 'ABSPATH' ) || exit;

/**
 * The core reports stable codes; this class turns them into translated sentences with a hint
 * for what to do (docs/02-architecture.md §14). Everything an administrator reads passes
 * through here or through the admin templates.
 */
final class Messages {

	/**
	 * Message and hint for the error of a job that ended, as the kind of job it is: the texts of
	 * a code name the job that failed, not a backup or another job (kind()).
	 *
	 * @param Job $job Job that ended with an error.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function job_failure( Job $job ): array {
		$code  = $job->error->code ?? 'internal';
		$texts = self::job_error( $code, self::kind( $job ) );
		$name  = $job->data['database_refused_name'] ?? null;
		if ( 'database_restore_name' === $code && is_string( $name ) ) {
			// The name as the manifest's check escaped it: in double quotes, every character printable.
			/* translators: %s: name of a database table in double quotes, with what does not print escaped, such as "wp_po\u202ests". */
			$texts['message'] = sprintf( __( 'The database dump of this backup has a table or view named %s, with a character that does not print as itself or with a dot, a slash or a backslash, so the database rehearsal did not import it.', 'backups-for-restic' ), $name );
		}
		$server = $job->data['database_server'] ?? null;
		if ( 'database_server_unsupported' === $code && is_string( $server ) ) {
			$texts['message'] = self::unsupported_server( $server )['message'];
		}
		return $texts;
	}

	/**
	 * Message and hint of a database rehearsal or table exchange that was refused because the
	 * database server is older than the oldest releases they run on (Database\Restore\ServerFloor),
	 * with the version that the server reports: a rehearsal keeps it in its job, and the refusal
	 * of a review carries it. Without a version, the texts of the code.
	 *
	 * @param string $server The version as the server reports it, in printable characters; empty where it is not known.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function unsupported_server( string $server ): array {
		$texts = self::job_error( 'database_server_unsupported' );
		if ( '' !== $server ) {
			/* translators: %s: version of the database server as the server reports it, such as 5.7.44-log or 10.5.29-MariaDB. */
			$texts['message'] = sprintf( __( 'The database server of this site reports version %s, which is older than MySQL 8.0 and MariaDB 10.6, the oldest releases on which the plugin rehearses and exchanges a database.', 'backups-for-restic' ), $server );
		}
		return $texts;
	}

	/**
	 * The kind of a job whose texts job_error() gives: its type, and for the background review
	 * of an undo `undo_review`, which a file preview job of the same type carries out.
	 *
	 * @param Job $job Job.
	 * @return string Kind.
	 */
	public static function kind( Job $job ): string {
		return JobType::FilePlan === $job->type && true === ( $job->data['undo'] ?? null ) ? 'undo_review' : $job->type->value;
	}

	/**
	 * Message and hint for the refusal because of a stored job that cannot be read
	 * (JobStore::refuse_unreadable()), with the job's ID, so that the administrator finds its
	 * folder: the job cannot be opened (job_inaccessible), or this version cannot parse its
	 * document (job_unreadable).
	 *
	 * @param string $code job_inaccessible or job_unreadable.
	 * @param string $id   ID of the job, the name of its folder under jobs/.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function stored_job( string $code, string $id ): array {
		if ( 'job_unreadable' === $code ) {
			return [
				/* translators: %s: job ID, which is also the name of the job's folder. */
				'message' => sprintf( __( 'This version of the plugin cannot read the stored job %s.', 'backups-for-restic' ), $id ),
				'hint'    => self::job_error( $code )['hint'],
			];
		}
		if ( 'job_inaccessible' !== $code ) {
			return self::job_error( $code );
		}
		return [
			/* translators: %s: job ID, which is also the name of the job's folder. */
			'message' => sprintf( __( 'The PHP user cannot open the stored job %s in the private working directory.', 'backups-for-restic' ), $id ),
			'hint'    => self::inaccessible_hint(),
		];
	}

	/**
	 * What to do about a stored job that the PHP user cannot open: its cause and the way out.
	 *
	 * @return string Hint.
	 */
	private static function inaccessible_hint(): string {
		return __( 'The job\'s folder under jobs/, which has the job\'s ID as its name, or its document job.json there belongs to another user or lacks read or search permission, for example after a WP-CLI command that ran as root or as another user. Give the PHP user back ownership of that folder and of everything in it, with permission to read and search them. If ownership and permissions are in order, a link is in the place of the folder, or something other than a regular file is in the place of job.json: put the job\'s own files back, or where they cannot be put back, move what is in their place out of jobs/ once the job cannot be running any more, and keep that copy.', 'backups-for-restic' ) . ' ' . self::stored_job_hold();
	}

	/**
	 * What waits while a stored job cannot be read, which the hints of job_unreadable and
	 * job_inaccessible end with: that job may be an apply within its recovery window whose undo
	 * needs the staged files, the sealed review and the job documents (JobStore::unreadable()).
	 *
	 * @return string Text.
	 */
	private static function stored_job_hold(): string {
		return __( 'Meanwhile, new jobs and scheduled backups wait, and so do the removal of staged files, on request and at their expiry, and the pruning of the job history.', 'backups-for-restic' );
	}

	/**
	 * Message and hint for a job error code. Without a kind of job, the texts are those that a
	 * request is answered with and those of a backup; a job of another kind gets texts of its
	 * own where these would name the backup or an action that the job does not have.
	 *
	 * @param string $code Error code.
	 * @param string $type Kind of the job that ended with the code (kind()), empty for a request.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function job_error( string $code, string $type = '' ): array {
		if ( 'database_undo' === $type ) {
			$undo = self::database_undo_error( $code );
			if ( null !== $undo ) {
				return $undo;
			}
		}
		$own = '' === $type ? null : self::kind_error( $code, $type );
		if ( null !== $own ) {
			return $own;
		}
		return match ( $code ) {
			'wrong_password'                 => [
				'message' => __( 'The repository password is wrong.', 'backups-for-restic' ),
				'hint'    => __( 'Enter the password from your recovery kit in the settings.', 'backups-for-restic' ),
			],
			'keys_untried'                   => [
				'message' => __( 'No key file of the repository that the plugin can use accepts the password.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin skips a key file that it cannot use: one whose scrypt parameters are beyond what the plugin computes on a web server, and a damaged one. The log of the job counts the key files of each kind. If the password belongs to such a key file, add a key for this password with "restic key add" on another computer, which chooses parameters that the plugin computes, or enter the password of another key in the settings.', 'backups-for-restic' ),
			],
			'too_many_keys'                  => [
				'message' => __( 'None of the first 20 key files of the repository accepts the password.', 'backups-for-restic' ),
				'hint'    => __( 'Like restic, the plugin tries the password on at most 20 key files, in the order in which the server lists them, and this repository has more. If the password is right, remove keys that are no longer used with "restic key remove" on another computer (with --key-hint, restic tries the key of the password first), so that at most 20 are left, then start the job again.', 'backups-for-restic' ),
			],
			'authentication_failed'          => [
				'message' => __( 'A file in the repository failed its integrity check.', 'backups-for-restic' ),
				'hint'    => __( 'The repository may be damaged or tampered with. Run "restic check" from another computer before you continue.', 'backups-for-restic' ),
			],
			'repository_damaged'             => [
				'message' => __( 'The repository contains data the plugin cannot read.', 'backups-for-restic' ),
				'hint'    => __( 'Start a repository check (on the dashboard, or with "wp backups-for-restic check"), or run "restic check" from another computer, to find out more.', 'backups-for-restic' ),
			],
			'no_snapshots'                   => [
				'message' => __( 'The repository lists no snapshots, so prune did not delete anything.', 'backups-for-restic' ),
				'hint'    => __( 'An empty listing must never mean "delete everything". Check the repository URL.', 'backups-for-restic' ),
			],
			'retention_external'             => [
				'message' => __( 'Old snapshots are cleaned up from another computer (retention mode "external").', 'backups-for-restic' ),
				'hint'    => __( 'The repository is or was append-only. Switch retention back to the plugin in the settings if deletions are allowed again.', 'backups-for-restic' ),
			],
			'repository_unsupported_version' => [
				'message' => __( 'This repository uses compression, which needs the zstd PHP extension.', 'backups-for-restic' ),
				'hint'    => __( 'Ask your host for the zstd extension, or use a repository created by this plugin.', 'backups-for-restic' ),
			],
			'key_missing'                    => [
				'message' => __( 'The repository key that this job unlocked is no longer stored.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin discards the stored key when the stored passwords can no longer be decrypted, for example after the security keys in wp-config.php changed, when the key no longer opens the repository, and when another repository address is saved. Start the job again: it unlocks the repository with the stored password. If the passwords cannot be decrypted, enter them again in the settings first.', 'backups-for-restic' ),
			],
			'restore_snapshot_missing'       => [
				'message' => __( 'The snapshot of this restore is not in the repository.', 'backups-for-restic' ),
				'hint'    => __( 'It may have been removed after the list of snapshots was loaded, for example by a forget run on another computer. The restore stopped and kept no files. Load the list of snapshots again and restore one that it shows.', 'backups-for-restic' ),
			],
			'repository_locked'              => [
				'message' => __( 'Another program holds a lock on the repository.', 'backups-for-restic' ),
				'hint'    => __( 'The job has stopped and does not try again by itself. If nothing else uses the repository, a stale lock expires 30 minutes after it was last refreshed; start the job again then.', 'backups-for-restic' ),
			],
			'repository_changed'             => [
				'message' => __( 'Another program kept changing the repository while this job worked on it.', 'backups-for-restic' ),
				'hint'    => __( 'The job started over three times and then stopped. If other computers use this repository, let them work at a time when no job of this site is running, and make sure the scheduled jobs of this site are not paused for long.', 'backups-for-restic' ),
			],
			'repository_append_only'         => [
				'message' => __( 'The server refused to delete data because the repository is append-only.', 'backups-for-restic' ),
				'hint'    => __( 'That protects your backups. Clean up old snapshots from another computer.', 'backups-for-restic' ),
			],
			'file_plan_too_large'            => [
				'message' => __( 'Online review supports up to one million selected entries and up to one million names in each folder.', 'backups-for-restic' ),
				'hint'    => __( 'Review a smaller selection. If a single folder exceeds the limit, restore its files offline with restic.', 'backups-for-restic' ),
			],
			'file_space'                     => [
				'message' => __( 'There is too little disk space to complete these file changes.', 'backups-for-restic' ),
				'hint'    => __( 'Free space on the destination, then open a new preview to check the estimate and available space.', 'backups-for-restic' ),
			],
			'file_writes_refused'            => [
				'message' => __( 'The site no longer allows these file changes, or the administrator who confirmed them may no longer make them.', 'backups-for-restic' ),
				'hint'    => __( 'Check that WordPress allows file modifications and that the administrator who confirmed the changes can still manage backups and update WordPress. Changes already made can be undone on the Restores tab.', 'backups-for-restic' ),
			],
			'maintenance_opcache'            => [
				'message' => __( 'OPcache did not let the plugin clear its cached copy of the WordPress maintenance file.', 'backups-for-restic' ),
				'hint'    => __( 'The PHP setting opcache.restrict_api leaves this site out. With opcache.validate_timestamps off, or with opcache.revalidate_freq above four seconds, the server could keep serving the site from an earlier maintenance file while files change. Add the WordPress directory to opcache.restrict_api, or turn timestamp checks on with a short interval, then start again. Changes already made can be undone on the Restores tab.', 'backups-for-restic' ),
			],
			'undo_nothing_to_revert'         => [
				'message' => __( 'Nothing of this apply can be undone now.', 'backups-for-restic' ),
				'hint'    => __( 'Every entry it changed is already undone or is kept, for example because it changed after the apply or the site no longer permits the change. The undo preview names each entry with its reason. If such an entry is put back as the apply left it, for example by undoing a later apply, preview the undo again within its recovery window.', 'backups-for-restic' ),
			],
			'undo_review_required'           => [
				'message' => __( 'This undo was confirmed in an earlier version of the plugin, which did not keep the decision for each entry.', 'backups-for-restic' ),
				'hint'    => __( 'Preview the undo again and confirm the new preview within the recovery window. It shows entry by entry what is still reverted and what is kept.', 'backups-for-restic' ),
			],
			'file_changed_after_review'      => [
				'message' => __( 'Files or the site\'s settings changed after the review, so the apply stopped.', 'backups-for-restic' ),
				'hint'    => __( 'Open a new preview and confirm it again. Any changes that the apply made before it stopped can be undone on the Restores tab.', 'backups-for-restic' ),
			],
			'file_apply_failed'              => [
				'message' => __( 'The live file changes stopped before they were complete.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names the reason. Any changes that the apply made before it stopped can be undone on the Restores tab, and a new preview shows what is left to apply.', 'backups-for-restic' ),
			],
			'file_undo_failed'               => [
				'message' => __( 'The undo of the live file changes stopped before it was complete.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names the reason. What the undo reverted stays reverted. Preview the undo again on the Restores tab while the recovery window lasts to revert the rest.', 'backups-for-restic' ),
			],
			'file_preview_failed'            => [
				'message' => __( 'The file preview could not be completed.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names the reason, for example a file that changed while the preview read it. Nothing on the live site was changed. Open the preview again.', 'backups-for-restic' ),
			],
			'file_folder_changing'           => [
				'message' => __( 'A folder kept changing while the preview read its names.', 'backups-for-restic' ),
				'hint'    => __( 'For a folder with more than 2,048 names, the preview needs one reading of all of them during which the folder does not change. It began five times, and each time the folder changed before the reading was complete. The log of the job names the folder. Pause what writes into it, for example uploads, a cache or a synchronisation, then open the preview again. Nothing on the live site was changed.', 'backups-for-restic' ),
			],
			'file_staging_gone'              => [
				'message' => __( 'The staged files of this restore are no longer available.', 'backups-for-restic' ),
				'hint'    => __( 'They expired or were deleted. Restore the snapshot to staging again, then open a new preview.', 'backups-for-restic' ),
			],
			'file_preview_expired'           => [
				'message' => __( 'This file preview is no longer available.', 'backups-for-restic' ),
				'hint'    => __( 'A preview can be confirmed for one hour after it was finished. Open a new preview.', 'backups-for-restic' ),
			],
			'undo_unavailable'               => [
				'message' => __( 'This apply can no longer be undone.', 'backups-for-restic' ),
				'hint'    => __( 'An apply can be undone for 24 hours after it ended, and no longer once an undo reverted it completely. The Restores tab lists what can still be undone.', 'backups-for-restic' ),
			],
			'undo_records_unreadable'        => [
				'message' => __( 'The plugin cannot tell whether this apply can still be undone.', 'backups-for-restic' ),
				'hint'    => __( 'A record of its undo in the plugin\'s private working directory cannot be looked up, or something other than a regular file is at its name. Until the 24 hours of its recovery window are over, the plugin keeps the saved original files and the staged files, and once it can read the records, it offers the undo again if they show that the apply can still be undone. If the PHP user does not own the private working directory or cannot read and open every folder in it, for example after a WP-CLI command that ran as root, give it back ownership and those permissions. If they are in order, something that is not a regular file, such as a link or a folder, is in the place of a record in the folder undo/ of the apply, or a link is in the place of a folder that leads to it; the plugin reads neither: leave the apply\'s files as they are, since they hold the saved original files, and restore what the apply changed from a backup if it has to be undone before the 24 hours are over.', 'backups-for-restic' ),
			],
			'maintenance_busy'               => [
				'message' => __( 'WordPress is in maintenance mode for another update, so the file changes did not start.', 'backups-for-restic' ),
				'hint'    => __( 'Wait until that update has finished. If none is running, delete the file .maintenance in the WordPress directory. Then open a new preview and confirm it again.', 'backups-for-restic' ),
			],
			'maintenance_failed'             => [
				'message' => __( 'The plugin could not keep the site in maintenance mode while it changes files, so the job stopped.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names the reason. The file .maintenance in the WordPress directory is a link to a file in the plugin\'s private directory, so both have to be writable and on the same file system. A new preview on the Restores tab shows what is left to do.', 'backups-for-restic' ),
			],
			'maintenance_stuck'              => [
				'message' => __( 'The site could not leave maintenance mode.', 'backups-for-restic' ),
				'hint'    => __( 'WordPress shows its maintenance page until the file .maintenance in the WordPress directory is deleted, or for at most ten minutes after the job\'s last step. Delete that file if no update is running.', 'backups-for-restic' ),
			],
			'protected_path_invalid'         => [
				'message' => __( 'A WordPress location that file apply protects is not an absolute path without "." or ".." segments.', 'backups-for-restic' ),
				'hint'    => __( 'Check WP_CONTENT_DIR, WPMU_PLUGIN_DIR and BACKUPS_FOR_RESTIC_PRIVATE_DIR in wp-config.php, then open the preview again. The staged files remain available for download.', 'backups-for-restic' ),
			],
			'index_too_large'                => [
				'message' => __( 'PHP has too little memory available for this job.', 'backups-for-restic' ),
				'hint'    => __( 'WordPress, other plugins, the repository index and working buffers share PHP\'s memory limit. Ask your host to increase memory_limit. This can also happen with an empty repository when other code already uses most of the allowance.', 'backups-for-restic' ),
			],
			'restore_blob_memory'            => [
				'message' => __( 'PHP has too little memory left to restore the next part of a file.', 'backups-for-restic' ),
				'hint'    => __( 'A file is restored in parts of up to 8 MiB, which are downloaded into a private file and opened one at a time. Opening a part takes about three times its size; a compressed part takes, while it is decompressed, twice its decoded size and 2 MiB that the decompressor keeps free, and three times its decoded size with version 0.15 of PHP\'s zstd extension. PHP takes memory in blocks of 2 MiB, so even a part of a few kilobytes can need a block, and a compressed one about 4 MiB, and the restore keeps one more block free for what PHP and other code take meanwhile. WordPress, the other plugins and the repository index share PHP\'s memory limit. Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT) or ask your host to increase memory_limit, then start the restore again. You can also restore the snapshot with restic on another computer.', 'backups-for-restic' ),
			],
			'decompression_limit'            => [
				'message' => __( 'A repository object is too large for PHP to decompress safely.', 'backups-for-restic' ),
				'hint'    => __( 'For a trusted repository, ask your host to increase the PHP memory limit. You can also use restic on another computer to verify the repository and restore the snapshot.', 'backups-for-restic' ),
			],
			'tree_memory'                    => [
				'message' => __( 'PHP has too little memory left to read the listing of a folder in the snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'A folder\'s listing is read whole. Its entries take about 1.5 KiB of PHP\'s memory each, and downloading and decrypting the listing takes about three times its size for a moment, so a folder of 50,000 files needs about 80 MiB. WordPress, the other plugins and the repository index share PHP\'s memory limit. The log names the listing by its ID. Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT) or ask your host to increase memory_limit, then try again. You can also use restic on another computer.', 'backups-for-restic' ),
			],
			'blob_too_large'                 => [
				'message' => __( 'The repository holds a blob that is larger than the plugin reads.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin reads the data of a file in blobs of up to 64 MiB as stored, the listing of a folder in a blob of up to 128 MiB, and up to 128 MiB decompressed. restic stores the data of files in blobs of at most 8 MiB, so only the listing of a folder with about 300,000 entries or more comes near these limits, or a damaged repository claims such a size. The log names the blob. Run "restic check" on another computer to find out which it is; restic there also reads such a listing.', 'backups-for-restic' ),
			],
			'backup_folder_memory'           => [
				'message' => __( 'PHP has too little memory left to write the listing of a folder of the backup.', 'backups-for-restic' ),
				'hint'    => __( 'The backup writes the listing of each folder whole, once the folder\'s files are saved. Its entries take about 400 bytes each in it, and writing and uploading it takes about four times its size for a moment, so a folder of 50,000 files needs about 80 MiB. WordPress, the other plugins and the repository index share PHP\'s memory limit. The log names the folder. Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT) or ask your host to increase memory_limit, then start the backup again. You can also leave the folder out with an exclude pattern in the backup settings, or back it up with restic on another computer.', 'backups-for-restic' ),
			],
			'backup_folder_too_large'        => [
				'message' => __( 'A folder of the backup has more entries than the plugin can list in one snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin writes the listing of a folder as one piece of up to 128 MiB, about 300,000 entries, the most that it reads back. The log names the folder. Leave the folder out with an exclude pattern in the backup settings, or spread its files over several folders, or back it up with restic on another computer, which has no such limit.', 'backups-for-restic' ),
			],
			'quota_exceeded'                 => [
				'message' => __( 'The repository server has no space left.', 'backups-for-restic' ),
				'hint'    => __( 'Increase the quota of the repository or remove old snapshots.', 'backups-for-restic' ),
			],
			'upload_rejected'                => [
				'message' => __( 'The server rejected an upload because its content did not match its name.', 'backups-for-restic' ),
				'hint'    => __( 'This usually means a network device changed the data. The next backup tries again.', 'backups-for-restic' ),
			],
			'unauthorized'                   => [
				'message' => __( 'The repository server rejected the username or password.', 'backups-for-restic' ),
				'hint'    => __( 'Check the REST username and password in the settings.', 'backups-for-restic' ),
			],
			'repository_missing'             => [
				'message' => __( 'No repository was found at the configured address.', 'backups-for-restic' ),
				'hint'    => __( 'Check the repository URL, or create the repository in the setup wizard.', 'backups-for-restic' ),
			],
			'repository_exists'              => [
				'message' => __( 'A repository already exists at this address.', 'backups-for-restic' ),
				'hint'    => __( 'Connect to it with its password instead of creating a new one.', 'backups-for-restic' ),
			],
			'repository_unreachable'         => [
				'message' => __( 'The repository server could not be reached.', 'backups-for-restic' ),
				'hint'    => __( 'The job has stopped and does not try again by itself. Check the URL and whether your host allows outgoing HTTPS connections to the server and its port, then start the job again.', 'backups-for-restic' ),
			],
			'range_unverified'               => [
				'message' => __( 'The repository server did not show that it sent the part of a file that was asked for.', 'backups-for-restic' ),
				'hint'    => __( 'The job has stopped and does not try again by itself. The plugin reads the files of the repository in parts. The server answered such a request with the whole file, or with a part that it did not name in a Content-Range header, as HTTP requires; the log names the answer. rest-server and rclone serve restic answer as required, a proxy or a web server in front of the repository may not. Let the proxy pass range requests and their answers through unchanged, or connect to the repository server directly, then start the job again.', 'backups-for-restic' ),
			],
			'secrets_undecryptable'          => [
				'message' => __( 'The stored passwords can no longer be decrypted.', 'backups-for-restic' ),
				'hint'    => __( 'The security keys in wp-config.php probably changed. Enter the passwords again.', 'backups-for-restic' ),
			],
			'staging_unverified'             => [
				'message' => __( 'The restore stopped because the privacy of its staging directory could not be verified.', 'backups-for-restic' ),
				'hint'    => __( 'Restored files are staged only outside the web root, or where the web server verifiably refuses the directory: the same check has to get the plugin\'s own stylesheet back, so that a refusal from a firewall, a CDN or another site does not count. Check the working directory on the Environment tab, or configure BACKUPS_FOR_RESTIC_PRIVATE_DIR outside the web root.', 'backups-for-restic' ),
			],
			'staging_space'                  => [
				'message' => __( 'There is too little free disk space for the files of this restore.', 'backups-for-restic' ),
				'hint'    => __( 'A restore needs the size of the selected files, and a reserve, free where the working directory lies. Free disk space there, ask your host for a larger quota, or restore fewer files.', 'backups-for-restic' ),
			],
			'staging_write'                  => [
				'message' => __( 'The restore could not write its files to the working directory.', 'backups-for-restic' ),
				'hint'    => __( 'The disk may be full or the account over its quota, or PHP may not write there. Check the free disk space and the quota with your host and the working directory on the Environment tab, then start the restore again.', 'backups-for-restic' ),
			],
			'staging_names_equated'          => [
				'message' => __( 'The restore stopped because the file system of the working directory takes two paths of the snapshot for one.', 'backups-for-restic' ),
				'hint'    => __( 'Some file systems hold names to be the same that differ only in case, in an accent written as one character or as two, or in a character that does not print: on Windows and macOS, and in folders with case folding on Linux. The job\'s log names both paths. Nothing was written over the first of them. Restore each of the two in a restore of its own. A working directory that keeps such names apart would stage both, but changing BACKUPS_FOR_RESTIC_PRIVATE_DIR leaves the jobs, staged files and undo records of the current one behind, and from another file system than the site\'s the files can only be downloaded: change it only as the recovery guide describes.', 'backups-for-restic' ),
			],
			'staging_folder_unread'          => [
				'message' => __( 'The restore stopped at an entry in its working directory that it had not written, in a folder that it could not read to its end in time.', 'backups-for-restic' ),
				'hint'    => __( 'An entry existed at a path of the snapshot before the restore wrote it. The usual cause is a file system that takes two paths of the snapshot for one, which the restore names where it can read the folder to its end within one run of the worker; this folder holds too many entries for that on this host. The job\'s log names the path. Nothing was written over the entry, and the repository is not damaged and needs no check. Look in the snapshot for another path in the same folder that differs only in case, in an accent written as one character or as two, or in a character that does not print, and restore each of the two in a restore of its own.', 'backups-for-restic' ),
			],
			'download_write'                 => [
				'message' => __( 'The data downloaded from the repository could not be written to the plugin\'s private working directory, read back from it, or removed from it.', 'backups-for-restic' ),
				'hint'    => __( 'A restore and a check download each part of a pack into a private file in the working directory before they read it: up to 16 MiB at a time for a restore, about 8 MiB for a check, or one blob where a blob is larger: up to 64 MiB of a file\'s data, up to 128 MiB of a folder\'s listing. Before each download the plugin asks for a little more than twice that of free space there, because an answer that the server sends in chunks is decoded into a second copy for a moment. The disk may be full or the account over its quota, or PHP may not write, read or delete there. Check the free disk space and the quota with your host and the working directory on the Environment tab, then start the job again.', 'backups-for-restic' ),
			],
			'restore_path_missing'           => [
				'message' => __( 'A selected file or directory does not exist in this snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'Open the snapshot again and select the paths from its listing.', 'backups-for-restic' ),
			],
			'environment'                    => [
				'message' => __( 'This server cannot run the backup right now.', 'backups-for-restic' ),
				'hint'    => __( 'The checks on the Environment tab show what is missing.', 'backups-for-restic' ),
			],
			'database_preview_missing'       => [
				'message' => __( 'The staged selection does not contain the complete database dump.', 'backups-for-restic' ),
				'hint'    => __( 'Select the whole database directory or restore the whole snapshot.', 'backups-for-restic' ),
			],
			'database_not_in_snapshot'       => [
				'message' => __( 'This snapshot holds no database dump, so there is no database to rehearse or restore.', 'backups-for-restic' ),
				'hint'    => __( 'The backup that made it ran with the database switched off in its settings, or another program made the snapshot. The details of a snapshot say whether it includes the database. Restore its files without the database rehearsal, or choose a snapshot that includes the database.', 'backups-for-restic' ),
			],
			'database_server_unsupported'    => [
				'message' => __( 'The database server of this site is older than MySQL 8.0 and MariaDB 10.6, the oldest releases on which the plugin rehearses and exchanges a database.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was written to the database. Backups go on and keep the database as plain SQL files. To restore the database on this server, do it by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP. Or move the site to MySQL 8.0 or MariaDB 10.6 or later, where the rehearsal runs; the table exchange needs MySQL 8.0.22 or later.', 'backups-for-restic' ),
			],
			'database_restore_prefix'        => [
				'message' => __( 'The database dump uses another table prefix.', 'backups-for-restic' ),
				'hint'    => __( 'Rehearse on a site with the original table prefix. For a manual import, open the snapshot again, stage the database directory with rehearsal disabled, and download the SQL files or request a ZIP.', 'backups-for-restic' ),
			],
			'database_restore_collation'     => [
				'message' => __( 'The destination database cannot use a character set or collation in this snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'Compare the source and destination database versions. Open the snapshot again, stage its database directory with rehearsal disabled, and download the SQL files or request a ZIP for import on a compatible server.', 'backups-for-restic' ),
			],
			'database_restore_privilege'     => [
				'message' => __( 'The database account lacks permission to rehearse this snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'The rehearsal creates, reads, inserts, updates and drops its own temporary InnoDB tables in the WordPress database. Your database administrator can verify the account permissions.', 'backups-for-restic' ),
			],
			'database_restore_format'        => [
				'message' => __( 'The SQL dump could not be verified by the database rehearsal.', 'backups-for-restic' ),
				'hint'    => __( 'The job log explains which part of the dump was refused. Stage the snapshot without a database rehearsal to download its SQL files.', 'backups-for-restic' ),
			],
			'database_restore_failed'        => [
				'message' => __( 'The database rehearsal could not finish.', 'backups-for-restic' ),
				'hint'    => __( 'See the job log for the database operation that stopped. You can stage and download the SQL files separately.', 'backups-for-restic' ),
			],
			'database_restore_packet' => [
				'message' => __( 'A row batch of the snapshot is larger than the database server accepts in one statement.', 'backups-for-restic' ),
				'hint'    => __( 'Ask the host to raise max_allowed_packet on the database server. When the plugin refused a row batch before sending it, the job log names the limit that batch needs. For an import by hand, stage the snapshot’s database directory again with the rehearsal switched off and download the SQL files or request a ZIP; the importing client and the database server both need a packet limit large enough for the largest statement.', 'backups-for-restic' ),
			],
			'database_restore_too_large' => [
				'message' => __( 'A statement in the database dump of this backup is larger than the 16 MiB that the plugin’s database import reads.', 'backups-for-restic' ),
				'hint'    => __( 'The backup wrote a large row as a statement of its own; the job log names the table and the size. The import stopped before it sent a statement. Restore this database by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, download the SQL files or request a ZIP, and give the client and the database server a max_allowed_packet at least as large as that statement.', 'backups-for-restic' ),
			],
			'database_restore_packet_limit' => [
				'message' => __( 'A statement of the database dump of this backup is larger than the database server takes in one statement (max_allowed_packet), so the database import stopped and did not send it.', 'backups-for-restic' ),
				'hint'    => __( 'The job log names the table and the max_allowed_packet that the statement needs. Tables that the import created before it are private copies, which the job’s cleanup removes. Ask the host to raise max_allowed_packet on the database server to at least that value, then start the restore again. For an import by hand, stage the snapshot’s database directory again with the rehearsal switched off and download the SQL files or request a ZIP; the importing client and the database server both need a packet limit large enough for the largest statement.', 'backups-for-restic' ),
			],
			'database_restore_duplicate' => [
				'message' => __( 'Two rows of a table in the database dump of this backup have the same value in a unique key, so the database import stopped.', 'backups-for-restic' ),
				'hint'    => __( 'The job log names the table and says whether the backup read it at more than one moment. A table read that way can hold a row twice that was deleted and inserted again with a new key while the backup ran. Restore this database by hand and keep one row of each such pair, as the recovery guide describes for a duplicate key (ERROR 1062): open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP.', 'backups-for-restic' ),
			],
			'database_restore_name' => [
				'message' => __( 'The database dump of this backup has a table or view whose name has a character that does not print as itself, or a dot, a slash or a backslash, so the plugin does not import it.', 'backups-for-restic' ),
				'hint'    => __( 'Such a character, a right-to-left override, an invisible or a control character among them, can make a name read as another one wherever it is shown; a dot, a slash or a backslash, which MySQL accepts in a name, the plugin does not restore either. The job log names the table, escaped. If the site needs that table, restore the database by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP. Otherwise rename the table on the site, or leave it out of the backup in the database settings, so that later backups can be restored here.', 'backups-for-restic' ),
			],
			'database_restore_line_break' => [
				'message' => __( 'A table in the database dump of this backup has a line break in the name of a column, a key or a constraint, so its statements span lines, which the plugin’s database import does not read; the import stopped at that table.', 'backups-for-restic' ),
				'hint'    => __( 'The job log names the table. Restore this database by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP. A dump written by an earlier version of the plugin has a space for the line break in that table’s CREATE statement; the guide says how to import it. Rename the column, key or constraint on the site so that later backups can be restored here.', 'backups-for-restic' ),
			],
			'database_restore_default' => [
				'message' => __( 'A table in the database dump of this backup has a column whose default is an expression that the plugin’s database import does not read, so the import stopped at that table.', 'backups-for-restic' ),
				'hint'    => __( 'The import reads a default that is a value or an expression of the table’s columns, the clock or chance. One that reads the account, the database, the connection or a variable of the session that inserts a row, or takes the next value of a sequence, would give another value in the restore’s session, and the import calls no function outside its list. The job log names the table and the column. Restore this database by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP. Change the column’s default on the site so that later backups can be restored here; a backup names such a table in its warnings when it is taken.', 'backups-for-restic' ),
			],
			'database_restore_notes' => [
				'message' => __( 'The database server does not record notes on this site’s connection, and it did not let the plugin switch them on, so the database import stopped before its next statement.', 'backups-for-restic' ),
				'hint'    => __( 'A note is how the server reports a value that it changed, as a time that a date column drops, and the import refuses such a value. The plugin removes the tables that the import created, and other jobs, backups included, go on meanwhile. Ask the host to let the connection record notes (sql_notes on, in the server’s configuration or its init_connect), then start the restore again; or restore the database by hand with the command-line client, as the recovery guide describes: open the snapshot again, stage its database directory with the rehearsal switched off, and download the SQL files or request a ZIP.', 'backups-for-restic' ),
			],
			'database_restore_busy' => [
				'message' => __( 'The database is busy or the restore connection was interrupted.', 'backups-for-restic' ),
				'hint'    => __( 'The job tried again several times from its saved database progress and operation witness, then stopped. When the database server answers and no other client holds long locks on the site tables, start the rehearsal or the database change again.', 'backups-for-restic' ),
			],
			'database_admin_collision' => [
				'message' => __( 'The current administrator cannot be preserved safely.', 'backups-for-restic' ),
				'hint'    => __( 'Check the administrator’s ID, login, email and local role assignments in both installations. Resolve the conflict before starting a new rehearsal.', 'backups-for-restic' ),
			],
			'database_admin_capabilities' => [
				'message' => __( 'Under the roles of the backup, your account would lack a capability that a database restore needs.', 'backups-for-restic' ),
				'hint'    => __( 'The restore keeps your account with its own roles and capabilities, but the roles themselves come from the backup. Under them your account needs the backup capability, manage_options, edit_users, promote_users and update_core, so that you can still manage the site and finish or undo the restore. Confirm with an administrator account whose role has these capabilities in the backup, or restore the database by hand with the staged SQL files.', 'backups-for-restic' ),
			],
			'database_admin_capabilities_unreadable' => [
				'message' => __( 'Your account’s own record of roles and capabilities on this site cannot be read.', 'backups-for-restic' ),
				'hint'    => __( 'The record (user meta such as wp_capabilities) is missing, stored more than once, longer than 64 KiB or not in the form WordPress writes. WordPress uses the first record if there are several. Repair the record, then review and confirm the database change again.', 'backups-for-restic' ),
			],
			'database_roles_invalid' => [
				'message' => __( 'The user roles of the backup are not stored the way WordPress stores them.', 'backups-for-restic' ),
				'hint'    => __( 'The restore takes the roles from the backup and has to read them to check your account. Restore the database by hand with the staged SQL files, and check the option with the user roles there.', 'backups-for-restic' ),
			],
			'database_roles_too_large' => [
				'message' => __( 'The user roles of the backup are larger than 1 MiB, the most that a database review reads.', 'backups-for-restic' ),
				'hint'    => __( 'The live table exchange is not available for this backup. Restore the database by hand with the staged SQL files.', 'backups-for-restic' ),
			],
			'database_plugins_invalid' => [
				'message' => __( 'The list of active plugins of the backup is not stored the way WordPress stores it, or lacks Backups for restic.', 'backups-for-restic' ),
				'hint'    => __( 'The restore takes the active plugins from the backup and adds Backups for restic to them. Restore the database by hand with the staged SQL files, and check the option active_plugins there.', 'backups-for-restic' ),
			],
			'database_plugins_too_large' => [
				'message' => __( 'The list of active plugins of the backup is larger than 256 KiB, the most that a database review reads, or would be with Backups for restic added to it.', 'backups-for-restic' ),
				'hint'    => __( 'The live table exchange is not available for this backup. Restore the database by hand with the staged SQL files.', 'backups-for-restic' ),
			],
			'database_charset_lossy' => [
				'message' => __( 'The user roles or the list of active plugins of the backup, or your account’s own record of roles and capabilities, hold a character that the character set of the site’s database connection lacks.', 'backups-for-restic' ),
				'hint'    => __( 'WordPress receives each such character on this site as a question mark (DB_CHARSET in wp-config.php sets the character set), so the restore would read the value changed, and the exchange would store the change. Restore the database by hand with the staged SQL files.', 'backups-for-restic' ),
			],
			'database_wordpress_version' => [
				'message' => __( 'The snapshot and destination use different WordPress database versions.', 'backups-for-restic' ),
				'hint'    => __( 'Use a destination with a matching WordPress schema, or import the staged SQL into a separate database and run the WordPress upgrade there.', 'backups-for-restic' ),
			],
			'database_review_required' => [
				'message' => __( 'This restore needs a new verified database rehearsal.', 'backups-for-restic' ),
				'hint'    => __( 'Stage the complete database with the rehearsal option, then review its table plan before applying it.', 'backups-for-restic' ),
			],
			'database_exchange_changed' => [
				'message' => __( 'The reviewed database exchange is no longer available.', 'backups-for-restic' ),
				'hint'    => __( 'Open a new review and check the destination, permissions, administrator account and recovery window.', 'backups-for-restic' ),
			],
			'database_exchange_failed' => [
				'message' => __( 'The database could not complete the reviewed table exchange.', 'backups-for-restic' ),
				'hint'    => __( 'Check the job result and log for the recorded generation and the database operation that stopped. Use the staged SQL files for a manual restore if the server cannot support this exchange.', 'backups-for-restic' ),
			],
			'database_exchange_cleanup' => [
				'message' => __( 'The database restore could not finish its cleanup.', 'backups-for-restic' ),
				'hint'    => __( 'Keep the private job directory, reconnect the original database with its restore permissions, and allow the next heartbeat to retry.', 'backups-for-restic' ),
			],
			'database_exchange_sessions' => [
				'message' => __( 'Other connections to the site database did not end during maintenance in the last of the job\'s attempts, so the table exchange did not start, and the job stopped.', 'backups-for-restic' ),
				'hint'    => __( 'Persistent database connections, long-running WP-CLI processes or another application using the same database account keep connections open. Stop them, then review and confirm the database change again.', 'backups-for-restic' ),
			],
			'database_exchange_lapsed' => [
				'message' => __( 'The request that was to run the table exchange came, and stopped or was held up before the exchange, in the last of the job\'s attempts, so the site left maintenance without it, and the job stopped: no table was exchanged.', 'backups-for-restic' ),
				'hint'    => __( 'See the job\'s log for the cause: the request stopped, or was held up for longer than the maintenance lasts, also before it began the exchange, as on a host that holds up or ends PHP requests (a watchdog, PHP workers that are recycled or too few), or the job\'s record could not be read while the site was in maintenance. Remove the cause, then review and confirm the database change again.', 'backups-for-restic' ),
			],
			'database_exchange_unadmitted' => [
				'message' => __( 'No request that could run the table exchange came in time, so the job stopped: no live table was changed, and the site is up.', 'backups-for-restic' ),
				'hint'    => __( 'Review and confirm the database change again, and keep the Restores tab open in the browser that confirms it until the exchange has run: the exchange runs only in a request that loads Backups for restic alone, and the next tick of that tab is one. Or run "wp backups-for-restic tick --until-idle" at a terminal, and "wp backups-for-restic tick" again when it says so. The WP-Cron request that the plugin sends to the site itself runs it too where it arrives; where the one that the plugin sent for the exchange did not, the plugin counts on none until one of its own arrives again.', 'backups-for-restic' ),
			],
			'performance_schema' => [
				'message' => __( 'The database server does not list every connection, so the table exchange cannot tell whether earlier requests have ended.', 'backups-for-restic' ),
				'hint'    => __( 'The live table exchange needs MySQL 8.0.22 or later with the Performance Schema enabled and enough Performance Schema thread instances for every connection (performance_schema_max_thread_instances), and a database account with the PROCESS privilege. Otherwise use the manual SQL restore procedure.', 'backups-for-restic' ),
			],
			'database_exchange_foreign' => [
				'message' => __( 'A database restore keeps private tables on another database server or in another database.', 'backups-for-restic' ),
				'hint'    => __( 'Backups go on. Before another database restore, discard the binding of that restore under “Private tables on another database server” on the Restores tab, or run "wp backups-for-restic database-discard" with the ID of that restore job: both show the database, the server UUID and the table names, and confirming forgets the binding without dropping anything. Drop those tables by hand only where you can verify them.', 'backups-for-restic' ),
			],
			'database_binding_missing' => [
				'message' => __( 'No finished database restore holds a binding with this job ID.', 'backups-for-restic' ),
				'hint'    => __( 'Check the job ID in the job history.', 'backups-for-restic' ),
			],
			'database_binding_verified' => [
				'message' => __( 'The private tables of this database restore are in the connected database, so its binding is not discarded.', 'backups-for-restic' ),
				'hint'    => __( 'The heartbeat removes them when their recovery window ends.', 'backups-for-restic' ),
			],
			'database_binding_discarded' => [
				'message' => __( 'The binding of this database restore was discarded already.', 'backups-for-restic' ),
				/* translators: %d: number of days. */
				'hint'    => sprintf( __( 'Nothing is left to discard. For %d days after the discard, or until they are marked as taken care of, the Restores tab lists its private tables under “Discarded bindings”, and "wp backups-for-restic database-discarded" prints them.', 'backups-for-restic' ), JobStore::DISCARD_LISTED_DAYS ),
			],
			'database_binding_busy' => [
				'message' => __( 'The database restore that holds this binding, or an undo of it, has not ended yet.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was discarded. Wait until it has ended, then open the review of the discard again.', 'backups-for-restic' ),
			],
			'database_binding_unverified' => [
				'message' => __( 'The database server that this site uses does not say which server it is, so the plugin cannot tell whether it holds the private tables of this database restore.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was discarded. MySQL names itself with its server UUID (the variable server_uuid); a server or proxy that reports none cannot be told apart from the server that holds the tables. Connect the site to a server that reports its UUID, then open the review of the discard again.', 'backups-for-restic' ),
			],
			'database_binding_unreadable' => [
				'message' => __( 'The record of the private tables of this database restore cannot be read, so the plugin cannot name them.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was discarded. The document of that database restore job in the private working directory was changed or damaged outside the plugin, so the plugin can neither remove its private tables nor discard their binding. Once the heartbeat has found this, backups and other jobs go on, but no other database restore can start and the plugin cannot be deleted while that job is there. If you have an unchanged copy of that document, put it back: the heartbeat then removes the tables itself. Otherwise the warning of that job says how to find its private tables, by their names, which begin with _bfr_r_ or bfr_r_ and the restore\'s token: a database administrator drops by hand only those that they have verified to be this restore\'s, and then moves the job\'s folder, which has its ID as its name, out of jobs/ in the private working directory and keeps that copy.', 'backups-for-restic' ),
			],
			'database_cleanup_unreadable' => [
				'message' => __( 'The record of the cleanup of the private tables of this database restore cannot be read or no longer matches those tables, so the plugin can neither remove them nor discard their binding.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was changed. The document of that database restore job in the private working directory was changed outside the plugin, or its witness, the table whose name ends in _p, _a or _u, was converted to another engine. Once the heartbeat has found this, backups and other jobs go on, but no other database restore can start and the plugin cannot be deleted while that job is there. If you have an unchanged copy of that document, put it back, or convert the witness back to InnoDB: the heartbeat then goes on removing the tables itself. Otherwise the warnings of the job name its private tables: a database administrator drops by hand only those that exist and that they have verified to be this restore\'s, and then moves the job\'s folder, which has its ID as its name, out of jobs/ in the private working directory and keeps that copy.', 'backups-for-restic' ),
			],
			'database_tables_left' => [
				'message' => __( 'Private tables that the cleanup of a database restore left are still in the database, and the plugin cannot prove them to be its copies.', 'backups-for-restic' ),
				'hint'    => __( 'They carry the token of its private tables, are tables that its saved exchange plan names, or were rebuilt after the exchange, and the plugin does not drop them. “Private tables left by a cleanup” on the Restores tab and "wp backups-for-restic database-left" list them, and the warnings of that job say why. Drop by hand only those that you have verified to be this restore\'s copies. The plugin lets their names go once the heartbeat sees them gone from the database that held them, or once you mark them as taken care of, which is needed also after they were dropped where the site\'s database account may not see them.', 'backups-for-restic' ),
			],
			'database_binding_unasked' => [
				'message' => __( 'The plugin could not ask the database server whether it holds the private tables of an earlier database restore, so no database restore can start now.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was changed. Those tables may be on this server, so the plugin starts no database restore until it can ask. Review the restore again once the database server answers.', 'backups-for-restic' ),
			],
			'database_discard_changed' => [
				'message' => __( 'The binding of this database restore is no longer as its review showed it, so it was not discarded.', 'backups-for-restic' ),
				'hint'    => __( 'The job, the database that the site uses or the undo window changed after the review, or the confirmation does not name this review. Open the review of the discard again and check what it names now.', 'backups-for-restic' ),
			],
			'database_discard_failed' => [
				'message' => __( 'The plugin could not ask the database server whether it holds the private tables of this database restore.', 'backups-for-restic' ),
				'hint'    => __( 'Nothing was discarded: the binding stays, and so do its private tables, wherever they are, and no other database restore can start while it is there. The log of that database restore job names the database error, unless the log has reached its size limit of 1 MiB and records nothing more: “Show the log of this job” beside the review of the discard opens it, and so does "wp backups-for-restic logs" with the ID of the job; "wp backups-for-restic database-discard" with that ID prints the error itself in any case. Once the site reaches its database server again, open the review of the discard again.', 'backups-for-restic' ),
			],
			'database_discard_storage' => [
				'message' => __( 'The plugin could not read or write the jobs in its private working directory.', 'backups-for-restic' ),
				'hint'    => __( 'Check the free disk space and the working directory on the Environment tab, then try again. The lists under “Private tables on another database server” and “Private tables left by a cleanup” on the Restores tab, "wp backups-for-restic database-discarded" and "wp backups-for-restic database-left" show what is recorded.', 'backups-for-restic' ),
			],
			'database_discarded_missing' => [
				'message' => __( 'This database restore lists no private tables of a discarded binding.', 'backups-for-restic' ),
				/* translators: %d: number of days. */
				'hint'    => sprintf( __( 'Its tables were marked as taken care of already, %d days have passed since the discard, or its binding was not discarded.', 'backups-for-restic' ), JobStore::DISCARD_LISTED_DAYS ),
			],
			'database_left_missing' => [
				'message' => __( 'This database restore lists no private tables that its cleanup left.', 'backups-for-restic' ),
				'hint'    => __( 'Its tables were marked as taken care of already, the heartbeat found them gone from the database that held them, or its cleanup left none.', 'backups-for-restic' ),
			],
			'database_left_changed' => [
				'message' => __( 'The private tables that this database restore lists are no longer those that were shown, so nothing was marked.', 'backups-for-restic' ),
				'hint'    => __( 'Its cleanup named more tables after they were listed, the database or the server that holds them changed, or the mark named no digest of the list, as a script or a page from before an update may send it. Check the tables as they are listed now, then mark them again: the Restores tab reads the list again by itself, and "wp backups-for-restic database-left" prints it with its new digest.', 'backups-for-restic' ),
			],
			'database_discard_unexpected' => [
				'message' => __( 'An unexpected error stopped the review or the discard of this binding, so the binding was not discarded.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin recorded nothing about this error. Open the review of the discard again; if the error comes back, "wp backups-for-restic database-discard" with the ID of the database restore job prints its details. Please report it.', 'backups-for-restic' ),
			],
			'database_discarded_busy' => [
				'message' => __( 'Another request is working on the jobs of the plugin right now, so the tables were not marked as taken care of.', 'backups-for-restic' ),
				'hint'    => __( 'Try again in a moment.', 'backups-for-restic' ),
			],
			'database_discard_busy' => [
				'message' => __( 'Another request is working on the jobs of the plugin right now, so the binding was not discarded.', 'backups-for-restic' ),
				'hint'    => __( 'The review is still valid: confirm it again in a moment.', 'backups-for-restic' ),
			],
			'database_exchange_rebuilt' => [
				'message' => __( 'A private table kept for the database undo was rebuilt and has a new physical identity.', 'backups-for-restic' ),
				'hint'    => __( 'OPTIMIZE TABLE, ALTER TABLE … FORCE and TRUNCATE TABLE renumber a table, so the undo cannot prove that it is the original generation. Restore from a snapshot instead; the job lists the tables to check and drop by hand.', 'backups-for-restic' ),
			],
			'database_dump_failed'           => [
				'message' => __( 'The database could not be read.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job contains the database error.', 'backups-for-restic' ),
			],
			'database_dump_unstable'         => [
				'message' => __( 'A database table kept changing its structure while it was backed up.', 'backups-for-restic' ),
				'hint'    => __( 'Plugin or theme updates may have been changing the table. Run the backup again once they are done; the log of the job names the table.', 'backups-for-restic' ),
			],
			'database_dump_row_memory'       => [
				'message' => __( 'A database row is too large for the PHP memory limit of this site.', 'backups-for-restic' ),
				'hint'    => __( 'Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT), or leave out the table that the log of the job names in the database settings of the backup.', 'backups-for-restic' ),
			],
			'database_dump_locked'           => [
				'message' => __( 'A database table stayed locked by another connection while it was backed up.', 'backups-for-restic' ),
				'hint'    => __( 'Another program held the table through several tries of the backup, for example with LOCK TABLES or a long ALTER TABLE. Run the backup again once it is done; the log of the job names the table.', 'backups-for-restic' ),
			],
			'database_dump_session'          => [
				'message' => __( 'The database connection does not keep the settings the backup needs to read the database exactly.', 'backups-for-restic' ),
				'hint'    => __( 'A database drop-in (wp-content/db.php) sends statements to different connections, and the backup could not open a connection of its own with the settings in wp-config.php. Check the drop-in and the database settings.', 'backups-for-restic' ),
			],
			'job_conflict'                   => [
				'message' => __( 'Another backup job is still running.', 'backups-for-restic' ),
				'hint'    => __( 'Wait for it to finish or cancel it.', 'backups-for-restic' ),
			],
			'job_unreadable'                 => [
				'message' => __( 'A stored job cannot be read by this version of the plugin.', 'backups-for-restic' ),
				'hint'    => __( 'A newer version of the plugin may have written it: install that version. If no version reads it, its document is damaged: once the job cannot be running any more, move its folder, which has the job\'s ID as its name, out of jobs/ in the private working directory and keep that copy.', 'backups-for-restic' ) . ' ' . self::stored_job_hold(),
			],
			'job_inaccessible'               => [
				'message' => __( 'The PHP user cannot open a stored job in the private working directory.', 'backups-for-restic' ),
				'hint'    => self::inaccessible_hint(),
			],
			'configuration'                  => [
				'message' => __( 'The backup is not configured completely.', 'backups-for-restic' ),
				'hint'    => __( 'Finish the setup wizard or check the settings.', 'backups-for-restic' ),
			],
			'exclude_too_broad'              => [
				'message' => __( 'The backup stopped: an exclude pattern would leave out a folder of the backup, or everything in it.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names the pattern and the folder. A pattern may leave out files and folders inside the WordPress, content and uploads folders and the additional directories, but not one of these folders, nor everything in one. Remove the pattern or make it narrower under "What to back up" in the settings; if the settings do not list it, a plugin or theme adds it with the filter backups_for_restic_backup_excludes.', 'backups-for-restic' ),
			],
			'constant_invalid'               => [
				'message' => __( 'A constant in wp-config.php is not valid.', 'backups-for-restic' ),
				'hint'    => __( 'The Environment tab names it and says what is wrong with it. Correct or remove it in wp-config.php. Until then a job that needs the repository is refused, a scheduled one stops at its first step, and the recovery kit is not shown, as the plugin takes the setting neither from the constant nor from the settings page.', 'backups-for-restic' ),
			],
			'setup_incomplete'               => [
				'message' => __( 'The setup is not finished yet.', 'backups-for-restic' ),
				'hint'    => __( 'Finish the setup wizard and confirm that you stored the recovery kit. Backups, restores and maintenance start after that.', 'backups-for-restic' ),
			],
			default                          => [
				'message' => __( 'An unexpected error stopped the job.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job has the details. Please report it if it happens again.', 'backups-for-restic' ),
			],
		};
	}

	/**
	 * Texts of a code for the kind of job that ended with it, where the general texts would name
	 * the backup or an action that this job does not have: a restore or repository maintenance
	 * that is "not configured completely" as a backup, a prune that "the next backup" tries
	 * again, a restore that "started over", a backup that is told to restore "the snapshot", a
	 * job that is "creating a new" repository, an undo whose reverts "can be undone", the review
	 * of an undo with "a smaller selection".
	 *
	 * @param string $code Error code.
	 * @param string $type Kind of the job (kind()), not empty.
	 * @return array{message: string, hint: string}|null Texts, or null where the general ones apply.
	 */
	private static function kind_error( string $code, string $type ): ?array {
		$backup      = 'backup' === $type;
		$undo        = in_array( $type, [ 'undo', 'undo_review' ], true );
		$maintenance = in_array( $type, [ 'forget', 'prune', 'check' ], true );
		return match ( true ) {
			'configuration' === $code && ! $backup => [
				'message' => __( 'A setting or a value that this job needs is missing or not valid.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names which. If it is a setting, finish the setup wizard or correct the setting before you try again.', 'backups-for-restic' ),
			],
			// Repository maintenance has the preflight of a backup: disk space, memory, the private directory.
			'environment' === $code && $maintenance => [
				'message' => __( 'This server cannot run this job right now.', 'backups-for-restic' ),
				'hint'    => __( 'The checks on the Environment tab show what is missing.', 'backups-for-restic' ),
			],
			'environment' === $code && ! $backup => [
				'message' => __( 'This job could not store or read its working data.', 'backups-for-restic' ),
				'hint'    => __( 'The log of the job names what failed, for example a file in the plugin\'s private working directory or the site\'s database. Check the free disk space and the working directory on the Environment tab before you try again.', 'backups-for-restic' ),
			],
			'upload_rejected' === $code && ! $backup => [
				'message' => __( 'The server rejected an upload because its content did not match its name.', 'backups-for-restic' ),
				'hint'    => __( 'This usually means a network device changed the data. Start the job again.', 'backups-for-restic' ),
			],
			// Only the setup creates a repository; a job's upload that the server refuses meets one.
			'repository_exists' === $code => [
				'message' => __( 'The repository server refused to store data of this job.', 'backups-for-restic' ),
				'hint'    => __( 'It answered as if the data were there already in another form, or as if this account may not write it. Check that the REST user may write to the repository, then start the job again.', 'backups-for-restic' ),
			],
			'decompression_limit' === $code && 'restore' !== $type => [
				'message' => __( 'A repository object is too large for PHP to decompress safely.', 'backups-for-restic' ),
				'hint'    => __( 'For a trusted repository, ask your host to increase the PHP memory limit. You can also use restic on another computer to verify the repository.', 'backups-for-restic' ),
			],
			// A restore takes up its work again from its checkpoint; it never starts over.
			'repository_changed' === $code && 'restore' === $type => [
				'message' => __( 'The lock of this restore on the repository did not hold.', 'backups-for-restic' ),
				'hint'    => __( 'The restore took up its work again three times, then stopped and kept no files. Another program removed its lock, or the restore was paused for more than 25 minutes. If other computers use this repository, let them work at a time when no job of this site is running, and make sure the jobs of this site are not paused for long. Then start the restore again.', 'backups-for-restic' ),
			],
			'file_writes_refused' === $code && 'undo' === $type => [
				'message' => __( 'The site no longer allows these file changes, or the administrator who confirmed them may no longer make them.', 'backups-for-restic' ),
				'hint'    => __( 'Check that WordPress allows file modifications and that the administrator who confirmed the undo can still manage backups and update WordPress. What the undo reverted stays reverted. Preview the undo again on the Restores tab while the recovery window lasts to revert the rest.', 'backups-for-restic' ),
			],
			'maintenance_opcache' === $code && 'undo' === $type => [
				'message' => __( 'OPcache did not let the plugin clear its cached copy of the WordPress maintenance file.', 'backups-for-restic' ),
				'hint'    => __( 'The PHP setting opcache.restrict_api leaves this site out. With opcache.validate_timestamps off, or with opcache.revalidate_freq above four seconds, the server could keep serving the site from an earlier maintenance file while files change. Add the WordPress directory to opcache.restrict_api, or turn timestamp checks on with a short interval, then preview the undo again. What the undo reverted stays reverted.', 'backups-for-restic' ),
			],
			// The apply checks every reviewed change again before its first one.
			'file_folder_changing' === $code && 'apply' === $type => [
				'message' => __( 'A folder kept changing while the apply checked the reviewed changes again.', 'backups-for-restic' ),
				'hint'    => __( 'Before it changes a file, the apply checks every reviewed change again. For a folder with more than 2,048 names it needs one reading of all of them during which the folder does not change. It began five times, and each time the folder changed before the reading was complete. The log of the job names the folder. Nothing on the live site was changed. Pause what writes into the folder, then open a new preview and confirm it again.', 'backups-for-restic' ),
			],
			'file_staging_gone' === $code && $undo => [
				'message' => __( 'The staged files of this restore are no longer available.', 'backups-for-restic' ),
				'hint'    => __( 'The undo needs them to check what the apply installed. The plugin keeps them while the recovery window lasts, so they were deleted or changed outside the plugin, or the record of their restore can no longer be read. Without them this apply cannot be undone.', 'backups-for-restic' ),
			],
			'file_plan_too_large' === $code && 'undo_review' === $type => [
				'message' => __( 'Online review supports up to one million selected entries and up to one million names in each folder.', 'backups-for-restic' ),
				'hint'    => __( 'The review of an undo covers every entry that its apply changed, so it cannot be made smaller. It can run once no folder that holds these entries has more than one million names.', 'backups-for-restic' ),
			],
			default => null,
		};
	}

	/**
	 * Texts of a failed database undo where they differ from those of a restore: the undo brings
	 * the earlier database back, which exists only in the tables that the plugin keeps under
	 * private names until the undo window ends, so the staged SQL files are no way back to it.
	 *
	 * @param string $code Error code.
	 * @return array{message: string, hint: string}|null Texts, or null where the restore's apply.
	 */
	private static function database_undo_error( string $code ): ?array {
		$retained = __( 'Until the undo window ends, a database administrator can recover the earlier tables, which the plugin keeps under private names.', 'backups-for-restic' );
		return match ( $code ) {
			'database_exchange_failed' => [
				'message' => __( 'The database could not complete the reviewed table exchange.', 'backups-for-restic' ),
				'hint'    => __( 'Check the job result and log for the recorded generation and the database operation that stopped.', 'backups-for-restic' ) . ' ' . $retained,
			],
			'performance_schema' => [
				'message' => __( 'The database server does not list every connection, so the table exchange cannot tell whether earlier requests have ended.', 'backups-for-restic' ),
				'hint'    => __( 'The live table exchange needs MySQL 8.0.22 or later with the Performance Schema enabled and enough Performance Schema thread instances for every connection (performance_schema_max_thread_instances), and a database account with the PROCESS privilege.', 'backups-for-restic' ) . ' ' . $retained,
			],
			'database_admin_collision' => [
				'message' => __( 'The current administrator cannot be preserved safely.', 'backups-for-restic' ),
				'hint'    => __( 'Check the administrator’s ID, login, email and local role assignments on this site and in the earlier database that the undo brings back. Resolve the conflict, then review and confirm the undo again.', 'backups-for-restic' ) . ' ' . $retained,
			],
			'database_exchange_foreign' => [
				'message' => __( 'The earlier tables that this undo brings back are on another database server or in another database.', 'backups-for-restic' ),
				'hint'    => __( 'Connect the site to the database that holds them again, then review and confirm the undo. Discarding the binding on the Restores tab, or with "wp backups-for-restic database-discard", forgets those tables, and the undo with them.', 'backups-for-restic' ),
			],
			'database_admin_capabilities' => [
				'message' => __( 'Under the roles of the earlier database, which the undo brings back, your account would lack a capability that a database restore needs.', 'backups-for-restic' ),
				'hint'    => __( 'The undo keeps your account with its own roles and capabilities, but the roles themselves come from the earlier database. Give your account on this site a role that the earlier database also has, with the backup capability, manage_options, edit_users, promote_users and update_core, for example Administrator, or confirm with such an account.', 'backups-for-restic' ) . ' ' . $retained,
			],
			'database_roles_invalid' => [
				'message' => __( 'The user roles of the earlier database, which the undo brings back, are not stored the way WordPress stores them.', 'backups-for-restic' ),
				'hint'    => $retained,
			],
			'database_roles_too_large' => [
				'message' => __( 'The user roles of the earlier database are larger than 1 MiB, the most that a database review reads.', 'backups-for-restic' ),
				'hint'    => $retained,
			],
			'database_plugins_invalid' => [
				'message' => __( 'The list of active plugins of the earlier database is not stored the way WordPress stores it, or lacks Backups for restic.', 'backups-for-restic' ),
				'hint'    => $retained,
			],
			'database_plugins_too_large' => [
				'message' => __( 'The list of active plugins of the earlier database is larger than 256 KiB, the most that a database review reads, or would be with Backups for restic added to it.', 'backups-for-restic' ),
				'hint'    => $retained,
			],
			'database_charset_lossy' => [
				'message' => __( 'The user roles or the list of active plugins of the earlier database, which the undo brings back, or your account’s own record of roles and capabilities, hold a character that the character set of the site’s database connection lacks.', 'backups-for-restic' ),
				'hint'    => __( 'WordPress receives each such character on this site as a question mark (DB_CHARSET in wp-config.php sets the character set), so the undo would read the value changed, and the exchange would store the change.', 'backups-for-restic' ) . ' ' . $retained,
			],
			default => null,
		};
	}

	/**
	 * Why an undo reverts or keeps an entry. A reason from the site's file policy, which an
	 * entry can also be kept for, has the general text.
	 *
	 * @param string $code Reason code of an undo review or result.
	 * @return string Text.
	 */
	public static function undo_reason( string $code ): string {
		return match ( $code ) {
			'undo_journal'         => __( 'still as the apply left it', 'backups-for-restic' ),
			'installed_content'    => __( 'another copy with the content and attributes that the apply installed', 'backups-for-restic' ),
			'not_applied'          => __( 'the apply did not change this entry', 'backups-for-restic' ),
			'already_undone'       => __( 'already undone', 'backups-for-restic' ),
			'removed_since_apply'  => __( 'removed after the apply', 'backups-for-restic' ),
			'changed_since_apply'  => __( 'changed after the apply', 'backups-for-restic' ),
			'deleted_since_apply'  => __( 'deleted after the apply', 'backups-for-restic' ),
			'parent_changed'       => __( 'the folder that holds it was replaced or moved after the apply', 'backups-for-restic' ),
			'new_children'         => __( 'the folder holds entries that the undo keeps', 'backups-for-restic' ),
			'destination_changed'  => __( 'the site now maps the snapshot path to another live path', 'backups-for-restic' ),
			'destination_changing' => __( 'the folder that holds it kept changing while the review read its names', 'backups-for-restic' ),
			'original_unavailable' => __( 'the saved original copy is damaged', 'backups-for-restic' ),
			default                => __( 'the site\'s file policy does not permit this change now', 'backups-for-restic' ),
		};
	}

	/**
	 * What a discard of a database restore binding leaves as it is (DatabaseChanges::DISCARD_KEPT).
	 *
	 * @param string $code What stays.
	 * @return string Text.
	 */
	public static function discard_kept( string $code ): string {
		return match ( $code ) {
			'live_database'  => __( 'The database that this site uses now: the discard changes none of its tables.', 'backups-for-restic' ),
			'private_tables' => __( 'The private tables, wherever they are: the plugin drops none of them, now or later.', 'backups-for-restic' ),
			/* translators: %d: number of days. */
			'job_record'     => sprintf( __( 'The database restore job and its log, which record the discard, who confirmed it and these table names. For %d days after the discard, or until you mark the tables as taken care of, the job history keeps them, and the Restores tab and "wp backups-for-restic database-discarded" list these table names.', 'backups-for-restic' ), JobStore::DISCARD_LISTED_DAYS ),
			default          => $code,
		};
	}

	/**
	 * Message and hint for a code of a request: of a read of snapshots (Restore\SnapshotBrowser),
	 * and of every other REST answer that has no text of its own. A locked or unreachable
	 * repository, and a server whose answer to a range did not show that it holds the range,
	 * say what to do about the request, which nothing tries again; a folder listing that does not
	 * fit into PHP's memory is named in the message, as a request has no log; every other code
	 * is a job error.
	 *
	 * @param string $code Error code.
	 * @param string $tree ID of the folder listing that did not fit (tree_memory), or ''.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function snapshot_error( string $code, string $tree = '' ): array {
		return match ( $code ) {
			'invalid_snapshot_id'     => [
				'message' => __( 'This is not a snapshot ID.', 'backups-for-restic' ),
				'hint'    => __( 'A snapshot ID has 64 characters: the digits 0 to 9 and the letters a to f. The command line also takes its first 8 or more characters if only one snapshot starts with them.', 'backups-for-restic' ),
			],
			'invalid_snapshot_path'   => [
				'message' => __( 'This is not a path inside a snapshot.', 'backups-for-restic' ),
				'hint'    => __( 'A path starts with a slash and names one directory after the other, without "." and "..".', 'backups-for-restic' ),
			],
			'invalid_snapshot_query'  => [
				'message' => __( 'The request for snapshots has a value that is not allowed.', 'backups-for-restic' ),
				'hint'    => __( 'The scope is "site" or "repository". Offset and limit are whole numbers, and the limit is at least 1.', 'backups-for-restic' ),
			],
			'snapshot_not_found'      => [
				'message' => __( 'The repository has no snapshot with this ID.', 'backups-for-restic' ),
				'hint'    => __( 'It may have been removed since the list was loaded. Load the list of snapshots again.', 'backups-for-restic' ),
			],
			'snapshot_path_not_found' => [
				'message' => __( 'The snapshot has no directory with this path.', 'backups-for-restic' ),
				'hint'    => __( 'The path does not exist in this snapshot, or it is a file or a link. Links are not followed.', 'backups-for-restic' ),
			],
			// A request is not tried again, as a job is: these say what to do about this one.
			'repository_locked'       => [
				'message' => __( 'The repository is locked at the moment.', 'backups-for-restic' ),
				'hint'    => __( 'Another program or a job of this site holds a lock on it, for example a cleanup. Try again when it has finished; a stale lock expires 30 minutes after it was last refreshed.', 'backups-for-restic' ),
			],
			'repository_unreachable'  => [
				'message' => __( 'The repository server could not be reached.', 'backups-for-restic' ),
				'hint'    => __( 'Check the URL and whether your host allows outgoing HTTPS connections to the server and its port, then try again.', 'backups-for-restic' ),
			],
			'tree_memory'             => [
				'message' => '' === $tree
					? __( 'PHP has too little memory left to read the listing of a folder on this path.', 'backups-for-restic' )
					/* translators: %s: ID of a folder listing in the repository, 64 hexadecimal digits. */
					: sprintf( __( 'PHP has too little memory left to read the listing of a folder on this path, the listing %s.', 'backups-for-restic' ), $tree ),
				'hint'    => __( 'A folder\'s listing is read whole. Its entries take about 1.5 KiB of PHP\'s memory each, and downloading and decrypting the listing takes about three times its size for a moment, so a folder of 50,000 files needs about 80 MiB. WordPress, the other plugins and the repository index share PHP\'s memory limit. Raise the memory limit for WordPress (WP_MAX_MEMORY_LIMIT) or ask your host to increase memory_limit, then try again. You can also use restic on another computer.', 'backups-for-restic' ),
			],
			'range_unverified'        => [
				'message' => __( 'The repository server did not show that it sent the part of a file that was asked for.', 'backups-for-restic' ),
				'hint'    => __( 'The plugin reads the files of the repository in parts. The server answered such a request with the whole file, or with a part that it did not name in a Content-Range header, as HTTP requires. rest-server and rclone serve restic answer as required, a proxy or a web server in front of the repository may not. Let the proxy pass range requests and their answers through unchanged, or connect to the repository server directly, then try again.', 'backups-for-restic' ),
			],
			default                   => self::job_error( $code ),
		};
	}

	/**
	 * Label and description of a Doctor result.
	 *
	 * @param Check $check Result.
	 * @return array{label: string, description: string} Texts.
	 */
	public static function check( Check $check ): array {
		$bytes = is_int( $check->values['bytes'] ?? null ) ? size_format( $check->values['bytes'] ) : '';
		return match ( $check->id . '/' . $check->code ) {
			'extensions/present'                         => self::pair( __( 'Required PHP extensions are present', 'backups-for-restic' ), '' ),
			'extensions/missing'                         => self::pair(
				__( 'Required PHP extensions are missing', 'backups-for-restic' ),
				/* translators: %s: comma-separated list of PHP extensions. */
				sprintf( __( 'Ask your host to enable: %s.', 'backups-for-restic' ), (string) ( $check->values['extensions'] ?? '' ) )
			),
			'memory_limit/enough'                        => self::pair( __( 'The PHP memory limit is sufficient', 'backups-for-restic' ), '' ),
			'memory_limit/low'                           => self::pair(
				__( 'The PHP memory limit is low', 'backups-for-restic' ),
				/* translators: %s: memory size such as 96 MB. */
				sprintf( __( 'Backups work with %s, but 128 MB or more is safer.', 'backups-for-restic' ), $bytes )
			),
			'memory_limit/too_low'                       => self::pair(
				__( 'The PHP memory limit is too low for backups', 'backups-for-restic' ),
				/* translators: %s: memory size such as 64 MB. */
				sprintf( __( 'The limit is %s; at least 96 MB are needed. Your host can raise memory_limit.', 'backups-for-restic' ), $bytes )
			),
			'time_limit/enough'                          => self::pair( __( 'The PHP time limit is sufficient', 'backups-for-restic' ), '' ),
			'time_limit/short'                           => self::pair(
				__( 'The PHP time limit is short', 'backups-for-restic' ),
				__( 'Backups still work, in more and shorter steps.', 'backups-for-restic' )
			),
			'disk_space/unknown', 'disk_space/enough'    => self::pair( __( 'There is enough free disk space', 'backups-for-restic' ), '' ),
			'disk_space/low'                             => self::pair(
				__( 'Free disk space is low', 'backups-for-restic' ),
				/* translators: %s: size such as 200 MB. */
				sprintf( __( 'Only %s are free for caches and uploads in progress.', 'backups-for-restic' ), $bytes )
			),
			'disk_space/too_low'                         => self::pair(
				__( 'Not enough free disk space for backups', 'backups-for-restic' ),
				/* translators: %s: size such as 50 MB. */
				sprintf( __( 'Only %s are free; at least 128 MB are needed.', 'backups-for-restic' ), $bytes )
			),
			'private_directory/unavailable'              => self::pair(
				__( 'The private working directory could not be initialized', 'backups-for-restic' ),
				__( 'Set BACKUPS_FOR_RESTIC_PRIVATE_DIR in wp-config.php to a dedicated, writable directory outside the web root. Use an empty directory for a new installation.', 'backups-for-restic' )
			),
			'private_directory/exposed'                  => self::pair(
				__( 'The working directory can be read from the web', 'backups-for-restic' ),
				__( 'Your web server ignores the protection files. Backups stay disabled until BACKUPS_FOR_RESTIC_PRIVATE_DIR in wp-config.php points to a directory outside the web root.', 'backups-for-restic' )
			),
			'private_directory/outside_web_root'         => self::pair( __( 'The working directory is outside the web root', 'backups-for-restic' ), '' ),
			'private_directory/unverified'               => self::pair(
				__( 'The protection of the working directory could not be verified', 'backups-for-restic' ),
				__( 'The site could not request its own address, or a refusal it got could not be confirmed: the same check did not get the plugin\'s own stylesheet back, so a firewall, a CDN or another site may have answered. Restores are refused until protection is verified. Consider a directory outside the web root via BACKUPS_FOR_RESTIC_PRIVATE_DIR.', 'backups-for-restic' )
			),
			'private_directory/protected_inside_web_root' => self::pair(
				__( 'The working directory is protected', 'backups-for-restic' ),
				__( 'It lies inside the web root. A directory outside the web root, set with BACKUPS_FOR_RESTIC_PRIVATE_DIR in wp-config.php, is safer still.', 'backups-for-restic' )
			),
			'secrets/undecryptable'                      => self::pair(
				__( 'The stored passwords cannot be decrypted', 'backups-for-restic' ),
				__( 'The security keys in wp-config.php probably changed. Enter the passwords again.', 'backups-for-restic' )
			),
			'secrets/salts_missing'                      => self::pair(
				__( 'Not all security keys are set in wp-config.php', 'backups-for-restic' ),
				__( 'Without them, a copy of the database is enough to read the stored passwords. Add all eight keys and salts to wp-config.php.', 'backups-for-restic' )
			),
			'secrets/protected'                          => self::pair( __( 'The stored passwords are encrypted', 'backups-for-restic' ), '' ),
			'constants/invalid'                          => self::pair(
				__( 'A constant in wp-config.php is not valid', 'backups-for-restic' ),
				/* translators: %s: one or more sentences such as "BACKUPS_FOR_RESTIC_REPOSITORY_URL is too long." */
				sprintf( __( '%s Correct or remove it in wp-config.php. Until then a job that needs the repository is refused, a scheduled one stops at its first step, and the recovery kit is not shown, as the plugin takes the setting neither from the constant nor from the settings page.', 'backups-for-restic' ), self::invalid_constants( $check->values ) )
			),
			'constants/valid'                            => self::pair( __( 'The constants in wp-config.php are valid', 'backups-for-restic' ), '' ),
			'cron/loopback_blocked'                      => self::pair(
				__( 'The site cannot call itself', 'backups-for-restic' ),
				__( 'Backups then advance only on visits. Set up a cron job in your hosting control panel that requests wp-cron.php every few minutes.', 'backups-for-restic' )
			),
			'cron/wp_cron_disabled'                      => self::pair(
				__( 'WP-Cron is disabled', 'backups-for-restic' ),
				__( 'Make sure a cron job of your host requests wp-cron.php every few minutes.', 'backups-for-restic' )
			),
			'cron/loopback_works'                        => self::pair( __( 'Background processing works', 'backups-for-restic' ), '' ),
			'zstd/needed'                                => self::pair(
				__( 'The zstd PHP extension is missing', 'backups-for-restic' ),
				__( 'This repository uses compression, which the plugin can only read with zstd.', 'backups-for-restic' )
			),
			'jit/enabled'                                => self::pair(
				__( 'The JIT compiler of PHP is switched on', 'backups-for-restic' ),
				__( 'With it, PHP has crashed in the middle of backups. If jobs take long or stop for no visible reason, ask your host to set opcache.jit=disable for this site.', 'backups-for-restic' )
			),
			'jit/off'                                    => self::pair( __( 'The JIT compiler of PHP is off', 'backups-for-restic' ), '' ),
			'repository_server/unreachable'              => self::pair(
				__( 'The repository server did not answer', 'backups-for-restic' ),
				__( 'Jobs try again by themselves. If this stays, ask your host whether outgoing HTTPS connections to the server and its port are allowed.', 'backups-for-restic' )
			),
			'repository_server/reached'                  => self::pair( __( 'The repository server answers', 'backups-for-restic' ), '' ),
			'repository_server/not_tested'               => self::pair( __( 'The repository server was not tested yet', 'backups-for-restic' ), '' ),
			'database_server/supported'                  => self::pair(
				__( 'The database server is supported', 'backups-for-restic' ),
				/* translators: %s: version of the database server as the server reports it, such as 8.0.46 or 10.11.6-MariaDB. */
				sprintf( __( 'It reports version %s.', 'backups-for-restic' ), self::server( $check ) )
			),
			'database_server/dump_only'                  => self::pair(
				__( 'The database server is older than MySQL 8.0 and MariaDB 10.6', 'backups-for-restic' ),
				/* translators: %s: version of the database server as the server reports it, such as 5.7.44-log. */
				sprintf( __( 'It reports version %s. Backups go on and keep the database as plain SQL files, which the command-line client imports as the recovery guide describes; the database dump is tested on this release. A database rehearsal and a table exchange need MySQL 8.0 or MariaDB 10.6 or later, and the table exchange needs MySQL 8.0.22 or later.', 'backups-for-restic' ), self::server( $check ) )
			),
			'database_server/untested'                   => self::pair(
				__( 'The database server is older than MySQL 8.0 and MariaDB 10.6', 'backups-for-restic' ),
				/* translators: %s: version of the database server as the server reports it, such as 5.6.51-log or 10.5.29-MariaDB. */
				sprintf( __( 'It reports version %s. Backups go on and keep the database as plain SQL files, which the command-line client imports as the recovery guide describes, but the database dump is not tested on this release; it is tested from MySQL 5.7 and MariaDB 10.6 on. A database rehearsal and a table exchange need MySQL 8.0 or MariaDB 10.6 or later, and the table exchange needs MySQL 8.0.22 or later.', 'backups-for-restic' ), self::server( $check ) )
			),
			'database_server/unknown'                    => self::pair(
				__( 'The version of the database server is not known', 'backups-for-restic' ),
				__( 'The server did not report a version that the plugin can read, so database rehearsals and table exchanges are not refused for it. They need MySQL 8.0 or MariaDB 10.6 or later, and the table exchange needs MySQL 8.0.22 or later.', 'backups-for-restic' )
			),
			default                                      => self::pair( __( 'Compression support is not needed', 'backups-for-restic' ), '' ),
		};
	}

	/**
	 * The version that the database server reported, as the check of the server carries it.
	 *
	 * @param Check $check Result of the check database_server.
	 * @return string Version, in printable characters.
	 */
	private static function server( Check $check ): string {
		$server = $check->values['server'] ?? null;
		return is_string( $server ) ? $server : '';
	}

	/**
	 * Message for a rejected input field.
	 *
	 * @param array<string, scalar|null> $error Error with code.
	 * @return string Message.
	 */
	public static function validation( array $error ): string {
		return match ( $error['code'] ?? '' ) {
			'not_https'            => __( 'The address must start with https://.', 'backups-for-restic' ),
			'credentials_in_url'   => __( 'Enter username and password in their own fields, not in the address.', 'backups-for-restic' ),
			'query_in_url'         => __( 'The address must not contain "?" or "#".', 'backups-for-restic' ),
			'not_borgbase'         => __( 'A BorgBase repository address ends in .repo.borgbase.com. For another server, choose "Own restic REST server".', 'backups-for-restic' ),
			'invalid_url'          => __( 'This is not a valid address.', 'backups-for-restic' ),
			'server_incompatible'  => __( 'The server does not support partial downloads, which restic needs.', 'backups-for-restic' ),
			'defined_in_wp_config' => __( 'This value is set in wp-config.php and cannot be changed here.', 'backups-for-restic' ),
			'out_of_range'         => sprintf(
				/* translators: 1: minimum, 2: maximum. */
				__( 'Enter a number from %1$d to %2$d.', 'backups-for-restic' ),
				(int) ( $error['min'] ?? 0 ),
				(int) ( $error['max'] ?? 0 )
			),
			'too_long'             => __( 'The value is too long.', 'backups-for-restic' ),
			'invalid_characters'   => __( 'The value contains characters that are not allowed.', 'backups-for-restic' ),
			'invalid_duration'     => __( 'Enter a duration such as 2d for two days, 12h for twelve hours or 1y6m; it must not be zero.', 'backups-for-restic' ),
			'retention_floor'      => __( 'Keep every snapshot of at least one day (1d or more), or always keep at least one newest snapshot.', 'backups-for-restic' ),
			'invalid_email'        => __( 'Enter one valid e-mail address per line.', 'backups-for-restic' ),
			'exclude_too_broad'    => sprintf(
				/* translators: 1: exclude pattern, 2: path of a folder. */
				__( 'The pattern "%1$s" would leave out %2$s, or everything in it. A pattern may leave out files and folders inside the WordPress, content and uploads folders and the additional directories, but not one of these folders, nor everything in one. Remove the pattern or make it narrower.', 'backups-for-restic' ),
				(string) ( $error['pattern'] ?? '' ),
				(string) ( $error['folder'] ?? '' )
			),
			default                => __( 'This value is not valid.', 'backups-for-restic' ),
		};
	}

	/**
	 * The texts of the refusal of a new job while another one is active: those of job_conflict,
	 * or, where the active one is a database apply or undo at its exchange, which may wait for
	 * minutes, what it is and what it waits for.
	 *
	 * @param Job|null $active The active job, as stored now, or null where it is not known.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function job_conflict( ?Job $active ): array {
		$state = null === $active ? null : DatabaseChanges::exchange( $active );
		if ( null === $active || null === $state ) {
			return self::job_error( 'job_conflict' );
		}
		if ( 'waiting' === $state ) {
			return [
				/* translators: %s: kind of job, such as "Restore database tables". */
				'message' => sprintf( __( 'Another job is still running: "%s", which waits for the request that runs its exchange of the live database tables.', 'backups-for-restic' ), self::job_type( $active->type->value ) ),
				'hint'    => __( 'It waits, with the site up, for the Restores tab open in the browser that confirmed it, or for "wp backups-for-restic tick" at a terminal; once it has waited for 15 minutes, its next run stops it without changing a table. Open that tab, or cancel the job, then start this one.', 'backups-for-restic' ),
			];
		}
		if ( 'maintenance' === $state ) {
			return [
				/* translators: %s: kind of job, such as "Restore database tables". */
				'message' => sprintf( __( 'Another job is still running: "%s", which waits for the request that WordPress starts in maintenance to run its exchange of the live database tables.', 'backups-for-restic' ), self::job_type( $active->type->value ) ),
				'hint'    => __( 'The exchange usually takes seconds once that request has come, and longer where database sessions from before the maintenance stay open, after which the job may try again; without that request the maintenance for it ends after a minute. Start this job again once the database job has ended.', 'backups-for-restic' ),
			];
		}
		return [
			/* translators: %s: kind of job, such as "Restore database tables". */
			'message' => sprintf( __( 'Another job is still running: "%s", whose exchange of the live database tables has begun in a request that WordPress started in maintenance. An exchange waits for earlier requests to end before it switches the tables.', 'backups-for-restic' ), self::job_type( $active->type->value ) ),
			'hint'    => __( 'The exchange usually takes seconds, and longer where database sessions from before the maintenance stay open, after which the job may try again. Start this job again once the database job has ended.', 'backups-for-restic' ),
		];
	}

	/**
	 * Name of the step that a job is at, which for a database exchange says what it waits for.
	 *
	 * @param Job $job Job.
	 * @return string Name.
	 */
	public static function job_step( Job $job ): string {
		return match ( DatabaseChanges::exchange( $job ) ) {
			'waiting'     => __( 'Waiting for the Restores tab, open in the browser that confirmed the database change, or for "wp backups-for-restic tick" at a terminal to run the database exchange; the site stays up meanwhile', 'backups-for-restic' ),
			'maintenance' => __( 'Waiting for the request that WordPress starts in maintenance to switch the live database tables', 'backups-for-restic' ),
			'exchanging'  => __( 'Exchange of the live database tables begun by a request that WordPress started in maintenance; an exchange waits for earlier requests to end before it switches the tables', 'backups-for-restic' ),
			default       => self::step( $job->step, $job->type->value ),
		};
	}

	/**
	 * Name of a job step.
	 *
	 * @param string $step Step.
	 * @param string $type Job type when a step has a type-specific label.
	 * @return string Name.
	 */
	public static function step( string $step, string $type = '' ): string {
		if ( 'file_plan' === $type && 'planning' === $step ) {
			return __( 'Preparing the live file preview', 'backups-for-restic' );
		}
		return match ( $step ) {
			'preflight'          => __( 'Checking the environment', 'backups-for-restic' ),
			'unlocking'          => __( 'Unlocking the repository', 'backups-for-restic' ),
			'backing_up'         => __( 'Backing up files and database', 'backups-for-restic' ),
			'detecting'          => __( 'Checking whether the server allows deletions', 'backups-for-restic' ),
			'forgetting'         => __( 'Removing old snapshots', 'backups-for-restic' ),
			'pruning'            => __( 'Deleting data no snapshot uses', 'backups-for-restic' ),
			'checking'           => __( 'Checking the repository', 'backups-for-restic' ),
			'planning'           => __( 'Counting the files to restore', 'backups-for-restic' ),
			'restoring'          => __( 'Restoring files to the staging directory', 'backups-for-restic' ),
			'applying'           => __( 'Applying the reviewed live file changes', 'backups-for-restic' ),
			'undoing'            => __( 'Restoring the previous live files', 'backups-for-restic' ),
			'importing_database' => __( 'Importing the rehearsed database tables', 'backups-for-restic' ),
			'preparing_database' => __( 'Verifying the database exchange', 'backups-for-restic' ),
			'swapping_database'  => __( 'Switching the live database tables', 'backups-for-restic' ),
			'recording'          => __( 'Recording the result', 'backups-for-restic' ),
			'releasing'          => __( 'Releasing the repository', 'backups-for-restic' ),
			'cleaning_up'        => __( 'Cleaning up', 'backups-for-restic' ),
			default              => __( 'Waiting to start', 'backups-for-restic' ),
		};
	}

	/**
	 * What a finding of the repository check means (ADR 0022).
	 *
	 * @param string $code Finding code.
	 * @return string Description.
	 */
	public static function check_finding( string $code ): string {
		return match ( $code ) {
			'index_unreadable'        => __( 'An index file cannot be read.', 'backups-for-restic' ),
			'pack_in_several_indexes' => __( 'A pack is listed in more than one index file.', 'backups-for-restic' ),
			'pack_missing'            => __( 'A pack that the index lists is missing on the server.', 'backups-for-restic' ),
			'pack_size'               => __( 'A pack has a different size than the index says.', 'backups-for-restic' ),
			'pack_unindexed'          => __( 'No index file lists a pack; "restic prune" removes it.', 'backups-for-restic' ),
			'snapshot_unreadable'     => __( 'A snapshot cannot be read.', 'backups-for-restic' ),
			'blob_missing'            => __( 'A snapshot uses data that is missing from the index.', 'backups-for-restic' ),
			'tree_unreadable'         => __( 'A directory listing of a snapshot cannot be read.', 'backups-for-restic' ),
			'pack_hash'               => __( 'The content of a pack does not match its name.', 'backups-for-restic' ),
			'pack_header'             => __( 'The header of a pack does not match the index.', 'backups-for-restic' ),
			'blob_corrupt'            => __( 'Stored data failed its integrity check.', 'backups-for-restic' ),
			'compressed_unverified'   => __( 'Compressed data could not be verified without the zstd PHP extension.', 'backups-for-restic' ),
			'pack_memory'             => __( 'Some blobs of a sampled pack could not be verified in the memory that PHP has left. The pack matches its name, but those blobs may still be damaged. Raise PHP\'s memory limit and check again, or verify them with "restic check --read-data" on another computer.', 'backups-for-restic' ),
			'pack_header_memory'      => __( 'The header of a sampled pack does not fit into the memory that PHP has left, so its blobs were not verified. The pack matches its name, but its blobs may still be damaged. Raise PHP\'s memory limit and check again, or verify it with "restic check --read-data" on another computer.', 'backups-for-restic' ),
			default                   => __( 'The check found a problem.', 'backups-for-restic' ),
		};
	}

	/**
	 * What memory kept a check from verifying, and the two ways out (ADR 0022): the sentences that
	 * Site Health, the command line and the notice say of it, as the dashboard does.
	 *
	 * @param int      $packs Sampled packs that were not verified.
	 * @param int|null $blobs Blobs in them that were not opened; null where not known.
	 * @return string Sentences.
	 */
	public static function check_unverified( int $packs, ?int $blobs ): string {
		return implode(
			' ',
			[
				/* translators: %d: number of packs. */
				sprintf( _n( '%d of the packs that the check downloaded could not be verified in the memory that PHP had left.', '%d of the packs that the check downloaded could not be verified in the memory that PHP had left.', $packs, 'backups-for-restic' ), $packs ),
				null === $blobs
					? _n( 'Its blobs were not opened and may still be damaged.', 'Their blobs were not opened and may still be damaged.', $packs, 'backups-for-restic' )
					/* translators: %d: number of blobs. */
					: sprintf( _n( '%d blob was not opened and may still be damaged.', '%d blobs were not opened and may still be damaged.', $blobs, 'backups-for-restic' ), $blobs ),
				__( 'Raise PHP\'s memory limit and check again, or verify the repository with "restic check --read-data" on another computer.', 'backups-for-restic' ),
			]
		);
	}

	/**
	 * Name of a job type.
	 *
	 * @param string $type Type.
	 * @return string Name.
	 */
	public static function job_type( string $type ): string {
		return match ( $type ) {
			'backup'         => __( 'Backup', 'backups-for-restic' ),
			'unlock'         => __( 'Unlock', 'backups-for-restic' ),
			'forget'         => __( 'Remove old snapshots', 'backups-for-restic' ),
			'prune'          => __( 'Prune', 'backups-for-restic' ),
			'check'          => __( 'Check', 'backups-for-restic' ),
			'restore'        => __( 'Restore', 'backups-for-restic' ),
			'file_plan'      => __( 'Preview file changes', 'backups-for-restic' ),
			'apply'          => __( 'Apply staged files', 'backups-for-restic' ),
			'undo'           => __( 'Undo file changes', 'backups-for-restic' ),
			'database_apply' => __( 'Apply staged database', 'backups-for-restic' ),
			'database_undo'  => __( 'Undo database changes', 'backups-for-restic' ),
			default          => $type,
		};
	}

	/**
	 * Name of a job state.
	 *
	 * @param string $state State.
	 * @return string Name.
	 */
	public static function state( string $state ): string {
		return match ( $state ) {
			'queued'    => __( 'Queued', 'backups-for-restic' ),
			'running'   => __( 'Running', 'backups-for-restic' ),
			'succeeded' => __( 'Succeeded', 'backups-for-restic' ),
			'failed'    => __( 'Failed', 'backups-for-restic' ),
			'cancelled' => __( 'Cancelled', 'backups-for-restic' ),
			default     => $state,
		};
	}

	/**
	 * Message and hint for a WordPress password that is not checked yet, because too many
	 * wrong ones came before it (Storage\ConfirmationThrottle).
	 *
	 * @param int $seconds Seconds until the password is checked again.
	 * @return array{message: string, hint: string} Texts.
	 */
	public static function password_throttled( int $seconds ): array {
		$minutes = max( 1, (int) ceil( $seconds / 60 ) );
		return [
			'message' => __( 'Too many wrong WordPress passwords were entered for this account.', 'backups-for-restic' ),
			'hint'    => sprintf(
				/* translators: %d: number of minutes. */
				_n( 'The password is checked again in %d minute. If you did not enter them, change your WordPress password, log out everywhere else and revoke application passwords you do not know in your profile.', 'The password is checked again in %d minutes. If you did not enter them, change your WordPress password, log out everywhere else and revoke application passwords you do not know in your profile.', $minutes, 'backups-for-restic' ),
				$minutes
			),
		];
	}

	/**
	 * What is wrong with each constant of the Doctor's check: a sentence for each, with the
	 * constant's name and not its value, which may hold a password in the address.
	 *
	 * @param array<string, scalar|null> $constants Error codes of the checks of the settings, by constant name.
	 * @return string Sentences.
	 */
	private static function invalid_constants( array $constants ): string {
		$sentences = [];
		foreach ( $constants as $name => $code ) {
			$sentences[] = match ( $code ) {
				/* translators: %s: name of a constant in wp-config.php. */
				'not_text'           => sprintf( __( '%s is not a text.', 'backups-for-restic' ), $name ),
				/* translators: %s: name of a constant in wp-config.php. */
				'too_long'           => sprintf( __( '%s is longer than the setting allows.', 'backups-for-restic' ), $name ),
				/* translators: %s: name of a constant in wp-config.php. */
				'invalid_characters' => sprintf( __( '%s holds a line break, another control character or bytes that are not UTF-8.', 'backups-for-restic' ), $name ),
				/* translators: %s: name of a constant in wp-config.php. */
				default              => sprintf( __( '%s is not valid for its setting.', 'backups-for-restic' ), $name ),
			};
		}
		return implode( ' ', $sentences );
	}

	/**
	 * Builds a label and description pair.
	 *
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @return array{label: string, description: string} Texts.
	 */
	private static function pair( string $label, string $description ): array {
		return [
			'label'       => $label,
			'description' => $description,
		];
	}
}
