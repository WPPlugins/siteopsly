=== SiteOpsly – Security, Backups & Monitoring ===
Contributors: maestroweb2026
Tags: security, backup, uptime, vulnerability, login security
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.74
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Login protection, plugin risk scores and safe updates, plus uptime checks, vulnerability alerts and offsite backups when connected.

== Description ==
SiteOpsly keeps an eye on your WordPress site: security, backups and monitoring, with a dashboard at app.siteopsly.com for all your sites.

Works on its own (no account needed):
* Login protection: blocks an address after repeated failed logins, with a log you can review and unblock from
* Backups saved on this server, with download and restore in WordPress admin
* File change checks for WordPress core, plugins and themes
* Plugin risk scores from signals on your site: abandoned plugins, outdated versions, compatibility (WordPress.org checks, off until you turn them on, add release dates and ratings)
* Safe updates with an undo copy and automatic rollback
* Hardening switches: turn off XML-RPC, hide user names, turn off the file editor, hide the WordPress version

When connected to SiteOpsly (free for one site):
* Known vulnerabilities in the plugin and theme versions you run (Wordfence feed and the US National Vulnerability Database)
* Uptime checks every 5 minutes, with an email when the site goes down and comes back
* SSL certificate and domain expiry alerts
* Backups, encrypted and stored offsite (weekly on the free account, daily on paid plans), which you can download or restore from the Backups page in WordPress admin (or download from the dashboard)
* On paid plans: daily offsite backups kept longer, activity log history, client reports

The plugin works the same on every plan. Plans only change what the SiteOpsly service does: Free ($0, 1 site), Starter ($9/month, 3 sites), Pro ($29/month, 20 sites), Agency ($69/month, 50 sites). Yearly billing gets 2 months free; extra sites are $1/month each. Full details: https://siteopsly.com/pricing

Help articles: https://siteopsly.com/docs

== Installation ==
1. In WordPress, go to Plugins > Add New Plugin, search for SiteOpsly, then click Install Now and Activate.
2. Everything under the SiteOpsly menu works from here, without an account.

