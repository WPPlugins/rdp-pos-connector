=== RDP POS Connector ===
Contributors: rawdogplugins
Tags: woocommerce, point of sale, pos, barcode, inventory
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.29.21
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell in store with RDP POS. Turn till sales into WooCommerce orders and keep your products, customers and stock together.

== Description ==

**Run your shop counter from the same WooCommerce store you use online.**

A customer brings a product to the till. Scan the barcode, choose the right variation and apply an eligible offer. Once you've taken payment, record the sale in RDP POS. The Connector creates a completed WooCommerce order using the prices, discounts and tax recorded at the till. WooCommerce updates stock for the same products you sell online.

**RDP POS Connector is free.** It's the official WordPress plugin for the separate [RDP POS tablet app](https://rawdogplugins.com/rdp-pos/index.html) from Raw Dog Plugins. The app requires an annual licence for your WooCommerce shop. **One shop licence covers unlimited tills**, so you can open another checkout on busy days without buying another till licence.

[See a full day at the till](https://rawdogplugins.com/rdp-pos/walkthrough.html) | [View RDP POS pricing and licensing](https://rawdogplugins.com/buy/pos.html)

= From the first scan to the end of the day =

* **Serve the next customer.** Scan a SKU or barcode, find a product by category, or park a basket while a customer goes back for one more item.
* **Sell to walk-ins and regulars.** Ring up a guest sale or let authorised staff find an existing WooCommerce customer and check their recent purchases.
* **Record how the customer paid.** Split a sale across payment methods, calculate cash change and share a receipt with the customer.
* **Keep selling when the connection drops.** Work from the catalogue already on the till. Paid sales queue locally and sync when the connection returns. Retrying the same sale won't create a second order.
* **Check the day's takings.** Review POS sales, refunds and top products separately from online orders in the app.

= Manage every till from WordPress =

Give each staff member an individual PIN. Start with the Staff, Manager or Admin role, then choose who can look up customers, change prices, issue refunds or adjust stock. If a stock count changes, the audit shows the product, old and new quantities, reason, staff member, till and time.

Choose what appears on receipts and picking notes across your tills. Show a VAT breakdown on receipts, add delivery details to picking notes, or print a scannable barcode to help staff find the right item.

= Bring your WooCommerce pricing and barcodes to the counter =

These optional Raw Dog Plugins products work with the Connector. Choose the ones that suit your shop.

* **[RDP Advanced Discounts](https://rawdogplugins.com/plugins/advanced-discounts.html)** - Set up a promotion in WooCommerce and sync supported rules to the till. For example, run a quantity offer on a particular range and keep unrelated products at their usual price.
* **[RDP Role Control Pro](https://rawdogplugins.com/plugins/role-control.html)** - Give a trade customer their agreed price when they visit the shop. The Connector shares supported Access Group pricing with RDP POS, including fixed prices for selected products.
* **[RDP Auto SKU Generator](https://rawdogplugins.com/plugins/auto-sku.html)** - Already generating codes for your online catalogue? Keep using them at the till. Choose the WooCommerce SKU or the same barcode metadata field in the Connector. While Auto SKU Generator is active, it handles generation so the two plugins don't compete.

= Privacy and external connections =

Paired tills can keep shop data locally for offline use, including product, customer and order information. Restrict access to trusted devices. Revoke lost devices under RDP POS → Devices and erase any local copies separately.

WordPress manages Connector updates. Overview reads the latest Connector version from the WordPress plugin update cache.

The optional Check POS app version button requests https://rawdogplugins.com/plugin-updates/rdp-pos-connector.json once per click. Raw Dog Plugins receives the server IP and HTTP request headers. The Connector sends no customer, order, staff or till details. It reads only the app version and stores the result and check time locally. There are no automatic requests to this service.

[Service terms](https://rawdogplugins.com/terms.html) | [Privacy policy](https://rawdogplugins.com/privacy.html)

== Installation ==

1. Activate WooCommerce on a WordPress site secured with HTTPS. Have the RDP POS app and your shop licence ready.
2. Install and activate RDP POS Connector. Open RDP POS → Settings to set your shop name, walk-in customer preference and payment methods.
3. Under RDP POS → Staff, add a staff member, choose a role and give them their login ID and one-time PIN setup code.
4. Under RDP POS → Devices, register a till. Enter the store URL and pairing code in the RDP POS app.
5. Sign in on the till, let the catalogue sync and test a sale on a staging store. Check the order, stock change and receipt before going live.

== Frequently Asked Questions ==

= Can I use the Connector on its own as a till? =

The Connector manages your tills in WordPress. You take sales in the separately licensed RDP POS app. The optional pricing and barcode plugins are not required for a standard sale.

= What happens to stock when a till is offline? =

WooCommerce receives the stock change when the paid sale syncs. Until then, the website and other tills may show an earlier quantity. Sync queued sales before revoking devices or changing staff access.

= Does RDP POS process card payments? =

The till records how the customer paid. Take the card payment through your payment terminal or provider before completing the sale in RDP POS.

= Can I sell without creating a customer account? =

Yes. Choose the walk-in option for guest sales. Linking a WooCommerce account, including a configured default customer, requires customer lookup permission.

= Do I need a separate barcode plugin? =

No. The Connector can generate missing codes when you save products. If you already use RDP Auto SKU Generator, leave it active to keep your existing setup.

<!-- SVN assets: banner-772x250.png (772 × 250 px), banner-1544x500.png (1544 × 500 px) -->

== Screenshots ==

1. RDP POS basket - Browse products and stock levels, adjust quantities and apply discounts before charging the customer.
2. Record payment - Choose a payment method and offer an email receipt. Here, the till calculates £5.05 change from £10 cash on a £4.95 sale.
3. Store Identity - Set the company name printed on receipts and picking notes, then choose a default customer or use walk-in sales.
4. POS Operation - Set the business-day closing time, staff sign-in options, payment methods and how offers apply to adjusted prices.
5. Receipts - Choose the paper size and whether to show customer details, the staff member, product SKUs and a VAT breakdown.
6. Picking Notes - Give staff the order number, delivery address, shipping method and a scannable barcode for picking orders.
7. Barcodes - Choose the field used for scanning and configure automatic code generation, prefixes and code length.
8. Staff - Assign a login ID and a Staff, Manager or Admin role, then customise individual permissions.

== Changelog ==

= 0.29.21 =
* Require a live staff session on the paired till and permission to sell for all paid uploads and retries, regardless of sale date.
* Require customer lookup permission to attach any customer account, including the configured default. Guest sales can proceed without this permission.
* Before upgrading, sync pending sales and check staff permissions. Sales with revoked sessions cannot sync under those credentials.

= 0.29.20 =
* Keep duplicate transaction retries from printing database errors in debug mode.
* Remove the unused remote basket calculation endpoint and its advertised capability. Coupon validation and paid sales continue to use their existing endpoints.

= 0.29.19 =
* Require staff permissions for customer searches, checkout quotes and stock changes. Update tills to send staff credentials before upgrading.
* Leave RDP Auto SKU Generator active and defer barcode generation to it while enabled.
* Load the settings script only on the Settings page.
* Use WordPress updates and offer an optional manual POS app version check.

= 0.29.18 =
* Clarify when till versions refresh.

= 0.29.17 =
* Check for updates from Installed Plugins. Overview shows installed versions.

= 0.29.16 =
* Check POS and Connector versions from Overview and refresh reported till versions after app upgrades.

= 0.29.15 =
* Verify WooCommerce barcode saves, sanitize settings and prepare custom table identifiers.
* Add translator guidance and use WooCommerce logging for order errors.

= 0.29.14 =
* Preserve paired device sessions when stale refresh requests overlap or fail.
* Accept the POS device token header when a host strips the Authorization header.
* Suppress customer order emails for the configured default POS customer even when the app reports a selected customer.
* Advance the Connector API contract to 1.36.0.

= 0.29.13 =
* Add sale-specific selling-price adjustments with staff permissions and manager approval.
* Record price changes and approvers on WooCommerce order lines.
* Add an option to allow RDP Advanced Discounts on adjusted items.

= 0.29.12 =
* Add a Picking Notes setting to show or hide RDP Advanced Discounts metadata.
* Advance the Connector API contract to 1.34.0.

= 0.29.11 =
* Record POS delivery fees as WooCommerce shipping lines with tax allocations.
* Include the configured WooCommerce shipping tax class in synced store settings.

= 0.29.10 =
* Keep device token validation and refresh-retry encryption independent of WordPress authentication salts.
* Extend rotating refresh credentials to a rolling 10-year lifetime; device revocation still invalidates them immediately.
* Advertise durable refresh credentials and advance the Connector API contract to 1.33.0.
* Existing paired devices must be paired once after this update because device token hashes now use a stable Connector key.

= 0.29.9 =
* Add an authenticated compact stock snapshot endpoint for lower-load POS inventory sync.
* Advance the Connector API contract to 1.32.0.

= 0.29.7 =
* Fix POS analytics totals to read the pre-discount tax from WooCommerce line items.

= 0.29.6 =
* Add POS-only sales analytics for Admins and Managers.
* Allow Managers to record WooCommerce refunds, including POS sale refunds, with optional stock return.

* Fix POS order details rounding order totals to whole pounds.

* Fix negative legacy discount line validation so failed paid sales can be retried.
* Permit corrected retries for failed transactions only when no WooCommerce order was created.

= 0.29.3 =
* Add a configurable brand taxonomy source with automatic WooCommerce Brands preference and attribute fallback.
* Sync staff product sort and favourites between tills.
* Convert legacy negative-price discount product lines in already-paid POS transactions to WooCommerce negative fees, allowing failed paid sales to retry without changing their recorded total.
* Advance the API contract to 1.30.0.

= 0.29.2 =
* Move the picking-note barcode graphic option into the Picking Notes settings tab.
* Allow Admins to enable manual four-digit staff login ID assignment, with per-site duplicate checks and automatic generation when left blank.

= 0.29.1 =
* Give Devices, Staff and Stock Adjustment Audit dedicated page headers, structured cards, responsive tables and clearer staff account controls.

= 0.29.0 =
* Store category and brand image URLs in the POS catalog response so tile layouts can show images with app-side color fallbacks.
* Sync catalog display preferences to the signed-in staff account so the same layout follows that staff member between tills.
* Improve Devices, Staff and Stock Adjustment admin screens and show human-readable device names in the stock audit.
* Advance the API contract to 1.29.0.

= 0.24.0 =
* Replace PIN-only staff selection with a generated unique four-digit staff ID plus the staff member's six-digit PIN.
* Generate single-use, 24-hour PIN setup codes when staff are created or an Admin resets PIN setup; store only their keyed hashes.
* Allow the Admin to choose staff ID entry or an active staff-name dropdown in POS Operation settings.
* Allow PINs to repeat across accounts because the staff ID selects the account; keep generic invalid-credentials messages and device/account lockouts.
* Upgrade the staff table to assign IDs to existing accounts and support one-time PIN enrollment without losing existing PINs or sales attribution.
* Advance the API contract to 1.27.0.

= 0.23.0 =
* Expose Role Control Pro Access Group category/brand rules and per-product fixed prices to the offline POS catalog and settings snapshots.
* Keep catalog prices independent of the authenticated Connector cashier's WordPress role.

= 0.22.3 =
* Keep the destination suggestion in the product editor when the saved SKU or barcode has a value, so clearing the field reveals the suggestion immediately.

= 0.22.2 =
* Show only the selected generated-code destination in WooCommerce product editors: SKU suggestions under SKU, or the Barcode metadata field and suggestion in Barcode mode.
* Apply the same destination visibility to variation barcode fields.

= 0.22.1 =
* Load SKU and barcode suggestions through the WordPress product-editor script queue, including late-rendered product categories.
* Avoid duplicate Auto SKU Generator fields and hooks during legacy settings migration.

= 0.22.0 =
* Organize settings into Store Identity, POS Operation, Receipts, Picking Notes and Barcodes tabs.
* Group barcode scanning and Auto SKU Generator settings in the Barcodes tab and keep suggestions attached to the selected SKU or barcode field.
* Send one-off POS receipts as standalone emails without changing the WooCommerce customer's billing email or sending standard POS customer order emails.
* Show the one-off receipt destination in POS order details.
* Advance the API contract to 1.25.0.

= 0.21.0 =
* Add configurable POS tender labels while keeping Cash and Card available.
* Add POS customer creation, optional startup staff PIN enforcement and one-off email receipts.
* Honour WooCommerce cart tax display and configured price precision for order lines.
* Import the Auto SKU Generator 1.1.0 destination and barcode metadata settings.
* Advance the API contract to 1.24.0.

= 0.20.0 =
* Integrate with the stable POS rules and reservation contract in RDP Advanced Discounts 1.0.5.
* Publish discount rule provider, schema and price-basis details in the authenticated settings snapshot.
* Put suggested barcode generation beside the selected SKU or barcode metadata input.
* Advance the API contract to 1.23.0.

= 0.19.0 =
* Include active Advanced Discounts rules in the authenticated settings snapshot used by the app, avoiding a separate unregistered rules endpoint.
* Place the suggested generated code beside the selected WooCommerce SKU or Barcode metadata field, with destination-specific labels and insertion behavior.
* Clarify barcode generation as separate from the SKU field and advance the API contract to 1.22.0.

= 0.18.0 =
* Use a short, case-insensitive eight-character pairing code, shown in two readable groups; device tokens remain generated and stored separately.
* Keep Advanced Discount rule sync failures visible but non-blocking for local sales when no saved snapshot is available.
* Add navigation-label visibility settings, show rail labels below icons, and give the basket more width and height with a confirmed red cancel action beside Charge.
* Advance the API contract to 1.21.0.

= 0.17.0 =
* Route generated code links to the explicitly selected SKU or configured product metadata input.
* Add an authenticated snapshot endpoint for active RDP Advanced Discounts rules, refreshed by the app every ten minutes.
* Include product categories, relevant brand-taxonomy terms, and customer roles for offline local rule matching.
* Advance the API contract to 1.20.0.

= 0.16.0 =
* Keep the Barcode metadata input directly below SKU and insert generated suggestions into the configured destination; update suggestion copy to say SKU or Barcode.
* Restore WooCommerce-native line-quantity refunds with explicit restocking and optional gateway refund controls under staff permission.
* Include purchased products, variations, quantities and line values in customer purchase history.
* Keep RDP Advanced Discounts as the source of truth: sync its active rules and matching data to POS devices every ten minutes, calculate eligible savings from the local snapshot, and record per-rule line allocations for usage reservation when orders sync.
* Advance the API contract to 1.19.0.

= 0.15.0 =
* Move the Barcode metadata field to the WooCommerce Inventory tab so its destination is distinct from SKU.
* Add staff-authorized, on-demand latest-five customer purchase history.
* Park refund actions in the POS pending verified gateway and line-level stock-return handling.
* Keep WooCommerce order completion and cancellation available.
* Advance the API contract to 1.18.0.

= 0.14.0 =
* Add WooCommerce-native order completion, cancellation and partial/full refund actions with staff permissions.
* Add an editable barcode field to product and variation editors; select SKU or the configured metadata key as the generation destination.
* Hide legacy user-defined category prefixes unless that prefix mode is selected.
* Advance the API contract to 1.17.0.

= 0.13.0 =
* Add company-name branding to receipts and picking notes.
* Add Connector-managed migration and settings for Auto SKU / barcode generation.
* Return configured product and variation barcodes in the POS catalog.
* Exclude POS-origin orders from the WooCommerce orders tab.
* Advance the API contract to 1.16.0.

= 0.12.0 =
* Add store-wide receipt and picking-note display settings, paper sizes and configurable barcode source.
* Include document settings in authenticated settings/order details and return the specific order-summary error for the current WooCommerce failure.

= 0.11.3 =
* Preserve WordPress REST error messages in the app and identify the failed order query stage and exception class in Connector responses.

= 0.11.2 =
* Use WooCommerce's documented `paged` query argument and handle query failures/results without an unhandled server error.

= 0.11.1 =
* Add JSON-body order query and detail routes so staff session credentials work through hosting stacks that filter custom headers.

= 0.11.0 =
* Make product edits tolerant of unrelated app metadata while applying only the supported product fields.
* Add staff-authorized, server-paginated WooCommerce order search, status filtering and order details.

= 0.10.0 =
* Add auditable POS stock adjustments and Manager/Admin edits for product name, SKU, regular price and sale price.
* Display the signed-in staff member in WooCommerce order details and order notes.
* Add RDP POS stock adjustment audit screen and fix the Flutter PIN dialog lifecycle.

= 0.9.0 =
* Add Admin-managed staff accounts with unique six-digit PINs, secure hashing, escalating lockouts, role defaults and individual permission overrides.
* Add device-bound staff PIN sessions and validate staff checkout permission on recorded POS transactions.

= 0.8.2 =
* Add an authenticated transaction-status lookup so the POS can reconcile completed sales when the host drops or changes the POST response body.

= 0.8.1 =
* Normalize successful transaction responses when the host encodes the WooCommerce order ID as text or wraps the response data.

= 0.8.0 =
* Fix POS order totals by adding the uploaded line VAT allocations to the order-level tax total and tax rows.

= 0.7.0 =
* Generate a one-time recovery code for an existing active or revoked device without creating a duplicate device record.
* Migrate pairing storage to bind recovery codes to the existing device; using the code replaces that device's old tokens.

= 0.6.0 =
* Provide synchronized store tax settings and product tax classes for local POS totals.
* Accept paid POS transactions idempotently and create Completed WooCommerce orders using the recorded line prices and tax allocations.

= 0.4.0 =
* Make refresh-token retries idempotent so a lost response or temporary outage does not revoke the device.
* Hide revoked devices by default and allow Admins to delete revoked device records and token history.
* Correct coupon line allocation so valid percentage discounts appear in the POS quote.

= 0.3.0 =
* Add device-authenticated coupon validation and discount quotes using WooCommerce's discount engine without saving an order or recording coupon usage.

= 0.2.9 =
* Add authenticated, paginated coupon-rule synchronization for the POS.

= 0.2.8 =
* Replace the long default-customer dropdown with a type-to-filter customer picker.

= 0.2.7 =
* Add searchable default-customer settings and a store-local business-day close setting for parked baskets.
* Return the next business-day expiry timestamp to authenticated devices.

= 0.2.6 =
* Display registered customer names in the default-customer setting.

= 0.2.5 =
* Add Admin setting for the store's default customer.
* Add the authenticated settings endpoint and API capability.

= 0.2.4 =
* Use WooCommerce's customer data store search API instead of unavailable helper functions.

= 0.2.3 =
* Match full-name searches against each first-name and last-name term.

= 0.2.2 =
* Add authenticated customer search by name, email, and billing phone.
* Advertise customer search in API capabilities and advance the API minor version.

= 0.2.1 =
* Add authenticated product variation lookup for the POS basket.

= 0.2.0 =
* Add the authenticated paginated WooCommerce product catalog endpoint.
* Move Connector administration into a dedicated RDP POS menu.

= 0.1.1 =
* Fix device-registration and revocation form handlers for WordPress Admin.

= 0.1.0 =
* Initial device pairing and API foundation.
