=== APK Blocks ===
Contributors: appliancepartsking
Tags: gutenberg, blocks, woocommerce, sidebar, products
Requires at least: 6.8
Tested up to: 6.8
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 9.9
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A collection of custom Gutenberg blocks for WooCommerce. The first block is the APK Product Sidebar.

== Description ==

APK Blocks is a modular, extensible block library for WooCommerce stores. It is
architected so that new blocks can be added simply by dropping a new folder into
`src/blocks/` — the plugin discovers and registers compiled blocks automatically.

= APK Product Sidebar =

A sidebar-friendly block that displays a curated list of WooCommerce products.

Features:

* Manual product selection by product, or automatic selection by product category.
* Configurable heading/title.
* Configurable number of products.
* Sorting options (newest, title, price, popularity, rating, menu order, random).
* Show / hide the product image, title, price and Add to Cart button.
* Selectable image size.
* Server-side rendering with a live preview inside the editor (ServerSideRender).

== Installation ==

1. Upload the `apk-blocks` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress Plugins screen.
2. From the plugin directory, install dependencies and build the assets:
   `npm install`
   `npm run build`
3. Activate the plugin through the "Plugins" screen in WordPress.
4. Ensure WooCommerce is installed and active.
5. Add the "APK Product Sidebar" block to any post, page or template area.

== Frequently Asked Questions ==

= Does this require WooCommerce? =

Yes. The APK Product Sidebar block queries WooCommerce products. An admin notice
is shown if WooCommerce is not active.

= How do I add another block? =

Create a new folder under `src/blocks/` containing a `block.json`, `index.js`,
`edit.js`, `save.js` and (optionally) a `render.php`. Run `npm run build`. The
new block is registered automatically — no changes to the plugin bootstrap are
needed.

== Changelog ==

= 1.0.0 =
* Initial release.
* Added the APK Product Sidebar block.
