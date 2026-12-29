/**
 * Which installments to select when the plans are calculated again.
 *
 * @package PagBank_WooCommerce
 */

/**
 * The number of installments chosen by the customer or, when it is not offered, the closest one.
 *
 * Between two equally close, the smaller one, which never adds interest.
 */
export const getClosestInstallments = (offered: number[], chosen: number): number =>
	offered.reduce((closest, installments) => {
		const difference = Math.abs(installments - chosen) - Math.abs(closest - chosen);

		return difference < 0 || (difference === 0 && installments < closest)
			? installments
			: closest;
	}, offered[0] ?? 1);
