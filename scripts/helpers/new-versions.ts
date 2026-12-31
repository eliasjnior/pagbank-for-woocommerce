/** What a site for the tests installs from WordPress.org, and the tests that a new version of it can break. */
export const COMPONENTS: Component[] = [
	{ slug: "wordpress", name: "WordPress", tests: "all" },
	{ slug: "woocommerce", name: "WooCommerce", tests: "all" },
	{ slug: "dokan-lite", name: "Dokan", tests: "marketplace" },
	{ slug: "wc-frontend-manager", name: "WCFM", tests: "marketplace" },
	{ slug: "wc-multivendor-marketplace", name: "WCFM Marketplace", tests: "marketplace" },
	{
		slug: "woo-better-shipping-calculator-for-brazil",
		name: "Calculadora de Frete e Campos Checkout para o Brasil",
		tests: "fields",
	},
	{
		slug: "woocommerce-extra-checkout-fields-for-brazil",
		name: "Brazilian Market on WooCommerce",
		tests: "fields",
	},
];

type Tests = "all" | "marketplace" | "fields";

interface Component {
	slug: string;
	name: string;
	tests: Tests;
}

/** Inputs of the End-to-end tests workflow. */
interface Run {
	tests: string;
	shards: number[];
	subscriptionsTests: string;
	subscriptionsShards: number[];
}

const RUNS: Record<Tests, Run> = {
	all: {
		tests: "/(?!subscriptions)[a-z-]+\\.spec\\.ts",
		shards: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
		subscriptionsTests: "e2e/subscriptions",
		subscriptionsShards: [1, 2, 3, 4, 5],
	},
	marketplace: {
		tests: "e2e/marketplace.spec.ts",
		shards: [1, 2],
		subscriptionsTests: "e2e/subscriptions-split.spec.ts",
		subscriptionsShards: [1, 2],
	},
	fields: {
		tests: "e2e/checkout-fields.spec.ts e2e/order-pay.spec.ts",
		shards: [1, 2, 3],
		subscriptionsTests: "",
		subscriptionsShards: [1],
	},
};

/** What is published now: the stable version and, for WordPress and WooCommerce, a newer pre-release. */
export type Published = Record<string, { stable: string; preRelease?: string }>;

/** `good` is the last stable version that passed; `tested` holds every version with a verdict. */
export type State = Record<string, { good: string; tested: string[] }>;

export interface Candidate {
	slug: string;
	name: string;
	version: string;
	previous: string;
	/** Both as `slug@version` lists, for PAGBANK_VERSIONS. */
	versions: string;
	previousVersions: string;
	run: Run;
}

/**
 * `passed`: nothing to report. `broken`: tests that only fail with the new version.
 * `unrelated`: the same tests fail without it, so the version still has no verdict.
 */
export type Outcome = "passed" | "broken" | "unrelated";

/** Stands for the tests of a site that could not be set up. */
export const SETUP = "(the setup of the site)";

const PRE_RELEASES = ["alpha", "beta", "rc"];

function parse(version: string) {
	const [, numbers, kind, number] =
		version.toLowerCase().match(/^(\d+(?:\.\d+)*)(?:-?(alpha|beta|rc)[.-]?(\d*))?$/) ?? [];

	if (numbers === undefined) {
		return null;
	}

	const parts = numbers.split(".").map(Number);

	return [
		...[0, 1, 2, 3].map((index) => parts[index] ?? 0),
		kind ? PRE_RELEASES.indexOf(kind) : PRE_RELEASES.length,
		Number(number || 0),
	];
}

/** Negative when `a` is older than `b`. Versions of WordPress (7.3-RC1) and of WooCommerce (11.5.0-rc.1). */
export function compareVersions(a: string, b: string) {
	const left = parse(a);
	const right = parse(b);

	if (left === null || right === null) {
		throw new Error(`Cannot compare ${a} with ${b}.`);
	}

	const index = left.findIndex((value, position) => value !== right[position]);

	return index === -1 ? 0 : left[index] - right[index];
}

/** Newest beta or RC that comes after the stable version. */
export function newestPreRelease(versions: string[], stable: string) {
	return versions
		.filter((version) => /beta|rc/i.test(version) && parse(version) !== null)
		.filter((version) => compareVersions(version, stable) > 0)
		.sort(compareVersions)
		.at(-1);
}

