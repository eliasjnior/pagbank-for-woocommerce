import { serve } from "@hono/node-server";
import { createApp } from "./app.ts";
import { Store } from "./store.ts";

const port = Number(process.env.PORT ?? 8080);
const publicUrl = process.env.PUBLIC_URL ?? `http://localhost:${port}`;
const store = new Store(process.env.STATE_FILE);
const app = createApp(
	store,
	{ publicUrl },
	{ target: process.env.WEBHOOK_TARGET, host: process.env.WEBHOOK_HOST, delayMs: 1500 },
);

const server = serve({ fetch: app.fetch, port }, () => {
	console.log(`PagBank mock: ${publicUrl}`);
});

for (const signal of ["SIGINT", "SIGTERM"] as const) {
	process.on(signal, () => {
		store.flush();
		server.close();
		process.exit(0);
	});
}
