=== PagBank for WooCommerce ===
Contributors: eliasjnior
Tags: woocommerce, pagseguro, pagbank, pagamento, brasil
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.1.0
License: GPLv2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept credit card, debit card, Pix, boleto and redirect (Pay with PagBank and Checkout PagBank) payments in WooCommerce.

== Description ==

PagBank is a company of the UOL group.

It is a pioneer and leader in the Brazilian online payments market, with a complete portfolio for your business.

[Click here](https://pagbank.com.br/para-seu-negocio/online/contato-comercial) to contact our sales team for more information and negotiations.

The plugin is translated into Brazilian Portuguese out of the box.

= Features =

Our module offers a complete integration with your store. Receive and manage payments with the pioneer and market leader in Brazil!

Here are some of the benefits of this integration:

1. Easy installation and configuration to add **Credit Card, Debit Card, Pix, Boleto, Pay with PagBank and Checkout PagBank payments** to your WooCommerce store, giving your customers flexibility.
2. **Compatible with the classic checkout and Checkout Blocks:** every payment method works both in the classic checkout (shortcode) and in the new WooCommerce block checkout.
3. **Customizable installments:** offer up to 18 installments (subject to approval), with or without interest, configured to your preferences in the plugin.
4. **3D Secure authentication:** add an extra layer of security to card transactions, shifting fraud liability to the issuing bank on authenticated transactions.
5. **Easy refunds:** issue full or partial refunds directly from your store, giving your customers a satisfying experience.
6. **Customer security:** let your customers save their card, at checkout or in My Account, without storing the card number, keeping sensitive data safe.
7. **Transparent checkout:** let your customers pay without leaving your site, for a smooth and convenient shopping experience.
8. **Payment instructions on the order page and in emails:** Pix and boleto are shown on the order page and in the customer email, with a scannable barcode for the boleto.
9. **Automatically updated order status:** through the PagBank webhook, order statuses are updated automatically, so you can follow each transaction (approved, declined, cancelled, etc.).
10. **Brazilian checkout fields included:** CPF/CNPJ, number, neighborhood and cellphone, plus optional tax and personal fields, without another plugin.
11. **Split payments:** share each sale with the vendors of Dokan and WCFM Marketplace.
12. **Alerts for the store:** an e-mail and a notice in the admin when the PagBank connection or a payment method needs your attention.
13. **Restricted access:** offer a payment method only to administrators, for testing, or to people with a link.

= Credit Card =

Receive and manage credit card transactions in your store.

Main features:

* Transparent checkout
* 3D Secure authentication, for saved cards too
* Up to 18 installments (subject to approval)
* Card tokenization for future purchases, with cards added at checkout or in My Account
* Full or partial online refunds
* Custom interest and installment rules
* Interest shown to the customer, with the order total updated
* Status consolidation (automatic cancellation and payment confirmation)

= Debit Card =

Receive and manage debit card transactions in your store.

Main features:

* Transparent checkout
* Mandatory 3D Secure authentication, shifting fraud liability to the issuing bank
* Full or partial online refunds
* Status consolidation (automatic cancellation and payment confirmation)

= Pix =

Receive and manage Pix transactions fully integrated with your PagBank account.

Main features:

* Transparent checkout
* QR code and copy-and-paste code shown on the order page and in the customer email
* Configurable expiration time
* Full or partial online refunds
* Status consolidation (automatic cancellation and payment confirmation)

**Attention:** Pix requires a Pix key registered in your PagBank account. Want to know how to register a Pix key? [Read our article: How do I register a Pix key at PagBank?](https://faq.pagbank.com.br/duvida/como-cadastrar-uma-chave-pix-no-pagbank/1089).

= Boleto =

Receive and manage boleto transactions fully integrated with your PagBank account.

Main features:

* Transparent checkout
* Configurable due date
* Boleto and scannable barcode shown on the order page and in the customer email
* Full or partial online refunds
* Status consolidation (automatic cancellation and payment confirmation)

= Pay with PagBank =

Accept payments through the PagBank digital wallet. The customer is redirected to complete the purchase with their account balance or credit card in the PagBank app.

Main features:

* Redirect payment
* Mobile-optimized flow
* Full or partial online refunds
* Status consolidation (automatic cancellation and payment confirmation)

= Checkout PagBank =

"All-in-one" option: the customer is redirected to a single PagBank payment page that accepts credit card, Pix, boleto and PagBank balance.

Main features:

* Redirect payment to a single page
* Configurable expiration time
* Full or partial online refunds
* Status consolidation (automatic cancellation and payment confirmation)

This integration offers a range of features that make the payment experience in your store easier and better.

Do you have a question about how it works, or a technical problem with our WooCommerce PagBank plugin? Contact our [Integration team](https://app.pipefy.com/public/form/sBlh9Nq6).

== Installation ==

= Scripts =

For the payment methods to work, an external JavaScript file from the PagBank SDK is loaded remotely during checkout. It encrypts the credit card and keeps customer data safe.

= Requirements =

To install PagBank for WooCommerce, you need:

* WordPress 6.7 or later (installed)
* WooCommerce 9.9 or later (installed and activated)
* PHP 8.1 to 8.6
* A PagBank account ([sign up](https://cadastro.pagbank.com.br/))
* Works with the classic checkout (shortcode) and with WooCommerce Checkout Blocks

The plugin natively adds the CPF/CNPJ, number, neighborhood and cellphone fields to the checkout, with support for the new alphanumeric CNPJ. Brazilian Market on WooCommerce is no longer required. If you use [Brazilian Market on WooCommerce](https://wordpress.org/plugins/woocommerce-extra-checkout-fields-for-brazil/) or [Calculadora de Frete e Campos Checkout para o Brasil](https://wordpress.org/plugins/woo-better-shipping-calculator-for-brazil/), their fields are used automatically, without duplicates.

Under *WooCommerce > Settings > PagBank* you can rename the fields, choose whether the store sells to individuals, companies or both, and see which plugin provides each field. The phones have a country selector, which you can turn off there. State and municipal registration, RG, date of birth, gender, a "No number" checkbox, the address lookup by postal code and more input formatting are also there, turned off until you need them.

= External services =

**PagBank** processes the payments. The plugin sends the order, the customer and the payment data when the customer pays, and loads the PagBank SDK at checkout. [Terms](https://pagbank.com.br/sobre/contrato-de-servicos) and [privacy](https://pagbank.com.br/sobre/seguranca-e-privacidade).

**ViaCEP** and **BrasilAPI** find the address of a Brazilian postal code. They are only used if you turn on *Fill in the address from the CEP* in *WooCommerce > Settings > PagBank*, which is off by default. Then, when a customer types a postal code at checkout or in their account, your server sends that postal code, and nothing else about the customer, to ViaCEP and, if it fails or does not know it, to BrasilAPI.

* ViaCEP: [service and conditions of use](https://viacep.com.br/). It publishes no separate terms or privacy policy.
* BrasilAPI: [service](https://brasilapi.com.br/) and [terms of use](https://github.com/BrasilAPI/BrasilAPI#termos-de-uso). It publishes no separate privacy policy.

= Instructions =

1. Log in to the WordPress admin.
2. Go to **Plugins > Add New**.
3. Search for **pagbank-for-woocommerce**.
4. Click **Install Now** and wait until the plugin is installed.
5. Activate the plugin right away by clicking **Activate** on the success page, or later from **Plugins > Installed Plugins**.

= Setup and Configuration =

Follow the steps below to connect the plugin to your PagBank account:

1. After activating PagBank for WooCommerce, go to **WooCommerce > Settings**.
2. Click the **Payments** tab.
3. The list of payment methods includes: PagBank Credit Card, PagBank Debit Card, PagBank Boleto, PagBank Pix, Pay with PagBank and Checkout PagBank.
4. Click the payment method you want to enable.
5. Click **Connect to PagBank** to link your account. Once you connect it in any payment method, every other payment method uses the same account, but none of them is enabled automatically.
6. After connecting your PagBank account, configure the other options of each method, such as installments, 3D Secure authentication and payment deadline.
7. Click **Save changes**.
8. Go to **WooCommerce > Settings > PagBank** to review the checkout fields: their names, the optional ones and the address lookup by postal code.

To test a method in your store before offering it to everyone, set **Who can use it** to *Administrators only (testing)*, or to *People with an access link* to share it with whoever you choose. Then place an order with it, and change the option back to *Everyone* when you are done. In the *Production* environment these are real payments, which you can refund from the order.

= Split payments =

The plugin automatically splits the payment between the store and its vendors on **Dokan** and **WCFM Marketplace**. Each vendor receives their share, calculated by the marketplace's own commission rules, directly in their PagBank account, and the marketplace records that payout as already paid.

For each vendor:

1. [Log in to the vendor's PagBank account](https://minhaconta.pagbank.com.br/venda-online/integracoes/identificador-de-marketplace) and copy the identifier under *Venda online > Integrações > Identificador para Marketplace*. It starts with `ACCO_`.
2. In the vendor dashboard, enter the identifier under *Settings > Payment* (Dokan: "PagBank" method; WCFM: "PagBank Marketplace" section), or click *Connect with PagBank* and log in to the vendor's PagBank account: only the account identifier is kept. On Dokan, the administrator can also fill it in on the user profile, under *Users*.

How it works:

* The split applies to credit card (WooCommerce Subscriptions renewals included), Pix and boleto, the methods PagBank can split. When the cart has vendor products, the other PagBank methods are hidden.
* Products of vendors without a valid identifier cannot be purchased.
* The installment interest paid by the buyer is not part of the vendors' shares.
* Refunds are debited from every receiver, in proportion to what each one received. On Dokan, refund each vendor's order; the vendor balance is adjusted by the amount PagBank returned.
* Split payments must be enabled on the store's PagBank account. Contact PagBank's sales team to enable them.

== Screenshots ==

1. Payment with a new credit card, in installments.
2. Payment with a saved credit card.
3. Brazilian checkout fields: CPF or CNPJ, number, neighborhood and cellphone.
4. Payment instructions for Pix.
5. Payment instructions for boleto.
6. Saved credit cards in My Account.
7. Settings of a payment method and connection with the PagBank account.
8. Installments and 3D Secure settings.
9. Checkout fields settings.
10. Address lookup by postal code, phone country and formatting settings.
11. PagBank account of a Dokan vendor.
12. Payouts of a Dokan vendor.
13. PagBank account of a WCFM Marketplace vendor.
14. Payment history of a WCFM Marketplace vendor.

== Changelog ==

= 1.0.0 - 2023-06-26 =
* Initial release.

= 1.0.1 - 2023-06-27 =
* Added new logs for webhook handling.

= 1.0.2 - 2023-07-20 =
* Added support for WooCommerce 7.9.
* Made the neighborhood required during checkout.
* Improved logs.
* Fixed bugs when connecting the PagBank account.

= 1.0.3 - 2023-08-16 =
* Increased the timeout for connecting to PagBank.
* Added support for WooCommerce Subscriptions with automatic charges.
* Fixed minor bugs.

= 1.0.4 - 2023-10-26 =
* Added support for WooCommerce HPOS.

= 1.0.5 - 2023-11-17 =
* Fixed bugs during installation.

= 1.0.6 - 2023-12-04 =
* Adjustments for the plugin approval by the WordPress team.
* Fixed an error when generating the Pix.

= 1.0.7 - 2024-23-01 =
* Fixed warnings in WordPress debug mode.
* Changed the payment method title in the order view of the dashboard.
* Added validation messages to the payment method settings.

= 1.1.0 - 2024-24-02 =
* Fixed webhook processing.
* Added support for new WooCommerce and WordPress versions.

= 1.1.1 - 2024-28-04 =
* Fixed an invalid webhook URL for installations that run WordPress in a subfolder.
* Added support for new WordPress versions.
* Fixed the installments API URL.

= 1.1.2 - 2024-06-06 =
* Fixed a validation error for American Express cards.

= 1.2.0 - 2024-06-10 =
* Added support for the Dokan and WCFM marketplaces.

= 1.2.1 - 2024-11-10 =
* Added support for WordPress 6.7 and WooCommerce 9.3.

= 1.2.2 - 2025-01-30 =
* Updated development dependencies.
* Fixed an error when refreshing the access token.
* Improved webhook handling.
* Added a warning when connecting the PagBank account in a development environment.

= 1.2.3 - 2025-02-04 =
* Fixed problems with CPF and CNPJ.

= 1.2.4 - 2025-02-17 =
* Fixed settings for older WooCommerce versions.
* Added support for new WordPress and WooCommerce versions.
* Fixed an error when paying for a manually created order.

= 1.2.5 - 2025-09-29 =
* Security update of the libraries.
* Fixed an error when paying for an order through a link with another payment method.

= 1.2.6 - 2025-10-12 =
* Fixed the webhook on some installations.

= 2.0.0 - 2026-03-23 =
* Added WooCommerce Checkout Blocks support for every payment method.
* Added the Debit Card payment method.
* Added the "Pay with PagBank" payment method (redirect).
* Added the "Checkout PagBank" payment method (redirect).
* Added 3D Secure authentication for card payments.
* Added the Pix and boleto display on the order page and in the customer email.
* Added a scannable barcode to the boleto payment instructions.
* Added a validated cellphone field to the checkout.
* Added native CPF and CNPJ validators.
* Added support for up to 18 installments (approval required).
* Added a modern settings page for the gateways.
* Added icons to the payment methods at checkout.
* Improved the logging system.
* Improved the mobile checkout flow for "Pay with PagBank".
* Improved error handling in the OAuth connection with PagBank.
* Improved the accessibility of the card fields at checkout.
* Fixed webhook processing for the CANCELED status.
* Fixed the aggregation of splits per account in the marketplace.
* Fixed compatibility with PHP 7.4.

= 2.0.1 - 2026-05-28 =
* Fixed Debit Card payments in the classic checkout.
* Added support for WooCommerce 10.8.
* Improved 3D Secure error messages so they are clearer to the customer.
* Improved the cellphone field validation at checkout, avoiding failures during payment.
* Improved webhook processing, with more reliable status confirmation and an order note for every event received.
* Improved the handling of names with special characters sent to PagBank.
* Fixed rare cases of duplicated charges and orders during instability.
* Fixed the clearing of the card fields after an error or when returning to the payment page.
* Fixed minor problems in the checkout and in the plugin settings.
* Updated texts and documentation.

= 2.0.2 - 2026-07-06 =
* Added support for the new alphanumeric CNPJ format at checkout.
* Added native person type, CPF/CNPJ, legal name, number, neighborhood and cellphone fields to the classic and block checkouts; the Brazilian Market on WooCommerce plugin is no longer required.
* Added compatibility with the fields of Brazilian Market on WooCommerce and Calculadora de Frete e Campos Checkout para o Brasil (when active, their fields are used automatically, without duplicates).
* Added editing of the Brazilian fields on the admin order screen, with CPF/CNPJ masks, including for classic checkout and manually created orders.
* Added a notice recommending deactivating Brazilian Market on WooCommerce, which does not support the alphanumeric CNPJ.
* Improved the order of the checkout fields: documents right after the country, number next to the address and cellphone before the phone.
* Improved the address summary in the block checkout and on the order confirmation: number, neighborhood and cellphone shown within the address, and a shortened CPF/CNPJ.
* Fixed saving a partially typed CNPJ on individual orders in the classic checkout; only the document of the selected person type is saved.
* Fixed a duplicated required field indicator in the classic checkout.
* Fixed the total calculation in Checkout PagBank, now including shipping correctly.
* Improved API logging, keeping the reference_id to make tracing easier.

= 2.0.3 - 2026-09-27 =
* Added risk analysis (anti-fraud) to Pix payments, keeping the order awaiting confirmation while the analysis runs.
* Added the `pagbank_payment_instructions_email_ids` filter, which lets other plugins show the Pix and boleto instructions in their own emails.
* Improved the robustness of the order confirmation page against internal WooCommerce changes.
* Fixed several problems in the checkout, payments and subscription renewals.
* Fixed problems sending the order emails.
* Fixed the exposure of the access token in the debug logs.
* Fixed the payment method settings screen.
* Fixed compatibility with Calculadora de Frete e Campos Checkout para o Brasil.
* Fixed the layout.
* Fixed the minimum WooCommerce version declared by the plugin.
* Updated the declared compatibility to WordPress 7.1 and WooCommerce 11.0.

= 2.1.0 - 2026-12-27 =
* Added credit cards to My Account: customers can add a card there. A R$ 1.00 charge verifies it and is refunded right away.
* Added 3D Secure authentication for saved cards, on every purchase (default) or once per card, in stores that use 3DS.
* Added a setting to accept credit card payments that 3DS did not authenticate. By default, stores that use 3DS now refuse and cancel them, because the store would answer for fraud.
* Added a "Who can use it" setting to every payment method: everyone, administrators only or people with an access link.
* Added the WooCommerce > Settings > PagBank screen, to rename the checkout fields, choose between selling to individuals, companies or both, and see which plugin provides each field.
* Added optional checkout fields, off by default: state registration (IE) with the ICMS taxpayer indicator, municipal registration (IM), RG, date of birth, gender and a "No number" checkbox.
* Added the address lookup by postal code (CEP), off by default, and one switch per field for the formatting while typing.
* Added a country selector to the checkout phones. It is on by default and can be turned off in the settings.
* Added split payments with Dokan, including refunds and subscription renewals.
* Added "Connect with PagBank" to the vendor payment settings of Dokan and WCFM, so the vendor does not have to copy the account identifier.
* Added alerts, by e-mail and in the admin, when the PagBank connection cannot be renewed or when PagBank refuses payments for a reason only the store can solve, such as a missing Pix key.
* Added a PagBank panel to the order screen, with the status of the payment, the card, the installments and their interest, the refunds, and an estimate of the PagBank fee and of the net amount.
* Added support for PHP 8.4, 8.5 and 8.6.
* Improved split payments with WCFM Marketplace: the shares follow its commission rules, the payouts are recorded in it, and refunds and subscription renewals are supported.
* Improved the card form at checkout, with an illustrated card, and the list of saved cards, with the brand and the expiry date.
* Improved the messages of declined cards, which now tell the customer what to do, with the full reason in an order note.
* Improved refund error messages, showing the reason for the refusal given by PagBank (e.g. insufficient balance) and what to do about it.
* Improved the PagBank connection screen, with a readable list of permissions.
* Improved the e-mails to the store: they go to the recipients of the WooCommerce "New order" e-mail, in its template, and say which payment method and order had the problem.
* Improved the address form when the lookup by postal code is on: the postal code is now asked before the street.
* Improved the name of the installment interest on the order, now "Installment interest (12x)".
* Changed the Brazilian checkout fields to be hidden and not required for addresses in other countries.
* Changed boleto and 3DS to use the legal name in purchases with a CNPJ.
* Changed the minimum PHP version to 8.1.
* Changed the plugin texts to English, with a Brazilian Portuguese translation included, so stores in Portuguese keep the same texts.
* Fixed card payments under review by PagBank being marked as paid. The order now waits on hold for the decision.
* Fixed amounts sent to PagBank up to 1 cent below the order total.
* Fixed subscriptions that could not be bought with a credit card in the block checkout.
* Fixed the change of card of a subscription in My Account, which always failed.
* Fixed subscriptions whose address changed when the customer edited the address of the account. It is now changed on each subscription, which has a button for the billing address too, and the number, neighborhood and documents follow it.
* Fixed subscription renewals that kept failing after the customer corrected the data PagBank had refused.
* Fixed declined subscription renewals, which left the order pending: it now fails, and WooCommerce Subscriptions can notify the customer and try again.
* Fixed subscriptions that kept charging the old card after the customer paid a declined renewal with another one.
* Fixed the vendor commissions of subscription renewals, which WCFM Marketplace did not record.
* Fixed subscriptions with a free trial being refused when the store passes the installment interest on to the customer.
* Fixed the classic checkout offering installments for subscriptions, which are always charged in a single payment.
* Fixed the installment interest staying on the order after PagBank declined or cancelled the payment, which charged it again on the next one.
* Fixed credit card payments accepting installments from a tampered request in stores that have them turned off.
* Fixed the block checkout charging a number of installments different from the one shown after the total or the card changed. Installments below R$ 5.00 without interest are now refused.
* Fixed the block checkout going back to a single installment without telling the customer when the installments with interest could not be calculated again.
* Fixed the chosen number of installments going back to one after a change of shipping, coupon or card, or after a declined payment of an existing order.
* Fixed the classic checkout getting stuck when the installments with interest could not be calculated, and showing the installments of the card typed before.
* Fixed the 3DS authentication ignoring the address number, the phone and the country of the phone typed in the fields of the "Calculadora de Frete e Campos Checkout para o Brasil" plugin.
* Fixed card numbers and expiry dates suggested by the keyboard being dropped in the classic checkout when the phone mask of that plugin is on.
* Fixed refunded orders being moved to Cancelled by the webhook.
* Fixed partial refunds shown as errors even when approved by PagBank, and a second refund of the same amount being refused.
* Fixed refunds of orders paid in an environment (sandbox or production) different from the one the payment method uses now.
* Fixed payments refused because of long names and addresses, HTML in product names, digits in the customer name, "+" in the e-mail or discounts that do not divide evenly by the quantity.
* Fixed the order status update by the webhook when looking up the charge at PagBank fails.
* Fixed orders that stayed unpaid when the customer paid with Pay with PagBank or Checkout PagBank after a card payment under review was declined.
* Fixed payments confirmed by PagBank being ignored when the store did not receive the answer of the checkout and the order had an earlier payment attempt.
* Fixed orders completed twice, with repeated e-mails, when the confirmation of PagBank arrived during the checkout, and paid orders going back to waiting when the customer generated another Pix or boleto.
* Fixed payments that nobody noticed: the store is now told, by an order note and an e-mail, when an order is paid twice, with a different amount or after changing to another payment method.
* Fixed orders completed by a payment of another amount, such as the one of an old Checkout PagBank link, and orders missing the installment interest when the store did not receive the answer of the checkout.
* Fixed the payment link of an order, which now asks for the customer data PagBank needs when it is missing or was refused, and asks for the card security code based on the order and not on the cart.
* Fixed other payment methods that process the card in the browser failing on the payment link of an order when the PagBank credit or debit card is active.
* Fixed the 3DS authentication starting again on the payment link of an order when another plugin, such as a captcha, held the form for a moment.
* Fixed the message shown when the card form is sent before the page finishes loading, which told the customer to contact support.
* Fixed boletos issued after 21:00 being due one day later than configured.
* Fixed the Pix e-mail, which showed the expiration in UTC instead of the timezone of the store.
* Fixed missing number, neighborhood and cellphone fields in the block checkout when Brazilian Market on WooCommerce is active.
* Fixed duplicated fields (CPF, number, neighborhood and cellphone) when editing the address in My Account, which now also validates CPF/CNPJ, legal name and cellphone.
* Fixed the sync of customer data between the classic checkout, the block checkout and My Account.
* Fixed links to PagBank pages that changed address: the sign-up page and the payment in the order note.
* Fixed the size of the payment method icons at checkout in some themes.
* Fixed the borders of the saved cards and the icon of the credit card in My Account in some themes.
* Fixed a PHP warning in the admin when a payment method title is read outside a screen.
* Fixed the card security code and the encrypted card being written to the WooCommerce logs. Logs from earlier versions may still contain them: delete them in WooCommerce > Status > Logs.
* Fixed the PagBank connection log, which recorded access and refresh tokens in clear text.
* Fixed texts that could not be translated, including the payment method settings screen.
* Updated dependencies with security fixes.
* Updated the declared compatibility to WordPress 7.2 and WooCommerce 11.4.
