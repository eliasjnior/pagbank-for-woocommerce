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
9. **Automatically updated order status:** through the PagBank webhook, order statuses are updated automatically, so you can follow each transaction (approved, declined, cancelled, etc.). If the hosting blocks the webhook, a test in the settings tells you, and the store can check the unpaid orders by itself.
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

Under *WooCommerce > Settings > PagBank* you can rename the fields, choose whether the store sells to individuals, companies or both, and see which plugin provides each field. The postal code is asked before the street and fills in the address, which only shows up after it, the fields are formatted while the customer types, and the phones have a country selector: you can turn each one off there. State and municipal registration, RG, date of birth, gender and a "No number" checkbox are also there, turned off until you need them.

= External services =

**PagBank** processes the payments. The plugin sends the order, the customer and the payment data when the customer pays, and loads the PagBank SDK at checkout. [Terms](https://pagbank.com.br/sobre/contrato-de-servicos) and [privacy](https://pagbank.com.br/sobre/seguranca-e-privacidade).

**ViaCEP** and **BrasilAPI** find the address of a Brazilian postal code. They are used while *Fill in the address from the CEP* is on in *WooCommerce > Settings > PagBank*, which is the default; turn it off there and they are never contacted. When a customer types a postal code at checkout or in their account, your server sends that postal code, and nothing else about the customer, to ViaCEP and, if it fails or does not know it, to BrasilAPI.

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
9. On the same screen, click **Test webhook** to check that your hosting lets the notifications of PagBank through. If it does not, the test gives you a message for its support. Meanwhile, the *Check the unpaid orders periodically* option, on by default, confirms the payments.
10. To move the paid orders to another status than *Processing*, the WooCommerce default, such as *Completed*, choose it in **Status of paid orders**, on the same screen.

To test a method in your store before offering it to everyone, set **Who can use it** to *Administrators only (testing)*, or to *People with an access link* to share it with whoever you choose. Then place an order with it, and change the option back to *Everyone* when you are done. In the *Production* environment these are real payments, which you can refund from the order.

= Split payments =

The plugin automatically splits the payment between the store and its vendors on **Dokan** and **WCFM Marketplace**. Each vendor receives their share, calculated by the marketplace's own commission rules, directly in their PagBank account, and the marketplace records that payout as already paid.

For each vendor:

1. [Log in to the vendor's PagBank account](https://minhaconta.pagbank.com.br/venda-online/integracoes/identificador-de-marketplace) and copy the identifier under *Venda online > Integrações > Identificador para Marketplace*. It starts with `ACCO_`.
2. In the vendor dashboard, enter the identifier under *Settings > Payment* (Dokan: "PagBank" method; WCFM: "PagBank Marketplace" section), or click *Connect with PagBank* and log in to the vendor's PagBank account: only the account identifier is kept. On Dokan, the administrator can also fill it in on the user profile, under *Users*.

How it works:

* The split applies to credit card (WooCommerce Subscriptions renewals included), Pix and boleto, the methods PagBank can split. When the cart has vendor products, the other PagBank methods are hidden.
* Products of vendors without a valid identifier cannot be purchased.
* PagBank takes its fee only from the store's share and refuses the payment when it is smaller. In production, the checkout does not offer Pix, boleto or, when the interest is passed on to the buyer, the installments whose fee the store's commission does not cover. The other refused payments charge nobody, and the store is told why.
* The installment interest paid by the buyer is not part of the vendors' shares.
* Refunds are debited from the vendor of the refunded items and from the store, each for its part. On Dokan, refund each vendor's order. On WCFM, enter the quantity or amount of each refunded item: a partial refund typed only as a total is refused when the order has items of more than one seller, since it does not say who to debit.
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
15. Webhook test and periodic check of the unpaid orders.

== Changelog ==

<!-- pnpm export writes changelog/*.md here. -->
