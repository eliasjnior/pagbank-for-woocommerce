/**
 * Reads and saves the checkout fields settings.
 *
 * @package PagBank_WooCommerce
 */

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import apiFetch from "@wordpress/api-fetch";

export type Provider = "pagbank" | "brazilian_market" | "linknacional";

export interface FieldGroup {
	id: string;
	/** PagBank needs the group, so it can only be renamed. */
	locked: boolean;
	enabled: boolean;
	required: boolean;
	labels: Array<{ id: string; default: string; value: string }>;
	/** Who shows the group on each checkout while it is enabled. */
	providers: { classic: Provider; blocks: Provider };
}

/** Who the store sells to. */
export type PersonTypes = "both" | "individual" | "company";

interface CheckoutSettingsResponse {
	person_types: PersonTypes;
	groups: FieldGroup[];
}

export interface CheckoutSettings {
	person_types: PersonTypes;
	groups: Record<string, { enabled: boolean; required: boolean }>;
	labels: Record<string, string>;
}

const PATH = "/pagbank/v1/settings/checkout";
const QUERY_KEY = ["checkout-settings"];

export const toSettings = ({
	person_types,
	groups,
}: CheckoutSettingsResponse): CheckoutSettings => ({
	person_types,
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
