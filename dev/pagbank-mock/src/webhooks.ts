import { request } from "node:http";
import type { Order, Store } from "./store.ts";

export interface WebhookOptions {
	/**
	 * Address WordPress has inside the Compose network. notification_urls point at the browser's
	 * address or at the tunnel, which this container cannot or need not reach.
	 */
	target?: string;
	host?: string;
	delayMs: number;
}

export class Webhooks {
	private readonly store: Store;
	private readonly options: WebhookOptions;

	constructor(store: Store, options: WebhookOptions) {
		this.store = store;
		this.options = options;
	}

	/** Delayed like the real ones: WooCommerce saves the charge id after the API answers. */
	schedule(order: Order) {
		if (this.store.state.settings.webhooks) {
			setTimeout(() => void this.send(order), this.options.delayMs).unref();
		}
	}

	async send(order: Order): Promise<number[]> {
		return Promise.all(order.notification_urls.map((url) => this.post(url, order)));
	}

	private async post(url: string, order: Order): Promise<number> {
		const { pathname, search } = new URL(url);
		const target = new URL(pathname + search, this.options.target ?? url);
		const { notification_urls: _, ...payload } = order;
		const body = JSON.stringify(payload);
		const checkoutId = order.checkout_id as string | undefined;
		let status = 0;
		let response = "";

		try {
			await new Promise<void>((resolve, reject) => {
				// fetch() refuses a Host header, and WordPress redirects any host but its own.
				const req = request(
					target,
					{
						method: "POST",
						timeout: 30_000,
						headers: {
							// The plugin compares this value exactly, without a charset.
							"Content-Type": "application/json",
							"Content-Length": Buffer.byteLength(body),
							"x-product-origin": checkoutId ? "CHECKOUT" : "ORDER",
							"x-product-id": checkoutId ?? order.id,
							...(this.options.host ? { Host: this.options.host } : {}),
						},
					},
					(res) => {
						status = res.statusCode ?? 0;
						res.setEncoding("utf8");
						res.on("data", (chunk) => {
							response += chunk;
						});
						res.on("end", resolve);
						res.on("error", reject);
					},
				);

				req.on("timeout", () => req.destroy(new Error("Webhook timed out")));
				req.on("error", reject);
				req.end(body);
			});
		} catch (error) {
			response = String(error);
		}

		this.store.log({
			kind: "webhook",
			method: "POST",
			path: pathname,
			status,
			request: payload,
			response: response.slice(0, 5000),
		});

		return status;
	}
}
