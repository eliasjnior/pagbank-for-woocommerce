#!/usr/bin/env bash
# Builds the CodeGraph index of a new worktree. Worktrunk and Orca run it when they create one.
# CodeGraph is optional, so a missing CLI or a failed index never blocks the worktree.
set -euo pipefail

cd "$(dirname "$0")/.."

if ! command -v codegraph >/dev/null 2>&1 || [ -f .codegraph/codegraph.db ]; then
	exit 0
fi

codegraph init --yes --local-only || echo "worktree-codegraph: indexing failed; run 'codegraph init' to retry." >&2
