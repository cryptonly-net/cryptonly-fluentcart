=== Cryptonly – Crypto Payments for FluentCart ===
Contributors: cryptonly
Tags: fluentcart, crypto payments, bitcoin, usdt, payment gateway
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: fluent-cart
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Bitcoin, Ethereum, USDT, USDC and other cryptocurrencies in FluentCart through Cryptonly's hosted checkout. No chargebacks, 0.5% fee.

== Description ==

[Website](https://cryptonly.net) | [Documentation](https://docs.cryptonly.net/integration/plugins/fluentcart/)

Let your customers pay with Bitcoin, Ethereum, USDT, USDC and other cryptocurrencies. You need no crypto experience.

You keep pricing products in your usual currency. At checkout, the customer picks Crypto, then chooses a coin and pays on a secure Cryptonly page. When Cryptonly confirms the payment, the FluentCart order is marked paid. There is no manual checking and no matching transactions by hand.

= Why choose Cryptonly =

* **No chargebacks.** Crypto payments are final, so chargeback fraud disappears.
* **Simple pricing.** 0.5% per transaction (1.3% for high-risk businesses). No setup fee, no monthly fee.
* **Keep your prices in fiat.** The crypto amount is calculated live at checkout, so you receive the full order value.
* **Sell worldwide.** Anyone with a crypto wallet can pay you, from any country.
* **Test first.** Try everything in the sandbox right away. Verify your business to go live.

= How it works with FluentCart =

* Appears as a payment method on the FluentCart checkout.
* Orders are marked paid only after a signed webhook, and the plugin confirms the invoice with the Cryptonly API before it changes anything.
* Live and test credentials follow FluentCart's store-wide order mode, so test mode uses the Cryptonly sandbox.
* When the customer returns to the receipt, a pending payment is checked with the Cryptonly API, so a late webhook does not keep them waiting.
* A customer who comes back to the checkout gets the same open invoice. If the cart changed, the old invoice is cancelled and a new one is issued.
* Expired or cancelled payments can be retried from the checkout.
* Underpayments are held for review or recorded as a partial payment: you choose.
* Every step is written to the order's activity log.
* The method is hidden at checkout when Cryptonly does not invoice in your store currency.

Cryptonly payment processing is subject to the [Cryptonly Terms of Service](https://cryptonly.net/terms/) and [Privacy Policy](https://cryptonly.net/privacy/).

= External service =

This plugin connects to the Cryptonly merchant API (api-merchant.cryptonly.net, or sandbox-api-merchant.cryptonly.net in test mode) to create, read and cancel invoices and to list supported currencies. It sends the order number, amount, currency, line items, customer ID and the store's return and webhook URLs when a customer chooses crypto at checkout. The customer is then redirected to a Cryptonly payment page. No data is sent until the payment method is enabled and a customer selects it.

== Installation ==

1. Install and activate FluentCart.
2. Upload the `cryptonly-crypto-payments-for-fluentcart` folder to `/wp-content/plugins/`, or install the zip from **Plugins → Add New → Upload Plugin**.
3. Activate the plugin.
4. Go to **FluentCart → Settings → Payments → Cryptonly**.
5. Paste your keys, choose how to handle underpayments, switch the method on and save.

= Where to find your keys =

In your Cryptonly merchant dashboard ([merchant.cryptonly.net](https://merchant.cryptonly.net), or [sandbox-merchant.cryptonly.net](https://sandbox-merchant.cryptonly.net) for test keys):

1. **API key**: Accounts → select the account → Security → API keys. The key decides which account receives the payments. It needs `invoices.create`, `invoices.list`, `invoices.cancel` and `currencies.list`.
2. **Webhook signing key**: the same account's Security settings.

You don't set a webhook URL in the Cryptonly dashboard. The plugin sends it with every invoice. Your site must be reachable over public HTTPS so Cryptonly can deliver it.

== Frequently Asked Questions ==

= Which cryptocurrencies can my customers pay with? =

Bitcoin, Ethereum, USDT, USDC, BNB, TRX, SOL and other assets enabled in your Cryptonly account. Customers choose the currency and network on the payment page.

= What are the fees? =

0.5% per transaction, or 1.3% for businesses with higher AML risk. No setup or monthly fees. Withdrawals from your merchant wallet cost only the blockchain network fee.

= Do my customers need a Cryptonly account? =

No. They pay from any wallet or exchange.

= How do I test before going live? =

Set FluentCart's order mode to **Test**, paste sandbox keys in the **Test credentials** tab and place an order. You can pay with testnet coins, or use **Simulate payment** in the sandbox dashboard. See [Sandbox environment](https://docs.cryptonly.net/guides/sandbox-environment/).

= What happens when a customer sends too little? =

It depends on the **Underpayments** setting. **Hold the order for review** (the default) leaves the order On Hold with a note of what arrived and marks nothing paid. **Record the amount received** records the value received as a payment, so the order becomes Partially Paid. Either way you decide whether to ship, collect the rest or refund the customer.

= What happens when a customer sends too much? =

The order is marked paid and the activity log notes the overpayment. You can refund the extra from your Cryptonly dashboard.

= Does it support subscriptions and refunds? =

Not automatically. Refunds are made from your Cryptonly dashboard. FluentCart may offer Cryptonly for store-billed subscription invoices, which are paid as one-time charges; automatic renewals are not supported.

= Can I change the name or the text shown at checkout? =

Yes. Click the pencil icon on the Cryptonly settings to open FluentCart's Checkout Customization. There you can change the label (Crypto by default), the logo, and the instructions shown under the method. Your instructions replace the default text.

= Can several stores use one Cryptonly account? =

Yes. Give each store its own **Order ID prefix** so their order IDs never collide.

== Screenshots ==

1. Cryptonly settings in FluentCart: live and test credentials, the webhook URL the plugin sends for you, and how underpayments are handled.
2. Crypto on the FluentCart checkout. The label, logo and text can be changed in Checkout Customization.
3. The Cryptonly payment page: the customer sends the exact amount to a one-time address on the network they chose.
4. A paid order: the transaction carries the Cryptonly invoice ID, and every step is in the order activity log.

== Changelog ==

= 1.0.2 =
* Pricing and verification wording: 0.5% per transaction, 1.3% for businesses with higher AML risk; the sandbox works right away, business verification is needed to go live.

= 1.0.1 =
* Fix: a recorded underpayment no longer counts the blockchain network fee the customer paid on top as payment of the order.

= 1.0.0 =
* Initial release: hosted checkout, signed and API-confirmed webhooks, payment check on return, live and test credentials, invoice reuse and retry, underpayment handling, order activity log, Russian translation.

== Upgrade Notice ==

= 1.0.2 =
Description update only; no code changes.

= 1.0.1 =
Recorded underpayments now leave out the network fee, so the amount matches what you receive.

= 1.0.0 =
Initial release.
