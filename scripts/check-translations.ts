/**
 * Checks that the bundled pt_BR catalog translates every string of the template and that the
 * compiled .mo and JSON files match it. Run `pnpm make:translations` to fix what it reports.
 *
 * An optional freshly generated template supplies the script references, which the committed
 * one may have outdated: CI ignores them when it compares the templates.
 */
import { createHash } from "node:crypto";
import Fs from "node:fs";
import Path from "node:path";

import data from "../package.json";

const domain = data.name;
const locale = "pt_BR";
const languagesDir = "languages";
const potPath = Path.join(languagesDir, `${domain}.pot`);
const poPath = Path.join(languagesDir, `${domain}-${locale}.po`);
const moPath = Path.join(languagesDir, `${domain}-${locale}.mo`);

interface Entry {
	key: string;
	msgid: string;
	msgstr: string[];
	references: string[];
	fuzzy: boolean;
}

const unquote = (line: string): string => JSON.parse(line);

/**
 * Keys match the MO format: the context and the singular joined by \u0004, the plural after a NUL.
 */
function parsePo(path: string): Map<string, Entry> {
	const entries = new Map<string, Entry>();

	for (const block of Fs.readFileSync(path, "utf8").split(/\n\s*\n/)) {
		const fields: Record<string, string> = {};
		const references: string[] = [];
		let fuzzy = false;
		let current: string | null = null;

		for (const line of block.split("\n")) {
			if (line.startsWith("#:")) {
				references.push(...line.slice(2).trim().split(/\s+/));
			} else if (line.startsWith("#,")) {
				fuzzy ||= line.includes("fuzzy");
			} else if (line.startsWith("#~")) {
				current = null;
			} else {
				const field = line.match(
					/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?) (".*")$/,
				);

				if (field) {
					current = field[1];
					fields[current] = unquote(field[2]);
				} else if (current && line.startsWith('"')) {
					fields[current] += unquote(line);
				}
			}
		}

		if (fields.msgid === undefined || fields.msgid === "") {
			continue;
		}

		let key = fields.msgid;

		if (fields.msgctxt !== undefined) {
			key = `${fields.msgctxt}\u0004${key}`;
		}

		if (fields.msgid_plural !== undefined) {
			key = `${key}\u0000${fields.msgid_plural}`;
		}

		const msgstr =
			fields.msgstr !== undefined
				? [fields.msgstr]
				: Object.keys(fields)
						.filter((name) => name.startsWith("msgstr["))
						.sort()
						.map((name) => fields[name]);

		entries.set(key, { key, msgid: fields.msgid, msgstr, references, fuzzy });
	}

	return entries;
}

function parseMo(path: string): Map<string, string> {
	const buffer = Fs.readFileSync(path);
	const magic = buffer.readUInt32LE(0);
	const read =
		magic === 0x950412de ? buffer.readUInt32LE.bind(buffer) : buffer.readUInt32BE.bind(buffer);
	const count = read(8);
	const originals = read(12);
	const translations = read(16);
	const strings = new Map<string, string>();

	const at = (table: number, index: number): string => {
		const length = read(table + index * 8);
		const offset = read(table + index * 8 + 4);

		return buffer.toString("utf8", offset, offset + length);
	};

	for (let index = 0; index < count; index++) {
		const original = at(originals, index);

		if (original !== "") {
			strings.set(original, at(translations, index));
		}
	}

	return strings;
}

const isScript = (reference: string): boolean => reference.replace(/:\d+$/, "").endsWith(".js");

const isTranslated = (entry: Entry): boolean =>
	!entry.fuzzy && entry.msgstr.length > 0 && entry.msgstr.every((value) => value !== "");

const errors: string[] = [];
const pot = parsePo(potPath);
const po = parsePo(poPath);
const references = parsePo(process.argv[2] ?? potPath);

for (const [key, entry] of pot) {
	const translation = po.get(key);

	if (!translation) {
		errors.push(`${poPath}: missing "${entry.msgid}"`);
	} else if (!isTranslated(translation)) {
		errors.push(`${poPath}: untranslated "${entry.msgid}"`);
	}
}

for (const [key, entry] of po) {
	if (!pot.has(key)) {
		errors.push(`${poPath}: "${entry.msgid}" is no longer in the template`);
	}
}

const translated = [...po.values()].filter((entry) => pot.has(entry.key) && isTranslated(entry));

if (Fs.existsSync(moPath)) {
	const mo = parseMo(moPath);
	// make-mo leaves out the strings only scripts use: those live in the JSON files.
	const expected = new Map(
		translated
			.filter(
				(entry) =>
					entry.references.length === 0 || entry.references.some((ref) => !isScript(ref)),
			)
			.map((entry) => [entry.key, entry.msgstr.join("\u0000")]),
	);
	const stale =
		mo.size !== expected.size || [...expected].some(([key, value]) => mo.get(key) !== value);

	if (stale) {
		errors.push(`${moPath} does not match ${poPath}`);
	}
} else {
	errors.push(`${moPath} is missing`);
}

// WordPress looks up a script's translations by the md5 of its path relative to the plugin.
const expectedJson = new Map<string, Map<string, string[]>>();

for (const entry of translated) {
	for (const reference of references.get(entry.key)?.references ?? entry.references) {
		if (!isScript(reference)) {
			continue;
		}

		const file = reference.replace(/:\d+$/, "");

		const name = `${domain}-${locale}-${createHash("md5").update(file).digest("hex")}.json`;
		const messages = expectedJson.get(name) ?? new Map<string, string[]>();

		messages.set(entry.key, entry.msgstr);
		expectedJson.set(name, messages);
	}
}

const jsonFiles = Fs.readdirSync(languagesDir).filter(
	(name) => name.startsWith(`${domain}-${locale}-`) && name.endsWith(".json"),
);

for (const name of jsonFiles) {
	if (!expectedJson.has(name)) {
		errors.push(`${Path.join(languagesDir, name)} matches no script in ${poPath}`);
	}
}

for (const [name, messages] of expectedJson) {
	const path = Path.join(languagesDir, name);

	if (!Fs.existsSync(path)) {
		errors.push(`${path} is missing`);
		continue;
	}

	const json = JSON.parse(Fs.readFileSync(path, "utf8"));
	const actual: Record<string, string[]> = json.locale_data?.[json.domain] ?? {};
	const keys = Object.keys(actual).filter((key) => key !== "");
	const stale =
		keys.length !== messages.size ||
		[...messages].some(([key, value]) => JSON.stringify(actual[key]) !== JSON.stringify(value));

	if (stale) {
		errors.push(`${path} does not match ${poPath}`);
	}
}

if (errors.length > 0) {
	console.error(errors.join("\n"));
	console.error(
		`\n${errors.length} problem(s). Translate them in ${poPath} and run pnpm make:translations.`,
	);
	process.exit(1);
}

console.log(
	`${poPath}: ${pot.size} strings translated, .mo and ${expectedJson.size} JSON files up to date.`,
);
