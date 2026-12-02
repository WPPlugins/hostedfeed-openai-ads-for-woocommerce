=== ChatGPT Ads & OpenAI Ads for WooCommerce – Sell on ChatGPT Shopping ===
Contributors: syntropicsignal
Tags: chatgpt, chatgpt shopping, chatgpt ads, openai ads, chatgpt business hub
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Get your WooCommerce products into ChatGPT shopping and ChatGPT Ads: product feed for OpenAI Ads and Business Hub, Pixel and Conversions API.

== Description ==

== Sell on ChatGPT with your WooCommerce store ==

Put your WooCommerce products in front of ChatGPT users in two ways: in ChatGPT shopping through ChatGPT Business Hub, and in ChatGPT Ads campaigns through OpenAI Ads. The plugin builds both product files from your catalog, keeps them up to date every day, and gives you their addresses to paste in Business Hub and OpenAI Ads. Shoppers who find your products in ChatGPT buy them in your WooCommerce store.

The optional OpenAI Pixel and Conversions API report visits and orders to OpenAI Ads, so ChatGPT Ads campaigns count your sales, and the order screen shows which orders came from ChatGPT Ads, ChatGPT or other AI assistants.

The plugin creates a CSV feed from published simple WooCommerce products and variations. The feed includes product titles, descriptions, prices, availability, images, and brand data. Choose which product categories to include. WooCommerce settings show the number of products in the catalog, items included in the feed, and excluded items.

OpenAI Ads manages catalog processing and campaign reporting. Product requirements and final product acceptance depend on OpenAI Ads.

== What the WooCommerce integration provides ==

* A WooCommerce product feed for OpenAI Ads and ChatGPT Ads with prices and stock availability.
* Daily catalog updates and manual feed regeneration.
* Product category selection and counts for items included in or excluded from the feed.
* A Hosted URL for adding the product catalog in OpenAI Ads, without manual CSV exports or an API key.

== Optional OpenAI Ads Pixel ==

The optional Pixel measures page and product views, cart additions, checkout starts, placed orders, new customer accounts, and product searches when the WordPress Consent API permits marketing measurement. It uses OpenAI's official measurement library and passes customer e-mail, phone, and name only as SHA-256 hashes. When a browser blocks the library, the store forwards the basic events to OpenAI itself. If another integration already runs the same Pixel ID, the plugin stands down. A one-time test in the plugin checks the Pixel in your store. For each order measured after consent, the order screen shows where the visit came from (ChatGPT Ads, ChatGPT, other AI assistants, search, social media, campaigns and more) and the page it landed on. To measure campaign conversions, create an OpenAI Ads conversion event for `order_created` and assign it to a campaign.

== ChatGPT Business Hub ==

Business Hub manages your company profile and product catalog in ChatGPT, separately from OpenAI Ads campaigns. The plugin prepares a separate Business Hub export next to the OpenAI Ads feed: the same products and prices with the store country from WooCommerce settings as the target country. The Feed tab shows its address and the steps to add it in Business Hub.

== Optional Conversions API ==

With a Conversions API key from OpenAI Ads, the store's server also sends every order placed at checkout to OpenAI Ads, about ten minutes after it is placed. The conversion then arrives even when the shopper's browser blocks the Pixel or the tab is closed. The browser and server copies share an event ID, so OpenAI Ads counts the order once. Customer data goes with the server copy only for orders that the Pixel reported after marketing consent. Orders wait in the WooCommerce Action Scheduler and are retried when OpenAI is unavailable; a rejected key holds them until you save a current key.

== Optional e-mail alerts and weekly summary ==

After you turn them on, the plugin's author e-mails you when the product feed stops updating or loses most of its products, when the Pixel measures no purchases, lacks a consent plugin or runs twice through another integration, and when OpenAI rejects the Conversions API key or orders wait too long to be sent. Every Monday you get a summary of the previous week: orders from ChatGPT Ads, ChatGPT and other AI assistants, their value, the products bought most, and the state of the feed and the Pixel. Notifications are off until you agree, and you can turn them off in the Help tab or from any e-mail.

