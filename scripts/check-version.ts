import { changelogErrors, entryPath, hasEntry } from "./helpers/changelog.ts";
import { findMismatches } from "./helpers/metadata.ts";
import { currentVersion } from "./helpers/version.ts";

const version = currentVersion();
const errors = findMismatches().map(
	({ file, declared, expected }) =>
		`${file} has "${declared ?? "nothing"}", expected "${expected}". Run pnpm sync:metadata.`,
);

if (!hasEntry(version)) {
	errors.push(`${entryPath(version)} is missing`);
}

errors.push(...changelogErrors());

if (errors.length > 0) {
	for (const error of errors) {
		console.error(`::error::${error}`);
	}
	process.exit(1);
}

console.log(`Every file follows version ${version} and plugin.config.json.`);
