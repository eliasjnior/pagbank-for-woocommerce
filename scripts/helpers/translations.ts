import { createHash } from "node:crypto";
import Fs from "node:fs";
import Path from "node:path";

import data from "../../package.json";

export const domain = data.name;
export const locale = "pt_BR";
export const languagesDir = "languages";
export const potPath = Path.join(languagesDir, `${domain}.pot`);
export const poPath = Path.join(languagesDir, `${domain}-${locale}.po`);
export const moPath = Path.join(languagesDir, `${domain}-${locale}.mo`);

export interface Entry {
	/** The MO key: the context and the singular joined by \u0004, the plural after a NUL. */
	key: string;
	msgid: string;
	msgstr: string[];
	/** Referenced files, without line numbers. */
	files: string[];
	fuzzy: boolean;
}

export interface Catalog {
	headers: Record<string, string>;
	entries: Map<string, Entry>;
}

const unquote = (line: string): string => JSON.parse(line);

export function parsePo(path: string): Catalog {
	const headers: Record<string, string> = {};
	const entries = new Map<string, Entry>();

	for (const block of Fs.readFileSync(path, "utf8").split(/\n\s*\n/)) {
		const fields: Record<string, string> = {};
		const files = new Set<string>();
		let fuzzy = false;
		let current: string | null = null;

		for (const line of block.split("\n")) {
			if (line.startsWith("#:")) {
				for (const reference of line.slice(2).trim().split(/\s+/)) {
					files.add(reference.replace(/:\d+$/, ""));
				}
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

		if (fields.msgid === undefined) {
			continue;
		}

		if (fields.msgid === "") {
			for (const header of (fields.msgstr ?? "").split("\n")) {
				const separator = header.indexOf(":");

				if (separator > 0) {
					headers[header.slice(0, separator)] = header.slice(separator + 1).trim();
				}
			}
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

		entries.set(key, { key, msgid: fields.msgid, msgstr, files: [...files], fuzzy });
	}

	return { headers, entries };
}

export const isScript = (file: string): boolean => file.endsWith(".js");

export const isTranslated = (entry: Entry): boolean =>
	!entry.fuzzy && entry.msgstr.length > 0 && entry.msgstr.every((value) => value !== "");

/** Like `wp i18n make-mo`, the .mo leaves out the strings only scripts use. */
export const belongsInMo = (entry: Entry): boolean =>
	entry.files.length === 0 || entry.files.some((file) => !isScript(file));

/** WordPress looks up a script's translations by the md5 of its path relative to the plugin. */
export const scriptJsonName = (file: string): string =>
	`${domain}-${locale}-${createHash("md5").update(file).digest("hex")}.json`;
