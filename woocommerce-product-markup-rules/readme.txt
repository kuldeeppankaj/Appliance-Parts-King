=== WooCommerce Product Markup Rules ===
Contributors: yourname
Tags: woocommerce, pricing, markup, price rules
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Apply configurable percentage markups to WooCommerce product prices based on price ranges.

== Description ==

WooCommerce Product Markup Rules lets you automatically increase product prices
by a percentage that depends on the product's base price band. Configure a
markup percentage for each of seven price ranges and toggle individual ranges
or the whole system on and off.

Features:

* Global enable/disable switch.
* Seven configurable price-range rules, each with its own percentage and toggle.
* Works with simple products, variable products, variations and sale prices.
* Markup is applied consistently on the shop, product page, cart, mini-cart and checkout.
* Prices remain untouched on the wp-admin product edit screen.
* Translation ready, HPOS compatible, PHP 8.0+.

== Installation ==

1. Upload the `woocommerce-product-markup-rules` folder to `/wp-content/plugins/`,
   or upload the ZIP via Plugins → Add New → Upload Plugin.
2. Activate the plugin through the "Plugins" menu in WordPress.
3. Go to WooCommerce → Products Markup Rules to configure your rules.

== Frequently Asked Questions ==

= Does it change the price stored in the database? =

No. The markup is applied on the fly via WooCommerce price filters. Your stored
product prices are never modified.

= How is the final price calculated? =

final_price = price + ( price * markup_percentage / 100 )

== Changelog ==

= 1.0.0 =
* Initial release.
