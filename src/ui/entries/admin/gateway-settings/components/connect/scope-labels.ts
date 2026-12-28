/**
 * Merchant-facing names for the PagBank OAuth scopes.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";

const getScopeLabels = (): Record<string, string> => ({
	"accounts.read": __("View account registration data", "pagbank-for-woocommerce"),
	"payments.read": __("View orders and charges", "pagbank-for-woocommerce"),
	"payments.create": __("Create orders and charges", "pagbank-for-woocommerce"),
	"payments.refund": __("Refund payments", "pagbank-for-woocommerce"),
	"payments.split.read": __("View split payments", "pagbank-for-woocommerce"),
	"checkout.create": __("Create Checkout PagBank pages", "pagbank-for-woocommerce"),
	"checkout.view": __("View Checkout PagBank pages", "pagbank-for-woocommerce"),
	"checkout.update": __("Update Checkout PagBank pages", "pagbank-for-woocommerce"),
});

/**
 * Get the name of a scope, or the scope itself when PagBank grants one we don't know.
 */
const getScopeLabel = (scope: string): string => getScopeLabels()[scope] ?? scope;

export interface ScopePermission {
	scope: string;
	label: string;
	granted: boolean;
}

/**
 * List the granted and the missing scopes together, in the order of the labels, with unknown ones last.
 */
export const getScopePermissions = (granted: string[], missing: string[]): ScopePermission[] => {
	const scopes = new Set([...granted, ...missing]);
	const known = Object.keys(getScopeLabels()).filter((scope) => scopes.has(scope));

	return [...new Set([...known, ...scopes])].map((scope) => ({
		scope,
		label: getScopeLabel(scope),
		granted: granted.includes(scope),
	}));
};
