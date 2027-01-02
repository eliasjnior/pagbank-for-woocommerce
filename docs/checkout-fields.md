# Checkout fields

The Brazilian fields the plugin adds to the checkout, and what a store can change about them in **WooCommerce > Settings > PagBank**.

## Groups and what can be changed

| Group | Fields | Turn off | Optional | Rename |
| --- | --- | --- | --- | --- |
| Document | Person type, CPF, CNPJ, legal name | No | No | Yes |
| Number | Address number | No | No | Yes |
| Neighborhood | Address neighborhood | No | No | Yes |
| Cellphone | Customer cellphone | No | No | Yes |
| State registration | ICMS taxpayer indicator, IE | Yes, off by default | Yes | Yes |
| Municipal registration | IM | Yes, off by default | Yes | Yes |
| RG | RG | Yes, off by default | Yes | Yes |
| Date of birth | Date of birth | Yes, off by default | Yes | Yes |
| Gender | Gender | Yes, off by default | Yes | Yes |

A store that never saved the settings has the first four groups on, required and with the translated default names, and none of the others, which is what it had before the settings existed. The only addition is the country selector of the phones. An empty name means the default one, so it keeps following the language of the store. A name typed by the merchant is the same in every language.

**The first four are locked.** The integration does not work without them, so the settings show their switch on and disabled, and `CheckoutFieldsSettings::normalize()` ignores any request that says otherwise:

