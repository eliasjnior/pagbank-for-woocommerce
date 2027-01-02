import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
	applyOutcome,
	compareVersions,
	createCandidate,
	findCandidates,
	getIssueTitle,
	initialState,
	judge,
	listFailures,
	newestPreRelease,
	SETUP,
	type State,
} from "../helpers/new-versions.ts";

const state: State = {
	wordpress: { good: "7.2", tested: ["7.2"] },
	woocommerce: { good: "11.4.2", tested: ["11.4.2"] },
};

describe("versions", () => {
	it("sorts the pre-releases of WordPress and of WooCommerce", () => {
		const sorted = [
			"7.2.1",
			"7.3-beta2",
			"7.3-beta10",
			"7.3-RC1",
			"7.3",
			"11.5.0-rc.1",
			"11.5.0",
		];

		assert.deepEqual([...sorted].reverse().sort(compareVersions), sorted);
		assert.equal(compareVersions("7.3", "7.3.0"), 0);
	});

	it("finds the newest pre-release after the stable version", () => {
		const versions = [
			"11.4.0-rc.2",
			"11.4.2",
			"11.5.0-beta.1",
			"11.5.0-rc.1",
			"11.5.0-dev",
			"trunk",
		];

		assert.equal(newestPreRelease(versions, "11.4.2"), "11.5.0-rc.1");
		assert.equal(newestPreRelease(versions, "11.5.0"), undefined);
	});
});

describe("candidates", () => {
	const published = {
		wordpress: { stable: "7.2.1", preRelease: undefined },
		woocommerce: { stable: "11.4.2", preRelease: "11.5.0-beta.1" },
	};

	it("tests each new version with the others on their last good one", () => {
		assert.deepEqual(
			findCandidates(state, published).map(({ versions, previous }) => [versions, previous]),
			[
				["wordpress@7.2.1 woocommerce@11.4.2", "7.2"],
				["wordpress@7.2 woocommerce@11.5.0-beta.1", "11.4.2"],
			],
		);
	});

	it("starts from the stable versions, and still tests a pre-release", () => {
		const candidates = findCandidates(initialState({}, published), published);

		assert.deepEqual(
			candidates.map(({ version }) => version),
			["11.5.0-beta.1"],
		);
	});

	it("does not test a version with a verdict again", () => {
		const [wordpress, beta] = findCandidates(state, published);
		const next = applyOutcome(applyOutcome(state, wordpress, "passed"), beta, "broken");

		assert.deepEqual(findCandidates(next, published), []);
		assert.equal(next.wordpress.good, "7.2.1");
		assert.equal(next.woocommerce.good, "11.4.2");
	});

	it("tests a version without a verdict again, and never goes on from a pre-release", () => {
		const [wordpress, beta] = findCandidates(state, published);

		assert.equal(applyOutcome(state, wordpress, "unrelated"), state);
		assert.equal(applyOutcome(state, beta, "passed").woocommerce.good, "11.4.2");
	});

	it("uses one issue from the first beta to the release", () => {
		const titles = ["11.5.0-beta.1", "11.5.0-rc.2", "11.5.0"].map((version) =>
			getIssueTitle(createCandidate(state, "woocommerce", version)),
		);

		assert.deepEqual([...new Set(titles)], ["WooCommerce 11.5.0 breaks the end-to-end tests"]);
	});

	it("refuses an unknown plugin or version", () => {
		assert.throws(() => createCandidate(state, "akismet", "1.0"));
		assert.throws(() => createCandidate(state, "woocommerce", "$(id)"));
	});
});

describe("verdict", () => {
	it("blames the version only for what passes without it", () => {
		assert.deepEqual(judge(["a", "b", "c"], ["a", "b"], ["b"]), {
			outcome: "broken",
			broken: ["a"],
		});
	});

	it("does not blame it for an unstable test or for a bug of the plugin", () => {
		assert.equal(judge([], [], []).outcome, "passed");
		assert.equal(judge(["a"], [], []).outcome, "passed");
		assert.equal(judge(["a"], ["a"], ["a"]).outcome, "unrelated");
	});

	it("blames it for a site that cannot be set up, unless that happens only once or without it too", () => {
		assert.deepEqual(judge([SETUP], [SETUP], []).broken, [SETUP]);
		assert.equal(judge(["a"], [SETUP], []).outcome, "unrelated");
		assert.equal(judge(["a"], ["a"], [SETUP]).outcome, "unrelated");
	});
});

it("lists the failed tests as Playwright takes them", () => {
	const spec = (title: string, status: string) => ({ title, tests: [{ status }] });

	assert.deepEqual(
		listFailures({
			suites: [
				{
					title: "orders.spec.ts",
					file: "orders.spec.ts",
					specs: [spec("pays", "unexpected"), spec("retries", "flaky")],
					suites: [
						{
							title: "Pix",
							file: "orders.spec.ts",
							specs: [spec("expires", "unexpected")],
						},
					],
				},
			],
		}),
		["orders.spec.ts › pays", "orders.spec.ts › Pix › expires"],
	);
});