To connect the site to SiteOpsly (optional):
1. In SiteOpsly (https://app.siteopsly.com), open Sites, click Add site and enter this site's address.
2. Copy the key SiteOpsly shows. In WordPress, open SiteOpsly > Connect, paste the key and click Connect.
3. The site shows as connected in the dashboard within a few minutes.

Full guide: https://siteopsly.com/docs/getting-started

== Frequently Asked Questions ==
= Do I need an account? =
No. Login protection, local backups, file change checks, risk scores and safe updates work without one. Uptime checks, vulnerability alerts and offsite backups need a free or paid SiteOpsly account.

= What does the plugin add to my pages? =
Nothing visible: no scripts, styles or content. Login protection and the hardening switches you turn on apply to every request, and a PHP fatal error is noted when it happens.

= Does SiteOpsly collect telemetry? =
No. When connected, the plugin sends only what the service needs (see External Services).

= Does the plugin load code from a remote server? =
No. The plugin does not use remote code loading or update itself from outside WordPress.

= Can the SiteOpsly dashboard change my site? =
No. Updates and restores are done only in WordPress admin. The dashboard can ask the site to check in, list its plugins and themes, sync now or disconnect: these requests are signed with a key made for your site and checked for age and reuse. It can also start a backup, on schedule or when you click Run backup in the dashboard; that request is checked against the site's connection key, and the backup is made and uploaded exactly like one you start yourself.

= What happens to my backups when I delete the plugin? =
They stay in wp-content/uploads/siteopsly, so deleting the plugin never deletes the only copy of your site. Delete that folder yourself if you don't need them. Everything else the plugin stored (settings, logs and its database table) is removed.

= Does the plugin use exec(), eval(), or shell functions? =
No.

= Where can I get help? =
Help articles: https://siteopsly.com/docs. Email: hello@siteopsly.com

== External Services ==
The plugin uses two outside services. Neither is contacted when you activate it.

= WordPress.org =
WordPress.org checks are off until you turn them on (on the Dashboard, Plugins or Settings page). When they are on, scans and the Dashboard and Plugins pages ask api.wordpress.org about each installed plugin and theme. Each request sends its slug. Answers are kept for 12 hours. Like every request WordPress makes, it also carries your site address and WordPress version.

When WordPress.org checks are on and the SiteOpsly dashboard asks a connected site for fresh data, the plugin has WordPress run its own update check right away instead of waiting (WordPress runs it twice a day on its own).

When you click Safe update, WordPress runs its own update check (which sends your installed plugins and their versions to WordPress.org) and downloads the new version from where that plugin's updates come from, usually WordPress.org.

WordPress.org privacy policy: https://wordpress.org/about/privacy/

= SiteOpsly =
SiteOpsly (api.siteopsly.com) is run by Fidextech LLC. The plugin talks to it only after you connect the site with its connection key (SiteOpsly > Connect). Nothing is sent before that, and disconnecting stops all of it.

What is sent while connected:

* Site details, when you connect, about every 6 hours and after a plugin or theme change: address, name, site ID, WordPress and PHP versions, SSL status, health score, installed plugins and themes (name, slug, version, active, available update), the site's size (files, uploads, plugins, themes, database) and which hardening switches are on. A check-in about every 6 hours sends the same details plus when the last scan and file check ran and what they found.
* Login protection, with each of those syncs: failed logins in the last 24 hours and the last hour, how many addresses they came from, the blocked addresses (when, why and until when), the last 100 failed logins (IP address, the username that was tried, the browser user agent, the time) and login protection alerts. This includes failed logins from up to 7 days before you connected. Login protection does not record successful logins (they are in the activity log below).
* File changes found by the file check (WordPress core, plugins and themes): the path of each added, changed or deleted file, its size, its change time and its file hash. File contents are not sent.
* PHP fatal errors, as they happen: the first line of the message, the file and line (with the server path removed), the page address without its query string, and how many times it happened. Errors from before you connected (up to 20) are sent once you connect.
* Activity log, on every plan: what changed (logins, users, plugins, themes, WordPress updates, posts, and key settings with their old and new values; the admin email address is never included), when, the username and role of who did it, and the IP address for logins. SiteOpsly keeps it for 30, 90 or 365 days on Starter, Pro or Agency; on the Free plan it is not kept. Nothing is recorded while the site is not connected.
* Safe updates: the plugin's name and slug, the old and new version, and the result with any error message.
* Backups: the backup archive, when you start a backup here or SiteOpsly starts a scheduled or requested one. It holds this site's database tables (including user accounts, email addresses and password hashes), the wp-content folder, and copies of wp-config.php and .htaccess. It is encrypted on your server before upload when its PHP supports it (otherwise sent over HTTPS) and stored in SiteOpsly's backup storage on Cloudflare R2; the plugin may upload the pieces there directly. A failed backup is reported with its error message.
* Plan: about every 6 hours the plugin asks SiteOpsly which plan the site is on (site ID and key only).
* Backups page: it asks SiteOpsly for the list of this site's stored backups and the storage used (site ID and key only). Download or Restore of a backup stored in SiteOpsly downloads that backup from SiteOpsly to this server.
* Connector: after you connect, the plugin registers the site's REST address, its public signing key, and the plugin, WordPress and PHP versions, so the dashboard can send the signed requests described in the FAQ.
* When a connected site is disconnected, or the plugin is deactivated or deleted: the site ID and which of the three happened, so the dashboard shows it and the account owner is told.

SiteOpsly terms: https://siteopsly.com/terms
SiteOpsly privacy policy: https://siteopsly.com/privacy
Cloudflare privacy policy: https://www.cloudflare.com/privacypolicy/

== Changelog ==
= 1.0.74 =
* The activity log is recorded on every connected site, whatever the plan. How long SiteOpsly keeps it depends on the plan.
* Rollback after a failed safe update unpacks and swaps plugin folders in SiteOpsly's private folder in uploads (no web access), not in the plugins folder.
* A restore never writes through a symbolic link: a linked file is replaced by the restored file, and nothing is written into a linked folder that leads outside the content folder.
* Plugin and content folder locations come from WordPress's filesystem functions.
* The connection key has new internal names (the old ones said "license"). It moves over by itself when you update: nothing to re-enter.

= 1.0.73 =
* The WordPress.org question is a short notice with Turn on and No thanks, asked once. Turning the checks off in Settings no longer brings it back.
* After a backup that stays on this server (for example when this week's offsite copy is already stored), the Backups page keeps the reason on screen instead of reloading after 2 seconds.
* The storage notes on the Backups page offer more storage or an upgrade.
* The connect screen names the right SiteOpsly menu (Keys & API); a connection error no longer says "license server".
* Rollback after a failed safe update moves plugin folders with WordPress's file functions.

= 1.0.72 =
* WordPress.org checks are now off until you turn them on (Dashboard, Plugins or Settings). Activation contacts no outside service, and the first scheduled scan runs a day after activation.
* Updates and restores are done only in WordPress admin. The dashboard can no longer update plugins or themes or start a restore on the site.
* No plan limits on anything the plugin does on the site: local backups, downloads and restores work the same on every plan.
* Login protection no longer records successful logins, and they are not sent with the site sync (failed logins still are). On Starter and up they stay in the activity log, as before.
* Backups and safety copies are kept in a folder with a random name inside uploads/siteopsly, moved there from the old folders once.
* Rollback after a failed update puts the plugin back in its own folder and keeps it active or inactive as it was.
* Data from WordPress.org and SiteOpsly is cleaned before it is saved. WordPress.org ratings are read on the right scale (stars, not percent).
* Admin styles only apply to SiteOpsly's own screens; the Backups page script is a separate file.
* The SiteOpsly menu sits below Settings.
* Backups stored in SiteOpsly can be downloaded and restored from the Backups page. Files-only backups can be restored. A safety copy whose rollback failed is never replaced by the next restore.
* Backups never include earlier backups, also on multisite or with a moved uploads folder.
* Rollback after a failed update unpacks and checks the copy before touching the plugin, and says so if putting it back failed. Single-file plugins can be safe-updated. The check after an update also finds errors when WP-Cron runs late, on Windows paths and in stack traces.
* On multisite, backups, restores and connecting to SiteOpsly are for network admins only; safe updates need the right to update plugins and respect DISALLOW_FILE_MODS.
* Removed the Alerts page, which never showed anything, and tables and settings nothing used (they are deleted on update).
* Long backups of big sites no longer let a second backup start halfway. Failed restores no longer leave extra safety copies behind.
* A plugin folder that is a symlink is never touched by a restore.
* The connect screen links the SiteOpsly terms and privacy policy.
* On the free SiteOpsly account one offsite backup a week is stored. A backup made before the next one is due stays on this server until a newer one is stored offsite, and the Backups page says when the next offsite copy is due. This is not reported as a failed backup.
* Messages say "connection key" everywhere (was "license key").
* Readme: External Services lists everything sent to WordPress.org and SiteOpsly.

= Earlier versions =
* Released before the plugin was listed on WordPress.org.
