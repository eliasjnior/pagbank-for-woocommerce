/**
 * Validity of an access link, as text.
 *
 * @package PagBank_WooCommerce
 */

import { __, sprintf } from "@wordpress/i18n";

export const formatExpiration = (expiresAt: string | null): string =>
	expiresAt
		? sprintf(
				/* translators: %s: date and time. */
				__("Valid until %s", "pagbank-for-woocommerce"),
				new Date(expiresAt).toLocaleString(document.documentElement.lang || undefined, {
					dateStyle: "short",
					timeStyle: "short",
				}),
			)
		: __("No expiration", "pagbank-for-woocommerce");