HostedFeed does not manage campaigns or budgets. Feed generation runs in WordPress and does not require an API key or an external feed synchronization service.

This is an independent integration and is not affiliated with, endorsed by, or sponsored by OpenAI. OpenAI is a trademark of OpenAI, L.L.C. WooCommerce is a trademark of Automattic Inc.

Need help preparing your WooCommerce catalog or connecting the feed to ChatGPT Ads? [Contact Syntropic](https://syntropicsignal.ai/#contact) for technical help with your store's integration.

== Installation ==

1. Install and activate WooCommerce.
2. Upload and activate this plugin.
3. Open WooCommerce > OpenAI Ads.
4. In the Feed tab, select "Generate now."
5. Copy the feed address (Hosted URL) shown by the plugin.
6. In OpenAI Ads, create a feed using Hosted URL and paste the copied address.
7. Keep WP-Cron working so the feed can refresh daily. Stores with little traffic should configure a system cron job to call `wp-cron.php`.

== Frequently Asked Questions ==

= Is an OpenAI Ads account required? =

Yes. The plugin creates the feed file, but the store owner adds its URL and manages its processing in OpenAI Ads.

= Which products are supported? =

Published simple products and published variations of variable products are supported. Each item needs a title, description, public product URL, public image, brand, positive price, and stock status. Variations inherit the parent image, description, brand, and category when needed.

In the plugin settings, you can limit the feed to selected product categories. Selecting a parent category also includes products assigned to its subcategories. With no categories selected, all eligible products are included.

The brand is read from WooCommerce Brands or a product brand attribute. Products without a brand use the store name as their brand. Products assigned to more than one brand are omitted. SKU is not treated as a manufacturer part number; a SKU that no other feed item shares is sent as the offer ID. Physical condition is included only when a `Condition` or `Stan` attribute explicitly contains `new`, `used`, or `refurbished`. Check the resulting feed before using it for second-hand or refurbished goods.

Prices and sale prices are sent as the store shows them, with or without tax according to the WooCommerce tax display setting, for the store's base location. A sale price that is not below the regular price is left out.

Products whose image file is missing from the uploads directory are left out, as are gallery images whose files are missing. Images served from a CDN or offloaded media stay as WordPress reports them. A product that WooCommerce or another plugin fails to read, and a variation repeating the options of another variation, are left out and counted; the rest of the feed is still generated.

When provided by product attributes, color, size, and material are included in the feed. Variations use their selected values and inherit other values from the parent product.

The feed includes the two-letter country code configured as the WooCommerce store location.

= Does the plugin send customer or order data? =

The product feed contains only catalog data. If the optional Pixel is enabled and the WordPress Consent API allows marketing measurement, the Pixel sends page, product, cart, checkout, account registration, product search, and order events. With them it passes the customer's e-mail address, phone number, and first and last name as SHA-256 hashes, the customer number of a registered customer as a SHA-256 hash, and postal code, city, region, and country without hashing. See Privacy and External services for details.

= Is the feed URL public? =

OpenAI must be able to fetch the URL without signing in. The address contains a random token and is not linked from the storefront. Treat it as private. The Feed tab can change the address if needed.

= How often does the feed update? =

The plugin regenerates the complete CSV file daily with WP-Cron. The "Sync now" button updates it on demand.

= Does the plugin support the OpenAI Ads Pixel? =

The Pixel is disabled by default. When enabled, the plugin measures through OpenAI's official library only when the WordPress Consent API allows marketing measurement. A compatible consent management plugin must be installed and configured. Without the WordPress Consent API, or while no consent plugin sets the consent type in it, the Pixel does not measure.

When a browser blocks OpenAI's library or it does not answer within eight seconds, the same page sends the basic events (page and product views, cart additions, checkout starts, and placed orders) to the store's own REST API, which forwards them to OpenAI without customer data. Withdrawing consent stops measurement before any forwarding.

If another integration already initializes OpenAI's library with the same Pixel ID, the plugin stands down so that events are not counted twice.

The order event uses an event ID derived from the order number with a secret key of the store, so OpenAI does not receive the order number itself.

The "Check in the store" button in the Pixel tab opens the store in a new tab and shows which steps of the Pixel ran there. It changes no consent.

To count orders as campaign conversions, create a conversion event in OpenAI Ads using this data source and the `order_created` event, then attach that conversion to your campaign.

= Where do I see which orders came from ChatGPT? =

With the Pixel on, the order confirmation page tells your store where the visit began, after marketing consent: the referring site, the campaign tags (`utm_source`, `utm_medium`, `utm_campaign`), which ad-click parameters the landing address carried (never their values), and the catalog page it landed on. The plugin classifies it into a channel such as ChatGPT Ads, ChatGPT or Google Ads, shows it in the "OpenAI Ads: visit source" box of the order screen, and writes the purchase with its value and product names to the WooCommerce log (WooCommerce > Status > Logs, source `hostedfeed-openai-ads`). This information stays in your store and is not sent to OpenAI.

= What does the Conversions API key do? =

It turns on sending of orders from your store's server. For each order placed at checkout, also one that waits for its payment, the server sends the order value, currency, and products to OpenAI Ads with the same event ID the Pixel uses. For an order the Pixel reported after marketing consent, it also sends the hashed e-mail, phone, names, and customer number, the postal code, city, and country, the ad click and browser references, the shopper's IP address, and browser information. Other orders go without customer data. The key is stored in the WordPress database and is never shown again on the settings screen. Removing the key stops sending; the send history stays on the orders, and orders still waiting go out if a key is saved again within seven days. The same applies while the plugin is deactivated. An order that fails, is cancelled or is refunded before it goes out is not sent.

Orders placed through the WooCommerce checkout (classic or block) and through Breeze 1-click checkout are sent; an order Breeze keeps as Abandoned is sent once the shopper pays. Orders created in the admin, through the REST API or by an import are not sent. Developers can allow another checkout that creates WooCommerce orders with the `pf_oai_ads_capi_checkout_channels` filter, which receives the list of allowed `created_via` values.

= How is the Business Hub export different from the OpenAI Ads feed? =

It has the same products and prices plus a `target_countries` column with the store country set in WooCommerce. The OpenAI Ads feed leaves that column out because OpenAI Ads drops rows that carry it. Both files update together, live under the same private address, and change together when you change the feed address.

= How do I add my WooCommerce products to ChatGPT Business Hub? =

Open WooCommerce > OpenAI Ads > Feed. The ChatGPT Business Hub card has the export address and a button to Business Hub. Sign in with a ChatGPT account, add or claim your company profile and complete the verification, including your store domain. Then, in the products section, choose Hosted URL and paste the address. The export updates with your catalog every day.

= Can shoppers buy inside ChatGPT? =

Shoppers find your products in ChatGPT shopping results and ChatGPT Ads and complete the purchase in your WooCommerce store. Checkout inside ChatGPT (Instant Checkout) is not part of this plugin.

= What do the e-mail notifications send? =

Nothing until you turn them on, on the plugin screen, the Dashboard or the Plugins screen. Then the store sends to the notification service of Syntropic, the plugin's author: the e-mail address you entered, the store's address and name, its language and currency, the plugin and WooCommerce versions, and the address of the plugin settings. Once a day it sends the problems it found, and once a week the order totals: the number and value of all orders and of those from ChatGPT Ads, ChatGPT and other AI assistants, the names of the three products bought most through them, the number of orders sent through the Conversions API, and the number of products in the feed. No customer data is sent. When you deactivate the plugin it tells the service so. You can turn notifications off in the Help tab or from the link in every e-mail.

= Does this plugin manage campaigns or budgets? =

No. It generates and updates the product feed only.

= Where can I get support? =

Email hello@syntropicsignal.ai.

== Privacy ==

The plugin stores the generated product CSV under the WordPress uploads directory at an unguessable URL. Anyone with that URL can read the product data in the file. The product feed does not contain customer details or order data.

When enabled, the OpenAI Ads Pixel works only after marketing consent in the WordPress Consent API. It sends page and product identifiers, cart item identifiers and quantities, checkout starts, account registrations, product searches, and the total and products of placed orders. For a logged-in customer and on the order confirmation page it also passes e-mail address, phone number, first and last name, and customer number as SHA-256 hashes, and postal code, city, region, and country without hashing. The OpenAI library stores the `__oppref` (30 days) and `__obref` (365 days) cookies. When the library is blocked, the plugin sets its own `__oppref` cookie with the ad click reference and clears it when consent is withdrawn. Configure your privacy notice and consent management plugin before enabling the Pixel.

With the Pixel on and after marketing consent, the order confirmation page reports to your store's REST API where the visit began: referring site, campaign tags, the names of ad-click parameters present on the landing address, and the landing catalog page. The store keeps this with the order, also for an order paid later, and writes the order (order number, status, value, currency, product names, and visit source) to the WooCommerce log. A landing page that is not a catalog page is left out. None of it is sent to OpenAI or to Syntropic.

With a Conversions API key, the order confirmation page also reports the order to your store's REST API after marketing consent, with the ad click and browser references, also for an order that waits for its payment (for example a bank transfer). The store keeps them, with the shopper's IP address and browser, in the order's data until the order is sent, and for at most eight days, and sends them to OpenAI with the order. WooCommerce's personal data export and erasure, and its order anonymisation, include this data. The send outcome is kept in the order's data.

The store test in the Pixel tab keeps a random token and the reported test steps for three minutes in a WordPress transient. It stores no visitor data.

OpenAI retrieves the feed file after the store owner adds its Hosted URL in OpenAI Ads. That retrieval is governed by the store owner's agreement with OpenAI.

== External services ==

This plugin connects to OpenAI services only for features the store owner turns on:

* OpenAI Ads and ChatGPT Business Hub feed retrieval: OpenAI downloads the product CSV files from your store after you add their addresses in OpenAI Ads or Business Hub. The plugin itself sends nothing.
* OpenAI measurement library (`https://bzrcdn.openai.com/sdk/oaiq.min.js`): loaded in the shopper's browser when the Pixel is enabled and marketing consent is given. It sends the measured events and the hashed matching data described in Privacy to OpenAI.
* OpenAI Conversions API (`https://bzr.openai.com/v1/events`): only when you save a Conversions API key, your store's server sends each order placed at checkout as described under "What does the Conversions API key do?".
* OpenAI event endpoint (`https://bzr.openai.com/v1/sdk/events`): when a shopper's browser blocks the library, your store's server forwards that browser's events to OpenAI: the Pixel ID, event name, event ID, products, quantities, amount, currency, and ad click reference. No customer data is forwarded.

These services are provided by OpenAI: [Terms of use](https://openai.com/policies/terms-of-use/) and [Privacy policy](https://openai.com/policies/privacy-policy/).

* Syntropic notification service (`https://notify.syntropicsignal.ai`): only after you turn on e-mail notifications, the store sends the data described under "What do the e-mail notifications send?" so that the service can e-mail you alerts and the weekly summary. It is provided by Syntropic, the author of this plugin: [Privacy policy](https://syntropicsignal.ai/privacy/).

== Screenshots ==

1. Overview: the state of the feed and the Pixel, catalog counts and the setup steps.
2. Feed: the OpenAI Ads feed address and the ChatGPT Business Hub export.
3. Pixel: the OpenAI Pixel with consent, and orders sent from the server through the Conversions API.
4. Optional e-mail alerts and the weekly summary of sales from ChatGPT.

== Changelog ==

= 1.4.1 =
* Conversions API: orders placed through Breeze 1-click checkout are sent too. Another checkout that creates WooCommerce orders can be allowed with the `pf_oai_ads_capi_checkout_channels` filter.
* An order a checkout keeps as Abandoned until the payment counts as a purchase once it is paid, in the Pixel, the Conversions API and the weekly summary. If the shopper reaches the confirmation page first, the order is sent from the server with the ad click once it is paid.

= 1.4.0 =
* Optional e-mail alerts when the feed stops updating or loses most products, when the Pixel measures no purchases, lacks a consent plugin or runs twice, and when the Conversions API key is rejected or orders wait too long.
* Optional weekly summary every Monday: orders and their value from ChatGPT Ads, ChatGPT and other AI assistants, the products bought most, and the state of the feed and the Pixel.
* Both are off until the store owner turns them on on the plugin screen, the Dashboard or the Plugins screen.

= 1.3.1 =
* Every placed order counts as a purchase, also one that waits for its payment, such as a bank transfer or a payment confirmed after the return from the payment page. The Pixel measures it on the confirmation page and the Conversions API sends it about ten minutes after it is placed. Failed, cancelled and refunded orders are not counted.

= 1.3.0 =
* New settings screen: Overview, Feed, Categories, Pixel and Help tabs, feed and Pixel status in the header, and a step-by-step guide.
* Feed prices and sale prices as the store shows them, with or without tax; sale prices not below the price are left out.
* Products that cannot be read and images whose files are missing no longer stop or break the feed; they are left out and counted.
* The SKU is sent as the offer ID when it is unique; repeated variation options are left out; products filtered out by categories are counted.
* Pixel: OpenAI's library measures only for this Pixel ID, stands down when another integration runs the same ID, and identifies the customer with SHA-256 hashes after consent.
* Pixel: when a browser blocks OpenAI's library, the store forwards the basic events to OpenAI without customer data.
* Pixel: the order event ID no longer exposes the order number; new account registration, product search and page-reload cart addition events; a "Check in the store" test.
* Optional Conversions API: paid orders are also sent from the store's server with the Pixel's event ID, with customer data only for orders reported after consent.
* The order screen shows where each measured purchase came from, such as ChatGPT Ads or ChatGPT, and the WooCommerce log records it.
* A separate ChatGPT Business Hub export and setup steps.
* Pixel: the purchase is measured with block themes such as Twenty Twenty-Five too.
* Pixel: nothing is measured until a consent plugin sets the consent type in the WordPress Consent API.
* Pixel: order amounts are counted by the store in the currency's minor units, so the browser and the server send the same value; long or encoded product and page names no longer drop events.
* Orders paid after the confirmation page (for example by bank transfer) keep their visit source, ad click and customer data for the server copy.
* Conversions API: orders wait for a new key after a rejected or removed key and while the plugin is deactivated; orders cancelled before sending are not sent; browser data is deleted after sending and is covered by WooCommerce's personal data export and erasure.
* Feed: an update stopped by the server shows as failed, and prices are written correctly with comma-decimal server locales on PHP 7.4.
* Settings: messages appear in the tab where the action was made, and a Pixel ID saved while the Pixel is off is kept.

= 1.2.0 =
* Use the store name as the brand for products without a brand.
* Show how many products were excluded from the feed and why.

= 1.1.1 =
* Improve the WooCommerce settings screen and product category selection layout.

= 1.1.0 =
* Add optional category filtering, including subcategories.
* Add an optional OpenAI Ads Pixel with marketing consent checks and paid-order events.
* Export product color, size, material, and store country when available.
* Add Polish Pixel settings and conversion setup guidance.

= 1.0.1 =
* Add Polish (pl_PL) localization for the WooCommerce administration screen.

= 1.0.0 =
* Initial release with simple products, variable products, hosted CSV generation, daily updates, manual regeneration, and URL rotation.

== Upgrade Notice ==

= 1.4.1 =
Conversions API: orders placed through Breeze 1-click checkout are sent too, once paid.

= 1.4.0 =
New: optional e-mail alerts when the feed or the Pixel stops working, and a weekly summary of your sales from ChatGPT Ads and ChatGPT. Every placed order counts as a purchase.

= 1.3.1 =
Every placed order now counts as a purchase. New: a settings screen with an overview, optional Conversions API for server-side order measurement, visit sources on orders, and a ChatGPT Business Hub export.
