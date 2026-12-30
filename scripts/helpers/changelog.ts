import Fs from "node:fs";
import Path from "node:path";
import { readFile, rootDir } from "./version.ts";

const changelogDir = "changelog";

/** What readme.txt has in the repository, in the place of the entries. */
const placeholder = "<!-- pnpm export writes changelog/*.md here. -->";

export const entryPath = (version: string): string => `${changelogDir}/${version}.md`;

export const hasEntry = (version: string): boolean =>
	Fs.existsSync(Path.join(rootDir, entryPath(version)));

/** Newest first: WordPress.org cuts a long changelog at the end. */
const versions = (): string[] =>
	Fs.readdirSync(Path.join(rootDir, changelogDir))
		.map((file) => file.replace(/\.md$/, ""))
		.sort((a, b) => b.localeCompare(a, "en", { numeric: true }));

const readEntry = (version: string): string => readFile(entryPath(version)).trim();

/** Anything but a list item could end the entry, or the section, in the format of readme.txt. */
export const changelogErrors = (): string[] =>
	versions().flatMap((version) => {
		if (!/^\d+\.\d+\.\d+$/.test(version)) {
			return [`${changelogDir}/${version} is not named X.Y.Z.md`];
		}

		const entry = readEntry(version);

		if (entry === "") {
			return [`${entryPath(version)} is empty`];
		}

		return entry
			.split("\n")
			.filter((line) => !/^\* \S/.test(line))
			.map((line) => `${entryPath(version)}: every line must start with "* ", not "${line}"`);
	});

export const fillChangelog = (readme: string): string => {
	if (!readme.includes(placeholder)) {
		throw new Error(`readme.txt has no "${placeholder}"`);
	}

	const entries = versions().map((version) => `= ${version} =\n${readEntry(version)}`);

	// A function, because the texts may have the $ patterns of replace().
	return readme.replace(placeholder, () => entries.join("\n\n"));
};