- `customer.tax_id` is mandatory in every order, and `number` and `locality` (the neighborhood) in the shipping and boleto addresses ([order object](https://developer.pagbank.com.br/reference/objeto-order)). An order that reaches PagBank without a neighborhood, such as one from another checkout, is sent with `N/A`.
- `customer.phones` is mandatory in the 3DS authentication, which every debit card needs, and it only takes a mobile phone.

**In the name of whom.** An order with a CNPJ goes to PagBank in the name of the company, not of the person who typed it: the customer, the holder of the boleto and the 3DS authentication. The holder of a card is still the name printed on it.

## Who the store sells to

The document group also asks who the store sells to: individuals and companies (the default), only individuals or only companies. With only one of them the person type selector disappears, the checkout asks only for the CPF or only for the CNPJ and the legal name, and every order still records the person type in `_billing_persontype` (`1` for CPF, `2` for CNPJ), which is what invoice plugins read. It overrides whatever type the customer chose before the store changed.

The setting only applies where the document is ours: another plugin that provides it has its own.

The legal name follows the person type by default: only companies see it, and must fill it in. The merchant can ask everyone for it instead, optional or required, which is what WooCommerce's own company field does.

## Addresses without a number

The “No number” checkbox, off by default, writes `S/N` in the number field and locks it. The field keeps the value, so PagBank, the order and the other plugins receive `S/N` as if the customer had typed it.

## Address lookup by postal code

On by default; the settings turn it off. A complete CEP fills in the street, the neighborhood, the city and the state of a Brazilian address, on both checkouts and in My Account. It never touches a field the customer changed while the answer was on its way, never clears one the answer lacks, and moves to the number, or to the street when the CEP has none, only if the customer is still in the postal code. If it fails, the customer types the address as usual: no message, and nothing waits for it.

The store asks [ViaCEP](https://viacep.com.br/) and, when it fails or does not know the CEP, [BrasilAPI](https://brasilapi.com.br/). ViaCEP comes first because BrasilAPI answered with an address for `99999999`, which does not exist (seen on 2026-12-28).

**The store asks, not the browser** (`PostcodeLookup`, at `pagbank/v1/cep/{cep}`):

- The services receive the CEP and the address of the server. From the browser they would also receive the IP of the customer and the page they are on, which is personal data under the LGPD.
- Ad blockers and content security policies do not stop it.
- One answer serves every customer: an address is kept for a day and an unknown CEP for an hour. Failures are not kept.
- The cost is that every request leaves from one address, which the services may limit. The store therefore asks at most 60 times a minute, and each service has 3 seconds to answer.
- It is not an open proxy: it takes eight digits, only talks to those two hosts, follows no redirect, returns only the four fields, requires the nonce of a page of the store and does not exist while the lookup is off.

**The address shows up after the postal code** (`address_after_postcode`, on by default). A customer without an address sees only the CEP, with a hint that it fills in the rest; once it has eight digits the street, number, complement, neighborhood, city and state appear. Decisions:

- The fields appear when the CEP is complete, not when the answer arrives, so a slow or failed service never holds the customer. Until the answer, the four looked-up fields are marked as loading, and can already be typed in.
- Once shown they stay, even if the customer clears the CEP. An address that already has a street or a city, another country and a refused order show them too.
- With the option off the fields are always there, with the same hint and loading state.

**Invalid values are pointed out while typing.** A complete CPF or CNPJ with the wrong check digits gets its message at once, and an incomplete one when the customer leaves the field. `src/ui/shared/documents.ts` repeats the rules of `src/core/Validators`, which still decide when the order is placed: change them together. Blocks already checks the CEP; the classic checkout and My Account get ours, unless Brazilian Market or LinkNacional takes care of it.

**The postal code comes before the street** while our lookup is on, so the customer types it first and finds the rest filled in: country, person type and documents, postal code, street, number, complement, neighborhood, city, state and phones, on both checkouts, billing and shipping, and in My Account. It has no switch of its own, because the order only makes sense with the lookup, and the other way around.

- Only in Brazil. The order lives in the locale of the country (`CheckoutBlocksFields::pin_brazil_locale_priorities()`), so every other country keeps the one of WooCommerce, also when the customer changes the country in the form.
- With the lookup off, or done by LinkNacional, nothing moves. A plugin that already chose a place for the postal code in the Brazilian locale, as Brazilian Market does, keeps it.
- On the classic checkout the number and the neighborhood get a row each, because the complement goes between them; they still share one when the store hides the complement or another plugin has one of them.
- On the Blocks checkout WooCommerce always writes the complement right after the street, so CSS puts the number before it. The Tab key follows the CSS (`reading-flow`) only in Chromium browsers; in Firefox and Safari it goes to the complement first, as it did before.

LinkNacional has its own lookup. While it is on (`woo_better_calc_enable_auto_address_fill` or `woo_better_calc_enable_silent_address_fill`) ours does nothing and the settings say so. Brazilian Market 4 has none.

## Formatting while typing

One switch per field, only for addresses in Brazil. All of them are on by default. The CNPJ takes letters, and a phone that starts with the code of another country is left as it was typed. The CPF, the CNPJ, the cellphone and the CEP are stored in the same format as before; WooCommerce stores its phone as typed, so it keeps the punctuation.

The plugin that shows a field formats it. The CEP and the phone are WooCommerce's, so `LegacyCheckoutFields::resolve_mask_providers()` leaves them to Brazilian Market when its masks are on (classic checkout only), the phone to LinkNacional while it is active, and the CEP to it while its lookup is on.

## Country of the phone

On by default, so a store gets it with the update; the settings turn it off. It puts a flag on the left of the cellphone and of WooCommerce's phone, Brazil first, and the customer can look for another country by name or calling code. The field only shows the national number.

The form still sends a single value, in the field it always had, so nothing that reads the phone changes: a Brazilian number is stored as before, `(11) 98765-4321`, and a foreign one with its code, `+351 912 345 678`. A Brazilian phone in an address abroad also gets its `+55`, because a number without a code belongs to the country of the address. An empty phone starts with the country of the address.

It is not added to a phone that another plugin shows or formats. LinkNacional has its own. The names and codes come from WooCommerce and the flags from [country-flag-icons](https://gitlab.com/catamphetamine/country-flag-icons) (MIT), inside the plugin: emoji flags do not show on Windows.

**Unconfirmed.** PagBank documents `country`, `area` and `number` in the phones of the 3DS authentication, and the plugin takes the first two digits of a foreign number as the area. It was never tried with a real foreign cellphone.

## Customers outside Brazil

PagBank only takes customers with a CPF or CNPJ, but a store may sell abroad with another payment method. The fields are hidden and not required when the country of the address is not Brazil, on both checkouts, and an order of a foreign customer carries no person type, CPF or CNPJ, not even the ones saved in the account.

## What each optional field is for

Checked on 2026-12-28, with the rules that start in January 2027.

| Field | Who needs it | Source | Decision |
| --- | --- | --- | --- |
| IE and taxpayer indicator | A store that issues NF-e to companies. `indIEDest` is mandatory in the NF-e: 1 (taxpayer, with the IE), 2 (exempt, without it) or 9 (not a taxpayer), and an IE that is invalid for the state is rejected (rule E17-50) | [NF-e manual, MOC 7.0, Annex I](https://dfe-portal.svrs.rs.gov.br/Nfe/Documentos) | Built, companies only |
| IM | A store that issues NFS-e to companies in a city that asks for it. Optional in the NF-e (`dest/IM`) and in the national NFS-e (`toma/IM`) | MOC 7.0, Annex I; [national NFS-e layout](https://www.gov.br/nfse/pt-br), technical note 009 v1.02 | Built, companies only |
| RG | No payment and no invoice layout has a field for it | MOC 7.0, Annex I; [PagBank order object](https://developer.pagbank.com.br/reference/objeto-order) | Built for parity, individuals only |
| Date of birth | No payment and no invoice. Age-restricted products may justify it | Same | Built for parity |
| Gender | No payment and no invoice | Same | Built for parity, with “Prefer not to say” |

RG, date of birth and gender are personal data. The LGPD limits collection to the minimum the purpose needs ([Law 13.709/2018, art. 6, III](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709.htm)), so they are off by default and the settings say when to use them. They stay out of the order confirmation page, which opens for whoever has its link.

**The tax reform adds no field.** From 2027 CBS and IBS are charged with their own fields in the same documents, and the customer is identified by CPF, CNPJ or CIB: Complementary Law 214/2025, arts. 59 to 61 ([text](https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214compilado.htm)), and [CGIBS Resolution 6/2026](https://www.cgibs.gov.br/upload/arquivos/202604/30084927-res-cgibs-n-6-30-abr-2026-regulamenta-o-ibs.pdf), arts. 104 and 105, which forbid any other identification. The place of the operation is the address the checkout already collects (art. 11).

**CNPJ with letters.** The Receita Federal issues them since July 2026 (IN RFB 2.229/2024). The CNPJ field already accepts both formats.

**Unconfirmed.** A secondary source says that individuals who are IBS and CBS taxpayers need a CNPJ from 2027 (Decree 13.075/2026). It was not checked in the official text. If so they buy as companies, which needs no new field.

### Validation

| Field | Validated | Not validated |
| --- | --- | --- |
| IE | Length and check digits of the state of the billing address, from the [guides of the 27 states](http://www.sintegra.gov.br/insc_est.html) | Whether it exists, is active or belongs to the CNPJ. The leading digits a state reserves, because states add ranges. The IE of rural producers of São Paulo that starts with `P`, which the NF-e does not take |
| IM | Up to 15 letters, digits and punctuation, with a digit | The rules of each city |
| RG | From 4 to 20 letters, digits and punctuation, with a digit | Check digit: each state has its own, or none |
| Date of birth | A real date, not in the future and up to 120 years ago | Minimum age |
| Gender | One of the options | |

A taxpayer must fill in the IE even when the group is optional; the customer can still leave the indicator empty.

### What is stored

The keys and formats are the ones of the other two plugins, on the order (`_billing_*`) and on the customer (`billing_*`), so an invoice plugin reads the same thing whoever collected it.

| Key | Value |
| --- | --- |
| `billing_ie` | Digits, `ISENTO` for an exempt company, empty for one that is not a taxpayer |
| `billing_ie_indicator` | `1`, `2` or `9`, as in `indIEDest`. Only this plugin writes it |
| `billing_im`, `billing_rg` | As typed, in capitals |
| `billing_birthdate` | `yyyy-mm-dd`, as LinkNacional. Brazilian Market stores `dd/mm/yyyy`; both are read |
| `billing_gender` | `Feminino`, `Masculino`, `Não-binário`, `Outro` or `Prefiro não dizer`, not translated |

### Discarded

| Field | Why |
| --- | --- |
| Final consumer (`indFinal`) | Depends on the sale, not on the customer, and stops mattering for IBS and CBS (technical note 2025.002) |
| Identity document of foreigners | PagBank only takes customers with a CPF or CNPJ |
| SUFRAMA registration | Only for goods sold to the Manaus free trade zone |
| CPF and CNPJ together | No document asks for both |
| Filling in the company from the CNPJ | The free services stopped being free, so it would need a paid account |

## Compared with the other plugins

LinkNacional's Campos Checkout Brasileiro 5.2.6 and Brazilian Market on WooCommerce 4.0.2.

| Feature | LinkNacional | Brazilian Market | This plugin |
| --- | --- | --- | --- |
| CPF and CNPJ, only one or both | Yes, one field for both | Yes | Yes |
| CNPJ with letters | Yes | No | Yes |
| IE | Yes, required | Yes, required | Yes, with the taxpayer indicator and check digits |
| IM | Yes, required | No | Yes |
| RG | Yes | Yes, required | Yes |
| Date of birth | Yes | Yes, required | Yes |
| Gender | Yes | Yes, required | Yes |
| Number, neighborhood | Yes | Yes | Yes |
| “No number” checkbox | Yes | No | Yes |
| Company name for everyone | Yes | No | Yes |
| Address from the postal code | Yes, from the browser | No | Yes, from the store |
| Formatting while typing | Yes | Classic checkout | Yes, one switch per field |
| Country of the phone | Yes | No | Yes |
| Blocks checkout | Yes | No | Yes |

What LinkNacional has and this plugin does not:

| Feature | Recommendation |
| --- | --- |
| Landline and cellphone modes | Leave out: the cellphone group and WooCommerce's own phone setting cover them |
| Phone at the top of the form | Leave out: it saves no typing. The postal code already comes before the street with the lookup on |
| FunnelKit checkout | Wait for a request: it builds its own form |

## Who shows each group

Another plugin may already add a group, so the settings are one more input of the resolution that existed before them, not a second one: `LegacyCheckoutFields::resolve_providers()` for the classic checkout, My Account and the order screen, and `resolve_blocks_providers()` for the Blocks checkout. The result, per group, is this plugin, Brazilian Market, LinkNacional or nobody (turned off). The other plugin always wins, because its field stays on the page whatever our settings say. The screen names it on each checkout: Brazilian Market only has fields on the classic one, so on Blocks ours stay and follow the settings.

IE, IM and RG belong to one person type, so ours need to know which one the customer is. LinkNacional has a single field for both documents and does not tell: while it asks for the document, ours of those three are not available, and the settings say to turn them on there. They are when it sells to only one person type.

Turning a group off does not erase what was collected: the order screen still shows and edits it on the orders that have it.
