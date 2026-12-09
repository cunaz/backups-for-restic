/**
 * Exercises the packaged admin UI on independent WordPress installations. Setup, backup,
 * file restore, database exchange and undo run through the same controls administrators use.
 * Fixture helpers create source and destination content. Guest requests and direct reads
 * verify maintenance, public posts and retained configuration after the jobs complete.
 */
const fs = require( 'node:fs' );
const { spawn } = require( 'node:child_process' );
const { URL } = require( 'node:url' );
const path = require( 'node:path' );
const { test, expect } = require( '@playwright/test' );
const { ADMIN, freshSite, signIn, openBackups, repositoryServer, siteRoot, wordpress, addUpload, removeUpload, noLoopback } = require( './site' );

test.describe.configure( { mode: 'serial' } );

const SOURCE_UPLOAD = 'bfr-acceptance-source.txt';
const SOURCE_BYTES = 'Uploaded to the source installation before its first backup.\n';

// A name and a link target with a right-to-left override: shown as they are, the file would
// read "bfr-namephp.txt" and the target "bfr-tegrat". They lie in the WordPress directory,
// which no restore in these tests applies.
const REVERSED_NAME = 'bfr-name\u202Etxt.php';
const REVERSED_LINK = 'bfr-link';
const REVERSED_TARGET = 'bfr-\u202Etarget';

const DESTINATION_ADMIN = { login: 'destination-owner', password: 'destination-owner-acceptance-only' };

function publishPost( root, slug ) {
	const id = wordpress( root,
		'echo wp_insert_post( [ "post_title" => $argv[2], "post_name" => $argv[2], "post_content" => $argv[2], "post_status" => "publish", "post_author" => 1 ] );', [ slug ] );
	expect( Number( id ) ).toBeGreaterThan( 0 );
	return id;
}

async function publicPost( request, url, slug ) {
	const response = await request.get( url + '/?rest_route=/wp/v2/posts&slug=' + encodeURIComponent( slug ) + '&_fields=slug' );
	expect( response.status() ).toBe( 200 );
	return ( await response.json() ).map( ( post ) => post.slug );
}

/**
 * A notice of the plugin's page with a text.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          type error, success, warning or info.
 * @param {string}                          text Part of its text.
 * @return {import('@playwright/test').Locator} Notice.
 */
function notice( page, type, text ) {
	return page.locator( '#backups-for-restic-app .notice-' + type ).filter( { hasText: text } );
}

/**
 * Does something until the page shows a notice. Saving a server or a password is refused for
 * the moment in which a job of the heartbeat, such as forget after the backup, is active;
 * an administrator would click again.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {() => Promise<void>}             action What to do.
 * @param {string}                          type   error, success, warning or info.
 * @param {string}                          text   Part of the notice's text.
 */
async function until( page, action, type, text ) {
	await expect( async () => {
		await action();
		await expect( notice( page, type, text ) ).toBeVisible( { timeout: 60 * 1000 } );
	} ).toPass( { timeout: 5 * 60 * 1000 } );
}

/**
 * Presses "Try again" if the page shows it. A read of the repository is refused for the
 * moment in which a job of the heartbeat, such as the cleanup after a backup, holds the
 * repository; the page then waits for the administrator.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function pressTryAgain( page ) {
	const again = page.getByRole( 'button', { name: 'Try again', exact: true } );
	if ( await again.isVisible() ) {
		await again.click( { timeout: 5 * 1000 } );
	}
}

/**
 * Waits for something that a read of the repository shows, and asks again whenever the
 * repository was locked.
 *
 * @param {import('@playwright/test').Page}    page  Page.
 * @param {import('@playwright/test').Locator} shown What the read shows when it succeeded.
 */
async function unlocked( page, shown ) {
	await expect( async () => {
		await pressTryAgain( page );
		await expect( shown ).toBeVisible( { timeout: 10 * 1000 } );
	} ).toPass( { timeout: 3 * 60 * 1000 } );
}

/**
 * A card of the dashboard by its heading.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {string}                          heading Heading.
 * @return {import('@playwright/test').Locator} Card.
 */
function card( page, heading ) {
	return page.locator( '.bfr-card' ).filter( { has: page.getByRole( 'heading', { name: heading, exact: true } ) } );
}

test.beforeEach( async ( { page } ) => {
	await signIn( page );
} );

test( 'the wizard sets the site up and runs the first backup', async ( { page } ) => {
	const server = repositoryServer();
	await openBackups( page );
	await expect( page.getByRole( 'heading', { name: 'Set up backups' } ) ).toBeVisible();
	await expect( page.locator( '.nav-tab-wrapper' ) ).toHaveCount( 0 );

	// Environment: the checks of this server, none of them critical.
	await expect( page.locator( '.bfr-checks .bfr-check' ).first() ).toBeVisible( { timeout: 120 * 1000 } );
	await expect( page.locator( '.bfr-check.bfr-critical' ) ).toHaveCount( 0 );
	await page.getByRole( 'button', { name: 'Continue', exact: true } ).click();

	// Repository server. Its certificate is from an authority of its own: without that
	// certificate the connection is refused, and there is no way on.
	await page.getByLabel( 'Repository URL' ).fill( server.url );
	await page.getByLabel( 'REST username' ).fill( server.username );
	await page.getByLabel( 'REST password' ).fill( server.password );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( notice( page, 'error', 'The repository server could not be reached.' ) ).toBeVisible( { timeout: 120 * 1000 } );
	await expect( page.getByRole( 'button', { name: 'Save and continue' } ) ).toHaveCount( 0 );

	await page.getByLabel( 'CA certificate for a self-signed server (optional, PEM)' ).fill( server.certificate );
	await page.getByRole( 'button', { name: 'Test connection' } ).click();
	await expect( notice( page, 'success', 'Connected. The address is empty; a new repository will be created.' ) ).toBeVisible( { timeout: 120 * 1000 } );
	await page.getByRole( 'button', { name: 'Save and continue' } ).click();

	// A new repository, and its recovery kit.
	await page.getByRole( 'button', { name: 'Create repository' } ).click();
	const kit = page.locator( '.bfr-kit textarea' );
	await expect( kit ).toHaveValue( /RESTIC_PASSWORD='[A-Za-z0-9_-]{32}'/, { timeout: 120 * 1000 } );
	await expect( kit ).toHaveValue( /-----BEGIN CERTIFICATE-----/ );
	await expect( kit ).toHaveValue( /RESTIC_REST_PASSWORD='rest user'\\''s password'/ );

	// The kit has to be acknowledged.
	await page.getByRole( 'button', { name: 'Continue', exact: true } ).click();
	await expect( notice( page, 'error', 'Please confirm that you stored the recovery kit.' ) ).toBeVisible();
	await page.getByLabel( 'I have stored the recovery kit outside this server.' ).check();
	await page.getByRole( 'button', { name: 'Continue', exact: true } ).click();

	// Schedule, then the first backup with its progress.
	await page.getByLabel( 'Back up', { exact: true } ).selectOption( 'daily' );
	await page.getByLabel( 'Hour', { exact: true } ).fill( '3' );
	await page.getByLabel( 'Minute', { exact: true } ).fill( '17' );
	const uploads = path.join( siteRoot(), 'wp-content/uploads' );
	fs.mkdirSync( uploads, { recursive: true } );
	const file = path.join( uploads, SOURCE_UPLOAD );
	fs.writeFileSync( file, SOURCE_BYTES, { flag: 'wx' } );
	const many = fs.mkdtempSync( path.join( uploads, 'bfr-file-review-' ) );
	const sourcePost = publishPost( siteRoot(), 'bfr-migration-source' );
	fs.writeFileSync( path.join( siteRoot(), REVERSED_NAME ), 'A name that reads otherwise.\n' );
	fs.symlinkSync( REVERSED_TARGET, path.join( siteRoot(), REVERSED_LINK ) );
	try {
		// Combined with the packaged content, this forces more than 1,000 real
		// restore entries through the persistent planner in the migration test.
		for ( let i = 0; i < 500; i++ ) {
			fs.writeFileSync( path.join( many, 'document-' + i + '.txt' ), SOURCE_BYTES );
		}
		await page.getByRole( 'button', { name: 'Save and run the first backup' } ).click();
		await expect( page.getByText( 'The first backup uploads everything once' ) ).toBeVisible();
		await expect( notice( page, 'success', 'Finished successfully.' ) ).toBeVisible( { timeout: 8 * 60 * 1000 } );
	} finally {
		fs.rmSync( many, { recursive: true } );
		fs.unlinkSync( file );
		fs.unlinkSync( path.join( siteRoot(), REVERSED_NAME ) );
		fs.unlinkSync( path.join( siteRoot(), REVERSED_LINK ) );
		wordpress( siteRoot(), 'wp_delete_post( (int) $argv[2], true );', [ sourcePost ] );
	}

	await page.getByRole( 'link', { name: 'Go to the dashboard' } ).click();
	await expect( page.getByRole( 'heading', { name: 'Last backup', exact: true } ) ).toBeVisible();
} );

test( 'the dashboard and the snapshot list show the backup', async ( { page } ) => {
	await openBackups( page );
	for ( const tab of [ 'Dashboard', 'Snapshots', 'Settings', 'Environment', 'Logs' ] ) {
		await expect( page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: tab, exact: true } ) ).toBeVisible();
	}
	const last = card( page, 'Last backup' );
	await expect( last.locator( '.bfr-big' ) ).not.toHaveText( 'None yet' );
	await expect( last ).toContainText( /Snapshot [0-9a-f]{8}/ );
	const snapshot = ( await last.textContent() ).match( /Snapshot ([0-9a-f]{8})/ )[ 1 ];
	await expect( card( page, 'Repository' ) ).toContainText( '127.0.0.1' );
	await expect( card( page, 'Repository' ).locator( '.bfr-usage' ) ).toContainText( /^[\d.,]+ [KMG]?B stored, measured on / );

	// The wizard's backup is in the list of recent jobs.
	const jobs = page.locator( 'table' ).filter( { has: page.getByRole( 'columnheader', { name: 'Result' } ) } );
	await expect( jobs.locator( 'tbody tr' ).filter( { hasText: 'Succeeded' } ).first() ).toBeVisible();

	await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Snapshots', exact: true } ).click();
	const rows = page.locator( 'table.bfr-snapshots tbody tr' );
	await expect( async () => {
		await pressTryAgain( page );
		await expect( rows ).toHaveCount( 1, { timeout: 5 * 1000 } );
	} ).toPass( { timeout: 3 * 60 * 1000 } );
	await expect( rows.first().locator( 'code' ) ).toHaveText( snapshot );
} );

