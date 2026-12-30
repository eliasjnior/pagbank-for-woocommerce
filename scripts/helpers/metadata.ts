import { composerContentHash, currentVersion, readFile, writeFile } from "./version.ts";

interface PluginConfig {
	wordpress: { min: string; tested: string };
	woocommerce: { min: string; tested: string };
	/** Every supported version, oldest first. */
	php: string[];
}

interface Declaration {
	file: string;
	/** The capture group is what the file declares. */
	pattern: RegExp;
	value: string;
}

export interface Mismatch {
	file: string;
	declared: string | undefined;
	expected: string;
}

/** Every place that repeats the version of package.json or something of plugin.config.json. */
const getDeclarations = (): Declaration[] => {
	const { wordpress, woocommerce, php }: PluginConfig = JSON.parse(
		readFile("plugin.config.json"),
	);
	const version = currentVersion();
	const minPhp = php[0];
	const maxPhp = php[php.length - 1];
	const [major, minor] = minPhp.split(".").map(Number);
	const [maxMajor, maxMinor] = maxPhp.split(".").map(Number);

	const declarations: Record<string, Array<[pattern: RegExp, value: string]>> = {
		"composer.json": [
			[/^ {4}"version": "([^"]+)"/m, version],
			[/^ {8}"php": "(>[^"]+)"/m, `>=${minPhp} <${maxMajor}.${maxMinor + 1}`],
			[/^ {12}"php": "([^"]+)"/m, minPhp],
		],
		"pagbank-for-woocommerce.php": [
			[/^ \* Version: (\S+)$/m, version],
			[/define\( 'PAGBANK_WOOCOMMERCE_VERSION', '([^']+)' \)/, version],
			[/^ \* Requires at least: (\S+)$/m, wordpress.min],
			[/^ \* Requires PHP: (\S+)$/m, minPhp],
			[/^ \* WC requires at least: (\S+)$/m, woocommerce.min],
			[/^ \* WC tested up to: (\S+)$/m, woocommerce.tested],
		],
		"phpstan-bootstrap.php": [
			[/define\( 'PAGBANK_WOOCOMMERCE_VERSION', '([^']+)' \)/, version],
		],
		"readme.txt": [
			[/^Stable tag: (\S+)$/m, version],
			[/^Requires at least: (\S+)$/m, wordpress.min],
			[/^Tested up to: (\S+)$/m, wordpress.tested],
			[/^Requires PHP: (\S+)$/m, minPhp],
			[/^\* WordPress (\S+) or later/m, wordpress.min],
			[/^\* WooCommerce (\S+) or later/m, woocommerce.min],
			[/^\* PHP (.+)$/m, `${minPhp} to ${maxPhp}`],
		],
		"README.md": [
			[/^\| PHP \| (.+) \|$/m, `${minPhp} to ${maxPhp}`],
			[/^\| WordPress \| (.+) \|$/m, `${wordpress.min}+`],
			[/^\| WooCommerce \| (.+) \|$/m, `${woocommerce.min}+`],
		],
		".phpcs.xml": [
			[/name="minimum_supported_wp_version" value="([^"]+)"/, wordpress.min],
			[/name="testVersion" value="([^"]+)"/, `${minPhp}-`],
			[/name="php_version" value="([^"]+)"/, String(major * 10000 + minor * 100)],
		],
	};

	return Object.entries(declarations).flatMap(([file, entries]) =>
		entries.map(([pattern, value]) => ({ file, pattern, value })),
	);
};

const lockHash = /"content-hash": "([0-9a-f]+)"/;

export const findMismatches = (): Mismatch[] =>
	[
		...getDeclarations(),
		{
			file: "composer.lock",
			pattern: lockHash,
			value: composerContentHash(readFile("composer.json")),
		},
	]
		.map(({ file, pattern, value }) => ({
			file,
			declared: readFile(file).match(pattern)?.[1],
			expected: value,
		}))
		.filter(({ declared, expected }) => declared !== expected);

const write = ({ file, pattern, value }: Declaration): void => {
	const contents = readFile(file);
	const range = contents.match(new RegExp(pattern, `${pattern.flags}d`))?.indices?.[1];

	if (!range) {
		throw new Error(`${file} has nothing like ${pattern}`);
	}

	writeFile(file, contents.slice(0, range[0]) + value + contents.slice(range[1]));
};

export const syncMetadata = (): void => {
	getDeclarations().forEach(write);

	// After composer.json has its new values.
	write({
		file: "composer.lock",
		pattern: lockHash,
		value: composerContentHash(readFile("composer.json")),
	});
};
