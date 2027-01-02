# Google Pay and Apple Pay: development plan

Status on 2026-12-28, on top of `v2.1.0`. Both gateways stay behind
`PAGBANK_FEATURE_FLAG_GOOGLE_PAY_ENABLED` and `PAGBANK_FEATURE_FLAG_APPLE_PAY_ENABLED` until their
phase is complete.

## Decisions

| # | Decision | Reason |
| --- | --- | --- |
| 1 | Show the official wallet button, through `placeOrderButton` in `registerPaymentMethod()` | PagBank's guide requires Google's `createButton`, and the payment sheet must open from the customer's click |
| 2 | Wallets require WooCommerce 10.6 or newer; the rest of the plugin keeps supporting 9.9 | 10.6 is the first version with `placeOrderButton` (10.5 does not have it) |
| 3 | On an older WooCommerce, the settings screen asks the admin to update and checkout hides the method | No fallback to the default button |
| 4 | Blocks checkout only; hidden on the order-pay page | WooCommerce renders the classic form there |
| 5 | Native Apple Pay with the merchant's own Apple account | PagBank documents only this flow |
| 6 | The plugin generates the merchant identity key itself | The merchant only handles `.csr` and `.cer` files, never a private key |

## What the merchant has to provide

| | Google Pay | Apple Pay in our checkout | Apple Pay in Checkout PagBank |
| --- | --- | --- | --- |
| PagBank connection | Yes | Yes | Yes |
| Wallet account | Google Pay & Wallet Console, free | Apple Developer Program, paid yearly | None documented |
| Approval | Google reviews the site and screenshots | Apple verifies the domain | None documented |
| Certificates | None | Two, both expire | None |
| Customer stays in the store | Yes | Yes | No, redirected to PagBank |

