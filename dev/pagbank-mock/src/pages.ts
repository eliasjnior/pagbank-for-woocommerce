import { html, raw } from "hono/html";
import { ACCOUNTS } from "./accounts.ts";
import { TEST_CARDS } from "./cards.ts";
import { CONTRACT } from "./contract.ts";
import type { Checkout, Order, State } from "./store.ts";

const STYLE = raw(`<style>
:root{color-scheme:light dark;font:15px/1.5 system-ui,sans-serif}
body{margin:0 auto;max-width:1100px;padding:24px}
main.narrow{max-width:420px;margin:10vh auto}
h1{font-size:1.4rem}h2{font-size:1.05rem;margin-top:2rem}
table{border-collapse:collapse;width:100%}
th,td{text-align:left;padding:6px 8px;border-bottom:1px solid color-mix(in srgb,currentColor 18%,transparent);vertical-align:top}
form{display:inline}button,select,input{font:inherit;padding:4px 10px}
code,pre{font:13px/1.45 ui-monospace,monospace}pre{overflow:auto;max-height:320px;margin:4px 0}
.row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.scroll{overflow-x:auto}
.stack{display:grid;gap:12px}
</style>`);

const money = (cents: number) =>
	new Intl.NumberFormat("pt-BR", { style: "currency", currency: "BRL" }).format(cents / 100);

const page = (title: string, body: unknown) =>
	html`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>${title}</title>${STYLE}</head><body>${body}</body></html>`;

const button = (action: string, label: string) =>
	html`<form method="post" action="${action}"><button>${label}</button></form>`;

const json = (value: unknown) => JSON.stringify(value, null, 2) ?? "";

function orderRow(order: Order) {
	const [charge] = order.charges ?? [];
	const [source] = (order.qr_codes ?? order.deep_links ?? []) as Array<{
		amount: { value: number };
	}>;
	const status = charge?.status ?? "NO CHARGE";
	const base = `/__mock/orders/${order.id}`;
	const isOpen = ["WAITING", "IN_ANALYSIS", "NO CHARGE"].includes(status);

	return html`<tr data-order="${order.id}">
		<td><details><summary><code>${order.reference_id.split(":")[0]}</code></summary><pre>${json(order)}</pre></details></td>
		<td>${charge?.payment_method.type ?? "PAGBANK"}</td>
		<td>${money(charge?.amount.value ?? source?.amount.value ?? 0)}</td>
		<td>${status}${charge?.amount.summary.refunded ? html` (refunded ${money(charge.amount.summary.refunded)})` : ""}</td>
		<td class="row">
			${isOpen ? button(`${base}/paid`, "Pay") : ""}
			${isOpen && charge ? button(`${base}/declined`, "Decline") : ""}
			${isOpen && charge ? button(`${base}/canceled`, "Cancel") : ""}
			${status === "PAID" ? button(`${base}/refund`, "Refund") : ""}
			${charge ? button(`${base}/webhook`, "Resend webhook") : ""}
		</td>
	</tr>`;
}

