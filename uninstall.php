<?php
/**
 * Uninstall handler.
 *
 * Removes options, secrets, transients, scheduled events and the plugin's files in the private
 * directory. The repository on the server is never touched (FR-15): the backups stay
 * restorable with the restic command line and the recovery kit.
 *
 * This file must stay parseable by old PHP versions, because the refusal below runs on them:
 * everything that needs PHP 8.3 lives in src/.
 *
 * @package BackupsForRestic
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Every refusal below stops the deletion with wp_die(), with its text as the request shows it:
// the Plugins page deletes by AJAX and shows the answer as text, which it escapes itself, and
// WP-CLI prints it as text, while any other request shows an HTML page. Escaped for all of them,
// apostrophes showed on the Plugins page as &#039; until 2026-11-29, and in what
// `wp plugin uninstall` printed until 2026-11-30: the wp_die() handler of WP-CLI strips tags and
// decodes double quotes, not apostrophes. A closure, so that this file declares nothing in PHP's
// global function table.
$backups_for_restic_shown = static function ( string $text ): string {
	return wp_doing_ajax() || ( defined( 'WP_CLI' ) && true === WP_CLI ) ? wp_strip_all_tags( $text ) : esc_html( $text );
};
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Every text that wp_die() gets below comes from $backups_for_restic_shown(), which escapes it for where it is shown.

// Without the cleanup, staged plaintext, retained database tables and the encrypted
// secrets would stay behind with nothing left to expire them; WordPress deletes the plugin
// after this file returns, so it must not return.
if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	wp_die( $backups_for_restic_shown( __( 'Switch back to PHP 8.3 or later before deleting Backups for restic, so it can safely remove its restored files, the database tables it kept and its stored passwords.', 'backups-for-restic' ) ) );
}

if ( PHP_INT_SIZE < 8 ) {
	wp_die( $backups_for_restic_shown( __( 'Switch to 64-bit PHP before deleting Backups for restic so it can safely clean up local restore data.', 'backups-for-restic' ) ) );
}

require_once __DIR__ . '/src/autoload.php';

$backups_for_restic_container = new \BackupsForRestic\WordPress\Container( __DIR__ . '/backups-for-restic.php' );
// A filter may have moved the working directory since a previous restore.
$backups_for_restic_uploads     = wp_upload_dir( null, false );
$backups_for_restic_directories = [
	$backups_for_restic_container->private_dir(),
	\BackupsForRestic\Storage\PrivateDirectory::locate(
		defined( 'BACKUPS_FOR_RESTIC_PRIVATE_DIR' ) ? \BackupsForRestic\WordPress\Container::constant_string( 'BACKUPS_FOR_RESTIC_PRIVATE_DIR' ) : null,
		WP_CONTENT_DIR,
		$backups_for_restic_uploads['basedir']
	),
];
$backups_for_restic_deadline    = microtime( true ) + 15.0;
$backups_for_restic_paths       = [];
$backups_for_restic_refusal     = [];
try {
	$backups_for_restic_clean = true;
	foreach ( $backups_for_restic_directories as $backups_for_restic_directory ) {
		$backups_for_restic_path = realpath( $backups_for_restic_directory->path );
		if ( false === $backups_for_restic_path || isset( $backups_for_restic_paths[ $backups_for_restic_path ] ) ) {
			continue;
		}
		$backups_for_restic_paths[ $backups_for_restic_path ] = $backups_for_restic_directory;
		if ( ! $backups_for_restic_container->clean_database_previews( true, $backups_for_restic_deadline, $backups_for_restic_directory ) ) {
			$backups_for_restic_clean = false;
			break;
		}
	}
} catch ( \BackupsForRestic\Exception\PluginException $backups_for_restic_failure ) {
	// The variable is named: a catch without one is a parse error before PHP 8.0.
	$backups_for_restic_clean   = false;
	$backups_for_restic_refusal = $backups_for_restic_failure->context();
}
if ( ! $backups_for_restic_clean ) {
	$backups_for_restic_job = isset( $backups_for_restic_refusal['job'] ) && is_string( $backups_for_restic_refusal['job'] ) ? $backups_for_restic_refusal['job'] : '';
	$backups_for_restic_why = isset( $backups_for_restic_refusal['code'] ) ? $backups_for_restic_refusal['code'] : '';
	// A stored job that cannot be read blocks the deletion until an administrator makes it readable.
	if ( '' !== $backups_for_restic_job && 'job_inaccessible' === $backups_for_restic_why ) {
		/* translators: %s: job ID, which is also the name of the job's folder. */
		wp_die( $backups_for_restic_shown( sprintf( __( 'Backups for restic cannot be deleted yet: the PHP user cannot open the stored job %s. Its folder under jobs/ in the private working directory, which has the job\'s ID as its name, or its document job.json there belongs to another user or lacks read or search permission, for example after a WP-CLI command that ran as root or as another user. Give the PHP user back ownership of that folder and of everything in it, with permission to read and search them, or put the job\'s own files back where a link, or something other than a regular file, is in their place. Where they cannot be put back, move what is in their place out of jobs/ once the job cannot be running any more, and keep that copy. Then retry deletion.', 'backups-for-restic' ), $backups_for_restic_job ) ) );
	}
	if ( '' !== $backups_for_restic_job && 'job_unreadable' === $backups_for_restic_why ) {
		/* translators: %s: job ID, which is also the name of the job's folder. */
		wp_die( $backups_for_restic_shown( sprintf( __( 'Backups for restic cannot be deleted yet: this version cannot read the stored job %s. A newer version of the plugin may have written it: install that version, let it finish the job\'s cleanup, then retry deletion. If no version reads it, its document is damaged: once the job cannot be running any more, move its folder out of jobs/ in the private working directory, keep that copy, then retry deletion.', 'backups-for-restic' ), $backups_for_restic_job ) ) );
	}
	// A record of private tables that the plugin can neither remove nor name: deleting it would leave them unnamed.
	if ( '' !== $backups_for_restic_job && 'database_binding_unreadable' === $backups_for_restic_why ) {
		/* translators: %s: job ID, which is also the name of the job's folder. */
		wp_die( $backups_for_restic_shown( sprintf( __( 'Backups for restic cannot be deleted yet: the record of the private tables of the database restore %s cannot be read, so the plugin cannot remove those tables, and once it is deleted no record would name them. If you have an unchanged copy of that job\'s document, put it back and activate the plugin again: its heartbeat then removes the tables. Otherwise the warnings of that job say how to find them: a database administrator drops by hand only those that they have verified to be this restore\'s. Then move the job\'s folder, which has its ID as its name, out of jobs/ in the private working directory, keep that copy, and retry deletion.', 'backups-for-restic' ), $backups_for_restic_job ) ) );
	}
	// A record of how far the cleanup got that cannot be read or no longer matches its tables, as
	// the warning of the job says: the plugin cannot go on removing them, and deleting it would
	// leave them unnamed. Until 2026-11-30 this said that the record could not be read, also where
	// it could be read and its witness named another owner.
	if ( '' !== $backups_for_restic_job && 'database_cleanup_unreadable' === $backups_for_restic_why ) {
		/* translators: %s: job ID, which is also the name of the job's folder. */
		wp_die( $backups_for_restic_shown( sprintf( __( 'Backups for restic cannot be deleted yet: the record of the cleanup of the private tables of the database restore %s cannot be read or no longer matches those tables, so the plugin cannot go on removing them, and once it is deleted no record would name them. If you have an unchanged copy of that job\'s document, put it back, or if the witness of its exchange, the table whose name ends in _p, _a or _u, was converted to another engine, convert it back to InnoDB, and activate the plugin again: its heartbeat then removes the tables. Otherwise the warnings of that job name them: a database administrator drops by hand only those that exist and that they have verified to be this restore\'s. Then move the job\'s folder, which has its ID as its name, out of jobs/ in the private working directory, keep that copy, and retry deletion.', 'backups-for-restic' ), $backups_for_restic_job ) ) );
	}
	// Private tables that a cleanup left and that a job names: deleting the plugin would leave them unnamed.
	if ( '' !== $backups_for_restic_job && 'database_tables_left' === $backups_for_restic_why ) {
		/* translators: %s: job ID, which is also the name of the job's folder. */
		wp_die( $backups_for_restic_shown( sprintf( __( 'Backups for restic cannot be deleted yet: private tables that the cleanup of the database restore %s left are still in the database, or the site\'s database account may not see whether they are. They carry the token of its private tables, are tables that its saved exchange plan names, or were rebuilt after the exchange, so the plugin cannot prove them to be its copies and does not drop them, and once it is deleted no record would name them. Activate the plugin again: "Private tables left by a cleanup" on its Restores tab and "wp backups-for-restic database-left" list them, and the warnings of that job say why. Drop by hand only those that you have verified to be this restore\'s copies, and mark the tables there as taken care of if you keep them; where the site\'s database account may not see them, the mark is needed also after you dropped them. Then retry deletion.', 'backups-for-restic' ), $backups_for_restic_job ) ) );
	}
	wp_die( $backups_for_restic_shown( __( 'Restore cleanup could not finish. Check the job history, database connection and DROP permission. Reactivate the plugin to finish an interrupted job, then retry deletion.', 'backups-for-restic' ) ) );
}
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
foreach ( [ 'backups_for_restic_settings', 'backups_for_restic_secrets', 'backups_for_restic_state', 'backups_for_restic_notifications', 'backups_for_restic_schema_version' ] as $backups_for_restic_option ) {
	delete_option( $backups_for_restic_option );
}
foreach ( [ 'backups_for_restic_snapshots', 'backups_for_restic_poll', 'backups_for_restic_loopback', 'backups_for_restic_chain', 'backups_for_restic_chained', 'backups_for_restic_unchained', 'backups_for_restic_asked', 'backups_for_restic_entry', 'backups_for_restic_probe', 'backups_for_restic_reachable' ] as $backups_for_restic_transient ) {
	delete_transient( $backups_for_restic_transient );
}
wp_clear_scheduled_hook( 'backups_for_restic_heartbeat' );
wp_clear_scheduled_hook( 'backups_for_restic_tick' );

foreach ( $backups_for_restic_paths as $backups_for_restic_directory ) {
	$backups_for_restic_directory->remove_contents();
}
