import { execFileSync } from "node:child_process";
import { expect, type Page } from "@playwright/test";

export const MOCK_URL = `http://localhost:${process.env.PAGBANK_MOCK_PORT ?? 8082}`;
export const CUSTOMER_STATE = "logs/e2e-customer.json";
export const COMPANY_STATE = "logs/e2e-company.json";
export const ADMIN_STATE = "logs/e2e-admin.json";

/** PagBank's test cards (dev/pagbank-mock/src/cards.ts). */
export const CARDS = {
	approved: "4539620659922097",
	declined: "4929291898380766",
	frictionless: "4000000000002701",
	challenge: "5200000000001096",
	notAuthenticated: "4000000000002370",
};

export interface MockOrder {
	id: string;
	reference_id: string;
	customer: { name: string; email: string; tax_id: string };
	charges?: Array<{
		id: string;
		status: string;
		amount: { value: number; summary: { refunded: number } };
		payment_method: Record<string, unknown>;
	}>;
}

/** Runs PHP on the site. */
export const php = (code: string) =>
	execFileSync(
		"docker",
		["compose", "exec", "-T", "-u", "www-data", "wordpress", "wp", "eval", code],
		{ encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] },
	).trim();

export async function mock<T = unknown>(method: string, path: string, body?: unknown): Promise<T> {
	const response = await fetch(`${MOCK_URL}/__mock/${path}`, {
		method,
		headers: {
			"Content-Type": "application/json",
			Accept: "application/json",
			// php() blocks this process, which then reuses connections the mock already closed.
			Connection: "close",
		},
		body: body === undefined ? undefined : JSON.stringify(body),
	});

	expect(response.ok, `${method} ${path}: ${response.status}`).toBe(true);

	return (await response.json()) as T;
}

export const setGatewaySettings = (gateway: string, settings: Record<string, string>) =>
	php(
		`$k = 'woocommerce_${gateway}_settings'; update_option( $k, array_merge( (array) get_option( $k, array() ), json_decode( '${JSON.stringify(settings)}', true ) ) );`,
	);

/** A saved card hides the card form of the classic checkout. */
export const forgetSavedCards = () =>
	php(
		`foreach ( WC_Payment_Tokens::get_customer_tokens( get_user_by( 'login', 'customer' )->ID ) as $token ) { $token->delete(); }`,
	);

/** The plugin keeps each installment calculation for 15 minutes. */
export const forgetInstallments = () =>
	php(
		`global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%pagbank_cached_request_%'" ); wp_cache_flush();`,
	);

/** Runs the refunds the plugin scheduled for later, without waiting for their time. */
export const runRefundRetries = () =>
	php(
		`foreach ( as_get_scheduled_actions( array( 'hook' => 'pagbank_woocommerce_retry_charge_refund', 'status' => 'pending' ), 'ids' ) as $id ) { ActionScheduler::runner()->process_action( $id ); }`,
	);

/** What the merchant reads on the order. */
export const orderNotes = (id: number) =>
	php(
		`echo implode( PHP_EOL, wp_list_pluck( wc_get_order_notes( array( 'order_id' => ${id} ) ), 'content' ) );`,
	);

export const orderStatus = (id: number) => php(`echo wc_get_order( ${id} )->get_status();`);

export async function expectOrderStatus(id: number, status: string) {
	await expect.poll(() => orderStatus(id), { timeout: 20_000 }).toBe(status);
}

/** The PagBank order the mock created for a WooCommerce order. */
export async function mockOrder(id: number): Promise<MockOrder> {
	const orders = await mock<MockOrder[]>("GET", "orders");
	const order = orders.find(({ reference_id }) => reference_id.startsWith(`${id}:`));

	expect(order, `No PagBank order for order ${id}`).toBeDefined();

	return order as MockOrder;
}

export async function waitForOrder(page: Page): Promise<number> {
	await page.waitForURL(/order-received\/\d+/, { timeout: 20_000 });

	return Number(page.url().match(/order-received\/(\d+)/)?.[1]);
}

export type CheckoutKind = "blocks" | "classic";

export class Checkout {
	private readonly page: Page;
	private readonly kind: CheckoutKind;

	constructor(page: Page, kind: CheckoutKind) {
		this.page = page;
		this.kind = kind;
	}

	/** Opens the checkout with only these products in the cart. */
	async open(...skus: string[]) {
		const ids = php(
			`global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_sessions" ); delete_metadata( 'user', 0, '_woocommerce_persistent_cart_1', '', true ); echo implode( ',', array_map( 'wc_get_product_id_by_sku', explode( ',', '${skus}' ) ) );`,
		);

		for (const id of ids.split(",")) {
			await this.page.goto(`/?add-to-cart=${id}`);
		}

		await this.page.goto(this.kind === "blocks" ? "/checkout/" : "/legacy-checkout/");
	}

	async choose(gateway: string) {
		if (this.kind === "blocks") {
			await this.page.locator(`#radio-control-wc-payment-method-options-${gateway}`).check();
		} else {
			await this.settle();
			await this.page.locator(`label[for="payment_method_${gateway}"]`).click();
		}
	}

	async fillCard(gateway: "pagbank_credit_card" | "pagbank_debit_card", number: string) {
		const field = (blocks: string, classic: string) =>
			this.page.locator(
				this.kind === "blocks"
					? `[id^="pagbank-"][id$="-${blocks}"]:visible`
					: `#${gateway}-card-${classic}`,
			);

		await field("holder", "holder").fill("Cliente Teste");
		await field("number", "number").fill(number);
		await field("expiry", "expiry").fill("12/30");
		await field("cvc", "cvc").fill("123");
	}

	async submit() {
		if (this.kind === "blocks") {
			await this.page.locator(".wc-block-components-checkout-place-order-button").click();
		} else {
			await this.settle();
			await this.page.locator("#place_order").click();
		}
	}

	get error() {
		return this.page.locator(
			this.kind === "blocks"
				? ".wc-block-components-notice-banner.is-error"
				: ".woocommerce-error, .wc-block-components-notice-banner.is-error",
		);
	}

	/** The classic checkout replaces the payment box every time it recalculates the order. */
	private async settle() {
		await expect(this.page.locator(".blockUI.blockOverlay")).toHaveCount(0);
	}
}
