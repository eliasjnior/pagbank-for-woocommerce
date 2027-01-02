/**
 * Custom hook for managing installments state and fetching.
 *
 * @package PagBank_WooCommerce
 */

import apiFetch from "@wordpress/api-fetch";
import { useCallback, useEffect, useState } from "react";
import { getClosestInstallments } from "@/shared/installments";
import { getUniqueParam } from "@/shared/unique-param";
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

// The forms of a new and of a saved card are different components, mounted one at a time.
let lastChosenInstallments = "1";

export const useInstallments = ({
	cartTotalInCents: billingTotal,
	cardBin,
	paymentToken,
}: UseInstallmentsOptions): UseInstallmentsReturn => {
	const cartTotalInCents = useCartTotal(billingTotal);
	// Not what is selected, which may be the closest plan of a lower total.
	const [chosenInstallments, setChosenInstallments] = useState(lastChosenInstallments);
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
					...getUniqueParam(),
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

	const setInstallments = useCallback((value: string) => {
		lastChosenInstallments = value;
		setChosenInstallments(value);
	}, []);

	const retryIfFailed = useCallback(() => {
		if (hasFailed) {
			setRetries((count) => count + 1);
		}
	}, [hasFailed]);

	const closestInstallments = getClosestInstallments(
		installmentPlans.map((plan) => plan.installments),
		Number(chosenInstallments),
	);

	return {
		// After a failure it keeps the choice, which the customer can still change to 1x.
		installments: hasFailed ? chosenInstallments : String(closestInstallments),
		setInstallments,
		installmentPlans,
		isLoading,
		isChoicePending: (isLoading || hasFailed) && chosenInstallments !== "1",
		retryIfFailed,
	};
};
