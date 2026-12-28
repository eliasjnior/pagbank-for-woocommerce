import { createHash, randomBytes } from "node:crypto";
import { Hono } from "hono";
import { ACCOUNTS, MAIN_ACCOUNT } from "../accounts.ts";
import { authenticate, authenticateApplication, readJson, type Services } from "../context.ts";
import { STATUS } from "../contract.ts";
import { invalidGrant, invalidParameter } from "../errors.ts";
import { publicKeyOf } from "../keys.ts";
import { authorizePage } from "../pages.ts";
import { TOKEN_LIFETIME, type Token } from "../store.ts";

const present = (token: Token) => ({
	token_type: "Bearer",
	access_token: token.access_token,
	expires_in: TOKEN_LIFETIME,
	refresh_token: token.refresh_token,
	scope: token.scope,
	account_id: token.account_id,
});

export function oauthRoutes({ store }: Services) {
	const app = new Hono();

	app.get("/connect/oauth2/authorize", (c) => {
		const query = c.req.query() as Record<string, string>;

		for (const name of ["client_id", "redirect_uri", "scope"]) {
			if (!query[name]) {
				throw invalidParameter(name);
			}
		}

		return c.html(authorizePage(query));
	});

	app.post("/connect/oauth2/authorize", async (c) => {
		const query = c.req.query() as Record<string, string>;
		const form = await c.req.parseBody();
		const target = new URL(query.redirect_uri);

		target.searchParams.set("state", query.state ?? "");

		if (form.decision === "deny") {
			target.searchParams.set("error", "access_denied");
			target.searchParams.set("error_description", "The user denied the request");

			return c.redirect(target.href, 303);
		}

		const code = randomBytes(24).toString("hex");
		const account = ACCOUNTS.find(({ id }) => id === form.account) ?? MAIN_ACCOUNT;

		store.state.codes[code] = {
			account_id: account.id,
			scope: query.scope,
			redirect_uri: query.redirect_uri,
			challenge: query.code_challenge ?? "",
		};
		store.save();
		target.searchParams.set("code", code);

		return c.redirect(target.href, 303);
	});

	app.post("/oauth2/token", async (c) => {
		authenticateApplication(c);

		const body = (await readJson(c)) as Record<string, string>;
		const grant = store.state.codes[body.code];

		if (body.grant_type !== "authorization_code") {
			throw invalidParameter("grant_type", "unsupported_grant_type");
		}

		if (!grant || grant.redirect_uri !== body.redirect_uri) {
			throw invalidGrant("Invalid authorization code");
		}

		const challenge = createHash("sha256")
			.update(body.code_verifier ?? "")
			.digest("base64url");

		if (grant.challenge && grant.challenge.replace(/=+$/, "") !== challenge) {
			throw invalidGrant("Invalid code verifier");
		}

		delete store.state.codes[body.code];

		return c.json(present(store.issueToken(grant.account_id, grant.scope)), STATUS.token);
	});

	app.post("/oauth2/refresh", async (c) => {
		authenticateApplication(c);

		const { refresh_token } = (await readJson(c)) as Record<string, string>;
		const current = Object.values(store.state.tokens).find(
			(token) => token.refresh_token === refresh_token,
		);

		if (!current) {
			throw invalidGrant("Invalid refresh token");
		}

		delete store.state.tokens[current.access_token];

		return c.json(present(store.issueToken(current.account_id, current.scope)), STATUS.refresh);
	});

	app.post("/oauth2/revoke", async (c) => {
		authenticateApplication(c);

		const { token } = (await readJson(c)) as Record<string, string>;

		delete store.state.tokens[token];
		store.save();

		return c.body(null, STATUS.revoke);
	});

	app.post("/public-keys", async (c) => {
		authenticate(c, store);

		const { type } = (await readJson(c)) as { type?: string };

		if (type !== "card") {
			return c.json(
				{
					errors: [
						{
							code: null,
							message: "Allowed values are [card, webhook]",
							field: "type",
						},
					],
				},
				400,
			);
		}

		return c.json(
			{ public_key: publicKeyOf(store.state.private_key), created_at: Date.now() },
			STATUS.publicKey,
		);
	});

	return app;
}
