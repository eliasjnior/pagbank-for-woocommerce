/**
 * Compiles the bundled pt_BR catalog into what WordPress loads: the .mo for the PHP strings and
 * one JSON file per script, as `wp i18n make-mo` and `wp i18n make-json` would.
 */
import Fs from "node:fs";
import Path from "node:path";

import {
	belongsInMo,
	domain,
	type Entry,
	isScript,
	isTranslated,
	languagesDir,
	locale,
	moPath,
	parsePo,
	poPath,
	scriptJsonName,
} from "./helpers/translations.ts";
import { phpJsonEncode } from "./helpers/version.ts";

function buildMo(headers: Record<string, string>, entries: Entry[]): Buffer {
	const header = Object.entries(headers)
		.map(([name, value]) => `${name}: ${value}`)
		.join("\n");
	const messages = [
		["", header],
		...entries.map((entry) => [entry.key, entry.msgstr.join("\u0000")]),
	]
		.map(([original, translation]) => [Buffer.from(original), Buffer.from(translation)])
		.sort(([a], [b]) => Buffer.compare(a, b));

	const count = messages.length;
	const originalsTable = 28;
	const translationsTable = originalsTable + count * 8;
	let offset = translationsTable + count * 8;
	const tables = Buffer.alloc(offset);

	tables.writeUInt32LE(0x950412de, 0);
	tables.writeUInt32LE(0, 4);
	tables.writeUInt32LE(count, 8);
	tables.writeUInt32LE(originalsTable, 12);
	tables.writeUInt32LE(translationsTable, 16);
	tables.writeUInt32LE(0, 20);
	tables.writeUInt32LE(offset, 24);

	const strings: Buffer[] = [];

	for (const [column, table] of [
		[0, originalsTable],
		[1, translationsTable],
	]) {
		messages.forEach((message, index) => {
			const value = message[column];

			tables.writeUInt32LE(value.length, table + index * 8);
			tables.writeUInt32LE(offset, table + index * 8 + 4);
			strings.push(value, Buffer.from([0]));
			offset += value.length + 1;
		});
	}

	return Buffer.concat([tables, ...strings]);
}

const { headers, entries } = parsePo(poPath);
const translated = [...entries.values()].filter(isTranslated);

Fs.writeFileSync(moPath, buildMo(headers, translated.filter(belongsInMo)));

const scripts = new Map<string, Record<string, string[]>>();

for (const entry of translated) {
	for (const file of entry.files.filter(isScript)) {
		const messages = scripts.get(file) ?? {};

		// Jed keys carry the context but not the plural.
		messages[entry.key.split("\u0000")[0]] = entry.msgstr;
		scripts.set(file, messages);
	}
}

for (const name of Fs.readdirSync(languagesDir)) {
	if (name.startsWith(`${domain}-${locale}-`) && name.endsWith(".json")) {
		Fs.rmSync(Path.join(languagesDir, name));
	}
}

for (const [file, messages] of scripts) {
	const json = {
		"translation-revision-date": headers["PO-Revision-Date"] ?? "",
		generator: "scripts/compile-translations.ts",
		source: file,
		domain: "messages",
		locale_data: {
			messages: {
				"": {
					domain: "messages",
					lang: headers.Language ?? locale,
					"plural-forms": headers["Plural-Forms"] ?? "nplurals=2; plural=(n > 1);",
				},
				...messages,
			},
		},
	};

	Fs.writeFileSync(Path.join(languagesDir, scriptJsonName(file)), phpJsonEncode(json));
}

console.log(`${poPath}: compiled ${moPath} and ${scripts.size} script JSON files.`);
