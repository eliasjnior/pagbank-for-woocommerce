#!/usr/bin/env bash
# Releases what a worktree's stack leaves behind, so the worktree folder can be deleted.
# Worktrunk (`wt remove`) and Orca run it before deleting a worktree.
set -euo pipefail

cd "$(dirname "$0")/.."

# The main checkout's site is not disposable.
if [ "$(git rev-parse --path-format=absolute --git-dir)" = "$(git rev-parse --path-format=absolute --git-common-dir)" ]; then
	echo "worktree-remove: refusing to run in the main checkout." >&2
	exit 1
fi

docker compose down --volumes --remove-orphans || true

# A stack that has not started since its entrypoint began handing wp/ and logs/ to the host user
# still leaves them owned by www-data (33) and root.
if ! rm -rf wp logs 2>/dev/null; then
	docker run --rm -v "$PWD:/worktree" alpine rm -rf /worktree/wp /worktree/logs
fi
