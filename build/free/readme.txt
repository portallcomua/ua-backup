=== UA Backup ===
Contributors: portallcomua
Tags: backup, restore, migration, database
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create a complete WordPress backup containing website files and the database in one ZIP archive. Restore or migrate a site with the included standalone installer.

== Description ==

UA Backup creates a complete backup of your WordPress website. Website files and the database are packaged into a ZIP archive that you can download and store safely.

The plugin includes a standalone installer for restoring the backup on a new hosting account or moving a site to another server. The installer updates the site URL and database settings and supports changing the database table prefix.

== Features ==

* Full website files and database backup in one ZIP archive.
* Progress indicator that reports the real backup process.
* ZIP integrity verification before a backup is made available.
* Protection against starting multiple backup jobs at the same time.
* Backup archive list with download and delete actions.
* Standalone installer included in the archive.
* Database connection test before restoration.
* Option to choose a database table prefix.
* Select an administrator from the backup or create a new administrator.
* Keep the existing administrator password when no new password is entered.
* Serialized-data-safe site URL replacement during restoration.
* Automatic update of database settings in wp-config.php.
* Cleanup of temporary installer files after successful restoration.
* Ukrainian, English, Polish and German administration translations.

== Installation ==

1. Upload the plugin ZIP through Plugins -> Add New -> Upload Plugin.
2. Activate UA Backup.
3. Open Tools -> UA Backup.

== Creating a backup ==

1. Open Tools -> UA Backup.
2. Click Create backup.
3. Wait until the progress indicator confirms completion.
4. Download the ZIP archive from the backups list.

== Restoring or migrating a site ==

1. Create a new, empty database on the destination hosting.
2. Upload the backup ZIP to the destination website root and extract it.
3. Open https://your-domain.example/installer.php.
4. Enter the destination database details and test the connection.
5. Complete the restore and verify the website and administrator login.

Important: create an additional backup of the destination hosting files and database before replacing an existing website. Keep the original ZIP until the restored website has been checked.

== Frequently Asked Questions ==

= Does the backup include the database? =

Yes. UA Backup packages the website files and database in one ZIP archive.

= Can I move my website to another hosting provider? =

Yes. Upload and extract the archive on the destination server, then run installer.php and enter the destination database details.

= What PHP version is required? =

PHP 7.4 or newer, with the ZipArchive extension enabled.

== Changelog ==

= 2.4.2 =
* Refresh the Free updater cache after release version changes.

= 2.4.2 =
* Synchronize the Free release metadata with the unified GitHub update channel.

= 2.3.0 =
* Prepared the WordPress.org Free edition as a standalone backup and restore plugin.
* Removed external payment, license, PRO and custom GitHub update code from the WordPress.org edition.
* Kept complete ZIP backup and standalone restore functionality.
