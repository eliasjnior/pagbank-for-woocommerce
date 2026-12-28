/**
 * Rewrites the `#:` references of the template to one per file, without line numbers, so the
 * catalog merged from it only changes when a string does, not whenever code shifts a line.
 */
import Fs from "node:fs";

import { potPath } from "./helpers/translations.ts";

const blocks = Fs.readFileSync(potPath, "utf8")
	.split("\n\n")
	.map((block) => {
		const lines = block.split("\n");
		const files = [
			...new Set(
				lines
					.filter((line) => line.startsWith("#:"))
					.flatMap((line) => line.slice(2).trim().split(/\s+/))
					.map((reference) => reference.replace(/:\d+$/, "")),
			),
		];
		const first = lines.findIndex((line) => line.startsWith("#:"));

		if (first === -1) {
			return block;
		}

		const rest = lines.filter((line) => !line.startsWith("#:"));
		rest.splice(first, 0, ...files.map((file) => `#: ${file}`));

		return rest.join("\n");
	});

Fs.writeFileSync(potPath, blocks.join("\n\n"));
