/**
 * What the mock assumes about PagBank and where each assumption comes from.
 *
 * `production` and `sandbox`: seen in a real response there. `docs`: written in the documentation. `plugin`: the plugin
 * requires it, although the docs disagree or say nothing. `assumed`: a guess to confirm.
 */
export type Source = "production" | "sandbox" | "docs" | "plugin" | "assumed";

interface Fact {
	source: Source;
	note: string;
}

/** Success statuses. */
export const STATUS = {
	order: 201,
	checkout: 201,
	cancel: 201,
	publicKey: 200,
	threedsSession: 201,
	token: 200,
	refresh: 201,
	revoke: 200,
} as const;

export const CONTRACT: Record<string, Fact> = {
	"POST /orders": { source: "sandbox", note: "201; reads add summary.incremented" },
	"POST /orders declined card": {
		source: "sandbox",
		note: "201 with charge status DECLINED, code 10002 and raw_data.reason_code 70",
	},
	"POST /orders buyer interest": {
		source: "production",
		note: "amount.fees.buyer.interest comes back on the charge and on reads, with the installments that have interest; paid and declined charges alike, in the sandbox too; without interest there is no amount.fees, and no charge ever showed the fee of the seller. PagBank keeps the interest: the statement of a R$ 74.47 charge, R$ 14.47 of it interest, showed R$ 60.00 gross and R$ 3.03 of fees, what the fee calculator quotes for the seller",
	},
	"Refused buyer interest": {
		source: "assumed",
		note: "a total that is the whole amount, or more installments than the charge has",
	},
	"POST /orders Pix charge": {
		source: "sandbox",
		note: "charge.qr_code.text and links QRCODE.PNG / QRCODE.BASE64",
	},
	"POST /orders boleto charge": {
		source: "sandbox",
		note: "payment_method.boleto.barcode, links[0] PDF, links[1] PNG",
	},
	"POST /orders Pay with PagBank": {
		source: "sandbox",
		note: "qr_codes[] or deep_links[].url and no charge; the charge type once paid is assumed",
	},
	"POST /orders splits": {
		source: "sandbox",
		note: "account.id + amount.value; the store pays the fees of the whole charge and must keep at least that much",
	},
	"Split receiver limit": {
		source: "assumed",
		note: "unlimited; the sandbox took the store and four vendors, the docs list invalid_max_receivers",
	},
	"SPLIT link position": {
		source: "sandbox",
		note: "found by rel: the last link of a card or boleto, before the QR codes of a Pix",
	},
	"GET /splits/{id}": {
		source: "sandbox",
		note: "receivers[] with account.id, amount.value and type PRIMARY or SECONDARY; the docs keep it for up to 36 months",
	},
	"Validation errors": {
		source: "sandbox",
		note: "code, description and parameter_name, without the error key",
	},
	"Charge reference_id": {
		source: "sandbox",
		note: "repeats the one of the request; on the charges of Checkout PagBank it is assumed, and the docs show another than the order's",
	},
	"401 body": { source: "sandbox", note: "error_messages with code UNAUTHORIZED" },
	"GET /charges/{id}": {
		source: "sandbox",
		note: "empty 400 in the sandbox, copied while the setting is on",
	},
	"POST /charges/{id}/cancel": {
		source: "production",
		note: "201; refused (40008) for about 40 s after the payment or another refund, and a key is used up even then (40005); also 40008 while the balance does not cover the refund and the fees of earlier ones; an empty 400 in the sandbox",
	},
	"POST /charges/{id}/cancel splits": {
		source: "docs",
		note: "FIXED receivers that add up to the refund; without them every receiver pays in proportion, which is refused after a refund that named them. A refund with a single receiver, and the errors, are assumed",
	},
	"GET /charges/fees/calculate": {
		source: "production",
		note: "installment_plans keyed by brand, R$ 5.00 minimum per installment; rates are one account's; an empty 400 in the sandbox",
	},
	"GET /charges/fees/calculate show_seller_fees": {
		source: "production",
		note: "amount.fees.seller.total, in each plan of a credit card and directly in pix and boleto; debit cards answer an empty payment_methods; it falls as the buyer pays more of the installments; rates are one account's; an empty 400 in the sandbox",
	},
	"POST /checkouts": {
		source: "sandbox",
		note: "201 (the docs say 200), and 401 for a token without Bearer",
	},
	"GET /checkouts/{id} orders": {
		source: "production",
		note: "orders[] with the id of each payment, missing before the first one; the checkout stays ACTIVE once paid, and a Pix made on the page is valid for 24 hours",
	},
	"Interest on the charges of Checkout PagBank": {
		source: "production",
		note: "installments and fees.buyer.interest, as on the charges of the card form; the plans the page of the mock offers are made up",
	},
	"POST /public-keys": { source: "sandbox", note: "200; the docs say 201" },
	"POST /checkout-sdk/sessions": { source: "sandbox", note: "201; the docs say 200" },
	"Card not authenticated by 3DS": {
		source: "sandbox",
		note: "debit declined (20017), credit paid; production declined both with 10000",
	},
	"Text limits and firewall": {
		source: "sandbox",
		note: "names, streets, e-mails and amounts of the unusual-orders scenario",
	},
	"3DS authentications": {
		source: "sandbox",
		note: "every path but CHANGE_PAYMENT_METHOD, which no test card gives and is assumed",
	},
	"Wallet charge": {
		source: "docs",
		note: "type CREDIT_CARD and card.wallet.type, without the key; assumed to be in the reads and webhooks too",
	},
	"3DS of a stored card": {
		source: "plugin",
		note: "by paymentMethod.card.id; tried by hand in the sandbox, never captured",
	},
	"Card stored twice": {
		source: "plugin",
		note: "keeps its id, which is how the plugin avoids saving a card again",
	},
	"OAuth token": { source: "docs", note: "fields; the error body is assumed" },
	"Idempotent replay": {
		source: "sandbox",
		note: "same key and body repeats the order; another body is 409 / IDEMPOTENCY_CONFLICT",
	},
	"Address by postal code": {
		source: "production",
		note: "ViaCEP answers 200 with erro when it does not know the code, BrasilAPI 404",
	},
	Webhooks: {
		source: "sandbox",
		note: "the order, about 2 s after every status of a charge, WAITING included",
	},
};
