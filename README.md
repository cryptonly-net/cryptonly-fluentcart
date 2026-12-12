<img src="https://raw.githubusercontent.com/cryptonly-net/.github/main/profile/assets/header-banner.svg" alt="Cryptonly" width="100%" />

<div align="center">

# Cryptonly — Crypto payments for FluentCart

Accept Bitcoin, Ethereum, USDT, USDC and other stablecoins in your FluentCart store.

[WordPress.org](https://wordpress.org/plugins/cryptonly-crypto-payments-for-fluentcart/) · [Website](https://cryptonly.net) · [Documentation](https://docs.cryptonly.net/integration/plugins/fluentcart/) · [Contact](https://cryptonly.net/contact/)

</div>

---

This WordPress plugin adds **Crypto** as a payment method to [FluentCart](https://fluentcart.com) through Cryptonly's hosted checkout.

Customers pay on a secure Cryptonly page and return to your store. You keep pricing in fiat. Orders are marked paid automatically once Cryptonly confirms the payment through a signed webhook. There is no manual matching and there are no chargebacks.

## Features

- **Hosted checkout**: customers pick a coin and network on Cryptonly's page, so there is no crypto UI in your store.
- **Signed webhooks, confirmed by API**: every webhook is verified against your signing key, and the invoice is re-read from the Cryptonly API before the order changes.
- **Live and test credentials**: they follow FluentCart's store-wide order mode. Test mode uses the Cryptonly sandbox.
- **Invoice reuse and retry**: a returning customer gets the same open invoice; a changed cart or an expired invoice gets a new one (`FC-12`, then `FC-12-2`).
- **Your choice on underpayments**: hold the order for review, or record the amount received as a partial payment.
- **Activity log**: every invoice, payment and failure is written to the FluentCart order log.
- **Encrypted keys**: credentials are stored with FluentCart's encryption.
- **0.5% per transaction** (1.3% for high-risk businesses), with no setup fee and no monthly fee.

## Requirements

- WordPress 6.7+, PHP 7.4+
- FluentCart 1.2.5+ (the free plugin is enough)
- A [Cryptonly merchant account](https://merchant.cryptonly.net/). Test in the sandbox right away; verify your business to go live.
- A public `https://` address for your site, so Cryptonly can deliver webhooks.

## Installation

Install from the [WordPress.org plugin directory](https://wordpress.org/plugins/cryptonly-crypto-payments-for-fluentcart/): in WordPress, go to **Plugins → Add New**, search for **Cryptonly FluentCart**, then click **Install Now** and **Activate**.

To install manually:

1. Download the zip from [WordPress.org](https://wordpress.org/plugins/cryptonly-crypto-payments-for-fluentcart/) or [Releases](https://github.com/cryptonly-net/cryptonly-fluentcart/releases).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip and activate it.

Then open **FluentCart → Settings → Payments → Cryptonly**.

## Configuration

| Setting | What to enter |
| --- | --- |
| **Live credentials** | API key and webhook signing key from [merchant.cryptonly.net](https://merchant.cryptonly.net). |
| **Test credentials (sandbox)** | The same pair from [sandbox-merchant.cryptonly.net](https://sandbox-merchant.cryptonly.net). |
| **Underpayments** | *Hold the order for review* (default) or *Record the amount received*. |
| **Order ID prefix** | `FC-` by default. Use a different prefix for each store that shares a Cryptonly account. |

Where to find the keys:

- **API key**: Accounts → select the account → Security → API keys. The key decides which account receives the payments. It needs the scopes `invoices.create`, `invoices.list`, `invoices.cancel` and `currencies.list`.
- **Webhook signing key**: the same account's Security settings.

You don't set a webhook URL in the Cryptonly dashboard. The plugin sends `https://your-store/?fluent-cart=fct_payment_listener_ipn&method=cryptonly` with every invoice.

The method name shown at checkout (**Crypto**), its logo and the text under it can be changed in FluentCart's **Checkout Customization** (the pencil icon on the Cryptonly settings). Your **Checkout Instructions** replace the default text.

FluentCart's order mode (**Settings → Store → Order mode**) decides which credentials are used. Saving the settings checks the keys with the Cryptonly API, and **Test connection** checks them again at any time.

## How payments are recorded

Invoices keep the order's currency, and Cryptonly converts at the live rate. The order is changed only after a webhook with a valid signature, and only to the status the Cryptonly API reports for the invoice.

| Cryptonly status | FluentCart |
| --- | --- |
| `created`, `processing` | No change. `processing` (transfer seen, waiting for confirmations) is noted in the activity log. |
| `paid` | Transaction **Succeeded**, order **Paid** and **Processing** (digital orders complete automatically). |
| `overpaid` | As `paid`, with an overpayment note. Refund the extra from your Cryptonly dashboard. |
| `partially_paid` | **Hold** (default): nothing is marked paid, the order stays **On Hold** with a note of what arrived. **Record**: the received value becomes a succeeded payment and the order is **Partially Paid**. |
| `expired`, `failed`, `cancelled` | Transaction **Failed**, payment status **Failed**. The customer can pay again from the checkout. A paid transaction is never downgraded. |

The received value for a partial payment is the share of crypto received times the invoice amount, rounded down to the cent.

When the customer comes back to the FluentCart receipt while the payment is still pending, the plugin asks the Cryptonly API for the invoice status, so a late or blocked webhook does not leave a paid order pending. The same check runs from FluentCart's **Sync** action on a pending transaction.

A customer who goes back to the checkout and places the order again is sent to the same invoice. If the cart total changed, the old invoice is cancelled and a new one is issued. Cancelling an order in FluentCart cancels its open invoice.

Refunds and automatic subscription renewals are not supported. FluentCart can offer Cryptonly for store-billed subscription invoices, which are paid as one-time charges.

## Webhook responses

| Code | Meaning |
| --- | --- |
| `200` | Handled, or a repeat delivery that changed nothing. |
| `401` | Signature does not match the live or test signing key. |
| `404` | No FluentCart transaction belongs to the invoice. |
| `503` | The invoice could not be confirmed with the Cryptonly API, or another delivery for the same order is in progress. Cryptonly retries. |

## Hooks

| Filter | Use |
| --- | --- |
| `cryptonly_fluentcart_api_base_url` | Change the merchant API base URL for a mode (`$url, $mode`). |
| `cryptonly_fluentcart_payment_page_allowed` | Allow or refuse a payment page URL before the redirect (`$allowed, $url`). Default: HTTPS on `cryptonly.net`. |

## Development

```bash
composer install
composer test               # PHPUnit, no WordPress needed
npm run build:release       # dist/cryptonly-crypto-payments-for-fluentcart-<version>.zip
```

The build lints the PHP, regenerates translations with WP-CLI (Docker is used when `php` or `wp` are not installed) and checks the zip contents.

## Support

- [Documentation](https://docs.cryptonly.net/integration/plugins/fluentcart/)
- [Contact](https://cryptonly.net/contact/) or support@cryptonly.net

## License

[GPL-2.0-or-later](LICENSE)
