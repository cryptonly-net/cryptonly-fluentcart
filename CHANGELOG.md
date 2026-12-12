# Changelog

## 1.0.2

- Readme: flat pricing (0.5% per transaction, 1.3% for businesses with higher AML risk); test in the sandbox, verify your business to go live. No code changes.

## 1.0.1

- Fixed: a recorded underpayment no longer counts the blockchain network fee the customer paid on top as payment of the order. The value is (crypto received − fee) / (crypto asked − fee) × order total, at the rate locked on the invoice.

## 1.0.0

- Initial release.
- Crypto payment method for FluentCart through Cryptonly's hosted checkout.
- Webhooks verified with HMAC-SHA256 and confirmed against the Cryptonly API.
- Live and test credentials that follow FluentCart's order mode; keys stored encrypted.
- Invoice reuse for returning customers; new invoice when the cart changes or the old one expires.
- Underpayment setting: hold for review, or record the amount received.
- Open invoice cancelled when the order is cancelled.
- Pending payment checked with the API when the customer returns to the receipt, and from the transaction Sync action.
- Order activity log entries for every step.
- Russian translation.
