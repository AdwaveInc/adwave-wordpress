=== Adwave for WooCommerce ===
Contributors: adwave
Tags: woocommerce, advertising, conversion tracking, analytics, ads
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds the Adwave tag to your site and reports paid WooCommerce orders and refunds, so you can see which ads bring in sales.

== Description ==

Adwave runs a small business's ads on Google, Facebook, Instagram, YouTube, streaming TV and more from one daily budget. This plugin connects your WordPress site to your Adwave account.

* Adds the Adwave tag to every page.
* Reports each paid WooCommerce order once, with its total and currency.
* Reports refunds, so your sales figures stay right.
* Sends orders in the background, so checkout doesn't wait. If Adwave can't be reached, the plugin tries again for about 30 days.
* Works with the block checkout, the classic checkout and High-Performance Order Storage.

You need an Adwave account. Without WooCommerce, the plugin only adds the tag.

== Installation ==

1. Install and activate the plugin.
2. In Adwave, open Tracking, choose WordPress, then Set up the plugin, and copy your setup code.
3. In WordPress, open Settings, then Adwave. Paste the code and save.

If you pasted the Adwave tag into your site before, remove it: the plugin adds it for you.

== Frequently Asked Questions ==

= Does it do anything before I paste a setup code? =

No. Until a code is saved, the plugin loads nothing and sends nothing.

= Which orders are reported? =

Orders that reach Processing or Completed after you save the setup code. Each order is counted once.

= What about visitors who decline tracking? =

The Adwave tag follows your cookie banner and the browser's Global Privacy Control signal. When a shopper has declined, the plugin leaves out their email, and Adwave doesn't share the order with ad networks.

== External services ==

This plugin connects to Adwave (https://adwave.com), the service your account is with. It needs Adwave to measure your ads.

* Every page loads the Adwave tag from the Adwave address in your setup code (waverunner.adwave.com). The tag reports page views and sets first-party cookies.
* When an order is paid, the plugin sends Adwave the order number, total, currency, payment time, billing email, and the visitor and click ids from the tag's cookies. When an order is refunded, it sends the order number, amount, currency and time.

Terms: https://adwave.com/terms
Privacy policy: https://adwave.com/privacy

== Changelog ==

= 1.0.1 =
* Reports a paid order that another plugin moved to its own status, such as Shipped, before the report was sent.

= 1.0.0 =
* First version.
