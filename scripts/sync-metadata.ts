import { findMismatches, syncMetadata } from "./helpers/metadata.ts";

const mismatches = findMismatches();

syncMetadata();

for (const { file, declared, expected } of mismatches) {
	console.log(`${file}: ${declared} is now ${expected}`);
}

console.log("Every file follows package.json and plugin.config.json.");
