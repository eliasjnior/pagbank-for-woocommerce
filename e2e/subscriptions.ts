import { existsSync } from "node:fs";
import { expect, type Page } from "@playwright/test";
import { CARDS, Checkout, type CheckoutKind, mock, php, waitForOrder } from "./helpers.ts";

export const GATEWAY = "pagbank_credit_card";

/** The plugin is paid, so it is only there for who has a copy in private-plugins/. */
export const installed = existsSync("wp/wp-content/plugins/woocommerce-subscriptions");

if (!installed && process.env.PAGBANK_REQUIRE_SUBSCRIPTIONS === "1") {
	throw new Error("WooCommerce Subscriptions is not installed: these tests cannot be skipped");
}

/** Another subscription of the customer changes the form that changes the card. */
export function removeSubscriptions() {
	php(
		`foreach ( wcs_get_users_subscriptions( get_user_by( 'login', 'customer' )->ID ) as $s ) { $s->delete( true ); }`,
	);
}

interface CardRequest {
	reference_id: string;
	customer: { tax_id: string };
	charges: Array<{
		amount: { value: number };
		recurring?: { type: string };
		payment_method: { installments?: number; card: { id?: string; encrypted?: string } };
	}>;
}

/** The orders the plugin asked for, the newest first. */
export async function requestedOrders() {
	const log = await mock<Array<{ method: string; path: string; request: CardRequest }>>(
		"GET",
		"log",
	);

	return log
		.filter(({ method, path }) => method === "POST" && path.endsWith("/orders"))
		.map(({ request }) => request);
}

/** The charges the plugin asked for, the newest first. */
export const requestedCharges = async () =>
	(await requestedOrders()).map(({ charges }) => charges[0]);

export const subscriptionOf = (orderId: number) =>
	Number(php(`echo array_key_first( wcs_get_subscriptions_for_order( ${orderId} ) );`));

export const expectSubscriptionStatus = (id: number, status: string) =>
	expect
		.poll(() => php(`echo wcs_get_subscription( ${id} )->get_status();`), { timeout: 20_000 })
		.toBe(status);

/** PagBank's id and last digits of the card that pays the renewals. */
export const cardOf = (id: number) => {
	const [card, last4] = php(
		`$t = WC_Payment_Tokens::get( wcs_get_subscription( ${id} )->get_meta( '_pagbank_payment_token_id' ) ); echo $t->get_token(), ' ', $t->get_last4();`,
	).split(" ");

	return { card, last4 };
};

/** Does what the cron does on the day of the renewal, and returns the renewal order. */
export const renew = (id: number) =>
	Number(
		php(
			`do_action( 'woocommerce_scheduled_subscription_payment', ${id} ); echo max( wcs_get_subscription( ${id} )->get_related_orders( 'ids', 'renewal' ) );`,
		),
	);

export async function subscribe(
	page: Page,
	sku: string | string[] = "test-sub",
	kind: CheckoutKind = "blocks",
) {
	const checkout = new Checkout(page, kind);

	await checkout.open(...[sku].flat());
	await checkout.choose(GATEWAY);
	await checkout.fillCard(GATEWAY, CARDS.approved);
	await checkout.submit();

	const order = await waitForOrder(page);

	return { order, subscription: subscriptionOf(order) };
}
