/**
 * Reads and saves the checkout fields settings.
 *
 * @package PagBank_WooCommerce
 */

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import apiFetch from "@wordpress/api-fetch";
import type { Mask } from "@/shared/masks";

export type Provider = "pagbank" | "brazilian_market" | "linknacional" | "unavailable";

export interface FieldGroup {
	id: string;
	/** PagBank needs the group, so its switch is on and cannot be changed. */
	locked: boolean;
	enabled: boolean;
	required: boolean;
	/** The person type that has the fields: "1" (CPF), "2" (CNPJ) or empty for both. */
	for: "" | "1" | "2";
	labels: Array<{ id: string; default: string; value: string }>;
	/** Who shows the group on each checkout while it is enabled. */
	providers: { classic: Provider; blocks: Provider };
}

/** Who the store sells to. */
export type PersonTypes = "both" | "individual" | "company";

/** Who fills in the company name: companies, or everyone. */
export type CompanyField = "person_type" | "optional" | "required";

interface GeneralOptions {
	person_types: PersonTypes;
	company_field: CompanyField;
	/** Whether a checkbox fills in the number of an address without one. */
	number_shortcut: boolean;
	/** Whether the postal code fills in the address. */
	postcode_lookup: boolean;
	/** Whether the address only shows up after its postal code. */
	address_after_postcode: boolean;
	/** Whether the phones have a country selector. */
	phone_country: boolean;
	/** Whether PagBank is asked about the unpaid orders from time to time. */
	pending_check: boolean;
	/** Status of an order after its payment is confirmed. */
	paid_status: string;
	/** The fields formatted while the customer types. */
	masks: Record<Mask, boolean>;
}

export interface CheckoutSettingsResponse extends GeneralOptions {
	groups: FieldGroup[];
	/** The choices of `paid_status`, with the default of WooCommerce first. */
	paid_statuses: Array<{ value: string; label: string }>;
	/** Who does it while it is turned on. */
	lookup_provider: Provider;
	mask_providers: { classic: Record<Mask, Provider>; blocks: Record<Mask, Provider> };
}

export interface CheckoutSettings extends GeneralOptions {
	groups: Record<string, { enabled: boolean; required: boolean }>;
	labels: Record<string, string>;
}

const PATH = "/pagbank/v1/settings/checkout";
const QUERY_KEY = ["checkout-settings"];

export const toSettings = ({
	person_types,
	company_field,
	number_shortcut,
	postcode_lookup,
	address_after_postcode,
	phone_country,
	pending_check,
	paid_status,
	masks,
	groups,
}: CheckoutSettingsResponse): CheckoutSettings => ({
	person_types,
	company_field,
	number_shortcut,
	postcode_lookup,
	address_after_postcode,
	phone_country,
	pending_check,
	paid_status,
	masks,
	groups: Object.fromEntries(
		groups.map(({ id, enabled, required }) => [id, { enabled, required }]),
	),
	labels: Object.fromEntries(
		groups.flatMap(({ labels }) => labels.map(({ id, value }) => [id, value])),
	),
});

export const useCheckoutSettingsQuery = () =>
	useQuery({
		queryKey: QUERY_KEY,
		queryFn: () => apiFetch<CheckoutSettingsResponse>({ path: PATH }),
	});

export const useCheckoutSettingsMutation = () => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: (data: CheckoutSettings) =>
			apiFetch<CheckoutSettingsResponse>({ path: PATH, method: "POST", data }),
		onSuccess: (response) => queryClient.setQueryData(QUERY_KEY, response),
	});
};
