/**
 * TanStack Query hooks for the Apple Pay certificates.
 *
 * @package PagBank_WooCommerce
 */

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import apiFetch from "@wordpress/api-fetch";
import type { Environment } from "../schemas/settings";

export type CertificateType = "processing" | "identity";

interface CertificateStatus {
	has_request: boolean;
	expires_at: string | null;
}

export interface ApplePaySetupStatus {
	is_connected: boolean;
	merchant_id: string | null;
	processing: CertificateStatus;
	identity: CertificateStatus;
	domain: string;
	domain_file: string | null;
	problems: string[];
}

const getPath = (environment: Environment) => `/pagbank/v1/apple-pay/${environment}`;
const getKey = (environment: Environment) => ["apple-pay-setup", environment];

export const useApplePaySetupQuery = (environment: Environment) =>
	useQuery({
		queryKey: getKey(environment),
		queryFn: () => apiFetch<ApplePaySetupStatus>({ path: getPath(environment) }),
	});

export const useApplePayRequest = (environment: Environment, type: CertificateType) => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: () =>
			apiFetch<{ csr: string }>({
				path: `${getPath(environment)}/request/${type}`,
				method: "POST",
			}),
		onSuccess: () => queryClient.invalidateQueries({ queryKey: getKey(environment) }),
	});
};

const toBase64 = async (file: File): Promise<string> =>
	btoa(String.fromCharCode(...new Uint8Array(await file.arrayBuffer())));

export const useApplePayUpload = (
	environment: Environment,
	target: `certificate/${CertificateType}` | "domain-file",
) => {
	const queryClient = useQueryClient();

	return useMutation({
		mutationFn: async (file: File) =>
			apiFetch<ApplePaySetupStatus>({
				path: `${getPath(environment)}/${target}`,
				method: "POST",
				data: { contents: await toBase64(file) },
			}),
		onSuccess: (status) => queryClient.setQueryData(getKey(environment), status),
	});
};

export const useApplePayDomainCheck = (environment: Environment) =>
	useMutation({
		mutationFn: () =>
			apiFetch<{ is_reachable: boolean }>({
				path: `${getPath(environment)}/domain-file/check`,
				method: "POST",
			}),
	});
