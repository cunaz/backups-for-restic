# Running backups with a real cron job

WordPress runs its scheduled tasks (WP-Cron) only when someone visits the site. The plugin
helps itself: while a job runs, it starts the next slice with a request to its own
`wp-cron.php`, and every five minutes a heartbeat checks whether a backup is due. Two things
can stop that:

- **Few visitors**: no visit, no heartbeat, so a scheduled backup starts late.
- **No loopback**: some hosts block requests from the site to itself. Each slice of a job then
  waits for the next visit.

**Backups → Environment** tells you whether the site can call itself ("Background processing
works") or not. In both cases a cron job in your hosting control panel fixes it: it requests
`wp-cron.php` every five minutes, whether anyone visits or not.

## cPanel

1. Open **Cron Jobs** (section *Advanced*).
2. Under *Common Settings* choose **Once Per Five Minutes** (`*/5 * * * *`).
3. As the command, enter (with your site's address):

   ```bash
   curl -s -o /dev/null "https://example.com/wp-cron.php?doing_wp_cron"
   ```

   If `curl` is not available, `wget -q -O /dev/null "https://example.com/wp-cron.php?doing_wp_cron"`
   does the same.
4. Click **Add New Cron Job**.

## Plesk

1. Open **Websites & Domains → Scheduled Tasks (Cron Jobs) → Add Task**.
2. Task type: **Fetch a URL**; URL: `https://example.com/wp-cron.php?doing_wp_cron`.
3. Run: **Cron style**, `*/5 * * * *`.
4. Save, and use **Run Now** once to see that it works.

## Other control panels and external services

DirectAdmin (*Advanced Features → Cron Jobs*), ISPConfig and most hosting panels have the same
feature under a similar name; use the command from the cPanel section. If your host offers
no cron at all, an external cron service can request the address every five minutes.

Where the panel can only run PHP files, run WordPress' cron script directly, with the path of
your WordPress installation:

```bash
php <wordpress-path>/wp-cron.php
```

Replace `<wordpress-path>` with the folder that holds `wp-config.php`; the file manager of
your hosting panel shows it.

## A live database restore on a site that cannot call itself

The exchange of the live database tables runs only in a request that the plugin brings at
once, after it has put the site into maintenance for a few seconds, and a cron job's next
request comes minutes later. Where the site cannot call itself, or its calls to itself do not
arrive (some hosts answer a request that waits for its answer and drop one that does not), a
cron job therefore does not put the site into maintenance for it: keep the **Restores** tab
open, in the browser in which you confirmed the restore, until the exchange has run, or run
`wp backups-for-restic tick --until-idle` at a terminal, which runs the restore up to its exchange
and then tells you to run `wp backups-for-restic tick` once more. The review says so before you
confirm. Where the site's own calls to itself need a `cron_request` filter, as behind HTTP
authentication, the plugin's calls go through that filter too. A filter that sends them to
another host than the site's or a loopback address, as to the name of a container's web server,
is not followed: such a site counts as one that does not call itself, and needs the tab or the
command. Without either, the restore waits with the site up, and once it has waited for 15
minutes its next run stops it, before it changes the live database, and the next review says
that the site does not call itself;
backups and file restores are not affected.

## Optional: turn off WP-Cron on visits

Once the cron job runs, visitors no longer need to trigger WP-Cron. Add this line to
`wp-config.php`, above the line that says "That's all, stop editing!":

```php
define( 'DISABLE_WP_CRON', true );
```

This only stops WordPress from starting WP-Cron on page views; the cron job and the plugin's
own requests to `wp-cron.php` keep working. **Backups → Environment** then reports
"WP-Cron is disabled" as a reminder that the cron job must keep running. A review of a live
database restore where nothing is known yet of the site's calls to itself sends a probe to
`wp-cron.php` to learn whether they arrive; where it does not arrive, the reviews of the next hour
send none, though reviews made in the same moment can each send one. The probe runs nothing: it
schedules no event and leaves WordPress's cron lock alone, so the cron job's next request runs
what is due as before.

## Check that it works

The proof is a scheduled backup that ran without anyone visiting the site. The dashboard's
"Next backup" time is computed and says nothing about whether WP-Cron runs, and a backup
started with **Back up now** also advances while the dashboard tab is open.

1. Set `DISABLE_WP_CRON` as described above, so that only the cron job can start backups.
2. Do not open the site or its admin area around the scheduled time.
3. Afterwards, open **Backups → Logs**: a backup should have started within a few minutes
   of the scheduled time and finished.

If it did not, the cron job does not reach the site: run the command once by hand in a
terminal, or with the panel's *Run Now* button, and look at the answer.
