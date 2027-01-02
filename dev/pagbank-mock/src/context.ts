import type { Context } from "hono";
import { ApiError, invalidParameter, unauthorized } from "./errors.ts";
import type { Fault, Store, Token } from "./store.ts";
import type { Webhooks } from "./webhooks.ts";

export interface Config {
	/** Where the browser reaches the mock: images, OAuth and hosted checkout links. */
	publicUrl: string;
}

export interface Services {
	store: Store;
	webhooks: Webhooks;
	config: Config;
}

/** /checkouts is the only endpoint that refuses a token without `Bearer`. */
export function authenticate(c: Context, store: Store, requireScheme = false): Token {
	const header = c.req.header("authorization") ?? "";
	const value = header.replace(/^Bearer\s+/i, "");

	if (requireScheme && value === header) {
		throw new ApiError(401, [
			{
				error: "invalid_authorization_header",
				description: "Use Authorization: Bearer <token>",
			},
		]);
	}

	const token = store.state.tokens[value];

	if (!token || token.expires_at < Date.now()) {
		throw unauthorized();
	}

	return token;
}

/** Applications authenticate the OAuth endpoints with their public token. */
export function authenticateApplication(c: Context) {
	if (!/^Pub\s+\S+/.test(c.req.header("authorization") ?? "")) {
		throw unauthorized();
	}
}

export async function readJson(c: Context): Promise<unknown> {
	const text = await c.req.text();

	if (text === "") {
		return {};
	}

	try {
		return JSON.parse(text);
	} catch {
		throw invalidParameter("body", "Invalid JSON");
	}
}

/** Uses up the first fault for this request; `charge` faults are left to the charge itself. */
export function takeFault(store: Store, method: string, path: string, charge: boolean) {
	const { faults } = store.state;
	const fault = faults.find(
		(candidate: Fault) =>
			Boolean(candidate.charge) === charge &&
			candidate.method === method &&
			new RegExp(candidate.path).test(path),
	);

	if (fault) {
		fault.remaining -= 1;
		store.state.faults = faults.filter(({ remaining }) => remaining > 0);
		store.save();
	}

	return fault;
}
