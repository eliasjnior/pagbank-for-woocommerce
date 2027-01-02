#!/usr/bin/env bash
# Prepares a new worktree for work: code index, ports and dependencies. Orca runs it on creation.
# It starts no stack; `pnpm run setup` does that when a task needs WordPress.
set -euo pipefail

cd "$(dirname "$0")/.."

./scripts/worktree-codegraph.sh

# Cloned from the main checkout so Composer, which runs without a cache, only fetches what this
# branch changed. pnpm already links node_modules from its store.
main_root="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")"
for dir in vendor certs; do
	if [ -d "$main_root/$dir" ] && [ ! -e "$dir" ]; then
		if [ "$(uname)" = Darwin ]; then
			cp -cpR "$main_root/$dir" "$dir"
		else
			cp -a --reflink=auto "$main_root/$dir" "$dir"
		fi
	fi
done

pnpm install --frozen-lockfile

# Before Composer, whose container belongs to the Compose project named in .env.
pnpm worktree:env
./scripts/composer.sh install