/** The first run, or one that lost the state, takes the stable versions as good: the pull requests test them. */
export function initialState(state: State, published: Published): State {
	return Object.fromEntries(
		Object.entries(published).map(([slug, { stable }]) => [
			slug,
			state[slug] ?? { good: stable, tested: [stable] },
		]),
	);
}

export function toPins(versions: Record<string, string>) {
	return Object.entries(versions)
		.map(([slug, version]) => `${slug}@${version}`)
		.join(" ");
}

/** One candidate per version, with everything else on its last good version, so that a failure has one suspect. */
export function findCandidates(state: State, published: Published): Candidate[] {
	return Object.entries(published).flatMap(([slug, { stable, preRelease }]) =>
		[stable, preRelease]
			.filter((version) => version !== undefined)
			.filter((version) => !state[slug].tested.includes(version))
			.filter((version) => compareVersions(version, state[slug].good) > 0)
			.map((version) => createCandidate(state, slug, version)),
	);
}

export function createCandidate(state: State, slug: string, version: string): Candidate {
	const component = COMPONENTS.find((item) => item.slug === slug);

	if (component === undefined || parse(version) === null) {
		throw new Error(`Unknown component or version: ${slug}@${version}.`);
	}

	const good = Object.fromEntries(Object.entries(state).map(([key, value]) => [key, value.good]));

	return {
		slug,
		name: component.name,
		version,
		previous: good[slug],
		versions: toPins({ ...good, [slug]: version }),
		previousVersions: toPins(good),
		run: RUNS[component.tests],
	};
}

export function applyOutcome(state: State, { slug, version }: Candidate, outcome: Outcome): State {
	if (outcome === "unrelated") {
		return state;
	}

	const { good, tested } = state[slug];
	const isGood =
		outcome === "passed" && !/[a-z]/i.test(version) && compareVersions(version, good) > 0;

	return {
		...state,
		[slug]: {
			good: isGood ? version : good,
			tested: [...new Set([...tested, version])].slice(-30),
		},
	};
}

/**
 * Compares the first run with a second one of its failures, on a site with the new version and on one with the
 * previous version: only what fails both times with the new version alone is its fault.
 */
export function judge(failed: string[], failedAgain: string[], failedWithPrevious: string[]) {
	const isInconclusive =
		failedWithPrevious.includes(SETUP) ||
		(failedAgain.includes(SETUP) && !failed.includes(SETUP));
	const broken = isInconclusive
		? []
		: failedAgain.filter((test) => !failedWithPrevious.includes(test));
	const outcome: Outcome =
		broken.length > 0
			? "broken"
			: isInconclusive || failedAgain.length > 0
				? "unrelated"
				: "passed";

	return { outcome, broken };
}

interface Suite {
	title: string;
	file: string;
	specs?: { title: string; tests: { status: string }[] }[];
	suites?: Suite[];
}

/** Failed tests of a JSON report of Playwright, as `--test-list` takes them. Only names: the logs are public. */
export function listFailures(report: { suites?: Suite[] }) {
	const visit = (suite: Suite, titles: string[]): string[] => [
		...(suite.specs ?? [])
			.filter((spec) => spec.tests.some((test) => test.status === "unexpected"))
			.map((spec) => [suite.file, ...titles, spec.title].join(" › ")),
		...(suite.suites ?? []).flatMap((child) => visit(child, [...titles, child.title])),
	];

	return [...new Set((report.suites ?? []).flatMap((suite) => visit(suite, [])))];
}

/** One issue follows a version from its first beta to its release. */
export function getIssueTitle({ name, version }: Candidate) {
	return `${name} ${version.replace(/-?(alpha|beta|rc).*$/i, "")} breaks the end-to-end tests`;
}

export function getIssueBody(candidate: Candidate, broken: string[], runUrl: string) {
	return [
		`These end-to-end tests fail with **${candidate.name} ${candidate.version}** and pass with ${candidate.previous}, with everything else on the same version:`,
		"",
		...broken.map((test) => `- \`${test.replaceAll("`", "'")}\``),
		"",
		`Run: ${runUrl}`,
		"",
		"To reproduce it on a new site:",
		"",
		"```bash",
		`PAGBANK_VERSIONS="${candidate.versions}" pnpm run setup`,
		"```",
		"",
	].join("\n");
}
