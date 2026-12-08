=== Dhyan Returns & Exchanges for WooCommerce ===
Contributors: dhyansoftware
Tags: woocommerce, returns, exchanges, refunds, store credit
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A returns portal for WooCommerce: customers request returns, exchanges or store credit, and you approve, receive and refund through WooCommerce.

== Description ==

Dhyan Returns & Exchanges gives your customers one place to ask for a return, from their account or as a guest, and gives you one screen to approve it, mark the items received and finish it with a WooCommerce refund, a store-credit coupon or an exchange.

= For customers =

* **My Account → Returns** and a **Return items** button on orders that can be returned.
* **Guest returns page** with the "Returns portal" block or the `[dhyan_returns_portal]` shortcode: the customer enters the order number and email, and gets a one-time link by email (valid for 60 minutes). The page answers the same way whether or not the details match.
* A request form: items and quantities, a reason from your list, a comment, and the outcome (refund, exchange or store credit, as you allow).
* Status page for each request, and emails at every step.

= For you =

* **WooCommerce → Returns:** a list with status views, filters and search, and a screen per request to approve (with a message), reject (with a reason), mark as received, change the outcome and finish it.
* **Refunds through WooCommerce's own refund tool**, per item and quantity, with tax, optional shipping and restocking. Through the payment gateway when the gateway supports refunds, otherwise recorded as a manual refund. A request is never refunded twice.
* **Store credit** as a WooCommerce coupon: single use, limited to the customer's email, with an optional expiry.
* **Exchanges** are recorded on the request; you send the replacement your usual way (no new order is created).
* **Import from WP Swings Return Refund and Exchange for WooCommerce:** WooCommerce → Returns → Import copies that plugin's return requests into your Returns list, with a preview first. Its data and files are only read, never changed; no email is sent and nothing is refunded.
* A **Return requests** panel on the order screen and a Returns column in the orders list.
* **Emails** in WooCommerce → Settings → Emails: request received, approved, rejected, refund issued, store credit (with the code), completed, cancelled, the guest access link, and a new-request email for you. Optional "Return items" link in the Completed order email.
* **Return policy:** return window in days (from completion or order date), eligible order statuses, final-sale products, categories and tags, allowed outcomes, your own reasons, instructions and return address.
* Templates you can override in your theme (`yourtheme/woocommerce/dhyan-returns/`).
* **Withdrawal requests (WooCommerce 11.1 and later):** when WooCommerce has its own order withdrawal form, WooCommerce → Returns → "WooCommerce withdrawal requests" lists the orders where a customer used it. You record one as a request of the type "Withdrawal", choose the items and the date the customer was informed, and see a "reimburse by" date 14 days later as a guide. The plugin adds no withdrawal form of its own, refunds nothing by itself and changes none of WooCommerce's data. It helps you handle these requests; it does not make your store compliant with any law.
* **Withdrawal wording in emails:** for withdrawal requests the approved, rejected, refund issued, store credit, completed and cancelled emails say "withdrawal" instead of "return request". Each has its own subject and heading fields in WooCommerce → Settings → Emails.
* **Return label or instructions file:** attach one PDF, PNG or JPEG file (up to 5 MB) to a request. The customer downloads it from their request page while the request is approved or received; it is stored in a protected folder, not in the media library.
* **Final-sale notice:** an optional notice on the product page, in the cart, the mini-cart and at checkout for products you list as final sale.
* **Export to CSV:** WooCommerce → Returns → Export to CSV, filtered by status, type, outcome and date. Customer email addresses are included only if you tick the box; large stores are handled in batches.
* **Messages from the store** on the customer's request page: your approval message, rejection reason and exchange note.
* **"Returns portal" block** for the guest returns page, in block and classic themes (the shortcode still works).
* **Translations:** `wpml-config.xml` lets WPML String Translation and Polylang translate the texts you type for customers (notices, instructions, address, reasons, email texts).
* **Page caches:** pages with a customer's own data are sent as not cacheable and set the usual no-cache constants.
* **For developers:** an extension API with actions and filters for other plugins.
* Works with HPOS (High-Performance Order Storage) on or off, and with block and classic themes.

= Requirements =

* WooCommerce 9.5 or later (the plugin does nothing without it)
* WordPress 6.6 or later
* PHP 8.0 or later

= Privacy =

The plugin helps you handle personal data in return requests with WordPress's own privacy tools. It does not make your store compliant with any law by itself; check your privacy policy and record-keeping duties with your adviser.

