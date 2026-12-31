=== Wallet for WooCommerce ===
Contributors: standalonetech, subratamal, moumitaadak
Tags: woocommerce wallet, cashback, store credit, partial payment, digital wallet
Requires PHP: 7.4
Requires at least: 6.4
Tested up to: 7.2
Stable tag: 1.7.7
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

✨ WooCommerce wallet with cashback rewards, store credit, partial payment & top-ups. Boost customer loyalty effortlessly.

== Description ==

Maximize convenience and savings for your customers with **Wallet for WooCommerce** (TeraWallet). This all-in-one digital wallet and store credit system is specifically designed to streamline the checkout process and boost customer loyalty.

TeraWallet empowers your customers to deposit funds into their personal accounts, transfer money to other users, and make purchases effortlessly using their wallet balance. By reducing the need for repeated payment detail entries, you provide a frictionless shopping experience that encourages repeat business.

Beyond core wallet functionality, TeraWallet features a robust **Cashback Rewards System**. Incentivize purchases by offering rewards based on cart totals, specific products, or categories. You can even convert WooCommerce coupons into wallet rewards, providing a unique way to drive engagement.

👉 **Try the live demo:** [https://demo.standalonetech.com/](https://demo.standalonetech.com/)
👉 **Read full documentation:** [https://docs.standalonetech.com/](https://docs.standalonetech.com/)
👉 **[Upgrade to Pro](https://standalonetech.com/product/woocommerce-wallet-pro/?utm_source=wordpress&utm_medium=plugin_page&utm_campaign=upgrade)** — unlock withdrawals, expiry, coupons, importer & AffiliateWP integration.

== ✨ Why choose Wallet for WooCommerce? ==

*   🚀 **Frictionless Checkout:** One-click payments via wallet balance reduce cart abandonment.
*   💰 **Automated Cashback:** Automated rewards keep customers coming back for more.
*   🏦 **Store Credit System:** Easily handle refunds by crediting the user's wallet instantly.
*   🔄 **Wallet Transfers:** Allow customers to share funds with friends and family.

== 🛠 Features ==

*   🏦 **Core Wallet Management:** A centralized ledger system that tracks every credit and debit with 100% accuracy using SQL-level locking to prevent race conditions.
*   💰 **Dynamic Cashback System:**
    *   **Cart-Wise:** Rewards based on the total order value.
    *   **Product-Wise:** Granular control over rewards for individual items.
    *   **Category-Wise:** Rewards based on product taxonomies.
*   💳 **Smart Checkout Options:**
    *   **Full Payment:** Pay for the entire order using the wallet gateway.
    *   **Partial Payment:** Use wallet balance for part of the total and pay the rest via other gateways (Stripe, PayPal, etc.).
    *   **Auto-Deduct:** Automatically apply available balance as a discount at checkout.
*   🔄 **User Empowerment:**
    *   **Wallet Top-ups:** Customers can add funds via their dashboard using any supported payment method.
    *   **Peer-to-Peer Transfers:** Securely send wallet balance to other registered users via email.
*   🎁 **Engagement Rewards:** Credit users for specific actions:
    *   New user registration bonus.
    *   Daily visit rewards (once per calendar day, with optional first-purchase requirement and monthly cap).
    *   Product review rewards.
*   🛠 **Admin Control Center:**
    *   View all user balances and transaction history.
    *   Manually adjust (credit/debit) any user's balance with detailed notes.
    *   Lock/Unlock user wallets for security and fraud prevention.
*   🔗 **Seamless Integrations:**
    *   Full support for WooCommerce Blocks checkout.
    *   Compatible with WPML and WooCommerce Subscriptions.
    *   Built-in support for Dokan, WCFM, and WCMarketplace.

*   🌍 **Multi-Currency Support:** First-class integrations with the most-used WooCommerce currency switchers. Wallet balances, top-ups, transfers, and cashback are all converted through the active provider's live rates.
    *   [YayCurrency – Multi-Currency Switcher](https://wordpress.org/plugins/yaycurrency/)
    *   [WOOCS – WooCommerce Currency Switcher (FOX)](https://wordpress.org/plugins/woocommerce-currency-switcher/)
    *   [WPML Multilingual & Multi-Currency](https://wpml.org/) (WCML)
    *   [CURCY – Multi Currency for WooCommerce](https://wordpress.org/plugins/woo-multi-currency/) (VillaTheme)
    *   [Aelia Currency Switcher](https://aelia.co/shop/currency-switcher-woocommerce/)
    *   **Generic fallback** for any other plugin that filters `woocommerce_currency` — active-currency detection still works, conversion falls open to the stored amount with an audit-log warning.

== 🚀 Pro Features ==

**[⭐ Upgrade to Pro](https://standalonetech.com/product/woocommerce-wallet-pro/?utm_source=wordpress&utm_medium=plugin_page&utm_campaign=upgrade)** to unlock advanced wallet features and specialized integrations:

*   💸 **Wallet Withdrawal:** Allow customers to request withdrawals from their wallet balance to their bank or other payment methods.
*   ⌛ **Wallet Expiry:** Set expiration dates for wallet balance or cashback to encourage timely spending.
*   🎟️ **Wallet Coupons:** Create exclusive coupons that can only be redeemed into the user's wallet.
*   📥 **Wallet Importer:** Easily bulk import wallet balances and transaction history from CSV files.
*   🤝 **AffiliateWP Integration:** Automatically credit affiliate commissions directly to the user's wallet.
*   🎂 **Milestone & Birthday Bonuses:** Credit the wallet when a customer's lifetime spend crosses a threshold you set, and once a year on their birthday.
*   📊 **Breakage & Aging Reports:** See how much wallet credit is about to expire, how much never will be spent, plus withdrawal and coupon reporting on the Wallet Dashboard.

== Installation ==

= Minimum Requirements =

* PHP 7.4 or greater is required (PHP 8.0 or greater is recommended)
* MySQL 5.6 or greater, OR MariaDB version 10.1 or greater, is required
* WordPress 6.4 or greater is required
* WooCommerce 7.2 or greater is required

= Automatic installation =

In your WordPress dashboard go to **Plugins > Add New**, search for "Wallet for WooCommerce" and click **Install Now**.

= Manual installation =

Upload the plugin folder to `/wp-content/plugins/` via FTP, then activate it from the Plugins menu.

= Updating =

Automatic updates should work like a charm; as always though, ensure you backup your site just in case.

If on the off-chance you do encounter issues with the wallet endpoints pages after an update you simply need to flush the permalinks by going to WordPress > Settings > Permalinks and hitting 'save'. That should return things to normal.

= Important =

A hidden "Wallet Topup" product is automatically created upon activation. Ensure it remains **Published** and **Private**.

== Frequently Asked Questions ==

= How does wallet payment work? =
Wallet payment acts as a native WooCommerce gateway. Customers with sufficient balance can select "Wallet" at checkout to pay for their order instantly.

= Does it support partial payment? =
Yes! If enabled in settings, customers can use their wallet balance to pay for a portion of the order and cover the remainder with another gateway like Stripe or PayPal.

= When is cashback applied? =
Cashback is triggered by order status changes. You can configure which status (e.g., 'Completed' or 'Processing') triggers the reward in the plugin settings.

= Why is the wallet not visible at checkout? =
The Wallet payment option only appears when all of these are true:
* The Wallet gateway is enabled in **WooCommerce > Settings > Payments**.
* The customer is logged in.
* Their wallet balance covers the full order total. If the balance is lower, use Partial Payment instead.
* Partial payment is not being applied to this cart. If "Auto deduct wallet balance" is on and the balance is lower than the total, the wallet is used as a partial payment instead.
* The customer's wallet is not locked by an admin.

= Where can I get support? =
You can ask for help in the [WordPress Plugin Forum](https://wordpress.org/support/plugin/woo-wallet) or email us at support@standalonetech.com.

= Where is the REST API documentation? =
You can find the documentation for our [Wallet REST API here](https://github.com/malsubrata/woo-wallet/wiki/API-V3).

== External services ==

TeraWallet shows a dismissible admin notice inviting the administrator to join the StandaloneTech mailing list (release, security and compatibility news, tips, and occasional product news).

Nothing is sent unless the administrator ticks the consent box (unticked by default) and submits the form. Only then, once, the plugin sends the entered email address, the site URL, the TeraWallet version and the time consent was given to https://standalonetech.com. No store, customer, order or wallet data is ever sent. Unsubscribe from any email.

[Terms of Service](https://standalonetech.com/terms-and-conditions/) · [Privacy Policy](https://standalonetech.com/privacy-policy/#plugin-mailing-list)

== Screenshots ==

1. User wallet dashboard page.
2. Wallet topup page.
3. Transfer wallet balance.
4. Transaction details page.
5. Admin wallet details page.
6. Admin adjust wallet balance.
7. Admin wallet transaction details page.
8. Wallet payment gateway.
9. WooCommerce refund.
10. Wallet actions.

== Changelog ==

= v1.7.7 (Unreleased) =
* Fix - Refunds of wallet-paid orders return only the refunded amount when the order total was lowered or the order was split after payment. An order note tells you when part of the payment was not returned.
* Fix - Refunding a top-up order whose total was lowered takes back only the refunded share. Applies to top-ups credited after this update.
* Fix - Coupon cashback includes the tax charged at checkout on stores that show cart prices with tax. New orders only, so affected stores will pay out more cashback.
* Fix - The coupon cashback amount stays in the order total when the block checkout is reloaded after a declined card, when a second coupon is refused, and when a new order is paid through the pay-for-order API.
* Fix - Classic checkout with a cashback coupon charges the total shown when another plugin, such as a gift card, lowers the cart total.
* Fix - A fixed top-up gateway charge is converted to the order currency.
* Fix - Cancelling or refunding a part-paid order returns the wallet amount after the order currency was changed.
* Fix - The refund that completes an order returns all of the wallet amount still left on it, even if earlier refunds returned none.
* Fix - A wallet payment that was already refunded can no longer be deleted for a second return, including partial payments whose order is deleted after this update. Bulk delete in the REST API deletes nothing if the selection includes one.
* Fix - Multisite: a wallet payment for an order on another site can only be deleted on that site.
* Fix - Wallet amounts taken by versions before 1.7.6 are no longer returned twice when the transaction is deleted and its order is cancelled or refunded, if the transaction can still be matched to its order.
* Fix - The displayed wallet balance is rounded down, so it is never more than the customer can spend.
* Fix - Retrying a declined card keeps the wallet amount in more cases, and the block checkout stops if the total rose during the click.
* Fix - Orders paid without the wallet amount their payment started with go on hold for review.
* Fix - A wallet payment, top-up, cashback or refund is no longer recorded twice when another plugin fails while the transaction or its order is being saved. The failure is written to the WooCommerce log (source: woo-wallet).
* Fix - Free order lines, such as gifts, no longer earn product or category cashback.
* Fix - Product and category cashback on orders is calculated from the exact item price, not a rounded one.
* Fix - Reopening a cancelled order no longer credits cashback the customer had already spent a second time.
* Fix - Cashback is no longer credited to an order that is cancelled, refunded, failed or in the trash.
* Fix - Reopening a cancelled order no longer credits again the cashback that its refunds had taken back.
* Fix - A duplicated order no longer uses the wallet payment, top-up credit, cashback or refund records of the original order. It takes and earns its own. On stores that take the wallet amount after payment, completing a copy made before this update can now take its wallet amount.
* Fix - A wallet-paid order whose total was raised goes on hold for review when it is paid with the wallet again.
* Fix - A wallet-paid order that was refunded to the wallet in full, reopened and paid with the wallet again is charged again. This includes payments completed by other plugins or the REST API. An order note tells you how to refund the new payment.
* Tweak - Coupon cashback is a separate fee line on new orders on every store. Stores updated from a version before 1.6.1 see it for the first time: block checkout orders now show the full coupon discount, so discount and fee totals in reports change.
* Tweak - When the wallet amount cannot be taken, checkout stops before the card is charged and the order stays payable.
* Tweak - Developers: _wc_wallet_purchase_gateway_charge now holds a fixed charge in the order currency. Remove any code of yours that already converts the charge_amount_<gateway> setting.
* Tweak - Developers: woo_wallet_partial_payment_debit_failed can fire on every retry, with the order still pending. woo_wallet_partial_payment_refund_amount receives the currency the wallet amount was paid in.
* Tweak - Developers: exceptions thrown by woo_wallet_transaction_recorded listeners are logged and no longer reach the code that called credit(), debit() or transfer().

[See changelog for all versions](https://raw.githubusercontent.com/malsubrata/woo-wallet/master/changelog.txt).

== Upgrade Notice ==

= 1.7.7 =
Fixes wallet refunds on edited, split and multi-currency orders, and declined-card retries. Coupon cashback now includes tax where cart prices show it, so payouts can rise, and is a separate fee line on new orders. Test on staging first.
