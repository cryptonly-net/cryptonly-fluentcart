# Changelog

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