test( 'the check card says what memory kept the last check from verifying, and calls verified only what was', async ( { page } ) => {
	// The last check as the status reports it, over what the site answers: one that verified all
	// it sampled, one that memory kept from verifying two packs, one recorded before the blobs were
	// counted, and one that also found damage (ADR 0022).
	const isStatus = ( requestURL ) => /\/backups-for-restic\/v1\/status(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	let last = {};
	await page.route( isStatus, async ( route ) => {
		const response = await route.fetch();
		const status = await response.json();
		await route.fulfill( { response, json: { ...status, maintenance: { ...status.maintenance, check: { ...status.maintenance.check, ...last } } } } );
	} );
	const checkCard = card( page, 'Repository check' );
	const ways = 'Raise PHP\'s memory limit and check again, or verify the repository with "restic check --read-data" on another computer.';
	const read = { finished: 1800000000, errors: 0, warnings: 2, packs_read: 10, bytes_read: 20 * 1048576 };

	last = { ...read, packs_unverified_memory: 0, blobs_unverified_memory: 0 };
	await openBackups( page );
	await expect( checkCard ).toContainText( /Last check on .+: no errors\./ );
	await expect( checkCard ).toContainText( '10 packs with 20.0 MB were downloaded and verified.' );

	last = { ...read, packs_unverified_memory: 2, blobs_unverified_memory: 3002 };
	await openBackups( page );
	await expect( checkCard ).toContainText( /Last check on .+: no errors, but it could not verify all the data it sampled\./ );
	await expect( checkCard ).toContainText( '10 packs with 20.0 MB were downloaded. 2 of the packs that the check downloaded could not be verified in the memory that PHP had left. 3002 blobs were not opened and may still be damaged. ' + ways );
	await expect( checkCard ).not.toContainText( 'downloaded and verified' );

	last = { ...read, packs_unverified_memory: 1, blobs_unverified_memory: null };
	await openBackups( page );
	await expect( checkCard ).toContainText( '1 of the packs that the check downloaded could not be verified in the memory that PHP had left. Its blobs were not opened and may still be damaged. ' + ways );

	last = { ...read, errors: 1, packs_unverified_memory: 1, blobs_unverified_memory: 2 };
	await openBackups( page );
	await expect( checkCard ).toContainText( /Last check on .+: 1 error\./ );
	await expect( checkCard ).toContainText( '1 of the packs that the check downloaded could not be verified in the memory that PHP had left. 2 blobs were not opened and may still be damaged. ' + ways );
} );

test( 'a cancelled apply or undo whose cleanup failed shows the failure beside its state and counts', async ( { page } ) => {
	// Ended jobs, written as the runner leaves them: cancelled, and then the site could not leave
	// maintenance mode, which the runner records as the job's error. Nothing ticks an ended job.
	const jobs = [
		[ '20261126T170000Z-0c5001', 'undo', { restored: 1, removed: 2, kept: 0, unchanged: 0, apply_state: 'partly_undone' }, true ],
		[ '20261126T170000Z-0c5002', 'apply', { entries_completed: 2, entries_attempted: 3 }, true ],
		[ '20261126T170000Z-0c5003', 'apply', { entries_completed: 0, entries_attempted: 0 }, false ],
	];
	const container = '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); ';
	wordpress(
		siteRoot(),
		container + 'foreach ( json_decode( $argv[2], true ) as [ $id, $type, $result, $failed ] ) {' +
			' $job = new BackupsForRestic\\Jobs\\Job( $id, BackupsForRestic\\Jobs\\JobType::from( $type ), "manual", time() - 120 );' +
			' $job->state = BackupsForRestic\\Jobs\\JobState::Cancelled; $job->finished_at = time() - 60; $job->result = $result;' +
			' $job->data = [ "apply" => "20261120T000000Z-0a0b07", "restore" => "20261120T000000Z-0a0b08" ];' +
			' $job->error = $failed ? new BackupsForRestic\\Jobs\\JobError( "maintenance_stuck", "The maintenance marker could not be removed.", false ) : null;' +
			' $container->jobs()->save( $job ); }',
		[ JSON.stringify( jobs ) ],
	);
	try {
		const open = ( id ) => page.goto( '/wp-admin/admin.php?page=backups-for-restic&tab=restores&job=' + id );
		// Before, a job that was not "failed" showed its state alone, and the failure was hidden.
		await open( jobs[ 0 ][ 0 ] );
		await expect( notice( page, 'error', 'The site could not leave maintenance mode.' ) ).toBeVisible();
		await expect( notice( page, 'error', 'The site could not leave maintenance mode.' ) ).toContainText( 'Delete that file if no update is running.' );
		await expect( notice( page, 'info', 'Cancelled' ) ).toBeVisible();
		await expect( notice( page, 'warning', 'The apply is partly undone: 1 restored, 2 removed, 0 kept.' ) ).toBeVisible();
		await open( jobs[ 1 ][ 0 ] );
		await expect( notice( page, 'error', 'The site could not leave maintenance mode.' ) ).toBeVisible();
		await expect( notice( page, 'info', 'Cancelled' ) ).toBeVisible();
		await expect( page.locator( '.bfr-apply-stopped' ) ).toContainText( 'The apply completed 2 of the 3 file changes that it attempted before it stopped.' );
		// A cancelled job without an error shows its state, as before.
		await open( jobs[ 2 ][ 0 ] );
		await expect( page.locator( '.bfr-apply-stopped' ) ).toContainText( 'The apply stopped before it changed any live file.' );
		await expect( notice( page, 'info', 'Cancelled' ) ).toBeVisible();
		await expect( page.locator( '#backups-for-restic-app .notice-error' ) ).toHaveCount( 0 );
	} finally {
		wordpress( siteRoot(), container + 'foreach ( array_slice( $argv, 2 ) as $id ) { BackupsForRestic\\Storage\\Files::remove_tree( $container->jobs()->storage_directory() . "/" . $id ); }', jobs.map( ( job ) => job[ 0 ] ) );
	}
} );

test( 'an apply whose undo records cannot be read is listed with a notice and without its undo', async ( { page } ) => {
	// An apply that ended a minute ago and attempted one change, with a folder at the name of its
	// undone marker: whether it was undone cannot be established. Nothing ticks an ended job.
	const apply = '20261127T140000Z-0ca010';
	const restore = '20261127T140000Z-0ca011';
	const container = '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); ';
	wordpress(
		siteRoot(),
		container + '$jobs = $container->jobs();' +
			' $restore = new BackupsForRestic\\Jobs\\Job( $argv[3], BackupsForRestic\\Jobs\\JobType::Restore, "cli", time() - 120 );' +
			' $restore->state = BackupsForRestic\\Jobs\\JobState::Succeeded; $restore->finished_at = time() - 90; $jobs->save( $restore );' +
			' $apply = new BackupsForRestic\\Jobs\\Job( $argv[2], BackupsForRestic\\Jobs\\JobType::Apply, "cli", time() - 90 );' +
			' $apply->data = [ "restore" => $argv[3], "include_config" => false, "digest" => str_repeat( "0", 64 ), "plan_job" => null ];' +
			' $apply->state = BackupsForRestic\\Jobs\\JobState::Succeeded; $apply->finished_at = time() - 60; $apply->result = [ "restore" => $argv[3], "files_changed" => 1 ];' +
			' $undo = $jobs->directory( $apply ) . "/undo"; BackupsForRestic\\Jobs\\Apply\\ApplyJournal::directory( $undo );' +
			' file_put_contents( $undo . "/attempted", "1" ); mkdir( $undo . "/reverted", 0700 ); $jobs->save( $apply );',
		[ apply, restore ],
	);
	try {
		await openBackups( page, 'restores' );
		const entry = page.locator( '.bfr-card' ).filter( { has: page.getByRole( 'heading', { name: apply, exact: true } ) } );
		await expect( entry ).toBeVisible();
		await expect( entry.locator( '.notice-error' ) ).toContainText( 'The plugin cannot read the records of this apply\'s undo, so it does not offer the undo now.' );
		await expect( entry.locator( '.notice-error' ) ).toContainText( 'give it back ownership and those permissions' );
		await expect( entry.getByRole( 'button', { name: 'Preview undo' } ) ).toHaveCount( 0 );
	} finally {
		wordpress( siteRoot(), container + 'foreach ( array_slice( $argv, 2 ) as $id ) { BackupsForRestic\\Storage\\Files::remove_tree( $container->jobs()->storage_directory() . "/" . $id ); }', [ apply, restore ] );
	}
} );

test( 'the newest stored jobs that cannot be read are named on the dashboard and in the logs', async ( { page } ) => {
	const id = '20261127T150000Z-0cb001';
	// Five older ones, as after a downgrade below a change of the layout of job documents.
	const older = [ 5, 4, 3, 2, 1 ].map( ( i ) => '20261127T1459' + String( i ).padStart( 2, '0' ) + 'Z-0cb10' + i );
	const container = '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); ';
	// Documents of another layout, as a newer version of the plugin writes them.
	wordpress( siteRoot(), container + 'foreach ( array_slice( $argv, 2 ) as $id ) { $folder = $container->jobs()->storage_directory() . "/" . $id; mkdir( $folder, 0700 ); file_put_contents( $folder . "/job.json", "{\\"schema\\":9999}" ); }', [ id, ...older ] );
	try {
		for ( const tab of [ undefined, 'logs' ] ) {
			await openBackups( page, tab );
			// The newest five, each with its texts, and a count of the others. Before, a notice of
			// three paragraphs for every one of them.
			const alerts = page.locator( '#backups-for-restic-app .bfr-unreadable-job' );
			await expect( alerts ).toHaveCount( 5 );
			const alert = alerts.first();
			await expect( alert ).toContainText( 'This version of the plugin cannot read the stored job ' + id + '.' );
			await expect( alert ).toContainText( 'A newer version of the plugin may have written it: install that version.' );
			await expect( alert ).toContainText( 'If no version reads it, its document is damaged: once the job cannot be running any more, move its folder' );
			await expect( alert ).toContainText( 'Meanwhile, new jobs and scheduled backups wait, and so do the removal of staged files, on request and at their expiry, and the pruning of the job history.' );
			await expect( page.locator( '#backups-for-restic-app .bfr-unreadable-more' ) ).toHaveText( '1 more stored job cannot be read either.' );
			await expect( page.locator( '#backups-for-restic-app' ) ).not.toContainText( older[ 4 ] );
		}
	} finally {
		wordpress( siteRoot(), container + 'foreach ( array_slice( $argv, 2 ) as $id ) { BackupsForRestic\\Storage\\Files::remove_tree( $container->jobs()->storage_directory() . "/" . $id ); }', [ id, ...older ] );
	}
} );

test( 'a selected snapshot file can be staged and downloaded', async ( { page } ) => {
	const rows = page.locator( 'table.bfr-snapshots tbody tr' );
	// The cleanup after the first backup holds the repository for a moment; an administrator
	// would open the tab again.
	await expect( async () => {
		await openBackups( page, 'snapshots' );
		await expect( rows ).toHaveCount( 1, { timeout: 20 * 1000 } );
	} ).toPass( { timeout: 3 * 60 * 1000 } );

	// This site's snapshots come first, each with what the next cleanup does with it.
	await expect( page.getByLabel( 'This site' ) ).toBeChecked();
	await expect( page.getByRole( 'columnheader', { name: 'Next cleanup' } ) ).toBeVisible();
	await expect( rows.first().locator( '.bfr-retention' ) ).toHaveText( 'Will be kept' );

	// The whole repository holds the same snapshot here; no cleanup of the site decides about that list.
	await page.getByLabel( 'Whole repository' ).check();
	await unlocked( page, page.getByText( 'These are all snapshots of the repository' ) );
	await expect( rows ).toHaveCount( 1 );
	await expect( page.getByRole( 'columnheader', { name: 'Next cleanup' } ) ).toHaveCount( 0 );
	await page.getByLabel( 'This site' ).check();
	await expect( page.getByRole( 'columnheader', { name: 'Next cleanup' } ) ).toBeVisible();

	// The newest snapshot, with the site that it holds.
	const id = await rows.first().locator( 'code' ).textContent();
	await rows.first().getByRole( 'button', { name: 'Open snapshot ' + id } ).click();
	await expect( page.getByRole( 'heading', { name: 'Snapshot ' + id, exact: true } ) ).toBeVisible();
	const manifest = page.locator( '.bfr-manifest' );
	await unlocked( page, manifest );
	await expect( manifest.locator( 'tr' ).filter( { hasText: 'Site address' } ) ).toContainText( new URL( page.url() ).origin );
	await expect( manifest.locator( 'tr' ).filter( { hasText: 'WordPress version' } ) ).toContainText( /\d+\.\d+/ );
	await expect( manifest.locator( 'tr' ).filter( { hasText: 'Table prefix' } ) ).toContainText( /\w+_/ );
	await expect( manifest.locator( 'tr' ).filter( { hasText: 'WordPress directory' } ) ).toContainText( siteRoot() );

	// From the top directory down to the one of WordPress, one directory per request. The
	// entries are searched in the table only: the path above it names the same directories.
	const entries = page.locator( '.bfr-entries' );
	const trail = page.locator( '.bfr-trail' );
	for ( const name of siteRoot().split( '/' ).filter( Boolean ) ) {
		await unlocked( page, entries.getByRole( 'button', { name, exact: true } ) );
		await entries.getByRole( 'button', { name, exact: true } ).click();
		await expect( trail.locator( '[aria-current]' ) ).toHaveText( name, { timeout: 120 * 1000 } );
	}

	// A file is ticked and named in the selection, which stays while another directory is open.
	const license = page.getByLabel( 'Select license.txt', { exact: true } );
	await unlocked( page, license );

	// A name and a link target with a right-to-left override are shown quoted with Go's
	// escapes, in an element of their own, and so is the path in the selection.
	const reversed = entries.locator( 'tr' ).filter( { hasText: 'bfr-name' } );
	await expect( reversed.locator( 'td.bfr-name bdi' ) ).toHaveText( '"bfr-name\\u202etxt.php"' );
	expect( await entries.innerText() ).not.toContain( '\u202E' );
	await expect( entries.locator( 'tr' ).filter( { hasText: REVERSED_LINK } ).locator( 'td.bfr-name' ) ).toContainText( '→ "bfr-\\u202etarget"' );
	const escaped = page.getByLabel( 'Select "bfr-name\\u202etxt.php"', { exact: true } );
	await escaped.check();
	await expect( page.locator( '.bfr-selection code' ) ).toHaveText( '"' + siteRoot() + '/bfr-name\\u202etxt.php"' );
	await escaped.uncheck();
	await expect( page.locator( '.bfr-selection' ) ).toContainText( 'Nothing is selected.' );

	await license.check();
	const selection = page.locator( '.bfr-selection' );
	await expect( selection ).toContainText( '1 path selected:' );
	await expect( selection.locator( 'code' ) ).toHaveText( siteRoot() + '/license.txt' );
	await entries.getByRole( 'button', { name: 'wp-content', exact: true } ).click();
	await expect( trail.locator( '[aria-current]' ) ).toHaveText( 'wp-content' );
	// The plugins directory is in every site; WordPress creates the uploads directory only when it needs it.
	const plugins = page.getByLabel( 'Select plugins', { exact: true } );
	await unlocked( page, plugins );
	await expect( selection ).toContainText( '1 path selected:' );

	// A ticked directory holds what lies in it: its entries are ticked with it and counted once.
	await plugins.check();
	await expect( selection ).toContainText( '2 paths selected:' );
	await entries.getByRole( 'button', { name: 'plugins', exact: true } ).click();
	await expect( trail.locator( '[aria-current]' ) ).toHaveText( 'plugins' );
	await unlocked( page, page.locator( '.bfr-covered' ) );
	await expect( entries.locator( 'input[type="checkbox"]' ).first() ).toBeChecked();
	await expect( entries.locator( 'input[type="checkbox"]' ).first() ).toBeDisabled();
	await expect( selection ).toContainText( '2 paths selected:' );
	await trail.getByRole( 'button' ).last().click();
	await expect( trail.locator( '[aria-current]' ) ).toHaveText( 'wp-content' );
	await unlocked( page, plugins );
	await plugins.uncheck();
	await expect( selection ).toContainText( '1 path selected:' );

	// Back up by the path: the box is still ticked, until the selection is cleared.
	await trail.getByRole( 'button' ).last().click();
	await unlocked( page, license );
	await expect( license ).toBeChecked();
	await page.getByRole( 'button', { name: 'Clear selection' } ).click();
	await expect( license ).not.toBeChecked();
	await expect( selection ).toContainText( 'Nothing is selected.' );
	await page.getByRole( 'button', { name: 'Select entire snapshot' } ).click();
	await expect( page.getByLabel( 'Rehearse the database import in temporary tables.' ) ).toBeVisible();
	// The entire snapshot holds every entry of the directory that is open, and the boxes say so.
	await expect( license ).toBeChecked();
	await expect( license ).toBeDisabled();
	await expect( page.locator( '.bfr-covered' ) ).toHaveText( 'The entire snapshot is selected: a restore brings back everything in it.' );
	await expect( selection ).toContainText( '1 path selected:' );
	await page.getByRole( 'button', { name: 'Clear selection' } ).click();
	await expect( license ).toBeEnabled();
	await expect( page.locator( '.bfr-covered' ) ).toBeHidden();

	await license.check();
	await expect( page.getByLabel( 'Rehearse the database import in temporary tables.' ) ).toHaveCount( 0 );
	await page.getByLabel( 'Build a ZIP for download', { exact: false } ).check();
	await page.getByRole( 'button', { name: 'Restore to staging' } ).click();
	await expect( page.getByRole( 'heading', { name: 'Staged restores' } ) ).toBeVisible();
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
	await expect( staged ).toBeVisible( { timeout: 4 * 60 * 1000 } );
	await expect( staged.getByLabel( 'Absolute file path in the snapshot' ) ).toHaveValue( siteRoot() + '/license.txt' );

	// A restored file or ZIP needs the WordPress password for every download; the report does not.
	const password = staged.getByLabel( 'WordPress password for downloads' );
	await staged.getByRole( 'button', { name: 'Download file', exact: true } ).click();
	await expect( staged ).toContainText( 'Your WordPress password was not correct.' );
	await password.fill( 'not the password' );
	await staged.getByRole( 'button', { name: 'Download file', exact: true } ).click();
	await expect( staged ).toContainText( 'Your WordPress password was not correct.' );
	await expect( password ).toHaveValue( '' );
	await expect( password ).toBeFocused();
	const downloads = {};
	for ( const name of [ 'Download file', 'Download ZIP', 'Download restore report' ] ) {
		if ( 'Download restore report' !== name ) {
			await password.fill( ADMIN.password );
		}
		const pending = page.waitForEvent( 'download', { timeout: 60 * 1000 } );
		await staged.getByRole( 'button', { name, exact: true } ).click();
		const downloaded = await pending;
		expect( await downloaded.failure() ).toBeNull();
		downloads[ name ] = fs.readFileSync( await downloaded.path() );
		await expect( password ).toHaveValue( '' );
	}
	expect( downloads[ 'Download file' ] ).toEqual( fs.readFileSync( siteRoot() + '/license.txt' ) );
	expect( downloads[ 'Download ZIP' ].subarray( 0, 4 ).toString( 'hex' ) ).toBe( '504b0304' );
	expect( downloads[ 'Download restore report' ].toString() ).toContain( 'license.txt' );
} );

// As in assets/js/admin.js: the page looks for the job of a confirmation whose answer was lost
// again POLL_MS after each lookup that got no list of jobs, for at most LOOKUP_MS, and gives up a
// lookup that has not answered READING_MS after it began.
const POLL_MS = 3000;
const LOOKUP_MS = 11 * 60 * 1000;
const READING_MS = 10 * POLL_MS;
const isLiveApply = ( requestURL ) => /\/restores\/[^/?&]+\/apply(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
const isUndoConfirmation = ( requestURL ) => /\/undo\/[^/?&]+(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
const isJobLookup = ( requestURL ) => /\/backups-for-restic\/v1\/(?:status|jobs)(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
// What WordPress answers while a job keeps the site in maintenance (wp_maintenance()).
const MAINTENANCE_PAGE = '<!DOCTYPE html><html><head><title>Maintenance</title></head><body><p>Briefly unavailable for scheduled maintenance. Check back in a minute.</p></body></html>';

/**
 * Fills in the confirmation of a reviewed live change and sends it.
 *
 * @param {import('@playwright/test').Locator} form     Card with the review.
 * @param {string}                             label    Label of the button that confirms.
 * @param {string}                             address  The site address as typed.
 * @param {string}                             password The WordPress password as typed.
 */
async function confirmLiveChange( form, label, address, password ) {
	await form.getByLabel( 'I have reviewed these changes to the live site.' ).check();
	await form.getByLabel( 'Type the site address to confirm' ).fill( address );
	await form.getByLabel( 'Your WordPress password' ).fill( password );
	await form.getByRole( 'button', { name: label, exact: true } ).click();
}

/**
 * Holds a live file job in its maintenance: a process of its own takes the runner lock as soon
 * as the job's marker appears, which the test looks for every millisecond. The tick that entered
 * maintenance ends and gives the lock to that process, and the tick after it finds the lock
 * taken, which is no reason to chain another: the job stays in maintenance until release().
 * `held` gives true once the process holds the lock, and otherwise why it does not: it could not
 * be started, it ended, or it did not hold the lock within 30 seconds.
 *
 * @return {{held: Promise<true|string>, release: () => Promise<void>}} The holder.
 */
function holdMaintenance() {
	const lock = path.join( siteRoot(), 'wp-content/backups-for-restic/runner.lock' );
	const marker = path.join( siteRoot(), '.maintenance' );
	const holder = spawn( 'php', [ '-r', '$lock = fopen( $argv[1], "c" ); if ( false === $lock || false === fgets( STDIN ) || ! flock( $lock, LOCK_EX ) ) { exit( 1 ); } echo "held\n"; fgets( STDIN );', lock ], { stdio: [ 'pipe', 'pipe', 'inherit' ] } );
	const ended = new Promise( ( resolve ) => holder.once( 'close', resolve ) );
	// A process that cannot be started emits an error, which unheard would end the test's worker
	// before its clean-up. It holds nothing, and its input never opened: nothing is written to it.
	let failure = null;
	const failed = new Promise( ( resolve ) => {
		holder.on( 'error', ( error ) => {
			if ( null === failure ) {
				failure = error;
				resolve( 'the lock holder could not be started: ' + error.message );
			}
		} );
	} );
	// A word to a process that ended meanwhile goes nowhere, and says so here, not to the worker.
	holder.stdin.on( 'error', () => {} );
	let bound;
	const held = Promise.race( [
		new Promise( ( resolve ) => {
			holder.stdout.setEncoding( 'utf8' );
			holder.stdout.on( 'data', ( data ) => data.includes( 'held' ) && resolve( true ) );
		} ),
		failed,
		ended.then( () => 'the lock holder ended without holding the lock' ),
		new Promise( ( resolve ) => {
			bound = setTimeout( () => resolve( 'the lock holder did not hold the lock within 30 seconds' ), 30 * 1000 );
		} ),
	] );
	let watch = null;
	const look = () => {
		if ( null !== failure ) {
			watch = null;
		} else if ( fs.existsSync( marker ) ) {
			watch = null;
			holder.stdin.write( 'take\n' );
		} else {
			watch = setTimeout( look, 1 );
		}
	};
	look();
	// Whether the process has ended within the given seconds.
	const gone = ( seconds ) => {
		let timer;
		return Promise.race( [
			ended.then( () => true ),
			new Promise( ( resolve ) => {
				timer = setTimeout( () => resolve( false ), seconds * 1000 );
			} ),
		] ).finally( () => clearTimeout( timer ) );
	};
	return {
		held,
		// A process that holds the lock, or still waits for the word to take it, ends when its input
		// closes. One that waits in flock() for a lock that a tick keeps does not: it is terminated
		// after five seconds, and killed if it is still there five seconds later, so that the test's
		// clean-up always runs. One that could not be started has nothing to release.
		async release() {
			clearTimeout( watch );
			clearTimeout( bound );
			if ( undefined === holder.pid ) {
				return;
			}
			holder.stdin.end();
			if ( ! await gone( 5 ) ) {
				holder.kill( 'SIGTERM' );
				if ( ! await gone( 5 ) ) {
					holder.kill( 'SIGKILL' );
					await ended;
				}
			}
		},
	};
}

/**
 * Lets a live file job go on to its end through its own control requests, as the page that
 * confirmed it does with the control token of the answer: each one is admitted in maintenance
 * and advances the job.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  Site address.
 * @param {Object}                          job  The job's `id`, its control `token` and the REST `nonce`.
 */
async function finishLiveJob( page, url, job ) {
	await expect.poll( async () => {
		const answered = await page.request.get( url + '/index.php?rest_route=' + encodeURIComponent( '/backups-for-restic/v1/jobs/' + job.id ), { headers: controlHeaders( job ) } );
		return 200 === answered.status() ? ( await answered.json() ).job.state : answered.status();
	}, { message: 'the job ends', timeout: 60 * 1000, intervals: [ 1000 ] } ).toBe( 'succeeded' );
}

/**
 * The headers of a request that controls a live job: the REST nonce, and the job's control token
 * where the test has it. Without one the browser's control cookie, which page.request sends,
 * admits the request: maintenance takes a header before the cookie.
 *
 * @param {Object} job The job's control `token`, or none, and the REST `nonce`.
 * @return {Object} Headers.
 */
function controlHeaders( job ) {
	return 'string' === typeof job.token ? { 'x-wp-nonce': job.nonce, 'x-backups-for-restic-control': job.token } : { 'x-wp-nonce': job.nonce };
}

/**
 * The control cookie that the browser holds, which a review or a confirmation set: the control of
 * a job in its maintenance (GitHub issue #93). It is HttpOnly: the page's script cannot read it,
 * the test reads it from the browser's store.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string|undefined>} Its value, or undefined while the browser holds none.
 */
async function controlCookie( page ) {
	const cookie = ( await page.context().cookies() ).find( ( entry ) => 'bfr_file_control' === entry.name );
	return cookie ? cookie.value : undefined;
}

/**
 * Ends a live job that a test left at work: asks for its cancellation and lets its own control
 * requests take it to an end, whichever.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  Site address.
 * @param {Object}                          job  The job's `id`, its control `token` or none, and the REST `nonce`.
 */
async function endLiveJob( page, url, job ) {
	const route = ( rest ) => url + '/index.php?rest_route=' + encodeURIComponent( '/backups-for-restic/v1/jobs/' + job.id + rest );
	await page.request.post( route( '/cancel' ), { headers: controlHeaders( job ) } );
	await expect.poll( async () => {
		const answered = await page.request.get( route( '' ), { headers: controlHeaders( job ) } );
		return 200 === answered.status() ? ( await answered.json() ).job.state : answered.status();
	}, { message: 'the job ends', timeout: 60 * 1000, intervals: [ 1000 ] } ).toMatch( /^(succeeded|failed|cancelled)$/ );
}

/**
 * Undoes a live apply through the REST API, as the page does after the review of the undo, and
 * lets the undo go on to its end through its own control requests.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  Site address.
 * @param {Object}                          job  The apply's `id`, and the REST `nonce`.
 */
async function undoLiveApply( page, url, job ) {
	const route = ( rest ) => url + '/index.php?rest_route=' + encodeURIComponent( '/backups-for-restic/v1/undo/' + job.id + rest );
	const headers = { 'x-wp-nonce': job.nonce };
	const reviewed = await page.request.post( route( '/plan' ), { headers, data: { plan_job: null, offset: 0 } } );
	if ( 200 !== reviewed.status() ) {
		throw new Error( 'The review of the undo was answered with ' + reviewed.status() + ': ' + await reviewed.text() );
	}
	const plan = await reviewed.json();
	const confirmed = await page.request.post( route( '' ), { headers, data: { reviewed: true, site_url: plan.site_url, digest: plan.digest, review_token: plan.review_token, plan_job: plan.plan_job || null, user_password: ADMIN.password } } );
	if ( 201 !== confirmed.status() ) {
		throw new Error( 'The confirmation of the undo was answered with ' + confirmed.status() + ': ' + await confirmed.text() );
	}
	const undo = await confirmed.json();
	await finishLiveJob( page, url, { id: undo.job.id, token: undo.control_token || await controlCookie( page ), nonce: job.nonce } );
}

/**
 * Waits until no job is at work on the site, for at most a minute: the status names no active
 * job. A maintenance page counts as a job at work, and so does any other answer than the status.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          url   Site address.
 * @param {string}                          nonce REST nonce.
 */
async function idleSite( page, url, nonce ) {
	await expect.poll( async () => {
		const answered = await page.request.get( url + '/index.php?rest_route=' + encodeURIComponent( '/backups-for-restic/v1/status' ), { headers: { 'x-wp-nonce': nonce } } );
		if ( 200 !== answered.status() ) {
			return answered.status();
		}
		const active = ( await answered.json() ).active_job;
		return active ? active.id : null;
	}, { message: 'no job is at work', timeout: 60 * 1000, intervals: [ 1000 ] } ).toBeNull();
}

/**
 * Leaves the site without an apply that a test confirmed and did not get to undo to its end, as
 * after an assertion that failed, and decides by what the server has. An undo of it that the
 * server accepted from the test is taken to its end with its own control token, and no second one
 * is started; the apply is not asked about then: the server accepts an undo only of an apply that
 * has ended, and while the undo holds the site in its maintenance, the gate admits only that
 * undo's own requests. Otherwise the apply is taken to its end, and once no job is at work, its
 * summary says whether it is undone; where it is not, the undo is reviewed and confirmed through
 * the REST API.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  Site address.
 * @param {Object}                          job  The apply's `id`, its control `token` and the REST `nonce`.
 * @param {Object|null}                     undo The test's own undo that the server accepted, with the same fields, or null.
 */
async function cleanUpLiveApply( page, url, job, undo ) {
	if ( undo ) {
		await finishLiveJob( page, url, undo );
		return;
	}
	await finishLiveJob( page, url, job );
	await idleSite( page, url, job.nonce );
	const answered = await page.request.get( url + '/index.php?rest_route=' + encodeURIComponent( '/backups-for-restic/v1/jobs/' + job.id ), { headers: { 'x-wp-nonce': job.nonce } } );
	if ( 200 !== answered.status() ) {
		throw new Error( 'The apply was answered with ' + answered.status() + ' once no job was at work: ' + await answered.text() );
	}
	if ( 'undone' !== ( ( await answered.json() ).job.result || {} ).undo_state ) {
		await undoLiveApply( page, url, job );
	}
}

/**
 * Opens the review of a live apply on the page's clock, with the live file changed, and confirms it
 * with a request that never reaches the server, so that the page looks for the job that the
 * confirmation may have started. `answer` gets each of the page's requests for the status or the
 * jobs, with its name, and settles it, or not; `lookups` lists their names as they came, and
 * `settled()` waits until every REST call of the page has settled, which counts them without a
 * timer (listCalls()): then the page has handled the answers, and the lookup after them is due on
 * its clock. `confirmation` gives the body that the confirmation sent, with the review's digest.
 * The page's clock is paused before the confirmation. The caller puts the live file back.
 *
 * @param {import('@playwright/test').Page}                                   page   Page.
 * @param {function(import('@playwright/test').Route, string): Promise<void>} answer Settles one request, given its name: 'status' or 'jobs'.
 * @return {Promise<Object>} `staged`, the card of the staged restore, `lookups`, `settled` and `confirmation`.
 */
async function loseConfirmationOnClock( page, answer ) {
	await page.clock.install();
	await page.route( '**/*', ( route ) => route.fallback() );
	await openBackups( page, 'restores' );
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
	const lookups = [];
	fs.writeFileSync( siteRoot() + '/license.txt', 'Changed before a confirmation whose request is lost.\n' );
	await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
	await staged.getByRole( 'button', { name: 'Preview live file changes' } ).click();
	await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
	let sent;
	const confirmation = new Promise( ( resolve ) => {
		sent = resolve;
	} );
	await page.route( isLiveApply, ( route ) => {
		sent( route.request().postDataJSON() );
		return route.abort( 'connectionreset' );
	}, { times: 1 } );
	await page.route( isJobLookup, ( route ) => {
		const name = decodeURIComponent( route.request().url() ).includes( '/v1/jobs' ) ? 'jobs' : 'status';
		lookups.push( name );
		return answer( route, name );
	} );
	const calls = await listCalls( page );
	await pauseClock( page );
	await confirmLiveChange( staged, 'Apply to live site', new URL( page.url() ).origin, ADMIN.password );
	const settled = () => expect.poll( async () => ( await calls() ).open, { intervals: [ 10 ] } ).toBe( 0 );
	return { staged, lookups, settled, confirmation };
}

/**
 * Answers a request as WordPress does while a job keeps the site in maintenance.
 *
 * @param {import('@playwright/test').Route} route Route.
 * @return {Promise<void>} Settled.
 */
function answerInMaintenance( route ) {
	return route.fulfill( { status: 503, contentType: 'text/html; charset=UTF-8', body: MAINTENANCE_PAGE } );
}

/**
 * Expects what the page says once it stopped looking for the job: that it could not read the list
 * of jobs, not that none of the confirmation is listed, with the page offered again and the form.
 *
 * @param {import('@playwright/test').Page}    page   Page.
 * @param {import('@playwright/test').Locator} staged Card of the staged restore.
 */
async function expectListUnread( page, staged ) {
	await expect( staged ).toContainText( 'this page could not read the list of jobs since then, so it cannot tell whether the confirmation started a job' );
	await expect( staged ).not.toContainText( 'no job of this confirmation is listed' );
	await expect( staged.getByRole( 'link', { name: 'Load this page again' } ) ).toHaveAttribute( 'href', page.url() );
	await expect( staged.getByRole( 'button', { name: 'Apply to live site', exact: true } ) ).toBeEnabled();
}

test( 'a confirmation whose answer was lost and whose lookups get no list of jobs stops looking after LOOKUP_MS and says so', async ( { page } ) => {
	// Every request for the status or the jobs gets WordPress's maintenance page. On the page's
	// clock, the page looks again POLL_MS after each lookup and offers nothing meanwhile. The last
	// lookup begins POLL_MS before LOOKUP_MS, and its list answers a second before the bound: no
	// lookup follows it, and at the bound, which is a timer of its own, the page says that it could
	// not read the list of jobs, offers the page again and sends nothing more. Before, it said after
	// its first lookup that no job of the confirmation was listed.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	let hold = false;
	let release = null;
	try {
		const { staged, lookups, settled } = await loseConfirmationOnClock( page, async ( route, name ) => {
			if ( 'jobs' === name && hold ) {
				hold = false;
				await new Promise( ( resolve ) => {
					release = resolve;
				} );
			}
			await answerInMaintenance( route );
		} );
		const jobLists = () => lookups.filter( ( name ) => 'jobs' === name ).length;
		await expect.poll( jobLists ).toBe( 1 );
		await settled();
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		await expect( staged.getByRole( 'button', { name: 'Apply to live site', exact: true } ) ).toBeDisabled();
		// Not before POLL_MS, and then once every POLL_MS.
		await page.clock.runFor( POLL_MS - 1 );
		expect( jobLists() ).toBe( 1 );
		await page.clock.runFor( 1 );
		await settled();
		expect( jobLists() ).toBe( 2 );
		const last = LOOKUP_MS / POLL_MS;
		for ( let lookup = 3; lookup < last; lookup++ ) {
			await page.clock.runFor( POLL_MS );
			await settled();
			expect( jobLists() ).toBe( lookup );
		}
		// The last lookup begins POLL_MS before the bound, and its list fails a second before it.
		hold = true;
		await page.clock.runFor( POLL_MS );
		await expect.poll( () => release ).not.toBeNull();
		await page.clock.runFor( POLL_MS - 1000 );
		release();
		await settled();
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		await page.clock.runFor( 1000 );
		await expectListUnread( page, staged );
		// Each lookup asked for the status and then for the jobs; none began after the last.
		expect( lookups ).toHaveLength( 2 * last );
		await page.clock.runFor( LOOKUP_MS );
		await page.evaluate( () => 0 );
		expect( lookups ).toHaveLength( 2 * last );
	} finally {
		if ( release ) {
			release();
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'a lookup for the job of a lost confirmation that never answers is given up after READING_MS, and the search ends at LOOKUP_MS', async ( { page } ) => {
	// No request for the status or the jobs ever answers. Each lookup is given up READING_MS after
	// it began, as a reading of the lists is, and the next begins POLL_MS later: a lookup given up
	// while it waits for the status asks for no list. The last one that begins before LOOKUP_MS is
	// given up POLL_MS before it; at the bound the page says that it could not read the list of
	// jobs, offers the page again and sends nothing more. Before, the first request that never
	// answered kept the form busy for good.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	try {
		const { staged, lookups, settled } = await loseConfirmationOnClock( page, () => new Promise( () => {} ) );
		const begun = Math.ceil( LOOKUP_MS / ( READING_MS + POLL_MS ) );
		await expect.poll( () => lookups.length ).toBe( 1 );
		await page.clock.runFor( READING_MS - 1 );
		await page.evaluate( () => 0 );
		await expect( staged ).toContainText( 'Looking for the job that it may have started…' );
		await page.clock.runFor( 1 );
		await settled();
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		for ( let lookup = 2; lookup <= begun; lookup++ ) {
			await page.clock.runFor( POLL_MS - 1 );
			await page.evaluate( () => 0 );
			expect( lookups ).toHaveLength( lookup - 1 );
			await page.clock.runFor( 1 );
			await expect.poll( () => lookups.length, { intervals: [ 10 ] } ).toBe( lookup );
			await page.clock.runFor( READING_MS );
			await settled();
		}
		// The last lookup was given up POLL_MS before the bound: none begins before it, and at the
		// bound the page stops.
		await page.clock.runFor( POLL_MS - 1 );
		await page.evaluate( () => 0 );
		expect( lookups ).toHaveLength( begun );
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		await page.clock.runFor( 1 );
		await expectListUnread( page, staged );
		expect( lookups ).toEqual( Array( begun ).fill( 'status' ) );
		await page.clock.runFor( LOOKUP_MS );
		await page.evaluate( () => 0 );
		expect( lookups ).toHaveLength( begun );
	} finally {
		fs.writeFileSync( file, original );
	}
} );

test( 'a lookup for the job of a lost confirmation whose nonce renewal never answers is given up after READING_MS, and the next follows POLL_MS later', async ( { page } ) => {
	// The status answers that the REST nonce is no longer valid, as after a long absence, and
	// apiFetch asks for a new one with a request of its own, which no signal of the page reaches:
	// here it never answers. The lookup is given up READING_MS after it began all the same, and the
	// next one begins POLL_MS later. Before, the lookup waited for that request, and none followed
	// until the bound.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	const renewals = [];
	try {
		await page.route( ( url ) => url.pathname.endsWith( '/admin-ajax.php' ) && 'rest-nonce' === url.searchParams.get( 'action' ), ( route ) => {
			renewals.push( route.request().url() );
			return new Promise( () => {} );
		} );
		const { staged, lookups } = await loseConfirmationOnClock( page, ( route, name ) => 'status' === name ? route.fulfill( { status: 403, json: { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed', data: { status: 403 } } } ) : answerInMaintenance( route ) );
		await expect.poll( () => renewals ).toHaveLength( 1 );
		await page.clock.runFor( READING_MS - 1 );
		await page.evaluate( () => 0 );
		await expect( staged ).toContainText( 'Looking for the job that it may have started…' );
		await page.clock.runFor( 1 );
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		await page.clock.runFor( POLL_MS - 1 );
		await page.evaluate( () => 0 );
		expect( lookups ).toEqual( [ 'status' ] );
		await page.clock.runFor( 1 );
		await expect.poll( () => lookups ).toEqual( [ 'status', 'status' ] );
		await expect.poll( () => renewals ).toHaveLength( 2 );
	} finally {
		fs.writeFileSync( file, original );
	}
} );

test( 'an answer to a lookup for the job of a lost confirmation that comes after LOOKUP_MS changes nothing', async ( { page } ) => {
	// Every request for the status or the jobs gets WordPress's maintenance page, except the list of
	// the last lookup that begins before LOOKUP_MS: it answers after the bound, and with a job of
	// the confirmation, with the digest of its review. The page aborts a lookup that is still under
	// way at the bound; here the test takes the signal from its requests, so that the answer does
	// arrive. It changes nothing: the page stays where it is and says that it could not read the list.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	let hold = false;
	let release = null;
	let late = false;
	let digest = null;
	try {
		const { staged, lookups, settled, confirmation } = await loseConfirmationOnClock( page, async ( route, name ) => {
			if ( 'jobs' === name && hold ) {
				hold = false;
				await new Promise( ( resolve ) => {
					release = resolve;
				} );
				await route.fulfill( { json: { jobs: [ { id: '20991231T235959Z-0c0c0c', type: 'apply', created_at: 4102444800, digest } ] } } );
				late = true;
				return;
			}
			await answerInMaintenance( route );
		} );
		( { digest } = await confirmation );
		await page.evaluate( () => {
			const send = globalThis.wp.apiFetch;
			globalThis.wp.apiFetch = Object.assign( function ( options ) {
				return send.call( this, Object.assign( {}, options, { signal: undefined } ) );
			}, send );
		} );
		const jobLists = () => lookups.filter( ( name ) => 'jobs' === name ).length;
		await expect.poll( jobLists ).toBe( 1 );
		await settled();
		const last = LOOKUP_MS / POLL_MS;
		for ( let lookup = 2; lookup < last; lookup++ ) {
			await page.clock.runFor( POLL_MS );
			await settled();
			expect( jobLists() ).toBe( lookup );
		}
		hold = true;
		await page.clock.runFor( POLL_MS );
		await expect.poll( () => release ).not.toBeNull();
		await page.clock.runFor( POLL_MS );
		await expectListUnread( page, staged );
		// The answer arrives after the bound.
		const navigations = [];
		page.on( 'request', ( request ) => request.isNavigationRequest() && navigations.push( request.url() ) );
		const where = page.url();
		release();
		await expect.poll( () => late ).toBe( true );
		await settled();
		expect( navigations ).toEqual( [] );
		expect( page.url() ).toBe( where );
		await expectListUnread( page, staged );
		await page.clock.runFor( LOOKUP_MS );
		await page.evaluate( () => 0 );
		expect( lookups ).toHaveLength( 2 * last );
	} finally {
		if ( release ) {
			release();
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'a lookup for the job of a lost confirmation that gets a list without the job ends the search at once', async ( { page } ) => {
	// The first lookup gets a list of jobs without a job of the confirmation: the page says at once
	// that no job of this confirmation is listed, as before, and neither looks again nor says at
	// LOOKUP_MS that it could not read the list.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	try {
		const { staged, lookups } = await loseConfirmationOnClock( page, ( route, name ) => 'jobs' === name ? route.fulfill( { json: { jobs: [] } } ) : answerInMaintenance( route ) );
		await expect( staged ).toContainText( 'no job of this confirmation is listed' );
		await page.clock.runFor( LOOKUP_MS );
		await page.evaluate( () => 0 );
		await expect( staged ).toContainText( 'no job of this confirmation is listed' );
		await expect( staged ).not.toContainText( 'could not read the list of jobs' );
		expect( lookups ).toEqual( [ 'status', 'jobs' ] );
	} finally {
		fs.writeFileSync( file, original );
	}
} );

test( 'a lookup for the job of a lost confirmation goes on where the system time jumped past LOOKUP_MS while timers stood still', async ( { page } ) => {
	// As after the computer slept: the page's system time moves past the bound and its timers do
	// not run. The lookup under way fails, the next one begins POLL_MS later on the timers' clock and
	// finds the job of the confirmation, which the page follows. Before, the page compared the system
	// time with the bound and began no next lookup, while the bound's timer had minutes to run: for
	// that time it said that it asked again every few seconds, and asked nothing.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	let hold = true;
	let release = null;
	let found = null;
	try {
		const { staged, lookups, settled, confirmation } = await loseConfirmationOnClock( page, async ( route, name ) => {
			if ( 'jobs' === name && hold ) {
				hold = false;
				await new Promise( ( resolve ) => {
					release = resolve;
				} );
			}
			if ( 'jobs' === name && found ) {
				return route.fulfill( { json: { jobs: [ found ] } } );
			}
			return answerInMaintenance( route );
		} );
		const { digest } = await confirmation;
		await expect.poll( () => release ).not.toBeNull();
		await page.clock.setSystemTime( await page.evaluate( () => Date.now() ) + LOOKUP_MS + ( 60 * 1000 ) );
		release();
		await settled();
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		expect( lookups ).toEqual( [ 'status', 'jobs' ] );
		found = { id: '20991231T235959Z-0c0c0c', type: 'apply', created_at: 4102444800, digest };
		await page.clock.runFor( POLL_MS );
		await expect( page, 'the page follows the job that the next lookup finds' ).toHaveURL( ( current ) => found.id === current.searchParams.get( 'job' ) );
		expect( lookups ).toEqual( [ 'status', 'jobs', 'status', 'jobs' ] );
	} finally {
		if ( release ) {
			release();
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'a lookup for the job of a lost confirmation follows the job with the digest of its review, not another one of its type and time', async ( { page } ) => {
	// The first lookup gets WordPress's maintenance page. In the second, the status names an active
	// job of the confirmation's type, created after the review, with another digest, as one that
	// another session started from another review; the list has that job first and then one with
	// the review's digest. The page follows the second. Before, it took any job of the type created
	// no earlier than the review, and followed the active one.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	let answers = null;
	try {
		const { lookups, settled, confirmation } = await loseConfirmationOnClock( page, ( route, name ) => answers ? route.fulfill( { json: answers[ name ] } ) : answerInMaintenance( route ) );
		const { digest } = await confirmation;
		await expect.poll( () => lookups ).toEqual( [ 'status', 'jobs' ] );
		await settled();
		const other = { id: '20991231T235959Z-0c0c0d', type: 'apply', created_at: 4102444800, digest: ( 'f' === digest[ 0 ] ? 'e' : 'f' ) + digest.slice( 1 ) };
		const own = { id: '20991231T235958Z-0c0c0c', type: 'apply', created_at: 4102444799, digest };
		answers = { status: { active_job: other }, jobs: { jobs: [ other, own ] } };
		await page.clock.runFor( POLL_MS );
		await expect( page, 'the page follows the job with the review\'s digest' ).toHaveURL( ( current ) => own.id === current.searchParams.get( 'job' ) );
		expect( lookups ).toEqual( [ 'status', 'jobs', 'status', 'jobs' ] );
	} finally {
		fs.writeFileSync( file, original );
	}
} );

test( 'a search for the job of a lost confirmation ends without a word once "Inspect again" has replaced its review', async ( { page } ) => {
	// A stored preview, as one that a background job of this tab finished, is confirmed, and the
	// answer to the confirmation is lost. While the page looks for the job, "Inspect again" replaces
	// the review with a new inspection, which the test holds. Then the list of the lookup under way
	// names the job of the confirmation: the page stays on the new inspection, which keeps the busy
	// marker, looks no more and says nothing at LOOKUP_MS. Before, the search went on: it followed
	// the job away from the new review, and where it ended without one, it cleared the busy marker.
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	const plan = '20991231T235957Z-0c0c0a';
	const isApplyPlan = ( requestURL ) => /\/restores\/[^/?&]+\/apply-plan(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	const lookups = [];
	let holdInspection = false;
	let inspection = null;
	let list = null;
	let own = null;
	try {
		await page.clock.install();
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
		const preview = staged.getByRole( 'button', { name: 'Preview live file changes' } );
		fs.writeFileSync( file, 'Changed before the confirmation of a stored preview whose answer is lost.\n' );
		// The tab keeps the ID of the background preview that it began, which finished a minute ago.
		const restore = ( await staged.textContent() ).match( /\d{8}T\d{6}Z-[0-9a-f]{6}/ )[ 0 ];
		await page.evaluate( ( [ id, job ] ) => globalThis.sessionStorage.setItem( 'backups-for-restic-plan:' + globalThis.backupsForRestic.pageUrl + ':/restores/' + encodeURIComponent( id ), job ), [ restore, plan ] );
		const finished = Math.floor( Date.now() / 1000 ) - 60;
		await page.route( ( url ) => decodeURIComponent( url.href ).includes( '/backups-for-restic/v1/jobs/' + plan ), ( route ) => route.fulfill( { json: { job: { id: plan, type: 'file_plan', state: 'succeeded', created_at: finished - 60, finished_at: finished } } } ) );
		await page.route( isApplyPlan, async ( route ) => {
			const body = route.request().postDataJSON();
			if ( plan === body.plan_job ) {
				// The pages of the stored preview: the live site as it is now.
				return route.fulfill( { response: await route.fetch( { postData: JSON.stringify( { ...body, plan_job: null } ) } ) } );
			}
			if ( holdInspection ) {
				holdInspection = false;
				await new Promise( ( resolve ) => {
					inspection = resolve;
				} );
			}
			return route.fallback();
		} );
		await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
		await preview.click();
		await expect( staged ).toContainText( 'This preview was finished on' );
		await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
		let sent;
		const confirmation = new Promise( ( resolve ) => {
			sent = resolve;
		} );
		await page.route( isLiveApply, ( route ) => {
			sent( route.request().postDataJSON() );
			return route.abort( 'connectionreset' );
		}, { times: 1 } );
		await page.route( isJobLookup, async ( route ) => {
			const name = decodeURIComponent( route.request().url() ).includes( '/v1/jobs' ) ? 'jobs' : 'status';
			lookups.push( name );
			if ( 'jobs' === name && null === list ) {
				await new Promise( ( resolve ) => {
					list = resolve;
				} );
				return route.fulfill( { json: { jobs: [ own ] } } );
			}
			return answerInMaintenance( route );
		} );
		const calls = await listCalls( page );
		await pauseClock( page );
		await confirmLiveChange( staged, 'Apply to live site', new URL( page.url() ).origin, ADMIN.password );
		const { digest } = await confirmation;
		own = { id: '20991231T235959Z-0c0c0c', type: 'apply', created_at: 4102444800, digest };
		await expect.poll( () => list ).not.toBeNull();
		await expect( preview ).toHaveAttribute( 'aria-disabled', 'true' );
		// "Inspect again" replaces the review while the page looks for the job.
		holdInspection = true;
		await staged.getByRole( 'button', { name: 'Inspect again' } ).click();
		await expect.poll( () => inspection ).not.toBeNull();
		await expect( staged ).toContainText( 'Inspecting files…' );
		const navigations = [];
		page.on( 'request', ( request ) => request.isNavigationRequest() && navigations.push( request.url() ) );
		const where = page.url();
		list();
		// The list has been answered and handled: only the new inspection is under way.
		const open = () => calls().then( ( counted ) => counted.open, ( error ) => {
			if ( page.url() !== where || String( error.message ).includes( 'navigation' ) ) {
				return 'navigated away';
			}
			throw error;
		} );
		await expect.poll( open, { message: 'the page stays on the new inspection', intervals: [ 10 ] } ).toBe( 1 );
		expect( navigations ).toEqual( [] );
		expect( page.url() ).toBe( where );
		await expect( staged ).toContainText( 'Inspecting files…' );
		await expect( preview ).toHaveAttribute( 'aria-disabled', 'true' );
		await page.clock.runFor( LOOKUP_MS );
		await page.evaluate( () => 0 );
		expect( lookups ).toEqual( [ 'status', 'jobs' ] );
		await expect( staged ).not.toContainText( 'could not read the list of jobs' );
		await expect( preview ).toHaveAttribute( 'aria-disabled', 'true' );
		// The new inspection goes on and shows its review, which is not a stored one.
		inspection();
		await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
		await expect( staged ).not.toContainText( 'This preview was finished on' );
		await expect( preview ).toHaveAttribute( 'aria-disabled', 'false' );
		await expect( staged.getByRole( 'button', { name: 'Apply to live site', exact: true } ) ).toBeEnabled();
		expect( navigations ).toEqual( [] );
	} finally {
		if ( list ) {
			list();
		}
		if ( inspection ) {
			inspection();
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'the browser that confirmed a live apply whose answer was lost follows the job at once in its maintenance and cancels it there', async ( { page } ) => {
	// The review set the control of this login session as the browser's cookie, which becomes the
	// control of the job that its confirmation starts (GitHub issue #93). The server accepts the
	// confirmation, and a proxy answers with an error page of its own: the answer is lost, and the
	// browser keeps what it held before it. The job is held in its maintenance. On the page's clock,
	// the first lookup gets through that maintenance and finds the job: the page follows it without
	// waiting, shows its progress, and cancels it there. Before, each request of the page got
	// WordPress's maintenance page until the maintenance had ended: the page could neither follow
	// the job nor cancel it.
	await page.clock.install();
	await page.route( '**/*', ( route ) => route.fallback() );
	await openBackups( page, 'restores' );
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	const url = new URL( page.url() ).origin;
	const marker = path.join( siteRoot(), '.maintenance' );
	let maintenance = null;
	let job = null;
	let ended = false;
	try {
		fs.writeFileSync( file, 'Changed before an apply whose answer is lost after its review gave the control.\n' );
		await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
		await staged.getByRole( 'button', { name: 'Preview live file changes' } ).click();
		await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
		maintenance = holdMaintenance();
		let held = false;
		let answered = null;
		await page.route( isLiveApply, async ( route ) => {
			const nonce = route.request().headers()[ 'x-wp-nonce' ];
			// The browser keeps what it held before the confirmation: no cookie of the lost answer
			// reaches it, also not through route.fetch(), which keeps the cookies of an answer.
			const before = await page.context().cookies();
			const response = await route.fetch();
			answered = await response.json();
			await page.context().clearCookies();
			await page.context().addCookies( before );
			held = await maintenance.held;
			job = { id: answered.job.id, token: answered.control_token || await controlCookie( page ), nonce };
			await route.fulfill( { status: 504, contentType: 'text/html', body: '<html><body>Gateway Timeout</body></html>' } );
		}, { times: 1 } );
		await pauseClock( page );
		await confirmLiveChange( staged, 'Apply to live site', url, ADMIN.password );
		await expect.poll( () => job, { message: 'the server accepts the confirmation and starts a job', timeout: 60 * 1000 } ).not.toBeNull();
		expect( held, 'the job is held in its maintenance' ).toBe( true );
		// No timer of the page has run: the first lookup found the job in its maintenance.
		await expect( page, 'the page follows the job at once' ).toHaveURL( ( current ) => job.id === current.searchParams.get( 'job' ), { timeout: 30 * 1000 } );
		expect( fs.existsSync( marker ), 'the job still holds the site in maintenance' ).toBe( true );
		const cookie = ( await page.context().cookies() ).find( ( entry ) => 'bfr_file_control' === entry.name );
		expect( cookie, 'the review gave the control as a cookie that no script reads' ).toMatchObject( { httpOnly: true, sameSite: 'Strict', path: '/' } );
		expect( answered.control_token, 'the answer does not repeat it where script reads it' ).toBeUndefined();
		const cancel = page.getByRole( 'button', { name: 'Cancel', exact: true } );
		await expect( cancel ).toBeVisible();
		await cancel.click();
		await expect( page.getByText( 'Cancellation requested.' ) ).toBeVisible();
		// The job's next tick, which the page's next request for it brings, ends it.
		await maintenance.release();
		await expect.poll( async () => {
			await page.clock.runFor( POLL_MS );
			return notice( page, 'info', 'Cancelled' ).isVisible();
		}, { message: 'the job ends as cancelled', timeout: 60 * 1000 } ).toBe( true );
		await expect( page.locator( '.bfr-apply-stopped' ) ).toHaveText( 'The apply stopped before it changed any live file.' );
		expect( fs.existsSync( marker ) ).toBe( false );
		ended = true;
	} finally {
		if ( maintenance ) {
			await maintenance.release();
		}
		if ( job && ! ended ) {
			try {
				await endLiveJob( page, url, job );
			} catch ( error ) {
				await test.info().attach( 'clean-up after the failure', { body: String( error.stack || error ), contentType: 'text/plain' } );
			}
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'a confirmation whose browser holds no control of its job, as after a review of the version before, looks again while its job keeps the site in maintenance and follows the job once that has ended', async ( { page } ) => {
	// The server accepts the confirmation, and a proxy answers with an error page of its own, as
	// in the test of live apply and undo below. The browser holds no control of the job, as after
	// a review that set none (one of the version before, or one made while the browser held the
	// control of another job at work): the test removes the cookie that the review set before it
	// confirms, and the one that the answer to the confirmation sets, which the lost answer does
	// not bring. Here the job is held in its maintenance, in which WordPress answers each request
	// of the page with its maintenance page. The page looks again POLL_MS after each lookup and
	// follows the job once the maintenance has ended. Before, it said after its first lookup that
	// no job of the confirmation was listed and asked no more, as in CI on 2026-11-30.
	await page.route( '**/*', ( route ) => route.fallback() );
	await openBackups( page, 'restores' );
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	const url = new URL( page.url() ).origin;
	const answers = [];
	page.on( 'response', ( response ) => {
		if ( isJobLookup( new URL( response.url() ) ) ) {
			answers.push( response.status() );
		}
	} );
	let maintenance = null;
	let job = null;
	let undoJob = null;
	let ended = false;
	try {
		fs.writeFileSync( file, 'Changed before an apply whose answer is lost.\n' );
		await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
		await staged.getByRole( 'button', { name: 'Preview live file changes' } ).click();
		await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
		maintenance = holdMaintenance();
		let held = false;
		await page.route( isLiveApply, async ( route ) => {
			const nonce = route.request().headers()[ 'x-wp-nonce' ];
			const response = await route.fetch();
			const answer = await response.json();
			// The confirmation of a login session takes the session's control as the job's and sets
			// it as the cookie, which route.fetch() keeps in the browser: the test's own requests for
			// the job send it, and the browser loses it, as the lost answer does not bring it.
			const token = answer.control_token || await controlCookie( page );
			await page.context().clearCookies( { name: 'bfr_file_control' } );
			held = await maintenance.held;
			job = { id: answer.job.id, token, nonce };
			await route.fulfill( { status: 504, contentType: 'text/html', body: '<html><body>Gateway Timeout</body></html>' } );
		}, { times: 1 } );
		// The review's control goes, as from a review that set none.
		await page.context().clearCookies( { name: 'bfr_file_control' } );
		await confirmLiveChange( staged, 'Apply to live site', url, ADMIN.password );
		await expect.poll( () => job, { message: 'the server accepts the confirmation and starts a job', timeout: 60 * 1000 } ).not.toBeNull();
		expect( held, 'the job is held in its maintenance' ).toBe( true );
		// Two lookups, each of the status and of the jobs, get WordPress's maintenance page.
		await expect.poll( () => answers.filter( ( status ) => 503 === status ).length, { message: 'the page looks again', timeout: 30 * 1000 } ).toBeGreaterThanOrEqual( 4 );
		await expect( staged ).toContainText( 'This page asks again every few seconds and offers nothing meanwhile.' );
		expect( new URL( page.url() ).searchParams.get( 'job' ) ).toBeNull();
		// The maintenance ends: the lock goes, and the job's own control requests take it to its end.
		await maintenance.release();
		await finishLiveJob( page, url, job );
		await expect( page, 'the page follows the job once the site answers' ).toHaveURL( ( current ) => job.id === current.searchParams.get( 'job' ), { timeout: 30 * 1000 } );
		await expect( notice( page, 'success', 'Finished successfully.' ) ).toBeVisible( { timeout: 120 * 1000 } );
		// The apply is undone, so that the tests after this one find no apply of it to undo. The
		// answer to the undo's confirmation is kept for the clean-up, as the apply's is.
		const undo = page.locator( 'section.bfr-card' ).filter( { hasText: 'Preview undo' } );
		await page.route( isUndoConfirmation, async ( route ) => {
			const nonce = route.request().headers()[ 'x-wp-nonce' ];
			const response = await route.fetch();
			if ( 201 === response.status() ) {
				const answer = await response.json();
				undoJob = { id: answer.job.id, token: answer.control_token || await controlCookie( page ), nonce };
			}
			await route.fulfill( { response } );
		}, { times: 1 } );
		await undo.getByRole( 'button', { name: 'Preview undo' } ).click();
		await confirmLiveChange( undo, 'Undo live file changes', url, ADMIN.password );
		await expect( notice( page, 'success', 'The apply is fully undone' ) ).toBeVisible( { timeout: 120 * 1000 } );
		ended = true;
	} finally {
		if ( maintenance ) {
			await maintenance.release();
		}
		// Where the test did not reach its end, as after an assertion that failed, the clean-up
		// leaves the site without an apply of it to undo, as the server has it (cleanUpLiveApply()),
		// before the file is put back: the tests after this one find none. A clean-up that fails is
		// attached to the test, so that the failure that came first stands.
		if ( job && ! ended ) {
			try {
				await cleanUpLiveApply( page, url, job, undoJob );
			} catch ( error ) {
				await test.info().attach( 'clean-up after the failure', { body: String( error.stack || error ), contentType: 'text/plain' } );
			}
		}
		fs.writeFileSync( file, original );
	}
} );

test( 'live apply and undo require a current preview and confirmation', async ( { page } ) => {
	// Request interception stays on for the whole test. When the last route of a page ends,
	// used up or removed, Playwright switches interception off, and a request that the page
	// sends in that moment can stay paused in the browser for good, neither sent nor failed.
	// This route lets every request pass and is never the last one.
	await page.route( '**/*', ( route ) => route.fallback() );
	await openBackups( page, 'restores' );
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: 'Download ZIP' } );
	const file = siteRoot() + '/license.txt';
	const original = fs.readFileSync( file );
	const revision = 'Local change on the disposable test site.\n';
	const url = new URL( page.url() ).origin;
	async function confirm( form, label, address, password ) {
		await form.getByLabel( 'I have reviewed these changes to the live site.' ).check();
		await form.getByLabel( 'Type the site address to confirm' ).fill( address );
		await form.getByLabel( 'Your WordPress password' ).fill( password );
		await form.getByRole( 'button', { name: label, exact: true } ).click();
	}

	try {
		await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
		const preview = staged.getByRole( 'button', { name: 'Preview live file changes' } );
		// The live file is as the snapshot holds it: the review keeps it and says why in words.
		await preview.click();
		await expect( staged.getByRole( 'cell', { name: 'Same content as the live file', exact: true } ) ).toBeVisible();
		await expect( staged.getByRole( 'cell', { name: 'identical_contents', exact: true } ) ).toHaveCount( 0 );
		await expect( staged.getByRole( 'button', { name: 'Apply to live site' } ) ).toHaveCount( 0 );

		fs.writeFileSync( file, 'Before the preview.\n' );
		await page.route( ( requestURL ) => decodeURIComponent( requestURL.href ).includes( '/apply-plan' ), async ( route ) => {
			const response = await route.fetch();
			const plan = await response.json();
			await route.fulfill( { response, json: { ...plan, required_bytes: 1048576, available_bytes: 0, enough_space: false, applicable: false } } );
		}, { times: 1 } );
		await preview.click();
		await expect( staged.locator( '.bfr-file-space' ) ).toContainText( '1.0 MB' );
		await expect( staged ).toContainText( 'There is too little disk space for these file changes.' );
		await expect( staged.getByRole( 'button', { name: 'Apply to live site' } ) ).toHaveCount( 0 );

		await preview.click();
		await expect( staged.locator( '.bfr-file-space' ) ).toContainText( 'Available disk space' );
		await expect( staged.getByRole( 'cell', { name: 'Replace file', exact: true } ) ).toBeVisible();
		// What the review does as a whole stands above the confirmation.
		await expect( staged.locator( '.bfr-apply-totals' ) ).toContainText( 'To create: 0 files and 0 directories. To replace: 1.' );

		const apply = 'Apply to live site';
		await confirm( staged, apply, url + '/another-site', ADMIN.password );
		await expect( staged ).toContainText( 'type the exact site address' );
		await confirm( staged, apply, url, 'incorrect' );
		await expect( staged ).toContainText( 'Your WordPress password was not correct.' );

		fs.writeFileSync( file, revision );
		await confirm( staged, apply, url, ADMIN.password );
		await expect( staged ).toContainText( 'review a fresh preview', { ignoreCase: true } );
		expect( fs.readFileSync( file, 'utf8' ) ).toBe( revision );

		await preview.click();
		// The answer to the confirmation is lost before the request reaches the server: no job
		// started, and the page says that the request may still have been accepted.
		const isApply = ( requestURL ) => /\/restores\/[^/?&]+\/apply(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
		await page.route( isApply, ( route ) => route.abort( 'connectionreset' ), { times: 1 } );
		await confirm( staged, apply, url, ADMIN.password );
		await expect( staged ).toContainText( 'The request may still have been accepted' );
		expect( fs.readFileSync( file, 'utf8' ) ).toBe( revision );
		// The server accepts the confirmation, and a proxy answers with an error page of its own:
		// the page finds the job that the confirmation started and follows it. The status, which
		// it asks first, cannot be read either, so it finds the job in the list of jobs. The route
		// of the status is in place before the confirmation, loses the first request once the
		// server has accepted it and lets every other one pass.
		let started = null;
		let accepted = false;
		let lost = 0;
		const isStatus = ( requestURL ) => /\/backups-for-restic\/v1\/status(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
		const loseStatus = ( route ) => {
			if ( ! accepted ) {
				return route.fallback();
			}
			accepted = false;
			lost++;
			return route.abort( 'connectionreset' );
		};
		await page.route( isStatus, loseStatus );
		await page.route( isApply, async ( route ) => {
			const response = await route.fetch();
			started = ( await response.json() ).job.id;
			accepted = true;
			await route.fulfill( { status: 504, contentType: 'text/html', body: '<html><body>Gateway Timeout</body></html>' } );
		}, { times: 1 } );
		await confirm( staged, apply, url, ADMIN.password );
		await expect.poll( () => started, { message: 'the server accepts the confirmation and starts a job', timeout: 60000 } ).not.toBeNull();
		await expect( page, 'the page follows the job that the confirmation started' ).toHaveURL( ( current ) => started === current.searchParams.get( 'job' ), { timeout: 60000 } );
		expect( lost, 'requests for the status lost after the server accepted the confirmation' ).toBe( 1 );
		await page.unroute( isStatus, loseStatus );
		await expect.poll( () => fs.readFileSync( file ), { timeout: 120000 } ).toEqual( original );
		await expect( notice( page, 'success', 'Finished successfully.' ) ).toBeVisible( { timeout: 120000 } );

		// The undo of the apply needs the staged files: they are kept, and the page says until when.
		await staged.getByRole( 'button', { name: 'Delete staged files' } ).click();
		await staged.getByRole( 'button', { name: 'Confirm deletion' } ).click();
		await expect( staged ).toContainText( 'These staged files are kept until ' );
		await expect( staged ).not.toContainText( 'This restore is still running.' );

		// Reading the lists again keeps an open review and what was typed into it. The page
		// follows the apply once more, held as running until the review is open.
		let hold = true;
		const isFollowed = ( requestURL ) => decodeURIComponent( requestURL.href ).includes( '/jobs/' + started );
		await page.route( isFollowed, async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: hold && answer.job ? { ...answer, job: { ...answer.job, state: 'running' } } : answer } );
		} );
		await page.reload();
		const undo = page.locator( 'section.bfr-card' ).filter( { hasText: 'Preview undo' } );
		await undo.getByRole( 'button', { name: 'Preview undo' } ).click();
		const address = undo.getByLabel( 'Type the site address to confirm' );
		await address.fill( url );
		const isList = ( name ) => ( response ) => 'GET' === response.request().method() && new RegExp( 'backups-for-restic/v1/' + name + '(?:[?&]|$)' ).test( decodeURIComponent( response.url() ) );
		const reread = Promise.all( [ page.waitForResponse( isList( 'undo' ), { timeout: 60 * 1000 } ), page.waitForResponse( isList( 'restores' ), { timeout: 60 * 1000 } ) ] );
		hold = false;
		await reread;
		await expect( notice( page, 'success', 'Finished successfully.' ) ).toBeVisible();
		// The answers are handled in the page before a script of the test runs there.
		await page.evaluate( () => 0 );
		await expect( address ).toHaveValue( url );
		await expect( undo.locator( '.bfr-file-actions' ) ).toBeVisible();
		await page.unroute( isFollowed );

		await confirm( undo, 'Undo live file changes', url, ADMIN.password );
		await expect.poll( () => fs.readFileSync( file, 'utf8' ), { timeout: 120000 } ).toBe( revision );
		// The file can be back before the answer to the confirmation arrives; the page then opens
		// the undo's job, and a click on the page that it leaves is lost. The test goes on once
		// the page shows how the undo ended.
		await expect( notice( page, 'success', 'The apply is fully undone' ) ).toBeVisible( { timeout: 120000 } );
	} finally {
		fs.writeFileSync( file, original );
	}

	await staged.getByRole( 'button', { name: 'Delete staged files' } ).click();
	await staged.getByRole( 'button', { name: 'Keep files' } ).click();
	await staged.getByRole( 'button', { name: 'Delete staged files' } ).click();
	await staged.getByRole( 'button', { name: 'Confirm deletion' } ).click();
	await expect( page.getByText( 'No staged files.', { exact: false } ) ).toBeVisible();
	await page.getByRole( 'link', { name: 'Snapshots', exact: true } ).click();
	const rows = page.locator( 'table.bfr-snapshots tbody tr' );
	await unlocked( page, rows.first() );
	await expect( rows ).toHaveCount( 1 );
} );

test( 'settings are saved, refused when invalid, and the recovery kit needs the WordPress password', async ( { page } ) => {
	await openBackups( page, 'settings' );
	const daily = page.getByLabel( 'Keep one snapshot per day, for this many days' );
	await expect( daily ).toHaveValue( '7' );
	await daily.fill( '9' );
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( notice( page, 'success', 'Settings saved.' ) ).toBeVisible();
	await page.reload();
	await expect( page.getByLabel( 'Keep one snapshot per day, for this many days' ) ).toHaveValue( '9' );

	// A retention window of nothing would let the next forget remove every snapshot.
	const within = page.getByLabel( 'Keep every snapshot of the last' );
	await within.fill( '0d' );
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( notice( page, 'error', 'Some settings are not valid.' ) ).toBeVisible();
	await expect( page.locator( '.bfr-field' ).filter( { has: within } ).locator( '.bfr-error' ) ).not.toBeEmpty();
	await page.reload();
	await expect( page.getByLabel( 'Keep every snapshot of the last' ) ).toHaveValue( '2d' );

	// The recovery kit shows the repository password: only to somebody who knows the WordPress password.
	const password = page.getByLabel( 'Your WordPress password', { exact: true } );
	await password.fill( 'not the password' );
	await page.getByRole( 'button', { name: 'Show recovery kit' } ).click();
	await expect( notice( page, 'error', 'Your WordPress password was not correct.' ) ).toBeVisible();
	await expect( page.locator( '.bfr-kit' ) ).toHaveCount( 0 );
	await page.getByLabel( 'Your WordPress password', { exact: true } ).fill( ADMIN.password );
	await page.getByRole( 'button', { name: 'Show recovery kit' } ).click();
	await expect( page.locator( '.bfr-kit textarea' ) ).toHaveValue( /RESTIC_PASSWORD='[A-Za-z0-9_-]{32}'/ );

	// That it was shown is on record, and so are the downloads of restored files.
	await page.reload();
	await expect( page.locator( '.bfr-kit-views' ) ).toContainText( /The recovery kit was last shown on .+ to admin\./ );
	await expect( page.locator( '.bfr-download-grants' ) ).toContainText( /: admin asked for the ZIP of restore \d{8}T\d{6}Z-[0-9a-f]{6}\./ );
	await expect( page.locator( '.bfr-download-grants' ) ).toContainText( /: admin asked for \/.*\/license\.txt from restore / );
} );

test( 'the passwords and the CA certificate can be entered again in the settings', async ( { page } ) => {
	const server = repositoryServer();
	await openBackups( page, 'settings' );
	await expect( page.getByText( server.url ) ).toBeVisible();

	// The repository password, from the recovery kit: the forms below need it.
	await page.getByLabel( 'Your WordPress password', { exact: true } ).fill( ADMIN.password );
	await page.getByRole( 'button', { name: 'Show recovery kit' } ).click();
	const kit = await page.locator( '.bfr-kit textarea' ).inputValue();
	const repositoryPassword = kit.match( /RESTIC_PASSWORD='([A-Za-z0-9_-]{32})'/ )[ 1 ];

	// REST password: only one that the server accepts is saved.
	await page.getByLabel( 'New REST password' ).fill( 'not the password' );
	await page.getByRole( 'button', { name: 'Test and save' } ).click();
	await expect( notice( page, 'error', 'The repository server rejected the username or password.' ) ).toBeVisible( { timeout: 60 * 1000 } );
	const saveRestPassword = async () => {
		await page.getByLabel( 'New REST password' ).fill( server.password );
		await page.getByRole( 'button', { name: 'Test and save' } ).click();
	};
	await until( page, saveRestPassword, 'success', 'The server accepted the password. It is saved.' );

	// CA certificate: without it the server's certificate is unknown again.
	await expect( page.getByText( 'A certificate is uploaded.' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Remove certificate' } ).click();
	await expect( notice( page, 'success', 'The certificate is removed.' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Remove certificate' } ) ).toHaveCount( 0 );
	await page.getByLabel( 'New REST password' ).fill( server.password );
	await page.getByRole( 'button', { name: 'Test and save' } ).click();
	await expect( notice( page, 'error', 'The repository server could not be reached.' ) ).toBeVisible( { timeout: 120 * 1000 } );
	await page.getByLabel( 'CA certificate of the server (PEM)' ).fill( 'not a certificate' );
	await page.getByRole( 'button', { name: 'Upload certificate' } ).click();
	await expect( notice( page, 'error', 'This is not a valid PEM certificate.' ) ).toBeVisible();
	await page.getByLabel( 'CA certificate of the server (PEM)' ).fill( server.certificate );
	await page.getByRole( 'button', { name: 'Upload certificate' } ).click();
	await expect( notice( page, 'success', 'The certificate is uploaded.' ) ).toBeVisible();
	await until( page, saveRestPassword, 'success', 'The server accepted the password. It is saved.' );

	// Repository password: needs the WordPress password, and a wrong one fails the unlock.
	await page.getByLabel( 'Repository password', { exact: true } ).fill( repositoryPassword );
	await page.getByLabel( 'Confirm with your WordPress password' ).fill( 'not the password' );
	await page.getByRole( 'button', { name: 'Unlock with this password' } ).click();
	await expect( notice( page, 'error', 'Your WordPress password was not correct.' ) ).toBeVisible();
	const unlockWith = ( password ) => async () => {
		await page.getByLabel( 'Repository password', { exact: true } ).fill( password );
		await page.getByLabel( 'Confirm with your WordPress password' ).fill( ADMIN.password );
		await page.getByRole( 'button', { name: 'Unlock with this password' } ).click();
	};
	await until( page, unlockWith( 'not the password of this repository' ), 'error', 'The repository password is wrong.' );
	await until( page, unlockWith( repositoryPassword ), 'success', 'The repository is unlocked with this password.' );

	// The site works with its repository as before.
	await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Snapshots', exact: true } ).click();
	await expect( page.locator( 'table tbody tr' ) ).toHaveCount( 1 );
} );

test( 'the browser checks the working directory where the site cannot request itself', async ( { page } ) => {
	noLoopback( true );
	try {
		const reported = page.waitForResponse( ( response ) => response.url().includes( 'environment%2Fprobe%2Freport' ) || response.url().includes( 'environment/probe/report' ), { timeout: 120 * 1000 } );
		await openBackups( page, 'environment' );
		// The script asked for a probe file, requested it from here and reported the refusal.
		expect( ( await ( await reported ).json() ).exposed ).toBe( false );
		const checks = page.locator( '.bfr-checks' );
		await expect( checks ).toContainText( 'The working directory is protected' );
		await expect( checks ).not.toContainText( 'could not be verified' );
		await expect( page.locator( '.bfr-check.bfr-critical' ) ).toHaveCount( 0 );
	} finally {
		noLoopback( false );
	}
	// With requests to itself the site finds the same on its own.
	await page.getByRole( 'button', { name: 'Check again' } ).click();
	await expect( page.locator( '.bfr-checks' ) ).toContainText( 'The working directory is protected' );
} );

test( 'a fresh installation can import a source snapshot and keep its own configuration', async ( { page, browser, request } ) => {
	test.setTimeout( 20 * 60 * 1000 );
	// Read the source repository password from the kit through the regular admin screen.
	await openBackups( page, 'settings' );
	await page.getByLabel( 'Your WordPress password', { exact: true } ).fill( ADMIN.password );
	await page.getByRole( 'button', { name: 'Show recovery kit' } ).click();
	const kit = page.locator( '.bfr-kit textarea' );
	await expect( kit ).toHaveValue( /RESTIC_PASSWORD='[A-Za-z0-9_-]{32}'/ );
	const password = ( await kit.inputValue() ).match( /RESTIC_PASSWORD='([A-Za-z0-9_-]{32})'/ )[ 1 ];
	await page.close();

	const target = await freshSite();
	const context = await browser.newContext( { baseURL: target.url } );
	try {
		const destination = await context.newPage();
		const configFile = path.join( target.root, 'wp-config.php' );
		const configuration = fs.readFileSync( configFile );
		const upload = path.join( target.root, 'wp-content/uploads', SOURCE_UPLOAD );
		const owner = wordpress( target.root,
			'echo wp_insert_user( [ "user_login" => $argv[2], "user_pass" => $argv[3], "user_email" => "destination-owner@example.com", "role" => "administrator" ] );', [ DESTINATION_ADMIN.login, DESTINATION_ADMIN.password ] );
		expect( Number( owner ) ).toBeGreaterThan( 1 );
		publishPost( target.root, 'bfr-migration-destination' );
		await signIn( destination, DESTINATION_ADMIN );
		await openBackups( destination );
		await destination.getByRole( 'button', { name: 'Continue', exact: true } ).click();
		const server = repositoryServer();
		await destination.getByLabel( 'Repository URL' ).fill( server.url );
		await destination.getByLabel( 'REST username' ).fill( server.username );
		await destination.getByLabel( 'REST password' ).fill( server.password );
		await destination.getByLabel( 'CA certificate for a self-signed server (optional, PEM)' ).fill( server.certificate );
		await destination.getByRole( 'button', { name: 'Test connection' } ).click();
		await destination.getByRole( 'button', { name: 'Save and continue' } ).click();
		await destination.getByLabel( 'Repository password', { exact: true } ).fill( password );
		await destination.getByRole( 'button', { name: 'Connect', exact: true } ).click();
		// Connecting derives the key of the repository with scrypt in PHP; the step after it has
		// two minutes to appear, not the 30 seconds of an action.
		await destination.getByLabel( 'I have stored the recovery kit outside this server.' ).check( { timeout: 120000 } );
		await destination.getByRole( 'button', { name: 'Restore from an existing site snapshot' } ).click();
		const row = destination.getByRole( 'button', { name: /Open snapshot/ } ).first();
		await unlocked( destination, row );
		await row.click();
		await expect( destination.locator( '.bfr-manifest' ) ).toContainText( siteRoot() + '/wp-content' );
		await destination.getByRole( 'button', { name: 'Stage site files and rehearse the database restore' } ).click();
		const staged = destination.locator( 'section.bfr-card' ).filter( { hasText: 'Download database rehearsal report' } );
		await expect( staged ).toBeVisible( { timeout: 6 * 60 * 1000 } );
		expect( fs.existsSync( upload ) ).toBe( false );
		await staged.getByRole( 'button', { name: 'Inspect database rehearsal' } ).click();
		await expect( staged.getByRole( 'button', { name: 'Close database rehearsal' } ) ).toBeFocused();
		const options = staged.locator( '.bfr-database-tables tbody tr' ).filter( { has: destination.getByRole( 'cell', { name: 'wp_options', exact: true } ) } );
		await expect( options ).toBeVisible();
		expect( Number( await options.locator( 'td' ).nth( 1 ).innerText() ) ).toBeGreaterThan( 0 );

		// A setting of the receiving installation differs from the source.
		const settings = await context.newPage();
		await openBackups( settings, 'settings' );
		await settings.getByLabel( 'Keep one snapshot per day, for this many days' ).fill( '13' );
		await settings.getByLabel( 'Continue jobs with loopback requests' ).selectOption( 'off' );
		await settings.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( notice( settings, 'success', 'Settings saved.' ) ).toBeVisible();
		async function apply( resume = false, beforeConfirm = null ) {
			await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
			await expect( staged.getByLabel( 'Include wp-config.php in the preview.' ) ).toHaveCount( 0 );
			const preview = staged.getByRole( 'button', { name: 'Preview live file changes' } );
			if ( resume ) {
				const isPlan = ( response ) => response.request().method() === 'POST' && decodeURIComponent( response.url() ).includes( '/apply-plan' );
				const [ queued ] = await Promise.all( [ destination.waitForResponse( ( response ) => isPlan( response ) && 202 === response.status(), { timeout: 60 * 1000 } ), preview.click() ] );
				const id = ( await queued.json() ).job.id;
				await expect( staged.getByRole( 'columnheader', { name: 'Snapshot path' } ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
				await destination.reload();
				await staged.getByText( 'Restore files to the live site', { exact: true } ).click();
				await Promise.all( [
					destination.waitForResponse( ( response ) => isPlan( response ) && 200 === response.status() && response.request().postDataJSON().plan_job === id, { timeout: 60 * 1000 } ),
					preview.click(),
				] );
				// The stored preview is shown as what it is, with the time it was finished, a way to
				// inspect the live site again, and the confirmation.
				const stored = staged.locator( '.bfr-stored-preview' );
				await expect( stored ).toContainText( 'This preview was finished on' );
				await expect( staged.getByRole( 'button', { name: 'Apply to live site' } ) ).toBeVisible();
				const [ again ] = await Promise.all( [
					destination.waitForResponse( ( response ) => isPlan( response ) && 202 === response.status(), { timeout: 60 * 1000 } ),
					stored.getByRole( 'button', { name: 'Inspect again' } ).click(),
				] );
				expect( ( await again.json() ).job.id ).not.toBe( id );
				await expect( staged.getByRole( 'columnheader', { name: 'Snapshot path' } ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
				await expect( staged.locator( '.bfr-stored-preview' ) ).toHaveCount( 0 );
			} else {
				await preview.click();
			}
			await expect( staged.getByRole( 'columnheader', { name: 'Snapshot path' } ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
			// A preview of more than one page says what it does as a whole above the confirmation.
			await expect( staged.locator( '.bfr-apply-totals' ) ).toContainText( /To create: \d+ files and \d+ directories\. To replace: \d+\. Left as they are: [1-9]\d*\. Skipped: \d+\. Refused: 0\./ );
			const actions = staged.locator( '.bfr-file-actions' );
			await expect( actions ).toContainText( /Showing file changes 1–100 of [1-9]\d{3,}\./ );
			const next = actions.getByRole( 'button', { name: 'Next file changes' } );
			const previous = actions.getByRole( 'button', { name: 'Previous file changes' } );
			await next.focus();
			if ( resume ) {
				// A transient page failure keeps the reviewed rows and focused retry control.
				const planURL = ( url ) => decodeURIComponent( url.href ).includes( '/apply-plan' );
				await destination.route( planURL, ( route ) => route.fulfill( { status: 503, json: { code: 'unavailable', message: 'Preview page temporarily unavailable.', data: { status: 503 } } } ), { times: 1 } );
				await next.press( 'Enter' );
				await expect( actions.getByRole( 'status' ) ).toHaveText( 'Preview page temporarily unavailable.' );
				await expect( next ).toBeFocused();
				await expect( actions.locator( 'tbody tr' ) ).toHaveCount( 100 );
			}
			await next.press( 'Enter' );
			await expect( actions.getByRole( 'status' ) ).toHaveText( /Showing file changes 101–200 of / );
			await expect( next ).toBeFocused();
			await previous.focus();
			await previous.press( 'Enter' );
			await expect( actions.getByRole( 'status' ) ).toHaveText( /Showing file changes 1–100 of / );
			await expect( next ).toBeFocused();
			await expect( staged.getByRole( 'columnheader', { name: 'Live path' } ) ).toBeVisible();
			await staged.getByLabel( 'I have reviewed these changes to the live site.' ).check();
			await staged.getByLabel( 'Type the site address to confirm' ).fill( target.url );
			await staged.getByLabel( 'Your WordPress password' ).fill( DESTINATION_ADMIN.password );
			if ( beforeConfirm ) {
				beforeConfirm();
			}
			await staged.getByRole( 'button', { name: 'Apply to live site' } ).click();
		}
		await apply( true );
		// This destination advances only through the open, authenticated control page.
		// The prepared marker is held between ticks, including while cancellation is requested.
		const marker = path.join( target.root, '.maintenance' );
		await expect.poll( () => fs.existsSync( marker ), { timeout: 60000, intervals: [ 50, 100 ] } ).toBe( true );
		const cookie = ( await context.cookies( target.url ) ).find( ( entry ) => entry.name === 'bfr_file_control' );
		expect( cookie ).toMatchObject( { httpOnly: true, sameSite: 'Strict', path: '/' } );
		expect( ( await request.get( target.url + '/' ) ).status() ).toBe( 503 );
		await destination.getByRole( 'button', { name: 'Cancel', exact: true } ).click();
		await expect( notice( destination, 'info', 'Cancelled' ) ).toBeVisible();
		// How far the apply got: what it changed can be undone.
		await expect( destination.locator( '.bfr-apply-stopped' ) ).toHaveText( /^The apply (stopped before it changed any live file\.|completed \d+ of the \d+ file changes? that it attempted before it stopped\. They can be undone on the Restores tab while the recovery window lasts, a change that was interrupted included\.)$/ );
		expect( fs.existsSync( marker ) ).toBe( false );
		expect( ( await request.get( target.url + '/' ) ).status() ).toBe( 200 );
		// A file that the reviewed plan creates appears between the confirmation and the job: the
		// apply stops before its first change and says why, not that another job is running.
		const uploadsDirectory = path.dirname( upload );
		const hadUploads = fs.existsSync( uploadsDirectory );
		await apply( false, () => {
			fs.mkdirSync( uploadsDirectory, { recursive: true } );
			fs.writeFileSync( upload, 'Written on the destination after the review.\n' );
		} );
		await expect( notice( destination, 'error', 'changed after the review, so the apply stopped.' ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
		await expect( notice( destination, 'error', 'Another backup job is still running.' ) ).toHaveCount( 0 );
		await expect( destination.locator( '.bfr-apply-stopped' ) ).toHaveText( 'The apply stopped before it changed any live file.' );
		expect( fs.readFileSync( upload, 'utf8' ) ).toBe( 'Written on the destination after the review.\n' );
		fs.rmSync( upload );
		if ( ! hadUploads ) {
			fs.rmSync( uploadsDirectory, { recursive: true } );
		}
		await apply();
		await expect( notice( destination, 'success', 'Finished successfully.' ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
		expect( fs.readFileSync( upload, 'utf8' ) ).toBe( SOURCE_BYTES );
		expect( fs.readFileSync( configFile ) ).toEqual( configuration );
		await settings.reload();
		await expect( settings.getByLabel( 'Keep one snapshot per day, for this many days' ) ).toHaveValue( '13' );
		// A role whose only difference is a stored denial, which the review has to show as well.
		wordpress( target.root, 'get_role( "editor" )->add_cap( "update_core", false );' );
		const db = staged.locator( 'details' ).filter( { has: destination.getByText( 'Restore tables to the live database', { exact: true } ) } );
		await db.getByText( 'Restore tables to the live database', { exact: true } ).click();
		const [ review ] = await Promise.all( [
			destination.waitForResponse( ( response ) => response.request().method() === 'POST' && decodeURIComponent( response.url() ).includes( '/database/plan' ), { timeout: 120 * 1000 } ),
			db.getByRole( 'button', { name: 'Preview live database changes' } ).click(),
		] );
		expect( review.status() ).toBe( 200 );
		expect( review.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		await expect( db.getByRole( 'status' ).filter( { hasText: 'Database preview ready.' } ) ).toBeVisible();
		await expect( db ).toContainText( 'wp_posts' );
		// What the exchange keeps from this site, and that roles, plugins and events come from the backup.
		await expect( db ).toContainText( 'The exchange keeps only this from the running site:' );
		await expect( db ).toContainText( 'Your user account with all of its user metadata, including your active sessions.' );
		await expect( db ).toContainText( 'Everything else comes from the backup, among it:' );
		await expect( db ).toContainText( 'The user roles and their capabilities, for every account.' );
		const editor = db.locator( 'table.bfr-database-roles tr' ).filter( { hasText: 'editor' } );
		await expect( editor ).toContainText( 'Capabilities change' );
		await expect( editor ).toContainText( 'Denied now, not afterwards:' );
		await expect( editor ).toContainText( 'update_core' );
		await expect( db ).toContainText( 'A denial takes the capability from an account that holds this role together with another role that grants it' );
		const applyDatabase = db.getByRole( 'button', { name: 'Apply database restore', exact: true } );
		if ( '1' === process.env.BFR_E2E_EXPECT_DATABASE_SWAP ) {
			await expect( applyDatabase ).toBeVisible();
			expect( await publicPost( request, target.url, 'bfr-migration-source' ) ).toEqual( [] );
			expect( await publicPost( request, target.url, 'bfr-migration-destination' ) ).toEqual( [ 'bfr-migration-destination' ] );
			async function exchange( area, submit, outcome, advice = null, during = null ) {
				await area.getByLabel( 'I have reviewed these changes to the live site.' ).check();
				await area.getByLabel( 'Type the site address to confirm' ).fill( target.url );
				await area.getByLabel( 'Your WordPress password' ).fill( DESTINATION_ADMIN.password );
				const previous = destination.url();
				// While another tab looks at the job, no tick moves it on: the runner is busy.
				const holder = during ? await holdRunnerLock( target.root ) : null;
				try {
					await submit.click();
					await expect( destination, 'the page follows the job that the confirmation started' ).toHaveURL( ( url ) => url.href !== previous && url.searchParams.has( 'job' ), { timeout: 120 * 1000 } );
					if ( during ) {
						await during( destination.url() );
					}
				} finally {
					await holder?.release();
				}
				if ( advice ) {
					// Only this tab's ticks drive the job, so the advice shows before it ends.
					await expect( destination.getByText( advice ) ).toBeVisible( { timeout: 120 * 1000 } );
				}
				await expect( notice( destination, 'success', outcome ) ).toBeVisible( { timeout: 6 * 60 * 1000 } );
				await settings.reload();
				await expect( settings.getByLabel( 'Keep one snapshot per day, for this many days' ) ).toHaveValue( '13' );
				expect( wordpress( target.root, 'global $wpdb; echo $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name=\x27home\x27" );' ) ).toBe( target.url );
			}
			await db.getByLabel( 'I have reviewed these changes to the live site.' ).check();
			await db.getByLabel( 'Type the site address to confirm' ).fill( target.url );
			await db.getByLabel( 'Your WordPress password' ).fill( 'incorrect-acceptance-password' );
			await applyDatabase.click();
			await expect( db ).toContainText( 'Your WordPress password was not correct.' );
			await expect( db.getByLabel( 'Your WordPress password' ) ).toBeFocused();
			await exchange( db, applyDatabase, 'Database restore applied.' );
			expect( await publicPost( request, target.url, 'bfr-migration-source' ) ).toEqual( [ 'bfr-migration-source' ] );
			expect( await publicPost( request, target.url, 'bfr-migration-destination' ) ).toEqual( [] );
			// The undo on a site whose requests to itself are switched off: only the tab that confirms it
			// runs its exchange, and the review and the tab say so.
			wordpress( target.root, '( new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ) )->settings_store()->update( [ "advanced.loopback_chaining" => "off" ] );' );
			const undo = destination.locator( 'section.bfr-card' ).filter( { has: destination.getByRole( 'button', { name: 'Preview database undo' } ) } );
			await undo.getByRole( 'button', { name: 'Preview database undo' } ).click();
			await expect( undo ).toContainText( 'Everything else comes back with the earlier database, among it:' );
			await expect( undo.locator( 'table.bfr-database-roles tr' ).filter( { hasText: 'editor' } ) ).toContainText( 'Denied afterwards, not now:' );
			await expect( undo ).toContainText( 'This site does not request itself, so nothing in the background starts the request that runs the exchange.' );
			// A single tick may not bring the job to its exchange: the command at a terminal runs it up to there first.
			await expect( undo ).toContainText( 'Or run "wp backups-for-restic tick --until-idle" at a terminal, which runs the job up to its exchange and puts the site into maintenance, and then "wp backups-for-restic tick" when it says so' );
			// Another browser of the same administrator follows the job without its control token:
			// its ticks cannot run the exchange, and it does not say to keep it open for that.
			const other = await browser.newContext( { baseURL: target.url } );
			try {
				const elsewhere = await other.newPage();
				await signIn( elsewhere, DESTINATION_ADMIN );
				await exchange(
					undo,
					undo.getByRole( 'button', { name: 'Undo database restore', exact: true } ),
					'Database restore undone.',
					'Keep this tab open until the database exchange has run: this site does not request itself',
					async ( url ) => {
						await elsewhere.goto( url );
						await expect( elsewhere.getByText( 'Keep this tab open to speed up the job on slow hosts.' ) ).toBeVisible( { timeout: 60 * 1000 } );
						await expect( elsewhere.getByText( 'Keep this tab open until the database exchange has run' ) ).toHaveCount( 0 );
					},
				);
			} finally {
				await other.close();
			}
			expect( await publicPost( request, target.url, 'bfr-migration-destination' ) ).toEqual( [ 'bfr-migration-destination' ] );
			expect( await publicPost( request, target.url, 'bfr-migration-source' ) ).toEqual( [] );
		} else if ( 'mariadb' === process.env.BFR_E2E_EXPECT_DATABASE_SWAP ) {
			await expect( db ).toContainText( 'MariaDB requires a manual live database restore' );
			await expect( applyDatabase ).toHaveCount( 0 );
		}
	} finally {
		await context.close();
		target.remove();
	}
} );

test( 'a running backup is cancelled from the dashboard', async ( { page } ) => {
	// More new data than one tick of twenty seconds gets through on any machine: a request to
	// cancel that arrives once the snapshot is written no longer stops the job.
	addUpload( 'cancelled.bin', 1024 );
	try {
		await openBackups( page );
		await page.getByRole( 'button', { name: 'Back up now' } ).click();
		const running = page.locator( '.bfr-running' );
		await expect( running.locator( '.bfr-step' ) ).toBeVisible( { timeout: 60 * 1000 } );
		// While a job runs, no other can be started.
		await expect( page.getByRole( 'button', { name: 'Back up now' } ) ).toBeDisabled();

		await running.getByRole( 'button', { name: 'Cancel' } ).click();

		// The dashboard comes back with the job in its list, and with the buttons free again.
		const jobs = page.locator( 'table' ).filter( { has: page.getByRole( 'columnheader', { name: 'Result' } ) } );
		await expect( jobs.locator( 'tbody tr' ).first() ).toContainText( 'Cancelled', { timeout: 3 * 60 * 1000 } );
		await expect( page.getByRole( 'button', { name: 'Back up now' } ) ).toBeEnabled();
		await expect( card( page, 'Last backup' ) ).toContainText( /Snapshot [0-9a-f]{8}/ );

		// No snapshot came of it.
		await page.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Snapshots', exact: true } ).click();
		await expect( page.locator( 'table tbody tr' ) ).toHaveCount( 1 );
	} finally {
		removeUpload( 'cancelled.bin' );
	}
} );

test( 'the advice of the tab that confirmed a database change goes back once the site is known to request itself', async ( { page } ) => {
	// The tab follows a job whose answers say first that nothing is known of the site's requests to
	// itself, and then that one arrived, as for a database change in the tab that confirmed it
	// whose first answer came before the confirmation's request did. A backup stands in for it, and
	// another request holds the runner lock while the tab looks, so that no tick ends the backup
	// meanwhile. The answers say that one arrived only once the test has seen the first advice.
	// Before, the advice stayed on the tab and on the command. The backup that the test started, by
	// the ID that its start answered, is cancelled where the test did not see it end, so that the
	// next test finds no job at work; none is where the test started none. A cleanup that leaves it
	// at work is reported with the test's own failure.
	let arrived = false;
	let ended = false;
	let failure = null;
	let started = null;
	page.on( 'response', ( response ) => {
		if ( null === started && 'POST' === response.request().method() && /backups-for-restic\/v1\/jobs(?:[?&]|$)/.test( decodeURIComponent( response.url() ) ) ) {
			started = 201 === response.status() ? response.json().then( ( answer ) => answer.job?.id ?? null, () => null ) : Promise.resolve( null );
		}
	} );
	const isFollowed = ( requestURL ) => /backups-for-restic\/v1\/jobs\/[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	const holder = await holdRunnerLock();
	let held = true;
	try {
		await page.route( isFollowed, async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: answer.job ? { ...answer, job: { ...answer.job, control: true, requests_itself: arrived ? true : null } } : answer } );
		} );
		await openBackups( page );
		await page.getByRole( 'button', { name: 'Back up now' } ).click();
		const running = page.locator( '.bfr-running' );
		await expect( running.getByText( 'Keep this tab open until the database exchange has run: no request that this site sent to itself has arrived during the job' ) ).toBeVisible( { timeout: 60 * 1000 } );
		// The whole sequence at a terminal: one tick returns before the site is in maintenance
		// while the import still runs. Before, the advice named a single tick.
		await expect( running.getByText( 'run "wp backups-for-restic tick --until-idle", then "wp backups-for-restic tick" when it says so.' ) ).toBeVisible();
		arrived = true;
		await expect( running.getByText( 'Keep this tab open to speed up the job on slow hosts.' ) ).toBeVisible( { timeout: 60 * 1000 } );
		await expect( running.getByText( 'Keep this tab open until the database exchange has run' ) ).toHaveCount( 0 );
		await page.unroute( isFollowed );
		held = false;
		await holder.release();
		await running.getByRole( 'button', { name: 'Cancel' } ).click();
		// The test's own backup, by the ID that its start answered: the first row of the list can
		// be the backup that the test before it cancelled. Before, the test took that row for its
		// own, and a cancellation still pending or failed skipped the cleanup.
		const id = null === started ? null : await started;
		expect( id, 'The start of the backup answered its ID.' ).not.toBeNull();
		await expect.poll( () => {
			try {
				return jobState( id );
			} catch ( error ) {
				return 'unreadable: ' + error.message;
			}
		}, { message: 'The backup that the test started is cancelled.', timeout: 3 * 60 * 1000, intervals: [ 1000 ] } ).toBe( 'cancelled' );
		const jobs = page.locator( 'table' ).filter( { has: page.getByRole( 'columnheader', { name: 'Result' } ) } );
		await expect( jobs.locator( 'tbody tr' ).first() ).toContainText( 'Cancelled', { timeout: 60 * 1000 } );
		ended = true;
	} catch ( error ) {
		failure = error;
		throw error;
	} finally {
		if ( held ) {
			await holder.release();
		}
		const id = ended || null === started ? null : await started;
		if ( null !== id ) {
			let left;
			try {
				const state = cancelBackup( id );
				left = [ 'cancelled', 'succeeded', 'failed' ].includes( state ) ? null : 'was ' + state + ' after its cleanup';
			} catch ( error ) {
				left = 'could not be cancelled: ' + error.message;
			}
			if ( null !== left ) {
				const report = 'The backup ' + id + ' that this test started ' + left + '; the next test finds it at work.';
				if ( null === failure ) {
					throw new Error( report );
				}
				failure.message += '\n' + report;
			}
		}
	}
} );

test( 'a files-only snapshot still restores individual files', async ( { page } ) => {
	await openBackups( page, 'settings' );
	await page.getByLabel( 'Back up the database', { exact: true } ).uncheck();
	await page.getByRole( 'button', { name: 'Save settings' } ).click();
	await expect( notice( page, 'success', 'Settings saved.' ) ).toBeVisible();
	await openBackups( page );
	const last = card( page, 'Last backup' );
	const previous = ( await last.innerText() ).match( /Snapshot [0-9a-f]{8}/ )[ 0 ];
	await page.getByRole( 'button', { name: 'Back up now' } ).click();
	await expect( last ).not.toContainText( previous, { timeout: 6 * 60 * 1000 } );
	await expect( last ).toContainText( /Snapshot [0-9a-f]{8}/ );
	const id = ( await last.innerText() ).match( /Snapshot ([0-9a-f]{8})/ )[ 1 ];

	await openBackups( page, 'restores' );
	await page.getByRole( 'link', { name: 'Restore from an existing site snapshot' } ).click();
	const choose = page.getByRole( 'button', { name: 'Open snapshot ' + id } );
	await unlocked( page, choose );
	await choose.click();
	await unlocked( page, page.locator( '.bfr-manifest' ) );
	await expect( notice( page, 'warning', 'This import requires a site manifest and a database backup.' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Stage site files and rehearse the database restore' } ) ).toHaveCount( 0 );

	await openBackups( page, 'snapshots' );
	await unlocked( page, choose );
	await choose.click();
	await unlocked( page, page.locator( '.bfr-manifest' ) );
	for ( const name of siteRoot().split( '/' ).filter( Boolean ) ) {
		const directory = page.locator( '.bfr-entries' ).getByRole( 'button', { name, exact: true } );
		await unlocked( page, directory );
		await directory.click();
	}
	const license = page.getByLabel( 'Select license.txt', { exact: true } );
	await unlocked( page, license );
	await license.check();
	await page.getByRole( 'button', { name: 'Restore to staging' } ).click();
	await expect( notice( page, 'success', 'Restored 1 file to staging' ) ).toBeVisible( { timeout: 120000 } );
	const staged = page.locator( 'section.bfr-card' ).filter( { hasText: id } ).first();
	// A restored file is site content: its download needs the WordPress password.
	await staged.getByLabel( 'WordPress password for downloads' ).fill( ADMIN.password );
	const pending = page.waitForEvent( 'download', { timeout: 60 * 1000 } );
	await staged.getByRole( 'button', { name: 'Download file', exact: true } ).click();
	const downloaded = await pending;
	expect( await downloaded.failure() ).toBeNull();
	expect( fs.readFileSync( await downloaded.path() ) ).toEqual( fs.readFileSync( path.join( siteRoot(), 'license.txt' ) ) );
} );

test( 'a restore of a snapshot that another client forgot says so', async ( { page } ) => {
	await openBackups( page );
	const id = ( await card( page, 'Last backup' ).innerText() ).match( /Snapshot ([0-9a-f]{8})/ )[ 1 ];
	await openBackups( page, 'snapshots' );
	const open = page.getByRole( 'button', { name: 'Open snapshot ' + id } );
	await unlocked( page, open );
	await open.click();
	await unlocked( page, page.locator( '.bfr-manifest' ) );
	for ( const name of siteRoot().split( '/' ).filter( Boolean ) ) {
		const directory = page.locator( '.bfr-entries' ).getByRole( 'button', { name, exact: true } );
		await unlocked( page, directory );
		await directory.click();
	}
	const license = page.getByLabel( 'Select license.txt', { exact: true } );
	await unlocked( page, license );
	await license.check();
	// After the page listed it, another client forgets the snapshot. It is put back afterwards.
	const snapshots = path.join( repositoryServer().directory, 'data', 'site', 'snapshots' );
	const file = fs.readdirSync( snapshots ).find( ( name ) => name.startsWith( id ) );
	const aside = path.join( repositoryServer().directory, 'forgotten-' + file );
	fs.renameSync( path.join( snapshots, file ), aside );
	try {
		await page.getByRole( 'button', { name: 'Restore to staging' } ).click();
		// Before: "Another program kept changing the repository while this job worked on it.
		// The job started over three times and then stopped."
		const failed = notice( page, 'error', 'The snapshot of this restore is not in the repository.' );
		await expect( failed ).toBeVisible( { timeout: 2 * 60 * 1000 } );
		await expect( failed ).toContainText( 'The restore stopped and kept no files.' );
		await expect( failed ).not.toContainText( 'started over' );
	} finally {
		fs.renameSync( aside, path.join( snapshots, file ) );
	}
} );

/**
 * The job documents of the test site.
 *
 * @return {string} Directory.
 */
function jobsDirectory() {
	return path.join( siteRoot(), 'wp-content/backups-for-restic/jobs' );
}

/**
 * A stored job document of the test site.
 *
 * @param {string} id Job ID.
 * @return {Object} Document.
 */
function storedJob( id ) {
	return JSON.parse( fs.readFileSync( path.join( jobsDirectory(), id, 'job.json' ), 'utf8' ) );
}

/**
 * Removes job documents that a test wrote, those that exist.
 *
 * @param {string[]} ids Job IDs.
 */
function removeJobs( ids ) {
	for ( const id of ids ) {
		fs.rmSync( path.join( jobsDirectory(), id ), { recursive: true, force: true } );
	}
}

/**
 * Writes a finished database restore whose binding keeps its private tables on a database
 * server that the site no longer uses, as after a failover. With `undo`, by default for the
 * token "c", it keeps the earlier tables for its undo; otherwise it has no undo left.
 *
 * @param {string}  id       Job ID.
 * @param {string}  database The database that the binding names.
 * @param {string}  token    The character that its token repeats, which names its private tables.
 * @param {boolean} [undo]   Whether its undo window is open.
 */
function foreignBinding( id, database, token, undo = 'c' === token ) {
	wordpress( siteRoot(), 'global $wpdb; $container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); $apply = new BackupsForRestic\\Jobs\\Job( $argv[2], BackupsForRestic\\Jobs\\JobType::DatabaseApply, "manual", time() - 120 ); $apply->state = BackupsForRestic\\Jobs\\JobState::Succeeded; $apply->finished_at = time() - 60; $apply->data = [ "restore" => "20261126T130000Z-0d16ff", "user" => 1, "digest" => str_repeat( "d", 64 ), "database_owner" => [ "version" => 1, "prefix" => $wpdb->prefix, "fingerprint" => str_repeat( "f", 64 ), "count" => 2, "token" => str_repeat( $argv[4], 32 ), "database" => $argv[3], "uuid" => "7c4dd2a2-d1b4-11f1-9b6f-0242ac120002" ] ] + ( "1" === $argv[5] ? [ "database_generation" => "applied", "retained_until" => time() + 3600 ] : [] ); $container->jobs()->save( $apply );', [ id, database, token, undo ? '1' : '0' ] );
}

/**
 * The card of a binding on the Restores tab that offers the review of its discard, and not the
 * undo of its database restore.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          id   Job ID.
 * @return {import('@playwright/test').Locator} Card.
 */
function bindingToDiscard( page, id ) {
	return card( page, id ).filter( { has: page.getByRole( 'button', { name: 'Review the discard of this binding' } ) } ).filter( { hasNot: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
}

/**
 * A discarded binding, which the Restores tab lists with its tables until they are taken care of.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          id   Job ID.
 * @return {import('@playwright/test').Locator} Entry.
 */
function discardedBinding( page, id ) {
	return page.locator( '.bfr-discarded-binding' ).filter( { has: page.getByRole( 'heading', { name: id, exact: true } ) } );
}

/**
 * Fills in the confirmation of a binding's discard and sends it.
 *
 * @param {import('@playwright/test').Page} page     Page.
 * @param {string}                          id       Job ID.
 * @param {string}                          address  The site address as typed.
 * @param {string}                          password The WordPress password as typed.
 */
async function confirmDiscard( page, id, address, password ) {
	const form = bindingToDiscard( page, id );
	await form.getByLabel( 'I have reviewed what this discard forgets and noted the table names.' ).check();
	await form.getByLabel( 'Type the site address to confirm' ).fill( address );
	await form.getByLabel( 'Your WordPress password' ).fill( password );
	await form.getByRole( 'button', { name: 'Discard binding', exact: true } ).click();
}

/**
 * Holds the runner lock of the test site in a process of its own, as another request does,
 * until release() is called. It returns once that process holds the lock, and fails at once
 * when the process ends or prints anything else before, or does not hold it within 30 seconds.
 * Before, the process said that it held the lock whether fopen() and flock() succeeded or not,
 * and a process that died first left the test waiting until its timeout.
 *
 * @param {string} [root] Installation directory of the site, the test site by default.
 * @return {Promise<{release: () => Promise<void>}>} The holder.
 */
async function holdRunnerLock( root = siteRoot() ) {
	const lock = path.join( root, 'wp-content/backups-for-restic/runner.lock' );
	const holder = spawn( 'php', [ '-r', '$lock = fopen( $argv[1], "c" ); if ( false === $lock || ! flock( $lock, LOCK_EX ) ) { exit( 1 ); } echo "held\n"; fgets( STDIN );', lock ], { stdio: [ 'pipe', 'pipe', 'inherit' ] } );
	const ended = new Promise( ( resolve ) => holder.once( 'close', ( code, signal ) => resolve( signal || code ) ) );
	let bound;
	try {
		await new Promise( ( resolve, reject ) => {
			let printed = '';
			holder.stdout.setEncoding( 'utf8' );
			holder.stdout.on( 'data', ( data ) => {
				printed += data;
				if ( 'held\n' === printed ) {
					resolve();
				} else if ( ! 'held\n'.startsWith( printed ) ) {
					reject( new Error( 'The process that was to hold the runner lock printed something else: ' + printed.trim() ) );
				}
			} );
			holder.once( 'error', reject );
			ended.then( ( status ) => reject( new Error( 'The process that was to hold the runner lock ended (' + status + ') before it held it.' ) ) );
			bound = setTimeout( () => reject( new Error( 'The process that was to hold the runner lock did not hold it within 30 seconds.' ) ), 30 * 1000 );
		} );
	} catch ( error ) {
		holder.kill( 'SIGKILL' );
		throw error;
	} finally {
		clearTimeout( bound );
	}
	return {
		async release() {
			holder.stdin.end();
			await ended;
		},
	};
}

/**
 * The state of the job with the given ID on the test site, as its document stores it.
 *
 * @param {string} id Job ID.
 * @return {string} The state, or "gone" where the job is no longer stored.
 */
function jobState( id ) {
	return wordpress( siteRoot(), '$job = ( new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ) )->jobs()->get( $argv[2] ); echo null === $job ? "gone" : $job->state->value;', [ id ] );
}

/**
 * Cancels the job with the given ID on the test site, as `wp backups-for-restic cancel` does, and
 * runs ticks until it has ended, at most ten of five seconds each. A test calls it in its cleanup
 * for the backup that it started, by the ID that the start answered, where it did not see that
 * backup end, so that the next test finds no job at work. Before, it cancelled whatever backup was
 * at work since the test began, also one that a schedule started.
 *
 * @param {string} id Job ID.
 * @return {string} The job's state at the end, or "gone" where it is no longer stored.
 */
function cancelBackup( id ) {
	return wordpress( siteRoot(), '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); $id = $argv[2]; $job = $container->runner()->cancel( $id, [ "user" => "e2e" ] ); for ( $i = 0; $i < 10 && null !== $job && ! $job->state->is_terminal(); ++$i ) { BackupsForRestic\\WordPress\\Cron::tick( $container, 5.0, false ); $job = $container->jobs()->get( $id ); } echo null === $job ? "gone" : $job->state->value;', [ id ] );
}

const isDiscard = ( requestURL ) => /\/database-changes\/[^/?&]+\/discard(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
const isReview = ( requestURL ) => /\/database-changes\/[^/?&]+\/discard-review(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
const isList = ( requestURL ) => /\/database-changes\/foreign(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
const isLog = ( requestURL ) => /\/jobs\/[^/?&]+\/log(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );

// What the answers say on a site that allows no changes to its files, as under DISALLOW_FILE_MODS.
const FILE_MODS_REFUSED = { write_allowed: false, write_lacking: [ 'update_core' ], file_mods_disallowed: true };

test( 'a binding to private tables on another database server is reviewed and discarded on the Restores tab', async ( { page } ) => {
	// A database restore that keeps the earlier tables for its undo, on a database server that
	// the site no longer uses, as after a failover. A second one has no undo left. A binding never
	// names a database whose name does not print: the plugin saves only names of the form that the
	// exchange takes and refuses a record with another. The name of the database that the site
	// uses comes from its server and can, and the page shows a right-to-left override in it escaped.
	const job = '20261126T140000Z-0d1700';
	const other = '20261126T140000Z-0d1701';
	const url = new URL( page.url() ).origin;
	const undo = card( page, job ).filter( { has: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
	const foreign = ( id ) => bindingToDiscard( page, id );
	const listed = ( id ) => discardedBinding( page, id );
	const confirm = ( id, address, password ) => confirmDiscard( page, id, address, password );
	try {
		// The fixtures are written inside the try, so that the cleanup below also removes the first
		// when the second cannot be written. Before, a failure between them left one on the site.
		foreignBinding( job, 'bfr_failover', 'c' );
		foreignBinding( other, 'bfr_moved', 'e' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		await expect( page.getByRole( 'heading', { name: 'Private tables on another database server', exact: true } ) ).toBeVisible();
		// The undo of the exchange cannot be reviewed while its tables are elsewhere; its card offers the discard.
		await undo.getByRole( 'button', { name: 'Preview database undo' } ).click();
		await expect( undo ).toContainText( 'A database restore keeps private tables on another database server or in another database.' );
		await expect( undo.getByRole( 'button', { name: 'Review the discard of this binding' } ) ).toBeVisible();

		await page.route( isReview, async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: { ...answer, connected: { ...answer.connected, database: 'bfr_\u202esite' } } } );
		}, { times: 1 } );
		await foreign( job ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		const review = foreign( job ).locator( '.bfr-database-discard' );
		await expect( review.locator( 'bdi' ).filter( { hasText: /^bfr_failover$/ } ) ).toBeVisible();
		await expect( review.locator( 'bdi' ).filter( { hasText: '"bfr_\\u202esite"' } ) ).toBeVisible();
		await expect( review ).not.toContainText( '\u202e' );
		await expect( review ).toContainText( '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002' );
		const tables = foreign( job ).locator( '.bfr-database-discard-tables code' );
		await expect( tables ).toHaveCount( 7 );
		await expect( tables.first() ).toHaveText( '_bfr_r_' + 'c'.repeat( 32 ) + '_p' );
		await expect( foreign( job ) ).toContainText( 'The discard ends the undo of this database restore for good.' );
		await expect( foreign( job ).locator( '.bfr-discard-kept li' ) ).toHaveText( [
			'The database that this site uses now: the discard changes none of its tables.',
			'The private tables, wherever they are: the plugin drops none of them, now or later.',
			'The database restore job and its log, which record the discard, who confirmed it and these table names. For 90 days after the discard, or until you mark the tables as taken care of, the job history keeps them, and the Restores tab and "wp backups-for-restic database-discarded" list these table names.',
		] );

		await confirm( job, url + '/another-site', ADMIN.password );
		await expect( foreign( job ) ).toContainText( 'type the exact site address' );
		await expect( foreign( job ).getByLabel( 'Type the site address to confirm' ) ).toBeFocused();
		await confirm( job, url, 'incorrect' );
		await expect( foreign( job ) ).toContainText( 'Your WordPress password was not correct.' );
		await expect( foreign( job ).getByLabel( 'Your WordPress password' ) ).toBeFocused();
		// The answer is lost before the request reaches the server: nothing is discarded, the page
		// asks again and the binding stays listed with its review. The answer to that request for
		// the lists is held back for a while, as on a slow connection.
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		// What the server listed when it answered the request that is held back.
		let heldList = null;
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			heldList = await response.json();
			await held;
			await route.fulfill( { response } );
		}, { times: 1 } );
		const lists = await countRequests( page, 'bfrDiscardLists', '/database-changes/foreign(?:[?&]|$)' );
		await page.route( isDiscard, ( route ) => route.abort( 'connectionreset' ), { times: 1 } );
		await confirm( job, url, ADMIN.password );
		await expect( foreign( job ) ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		await expect( foreign( job ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		expect( storedJob( job ).data ).toHaveProperty( 'database_owner' );
		// The request that is held back is the one that the lost answer sent, and the server listed
		// the binding among those to discard when it answered it.
		await expect.poll( () => heldList, { message: 'the request for the lists that the lost answer sent reached the server', timeout: 30 * 1000 } ).not.toBeNull();
		expect( heldList.jobs.map( ( entry ) => entry.job ) ).toContain( job );
		expect( heldList.discarded.map( ( entry ) => entry.job ) ).not.toContain( job );
		// While the outcome is open, the review offers nothing, and the page waits for that answer
		// before it reads the lists again. Once it has it, it reads them again a few times, and as
		// they still show the binding to discard, it says that it cannot tell and offers the review
		// again: after four readings that answered. Before, it offered the confirmation again at once.
		await expect( foreign( job ).getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toBeDisabled();
		expect( await lists() ).toEqual( { open: 1, handled: 0 } );
		release();
		await expect( foreign( job ) ).toContainText( 'the lists that this tab read again since do not show that this binding was discarded', { timeout: 60 * 1000 } );
		await expect( foreign( job ).getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toBeEnabled();
		await expect.poll( lists, { message: 'four readings of the lists answered, and no other is on its way', timeout: 30 * 1000 } ).toEqual( { open: 0, handled: 4 } );
		// Another request holds the runner lock: the review stays valid, and so does the form as it
		// was filled in. Before, the page removed it as if the review had changed.
		const holder = await holdRunnerLock();
		try {
			await confirm( job, url, ADMIN.password );
			await expect( foreign( job ) ).toContainText( 'The review is still valid: confirm it again in a moment.' );
		} finally {
			await holder.release();
		}
		await expect( foreign( job ).getByLabel( 'I have reviewed what this discard forgets and noted the table names.' ) ).toBeChecked();
		await expect( foreign( job ).getByLabel( 'Type the site address to confirm' ) ).toHaveValue( url );
		await expect( foreign( job ).getByLabel( 'Your WordPress password' ) ).toBeFocused();
		expect( storedJob( job ).data ).toHaveProperty( 'database_owner' );

		// The list that the page reads after the discard says that this account may not end it.
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			await route.fulfill( { response, json: { ...( await response.json() ), ...FILE_MODS_REFUSED } } );
		}, { times: 1 } );
		await confirm( job, url, ADMIN.password );
		// The outcome of each discard stays on the page, beside those of the others.
		const result = page.locator( '.bfr-discarded' ).filter( { hasText: job } );
		await expect( result ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		await expect( result ).toBeFocused();
		await expect( result.locator( 'bdi' ).filter( { hasText: /^bfr_failover$/ } ) ).toBeVisible();
		await expect( result.locator( '.bfr-database-discarded-tables code' ) ).toHaveCount( 7 );
		// The binding leaves the list of those to discard; its tables stay listed until they are taken care of.
		await expect( foreign( job ) ).toHaveCount( 0 );
		await expect( undo ).toHaveCount( 0 );
		await expect( listed( job ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		await expect( listed( job ).locator( 'bdi' ).filter( { hasText: /^bfr_failover$/ } ) ).toBeVisible();
		await expect( listed( job ) ).toContainText( 'so this page cannot mark these tables as taken care of here. On the command line, "wp backups-for-restic database-discarded ' + job + ' --done" can, run without --user.' );
		await expect( listed( job ).getByRole( 'button', { name: 'Mark these tables as taken care of' } ) ).toHaveCount( 0 );
		// The answer to the confirmation arrived, so the one lost before leaves nothing to find
		// out: the newer list does not call this discard one whose answer was lost. (That an older
		// answer of a list arriving after a discard changes nothing, the test of an older answer to
		// a list of the Restores tab shows, for this list and that of database changes.)
		await expect( result ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		await expect( result ).toBeVisible();
		const recorded = storedJob( job );
		expect( recorded.data ).not.toHaveProperty( 'database_owner' );
		expect( recorded.data.database_discarded.via ).toBe( 'rest' );
		expect( recorded.warnings.at( -1 ) ).toContain( '_bfr_r_' + 'c'.repeat( 32 ) + '_b1' );

		// The answer is lost after the server recorded the discard: the page asks again and shows the result.
		await foreign( other ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( foreign( other ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await page.route( isDiscard, async ( route ) => {
			await route.fetch();
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		await confirm( other, url, ADMIN.password );
		const recovered = page.locator( '.bfr-discarded' ).filter( { hasText: other } );
		await expect( recovered ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		await expect( recovered ).toBeFocused();
		await expect( recovered.locator( '.bfr-database-discarded-tables code' ).first() ).toHaveText( '_bfr_r_' + 'e'.repeat( 32 ) + '_p' );
		await expect( result ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		await expect( foreign( other ) ).toHaveCount( 0 );
		await expect( listed( other ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		expect( storedJob( other ).data ).not.toHaveProperty( 'database_owner' );

		// Taken care of: the tables are no longer listed, and the job history prunes the job as any other.
		await listed( job ).getByRole( 'button', { name: 'Mark these tables as taken care of' } ).click();
		await expect( listed( job ) ).toHaveCount( 0 );
		await expect( listed( other ) ).toHaveCount( 1 );
		expect( storedJob( job ).data.database_discarded.done.via ).toBe( 'rest' );
		// The answer is lost after the server recorded the end of the listing: the page asks again.
		// Before, it kept the card, and a second click was refused for a listing that had ended.
		const isDone = ( requestURL ) => /\/database-changes\/[^/?&]+\/discarded-done(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
		await page.route( isDone, async ( route ) => {
			await route.fetch();
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		await listed( other ).getByRole( 'button', { name: 'Mark these tables as taken care of' } ).click();
		await expect( listed( other ) ).toHaveCount( 0 );
		expect( storedJob( other ).data.database_discarded.done.via ).toBe( 'rest' );
	} finally {
		removeJobs( [ job, other ] );
	}
} );

test( 'the log of a discarded binding that cannot be read is announced, and it opens on the Restores tab', async ( { page } ) => {
	// A binding that the Restores tab discards, whose job the Logs tab may no longer list.
	const job = '20261126T140000Z-0d1702';
	const url = new URL( page.url() ).origin;
	const listed = discardedBinding( page, job );
	try {
		foreignBinding( job, 'bfr_logged', 'f' );
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		await bindingToDiscard( page, job ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, job ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await confirmDiscard( page, job, url, ADMIN.password );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: job } ) ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		await expect( listed.locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		// A log that cannot be read is announced: the focus stays on the button. Before, its
		// notice had no role, and a screen reader said nothing.
		await page.route( isLog, ( route ) => route.fulfill( { status: 500, json: { code: 'backups_for_restic_environment', message: 'The log could not be read.', data: { status: 500, hint: '' } } } ), { times: 1 } );
		await listed.getByRole( 'button', { name: 'Show the log of this job' } ).click();
		await expect( listed.locator( '.bfr-job-log' ).getByRole( 'alert' ) ).toContainText( 'The log could not be read.' );
		// The log of that job opens here, whether or not the Logs tab still lists the job.
		await listed.getByRole( 'button', { name: 'Show the log of this job' } ).click();
		await expect( listed.locator( '.bfr-log' ) ).toContainText( 'Database restore binding discarded.' );
	} finally {
		removeJobs( [ job ] );
	}
} );

test( 'the review of a discard on a site that allows no changes to its files says why and names the command that can', async ( { page } ) => {
	const job = '20261126T140000Z-0d1703';
	const review = bindingToDiscard( page, job );
	try {
		foreignBinding( job, 'bfr_refused', 'a' );
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		// On a site that allows no changes to its files, the review says why this page cannot discard
		// and names the command that can. Before, it said only that the account could not.
		await page.route( isReview, async ( route ) => {
			const response = await route.fetch();
			await route.fulfill( { response, json: { ...( await response.json() ), ...FILE_MODS_REFUSED, review_token: null } } );
		}, { times: 1 } );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review ).toContainText( 'This site does not allow changes to its files (DISALLOW_FILE_MODS, or a filter of file_mod_allowed).' );
		await expect( review ).toContainText( 'On the command line, "wp backups-for-restic database-discard ' + job + '" can, run without --user.' );
		await expect( review.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toHaveCount( 0 );
		expect( storedJob( job ).data ).toHaveProperty( 'database_owner' );
	} finally {
		removeJobs( [ job ] );
	}
} );

/** The confirmation that the card of the tables that a cleanup left asks for before its mark. */
const LEFT_CONFIRMATION = 'I have taken care of these tables: dropped them by hand, or keep them knowingly.';

/**
 * Sends the mark of a card of the tables that a cleanup left: a heartbeat that holds the runner
 * lock meanwhile refuses it as busy, and it is sent again.
 *
 * @param {import('@playwright/test').Page}    page  Page.
 * @param {import('@playwright/test').Locator} entry Card.
 * @return {Promise<Array>} Status and body of the answer that was not busy.
 */
async function markLeft( page, entry ) {
	for ( let attempt = 1; ; ++attempt ) {
		const answer = page.waitForResponse( ( response ) => /\/database-changes\/[^/?&]+\/left-done(?:[?&]|$)/.test( decodeURIComponent( response.url() ) ) );
		await entry.getByRole( 'button', { name: 'Mark these tables as taken care of' } ).click();
		const status = ( await answer ).status();
		const body = await ( await answer ).json();
		if ( 409 !== status || 'backups_for_restic_database_discarded_busy' !== body.code ) {
			return [ status, body ];
		}
		expect( attempt ).toBeLessThan( 20 );
		await page.waitForTimeout( 500 );
	}
}

test( 'the tables that a cleanup left are listed on the Restores tab until they are marked as taken care of', async ( { page } ) => {
	const job = '20261126T140000Z-0d1704';
	const table = '_bfr_r_' + 'c'.repeat( 32 ) + '_b1';
	const entry = page.locator( '.bfr-left-tables' ).filter( { has: page.getByRole( 'heading', { name: job, exact: true } ) } );
	try {
		// Kept by a cleanup on a server that the site no longer uses, where the heartbeat cannot see it gone.
		wordpress( siteRoot(), '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); $apply = new BackupsForRestic\\Jobs\\Job( $argv[2], BackupsForRestic\\Jobs\\JobType::DatabaseApply, "manual", time() - 120 ); $apply->state = BackupsForRestic\\Jobs\\JobState::Succeeded; $apply->finished_at = time() - 60; $apply->data = [ "restore" => "20261126T130000Z-0d16ff", "user" => 1, "database_rebuilt" => [ $argv[3] ], "database_left_on" => [ "database" => "bfr_moved", "server" => "7c4dd2a2-d1b4-11f1-9b6f-0242ac120002" ] ]; $container->jobs()->save( $apply );', [ job, table ] );
		await page.route( '**/*', ( route ) => route.fallback() );
		// An account that may not change the database is told which command can.
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			await route.fulfill( { response, json: { ...( await response.json() ), ...FILE_MODS_REFUSED } } );
		}, { times: 1 } );
		await openBackups( page, 'restores' );
		await expect( page.getByRole( 'heading', { name: 'Private tables left by a cleanup', exact: true } ) ).toBeVisible();
		await expect( entry.locator( '.bfr-left-tables-names code' ) ).toHaveText( [ table ] );
		// With grants on single tables the heartbeat never sees them gone: only the mark ends it.
		await expect( entry ).toContainText( 'or until they are marked as taken care of, which is needed also after they were dropped where the site’s database account may not see them.' );
		await expect( page.getByText( 'The plugin cannot be deleted while one of them is in the database, or while the site’s database account may not see whether it is: mark them then, also after you dropped them.' ) ).toBeVisible();
		await expect( entry ).toContainText( 'bfr_moved' );
		await expect( entry ).toContainText( '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002' );
		await expect( entry ).toContainText( 'so this page cannot mark these tables as taken care of here. On the command line, "wp backups-for-restic database-left ' + job + '" lists them with the command that marks them, run without --user.' );
		await expect( entry.getByRole( 'button', { name: 'Mark these tables as taken care of' } ) ).toHaveCount( 0 );
		// With the capabilities, the card says what the mark gives up and offers it once the
		// tables are confirmed as taken care of; the mark ends the listing.
		await page.reload();
		await expect( entry ).toContainText( 'Afterwards the plugin can be deleted while these tables are in the database, and the job history deletes this job with its log, the only record of their names.' );
		await expect( entry.getByRole( 'button', { name: 'Mark these tables as taken care of' } ) ).toBeDisabled();
		await entry.getByRole( 'checkbox', { name: LEFT_CONFIRMATION } ).check();
		expect( await markLeft( page, entry ) ).toMatchObject( [ 200, { done: { job, tables: [ table ] } } ] );
		await expect( entry ).toHaveCount( 0 );
		await expect( page.getByRole( 'heading', { name: 'Private tables left by a cleanup', exact: true } ) ).toHaveCount( 0 );
		expect( storedJob( job ).data.database_left_done ).toMatchObject( { user: 1, via: 'rest' } );
	} finally {
		removeJobs( [ job ] );
	}
} );

test( 'the mark of the tables that a cleanup left covers what the card showed, and the card is read again where the job names more', async ( { page } ) => {
	const job = '20261126T140000Z-0d1705';
	const first = '_bfr_r_' + 'c'.repeat( 32 ) + '_b1';
	const later = '_bfr_r_' + 'c'.repeat( 32 ) + '_b3';
	const entry = page.locator( '.bfr-left-tables' ).filter( { has: page.getByRole( 'heading', { name: job, exact: true } ) } );
	// Kept by a cleanup on a server that the site no longer uses, where the heartbeat cannot see them gone.
	const left = ( tables ) => wordpress( siteRoot(), '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); $apply = new BackupsForRestic\\Jobs\\Job( $argv[2], BackupsForRestic\\Jobs\\JobType::DatabaseApply, "manual", time() - 120 ); $apply->state = BackupsForRestic\\Jobs\\JobState::Succeeded; $apply->finished_at = time() - 60; $apply->data = [ "restore" => "20261126T130000Z-0d16ff", "user" => 1, "database_rebuilt" => json_decode( $argv[3], true ), "database_left_on" => [ "database" => "bfr_moved", "server" => "7c4dd2a2-d1b4-11f1-9b6f-0242ac120002" ] ]; $container->jobs()->save( $apply );', [ job, JSON.stringify( tables ) ] );
	try {
		left( [ first ] );
		await openBackups( page, 'restores' );
		await expect( entry.locator( '.bfr-left-tables-names code' ) ).toHaveText( [ first ] );
		// The cleanup, still running, names another table after the card was read, as the end of
		// a cleanup over several ticks adds the tables rebuilt since it began. Before, the mark
		// let go of both, and the page never showed the second.
		left( [ first, later ] );
		await entry.getByRole( 'checkbox', { name: LEFT_CONFIRMATION } ).check();
		expect( await markLeft( page, entry ) ).toMatchObject( [ 409, { code: 'backups_for_restic_database_left_changed' } ] );
		expect( storedJob( job ).data ).not.toHaveProperty( 'database_left_done' );
		// The card read again shows both, says why nothing was marked, and asks for the
		// confirmation again.
		await expect( entry.locator( '.bfr-left-tables-names code' ) ).toHaveText( [ first, later ] );
		await expect( entry ).toContainText( 'The private tables that this database restore lists are no longer those that were shown, so nothing was marked.' );
		// The reason takes the focus, which the old card's button had. Before, it fell to the body.
		// The card has two status regions: the message and the count of the tables' pages.
		await expect( entry.getByRole( 'status' ).filter( { hasText: 'The private tables that this database restore lists are no longer those that were shown, so nothing was marked.' } ) ).toBeFocused();
		await expect( entry.getByRole( 'checkbox', { name: LEFT_CONFIRMATION } ) ).not.toBeChecked();
		await expect( entry.getByRole( 'button', { name: 'Mark these tables as taken care of' } ) ).toBeDisabled();
		// The card as it is now is marked.
		await entry.getByRole( 'checkbox', { name: LEFT_CONFIRMATION } ).check();
		expect( await markLeft( page, entry ) ).toMatchObject( [ 200, { done: { job, tables: [ first, later ] } } ] );
		await expect( entry ).toHaveCount( 0 );
		expect( storedJob( job ).data.database_left_done ).toMatchObject( { user: 1, via: 'rest' } );
	} finally {
		removeJobs( [ job ] );
	}
} );

test( 'a list of staged restores from a reading sent before a deletion does not put the deleted restore back', async ( { page } ) => {
	// Answers made up by the page's routes: a staged restore, a left entry whose mark makes the
	// tab read its lists again, and the deletion of the restore. The list of staged restores of
	// that reading, sent before the deletion answered, is held until after it.
	const staged = '20261130T010000Z-0e5101';
	const left = '20261130T010000Z-0e5102';
	const now = Math.floor( Date.now() / 1000 );
	const restore = { job: staged, snapshot: 'a'.repeat( 64 ), finished: now - 60, expires: now + 86400, files: 1, bytes: 10, staging: 'complete', report: null, archive: null, file: '', database_report: null, fresh_install: false };
	const isRestores = ( requestURL ) => /\/backups-for-restic\/v1\/restores(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	const held = [];
	let listed = [ restore ];
	let readings = 0;
	let marked = false;
	let deletions = 0;
	try {
		await page.route( '**/*', ( route ) => route.fallback() );
		await page.route( isRestores, async ( route ) => {
			if ( 'GET' !== route.request().method() ) {
				return route.fallback();
			}
			const answer = { restores: listed, removing: [], expiry_hours: 24 };
			if ( 2 === ++readings ) {
				await new Promise( ( resolve ) => held.push( resolve ) );
			}
			await route.fulfill( { status: 200, json: answer } );
		} );
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			const json = await response.json();
			json.left = marked ? [] : [ { job: left, restore: '20261130T000000Z-0e50ff', database: 'bfr_moved', server: '7c4dd2a2-d1b4-11f1-9b6f-0242ac120002', tables: [ '_bfr_r_' + 'c'.repeat( 32 ) + '_b1' ], digest: 'f'.repeat( 64 ) } ];
			await route.fulfill( { response, json: { ...json, write_allowed: true, write_lacking: [] } } );
		} );
		await page.route( ( requestURL ) => /\/left-done(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) ), async ( route ) => {
			marked = true;
			await route.fulfill( { status: 200, json: { done: { job: left, tables: [] } } } );
		} );
		await page.route( ( requestURL ) => new RegExp( '/restores/' + staged + '(?:[?&]|$)' ).test( decodeURIComponent( requestURL.href ) ), async ( route ) => {
			const method = ( route.request().headers()[ 'x-http-method-override' ] || route.request().method() ).toUpperCase();
			if ( 'DELETE' !== method && ! route.request().url().includes( '_method=DELETE' ) ) {
				return route.fallback();
			}
			listed = [];
			await route.fulfill( 1 === ++deletions
				? { status: 200, json: { removed: { job: staged, complete: true }, restores: [], removing: [], expiry_hours: 24 } }
				: { status: 404, json: { code: 'backups_for_restic_restore_not_found', message: 'This restore was not found.', data: { status: 404 } } } );
		} );
		await openBackups( page, 'restores' );
		const calls = await listCalls( page );
		const shown = card( page, staged );
		await expect( shown ).toHaveCount( 1 );
		// The mark reads the lists again; that reading's list of staged restores is held.
		const entry = page.locator( '.bfr-left-tables' ).filter( { has: page.getByRole( 'heading', { name: left, exact: true } ) } );
		await entry.getByRole( 'checkbox', { name: LEFT_CONFIRMATION } ).check();
		await entry.getByRole( 'button', { name: 'Mark these tables as taken care of' } ).click();
		await expect.poll( async () => held.length ).toBe( 1 );
		// Meanwhile the restore is deleted, and the answer shows the list without it.
		await shown.getByRole( 'button', { name: 'Delete staged files' } ).click();
		await shown.getByRole( 'button', { name: 'Confirm deletion' } ).click();
		await expect( shown ).toHaveCount( 0 );
		// The held list of the reading sent before the deletion arrives and is handled. Before, it
		// put the deleted restore back, whose Delete then answered "This restore was not found."
		held.shift()();
		await expect.poll( async () => ( await calls() ).open ).toBe( 0 );
		await expect( shown ).toHaveCount( 0 );
		expect( deletions ).toBe( 1 );
	} finally {
		while ( held.length ) {
			held.shift()();
		}
	}
} );

/**
 * Counts in the page the requests to a route whose answer the page has not handled yet, and
 * those that it has: a request leaves the first count one task after its answer settled, when the
 * handler that the page attached to it has run, which is attached after this one and runs in the
 * same turn.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          name  Name of the counts in the page.
 * @param {string}                          route Source of a regular expression that the path of the requests matches.
 * @return {Promise<() => Promise<{open: number, handled: number}>>} Reads the counts.
 */
async function countRequests( page, name, route ) {
	await page.evaluate( ( [ counts, pattern ] ) => {
		const send = globalThis.wp.apiFetch;
		globalThis[ counts ] = { open: 0, handled: 0 };
		globalThis.wp.apiFetch = Object.assign( function ( options ) {
			const answer = send.apply( this, arguments );
			if ( options && 'string' === typeof options.path && new RegExp( pattern ).test( options.path ) ) {
				globalThis[ counts ].open++;
				const handled = () => setTimeout( () => {
					globalThis[ counts ].open--;
					globalThis[ counts ].handled++;
				}, 0 );
				answer.then( handled, handled );
			}
			return answer;
		}, send );
	}, [ name, route ] );
	return () => page.evaluate( ( counts ) => ( { ...globalThis[ counts ] } ), name );
}

/**
 * Confirms the discard of a binding as confirmDiscard() does, and again while another request
 * holds the runner lock, at most ten times: WP-Cron's heartbeat holds it for a moment, and the
 * page then keeps the review, which is confirmed again. Each attempt waits for the answer to its
 * own request before it looks at the card: the notice of the attempt before stays there until
 * that answer, and before, the helper took it for the answer, confirmed once more than it should
 * and, where the attempt before had succeeded and its form was gone, waited for controls that no
 * longer were there. Returns once the result of the discard is on the page.
 *
 * @param {import('@playwright/test').Page} page     Page.
 * @param {string}                          id       Job ID.
 * @param {string}                          address  The site address as typed.
 * @param {string}                          password The WordPress password as typed.
 */
async function confirmDiscardUnlessBusy( page, id, address, password ) {
	const result = page.locator( '.bfr-discarded' ).filter( { hasText: id } );
	const answers = await discardAnswers( page );
	for ( let attempt = 1; attempt <= 10; attempt++ ) {
		const before = ( await answers() ).handled;
		await confirmDiscard( page, id, address, password );
		await expect.poll( async () => ( await answers() ).handled, { message: 'the answer to this confirmation arrived', timeout: 60 * 1000 } ).toBeGreaterThan( before );
		if ( await result.isVisible() ) {
			return;
		}
		await expect( bindingToDiscard( page, id ).getByText( 'Another request is working on the jobs of the plugin right now, so the binding was not discarded.' ) ).toBeVisible();
	}
	await expect( result ).toBeVisible();
}

/**
 * The count of the page's requests for a discard and their answers that it has handled
 * (countRequests()), set up once for each page that the tab has loaded.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<() => Promise<{open: number, handled: number}>>} Reads the count.
 */
async function discardAnswers( page ) {
	if ( await page.evaluate( () => 'object' === typeof globalThis.bfrDiscardAnswers ) ) {
		return () => page.evaluate( () => ( { ...globalThis.bfrDiscardAnswers } ) );
	}
	return countRequests( page, 'bfrDiscardAnswers', '/database-changes/[^/?&]+/discard(?:[?&]|$)' );
}

test( 'the outcome of each discard whose answer was lost is shown once the lists show it', async ( { page } ) => {
	// Two bindings of another server. The answer to the first discard is lost before its request
	// reaches the server, which gets it only after the page read the lists again; the second
	// discard is answered meanwhile. Before, the page kept one pending discard: the first list
	// after the lost answer cleared it although it still showed the binding to discard, and so
	// did the answer to the second discard, and the card of the first kept its lost answer until
	// a reload. The review also offered its confirmation again while the outcome was open.
	const first = '20261128T150000Z-0d2900';
	const second = '20261128T150000Z-0d2901';
	try {
		foreignBinding( first, 'bfr_moved', 'a' );
		foreignBinding( second, 'bfr_moved', 'b' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		for ( const id of [ first, second ] ) {
			await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
			await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		}
		const lists = await countRequests( page, 'bfrDiscardLists', '/database-changes/foreign(?:[?&]|$)' );
		// The browser gets no answer to the first discard, and its request waits here.
		let request = null;
		await page.route( isDiscard, async ( route ) => {
			request = route.request();
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		await confirmDiscard( page, first, url, ADMIN.password );
		const waiting = bindingToDiscard( page, first );
		await expect( waiting ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		// While its outcome is open, the review offers nothing.
		await expect( waiting.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toBeDisabled();
		await expect( waiting.getByRole( 'button', { name: 'Review the discard of this binding' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
		// The page has read the lists since, and they still show the binding to discard.
		await expect.poll( async () => ( await lists() ).handled, { message: 'the page read the lists after the lost answer', timeout: 30 * 1000 } ).toBeGreaterThan( 0 );
		expect( storedJob( first ).data ).toHaveProperty( 'database_owner' );
		await expect( waiting.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toBeDisabled();
		// The second discard is answered.
		await confirmDiscardUnlessBusy( page, second, url, ADMIN.password );
		const results = page.locator( '.bfr-discarded' );
		await expect( results.filter( { hasText: second } ) ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		// Now the request of the first discard reaches the server, which records it.
		await replayDiscard( page, request );
		// The page reads the lists again and shows the outcome of the first discard; both bindings
		// are listed among the discarded ones.
		await expect( results.filter( { hasText: first } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		await expect( bindingToDiscard( page, first ) ).toHaveCount( 0 );
		for ( const id of [ first, second ] ) {
			await expect( discardedBinding( page, id ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		}
	} finally {
		removeJobs( [ first, second ] );
	}
} );

test( 'the outcome of a discard whose answer was lost is shown where the lists answer more slowly than the page reads them', async ( { page } ) => {
	// The server records the discard, the answer is lost, and every list of bindings arrives a
	// second later than POLL_MS, as on a busy host. Before, the page read the lists again every
	// POLL_MS whether the last reading had answered or not, and each reading made the answers of
	// the earlier ones stale: no answer was ever applied, and after four readings the card said
	// that the lists still showed the binding to discard and offered its confirmation again,
	// although every list had shown it discarded.
	const id = '20261128T160000Z-0d3010';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		// How many of these requests were open at once, and whether each answer listed the
		// binding among the discarded ones.
		let open = 0;
		let most = 0;
		const shown = [];
		await page.route( isList, async ( route ) => {
			most = Math.max( most, ++open );
			try {
				const response = await route.fetch();
				shown.push( ( await response.json() ).discarded.some( ( entry ) => entry.job === id ) );
				await new Promise( ( resolve ) => setTimeout( resolve, 4000 ) );
				await route.fulfill( { response } );
			} finally {
				open--;
			}
		} );
		// The request reaches the server, which records the discard, and the browser gets no
		// answer. Where WP-Cron's heartbeat holds the runner lock for a moment, the server refuses
		// the discard as busy, and the request is sent again.
		await page.route( isDiscard, async ( route ) => {
			for ( let attempt = 1; attempt <= 10; attempt++ ) {
				const response = await route.fetch();
				if ( 'backups_for_restic_database_discard_busy' !== ( await response.json() ).code ) {
					break;
				}
				await new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
			}
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		await confirmDiscard( page, id, url, ADMIN.password );
		const waiting = bindingToDiscard( page, id );
		await expect( waiting ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		await expect.poll( () => 'database_owner' in storedJob( id ).data, { message: 'the server recorded the discard', timeout: 30 * 1000 } ).toBe( false );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.', { timeout: 30 * 1000 } );
		await expect( waiting ).toHaveCount( 0 );
		await expect( discardedBinding( page, id ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		// Every list that the server sent showed the binding discarded, and the page never waited
		// for two of them at once.
		expect( shown.length ).toBeGreaterThan( 0 );
		expect( shown.every( Boolean ) ).toBe( true );
		expect( most ).toBe( 1 );
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'an older answer to a list of the Restores tab changes nothing', async ( { page } ) => {
	// A binding of another server whose undo window lasts, which the list of database changes
	// offers for its undo as well, and one without an undo.
	const kept = '20261128T150000Z-0d2910';
	const plain = '20261128T150000Z-0d2911';
	const isChanges = ( requestURL ) => /\/database-changes(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	try {
		foreignBinding( kept, 'bfr_moved', 'c' );
		foreignBinding( plain, 'bfr_moved', 'd' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const undo = card( page, kept ).filter( { has: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
		await expect( undo ).toHaveCount( 1 );
		const counts = {
			changes: await countRequests( page, 'bfrChangeLists', '/database-changes(?:[?&]|$)' ),
			bindings: await countRequests( page, 'bfrBindingLists', '/database-changes/foreign(?:[?&]|$)' ),
		};
		// The answers to the requests for the list of database changes and for that of bindings
		// that the first discard sends afterwards are held back until newer ones have been handled,
		// as on a slow connection.
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		const heldLists = {};
		const delivered = [];
		for ( const [ key, matches ] of [ [ 'changes', isChanges ], [ 'bindings', isList ] ] ) {
			let done;
			delivered.push( new Promise( ( resolve ) => {
				done = resolve;
			} ) );
			await page.route( matches, async ( route ) => {
				const response = await route.fetch();
				heldLists[ key ] = await response.json();
				await held;
				await route.fulfill( { response } );
				done();
			}, { times: 1 } );
		}
		await bindingToDiscard( page, plain ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, plain ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await confirmDiscardUnlessBusy( page, plain, url, ADMIN.password );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: plain } ) ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		// The held answers list the undo of the other binding and that binding to discard, which is
		// not discarded yet.
		await expect.poll( () => Object.keys( heldLists ).length, { message: 'the requests for the two lists reached the server', timeout: 30 * 1000 } ).toBe( 2 );
		expect( heldLists.changes.jobs.map( ( entry ) => entry.job ) ).toContain( kept );
		expect( heldLists.bindings.jobs.map( ( entry ) => entry.job ) ).toContain( kept );
		expect( heldLists.bindings.discarded.map( ( entry ) => entry.job ) ).not.toContain( kept );
		await bindingToDiscard( page, kept ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, kept ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await confirmDiscardUnlessBusy( page, kept, url, ADMIN.password );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: kept } ) ).toContainText( 'The binding was discarded. Nothing was dropped.' );
		await expect( undo ).toHaveCount( 0 );
		await expect( bindingToDiscard( page, kept ) ).toHaveCount( 0 );
		await expect( discardedBinding( page, kept ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		// The older answers arrive once the page has handled every newer one, and change nothing.
		// Before, the lists of the Restores tab checked only that of the bindings for its age: the
		// list of database changes put the undo of the discarded binding back, with its controls.
		// And an answer of a list of bindings sent before a discard must not put the binding back
		// among those to discard, nor take it from the discarded ones.
		for ( const key of [ 'changes', 'bindings' ] ) {
			await expect.poll( async () => ( await counts[ key ]() ).open, { message: 'only the request of ' + key + ' whose answer is held back is open', timeout: 30 * 1000 } ).toBe( 1 );
		}
		release();
		await Promise.all( delivered );
		for ( const key of [ 'changes', 'bindings' ] ) {
			await expect.poll( async () => ( await counts[ key ]() ).open, { message: 'the page has handled the answer of ' + key + ' that was held back', timeout: 30 * 1000 } ).toBe( 0 );
		}
		await expect( undo ).toHaveCount( 0 );
		await expect( bindingToDiscard( page, kept ) ).toHaveCount( 0 );
		await expect( discardedBinding( page, kept ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		await expect( discardedBinding( page, plain ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
	} finally {
		removeJobs( [ kept, plain ] );
	}
} );

test( 'a second click on "Show the log of this job" while its read is on its way starts no read', async ( { page } ) => {
	const job = '20261128T150000Z-0d2920';
	try {
		foreignBinding( job, 'bfr_moved', 'e' );
		fs.writeFileSync( path.join( jobsDirectory(), job, 'events.log' ), JSON.stringify( { time: Math.floor( Date.now() / 1000 ), level: 'info', message: 'Written for the test of the log button.', context: {} } ) + '\n' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		await expect( bindingToDiscard( page, job ) ).toHaveCount( 1 );
		// The first read fails, and its answer is held back until a second click. Before, that
		// click started a read of its own, and the failure of the first then replaced the log
		// that the second showed with its error.
		const logs = await countRequests( page, 'bfrLogReads', '/jobs/[^/?&]+/log(?:[?&]|$)' );
		let fail;
		const failing = new Promise( ( resolve ) => {
			fail = resolve;
		} );
		await page.route( isLog, async ( route ) => {
			await failing;
			await route.fulfill( { status: 500, json: { code: 'backups_for_restic_environment', message: 'The log could not be read.', data: { status: 500, hint: '' } } } );
		}, { times: 1 } );
		const show = bindingToDiscard( page, job ).getByRole( 'button', { name: 'Show the log of this job' } );
		await show.click();
		// The button says that it is busy (aria-disabled), which Playwright waits out; a person
		// clicks it all the same.
		await show.click( { force: true } );
		expect( await logs() ).toEqual( { open: 1, handled: 0 } );
		fail();
		await expect( bindingToDiscard( page, job ).locator( '.bfr-job-log' ).getByRole( 'alert' ) ).toContainText( 'The log could not be read.' );
		await expect.poll( async () => ( await logs() ).handled, { timeout: 30 * 1000 } ).toBe( 1 );
		await expect( show ).toBeFocused();
		// Once that read has ended, the button reads the log again.
		await show.click();
		await expect( bindingToDiscard( page, job ).locator( '.bfr-log' ) ).toContainText( 'Written for the test of the log button.' );
		await expect.poll( logs, { timeout: 30 * 1000 } ).toEqual( { open: 0, handled: 2 } );
	} finally {
		removeJobs( [ job ] );
	}
} );

/**
 * Discards a binding in a session of its own, as another administrator does: its review and
 * its confirmation on the Restores tab of a second browser context.
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 * @param {string}                             id      Job ID.
 * @param {string}                             address The site address as typed.
 */
async function discardInAnotherSession( browser, id, address ) {
	const context = await browser.newContext();
	try {
		const other = await context.newPage();
		await signIn( other );
		await openBackups( other, 'restores' );
		await bindingToDiscard( other, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( other, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await confirmDiscardUnlessBusy( other, id, address, ADMIN.password );
	} finally {
		await context.close();
	}
	expect( storedJob( id ).data ).not.toHaveProperty( 'database_owner' );
}

test( 'the Restores tab reads its lists again when an answer says that another session discarded a binding', async ( { page, browser } ) => {
	// Two bindings of another server whose undo windows last: the tab offers the discard and the
	// undo of each. Another session discards them, the first while this tab shows the review of
	// its discard. Before, the cards kept offering that review and the undo until a reload,
	// although the answers said that the binding was discarded and the undo no longer available.
	const reviewed = '20261128T160000Z-0d3020';
	const undone = '20261128T160000Z-0d3021';
	const undoOf = ( id ) => card( page, id ).filter( { has: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
	try {
		foreignBinding( reviewed, 'bfr_moved', 'c' );
		foreignBinding( undone, 'bfr_moved', 'c' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		for ( const id of [ reviewed, undone ] ) {
			await expect( undoOf( id ) ).toHaveCount( 1 );
			await expect( bindingToDiscard( page, id ) ).toHaveCount( 1 );
		}
		await bindingToDiscard( page, reviewed ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, reviewed ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await discardInAnotherSession( browser, reviewed, url );
		// This tab confirms the review that it still shows: the binding was discarded already, and
		// the tab reads its lists again.
		await confirmDiscard( page, reviewed, url, ADMIN.password );
		await expect( bindingToDiscard( page, reviewed ) ).toHaveCount( 0 );
		await expect( undoOf( reviewed ) ).toHaveCount( 0 );
		await expect( discardedBinding( page, reviewed ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		// The other binding is discarded after that reading: the preview of its undo, which this
		// tab still offers, says that the exchange is no longer available, and the tab reads its
		// lists again.
		await expect( undoOf( undone ) ).toHaveCount( 1 );
		await discardInAnotherSession( browser, undone, url );
		await undoOf( undone ).getByRole( 'button', { name: 'Preview database undo' } ).click();
		await expect( undoOf( undone ) ).toHaveCount( 0 );
		await expect( bindingToDiscard( page, undone ) ).toHaveCount( 0 );
		await expect( discardedBinding( page, undone ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
	} finally {
		removeJobs( [ reviewed, undone ] );
	}
} );

test( 'an end that does not fit into a time is shown as no end on the Restores tab', async ( { page } ) => {
	// A binding of another server whose undo window has no end: JobStore::later() gives
	// PHP_INT_MAX for an end that does not fit into an integer, past every time of a Date. A file
	// apply's undo, a staged restore and a discarded binding come with such ends as well. Before,
	// each was shown as "Invalid Date".
	const job = '20261128T160000Z-0d3040';
	const apply = '20261128T160000Z-0d3041';
	const never = 9223372036854775807;
	try {
		foreignBinding( job, 'bfr_moved', 'c' );
		wordpress( siteRoot(), '$container = new BackupsForRestic\\WordPress\\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" ); $job = $container->jobs()->get( $argv[2] ); $job->data["retained_until"] = PHP_INT_MAX; $container->jobs()->save( $job );', [ job ] );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await page.route( ( requestURL ) => /\/undo(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) ), async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: { ...answer, jobs: [ ...answer.jobs, { job: apply, expires: never, state: 'applied' } ] } } );
		} );
		await page.route( ( requestURL ) => /\/restores(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) ), async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: { ...answer, restores: [ ...answer.restores, { job: '20261128T160000Z-0d3042', snapshot: 'a'.repeat( 64 ), files: 1, bytes: 1, expires: never } ] } } );
		} );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		await expect( page.getByText( 'Invalid Date' ) ).toHaveCount( 0 );
		await expect( card( page, apply ) ).toContainText( 'Original files available, with no end to the undo window.' );
		await expect( card( page, '20261128T160000Z-0d3042' ) ).toContainText( 'Never' );
		const undo = card( page, job ).filter( { has: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
		await expect( undo ).toContainText( 'Previous database tables available, with no end to their recovery window.' );
		await bindingToDiscard( page, job ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, job ) ).toContainText( 'Its undo window has no end: the undo would still be possible once this site uses the database that holds these tables again.' );
		// The list of discarded bindings as the server sends it for a discard recorded at a time past
		// every date (`at` PHP_INT_MAX - 10, as the CLI test writes it): its listing has no end
		// either. The answer of the discard is lost, so the page shows the outcome from that list.
		// Before, the card said "discarded on Invalid Date".
		await loseRecordedDiscard( page );
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			// The numbers as PHP's JSON writes them, which no JavaScript number holds exactly.
			const body = ( await response.text() ).replace( /"at":\d+,("via":"[^"]*","database":"[^"]*","server":"[^"]*","tables":\[[^\]]*\],"until":)\d+/g, ( entry, fields ) => '"at":9223372036854775797,' + fields + '9223372036854775807' );
			await route.fulfill( { response, body } );
		} );
		await confirmDiscard( page, job, url, ADMIN.password );
		const outcome = page.locator( '.bfr-discarded' ).filter( { hasText: job } );
		await expect( outcome ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		await expect( outcome ).toContainText( 'Until you mark them as taken care of, “Discarded bindings” on this tab lists them.' );
		await expect( discardedBinding( page, job ) ).toContainText( 'Its binding was discarded; its record states a time of the discard past every date. The tables are listed until they are marked as taken care of; the plugin drops none of them.' );
		await expect( page.getByText( 'Invalid Date' ) ).toHaveCount( 0 );
	} finally {
		removeJobs( [ job ] );
	}
} );

test( 'the Logs tab reads one log at a time and says where a read failed', async ( { page } ) => {
	const first = '20261128T160000Z-0d3050';
	const second = '20261128T160000Z-0d3051';
	const isJobs = ( requestURL ) => /\/jobs(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );
	try {
		for ( const id of [ first, second ] ) {
			foreignBinding( id, 'bfr_moved', 'e' );
			fs.writeFileSync( path.join( jobsDirectory(), id, 'events.log' ), JSON.stringify( { time: Math.floor( Date.now() / 1000 ), level: 'info', message: 'Written for the test of the Logs tab: ' + id + '.', context: {} } ) + '\n' );
		}
		// Request interception stays on for the whole test (see the test of live apply and undo).
		// The list holds the two jobs of the test, newest first.
		await page.route( '**/*', ( route ) => route.fallback() );
		await page.route( isJobs, async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: { ...answer, jobs: answer.jobs.filter( ( listed ) => [ first, second ].includes( listed.id ) ) } } );
		} );
		await openBackups( page, 'logs' );
		const rows = page.locator( 'table.widefat tbody tr a' );
		await expect( rows ).toHaveCount( 2 );
		const reads = await countRequests( page, 'bfrLogTabReads', '/jobs/[^/?&]+/log(?:[?&]|$)' );
		let fail;
		const failing = new Promise( ( resolve ) => {
			fail = resolve;
		} );
		await page.route( isLog, async ( route ) => {
			await failing;
			await route.fulfill( { status: 500, json: { code: 'backups_for_restic_environment', message: 'The log could not be read.', data: { status: 500, hint: '' } } } );
		}, { times: 1 } );
		// The read of the first row is held back and fails; a click on the other row meanwhile
		// starts no read. Before, it started one, the answer that arrived last was shown whatever
		// its row, and a failure showed nothing.
		await rows.nth( 0 ).click();
		await rows.nth( 1 ).click();
		expect( await reads() ).toEqual( { open: 1, handled: 0 } );
		fail();
		await expect( page.getByRole( 'alert' ).filter( { hasText: 'The log could not be read.' } ) ).toBeVisible();
		await expect.poll( reads, { timeout: 30 * 1000 } ).toEqual( { open: 0, handled: 1 } );
		// Once that read has ended, a click reads the log of its row.
		await rows.nth( 1 ).click();
		await expect( page.locator( '.bfr-log' ) ).toContainText( 'Written for the test of the Logs tab: ' + first + '.' );
		await expect( page.getByRole( 'alert' ).filter( { hasText: 'The log could not be read.' } ) ).toHaveCount( 0 );
		await expect.poll( reads, { timeout: 30 * 1000 } ).toEqual( { open: 0, handled: 2 } );
	} finally {
		removeJobs( [ first, second ] );
	}
} );

test( 'a lost answer whose fourth reading of the lists shows the discard later than POLL_MS shows the outcome', async ( { page } ) => {
	// The request of the discard reaches the server only after the page has read the lists three
	// times, all of them showing the binding to discard; the fourth reading shows it discarded,
	// and its answer takes longer than POLL_MS. Before, the timer of that fourth reading, which
	// ran from its request, said that the page could not tell and offered the confirmation again
	// before the answer arrived, which then found nothing to settle.
	const id = '20261128T160000Z-0d3060';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		let request = null;
		await page.route( isDiscard, async ( route ) => {
			request = route.request();
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		const shown = [];
		await page.route( isList, async ( route ) => {
			if ( 3 === shown.length ) {
				// The discard that the lost answer sent reaches the server now.
				await replayDiscard( page, request );
			}
			const response = await route.fetch();
			shown.push( ( await response.json() ).discarded.some( ( entry ) => entry.job === id ) );
			if ( 4 === shown.length ) {
				await new Promise( ( resolve ) => setTimeout( resolve, 4000 ) );
			}
			await route.fulfill( { response } );
		} );
		await confirmDiscard( page, id, url, ADMIN.password );
		await expect( bindingToDiscard( page, id ) ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.', { timeout: 60 * 1000 } );
		await expect( bindingToDiscard( page, id ) ).toHaveCount( 0 );
		expect( shown ).toEqual( [ false, false, false, true ] );
	} finally {
		removeJobs( [ id ] );
	}
} );

/**
 * Lets the next confirmation of a discard reach the server, again while WP-Cron's heartbeat holds
 * the runner lock, and fails at once on any other refusal; then the browser gets no answer, while
 * the server has recorded the discard.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function loseRecordedDiscard( page ) {
	await page.route( isDiscard, async ( route ) => {
		for ( let attempt = 1; ; attempt++ ) {
			const response = await route.fetch();
			const answer = await response.json();
			if ( 'backups_for_restic_database_discard_busy' !== answer.code || attempt >= 10 ) {
				expect( [ response.status(), answer.code ] ).toEqual( [ 200, undefined ] );
				break;
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
		}
		await route.abort( 'connectionreset' );
	}, { times: 1 } );
}

/**
 * Sends a confirmation of a discard that the browser sent and that never reached the server, as
 * a request that arrives late; again while WP-Cron's heartbeat holds the runner lock, at most ten
 * times, and fails at once on any other refusal. Before, it was sent once, and a heartbeat that
 * held the lock then made the test fail.
 *
 * @param {import('@playwright/test').Page}    page    Page.
 * @param {import('@playwright/test').Request} request The confirmation as the browser sent it.
 */
async function replayDiscard( page, request ) {
	for ( let attempt = 1; ; attempt++ ) {
		const answered = await page.request.post( request.url(), {
			headers: { 'content-type': 'application/json', 'x-wp-nonce': request.headers()[ 'x-wp-nonce' ] },
			data: request.postData(),
		} );
		const answer = await answered.json();
		if ( 'backups_for_restic_database_discard_busy' !== answer.code || attempt >= 10 ) {
			expect( [ answered.status(), answer.code ] ).toEqual( [ 200, undefined ] );
			return;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
	}
}

/**
 * Records in the page, on the page's clock, when each request for the list of bindings started,
 * and counts the page's REST requests whose answers have not settled yet. Both are updated as the
 * requests start and settle, without a timer, so that they hold where the page's clock is paused.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<() => Promise<{open: number, starts: number[]}>>} Reads them.
 */
async function listCalls( page ) {
	await page.evaluate( () => {
		const send = globalThis.wp.apiFetch;
		globalThis.bfrListCalls = { open: 0, starts: [] };
		globalThis.wp.apiFetch = Object.assign( function ( options ) {
			const answer = send.apply( this, arguments );
			const calls = globalThis.bfrListCalls;
			if ( options && 'string' === typeof options.path && /\/database-changes\/foreign(?:[?&]|$)/.test( options.path ) ) {
				calls.starts.push( Date.now() );
			}
			calls.open++;
			const settled = () => {
				calls.open--;
			};
			answer.then( settled, settled );
			return answer;
		}, send );
	} );
	return () => page.evaluate( () => ( { open: globalThis.bfrListCalls.open, starts: [ ...globalThis.bfrListCalls.starts ] } ) );
}

/**
 * Pauses the page's clock, which page.clock.install() made controllable, where it stands. Until
 * the pause reaches the page, the clock runs on in real time: it catches up whenever the page
 * reads it or one of the page's timers comes due, at the latest every 100 milliseconds. Where it
 * did so between the reading here and the pause one millisecond after it, pauseAt() refuses the
 * pause ("Cannot fast-forward to the past"), but only after it has stopped the clock. The clock
 * stands still from then on, so a second reading is where it stands, and the pause one
 * millisecond after that moves it by that millisecond only, as a pause in time does. The test
 * notes each second reading. Before, one reading and one pause: a pause that came too late
 * failed the test, and the serial suite left the tests after it unrun.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function pauseClock( page ) {
	for ( let attempt = 1; ; attempt++ ) {
		const now = await page.evaluate( () => Date.now() );
		try {
			await page.clock.pauseAt( now + 1 );
			return;
		} catch ( error ) {
			if ( attempt >= 3 || ! String( error.message ).includes( 'Cannot fast-forward to the past' ) ) {
				throw error;
			}
			test.info().annotations.push( { type: 'clock', description: 'The page\'s clock had passed the reading when the pause arrived; it was read again and paused.' } );
		}
	}
}

test( 'a reading of the lists that never answers holds the next one for ten times POLL_MS exactly', async ( { page } ) => {
	// The server records the discard and the answer is lost; the request for the lists that the
	// page sends then never answers. The page reads the lists again only once the last reading has
	// answered, so without a bound such a request would keep it from asking for good: READING_MS
	// (ten times POLL_MS) after that request started, the next one starts, and that reading shows
	// the outcome. The answer that never came, delivered at the end, changes nothing. Measured
	// between the starts of the two requests, on the page's clock. Before, the next request started
	// POLL_MS later than the bound, 33 seconds after the first.
	const id = '20261128T160000Z-0d3061';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		await page.clock.install();
		// Request interception stays on for the whole test (see the test of live apply and undo).
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		let delivered;
		const late = new Promise( ( resolve ) => {
			delivered = resolve;
		} );
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			await held;
			await route.fulfill( { response } );
			delivered();
		}, { times: 1 } );
		await loseRecordedDiscard( page );
		await pauseClock( page );
		await confirmDiscard( page, id, url, ADMIN.password );
		await expect( bindingToDiscard( page, id ) ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		await expect.poll( async () => ( await calls() ).starts.length ).toBe( 1 );
		// Not before the bound.
		await page.clock.runFor( ( 10 * 3000 ) - 1 );
		expect( ( await calls() ).starts ).toHaveLength( 1 );
		// At the bound.
		await page.clock.runFor( 1 );
		const [ first, second ] = ( await calls() ).starts;
		expect( second - first ).toBe( 10 * 3000 );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		// The answered reading has left the count of open requests before the held answer is
		// released: only the held request is open. Before, the test read the count of a helper
		// that took a request out of it one timer task after its answer, and could read 2.
		await expect.poll( async () => ( await calls() ).open ).toBe( 1 );
		release();
		await late;
		await expect.poll( async () => ( await calls() ).open ).toBe( 0 );
		await expect( bindingToDiscard( page, id ) ).toHaveCount( 0 );
		await expect( discardedBinding( page, id ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'a refusal of access by the list of bindings ends the readings when it arrives and says so', async ( { page } ) => {
	// After a lost answer, the list of bindings refuses this account (403) while another list of
	// the same reading never answers. Before, the page waited for every list of that reading, the
	// bound then queued the next reading, and the page went on asking without saying why.
	const id = '20261128T160000Z-0d3062';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		await page.clock.install();
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const review = bindingToDiscard( page, id );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review.locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		await page.route( isList, ( route ) => route.fulfill( { status: 403, json: { code: 'rest_forbidden', message: 'Sorry, you are not allowed to do that.', data: { status: 403 } } } ) );
		await page.route( ( requestURL ) => /\/undo(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) ), () => new Promise( () => {} ), { times: 1 } );
		await page.route( isDiscard, ( route ) => route.abort( 'connectionreset' ), { times: 1 } );
		await pauseClock( page );
		await confirmDiscard( page, id, url, ADMIN.password );
		// The list says why it cannot be read, in place of its cards; the outcome area says what
		// that means for the discard, with its job and log.
		await expect( page.getByRole( 'alert' ).filter( { hasText: 'Sorry, you are not allowed to do that.' } ) ).toBeVisible();
		const unknown = page.locator( '.bfr-discard-unknown' ).filter( { has: page.getByRole( 'heading', { name: id, exact: true } ) } );
		await expect( unknown ).toContainText( 'this account may no longer read the lists, so this tab cannot tell whether the binding was discarded. Sign in again and reload this page' );
		await expect( unknown.getByRole( 'button', { name: 'Show the log of this job' } ) ).toBeVisible();
		await page.clock.runFor( 60 * 1000 );
		expect( ( await calls() ).starts ).toHaveLength( 1 );
		expect( storedJob( id ).data ).toHaveProperty( 'database_owner' );
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'the Restores tab stops reading the lists after ten readings in a row that failed, and says so', async ( { page } ) => {
	// After a lost answer, every list of bindings fails. Before, the page read the lists every nine
	// seconds for as long as the tab was open.
	const id = '20261128T160000Z-0d3063';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		await page.clock.install();
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const review = bindingToDiscard( page, id );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review.locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		await page.route( isList, ( route ) => route.fulfill( { status: 500, json: { code: 'backups_for_restic_database_discard_storage', message: 'The plugin could not read or write the jobs in its private working directory.', data: { status: 500 } } } ) );
		await page.route( isDiscard, ( route ) => route.abort( 'connectionreset' ), { times: 1 } );
		await pauseClock( page );
		await confirmDiscard( page, id, url, ADMIN.password );
		const unknown = page.locator( '.bfr-discard-unknown' ).filter( { has: page.getByRole( 'heading', { name: id, exact: true } ) } );
		for ( let reading = 1; reading <= 10; reading++ ) {
			// Each reading has answered before the clock runs on to the next one.
			await expect.poll( async () => await calls() ).toEqual( { open: 0, starts: expect.any( Array ) } );
			expect( ( await calls() ).starts ).toHaveLength( reading );
			await expect( unknown ).toHaveCount( reading < 10 ? 0 : 1 );
			await page.clock.runFor( 3 * 3000 );
		}
		await page.clock.runFor( 60 * 1000 );
		expect( ( await calls() ).starts ).toHaveLength( 10 );
		// The failed list took the card away: the outcome area says it, with the job and its log.
		await expect( unknown ).toContainText( 'this tab could not read the lists 10 times in a row, so it cannot tell whether the binding was discarded, and it stops asking. Reload this page once the site answers again' );
		await expect( unknown.getByRole( 'button', { name: 'Show the log of this job' } ) ).toBeVisible();
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'a list of bindings that answers after a newer one failed is shown, with the outcome of the discard', async ( { page } ) => {
	// After a lost answer, the readings alternate: one whose list of bindings answers after its
	// bound, which carries the outcome, and the next one, which the bound started and whose list
	// fails at once. Before, the failure counted as the newer list shown, so the late list was
	// dropped, and it set the count of failed readings back first: the page asked without end and
	// never showed the outcome.
	const id = '20261128T160000Z-0d3065';
	const held = [];
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		await page.clock.install();
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const review = bindingToDiscard( page, id );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review.locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		let lists = 0;
		await page.route( isList, async ( route ) => {
			if ( 1 === ++lists % 2 ) {
				const response = await route.fetch();
				await new Promise( ( resolve ) => held.push( resolve ) );
				await route.fulfill( { response } );
			} else {
				await route.fulfill( { status: 500, json: { code: 'backups_for_restic_database_discard_storage', message: 'The plugin could not read or write the jobs in its private working directory.', data: { status: 500 } } } );
			}
		} );
		await loseRecordedDiscard( page );
		await pauseClock( page );
		await confirmDiscard( page, id, url, ADMIN.password );
		// The first reading's list is held: at the bound the next reading starts, and its list fails.
		await expect.poll( async () => held.length ).toBe( 1 );
		await page.clock.runFor( 10 * 3000 );
		await expect.poll( async () => ( await calls() ).starts.length ).toBe( 2 );
		await expect( page.getByRole( 'alert' ).filter( { hasText: 'The plugin could not read or write the jobs in its private working directory.' } ) ).toBeVisible();
		await expect.poll( async () => ( await calls() ).open ).toBe( 1 );
		// The late list arrives after the failure of the newer one: it is shown, with the outcome.
		held.shift()();
		await expect.poll( async () => ( await calls() ).open ).toBe( 0 );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		await expect( discardedBinding( page, id ).locator( '.bfr-discarded-binding-tables code' ) ).toHaveCount( 7 );
		await expect( page.locator( '.bfr-discard-unknown' ) ).toHaveCount( 0 );
		// The outcome is known: the page asks no more.
		await page.clock.runFor( 60 * 1000 );
		expect( ( await calls() ).starts ).toHaveLength( 2 );
	} finally {
		while ( held.length ) {
			held.shift()();
		}
		removeJobs( [ id ] );
	}
} );

const isChanges = ( requestURL ) => /\/database-changes(?:[?&]|$)/.test( decodeURIComponent( requestURL.href ) );

/**
 * The undo card of a database restore on the Restores tab.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          id   Job ID.
 * @return {import('@playwright/test').Locator} Card.
 */
function databaseUndoCard( page, id ) {
	return card( page, id ).filter( { has: page.getByRole( 'button', { name: 'Preview database undo' } ) } );
}

test( 'a confirmation refused because the record of its binding cannot be read ends its review and reads the lists, and a busy refusal keeps the form', async ( { page } ) => {
	const id = '20261128T160000Z-0d3064';
	try {
		foreignBinding( id, 'bfr_moved', 'b' );
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const review = bindingToDiscard( page, id );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review.locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		// A busy refusal keeps the review and its form, and the lists are not read again.
		await page.route( isDiscard, ( route ) => route.fulfill( { status: 409, json: { code: 'backups_for_restic_database_discard_busy', message: 'Another request is working on the jobs of the plugin right now, so the binding was not discarded.', data: { status: 409 } } } ), { times: 1 } );
		await confirmDiscard( page, id, url, ADMIN.password );
		await expect( review ).toContainText( 'Another request is working on the jobs of the plugin right now, so the binding was not discarded.' );
		await expect( review.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toBeEnabled();
		expect( ( await calls() ).starts ).toHaveLength( 0 );
		// A refusal for a record that cannot be read, answered with 500, ends the review, and the
		// lists are read again. Before, the form was offered again beside lists that still offered it.
		await page.route( isDiscard, ( route ) => route.fulfill( { status: 500, json: { code: 'backups_for_restic_database_cleanup_unreadable', message: 'The record of the cleanup of the private tables of this database restore cannot be read or no longer matches those tables, so the plugin can neither remove them nor discard their binding.', data: { status: 500 } } } ), { times: 1 } );
		await review.getByLabel( 'Your WordPress password' ).fill( ADMIN.password );
		await review.getByRole( 'button', { name: 'Discard binding', exact: true } ).click();
		await expect( review ).toContainText( 'The record of the cleanup of the private tables of this database restore cannot be read' );
		await expect( review.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toHaveCount( 0 );
		await expect.poll( async () => ( await calls() ).starts.length ).toBe( 1 );
		expect( storedJob( id ).data ).toHaveProperty( 'database_owner' );
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'one answer of the lists shows the outcomes of two discards whose answers were lost', async ( { page } ) => {
	// Both discards are recorded and both answers lost, and the lists answer only after both:
	// the newest reading shows both. Before, the second outcome took the place of the first.
	const first = '20261128T160000Z-0d3065';
	const second = '20261128T160000Z-0d3066';
	try {
		foreignBinding( first, 'bfr_moved', 'a' );
		foreignBinding( second, 'bfr_moved', 'b' );
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		for ( const id of [ first, second ] ) {
			await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
			await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		}
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		await page.route( isList, async ( route ) => {
			await held;
			await route.fallback();
		} );
		for ( const id of [ first, second ] ) {
			await loseRecordedDiscard( page );
			await confirmDiscard( page, id, url, ADMIN.password );
			await expect( bindingToDiscard( page, id ) ).toContainText( 'The answer to the confirmation did not arrive, so the binding may or may not have been discarded.' );
		}
		release();
		const results = page.locator( '.bfr-discarded' );
		for ( const id of [ first, second ] ) {
			await expect( results.filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		}
		await expect( results ).toHaveCount( 2 );
	} finally {
		removeJobs( [ first, second ] );
	}
} );

test( 'a pending discard whose binding turns out to be this database’s closes its review and offers no confirmation', async ( { page } ) => {
	// The discard is opened from the undo card, its answer is lost before it reaches the server,
	// and the site is connected to the database that holds the tables: the complete list of
	// bindings to discard leaves the binding out, while the list of undoable changes still has the
	// job. Before, the review kept saying that it waited and kept its confirmation.
	const id = '20261128T160000Z-0d3067';
	try {
		foreignBinding( id, 'bfr_moved', 'c' );
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		const undo = databaseUndoCard( page, id );
		await undo.getByRole( 'button', { name: 'Preview database undo' } ).click();
		const review = undo.locator( '.bfr-database-discard-review' );
		await review.getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( review.locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		await page.route( isDiscard, ( route ) => route.abort( 'connectionreset' ), { times: 1 } );
		await page.route( isList, async ( route ) => {
			const response = await route.fetch();
			const answer = await response.json();
			await route.fulfill( { response, json: { ...answer, complete: true, jobs: answer.jobs.filter( ( entry ) => entry.job !== id ) } } );
		} );
		await review.getByLabel( 'I have reviewed what this discard forgets and noted the table names.' ).check();
		await review.getByLabel( 'Type the site address to confirm' ).fill( url );
		await review.getByLabel( 'Your WordPress password' ).fill( ADMIN.password );
		await review.getByRole( 'button', { name: 'Discard binding', exact: true } ).click();
		await expect( review ).toContainText( 'the lists that this tab read again list this binding neither to discard nor among the discarded bindings: this site may use the database that holds its tables again' );
		await expect( review.getByRole( 'button', { name: 'Discard binding', exact: true } ) ).toHaveCount( 0 );
		await expect( undo.getByRole( 'button', { name: 'Preview database undo' } ) ).toHaveAttribute( 'aria-disabled', 'false' );
		expect( storedJob( id ).data ).toHaveProperty( 'database_owner' );
	} finally {
		removeJobs( [ id ] );
	}
} );

test( 'once an answer has shown a binding as discarded, an older answer of the undo list puts no undo card for it on the page', async ( { page } ) => {
	// The confirmation reaches the server only after the reading that follows its lost answer was
	// sent, and the list of undoable changes of that reading answers late, after the next reading
	// showed the discard; the next reading's own list of changes stalls. Before, the older answer
	// put back the undo card of the discarded binding beside the other's.
	const id = '20261128T160000Z-0d3068';
	const other = '20261128T160000Z-0d3069';
	let releaseNewer = () => {};
	try {
		foreignBinding( id, 'bfr_moved', 'c' );
		foreignBinding( other, 'bfr_moved', 'e', true );
		await page.clock.install();
		await page.route( '**/*', ( route ) => route.fallback() );
		await openBackups( page, 'restores' );
		const url = new URL( page.url() ).origin;
		for ( const job of [ id, other ] ) {
			await expect( databaseUndoCard( page, job ) ).toHaveCount( 1 );
		}
		await bindingToDiscard( page, id ).getByRole( 'button', { name: 'Review the discard of this binding' } ).click();
		await expect( bindingToDiscard( page, id ).locator( '.bfr-database-discard-tables code' ) ).toHaveCount( 7 );
		const calls = await listCalls( page );
		let request = null;
		await page.route( isDiscard, async ( route ) => {
			request = route.request();
			await route.abort( 'connectionreset' );
		}, { times: 1 } );
		let releaseOlder;
		const older = new Promise( ( resolve ) => {
			releaseOlder = resolve;
		} );
		const newer = new Promise( ( resolve ) => {
			releaseNewer = resolve;
		} );
		let changes = 0;
		await page.route( isChanges, async ( route ) => {
			++changes;
			if ( 1 === changes ) {
				const response = await route.fetch();
				await older;
				await route.fulfill( { response } );
			} else {
				await newer;
				await route.fallback();
			}
		} );
		await pauseClock( page );
		await confirmDiscard( page, id, url, ADMIN.password );
		await expect.poll( () => changes ).toBe( 1 );
		await expect.poll( async () => ( await calls() ).starts.length ).toBe( 1 );
		await replayDiscard( page, request );
		// That reading has not answered: at the bound the next one starts and shows the discard. The
		// clock runs past the bound by POLL_MS, where the next reading started before 2026-11-29 too.
		await page.clock.runFor( 11 * 3000 );
		await expect( page.locator( '.bfr-discarded' ).filter( { hasText: id } ) ).toContainText( 'The answer to the confirmation was lost, but the binding was discarded. Nothing was dropped.' );
		releaseOlder();
		// Only the stalled list of changes is open now.
		await expect.poll( async () => ( await calls() ).open ).toBe( 1 );
		await expect( databaseUndoCard( page, id ) ).toHaveCount( 0 );
		await expect( databaseUndoCard( page, other ) ).toHaveCount( 1 );
	} finally {
		releaseNewer();
		removeJobs( [ id, other ] );
	}
} );
