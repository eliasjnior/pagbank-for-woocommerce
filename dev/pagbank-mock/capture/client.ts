import { constants, createPublicKey, publicEncrypt, randomUUID } from "node:crypto";

// biome-ignore lint/suspicious/noExplicitAny: the point is to find out what PagBank answers
export type Json = any;

export interface Exchange {
	step: string;
	method: string;
	path: string;
	request?: unknown;
	status: number;
	content_type: string;
	response: Json;
}

export interface Target {
	name: "mock" | "sandbox";
	token: string;
	accountId: string;
	/** Seller accounts that receive splits. */
	vendors: string[];
	webhookUrl?: string;
	/** Waits for what PagBank settles on its own, minutes later. */
	slow: boolean;
	send: (url: string, init: RequestInit) => Response | Promise<Response>;
}

const API = "https://sandbox.api.pagseguro.com";
const SDK = "https://sandbox.sdk.pagseguro.com/checkout-sdk";

interface Options {
	body?: unknown;
	headers?: Record<string, string>;
}

/** Sends requests the way the plugin does and keeps every exchange. */
export class Client {
	readonly exchanges: Exchange[] = [];
	readonly target: Target;

	constructor(target: Target) {
		this.target = target;
	}

	api(step: string, method: string, path: string, options: Options = {}) {
		return this.request(step, method, API + path, {
			...options,
			headers: { Authorization: this.target.token, ...options.headers },
		});
	}

	/** The service behind the browser SDK, authenticated with a 3DS session. */
	sdk(step: string, method: string, path: string, authorization: string, body?: unknown) {
		return this.request(step, method, SDK + path, {
			body,
			headers: { Authorization: authorization },
		});
	}

	private async request(
		step: string,
		method: string,
		url: string,
		{ body, headers }: Options,
	): Promise<Exchange> {
		const response = await this.target.send(url, {
			method,
			headers: { "Content-Type": "application/json", ...headers },
			body: body === undefined ? undefined : JSON.stringify(body),
			signal: AbortSignal.timeout(30_000),
		});
		const text = await response.text();
		let json: Json = text;

		try {
			json = JSON.parse(text);
		} catch {
			// HTML and empty answers are findings too.
		}

		const exchange: Exchange = {
			step,
			method,
			path: url.replace(API, "").replace(SDK, "/checkout-sdk"),
			request: body,
			status: response.status,
			content_type: response.headers.get("content-type") ?? "",
			response: json,
		};

		this.exchanges.push(exchange);

		return exchange;
	}
}

/** Same format as PagSeguro.encryptCard(). */
export function encryptCard(publicKey: string, number: string) {
	const cvv = /^3[47]/.test(number) ? "1234" : "123";

	return publicEncrypt(
		{
			key: createPublicKey({
				key: Buffer.from(publicKey, "base64"),
				format: "der",
				type: "spki",
			}),
			padding: constants.RSA_PKCS1_PADDING,
		},
		Buffer.from(`${number};${cvv};12;2030;Cliente Teste;${Date.now()}`),
	).toString("base64");
}

export const reference = () => `capture:${randomUUID().replaceAll("-", "")}`;
