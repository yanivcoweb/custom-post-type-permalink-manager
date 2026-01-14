=== Custom Post Type Permalink Manager ===
Contributors: yourname
Tags: permalink, custom post type, breadcrumbs, yoast
Requires at least: 5.0
Tested up to: 6.4
Stable tag: 1.0.0
Requires PHP: 7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Customize permalink structure for custom post types with a customizable base path structure.

== Description ==

This plugin allows you to customize the permalink structure for your custom post types. You can:

* Set a custom base path (e.g., "newsroom")
* Configure URL slugs for each custom post type
* Automatically fix Yoast SEO breadcrumbs to include the base path
* Manage all settings from a simple admin interface

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/custom-post-type-permalink-manager` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to Settings → CPT Permalinks to configure your post types
4. Go to Settings → Permalinks and click "Save Changes" to flush rewrite rules

== Frequently Asked Questions ==

= How do I configure the plugin? =

Go to Settings → CPT Permalinks in your WordPress admin. Enable the post types you want to modify and configure their URL slugs.

= Do I need to flush rewrite rules? =

Yes, after saving settings, go to Settings → Permalinks and click "Save Changes" to ensure the new URLs work correctly.

= Does this work with Yoast SEO? =

Yes, the plugin automatically fixes Yoast SEO breadcrumbs to include your base path in the correct order.

== Changelog ==

= 1.0.0 =
* Initial release