export function dashboardPage(state: State, presets: Record<string, { label?: string }>) {
	const { settings } = state;
	const orders = Object.values(state.orders).reverse().slice(0, 50);
	const toggle = (name: "simulator" | "webhooks" | "charge_lookup_fails", label: string) =>
		html`<label><input type="checkbox" name="${name}" ${settings[name] ? raw("checked") : ""}> ${label}</label>`;
	const threeds = [
		"card",
		"frictionless",
		"challenge",
		"not_authenticated",
		"not_supported",
		"change_payment_method",
	];

	return page(
		"PagBank mock",
		html`<h1>PagBank mock</h1>
		<div class="row"><a href="/">Refresh</a>${button("/__mock/reset", "Clear all data")}</div>

		<h2>Orders</h2>
		<div class="scroll"><table><thead><tr><th>Store order</th><th>Method</th><th>Amount</th><th>Status</th><th></th></tr></thead>
		<tbody>${orders.length ? orders.map(orderRow) : html`<tr><td colspan="5">No orders yet. Buy something in the store.</td></tr>`}</tbody></table></div>

		<h2>Fail the next request</h2>
		<div class="row">${Object.entries(presets).map(([key, { label }]) => button(`/__mock/faults/${key}`, label ?? key))}</div>
		${state.faults.length ? html`<p>Waiting: ${state.faults.map(({ label }) => label).join(", ")} ${button("/__mock/faults/clear", "Clear")}</p>` : ""}

		<h2>Settings</h2>
		<form method="post" action="/__mock/settings" class="row">
			${toggle("webhooks", "Send webhooks")}
			${toggle("simulator", "Pix and boleto follow the amount simulator")}
			${toggle("charge_lookup_fails", "GET /charges/{id} fails, as in the sandbox")}
			<label>3DS <select name="threeds">${threeds.map((value) => html`<option ${value === settings.threeds ? raw("selected") : ""}>${value}</option>`)}</select></label>
			<label>Max split receivers (0: no limit) <input type="number" min="0" name="max_split_receivers" value="${settings.max_split_receivers}" style="width:5em"></label>
			<button>Save</button>
		</form>

		<h2>Test cards</h2>
		<p>Expiry 12/30, CVV 123 (Amex 1234). Any other valid number is approved, without 3DS.</p>
		<div class="scroll"><table><tbody>${TEST_CARDS.map((card) => html`<tr><td><code>${card.number}</code></td><td>${card.brand}</td><td>${card.approved ? "approved" : "declined"}</td><td>3DS ${card.threeds}${card.declinedAmount ? `, declined at R$ ${(card.declinedAmount / 100).toFixed(2)}` : ""}</td></tr>`)}</tbody></table></div>

		<h2>Requests</h2>
		${state.log
			.slice(0, 50)
			.map(
				(entry) =>
					html`<details><summary><code>${entry.at.slice(11, 19)} ${entry.kind === "webhook" ? "webhook " : ""}${entry.method} ${entry.path} ${entry.status || "failed"}</code></summary><pre>${json(entry.request)}</pre><pre>${typeof entry.response === "string" ? entry.response : json(entry.response)}</pre></details>`,
			)}

		<h2>What is known about each response</h2>
		<div class="scroll"><table><tbody>${Object.entries(CONTRACT).map(([what, { source, note }]) => html`<tr><td>${what}</td><td>${source}</td><td>${note}</td></tr>`)}</tbody></table></div>`,
	);
}

export const authorizePage = (query: Record<string, string>) =>
	page(
		"Authorize application",
		html`<main class="narrow"><h1>Authorize the store</h1>
		<p>Mock of the PagBank Connect page. Scopes: <code>${query.scope}</code></p>
		<form method="post" class="stack">
			<label>Account <select name="account">${ACCOUNTS.map(({ id, name }) => html`<option value="${id}">${name}</option>`)}</select></label>
			<button name="decision" value="allow">Authorize</button>
			<button name="decision" value="deny">Deny</button>
		</form></main>`,
	);

/** Installments of the hosted page, all but the first with interest. */
export const PAGE_INSTALLMENTS = [1, 6, 12];

export const checkoutPage = (checkout: Checkout) =>
	page(
		"Checkout PagBank",
		html`<main class="narrow"><h1>Checkout PagBank (mock)</h1>
		<p>Total: <strong>${money(checkout.total)}</strong></p>
		${
			checkout.status === "ACTIVE"
				? html`<form method="post" class="stack">
			<label>Method <select name="method"><option value="CREDIT_CARD">Credit card</option><option value="DEBIT_CARD">Debit card</option><option value="PIX">Pix</option><option value="BOLETO">Boleto</option></select></label>
			<label>Installments <select name="installments">${PAGE_INSTALLMENTS.map((installments) => html`<option value="${installments}">${installments}x${installments > 1 ? " with interest" : ""}</option>`)}</select></label>
			<button name="outcome" value="PAID">Pay</button>
			<button name="outcome" value="WAITING">Leave awaiting payment</button>
			<button name="outcome" value="DECLINED">Decline</button>
		</form>`
				: html`<p>This checkout is ${checkout.status}.</p>`
		}</main>`,
	);

export const deepLinkPage = (order: Order) =>
	page(
		"PagBank app",
		html`<main class="narrow"><h1>PagBank app (mock)</h1>
		${order.charges ? html`<p>This order is already paid.</p>` : html`<form method="post"><button>Pay</button></form>`}</main>`,
	);

/** Stands in for the QR code and boleto images; the text says it cannot be paid. */
export const placeholderImage = (label: string) =>
	`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 240" width="240" height="240"><rect width="240" height="240" fill="#fff"/><rect x="8" y="8" width="224" height="224" fill="none" stroke="#111" stroke-width="8" stroke-dasharray="16 8"/><text x="120" y="112" text-anchor="middle" font-family="sans-serif" font-size="22" fill="#111">${label}</text><text x="120" y="142" text-anchor="middle" font-family="sans-serif" font-size="16" fill="#111">PagBank mock</text></svg>`;
