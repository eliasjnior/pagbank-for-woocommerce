/**
 * Checks that the bundled pt_BR catalog translates every string of a template generated from the
 * current code, and that its references still place each string in the right .mo and script JSON
 * files. Run `pnpm make:translations` to fix what it reports.
 *
 * Usage: check-translations.ts [template], by default the one `pnpm make:pot` writes.
 */
import Fs from "node:fs";

import {
	belongsInMo,
	isScript,
	isTranslated,
	parsePo,
	poPath,
	potPath,
} from "./helpers/translations.ts";

const templatePath = process.argv[2] ?? potPath;

if (!Fs.existsSync(templatePath)) {
	console.error(`${templatePath} is missing. Run pnpm make:pot first.`);
	process.exit(1);
}

const pot = parsePo(templatePath).entries;
const po = parsePo(poPath).entries;
const errors: string[] = [];
const scripts = (files: string[]): string => files.filter(isScript).sort().join(" ");

for (const [key, entry] of pot) {
	const translation = po.get(key);

	if (!translation) {
		errors.push(`missing "${entry.msgid}"`);
	} else if (!isTranslated(translation)) {
		errors.push(`untranslated "${entry.msgid}"`);
	} else if (
		scripts(translation.files) !== scripts(entry.files) ||
		belongsInMo(translation) !== belongsInMo(entry)
	) {
		errors.push(`outdated references for "${entry.msgid}"`);
	}
}

for (const [key, entry] of po) {
	if (!pot.has(key)) {
		errors.push(`"${entry.msgid}" is no longer in the template`);
	}
}

if (errors.length > 0) {
	console.error(errors.map((error) => `${poPath}: ${error}`).join("\n"));
	console.error(
		`\n${errors.length} problem(s). Run pnpm make:translations and translate what it lists in ${poPath}.`,
	);
	process.exit(1);
}

console.log(`${poPath}: all ${pot.size} strings of ${templatePath} translated.`);
