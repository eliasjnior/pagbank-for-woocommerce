#!/usr/bin/env bash
# Makes trunk/ and assets/ of the plugin's WordPress.org repository equal to local folders, in one commit.
# Usage: wordpress-org-commit.sh [--dry-run] [--trunk <folder>] [--assets <folder>] <message>
# SVN_URL is the repository. Committing also needs SVN_USERNAME and SVN_PASSWORD.
set -euo pipefail

dry_run=false
message=
declare -A sources=()

while [ $# -gt 0 ]; do
	case $1 in
		--dry-run) dry_run=true ;;
		--trunk | --assets)
			sources[${1#--}]=${2:?"$1 needs a folder"}
			shift
			;;
		*) message=$1 ;;
	esac
	shift
done

: "${SVN_URL:?}" "${message:?"missing the commit message"}"

# rsync --delete with an empty source would empty what WordPress.org serves.
for target in "${!sources[@]}"; do
	if [ -z "$(ls -A "${sources[$target]}")" ]; then
		echo "::error::${sources[$target]} is empty."
		exit 1
	fi
done

if [ ${#sources[@]} -eq 0 ]; then
	echo "::error::Nothing to update: pass --trunk, --assets or both."
	exit 1
fi

copy=$(mktemp -d)
trap 'rm -rf "$copy"' EXIT

svn checkout --quiet --non-interactive --depth empty "$SVN_URL" "$copy"

for target in "${!sources[@]}"; do
	svn update --quiet --non-interactive --set-depth infinity "$copy/$target"
	rsync --recursive --checksum --delete "${sources[$target]}/" "$copy/$target/"
done

cd "$copy"

# --no-ignore: svn's default global-ignores would silently leave matching files out.
for target in "${!sources[@]}"; do
	svn add --quiet --force --no-ignore "$target"
done

# The trailing @ keeps svn from reading an @ in the name as a revision.
svn status | sed -n 's/^!  *//p' | while IFS= read -r path; do
	svn delete --quiet --force "$path@"
done

if [ -n "${sources[assets]:-}" ]; then
	# Without it, browsers may download the images instead of showing them.
	find assets -name '*.png' -exec svn propset --quiet svn:mime-type image/png {} +
fi

changes=$(svn status)

if [ -z "$changes" ]; then
	echo "WordPress.org already has these files."
	[ -z "${GITHUB_STEP_SUMMARY:-}" ] || echo "WordPress.org already has these files." >> "$GITHUB_STEP_SUMMARY"
	exit 0
fi

echo "$changes"

if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
	{
		[ "$dry_run" = true ] && echo "### Would change on WordPress.org" || echo "### Changed on WordPress.org"
		echo
		echo "A: added, M: modified, D: deleted."
		echo
		echo '```'
		# GitHub drops a summary over 1 MB.
		head -n 1000 <<< "$changes"
		echo '```'
	} >> "$GITHUB_STEP_SUMMARY"
fi

if [ "$dry_run" = true ]; then
	exit 0
fi

printf '%s' "${SVN_PASSWORD:?}" | svn commit \
	--message "$message" \
	--non-interactive \
	--no-auth-cache \
	--username "${SVN_USERNAME:?}" \
	--password-from-stdin
