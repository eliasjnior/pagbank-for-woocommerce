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
		amount: { value: number; fees?: unknown; summary: { refunded: number } };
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

/** The tests read the texts of the source. An interrupted run leaves its backup, which has the real language. */
export const useEnglish = () =>
	php(
		`add_option( 'pagbank_dev_e2e_language', get_option( 'WPLANG', '' ), '', false ); update_option( 'WPLANG', '' );`,
	);

export const restoreLanguage = () =>
	php(
		`update_option( 'WPLANG', get_option( 'pagbank_dev_e2e_language', '' ) ); delete_option( 'pagbank_dev_e2e_language' );`,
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

/** Asks for the fees the plugin quotes after each payment, those of the earlier tests included. */
export const runFeeQuotes = () =>
	php(
		`foreach ( as_get_scheduled_actions( array( 'hook' => 'pagbank_woocommerce_quote_seller_fee', 'status' => 'pending', 'per_page' => -1 ), 'ids' ) as $id ) { ActionScheduler::runner()->process_action( $id ); }`,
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

			const row = this.page.locator(`label[for="payment_method_${gateway}"]`);

			// My Account hides the row of the only method.
			if (await row.isVisible()) {
				await row.click();
			} else {
				await expect(this.page.locator(`#payment_method_${gateway}`)).toBeChecked();
			}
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

/** The seeded coupon of 10%. */
export async function applyCoupon(page: Page, kind: CheckoutKind) {
	if (kind === "blocks") {
		await page.evaluate(() =>
			(
				window as unknown as {
					wp: {
						data: {
							dispatch: (store: string) => {
								applyCoupon: (code: string) => Promise<unknown>;
							};
						};
					};
				}
			).wp.data
				.dispatch("wc/store/cart")
				.applyCoupon("teste10"),
		);
		return;
	}

	await page.locator(".showcoupon").click();
	await page.locator("#coupon_code").fill("teste10");
	await page.locator('[name="apply_coupon"]').click();
	await expect(page.locator(".cart-discount")).toBeVisible();
}

/** Some orders save what was typed in the profiles the other specs use. */
const PROFILE_KEYS = "/^(_wc_)?(billing|shipping)/";
export const saveProfiles = () =>
	php(
		`$all = array(); foreach ( array( 'customer', 'company' ) as $login ) { $id = get_user_by( 'login', $login )->ID; foreach ( get_user_meta( $id ) as $key => $values ) { if ( preg_match( '${PROFILE_KEYS}', $key ) ) { $all[ $id ][ $key ] = maybe_unserialize( $values[0] ); } } } echo base64_encode( wp_json_encode( $all ) );`,
	);

export const restoreProfiles = (profiles: string) =>
	php(
		`foreach ( json_decode( base64_decode( '${profiles}' ), true ) as $id => $saved ) { foreach ( array_keys( get_user_meta( $id ) ) as $key ) { if ( preg_match( '${PROFILE_KEYS}', $key ) && ! isset( $saved[ $key ] ) ) { delete_user_meta( $id, $key ); } } foreach ( $saved as $key => $value ) { update_user_meta( $id, $key, wp_slash( $value ) ); } }`,
	);

/** Every visible billing field with this role, whichever plugin added it. */
export const billingField = (page: Page, role: string) =>
	page.locator(
		`:is(input, select):is([id^="billing"], [id^="woo_better"]):is([id$="${role}"], [id$="${role.replace("-", "_")}"]):visible`,
	);

/** Activates a plugin that adds Brazilian checkout fields, with every field on, or none (`off`). */
export const checkoutFields = (name: string) =>
	execFileSync("./scripts/checkout-fields.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

/** Blocks shows a complete address as a summary: the fields are behind its edit button. */
export async function editAddress(page: Page, kind: CheckoutKind) {
	if (kind === "classic") {
		return;
	}

	const edit = page.locator("#billing-fields .wc-block-components-address-card__edit");
	const form = page.locator("#billing-first_name");

	await expect(edit).toBeAttached();

	if ((await edit.getAttribute("aria-expanded")) === "false") {
		await edit.click();
	}

	await expect(form).toBeVisible();
}

export const SETTINGS_URL = "/wp-admin/admin.php?page=wc-settings&tab=pagbank";

/** What the settings screen says about who shows a field group on each checkout. */
export async function expectProviders(
	page: Page,
	group: string,
	providers: Record<CheckoutKind, string>,
) {
	if (!page.url().endsWith(SETTINGS_URL)) {
		await page.goto(SETTINGS_URL);
	}

	for (const [kind, text] of Object.entries(providers)) {
		await expect(
			page.locator(`.pagbank-field-group--${group} [data-checkout="${kind}"]`),
			`${group} on ${kind}`,
		).toContainText(text);
	}
}

/** Changes the country of the billing address, which decides the fields of the form. */
export async function setCountry(page: Page, kind: CheckoutKind, country: string) {
	const id = kind === "blocks" ? "#billing-country" : "#billing_country";

	// The classic select sits behind the one drawn by SelectWoo.
	await page.locator(id).selectOption(country, { force: true });
}

/** The settings of the checkout fields, or the defaults of a store that never saved them. */
export const setCheckoutFields = (settings?: {
	person_types?: "both" | "individual" | "company";
	company_field?: "person_type" | "optional" | "required";
	number_shortcut?: boolean;
	postcode_lookup?: boolean;
	address_after_postcode?: boolean;
	phone_country?: boolean;
	masks?: Record<string, boolean>;
	groups?: Record<string, { enabled?: boolean; required?: boolean }>;
	labels?: Record<string, string>;
}) =>
	php(
		settings
			? `update_option( 'woocommerce_pagbank_checkout_fields', json_decode( base64_decode( '${Buffer.from(JSON.stringify(settings)).toString("base64")}' ), true ) );`
			: `delete_option( 'woocommerce_pagbank_checkout_fields' );`,
	);

export const orderMeta = (id: number, key: string) =>
	php(`echo wc_get_order( ${id} )->get_meta( '${key}' );`);

/** What the checkout asks for, by the billing key of WooCommerce or of our meta. */
export const COMPLETE_BILLING = {
	first_name: "Ana",
	last_name: "Souza",
	email: "ana@example.com",
	phone: "11987654321",
	address_1: "Rua Augusta",
	city: "São Paulo",
	state: "SP",
	postcode: "01310-100",
	country: "BR",
	cpf: "52998224725",
	number: "10",
	neighborhood: "Sé",
};

interface NewOrder {
	/** Billing data, or none of it. */
	billing?: Partial<Record<keyof typeof COMPLETE_BILLING | "cnpj", string>>;
	customer?: boolean;
	sku?: string;
	/** Runs before the totals, with the order in `$o`. */
	setup?: string;
}

/** An order the store created by hand, and the link it sends to the customer. */
export function createOrder({
	billing = COMPLETE_BILLING,
	customer = false,
	sku = "test-50",
	setup = "",
}: NewOrder = {}) {
	const data = Buffer.from(JSON.stringify({ billing, customer, sku })).toString("base64");
	const [id, url] = php(`
		$d = json_decode( base64_decode( '${data}' ), true );
		$o = wc_create_order( array( 'customer_id' => $d['customer'] ? get_user_by( 'login', 'customer' )->ID : 0, 'created_via' => 'admin' ) );
		if ( $d['sku'] ) {
			$o->add_product( wc_get_product( wc_get_product_id_by_sku( $d['sku'] ) ) );
		}
		foreach ( $d['billing'] as $key => $value ) {
			if ( is_callable( array( $o, "set_billing_$key" ) ) ) {
				$o->{ "set_billing_$key" }( $value );
			} else {
				$o->update_meta_data( "_billing_$key", $value );
			}
		}
		${setup}
		$o->calculate_totals( false );
		$o->save();
		echo $o->get_id(), ' ', $o->get_checkout_payment_url();
	`).split(" ");

	return { id: Number(id), url };
}
