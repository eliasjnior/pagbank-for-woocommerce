# End-to-end tests

Playwright drives a real WordPress with WooCommerce, in Chromium, and PagBank is replaced by the [mock](../README.md#mocked-pagbank-api). Nothing is charged and nothing leaves the machine. See the [main README](../README.md#end-to-end-tests) for how to run them.

Every test empties the mock first, buys as a customer would, and then checks three places: what the customer sees, the status of the WooCommerce order, and the order PagBank received.

## What is covered

### Checkout (`checkout.spec.ts`)

Each test runs twice, on the Blocks checkout and on the classic one.

| Test | What it checks |
| --- | --- |
| credit card approved | The order becomes `processing`, with the right amount at PagBank |
| credit card declined, then paid with another card | The customer sees an error and can pay the same cart with another card |
| credit card under review, then paid / declined | The order waits as `on-hold`, not paid, and becomes `processing` or `failed` when PagBank decides |
| Pix paid through the webhook | The order waits as `on-hold` and becomes `processing` when PagBank confirms the payment |
| Pix refused because the account has no key | The customer sees an error |
| boleto cancelled through the webhook | The order waits as `on-hold` and is cancelled when PagBank cancels the boleto |
| Pay with PagBank | The QR code page, and the payment |
| Checkout PagBank pays on the hosted page and comes back | The redirect to PagBank, the payment there and the return to the store |
| 3DS: challenge accepted | The charge carries `AUTHENTICATED` and the order becomes `processing` |
| 3DS: payment without authentication is cancelled | With "allow unauthenticated" off, the charge is cancelled and the customer sees an error |
| 3DS: card declined, then paid by Pix | The Pix pays the same order, which becomes `processing` although the card required 3DS |
| 3DS: payment without authentication, then paid with Pay with PagBank / Checkout PagBank | The same order becomes `processing` with the new charge, and a late webhook of the refused one does not move it |
| 3DS: cancelled later when PagBank refuses at first | PagBank refuses the cancellation in the first minute: the customer sees an error, the order is `failed` and the scheduled retry cancels the charge |
| 3DS: debit card | An authenticated debit payment is approved |
| 3DS: debit declined when the customer refuses the challenge | The customer sees an error and the charge is `DECLINED` |
| 3DS: debit card without 3DS never reaches PagBank | A card without 3DS is stopped before an order is created |

### Test cards of the sandbox (`sandbox-cards.spec.ts`)

| Test | What it checks |
| --- | --- |
| checkout: each group of cards of the popup | Credit without 3DS, with it required and with it optional, and debit: a click fills in the form, and the order and the charge end as the popup says |
| every card of the popup is in the lists of PagBank, and fills in the form | Each number exists in the cards of the mock, and the number, name, expiry and CVV are filled in |
| fills in the form of My Account | The same popup when adding a card |

### Errors of the card form (`card-errors.spec.ts`)

The first two run on the credit and debit cards of both checkouts, a saved card on the Blocks checkout, the payment page of an order and "Add payment method" in My Account. The others run on both checkouts and on the payment page of an order, with the clock of the page moved forward.

| Test | What it checks |
| --- | --- |
| explains that the 3DS session failed, then takes the same card | The message of the store instead of the one of the browser, and a single charge when the customer tries again |
| explains that the PagBank SDK did not load | With the script blocked, as an ad blocker does: the message, and the form is free again. Also with a saved card on the classic checkout, where only 3DS needs the script |
| a step of 3DS never comes, and its late answer charges nothing | The session, the two requests before the challenge and the one after it: the form is free again after 30 seconds, the late answer opens no challenge and creates no order, and another attempt charges once |
| waits for a customer who takes minutes in the challenge | 15 minutes at the bank, and the payment goes on |

### Total right before paying (`cart-total.spec.ts`)

On the Blocks checkout, a coupon applied as the last thing before paying. WooCommerce hands payment methods the total of the previous render, which only the submission of the checkout refreshes.

| Test | What it checks |
| --- | --- |
| credit card / debit card authenticates the total with the coupon | The amount of the 3DS authentication, without installments |
| Google Pay / Apple Pay asks for the total with the coupon | The amount on the payment sheet, as soon as the page shows the new total and later. Apple's must open directly in the click. Both wallets are imitated in the browser, and nothing is charged |

### Orders (`orders.spec.ts`)

| Test | What it checks |
| --- | --- |
| checkout charges the plan PagBank calculated | Six installments with interest, on both checkouts: the amount and the interest sent to PagBank, those of a production account, and the interest on the order |
| order screen shows the interest, the fee and the net | Six installments with interest: the PagBank panel of the order, after the background quote of the fee |
| checkout adds nothing to a plan the store pays the interest of | Three installments, on both checkouts: the charge and the order keep the total |
| charges interest from the second installment when the store pays none | Two installments, both with interest |
| refunds the interest with the rest of the order | In two parts: the order only ends as `refunded` once the interest is back too |
| adds the interest of a charge whose answer was lost | The creation times out, and the webhook completes the order with the interest |
| Checkout PagBank adds the interest the customer chose on its page | The order gets the interest, which the charge tells as those of the card form do |
| checkout charges nothing when PagBank cannot calculate | The error of the installment calculation reaches the customer and no order is created, on both checkouts |
| blocks checkout waits for the plans of the new total | A payment while the interest is being recalculated after a coupon is stopped, and the plan shown afterwards is the one charged |
| blocks checkout keeps the chosen plan when the recalculation fails | After a coupon: the payment is stopped and asks for the plans again, and the chosen number of installments is charged once they arrive |
| blocks checkout lets a saved card pay at once when the recalculation fails | The payment is stopped until the customer picks a single installment |
| classic checkout / order-pay page with a saved / new card charges 1x / 6x only once chosen | When the calculation fails, the form is refused before 3D Secure, asks for the plans again and keeps a single installment available |
| blocks checkout / classic checkout / order-pay page asks for the card number to show the installments | The hint is there until the sixth digit, which loads the plans while the customer types, and the page does not move when it goes away |
| classic checkout / order-pay page shows the plans of the last card typed | Answers about an older card number are ignored, whichever arrives first, and the page stays blocked until the last one |
| checkout charges the plan it shows after a coupon | On both checkouts, without interest: a coupon removes the plan the customer chose, and the closest one, which is shown, is what 3DS authenticates and PagBank charges |
| checkout refuses a plan it does not show | On both checkouts, without interest: a tampered request with installments below R$ 5 creates no order at PagBank |
| checkout ignores installments the store does not offer | A tampered request asking for 12 installments with them turned off, on both checkouts: the charge has one |
| a declined review takes its interest off the order | The payment page shows the total without interest, and paying again adds a single fee |
| an order moved out of review by hand gets its interest back when paid | The payment page shows the total without interest, another card is declined, and the approval of the first charge completes the order with the amount it charged |
| tells the merchant once that an order was paid twice | A card under review and a Pix that are both paid: one note, and the order stays with the Pix |
| tells the merchant about a Pix paid after another method | An order paid by bank transfer whose Pix is then paid too: one note, and the order does not move |
| does not complete with the amount of an old Checkout PagBank link | The total changed after the link was created: the order stays `pending` and gets a note with both amounts |
| completes with a payment whose answer was lost | A declined review, then a Pix whose creation times out: its webhook completes the order |
| pays again with a saved card | A card saved in one order pays the next one |
| checkout sends the CNPJ and the name of the company | On both checkouts: the customer and the boleto holder of the order, and the 3DS authentication of a debit card. The addresses show the city and the state on one line, and the order screen shows the company |

### Chosen installments (`installments.spec.ts`)

| Test | What it checks |
| --- | --- |
| selects the chosen installments, or the closest ones | The rule both checkouts share, without a browser |
| another shipping method: checkout keeps the installments with / without interest | On both checkouts: the same number with the plan of the new total, the closest one when the total allows fewer, and the chosen one again once the total goes back up. The plan stays on the screen during 3DS, which authenticates it, and is what PagBank charges |
| another card: blocks checkout / classic checkout / order-pay page keeps the installments | With interest, from a saved card to a new one, to a new one of another number, and back to the saved one, whose plan stays on the screen during 3DS |
| order-pay page after a failed payment: keeps the installments with / without interest, only for that order | A new and a saved card declined: the page comes back with the same number, or the closest one when the store lowered the limit meanwhile, and with the plans of the card it selects. Another order, a new visit to the page and the checkout start at a single installment |

### Unusual orders (`unusual-orders.spec.ts`)

Orders created by hand and paid through their payment link. The mock refuses what the real sandbox refused, so these fail if the plugin stops adapting the data.

| Test | What it checks |
| --- | --- |
| charges the discounted total and keeps the texts | Emoji, accents, quotes and a total that does not divide by the quantity, with Pix and boleto |
| Checkout PagBank asks for the discounted total | The same order on the hosted page |
| Checkout PagBank accepts a long product name with tags | More than 100 characters and `<b>`, which Checkout refuses |
| boleto accepts a tagged e-mail and a long street | `name+tag@` and more than 100 characters, which boleto refuses, in accented letters that also pass PagBank's 255 bytes |
| charges only the shipping with free products, and with a coupon of 100% | Pix, boleto and Checkout charge the shipping alone |
| a product name PagBank's firewall blocks | The customer sees an error, nothing is charged and the order stays `pending`. Its note explains the block |
| the order tells the merchant what PagBank refused | The order note names the refused field, a CPF here, and what to do |

### Pay for order (`order-pay.spec.ts`)

The payment link of an order created by the store, and the Pay button of My Account after a failure.

| Test | What it checks |
| --- | --- |
| goes from the order screen to the e-mail, and a guest pays it | The merchant creates an order with only a fee and an e-mail address, and sends the invoice. The link of the e-mail is the one of the order screen, and a guest completes the data and pays |
| asks for the data the order does not have | Every method, on an order with no customer data: only the fields that method needs, saved on the order and sent to PagBank. Debit also authenticates with them |
| asks for nothing when the order is complete, and only for what is missing | The cellphone is only asked for 3DS, a neighborhood alone is not, and an empty field is stopped in the browser |
| explains a wrong CPF and takes a CNPJ instead | The message, and the same field for both documents |
| asks again for the e-mail PagBank refused | The field comes back although the order has an e-mail |
| sends the customer to the store when PagBank refuses a delivery or foreign address | The page only edits a Brazilian billing address, so the message does not mention fields it does not show |
| sends the customer to the store when the delivery postcode is invalid | No billing field is asked in its place, and the billing address stays as it was |
| asks for the company when PagBank refuses its name | An order with a CNPJ, which goes to PagBank under the company name |
| leaves the answer to PagBank when the theme does not show the fields | The page without our fields: the customer gets the error of PagBank, not one about fields that are not there |
| takes the fields of a guest who confirmed the e-mail | An old order, on which WooCommerce asks for the e-mail before it shows the page |
| does not ask a guest to confirm the e-mail typed on the page | An old order, on which WooCommerce asks who has another session to confirm the e-mail |
| charges fees, discounts, shipping and items without a product | The total of the order |
| card declined in another tab, with 3DS required, then paid with Pix or credit card on the hosted page | Checkout PagBank stays open while a card is declined on the order: the Pix completes it, and the card, which has no 3DS, leaves it unpaid with a note for the merchant |
| follows who can use each method | A method for administrators only |
| suggests the data saved in the account | Document and address of the customer, but not the number of another street |
| installments and 3DS follow the order, not the cart, for new and saved cards | With a more expensive cart: the plan with interest, the amount authenticated and the amount charged, and the cart is kept |
| declined at the checkout, then declined and paid from My Account | Three charges on one order, each with its own installments, and the order keeps the one that paid |
| 3DS refused by the bank and by the card, then accepted | The unauthenticated charge is cancelled, and the same form goes on after an error in the browser |
| 3DS refused, then paid with Pay with PagBank or Checkout PagBank | The unauthenticated charge is cancelled, and the order is completed with the other method |
| submitted before the scripts of the page load | The message asks to wait for the page, and the order can still be paid |
| PagBank is down, then Pix pays after the card | No raw error for the customer, and another method pays |
| review declined later, then paid from My Account | The stock moves once, and a late webhook of the refused charge does not change the paid order |
| authenticates the country LinkNacional keeps out of the phone | An order with a foreign number and its country code in another meta: the 3DS authentication gets both |
| with LinkNacional, with and without its phone mask, or Brazilian Market active: asks for each field once, keeps them, and goes on after a refused challenge | Our fields are the only ones on the page, the order keeps them, and a debit card whose 3DS challenge the customer refused is charged only after an accepted one |

### Admin (`admin.spec.ts`)

| Test | What it checks |
| --- | --- |
| refunds two equal parts of an order, then the rest | Each partial refund reaches PagBank once, and the order ends as `refunded` |
| tells the admin why PagBank refused a refund, then refunds the same amount | The reason and what to do are shown and kept in an order note, for a missing balance and for a payment made less than a minute ago, and another attempt of the same amount works |
| connects the store through the authorization page | The OAuth popup, and the new token saved |
| opens the logs from the settings of a payment method | The link leads to the WooCommerce logs of that method only |

### Marketplace (`marketplace.spec.ts`)

| Test | What it checks |
| --- | --- |
| splits between two vendors and the store | On WCFM and on Dokan, credit card and Pix: 90% to each vendor and 10% to the store, with virtual products on the Blocks checkout |
| splits the interest of the installments to the store | On WCFM and on Dokan, six installments on a credit card: the split sent to PagBank gives the vendors the same as without interest |
| offers only the methods PagBank can split | On WCFM and on Dokan, both checkouts: credit card, Pix and boleto for a product of a vendor |
| the payment link follows the items of the order, not the cart | On WCFM and on Dokan: the methods offered with a vendor's product only in the cart and only in the order, and the split of the order |
| does not sell the products of a vendor without an account | On WCFM and on Dokan |
| wcfm: a decline that arrives while the customer pays again keeps the commissions | Both checkouts, with the webhook of the declined charge sent while PagBank still answers the second payment. The order ends with one commission and one payout, also when WCFM only deletes them after the payment |
| dokan: a refund goes through the order of the vendor and settles the balance | A sale does not change what the vendors can withdraw, since PagBank already paid them. The parent order refuses the refund, the order of the vendor accepts it, PagBank takes the money only from that vendor and the store, and no balance changes. Once the orders of the vendors refunded everything, the webhook of the cancelled charge does not cancel the parent |
| dokan: the order the customer paid refunds its interest, and nothing else | One cent more is refused. Only the store pays for it, and the balances of the vendors do not change |
| wcfm, dokan: offers only what the commission of the store can pay the fee of | The installments, the boleto and the Pix whose fee is more than the store's share are not offered, at the checkout and on the payment link, and the customer is told what to do when PagBank refuses the card |
| wcfm: a refund debits the vendor of the refunded items | The other vendor pays nothing, and an order note says who was debited. The last refund, without items, takes what each one has left |
| wcfm: a refund without items is refused, unless it is of the whole order | Nobody is debited, and the message asks for the items. The refund of the whole order takes from each one what they received |

### Saved cards (`saved-cards.spec.ts`)

| Test | What it checks |
| --- | --- |
| charges R$ 1, gives it back and saves the card once | A card added in My Account, and the same card added again |
| shows the row of the method only when there is another one | Alone, our method has no row and its form is open; next to another one it has, with an icon as tall as on the checkout; and another plugin's only method keeps its row |
| does not save a declined card | The customer sees an error |
| gives the R$ 1 back later when PagBank refuses at first | The scheduled retry refunds the charge |
| 3DS on saved cards | The next purchase with the card is authenticated again with "On every purchase", and not with "Only once per card" |

### Other gateways on the same form (`other-gateways.spec.ts`)

Each test runs on the payment page of an order and on "Add payment method" in My Account, where the browser submits the form. A script injected by the test plays the other gateway.

| Test | What it checks |
| --- | --- |
| another gateway sends the token it waited for | The form waits for a gateway that gets its token asynchronously, and the token and the clicked button reach the server |
| our card waits for a script that holds the form before / after us | The same with our credit card chosen, as with a captcha, and the card is then charged or saved |
| our card pays after an error of its own | An invalid number, then a valid card |
| 3DS runs once for the same data while a script holds the form | Only on the payment page of an order: a held form submitted again keeps the authentication, and another holder, other installments or a payment already sent asks for a new one |

### Who can use a method (`gateway-access.spec.ts`)

Each test runs on both checkouts, with Pix.

| Test | What it checks |
| --- | --- |
| offers a method for administrators only to them | The customer does not see it, the administrator does |
| offers a method to who opened its link, until it is deleted | The link created through the REST API of the settings, a payment with it, and the access revoked, with a 410 for the old link |

### Subscriptions (`subscriptions.spec.ts`)

WooCommerce Subscriptions is paid, so these tests are skipped without a copy in [`private-plugins/`](../README.md#subscriptions). With `PAGBANK_REQUIRE_SUBSCRIPTIONS=1`, which CI sets, a missing copy is an error.

| Test | What it checks |
| --- | --- |
| checkout pays and keeps the card for the renewals | On both checkouts: the subscription is `active` and the charge is the `INITIAL` one of a recurrence |
| checkout charges R$ 1 and gives it back on a free trial | On both checkouts |
| blocks checkout pays with a saved card and its security code | The code is asked for, and required |
| free trial gives the R$ 1 back later when PagBank refuses at first | The refund retried in the background |
| checkout starts a free trial when the store passes the interest on | On both checkouts: no installments are calculated for an order of zero |
| checkout offers no installments and authenticates the whole charge | On both checkouts, in a store that has them: a single installment is charged, and 3DS authenticates its amount |
| order-pay page offers installments only without a subscription | The form of the classic checkout for an order with a subscription and for one without it |
| order-pay page requires the security code of a saved card for a subscription | With nothing in the cart, and not for an order without a subscription |
| refused document leaves nothing on the subscription | The subscription created by the next attempt does not carry the refusal of the order |
| a subscription in the cart does not change how another order is paid | A saved card pays the order without its code |
| renewal paid / declined / under review, then paid or declined | The `SUBSEQUENT` charge with the stored card, the status of the order and of the subscription, and the order note |
| renewal declined, then paid when WooCommerce Subscriptions tries again | The webhook of the declined charge does not fail the order again, and the retry reaches PagBank as another charge instead of repeating the decline |
| failed renewal paid with a new card | On both checkouts, where the Pay button of My Account leads: an `INITIAL` charge, and the next renewal with the new card |
| failed renewal paid with a saved card | On both checkouts: the code is required, and the next renewal uses that card |
| failed renewal offers no installments | On both checkouts, in a store that has them |
| failed renewal declined again keeps the previous card | The card of the subscription only changes when another one pays |
| failed renewal with the document PagBank refused | On both checkouts: the corrected CPF reaches the subscription, in both stores, when the webhook confirms the payment, and the next renewal sends it. The cellphone changed along with it stays on the order |
| failed renewal under review, then paid or declined | The card changes when the webhook confirms the payment. A declined one is forgotten: the retry charges the card of the subscription |
| failed renewal declined with 3DS, then retried automatically under review | The 3DS of the customer's attempt does not hold the renewal when the webhook confirms it |
| failed renewal paid on each checkout takes the number and the neighborhood with the new street | WooCommerce Subscriptions only copies the street to the subscription |
| failed renewal offers only the methods that can pay the renewals | WooCommerce Subscriptions hides the others, such as Pix |
| change of card to a new card when the store passes the interest on | No installments, and no error about them |
| change of card to a new card / to a saved card | R$ 1 charged and refunded, and the next renewal with the new card |
| change of card declined keeps the previous card | The customer sees an error and the renewal still works |
| change of card reaches every subscription of the customer | The option of WooCommerce Subscriptions to update all of them at once |
| change of card authenticates the R$ 1 with 3DS | The amount authenticated is the one charged |
| change of card asks again for the document PagBank refused | The form shows it after the refusal, the subscription keeps no record of it, and the next renewal sends the corrected one |
| change of card explains that the 3DS session failed, then takes the same card | The message of the store, and the card changed on the second attempt |
| change of card asks for the cellphone 3DS needs and the subscription does not have | The cellphone and the address number are asked in the form only with 3DS, a landline shows an error, and the subscription keeps both |
| address changed in My Account of the account | The form has no option to change the subscriptions, which keep their address, and the next renewal sends the old one |
| address changed in My Account of a subscription bought on each checkout | The button that opens its billing form, the number, neighborhood and cellphone that follow the street, shipping that leaves the billing data alone, and the next renewal with the new address |
| address changed in My Account of a single subscription, whose form shows its own values | The form starts with the number of the subscription, not of the account, and only that subscription changes |

### Subscriptions of vendors (`subscriptions-split.spec.ts`)

On Dokan and on WCFM, with a credit card on the Blocks checkout. Skipped without WooCommerce Subscriptions, as above.

| Test | What it checks |
| --- | --- |
| renewal is split again, and its payout recorded once | The first payment and the automatic renewal, charged to the saved card, give 90% to the vendor and 10% to the store. What the marketplace owes the vendor does not change, with one payout per order, even when the webhook of the renewal arrives again |
| renewal leaves out only the vendor whose account was removed | A subscription with products of two vendors: the renewal is paid, the other vendor receives its share, and the marketplace keeps owing the one left out, which the order note tells |
| wcfm, renewals: classic checkout records its commission and payout once | "Renew now" in My Account, paid on the classic checkout, the only one that copies the metadata of the subscription to the order: one commission and one payout, even when the webhook arrives again |
| wcfm, renewals: automatic renewal deducts the transaction charge as the first payment does | With a charge for the credit card in the withdrawal settings of WCFM, the split, the commission and the payout of the renewal are the ones of the first payment |
| wcfm, renewals: renewal charged by an earlier version is recorded once, without telling anyone | A renewal turned into one of version 2.0.3, without commissions. The repair the admin schedules records its commission and payout on the day of the renewal, with an order note, no e-mail, no WCFM message and the same order status. A second run changes nothing |

### Checkout settings (`checkout-settings.spec.ts`)

| Test | What it checks |
| --- | --- |
| saves what changed and keeps the required fields on | The screen opens from a gateway's settings, saves a name and optional fields, and locks the switch of the fields PagBank needs, with a tooltip |
| checkout follows the names and keeps the fields PagBank needs | On both checkouts: the renamed number, and the neighborhood and the cellphone even when the saved option turns them off |
| checkout asks nothing Brazilian from a foreign customer | On both checkouts: no field of ours with another country, and an order paid with another method that carries no document |
| checkout asks only the cpf / cnpj and marks the order | A store that only sells to individuals or to companies, on both checkouts: no selector, no field of the other type, and the order keeps the person type and reaches PagBank with the right document |
| blocks checkout offers the company name saved in the account | A company that never bought on Blocks, in a store that hides WooCommerce's company field |

### Optional checkout fields (`checkout-extra-fields.spec.ts`)

| Test | What it checks |
| --- | --- |
| checkout asks a company for its registrations | On both checkouts: the fields follow the person type and the taxpayer indicator, an IE of another state is refused, and the order keeps every field under the shared keys. The “No number” checkbox sends `S/N` to PagBank |
| checkout asks an individual for the RG | On both checkouts: a required RG, and the company name asked of everyone |
| checkout accepts the optional fields empty, and has none by default | On both checkouts |
| my account edits the fields and the Blocks checkout offers them | An invalid IE, an exempt company saved as `ISENTO`, and the same values on the next Blocks checkout |
| order screen edits the fields | On an order of each checkout |

### Payment confirmation (`payment-confirmation.spec.ts`)

The first ones run with the webhooks of the mock turned off.

| Test | What it checks |
| --- | --- |
| a paid Pix is found by the check | The first check comes within 20 minutes, changes nothing while the Pix is unpaid and schedules the next one. Once paid, the order becomes `processing` and the checks stop |
| a boleto is checked once a day | The time of the next check, and the payment |
| a card under review is checked every hour | The time of the next check, and the order `failed` when PagBank declines the card |
| a payment on the page of Checkout PagBank saves the order from being cancelled | WooCommerce asks before it cancels an unpaid order: cancelled without a payment, kept and completed with one |
| nothing is checked while it is turned off | No check is scheduled, and turning it on starts those of the earlier orders, also of one whose checks were under way |
| a boleto chosen on the page is followed after the page expires | The daily checks go on when PagBank does not answer one of them, and find the payment |
| a paid card / a Pix paid later moves the order to the chosen status | The order goes to `completed` at checkout and by the webhook |
| the page of a Pix is not served from a cache | The headers of the status, and an address that changes on every request |
| blocks / classic checkout does not take the installments nor the 3DS session from a cache | The headers of the answers, and another address when the same card is typed again |
| the webhook test reaches the store | The real request of the store to itself |
| a blocked webhook gives a message for the hosting | With the answer of the endpoint replaced: the explanation and the message to copy |
| the periodic check can be turned off | The switch is saved |
| the status of paid orders can be chosen | The choices, without the statuses of unpaid orders, and the saved one |

### Address lookup and formatting (`checkout-address.spec.ts`)

The mock answers for ViaCEP and BrasilAPI; nothing reaches them.

| Test | What it checks |
| --- | --- |
| checkout fills in the address, from the second service if needed | On both checkouts: the four fields and the focus on the number, the fallback when ViaCEP fails or does not know the CEP, an answer without a street, which leaves the focus on it when it is empty, and one request per CEP |
| checkout keeps what the customer types and sells without the services | On both checkouts: a street typed while the answer was on its way, and an order paid with both services down |
| checkout shows the address only after the postal code | On both checkouts, for a customer without an address: the fields and the hint, another country, the loading state until the answer, and the address that stays while it is corrected |
| checkout shows the address when the lookup fails / when the order is refused | On both checkouts: the customer is never left without the fields |
| checkout can keep the address in sight | On both checkouts, with the option off: the fields are always there and show that they are loading |
| checkout asks for the postal code before the street, only for Brazil | On both checkouts, on desktop, tablet and phone widths: the order the customer sees and the one of the Tab key from the postal code to the state, WooCommerce's order for another country, and today's order with the lookup off |
| checkout asks for the postal code of the delivery first | On both checkouts: the shipping form |
| my account asks for the postal code before the street | Billing and shipping |
| blocks checkout fills in the shipping address on its own | The shipping form |
| my account fills in and formats both addresses | Billing and shipping, and what is saved |
| checkout formats what is typed, pasted and edited, only for Brazil | On both checkouts: CPF, CNPJ with letters, cellphone, CEP and phone, with the caret in place, and nothing for another country |
| checkout leaves everything alone when it is turned off | On both checkouts: no formatting and no lookup |
| blocks checkout points out an invalid document | The same for the CPF and the CNPJ, through the errors of WooCommerce, and none left behind by a field that was hidden |
| classic checkout / my account points out an invalid document and postal code | Without submitting the form: a complete and wrong CPF and CNPJ while typing, a short CEP on leaving the field, and no message once corrected or in another country |
| turns the lookup and each format off, and names the services | The settings screen and its defaults |

### Country of the phone (`checkout-phone.spec.ts`)

| Test | What it checks |
| --- | --- |
| checkout takes a phone of another country | On both checkouts: Brazil and its format first, the search by name and by code, what the order and the next purchase keep, a pasted international number and an address abroad |
| classic checkout follows the country picked in the dropdown | A real click in WooCommerce's dropdown: an empty phone takes the new country, one chosen by hand stays, and the person type follows a change made through jQuery |
| my account billing / shipping address follows the country picked in the dropdown | The same click on both pages, and a Brazilian number that gets its code in a foreign address |
| my account edits a phone of another country | An invalid number, a country that does not exist, and what is saved |
| turns the selector off | The settings screen, where it starts on, and the plain field in My Account |

### Third-party checkout fields (`checkout-fields.spec.ts`)

Except for 3D Secure, each test pays a boleto, which carries the address, after typing a document, a number and a neighborhood that the customer did not have saved. The optional fields of both plugins and ours are on, and each must show up once.

| Test | What it checks |
| --- | --- |
| LinkNacional: checkout uses its fields and sends them to PagBank | A person and a company, on both checkouts: none of our fields is duplicated and PagBank receives what was typed in theirs |
| LinkNacional: 3D Secure on the Blocks checkout | The 3DS authentication carries the number typed in its field, on credit and debit cards: from the billing form, from the shipping one when it is also the billing address, and `S/N` from its checkbox |
| LinkNacional: phone of 3D Secure on the Blocks checkout | With a landline in the profile, the 3DS authentication carries the cellphone typed in its field: on credit and debit cards, from the billing form and from the shipping one when it is also the billing address, from its separate cellphone, its cellphone only mode, its field below the e-mail and the one next to WooCommerce's phone, and with the country chosen outside the input, whether its code is shown or not. On the classic checkout, the country of its phone, of its hidden copy and of its cellphone only mode |
| Brazilian Market: checkout has each field once and sends them to PagBank | The same. It has no fields on the Blocks checkout, so there ours must appear |
| the settings show it as the provider | LinkNacional on both checkouts, Brazilian Market on the classic one only |
| Brazilian Market: recommends deactivating it, and stays quiet once dismissed | The admin notice |

## What is not covered yet

### Planned for the next pull request

- **WooCommerce Subscriptions**: resubscribing and switching plans. With marketplace vendors: free trials, a failed renewal, an early renewal on Dokan or on the Blocks checkout, the first payment on the classic checkout, and refunds of a renewal.
- **WCFM and Dokan**: boleto, the classic checkout, products with shipping, coupons, commissions other than 90%, the payout notes, a charge cancelled in the PagBank dashboard, and "Connect with PagBank" in the vendor dashboard.
- **Dokan**: an order paid while its orders still do not count in the balance of the vendor.
- **Refused interest**: which inconsistent values PagBank refuses is assumed, since the `card-interest` capture scenario was never run in the sandbox. The plans the Checkout PagBank page of the mock offers are made up too.
- **Real split answers**: the `split` capture scenario was never run, because it needs two sandbox seller accounts. What the mock answers comes from the documentation.

### Other gaps

- **Google Pay and Apple Pay**, which are behind feature flags: only the amount they ask for (`cart-total.spec.ts`).
- **Pay with PagBank**: the mobile deep link. The answer after a real payment was never captured either.
- **Refunds** of anything but a credit card.
- **Expiration** of a Pix or boleto that is never paid.
- **Pay for order**: themes other than Storefront, and an order with an address abroad that is paid.
- **Customers**: guest checkout, account creation, and adding a card in My Account without a CPF or with a 3DS challenge.
- **Third-party checkout fields**: only with every field turned on. Partial settings (only the document, only the number, LinkNacional's phone modes outside 3D Secure) are covered by unit tests alone, and My Account and the order screen are not covered with these plugins active, nor are their own address lookup and formatting: unit tests check that ours step aside.
- **Country of the phone**: the 3DS authentication with a foreign cellphone.
- **Address lookup**: the order of the fields next to another plugin that moves the postal code (unit tests only) and the Tab key outside Chromium, the real ViaCEP and BrasilAPI, the limit of lookups per minute, and the autofill of the browser, which the formatting test imitates by writing the whole value at once.
- **E-mails**, the settings screens of the gateways, and the notices about a lost connection or a refused order.
- **Environments**: only Chromium on a desktop screen, and only the latest WordPress and WooCommerce. Older versions only get the smoke test in CI. On WooCommerce 9.9 some tests fail for reasons of its own: it has no wallet buttons and no shipping phone in My Account, and its Blocks checkout loses a click on "Place order" made just before it saves the address.
- **The real webhook path**: the mock calls WordPress directly, not through the public tunnel.

### Known problems with no test

- With interest passed on to the customer, the Blocks checkout shows a single installment when PagBank cannot calculate the plans and only reports the error after the customer submits.
- PagBank refuses fractional quantities, which some plugins allow, and e-mails longer than 60 characters.
- PagBank's firewall refuses names that look like an attack, such as `drop table`. The plugin removes tags, but cannot rewrite the rest.
