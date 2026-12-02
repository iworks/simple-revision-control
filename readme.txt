=== PLUGIN_TITLE ===
Contributors: iworks
Donate link: https://ko-fi.com/iworks?utm_source=simple-revision-control&utm_medium=readme-donate
Tags: PLUGIN_TAGS
Requires at least: PLUGIN_REQUIRES_WORDPRESS
Tested up to: PLUGIN_TESTED_WORDPRESS
Stable tag: PLUGIN_VERSION
Requires PHP: PLUGIN_REQUIRES_PHP
License: GPLv3 or later

PLUGIN_TAGLINE

== Description ==

PLUGIN_TAGLINE


***Simple Revision Control*** is a WordPress plugin that provides an easy way to manage and limit the number of post revisions stored for each post type on your site. Unlike editing the `wp-config.php` file—which only allows setting a single revision limit for all post types—this plugin lets you specify a different revision limit for each post type individually. You can also enable or disable revision support per post type and delete unwanted revisions directly from the plugin’s settings.

= Key features =

* Set custom revision limits for each post type, rather than a global limit.
* Enable or disable revisions for post types that don’t support them by default.
* Delete all unwanted revisions with a single click to keep your database clean.
* Simple setup and configuration via the WordPress admin under Settings → Revisions.
* No coding required—ideal for users who prefer not to edit `wp-config.php`.

This plugin is especially useful for site owners who want granular control over revision storage to optimize database performance and avoid unnecessary clutter, without needing to modify core WordPress files.

= Asset image =

[My Filing Cabinet](http://www.flickr.com/photos/theenmoy/8078124630/) by [Theen Moy](http://www.flickr.com/photos/theenmoy/) Creative Common

= GitHub =

The Simple Revision Control plugin is available also on [GitHub](https://github.com/iworks/simple-revision-control).

== Installation ==

1. Upload Simple Revision Control to your plugins directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Configure numer of revision using Settings -> Revisions

== Frequently Asked Questions ==

= Should I edit `wp-config.php` file instead install this plugin? =

If you are able to edit `wp-config.php` file or you want to have only one number of revisions for all post types, then please consider do not install this plugin, instead just edit `wp-config.php` file.

= Why this plugin is better than the entry in `wp-config.php` file? =

You can set up a number of revisions by post type. Setting in `wp-config.php` file allows setting only one number of revisions for all post types. You can add od remove revisions support per post types. At least you can delete unwanted revisions.

== Screenshots ==

1. Set up with post types.
1. Info screen with ability to delete revisions by post type.
1. Entries list screen with ability to delete revisions by element.

== Changelog ==

= 2.3.0 (2026-12-02) =
* The build system has been migrated from Grunt to Bun.
* The "Tested up to" value has been updated to WordPress 7.1.
* Security hardening: added a capability check to the AJAX revisions-deletion handler and an ABSPATH guard in `etc/options.php`.
* All translations output is now escaped (buttons, JSON error messages, post-type labels).
* Replaced `filter_input()` with the WordPress-canonical `$_POST`/`$_GET` handling (sanitize + `wp_unslash()`), adding a PHPUnit suite covering settings tampering and security-gate bridging (25 tests).
* Removed the unused CSS build step — the plugin ships no SCSS/CSS sources.
* Renamed the bootstrap globals/function (`simple_revision_control_load()`, `simple_revision_control_get_options()`) to comply with the WordPress prefix conventions (Plugin Check warnings).
* The GitHub release ZIP now always contains compiled `.mo` translation files.
* New: revision age limit — per post type you can now choose to keep revisions only for a limited time (7/30/90/180/365 days). Expired revisions are removed by a daily background task.
* New: "Respect WP_POST_REVISIONS" option (Info & Tools) — when enabled, post types in "Unlimited revisions" mode use the `WP_POST_REVISIONS` value from `wp-config.php` instead of forcing unlimited. Default: off (plugin overrides the constant, as before).
* New: notice on the settings page when the `WP_POST_REVISIONS` constant actually limits revisions — it shows the current value, whether the plugin respects or overrides it, and marks the "settings not available" state as an error when the constant is `false`.
* The utilization table (Info & Tools) now always shows all three columns — empty Info/Actions cells display "—".
* The options page is now grouped by post type, with CPT sections listed before the "Info & Tools" tab (now the last tab).
* Per-post-type "Mode" and "number of revisions" settings are disabled on the options page while "Respect WP_POST_REVISIONS" is on.

= 2.2.5 - 2026-07-17 =
* **Dependencies**: Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 3.1.1 and the [iWorks Rate](https://github.com/iworks/iworks-rate) module to version 2.3.2.

= 2.2.4 - 2025-07-10 =
* **Dependencies**: Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 3.0.7 and the [iWorks Rate](https://github.com/iworks/iworks-rate) module to version 2.3.1.

= 2.2.3 (2025-05-08) =
* Added escaping functions in multiple areas for improved security.
* Fixed `Short Description` section in `readme.txt` was too long.
* Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 3.0.0.

= 2.2.2 (2025-03-13) =
* Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 2.9.8.

= 2.2.1 (2025-02-21) =
* The build process has been improved.
* Updated the [iWorks Rate](https://github.com/iworks/iworks-rate) module to version 2.2.3.
* Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 2.9.5.

= 2.2.0 (2024-02-15) =
* The security of deleting previous versions has been improved, normal entries should not be deleted from now on.
* Updated the [iWorks Rate](https://github.com/iworks/iworks-rate) module to version 2.1.6.
* Updated the [iWorks Options](https://github.com/iworks/wordpress-options-class) module to version 2.9.1.

Older changelog entries are available in [CHANGELOG.md](CHANGELOG.md).

== Upgrade Notice ==

