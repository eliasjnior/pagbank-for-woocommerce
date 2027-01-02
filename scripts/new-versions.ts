/**
 * Finds the new versions of WordPress and of the plugins the end-to-end tests use, and judges their results.
 * The New versions workflow runs it:
 *
 *   detect <state.json> [slug@version...]      candidates and state, as outputs of the job
 *   failures                                   failed tests of the last run of Playwright, one per line
 *   judge <directory>                          verdict from the lists of failures there (failed.txt, new.txt and
 *                                              previous.txt), in its outcome.json, and the issue when it is broken
 *   record <state.json> [outcome.json...]      state with the verdicts
 *
 * `judge` reads the candidate from CANDIDATE.
 */
import { execFileSync } from "node:child_process";
import { appendFileSync, existsSync, readFileSync, writeFileSync } from "node:fs";
import {
	applyOutcome,
	type Candidate,
	COMPONENTS,
	createCandidate,
	findCandidates,
	getIssueBody,
	getIssueTitle,
	initialState,
	judge,
	listFailures,
	newestPreRelease,
	type Outcome,
	type Published,
	SETUP,
	type State,
} from "./helpers/new-versions.ts";

const API = "https://api.wordpress.org";

async function getJson(url: string) {
	const response = await fetch(url, { signal: AbortSignal.timeout(30_000) });

	if (!response.ok) {
		throw new Error(`${url} answered ${response.status}.`);
	}

	return response.json();
}

/** WordPress.org has no list of the pre-releases of WordPress, so this looks for the zip of each one. */
async function getWordPress() {
	const { offers } = await getJson(`${API}/core/version-check/1.7/?channel=development`);
	const versions: string[] = offers.map((offer: { version: string }) => offer.version);
	const stable = versions.find((version) => /^[\d.]+$/.test(version));
	const next = versions.find((version) => version.includes("-"))?.split("-")[0];

	if (stable === undefined) {
		throw new Error("WordPress.org did not tell the stable version of WordPress.");
	}

	const names = ["beta", "RC"].flatMap((kind) =>
		Array.from({ length: 9 }, (_, index) => `${next}-${kind}${index + 1}`),
	);
	const found = await Promise.all(
		(next === undefined ? [] : names).map(async (version) => {
			const { status } = await fetch(`https://wordpress.org/wordpress-${version}.zip`, {
				method: "HEAD",
				signal: AbortSignal.timeout(30_000),
			});

			if (status !== 200 && status !== 404) {
				throw new Error(`The zip of WordPress ${version} answered ${status}.`);
			}

			return status === 200 ? [version] : [];
		}),
	);

	return { stable, preRelease: newestPreRelease(found.flat(), stable) };
}

async function getPlugin(slug: string) {
	const { version, versions } = await getJson(
		`${API}/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=${slug}`,
	);

	return {
		stable: version as string,
		preRelease:
			slug === "woocommerce" ? newestPreRelease(Object.keys(versions), version) : undefined,
	};
}

function readLines(file: string) {
	return existsSync(file) ? readFileSync(file, "utf8").split("\n").filter(Boolean) : [];
}

function readState(file: string): State {
	return existsSync(file) ? JSON.parse(readFileSync(file, "utf8")) : {};
}

function setOutput(name: string, value: unknown) {
	const line = `${name}=${JSON.stringify(value)}\n`;

	console.log(line);

	if (process.env.GITHUB_OUTPUT) {
		appendFileSync(process.env.GITHUB_OUTPUT, line);
	}
}

async function detect(stateFile: string, chosen: string[]) {
	const published: Published = Object.fromEntries(
		await Promise.all(
			COMPONENTS.map(async ({ slug }) => [
				slug,
				slug === "wordpress" ? await getWordPress() : await getPlugin(slug),
			]),
		),
	);
	const state = initialState(readState(stateFile), published);

	setOutput("state", state);
	setOutput(
		"candidates",
		chosen.length > 0
			? chosen.map((pin) => createCandidate(state, ...(pin.split("@") as [string, string])))
			: findCandidates(state, published),
	);
}

function failures() {
	const report = "logs/e2e-report.json";
	const tests = existsSync(report) ? listFailures(JSON.parse(readFileSync(report, "utf8"))) : [];

	// Without a failed test, what failed came before them.
	console.log((tests.length > 0 ? tests : [SETUP]).join("\n"));
}

function reportIssue(candidate: Candidate, broken: string[]) {
	const { GITHUB_SERVER_URL, GITHUB_REPOSITORY, GITHUB_RUN_ID, GITHUB_STEP_SUMMARY, DRY_RUN } =
		process.env;
	const title = getIssueTitle(candidate);
	const body = getIssueBody(
		candidate,
		broken,
		`${GITHUB_SERVER_URL}/${GITHUB_REPOSITORY}/actions/runs/${GITHUB_RUN_ID}`,
	);

	if (GITHUB_STEP_SUMMARY) {
		appendFileSync(GITHUB_STEP_SUMMARY, `## ${title}\n\n${body}\n`);
	}

	if (DRY_RUN === "true") {
		return;
	}

	const gh = (...args: string[]) => execFileSync("gh", args, { encoding: "utf8", input: body });
	const issues: { number: number; title: string }[] = JSON.parse(
		gh("issue", "list", "--state", "open", "--limit", "500", "--json", "number,title"),
	);
	const issue = issues.find((item) => item.title === title);

	console.log(
		issue === undefined
			? gh("issue", "create", "--title", title, "--body-file", "-")
			: gh("issue", "comment", String(issue.number), "--body-file", "-"),
	);
}

const [command, ...args] = process.argv.slice(2);

switch (command) {
	case "detect":
		await detect(args[0], args.slice(1));
		break;
	case "failures":
		failures();
		break;
	case "judge": {
		const candidate: Candidate = JSON.parse(process.env.CANDIDATE ?? "");
		const { outcome, broken } = judge(
			readLines(`${args[0]}/failed.txt`),
			readLines(`${args[0]}/new.txt`),
			readLines(`${args[0]}/previous.txt`),
		);

		console.log(`${candidate.name} ${candidate.version}: ${outcome}`, broken);

		if (outcome === "broken") {
			reportIssue(candidate, broken);
		}

		writeFileSync(`${args[0]}/outcome.json`, JSON.stringify({ candidate, outcome }));

		if (outcome === "unrelated") {
			console.log(
				"::error::The tests also fail without the new version. It is tested again tomorrow.",
			);
			process.exitCode = 1;
		}
		break;
	}
	case "record": {
		const [stateFile, ...outcomes] = args;
		const state = outcomes
			.map(
				(file) =>
					JSON.parse(readFileSync(file, "utf8")) as {
						candidate: Candidate;
						outcome: Outcome;
					},
			)
			.reduce(
				(current, { candidate, outcome }) => applyOutcome(current, candidate, outcome),
				readState(stateFile),
			);

		writeFileSync(stateFile, JSON.stringify(state));
		console.log(state);
		break;
	}
	default:
		console.error("Usage: new-versions.ts <detect|failures|judge|record>");
		process.exit(1);
}
