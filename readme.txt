=== DokimiAI SNS for WooCommerce ===
Contributors: dokimiai
Tags: woocommerce, social media, marketing, products, product feed
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 8.0
WC tested up to: 11.3

Connect your store to DokimiAI SNS, an online service that prepares social media posts for your products. You need an account with the service.

== Description ==

This plugin is the WooCommerce connector for **DokimiAI SNS**
(https://sns.dokimiai.io/), a service operated by WPKNET Inc. **Using it requires
a DokimiAI SNS account**, which you create (or sign in to) when you click
"Connect to DokimiAI SNS".

DokimiAI SNS prepares social media posts for your products. You review each
post and schedule it in the DokimiAI SNS console: posts are published only
after the shop owner has checked them.

The plugin does three things:

1. **Connect** — one button opens DokimiAI SNS in a new tab, where you create
   your account or sign in, and registers your store with the service.
2. **Keep products up to date** — after you connect, the plugin sends your
   published products to the service, and sends changes when a product is
   saved or deleted, or goes in or out of stock, so posts never promote an item
   you cannot sell.
3. **Open the console** — a link that opens the DokimiAI SNS console in a new
   tab, where you connect your social media accounts and review and schedule
   posts.

The plugin has no posting screens of its own and shows nothing on your store's
pages.

**Pricing:** DokimiAI SNS is a paid service, with a free trial. The plugin
itself is free, and none of its features are locked: there are no license
keys, no paid add-ons and no time limits in the plugin. Plans and billing are
handled entirely on the DokimiAI SNS service.

Nothing is sent to the service until you click "Connect to DokimiAI SNS" and
agree to the data that will be sent. See "External services" below.

DokimiAI SNS currently accepts stores served over https whose prices are in
Japanese yen (JPY).

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to **WooCommerce > DokimiAI SNS**.
3. Read what will be sent, tick the box to agree, and click **Connect to DokimiAI SNS**.
4. In the new tab, create your DokimiAI SNS account or sign in, and confirm the connection.
5. Back in WordPress, the page shows "Connected". Click **Open the DokimiAI SNS console** to connect your social media accounts, then review and schedule your posts there.

== External services ==

This plugin connects to **DokimiAI SNS** (https://sns.dokimiai.io/), a service
operated by WPKNET Inc. that prepares social media posts for online stores. The
service is needed to create the posts; the plugin only connects the store and
keeps the product information on the service up to date. It connects only to
`https://sns.dokimiai.io`, using the WordPress HTTP API over https.

Nothing is sent before you click "Connect to DokimiAI SNS" on the plugin's
page and tick the box to agree. Loading WordPress, activating the plugin or
opening its page does not contact the service.

**When you click "Connect to DokimiAI SNS"**

* Your browser opens `https://sns.dokimiai.io/connect/woo` in a new tab. The
  address includes your store URL, the address of the plugin's page in your
  WordPress admin (so the service can send you back there) and a random
  one-time value that protects the connection. You create an account or sign in
  on the service's own site; the plugin does not send your email address or any
  other account details.
* When you come back, your site sends the one-time code it received, your
  store URL and the same random value to
  `https://sns.dokimiai.io/connect/woo/token`, and receives a connection key,
  which is stored in your WordPress database.

**After connecting**

The plugin sends, for each published product that is visible in the catalog:
the product name, category name (the first category), SKU (or "woo-" followed
by the product ID when there is no SKU), product ID, price (including tax, in
your store currency), image URLs, stock status, product page URL and
last-updated time, together with your store URL. Every request is signed with
the connection key.

* Sent to: `https://sns.dokimiai.io/api/v1/products/feed`
* When: right after connecting, once a day, when you click "Send all products
  now", and whenever a product is created, saved, trashed or deleted, or its
  stock status changes.

**What is not sent:** no personal information about your store's buyers is
sent — no customer, order or payment data.

**Disconnecting:** when you click "Disconnect", a signed request is sent to
`https://sns.dokimiai.io/connect/woo/disconnect`; the service stops receiving
products from your store and deletes the connection key. You can also ask for
deletion by email at info@sns.dokimiai.io.

* DokimiAI SNS terms of service: https://sns.dokimiai.io/en/terms
* DokimiAI SNS privacy policy: https://sns.dokimiai.io/en/privacy

== Frequently Asked Questions ==

= Do I need a DokimiAI SNS account? =

Yes. The plugin is a connector for the DokimiAI SNS service. You create the
account, or sign in, in the new tab that opens when you click "Connect to
DokimiAI SNS".

= Is the plugin free? =

Yes. The plugin is free and every feature in it works without payment, a
license key or a time limit. DokimiAI SNS, the service it connects to, is a
paid service with a free trial; that is handled on the service, not in the
plugin.

= Does the plugin publish to social media from WordPress? =

No. Connecting social media accounts, reviewing posts and scheduling them are
all done in the DokimiAI SNS console, and a post is published only after the
shop owner has checked it. Use **Open the DokimiAI SNS console** on the
plugin's page.

= What data is sent, and when? =

Only product information and your store URL (listed under "External
services"), and only after you click "Connect to DokimiAI SNS". No personal
information about your buyers is sent.

= How do I stop sending data? =

Click **Disconnect** on the plugin's page. The connection key is deleted from
your site and from the service, and no more products are sent. Deleting the
plugin also removes the key and all plugin settings from your site.

= Which stores are supported? =

Stores served over https whose prices are in Japanese yen (JPY).

= Where can I get help? =

Use the support forum for this plugin, email info@sns.dokimiai.io, or use the
contact form at https://sns.dokimiai.io/contact.

== Screenshots ==

1. The plugin's page before connecting: what will be sent, the consent box and the Connect button.

== Changelog ==

= 1.0.0 =
* First release: connect to DokimiAI SNS, send product changes and stock-outs, open the console.
