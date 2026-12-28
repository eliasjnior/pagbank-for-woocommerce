import { toPagBankCompanyName, toPagBankCustomerName } from "@/shared/pagbank-name";

type BillingData = Record<string, string | undefined>;

/** Who buys, as PagBank's 3DS expects it: the company of a CNPJ, otherwise the person. */
export const getThreeDSCustomerName = (billing: BillingData, cardHolder: string): string =>
	toPagBankCompanyName({
		personType: billing["pagbank/persontype"],
		document:
			billing["pagbank/cnpj"] ||
			// LinkNacional has a single field for both documents, outside the address.
			document.querySelector<HTMLInputElement>("#billing_document")?.value,
		company: billing.company || billing["pagbank/company"],
	}) || toPagBankCustomerName(`${billing.first_name} ${billing.last_name}`, cardHolder);

/** The cellphone, or WooCommerce's phone when another plugin manages it. */
export const getThreeDSPhone = (billing: BillingData): string =>
	billing["pagbank/cellphone"] || billing.phone || "";
