/**
 * TanStack Query hooks for the payment method access links.
 *
 * @package PagBank_WooCommerce
 */

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import apiFetch from "@wordpress/api-fetch";
import type { AccessLink, GatewayId } from "../schemas/settings";

const QUERY_KEY = ["access-links"] as const;
const PATH = "/pagbank/v1/access-links";

export interface AccessLinkInput {
	id?: string;
	title: string;
	description: string;
	gateways: GatewayId[];
	// Omitted on update to keep the current expiration; 0 never expires.
	expires_in_days?: number;
}

export const useAccessLinksQuery = (enabled: boolean) =>
	useQuery({
		queryKey: QUERY_KEY,
		queryFn: () => apiFetch<AccessLink[]>({ path: PATH }),
		enabled,
	});

export const useSaveAccessLink = () => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: ({ id, ...data }: AccessLinkInput) =>
			apiFetch<AccessLink>({
				path: id ? `${PATH}/${id}` : PATH,
				method: id ? "PUT" : "POST",
				data,
			}),
		onSuccess: () => queryClient.invalidateQueries({ queryKey: QUERY_KEY }),
	});
};

export const useDeleteAccessLink = () => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: (id: string) => apiFetch({ path: `${PATH}/${id}`, method: "DELETE" }),
		onSuccess: () => queryClient.invalidateQueries({ queryKey: QUERY_KEY }),
	});
};
