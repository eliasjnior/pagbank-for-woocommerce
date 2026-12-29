/**
 * Custom hook for managing installments state and fetching.
 *
 * @package PagBank_WooCommerce
 */

import apiFetch from "@wordpress/api-fetch";
import { useCallback, useEffect, useState } from "react";
import { calculateFixedInstallmentPlans, type InstallmentPlan } from "../../shared";
import { useCartTotal } from "../../shared/cart-total";
import { settings } from "../settings";

interface UseInstallmentsOptions {
	cartTotalInCents: number;
	cardBin?: string;
	paymentToken?: string;
}

interface UseInstallmentsReturn {
	installments: string;
	setInstallments: (value: string) => void;
	installmentPlans: InstallmentPlan[];
	isLoading: boolean;
	/** Whether the customer chose a plan that was not recalculated yet, so it cannot be charged. */
	isChoicePending: boolean;
	/** Asks for the plans again if the last attempt failed. */
	retryIfFailed: () => void;
}

export const useInstallments = ({
	cartTotalInCents: billingTotal,
	cardBin,
	paymentToken,
}: UseInstallmentsOptions): UseInstallmentsReturn => {
	const cartTotalInCents = useCartTotal(billingTotal);
	const [chosenInstallments, setInstallments] = useState("1");
	const [installmentPlans, setInstallmentPlans] = useState<InstallmentPlan[]>(
		settings.installments_plan,
	);
	const [isLoading, setIsLoading] = useState(false);
	const [hasFailed, setHasFailed] = useState(false);
	const [retries, setRetries] = useState(0);

	// Fetch dynamic installments when BIN is complete or for saved card
	// biome-ignore lint/correctness/useExhaustiveDependencies: a retry repeats the same request.
	useEffect(() => {
		if (!settings.transfer_of_interest_enabled) {
			return;
		}

		// The previous plans belong to another total or card.
		setInstallmentPlans([]);
		setHasFailed(false);

		if (!paymentToken && cardBin?.length !== 6) {
			setIsLoading(false);
			return;
		}

		let isCurrent = true;

		const fetchInstallments = async () => {
			setIsLoading(true);

			try {
				const params = new URLSearchParams({
					nonce: settings.nonce,
					amount: String(cartTotalInCents / 100),
				});

				if (paymentToken) {
					params.set("payment_token", paymentToken);
				} else if (cardBin) {
					params.set("card_bin", cardBin);
				}

				const data = await apiFetch<{ success: boolean; data: InstallmentPlan[] }>({
					url: `${settings.api_installments_url}?${params}`,
				});

				if (!data.success || !data.data?.length) {
					throw new Error("No installment plans");
				}

				if (isCurrent) {
					setInstallmentPlans(data.data);
				}
			} catch {
				if (isCurrent) {
					console.error("Failed to fetch installments");
					setHasFailed(true);
				}
			} finally {
				if (isCurrent) {
					setIsLoading(false);
				}
			}
		};

		fetchInstallments();

		return () => {
			isCurrent = false;
		};
	}, [cartTotalInCents, cardBin, paymentToken, retries]);

	// Recalculate fixed installments when cart total changes
	useEffect(() => {
		if (settings.installments_enabled && !settings.transfer_of_interest_enabled) {
			const plans = calculateFixedInstallmentPlans(
				cartTotalInCents,
				settings.maximum_installments,
			);
			setInstallmentPlans(plans);
		}
	}, [cartTotalInCents]);

	const retryIfFailed = useCallback(() => {
		if (hasFailed) {
			setRetries((count) => count + 1);
		}
	}, [hasFailed]);

	// Without a matching option the select shows the first plan, so that is the one to charge.
	// After a failure it keeps the choice, which the customer can still change to 1x.
	const isOffered = installmentPlans.some(
		(plan) => String(plan.installments) === chosenInstallments,
	);

	return {
		installments: isOffered || hasFailed ? chosenInstallments : "1",
		setInstallments,
		installmentPlans,
		isLoading,
		isChoicePending: (isLoading || hasFailed) && chosenInstallments !== "1",
		retryIfFailed,
	};
};
