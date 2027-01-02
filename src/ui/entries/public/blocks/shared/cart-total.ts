/**
 * Total of the cart, read from WooCommerce's data store.
 *
 * WooCommerce hands payment methods the total of the previous render, so after a coupon
 * `billing.cartTotal` keeps the old one until something else changes on the page. Submitting the
 * checkout does change it, so an `onPaymentSetup` callback already gets the right one.
 *
 * @package PagBank_WooCommerce
 */

import { select, useSelect } from "@wordpress/data";

interface CartStore {
	getCartTotals?: () => { total_price: string };
}

const readTotal = (store: unknown, fallback: number): number => {
	const total = Number.parseInt((store as CartStore)?.getCartTotals?.().total_price ?? "", 10);

	return Number.isNaN(total) ? fallback : total;
};

/** The total right now, for event handlers. */
export const getCartTotal = (fallback: number): number =>
	readTotal(select("wc/store/cart"), fallback);

/** The total, rendering again when it changes. */
export const useCartTotal = (fallback: number): number =>
	useSelect((selectStore) => readTotal(selectStore("wc/store/cart"), fallback), [fallback]);
