/**
 * Custom hook for managing installments state and fetching.
 *
 * @package PagBank_WooCommerce
 */

import apiFetch from "@wordpress/api-fetch";
import { useSelect } from "@wordpress/data";
import { useEffect, useState } from "react";
import { calculateFixedInstallmentPlans, type InstallmentPlan } from "../../shared";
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
	/** Whether the customer chose a plan that is still being recalculated, so it cannot be charged yet. */
	isChoicePending: boolean;
}

interface CartStore {
	getCartTotals?: () => { total_price: string };
}

/** The total WooCommerce hands to payment methods is the one of the previous render, so a coupon only reaches it later. */
const useCartTotal = (fallback: number): number =>
	useSelect(
		(select) => {
			const store = select("wc/store/cart") as CartStore | undefined;
			const total = Number.parseInt(store?.getCartTotals?.().total_price ?? "", 10);

			return Number.isNaN(total) ? fallback : total;
		},
		[fallback],
	);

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

	// Fetch dynamic installments when BIN is complete or for saved card
	useEffect(() => {
		if (!settings.transfer_of_interest_enabled) {
			return;
		}

		// The previous plans belong to another total or card.
		setInstallmentPlans([]);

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

				if (isCurrent && data.success && data.data) {
					setInstallmentPlans(data.data);
				}
			} catch {
				console.error("Failed to fetch installments");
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
	}, [cartTotalInCents, cardBin, paymentToken]);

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

	// Without a matching option the select shows the first plan, so that is the one to charge.
	const isOffered = installmentPlans.some(
		(plan) => String(plan.installments) === chosenInstallments,
	);

	return {
		installments: isOffered ? chosenInstallments : "1",
		setInstallments,
		installmentPlans,
		isLoading,
		isChoicePending: isLoading && chosenInstallments !== "1",
	};
};
