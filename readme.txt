=== Reign.com Checkout ===
Contributors: reignapp
Tags: woocommerce, checkout, payments, payment gateway, hosted checkout
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 9.2
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reign's hosted checkout for WooCommerce. Card data stays off your site, orders stay in WooCommerce, and any error falls back to your checkout.

== Description ==

Reign.com Checkout sends shoppers from your cart to Reign's hosted checkout to pay, then writes the paid order back to WooCommerce. WooCommerce keeps your catalog, coupons, fees, shipping, tax, stock, orders and emails. Reign runs the checkout page and the payment. D2C founders have earned more than $1 billion on Reign.

= What Reign adds =

* **Payments through Reign.** Shoppers pay on Reign's hosted checkout, through the processors you connect in your Reign account.
* **Card data that never touches your site.** Shoppers enter cards only on Reign's hosted checkout, so card numbers never reach your server, database or logs.
* **A checkout that looks like your store.** One-click connect reads your logo, site icon and theme colors, so the hosted checkout matches your brand.

= Built to fail safe =

* Nothing changes until you connect a Reign account and switch Reign.com Checkout on.
* If anything fails before the shopper reaches Reign, the shopper stays on your WooCommerce checkout in the same page load.
* Paid orders arrive in WooCommerce marked "Payment via Reign.com Checkout" and send your usual order emails.
* If Reign's charge ever differs from the WooCommerce order, the order goes on hold with a note, so you can check it before you ship.
* If a shopper pays but never comes back to your site, Reign's payment event and a background check every five minutes still complete the order.
* Works with the Checkout block and the classic checkout, and with High-Performance Order Storage (HPOS).

= Prove it on your own traffic =

Proof mode sends 10% or 50% of shoppers to Reign and keeps the rest on your current checkout. The scoreboard compares completed checkouts for each group, so you can see the difference before you send everyone.

= Set up in six steps =

1. **Check-up.** Scores your store's readiness out of 100 and lists anything to fix.
2. **Connect.** Sign in to Reign, or create an account.
3. **Make it yours.** Review the logo, colors and name the checkout will use.
4. **Test drive.** See one of your own products on the hosted checkout, in a session that can never be charged.
5. **Go live.** Switch it on for every shopper, or for a share of them in proof mode.
6. **Scoreboard.** Today's Reign orders and revenue, also on your WordPress dashboard.

= Requirements =

* WordPress 6.5 or newer, PHP 7.4 or newer and WooCommerce 9.2 or newer, on a site served over HTTPS.
* Prices in US dollars with two decimals, the same currency as your Reign store.
* A Reign account. The plugin is free, and Reign's fees apply to payments processed through Reign.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin and search for "Reign.com Checkout". Install and activate it. WooCommerce 9.2 or newer must be active.
2. Go to WooCommerce > Reign.com Checkout and follow the six steps.
3. Keep at least one other payment method enabled in WooCommerce for shoppers whose carts stay on your checkout.

== Frequently Asked Questions ==

= Do I need a Reign account? =

Yes. The plugin connects your store to your Reign account, and you can create one during setup. Reign's fees apply to payments processed through Reign.

= Does my site ever see card numbers? =

No. Shoppers enter cards only on Reign's hosted checkout, in the card provider's frames. The plugin, your server and your logs never receive a card number or security code.

= Does this keep me on SAQ A? =

The redirect keeps merchants on SAQ A. Site integrity stays yours. Confirm with your assessor.

= Which carts stay on the WooCommerce checkout? =

Carts not in USD, carts whose currency a currency switcher changed, stores whose prices do not use two decimals, products from a subscriptions plugin such as WooCommerce Subscriptions, bundle, mix-and-match and composite products, cart items that carry extra options such as an engraving, a quantity that is not a whole number, the same product on two lines, carts that ship in more than one package, carts with a negative fee, free orders, and carts over Reign's limits: more than 50 lines, more than 1,000 of one item, or more than $100,000 in total or on one line.

Carts also stay when the store taxes by the billing address, when a coupon is limited to certain emails, or when the store requires an account and the shopper is a guest. These shoppers check out on your WooCommerce checkout as usual.

= Can shoppers subscribe through Reign? =

Yes, when your Reign account offers a subscription on the hosted checkout. Reign runs that subscription and charges each renewal, and the plugin writes each paid renewal to WooCommerce as a paid order. This is separate from products of a subscriptions plugin such as WooCommerce Subscriptions, whose carts stay on the WooCommerce checkout.

= What happens if Reign can't be reached? =

The shopper stays on your WooCommerce checkout and pays with your other payment methods.

= How do refunds work? =

Refund the payment in Reign. When Reign's events reach your store, the plugin records the refund on the WooCommerce order. The refund button on the WooCommerce order screen records a manual refund only and moves no money.

