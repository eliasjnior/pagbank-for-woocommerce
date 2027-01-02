/** Accounts offered on the authorization page; the vendors match scripts/marketplace/seed.php. */
export const ACCOUNTS = [
	{ id: "ACCO_00000000-0000-0000-0000-000000000100", name: "Store" },
	{ id: "ACCO_00000000-0000-0000-0000-000000000001", name: "Vendor 1" },
	{ id: "ACCO_00000000-0000-0000-0000-000000000002", name: "Vendor 2" },
	{ id: "ACCO_00000000-0000-0000-0000-000000000003", name: "Vendor 3" },
];

export const MAIN_ACCOUNT = ACCOUNTS[0];

/** Applications the plugin offers, one per environment. */
export const APPLICATIONS = {
	sandbox: "fa1553af-5f0c-4ff2-92c3-a0dd8984b6a1",
	production: "31241905-5426-4f88-a140-4416a2cab404",
};

export const SCOPES =
	"payments.read payments.create payments.refund payments.split.read checkout.create checkout.view checkout.update";
