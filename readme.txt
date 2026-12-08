=== Becda for WooCommerce ===
Contributors: becda
Tags: woocommerce, product categories, catalog, classification, auto parts
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Category suggestions for large technical catalogs. Learns from your catalog editors, pre-selects only what it is sure of, and explains the rest.

== Description ==

Becda suggests the category of a product from the categories your own catalog editors chose before. It is made for technical catalogs where products have many structured fields: brand, model, year, OEM number, side, material.

* **On the product screen** a box shows the suggested category, how confident Becda is and why. When Becda is confident, the category is pre-selected in the Categories box. It is saved only when you save the product, and it is taught to Becda only after you click "Use this category". When Becda is not confident, it only shows the suggestion and you choose.
* **In the product list** the bulk action "Becda: suggest category" asks for many products at once. A new column shows each suggestion. The confident rows come back ticked; check them and run "Becda: apply suggestion". Applying never replaces a category that a product already has, and an unsure suggestion is applied only to a row you tick yourself.
* **Teaching.** When a catalog editor saves a product, the saved category is taught to Becda. If the category changes later, the earlier teaching is undone exactly and the new category is taught. Moving a product to the trash undoes its teaching. A pre-selected suggestion that nobody confirmed is not taught, so Becda never learns its own guess back.
* **You choose what is sent.** In WooCommerce > Becda you tick the product fields, global attributes, custom attributes and custom fields to send. A preview shows the exact data for one product.
* Network calls for teaching run in the background (Action Scheduler, part of WooCommerce). If Becda is slow or unreachable, product screens keep working and teaching is retried.

The plugin needs a Becda account (tenant ID and API key).

== External services ==

This plugin connects to the Becda API, a service run by Becda, to get category suggestions and to teach the categories your editors save. It does not work without this service. Nothing is sent until an administrator enters a tenant ID and an API key in WooCommerce > Becda.

What is sent, and when:

* When a product edit screen is opened for a product without a category, when "Ask Becda" is clicked, or when the bulk action "Becda: suggest category" is run: the product fields and attributes chosen in the settings (for example product name, brand, tags, attributes such as model, year or OEM number) and an identifier of the form `wc-product-123`.
* When a product is saved, its category changes, or it is trashed or deleted: the same fields, the category slug and the date, to teach Becda or to undo an earlier teaching.
* When "Teach existing catalog" is clicked: the same fields, category slug and date for every published product that has a category, in packages of 100.
* When "Test connection" is clicked: only the tenant ID and API key (to check which account the key belongs to).

Customer, order, user and payment data are never read or sent. Do not list custom fields that hold personal data.

Address: `https://api.becda.com` by default (an administrator can change it, for example to a self-hosted Becda). The API key is sent over https only; plain http is allowed only for localhost.

Becda terms of use: https://becda.com/kosullar
Becda privacy policy: https://becda.com/gizlilik

== Installation ==

1. Install and activate WooCommerce.
2. Install this plugin from Plugins > Add New, or upload the folder to `/wp-content/plugins/`, then activate it.
3. Go to WooCommerce > Becda. Enter your tenant ID and API key from your Becda portal, choose the fields to send and save.
4. Click "Test connection".
5. Optional: click "Teach existing catalog" to teach the categories your catalog already has. Use it only if people checked those categories.

== Frequently Asked Questions ==

= Does Becda change my categories by itself? =

No. A confident suggestion is pre-selected on the edit screen or ticked in the product list, but nothing is saved until a person saves the product or runs "Becda: apply suggestion". "Apply suggestion" never replaces a category a product already has.

= When does Becda become confident? =

Becda pre-selects a category only after people confirmed it for the same combination of fields many times (in our tests about 20 times), and after your account has learned about 2,000 products. Until then it only suggests. Send fields that repeat across many products, such as the supplier's product group and the part brand. Fields unique to each product (OEM number, SKU, model year) make every product look new; leave them in the product name instead.

= Which category is taught when a product has several? =

The deepest one (for example "Brakes › Brake pads" rather than "Brakes"). The default "Uncategorized" category is never taught.

= What happens if I deactivate or delete the plugin? =

Deactivating stops all calls. Deleting also removes the plugin's settings and product notes. What Becda already learned stays in your Becda account.

= Is a price or stock level sent? =

No. These fields are not offered.

== Screenshots ==

1. Product edit screen: Becda is confident and the category is pre-selected.
2. Product edit screen: Becda is not sure and only shows the suggestion with its reason.
3. Product list after "Becda: suggest category": confident rows are ticked.
4. Settings: connection, the fields to send and a preview of the data.

== Changelog ==

= 0.1.0 =
* First version: suggestions on the edit screen and in bulk, teaching with exact undo, settings with a data preview.
