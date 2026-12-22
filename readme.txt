=== UA Backup ===
Contributors: portallcomua
Tags: backup, restore, migration, database, sync
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

UA Backup PRO includes the complete backup and restore workflow plus the existing local-to-hosting site update feature. PRO activation and payments are managed centrally by UA Project Manager / Pay Box.

== Description ==

UA Backup PRO is the paid edition of UA Backup. It retains all Free backup and restore tools and unlocks the existing incremental update workflow that transfers selected changed files and database tables from a local development site to a hosting website.

The PRO feature compares local and remote files and normalized database tables, leaves matching content untouched, lets the administrator review and select changes, rewrites local URLs to the hosting URL, and creates a safety snapshot before applying selected database changes.

Payments and license status are handled by UA Project Manager / Pay Box. Freemius and Privat Konvert details, product price, product ID, plan ID and secret key are configured centrally in Project Manager and are not stored in this plugin.

== Free and PRO ==

* Free: complete ZIP backup, download, and restore from the standalone installer.
* PRO: everything in Free, plus updating an existing hosting website from the local copy using the built-in local-to-hosting update workflow.

== Installation ==

1. Deactivate and remove the Free UA Backup plugin before installing UA Backup PRO. Do not keep both editions active at the same time.
2. Upload the UA Backup PRO ZIP through Plugins -> Add New -> Upload Plugin.
3. Activate UA Backup PRO.
4. Open Tools -> UA Backup and check the PRO activation status.

== Local site to hosting update ==

1. Install and activate UA Backup PRO on both the local source site and the destination hosting site.
2. Activate PRO using the same purchaser email or the configured domain license.
3. On the destination site, enable receiving updates and copy its synchronization key.
4. On the local site, enter the destination URL and synchronization key.
5. Analyze the differences, review the changed files and database tables, and select what should be updated.
6. Keep the pre-update snapshot option enabled, then apply the selected changes.
7. Verify the destination website after the update.

Important: updating selected database tables can overwrite newer live data in those tables. Review the selection carefully. Keep a separate backup of the hosting website before major updates.

== Payments ==

The Freemius checkout and Privat Konvert payment options are supplied by the UA Project Manager / Pay Box service configured with slug `ua-backup`. Prices and payment credentials are not hardcoded in UA Backup PRO.

== Changelog ==

= 2.4.2 =
* Fetch the configured Pay Box service on the PRO screen so checkout and license options appear after setup.

= 2.4.2 =
* Synchronize the Free and PRO release metadata for the unified GitHub updater.

= 2.3.6 =
* Cache successful Pay Box license status checks for 15 minutes.
* Add a request lock to prevent simultaneous duplicate status API calls.
* Cache temporary API errors briefly to avoid repeated requests during outages.


= 2.3.0 =
* PRO edition built from the complete UA Backup 2.2.8 backup and restore engine.
* Connected PRO status, Freemius checkout and Privat Konvert requests to UA Project Manager / Pay Box.
* Restricted the existing local-to-hosting update workflow to active PRO installations.
