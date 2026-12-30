#!/usr/bin/env bash
# Checks that a pull request may go from HEAD into BASE. CI runs it on the merge of both.
set -euo pipefail

# v2.1.0 was opened before release branches got their prefix.
release='^(release/[0-9]+\.[0-9]+\.[0-9]+|v2\.1\.0)$'
typed='^((feat|fix|docs|style|refactor|perf|test|build|ci|chore|revert)/[a-z0-9][a-z0-9._-]*|renovate/.+)$'
direct='^(docs|test|build|ci|chore)/[a-z0-9][a-z0-9._-]*$'
# What changes the plugin stores install. Between releases, the default branch holds the released one.
shipped='^(src|languages|changelog)/|^pagbank-for-woocommerce\.php$|^readme\.txt$|^composer\.(json|lock)$|^pnpm-lock\.yaml$'

fail() {
	echo "::error::$1"
	exit 1
}

if [ "$BASE" != "$DEFAULT_BRANCH" ]; then
	if [[ $BASE =~ $release || $BASE =~ $typed ]] && [[ ! $HEAD =~ $typed ]]; then
		fail "Pull requests into $BASE must come from <type>/<name>, e.g. feat/pix-refunds or fix/boleto-email, not $HEAD."
	fi
	exit 0
fi

if [[ $HEAD =~ $release ]]; then
	version=$(jq -r .version package.json)
	if [ "${HEAD##*[/v]}" != "$version" ]; then
		fail "$HEAD holds version $version in package.json. Run pnpm bump ${HEAD##*[/v]}."
	fi
	exit 0
fi

if [[ ! $HEAD =~ $direct ]]; then
	fail "Pull requests into $BASE must come from release/X.Y.Z, or from docs/, test/, build/, ci/ or chore/ when the plugin does not change, not $HEAD."
fi

git fetch -q --depth=1 origin "$BASE_SHA"
files=$(git diff --name-only "$BASE_SHA" HEAD)

if changed=$(grep -E "$shipped" <<< "$files"); then
	echo "$changed"
	fail "These files change the plugin, so they reach $BASE through a release/X.Y.Z branch."
fi