= Can I try it on part of my traffic first? =

Yes. Proof mode sends 10% or 50% of shoppers to Reign and keeps the rest on your current checkout. It sets a reign_bucket cookie so a returning shopper sees the same checkout for 30 days.

= Does it work with the Checkout block and HPOS? =

Yes. It takes over the checkout page whether it uses the Checkout block or the classic checkout, and it supports High-Performance Order Storage.

= What happens when I delete the plugin? =

Its settings and stored keys are removed. Orders and refunds stay. WooCommerce keeps the plugin's log entries until it clears its logs, and your Reign key stays valid until you revoke it in Reign.

== Screenshots ==

1. Check-up: your store's readiness score and anything to fix.
2. Connect your Reign account.
3. Make it yours: the logo, colors and name the checkout will use.
4. Test drive: one of your products on the hosted checkout, never charged.
5. Go live for every shopper, or for a share of them in proof mode.
6. Scoreboard: today's Reign orders and revenue, and the proof mode comparison.

== External services ==

This plugin connects your store to Reign (https://reign.com), a hosted checkout and payments service provided by Phoenix Ecommerce Technologies, Inc. Apart from the reachability test below, the plugin sends nothing to Reign until you connect a Reign account.

* Reign Terms of Service: https://reign.com/legal/terms
* Reign Privacy Policy: https://reign.com/legal/privacy-policy

What the plugin sends, when, and why:

* **Reachability test.** When you click Run check-up on the Reign.com Checkout screen, the plugin requests https://api.reign.com/healthz to confirm your server can reach Reign. The request carries no store or shopper data.
* **Connecting your store.** When you click Connect, your browser opens app.reign.com with your site's address, your site's REST API address, the address to return to, a one-time state and code challenge, and the plugin version. After you approve, the plugin sends portal-api.reign.com the one-time code with its state and verifier, the plugin, WooCommerce and WordPress versions, and your brand kit (store name, logo and icon addresses, and theme colors), so the hosted checkout matches your store. Reign returns keys and your Reign store's id, name and currency, and the plugin stores the keys, encrypted, in your database. If you connect with a key instead, no brand kit is sent.
* **Key check.** Each time you connect, the plugin asks api.reign.com whether the key works and is a checkout key.
* **Checkout.** When a shopper with an eligible cart opens your checkout, the plugin creates a checkout session at api.reign.com with the cart lines (SKU, name, product and variation ids, image address, quantity, unit price and line total), the discount, shipping, tax, fees and total, the WooCommerce order ID and order key, the addresses to return to, and the details the shopper has already entered (email, first and last name, phone and shipping address, or the billing address when no shipping country is entered) to prefill the form. The shopper's browser then goes to the hosted checkout address Reign gave at connect. The plugin reads the session back to confirm the payment when the shopper returns, cancels or comes back to the cart, when Reign reports a payment, and when it records a refund. It tells Reign to expire sessions that are no longer needed.
* **Order checks.** While your store is connected, a background task runs every five minutes. When orders are waiting on payment, it reads their sessions from api.reign.com, so a paid order is completed even if the shopper never returns.
* **Test drive.** When you start a test drive, and when you confirm the Make it yours and Go live steps, the plugin creates a preview session at api.reign.com for one of your products at its price, with no shopper details. While a test drive is open it asks Reign whether the preview was viewed. Reign never charges a preview session.
* **Subscription renewals.** When Reign reports a renewal it charged for a subscription your Reign account offered on the hosted checkout of your store, the plugin reads that renewal order from api.reign.com to write it as a paid WooCommerce order, and reads it again to record its refunds.

Reign's servers also call this site's reign/v1 REST routes to price the cart for a shipping address, report payments, refunds and subscription events, and check the plugin's health. The health check returns the plugin, WordPress and WooCommerce versions, your site's address and REST API address, whether Reign.com Checkout is on and live, and how many orders need attention. Every call is signed with a secret that only your site and Reign hold. The one unsigned route, connect-proof, answers only the one-time code challenge of a connection you started.

In Sandbox mode the same calls go to api.reign-sandbox.com, app.reign-sandbox.com and portal-api.phoenix-sandbox.com, which is Reign's sandbox environment.

No card data passes through the plugin in either direction. The plugin sends no usage analytics.

== Changelog ==

= 1.0.0 =
* First release on WordPress.org.
* Renamed to Reign.com Checkout.
* The plugin keeps its own random key for your stored Reign keys. A site connected on an earlier version asks you to reconnect once after the update. Checkout stays on WooCommerce until you do.

== Upgrade Notice ==

= 1.0.0 =
If you connected Reign on an earlier version, reconnect once after updating. Checkout stays on WooCommerce until you do.