* **What is stored:** for each return request, the order it belongs to, the customer's email address and account (if any), the items, quantities, reasons and comments, the chosen outcome, messages and the status history. Guest access links and sessions are stored only as hashes. Everything stays in your WordPress database; the plugin sends no data to any outside service.
* **Export:** Tools → Export Personal Data includes a "Return requests" section (requests found by the email address or by the customer's account).
* **Erase:** Tools → Erase Personal Data anonymises closed requests (rejected, cancelled, completed): the email address, account link, comments and the customer's own messages are replaced, while request numbers, dates, items, refunds and store credit stay for your records. Open requests are kept and listed in the result, so you can close them first. The customer's access links are deleted.
* **Retention (optional):** WooCommerce → Settings → Returns → "Anonymise closed requests after (days)" anonymises closed requests automatically once a day, at least 30 days after they were closed. It is off by default; you decide how long your store must keep its records.
* **Policy text:** Settings → Privacy → Policy Guide has a suggested paragraph for your privacy policy.

== Installation ==

1. Install and activate WooCommerce 9.5 or later.
2. In Plugins → Add New Plugin, search for "Dhyan Returns", click Install Now, then Activate.
3. Create a page (for example "Returns"), add the "Returns portal" block (or the shortcode `[dhyan_returns_portal]`) and publish it. This is the guest returns page. Use the portal once per page: if you place the block in a Site Editor template, do not also add it to the page's content.
4. Go to WooCommerce → Settings → Returns. Choose that page in "Returns portal page", then set the return window, eligible order statuses, outcomes, reasons, return instructions and return address. Save.
5. Optional: edit the email texts in WooCommerce → Settings → Emails.

Customers with an account can now use My Account → Returns. Requests appear in WooCommerce → Returns.

== Frequently Asked Questions ==

= Can guests request a return? =

Yes. On the returns page (the "Returns portal" block or `[dhyan_returns_portal]`) they enter the order number and the order's email address. If both match an order that can be returned, they get a one-time link by email. The page shows the same message either way, and repeated attempts are rate-limited.

= Which orders can be returned? =

Orders with one of the statuses you choose (Completed by default), within the return window (30 days by default, from the completion or order date; 0 = no limit). Final-sale products, categories and tags are excluded, and so are quantities already in another request or already refunded.

= How are refunds made? Does it refund through my payment gateway? =

Through WooCommerce's own refund function, so they appear on the order like any refund. If the order's gateway supports refunds, you can refund through it; otherwise the refund is recorded and you return the money yourself. The form never offers more than is left to refund.

= How does store credit work? =

The plugin creates a WooCommerce coupon for the amount you confirm: fixed cart discount, usable once, only with the customer's email address, with the expiry you set. The customer gets the code by email. A request that got store credit cannot also be refunded.

= Does it create exchange orders? =

No. The plugin records the exchange on the request. You send the replacement your usual way and complete the request.

= Is HPOS supported? =

Yes, with High-Performance Order Storage on or off.

= Does it work on multisite? =

Yes. Each site has its own requests and settings, and network activation works.

= What is deleted when I delete the plugin? =

Nothing, unless you turn on "Delete all Dhyan Returns data when the plugin is deleted". Then the plugin's return requests and their history, its settings, access links, counters and scheduled tasks are removed (on a multisite network, on each site that turned the option on). WooCommerce orders, refunds, order notes, customers and store-credit coupons already issued are kept.

= Can customers' data be exported or erased? =

Yes, with Tools → Export Personal Data and Tools → Erase Personal Data. Closed requests are anonymised, not deleted, because they belong to your order and refund history; open requests are kept until you close them. Your private notes are not exported.

= Can I import return requests from WP Swings Return Refund and Exchange for WooCommerce? =

Yes. Go to WooCommerce → Returns → Import, run "Preview (changes nothing)" to see what would be imported, then "Import". That plugin may be active or already deactivated. Its requests, items, reasons, statuses and dates are copied; each imported request gets a private note with the amounts that plugin recorded, the order's refunds and the names of the customer's attachments (the files themselves stay where that plugin keeps them). No refund or store credit is made, no email is sent, and that plugin's data is never changed. Its exchange and order cancellation requests are not imported; the results list them with links to the orders. Running the import again only adds requests that are missing.

= Does it work with caching plugins? =

Yes. My Account → Returns and any page with the returns portal are sent with headers that tell browsers, proxies and CDNs not to keep them, and define `DONOTCACHEPAGE`, `DONOTCACHEOBJECT` and `DONOTCACHEDB`, which page-cache plugins such as WP Super Cache, W3 Total Cache and LiteSpeed Cache read. Other pages are not affected.

= Can I translate the texts I type for customers? =

Yes. The plugin ships a `wpml-config.xml` file, so WPML String Translation and Polylang list the final-sale notice, return instructions, return address, reason labels and the subject, heading and additional content of the customer emails. An email's texts are listed once its settings have been saved in WooCommerce → Settings → Emails. The plugin's own texts use the `dhyan-returns` text domain and can be translated with any translation tool.

= How do withdrawal requests work? =

If WooCommerce (11.1 or later) has its own order withdrawal form turned on, WooCommerce → Returns → "WooCommerce withdrawal requests" lists the orders where a customer used it. You record one as a request of the type "Withdrawal" and it follows the usual steps. The plugin helps you handle these requests; check what applies to your store with your adviser.

= Can I change the templates? =

Yes. Copy a file from the plugin's `templates/` folder to `yourtheme/woocommerce/dhyan-returns/` (same path) and edit it there. Email texts are edited in WooCommerce → Settings → Emails.

= Where do I get support? =

In this plugin's support forum on WordPress.org. Please include your WordPress, WooCommerce and PHP versions, your theme, and the steps to reproduce. Never post passwords or customers' details.

= How do I report a security issue? =

Please email sales@dhyansoftware.com instead of posting in the forum, with "Security" in the subject. Include the steps to reproduce and the plugin version.

== Screenshots ==

1. The return request form in My Account on a phone.
2. The return request form on a desktop.
3. The guest returns page: order number and email.
4. A request's status page for the customer, with "Messages from the store" and the label download.
5. WooCommerce → Returns: the list of requests, with Export to CSV and Import.
6. A request screen with the refund form and the attached label file.
7. The request after store credit was issued.
8. WooCommerce → Settings → Returns, including the final-sale notice.
9. WooCommerce → Returns → WooCommerce withdrawal requests.
10. WooCommerce → Settings → Emails: the withdrawal subject and heading fields.
11. The Return requests panel on the order screen.

== Changelog ==

= 1.1.0 =
* New: record the orders where a customer used WooCommerce's order withdrawal form (WooCommerce 11.1 and later) as requests of the type "Withdrawal".
* New: customer emails about a withdrawal say "withdrawal"; each of the six emails has its own subject and heading fields.
* New: "Returns portal" block for the guest returns page.
* New: attach a return label or instructions file (PDF, PNG or JPEG) to a request; the customer downloads it from their request page.
* New: optional final-sale notice on product pages, in the cart and at checkout.
* New: Export to CSV of the return requests, in batches.
* New: import return requests from WP Swings Return Refund and Exchange for WooCommerce, with a preview first.
* New: "Messages from the store" on the customer's request page.
* New: `wpml-config.xml` for WPML String Translation and Polylang.
* New: hooks for developers (store credit, the request form, display actions, anonymisation) and an API facade.
* Changed: pages with a customer's own data are sent as not cacheable and set the usual no-cache constants, so page caches and CDNs do not keep them.
* Changed: a database index makes deleting a customer's access links faster (applied automatically).
* Changed: the request screen keeps what you typed when an action is refused.
* Fixed: the plugin records its version only after checking that its database tables were created; if they could not be, it stays switched off, shows administrators a notice with a "Try again" button, and tries again later.
* Fixed: plain-text emails keep apostrophes ("don't" no longer arrives as "dont").
* Fixed: saving another section of the Returns settings tab no longer resets the plugin's settings.

= 1.0.0 =
* Initial release.
* Customer returns from My Account and a guest returns page with one-time email links.
* Merchant screens under WooCommerce → Returns and a Returns panel on orders.
* Refunds through WooCommerce (gateway refunds where supported), store-credit coupons, recorded exchanges.
* Emails for every step, return policy settings, privacy export, erasure and optional retention.

== Upgrade Notice ==

= 1.1.0 =
Adds withdrawal requests, a return label file, CSV export, import from WP Swings, a Returns portal block and caching protection. Six customer emails get a withdrawal subject and heading; until you fill them in, your own saved subject and heading are kept.

= 1.0.0 =
Initial release.
