/**
 * Runs the capture scenarios. Without --sandbox nothing leaves this machine: the scenarios run
 * against the mock, which is compared with the fixtures already captured.
 *
 *   pnpm pagbank:capture [scenario...] [--sandbox] [--slow] [--webhook <url>]
 */
import { execFileSync } from "node:child_process";
import { existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { parseArgs, parseEnv } from "node:util";
import { Client, type Exchange, type Target } from "./client.ts";
import { compare, redact } from "./fixtures.ts";
import { mockTarget } from "./mock-target.ts";
import { SCENARIOS } from "./scenarios.ts";

const FIXTURES = join(import.meta.dirname, "../fixtures");

const { values: options, positionals } = parseArgs({
	allowPositionals: true,
	options: {
		sandbox: { type: "boolean", default: false },
		slow: { type: "boolean", default: false },
		webhook: { type: "string" },
	},
});

/** The connection saved by `pnpm pagbank:save-credentials`. Production is never read. */
function sandboxTarget(): Target {
	const common = execFileSync(
		"git",
		["rev-parse", "--path-format=absolute", "--git-common-dir"],
		{ encoding: "utf8" },
	).trim();
	const file = join(dirname(common), ".env");
	const env = {
		...(existsSync(file) ? parseEnv(readFileSync(file, "utf8")) : {}),
		...process.env,
	};

	if (!env.PAGBANK_CONNECT_DATA_SANDBOX) {
		throw new Error(`No sandbox connection in ${file}: run pnpm pagbank:save-credentials.`);
	}

	const connection = JSON.parse(env.PAGBANK_CONNECT_DATA_SANDBOX);

	// Refreshing here would invalidate the refresh token every other site shares.
	if (Date.parse(connection.expiration_date) < Date.now()) {
		throw new Error("The sandbox token expired: reconnect the plugin and save it again.");
	}

	return {
		name: "sandbox",
		token: connection.access_token,
		accountId: connection.account_id,
		vendors: [env.PAGBANK_VENDOR1_ACCOUNT_ID, env.PAGBANK_VENDOR2_ACCOUNT_ID].filter(
			(id): id is string => Boolean(id),
		),
		webhookUrl: options.webhook,
		slow: options.slow,
		send: fetch,
	};
}

async function run(name: string, target: Target) {
	const client = new Client(target);
	let failure: string | undefined;

	try {
		await SCENARIOS[name].run(client);
	} catch (error) {
		failure = error instanceof Error ? error.message : String(error);
	}

	return {
		exchanges: redact(client.exchanges, [target.token, target.webhookUrl ?? ""]),
		failure,
	};
}

const names = positionals.length > 0 ? positionals : Object.keys(SCENARIOS);
const unknown = names.filter((name) => !SCENARIOS[name]);

if (unknown.length > 0) {
	console.error(
		`Unknown: ${unknown.join(", ")}. Scenarios: ${Object.keys(SCENARIOS).join(", ")}`,
	);
	process.exit(1);
}

const sandbox = options.sandbox ? sandboxTarget() : undefined;

async function capture(name: string) {
	const { question, needsVendors, production, ignore } = SCENARIOS[name];
	const file = join(FIXTURES, `${name}.json`);
	const lines = [`\n${name}: ${question}`];
	const mocked = await run(name, await mockTarget(production));
	let ok = !mocked.failure;

	if (mocked.failure) {
		lines.push(`  mock failed: ${mocked.failure}`);
	}

	if (sandbox && needsVendors && sandbox.vendors.length < 2) {
		lines.push("  skipped: set PAGBANK_VENDOR1_ACCOUNT_ID and PAGBANK_VENDOR2_ACCOUNT_ID");
		return { lines, ok };
	}

	if (sandbox && production) {
		lines.push(
			"  not sent: the sandbox cannot answer it, so its fixture comes from production",
		);
	} else if (sandbox) {
		const { exchanges, failure } = await run(name, sandbox);

		mkdirSync(FIXTURES, { recursive: true });
		writeFileSync(
			file,
			`${JSON.stringify({ captured_at: new Date().toISOString(), exchanges }, null, "\t")}\n`,
		);

		if (failure) {
			ok = false;
			lines.push(`  stopped: ${failure}`);
		}
	}

	if (!existsSync(file)) {
		lines.push(`  not captured yet; the mock answered ${mocked.exchanges.length} requests`);
		return { lines, ok };
	}

	const { exchanges } = JSON.parse(readFileSync(file, "utf8")) as { exchanges: Exchange[] };
	const differences = compare(exchanges, mocked.exchanges, ignore);

	lines.push(
		...(differences.length > 0 ? differences : ["the mock matches"]).map((line) => `  ${line}`),
	);

	return { lines, ok };
}

// One at a time: the sandbox must not see a burst.
const results: Array<Awaited<ReturnType<typeof capture>>> = [];

for (const name of names) {
	results.push(await capture(name));
}

console.log(results.flatMap(({ lines }) => lines).join("\n"));

if (sandbox) {
	console.log(`\nFixtures written to ${FIXTURES}. Read them before committing.`);
}

process.exit(results.every(({ ok }) => ok) ? 0 : 1);
