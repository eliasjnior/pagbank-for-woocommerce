import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { test } from "node:test";
import { Client, type Exchange } from "../capture/client.ts";
import { compare, redact } from "../capture/fixtures.ts";
import { mockTarget } from "../capture/mock-target.ts";
import { SCENARIOS } from "../capture/scenarios.ts";

const ACCOUNT = "ACCO_1B9F4A5C-0D3E-4F6A-8B7C-2D1E0F9A8B7C";

const exchange = (response: unknown, status = 201): Exchange => ({
	step: "create",
	method: "POST",
	path: "/orders",
	status,
	content_type: "application/json",
	response,
});

test("redacts whatever identifies or gives access to the account", () => {
	const text = JSON.stringify(
		redact(
			[
				exchange({
					account: { id: ACCOUNT },
					public_key: "PUBLIC",
					session: "SESSION",
					nested: [{ card: { encrypted: "CIPHER", first_digits: "453962" } }],
					href: "https://example.com/?token=SECRET-TOKEN",
				}),
			],
			["SECRET-TOKEN", ""],
		),
	);

	for (const secret of [ACCOUNT, "PUBLIC", '"SESSION"', "CIPHER", "SECRET-TOKEN"]) {
		assert.ok(!text.includes(secret), secret);
	}

	assert.ok(text.includes("453962"));
});

test("reports statuses, fields and decisions that differ from the mock", () => {
	const real = exchange({ id: "A", charges: [{ status: "DECLINED", extra: 1 }] }, 200);
	const mock = exchange({ id: "B", charges: [{ status: "PAID" }] });

	assert.deepEqual(compare([real], [real]), []);
	assert.deepEqual(compare([real], [mock]), [
		"create: HTTP 200, mock 201",
		"create: only in PagBank: charges[].extra: number",
		"create: only in PagBank: charges[].status = DECLINED",
		"create: only in the mock: charges[].status = PAID",
	]);
});

for (const [name, scenario] of Object.entries(SCENARIOS)) {
	test(`the ${name} scenario matches what PagBank answered`, async () => {
		const client = new Client(await mockTarget(scenario.production));

		await scenario.run(client);
		assert.ok(client.exchanges.length > 0);

		const fixture = join(import.meta.dirname, `../fixtures/${name}.json`);

		if (existsSync(fixture)) {
			const { exchanges } = JSON.parse(readFileSync(fixture, "utf8"));

			assert.deepEqual(compare(exchanges, client.exchanges, scenario.ignore), []);
		}
	});
}
