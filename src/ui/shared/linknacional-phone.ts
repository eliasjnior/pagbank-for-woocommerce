interface PhoneInput extends HTMLInputElement {
	/** The intl-tel-input instance LinkNacional's plugin keeps on its inputs. */
	wcBetterIti?: { getSelectedCountryData?: () => { dialCode?: string } } | null;
}

/** The phone of an input, with the country LinkNacional's selector keeps outside of it. */
export const readPhoneWithCountry = (id: string): string => {
	const input = document.getElementById(id) as PhoneInput | null;
	const phone = input?.value.trim() ?? "";
	const dialCode = input?.wcBetterIti?.getSelectedCountryData?.().dialCode;

	// A Brazilian number is read as such without a code, even when it was typed with one.
	return !phone || phone.startsWith("+") || !dialCode || dialCode === "55"
		? phone
		: `+${dialCode} ${phone}`;
};
