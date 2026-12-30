import { entryPath, hasEntry } from "./helpers/changelog.ts";
import { syncMetadata } from "./helpers/metadata.ts";
import { currentVersion, readFile, writeFile } from "./helpers/version.ts";

const usage = "Usage: pnpm bump <major|minor|patch|X.Y.Z>";

const parse = (version: string): number[] | null =>
	/^\d+\.\d+\.\d+$/.test(version) ? version.split(".").map(Number) : null;

const isNewer = (next: number[], current: number[]): boolean => {
	const index = next.findIndex((part, i) => part !== current[i]);

	return index !== -1 && next[index] > current[index];
};

const resolveNext = (current: string, argument: string | undefined): string => {
	const [major, minor, patch] = parse(current) ?? [];

	switch (argument) {
		case "major":
			return `${major + 1}.0.0`;
		case "minor":
			return `${major}.${minor + 1}.0`;
		case "patch":
			return `${major}.${minor}.${patch + 1}`;
		default:
			return argument ?? "";
	}
};

const current = currentVersion();
const next = resolveNext(current, process.argv[2]);
const nextParts = parse(next);
const currentParts = parse(current);

if (!nextParts || !currentParts) {
	console.error(usage);
	process.exit(1);
}

if (!isNewer(nextParts, currentParts)) {
	console.error(`${next} must be newer than the current version ${current}.`);
	process.exit(1);
}

writeFile(
	"package.json",
	readFile("package.json").replace(`"version": "${current}"`, `"version": "${next}"`),
);
syncMetadata();

if (!hasEntry(next)) {
	writeFile(entryPath(next), "");
}

console.log(`Bumped ${current} to ${next}.`);
console.log(`Next: list the changes in ${entryPath(next)}, one "* " item per line.`);
