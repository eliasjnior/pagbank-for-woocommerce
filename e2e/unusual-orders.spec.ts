import { expect, type Page, test } from "@playwright/test";
import {
	CUSTOMER_STATE,
	expectOrderStatus,
	mock,
	mockOrder,
	orderNotes,
	orderStatus,
	php,
	waitForOrder,
} from "./helpers.ts";

test.use({ storageState: CUSTOMER_STATE });

test.beforeEach(async () => {
	await mock("POST", "reset");
});

const ITEM = "Caneca ☕ «Edição» 100% “top” d'água & cia";

const DEFAULTS = {
	item: ITEM,
	street: "Rua São João",
	email: "customer@example.com",
	subtotal: 99.99,
	total: 89.99,
	shipping: 0,
};

/** An order waiting for payment, as a store creates by hand, and the page where it is paid. */
function createOrder(change: Partial<typeof DEFAULTS> = {}) {
	const data = Buffer.from(JSON.stringify({ ...DEFAULTS, ...change })).toString("base64");
	const [id, url] = php(`
		$d = json_decode( base64_decode( '${data}' ), true );
		$o = wc_create_order( array( 'customer_id' => get_user_by( 'login', 'customer' )->ID ) );
		$i = new WC_Order_Item_Product();
		$i->set_name( $d['item'] );
		$i->set_product_id( wc_get_product_id_by_sku( 'test-50' ) );
		$i->set_quantity( 3 );
		$i->set_subtotal( $d['subtotal'] );
		$i->set_total( $d['total'] );
		$o->add_item( $i );
		$s = new WC_Order_Item_Shipping();
		$s->set_total( $d['shipping'] );
		$o->add_item( $s );
		$a = array( 'first_name' => 'José  D’Ávila', 'last_name' => 'Müller 2º 🔥', 'address_1' => $d['street'], 'city' => 'São Tomé', 'state' => 'SP', 'postcode' => '01310-100', 'country' => 'BR', 'email' => $d['email'] );
		$o->set_address( $a, 'billing' );
		$o->set_address( $a, 'shipping' );
		foreach ( array( 'number' => 'S/N — fundos', 'neighborhood' => 'Sé', 'cpf' => '52998224725', 'persontype' => '1' ) as $k => $v ) {
			$o->update_meta_data( "_billing_$k", $v );
		}
		$o->set_shipping_total( $d['shipping'] );
		$o->set_total( $d['total'] + $d['shipping'] );
		$o->save();
		echo $o->get_id(), ' ', $o->get_checkout_payment_url();
	`).split(" ");

	return { id: Number(id), url };
}

async function pay(page: Page, url: string, gateway: string) {
	await page.goto(url);
	await page.locator(`label[for="payment_method_${gateway}"]`).click();
	await page.locator("#place_order").click();
}

for (const gateway of ["pagbank_pix", "pagbank_boleto"]) {
	test(`${gateway} charges the discounted total and keeps the texts`, async ({ page }) => {
		const { id, url } = createOrder();

		await pay(page, url, gateway);
		expect(await waitForOrder(page)).toBe(id);

		const { charges, customer, items } = (await mockOrder(id)) as Awaited<
			ReturnType<typeof mockOrder>
		> & { items: Array<{ name: string; quantity: number; unit_amount: number }> };

		expect(charges?.[0].amount.value).toBe(8_999);
		expect(customer.name).toBe("José D'Ávila Müller º");
		expect(items).toEqual([{ name: ITEM, quantity: 3, unit_amount: 3_333 }]);
		await expectOrderStatus(id, "on-hold");
	});
}

test("Checkout PagBank asks for the discounted total", async ({ page }) => {
	const { url } = createOrder();

	await pay(page, url, "pagbank_checkout");
	await page.waitForURL(/\/pagamento\?code=CHEC_/);
	await expect(page.getByText(/89,99/)).toBeVisible();
});

test("Checkout PagBank accepts a long product name with tags", async ({ page }) => {
	const { url } = createOrder({ item: `Camisa <b>azul</b> ${"ã".repeat(120)}` });

	await pay(page, url, "pagbank_checkout");
	await page.waitForURL(/\/pagamento\?code=CHEC_/);
	await expect(page.getByText(/89,99/)).toBeVisible();
});

test("boleto accepts a tagged e-mail and a long street", async ({ page }) => {
	const { id, url } = createOrder({ email: "Cliente+Loja@example.com", street: "ã".repeat(150) });

	await pay(page, url, "pagbank_boleto");
	expect(await waitForOrder(page)).toBe(id);

	const { charges, customer } = await mockOrder(id);

	expect(customer.email).toBe("cliente+loja@example.com");
	expect(charges?.[0].payment_method).toMatchObject({
		boleto: {
			holder: { email: "cliente@example.com", address: { street: "ã".repeat(100) } },
		},
	});
});

for (const [name, amounts] of [
	["free products", { subtotal: 0, total: 0, shipping: 15.5 }],
	["a coupon of 100%", { subtotal: 99.99, total: 0, shipping: 15.5 }],
] as const) {
	for (const gateway of ["pagbank_pix", "pagbank_boleto"]) {
		test(`${gateway} charges only the shipping with ${name}`, async ({ page }) => {
			const { id, url } = createOrder(amounts);

			await pay(page, url, gateway);
			expect(await waitForOrder(page)).toBe(id);
			expect((await mockOrder(id)).charges?.[0].amount.value).toBe(1_550);
		});
	}

	test(`Checkout PagBank charges only the shipping with ${name}`, async ({ page }) => {
		const { url } = createOrder(amounts);

		await pay(page, url, "pagbank_checkout");
		await page.waitForURL(/\/pagamento\?code=CHEC_/);
		await expect(page.getByText(/15,50/).first()).toBeVisible();
	});
}

test("a product name PagBank's firewall blocks shows an error and charges nothing", async ({
	page,
}) => {
	const { id, url } = createOrder({ item: "SQL: drop table na prática" });

	await pay(page, url, "pagbank_pix");
	await expect(page.locator(".woocommerce-error, .is-error").first()).toBeVisible();
	expect(await mock("GET", "orders")).toEqual([]);
	expect(orderStatus(id)).toBe("pending");
	expect(orderNotes(id)).toMatch(/security filter|filtro de segurança/);
});

test("the order tells the merchant what PagBank refused", async ({ page }) => {
	const { id, url } = createOrder({ item: "Caneca" });

	await mock("POST", "faults/invalid-tax-id");
	await pay(page, url, "pagbank_pix");
	await expect(page.locator(".woocommerce-error, .is-error").first()).toBeVisible();
	expect(orderNotes(id)).toMatch(/customer: CPF or CNPJ|do cliente: CPF ou CNPJ/);
});
