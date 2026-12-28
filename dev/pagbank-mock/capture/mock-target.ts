import { ACCOUNTS } from "../src/accounts.ts";
import { createApp } from "../src/app.ts";
import { Store } from "../src/store.ts";
import type { Target } from "./client.ts";

/** A mock of its own, in this process: no container and no leftovers from the development site. */
export async function mockTarget(production = false): Promise<Target> {
	const store = new Store();

	// The sandbox settles by amount, and nothing listens to webhooks here.
	Object.assign(store.state.settings, {
		simulator: true,
		webhooks: false,
		charge_lookup_fails: !production,
	});

	const app = createApp(store, { publicUrl: "http://mock.test" }, { delayMs: 0 });
	const connection = await (await app.request("/__mock/connection", { method: "POST" })).json();

	return {
		name: "mock",
		token: connection.access_token,
		accountId: connection.account_id,
		vendors: ACCOUNTS.slice(1, 3).map(({ id }) => id),
		webhookUrl: "http://store.test/hook",
		slow: false,
		send: (url, init) => {
			const { pathname, search } = new URL(url);

			return app.request(pathname + search, init);
		},
	};
}
