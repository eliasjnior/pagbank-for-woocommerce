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

/**
 * The number of the billing address, or an empty string as on the classic checkout.
 *
 * LinkNacional adds its inputs to the page, outside the address WooCommerce hands us, and only
 * for the forms on screen: without a billing form, the shipping address is the billing one.
 */
export const getThreeDSAddressNumber = (billing: BillingData): string => {
	const form = document.querySelector("#billing") ? "billing" : "shipping";

	return (
		billing["pagbank/address-number"] ||
		document.querySelector<HTMLInputElement>(`#${form}-number`)?.value.trim() ||
		""
	);
};
