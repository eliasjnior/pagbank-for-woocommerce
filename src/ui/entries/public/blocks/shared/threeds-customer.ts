import { readPhoneWithCountry } from "@/shared/linknacional-phone";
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

/**
 * The form LinkNacional's inputs are read from. It adds them to the page, outside the address
 * WooCommerce hands us, and only for the forms on screen: without a billing form, the shipping
 * address is the billing one.
 */
const getBillingForm = () => (document.querySelector("#billing") ? "billing" : "shipping");

/** What was typed in LinkNacional's cellphone, or in its phone. */
const getLinkNacionalPhone = (): string => {
	const form = getBillingForm();

	// The second of each is its highlighted field, a single one for both addresses.
	return (
		readPhoneWithCountry(`${form}_cellphone`) ||
		readPhoneWithCountry("billing_shipping_cellphone") ||
		readPhoneWithCountry(`${form}_phone`) ||
		readPhoneWithCountry("billing_shipping_phone")
	);
};

/** The cellphone, or the phone of WooCommerce or of the plugin that manages it. */
export const getThreeDSPhone = (billing: BillingData): string =>
	billing["pagbank/cellphone"] || getLinkNacionalPhone() || billing.phone || "";

/** The number of the billing address, or an empty string as on the classic checkout. */
export const getThreeDSAddressNumber = (billing: BillingData): string =>
	billing["pagbank/address-number"] ||
	document.querySelector<HTMLInputElement>(`#${getBillingForm()}-number`)?.value.trim() ||
	"";
