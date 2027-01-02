import Fs from "node:fs";
import Path, { dirname } from "node:path";
import { fileURLToPath } from "node:url";
import JSZip from "jszip";

import data from "../package.json";
import { fillChangelog } from "./helpers/changelog.ts";

const __dirname = dirname(fileURLToPath(import.meta.url));

const exportFileName = `${data.name}-${data.version}.zip`;

/**
 * Files and directories to include in the bundle.
 * Use trailing slash for directories (e.g., "dist/").
 */
const filesToInclude = [
	"dist/",
	"languages/",
	"src/core/",
	"src/templates/",
	"vendor/",
	"composer.json",
	"pagbank-for-woocommerce.php",
	"readme.txt",
];

/**
 * Composer leaves temporary downloads (tmp-*.zip, tmp-*.zip~) and extraction
 * folders inside vendor/composer/ when an install is interrupted. Composer
 * itself only writes plain files there, so any subfolder is a leftover.
 */
const isComposerLeftover = (filePath: string): boolean => {
	if (!filePath.startsWith("vendor/composer/")) {
		return false;
	}

	const relative = filePath.slice("vendor/composer/".length);

	return relative.includes("/") || relative.startsWith("tmp-");
};

/**
 * Dependencies ship their own tooling: dotfiles (.gitignore, .php-cs-fixer.dist.php,
 * .phpstorm.meta.php) and CLI proxies in vendor/bin/ that nothing loads at runtime.
 * The .pot only exists where `pnpm make:pot` ran, so leaving it out keeps the zip reproducible.
 */
const isDevelopmentFile = (filePath: string): boolean =>
	filePath.split("/").some((segment) => segment.startsWith(".")) ||
	filePath.startsWith("vendor/bin/") ||
	filePath.endsWith(".pot");

const getEntries = (dir: string): string[] => {
	if (!Fs.existsSync(dir)) {
		return [];
	}

	let foundEntries: string[] = [];
	const entries = Fs.readdirSync(dir);

	for (const entry of entries) {
		const path = Path.resolve(dir, entry);
		const stat = Fs.lstatSync(path);

		if (stat.isDirectory()) {
			const directoryEntries = getEntries(path);
			foundEntries = [...foundEntries, ...directoryEntries];
		} else {
			foundEntries = [...foundEntries, path];
		}
	}

	return foundEntries;
};

async function createZip() {
	const zipper = new JSZip();
	const rootDir = Path.resolve(__dirname, "..");
	const allFiles = getEntries(rootDir);

	// Add a folder with the plugin name
	const folder = zipper.folder(data.name);

	if (folder == null) {
		throw new Error("Could not create folder");
	}

	let fileCount = 0;

	// Add only files that match the include patterns
	for (const file of allFiles) {
		const filePath = file.slice(rootDir.length + 1);

		// Check if file should be included
		const shouldInclude =
			!isDevelopmentFile(filePath) &&
			!isComposerLeftover(filePath) &&
			filesToInclude.some((include) => filePath.startsWith(include));

		if (shouldInclude) {
			const contents = Fs.readFileSync(file);

			folder.file(
				filePath,
				filePath === "readme.txt" ? fillChangelog(contents.toString()) : contents,
			);
			fileCount++;
		}
	}

	console.log(`Adding ${fileCount} files to zip...`);

	// Create build directory
	if (!Fs.existsSync("build")) {
		Fs.mkdirSync("build");
	}

	const exportPath = `build/${exportFileName}`;

	// Generate the zip
	await new Promise<void>((resolve, reject) => {
		zipper
			.generateNodeStream({
				type: "nodebuffer",
				compression: "DEFLATE",
				compressionOptions: { level: 9 },
				streamFiles: true,
			})
			.pipe(Fs.createWriteStream(exportPath))
			.on("finish", () => {
				console.log(`Zip file created: ${exportPath}`);
				resolve();
			})
			.on("error", (err) => {
				reject(err);
			});
	});
}

createZip().catch((err) => {
	console.error("Failed to create zip:", err);
	process.exit(1);
});