PagBank lists Apple Pay and Google Pay among the methods of its hosted
[Checkout](https://developer.pagbank.com.br/docs/checkout), which the plugin already offers as
`pagbank_checkout`. We do not send `payment_methods`, so nothing on our side restricts them. The API
only filters by `CREDIT_CARD`, `DEBIT_CARD`, `BOLETO` and `PIX`: a hosted page with Apple Pay alone is
not possible.

For the transparent flow, PagBank documents only the payment processing certificate
(`/wallets/apple-pay/csr` and `/cer`). It documents no hosted merchant validation.

## What PagBank's Apple Pay API does (checked in sandbox on 2026-12-28)

- `POST /wallets/apple-pay/csr` accepts the Connect token and answers `201` with the CSR in PEM.
- **Every call creates another key.** The plugin stores the CSR and hands out the same file until its
  certificate is uploaded, and refuses a certificate that does not match it.
- `POST /wallets/apple-pay/cer` answers `422` to an invalid file. A certificate really issued by Apple was
  not tested.

Questions for PagBank:

1. Does requesting a new CSR affect the certificate in use before the new one is uploaded?
2. Does Google Pay accept debit and `ELECTRON`, `MAESTRO`, `ELO_DEBIT` with `type: CREDIT_CARD`?
3. Can `installments` be greater than 1 with a wallet?
4. Is `security_level_indicator` returned in production? An approved Google Pay charge in sandbox had no
   authentication field.

## Phase 1: corrections (done, not released)

- [x] Settings screen: step-by-step guide to Google's approval, list of unmet store requirements
      (WooCommerce version, Checkout block, BRL, HTTPS), merchant ID format check and required when enabled in
      production (form and `is_available()`)
- [x] Token corrupted on the server: the Store API fills `$_POST` without slashes and `wp_unslash()`
      stripped the backslashes of Google's nested JSON (`Wallets::get_posted_token()`)
- [x] Google merchant ID setting. The PagBank `ACCO_` ID was sent as `merchantInfo.merchantId`; it now
      goes only in `gatewayMerchantId`. Production hides the method until the setting is filled in
- [x] Official Google Pay button, with checkout validation before the payment sheet opens
- [x] WooCommerce 10.6 requirement, in the settings screen and in `is_available()`
- [x] Method hidden when the browser does not support the wallet, and on order-pay
- [x] Wallet token masked in the logs (`PAGBANK_SAFE_REQUEST_LOG`)
- [x] Total computed from the currency's minor unit instead of a fixed 100
- [x] Billing address no longer requested from Google: it was never used
- [x] Apple Pay: only Visa and Mastercard, `token.paymentData` instead of the whole token

## Restricted access (done, not released)

Every PagBank method has "Who can use it": everyone, administrators only, or people with an access link. Use "Administrators only" in sandbox to take the screenshots Google asks for, and an access link to release a wallet to a few customers before everyone.

## Phase 2: release Google Pay

- [x] Pay in sandbox with a test card: approved. The Google account must join the test cards group
- [ ] Pay in sandbox: declined and in analysis
- [ ] Refund, partial refund and webhook of a wallet order
- [ ] Test on Chrome desktop, Chrome Android and Safari
- [x] Setting "Accept only cards authenticated by the device" (off by default): requests only
      `CRYPTOGRAM_3DS`, since `PAN_ONLY` cards are charged without authentication. PagBank's 3DS cannot
      cover them: it needs the card data, and the plugin only receives Google's encrypted token
- [ ] Record `security_level_indicator` (Visa `05`, Mastercard `242`) on the order, if PagBank returns it
      in production (question 4)
- [ ] Show the card brand and last digits on the order
- [ ] `readme.txt`: feature, WooCommerce 10.6 requirement, external service (`pay.google.com`), changelog
- [ ] Remove the Google Pay flag and update `CLAUDE.md`, `README.md` and the CI smoke test configuration
- [ ] Confirm in the browser that wallets stay hidden for carts with vendor items (#91, merged, hides
      every method PagBank cannot split; the end-to-end tests check it without the wallets, whose flags are off)

## Phase 3: native Apple Pay

- [x] Official button; the session opens directly in the click, as Safari requires, and closes if the
      checkout form is invalid
- [x] Merchant session requested by the server with mutual TLS, only from the hosts Apple publishes
- [x] Payment processing certificate: CSR from PagBank, certificate sent to PagBank
- [x] Merchant identity certificate: key generated on the server and never returned by the REST API
- [x] Domain association file served at `/.well-known/`, with a check of the public address
- [x] Method hidden while a certificate is missing, expired or from another PagBank account, and admin
      notice 30 days before expiration
- [x] The payment sheet reports success only after the order is confirmed
- [ ] Real certificates in the Apple Developer portal, and a public HTTPS domain verified by Apple
- [ ] Sandbox payment on a real device with an Apple tester account: approved, declined, refund, webhook
- [ ] `readme.txt`: feature, external services (`applepay.cdn-apple.com`, `apple-pay-gateway.apple.com`)
- [ ] Remove the Apple Pay flag

## References

- [PagBank: Google Pay SDK](https://developer.pagbank.com.br/reference/como-integrar-o-google-pay) and
  [order](https://developer.pagbank.com.br/reference/criar-e-pagar-um-pedido)
- [PagBank: Google Merchant ID walkthrough](https://developer.pagbank.com.br/docs/integrando-prestashop-com-pagbank)
- [PagBank: Apple Pay](https://developer.pagbank.com.br/reference/criar-e-pagar-um-pedido-com-apple-pay)
- [WooCommerce: custom place order button](https://developer.woocommerce.com/docs/block-development/extensible-blocks/cart-and-checkout-blocks/checkout-payment-methods/payment-method-integration/)
- [Google: request production access](https://developers.google.com/pay/api/web/guides/test-and-deploy/request-prod-access)
- [Apple: configuring your environment](https://developer.apple.com/documentation/applepayontheweb/configuring-your-environment) and
  [payment session](https://developer.apple.com/documentation/applepayontheweb/requesting-an-apple-pay-payment-session)
