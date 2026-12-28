import type { Exchange } from "./client.ts";

const SECRET_KEYS =
	/^(access_token|refresh_token|authorization|public_?key|session|encrypted|jwt|payload|soft_descriptor|network_token|cryptogram)$/i;

const hide = (key: string, value: unknown) =>
	SECRET_KEYS.test(key) && typeof value === "string" ? `<${key}>` : value;

/** Removes what identifies or gives access to the account before anything touches the disk. */
export function redact(exchanges: Exchange[], secrets: string[]): Exchange[] {
	let text = JSON.stringify(exchanges, hide, "\t");

	for (const secret of secrets.filter(Boolean)) {
		text = text.replaceAll(secret, "<redacted>");
	}

	return JSON.parse(
		text
			.replace(/ACCO_[0-9A-F-]{36}/gi, "ACCO_<redacted>")
			// The Pix code carries the receiver's name.
			.replace(/000201[^"]*(br\.gov\.bcb\.pix|br\.com\.pagbank)[^"]*/gi, "<pix code>")
			.replace(/CARD_[0-9A-F-]{36}/gi, "CARD_<redacted>"),
	);
}

const typeOf = (value: unknown) => (value === null ? "null" : typeof value);

/** Every path of a body with its type; list items share one path. */
export function shapeOf(value: unknown, path = "", shape = new Set<string>()): Set<string> {
	if (Array.isArray(value)) {
		shape.add(`${path}[]`);

		for (const item of value) {
			shapeOf(item, `${path}[]`, shape);
		}
	} else if (value !== null && typeof value === "object") {
		for (const [key, child] of Object.entries(value)) {
			shapeOf(child, path ? `${path}.${key}` : key, shape);
		}
	} else {
		shape.add(`${path || "(body)"}: ${typeOf(value)}`);
	}

	return shape;
}

const VALUES = /(^|\.)(status|code|error|reason_code|authenticationStatus|rel|media)$/;

/** The values the plugin decides on, which must match and not only have the same type. */
function decisionsOf(value: unknown, path = "", found = new Set<string>()): Set<string> {
	if (value !== null && typeof value === "object") {
		for (const [key, child] of Object.entries(value)) {
			decisionsOf(child, Array.isArray(value) ? `${path}[]` : `${path}.${key}`, found);
		}
	} else if (VALUES.test(path)) {
		found.add(`${path.slice(1)} = ${value}`);
	}

	return found;
}

const missing = (from: Set<string>, other: Set<string>) =>
	[...from].filter((entry) => !other.has(entry));

/** What the mock answers differently from PagBank, one line per difference. */
export function compare(real: Exchange[], mock: Exchange[], ignore?: RegExp): string[] {
	const differences: string[] = [];

	for (const exchange of real) {
		const { step } = exchange;
		const other = mock.find((candidate) => candidate.step === step);

		if (!other) {
			differences.push(`${step}: the mock never got to this request`);
			continue;
		}

		if (exchange.status !== other.status) {
			differences.push(`${step}: HTTP ${exchange.status}, mock ${other.status}`);
		}

		for (const extract of [shapeOf, decisionsOf]) {
			const [ours, theirs] = [extract(other.response), extract(exchange.response)];

			differences.push(
				...missing(theirs, ours).map((entry) => `${step}: only in PagBank: ${entry}`),
				...missing(ours, theirs).map((entry) => `${step}: only in the mock: ${entry}`),
			);
		}
	}

	return differences.filter((line) => !ignore?.test(line));
}
