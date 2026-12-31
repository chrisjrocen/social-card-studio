#!/usr/bin/env bash
#
# Publishes the plugin built by bin/build-zip.sh to a WordPress.org SVN repository:
# trunk, the listing images and the version's tag, in one commit.
#
# Usage: SVN_USERNAME=... SVN_PASSWORD=... bin/deploy-svn.sh [--dry-run] [svn-url]
set -euo pipefail

cd "$(dirname "$0")/.."

slug=social-card-studio
source="dist/package/$slug"

dry_run=
if [ "${1:-}" = --dry-run ]; then
	dry_run=1
	shift
fi
url=${1:-https://plugins.svn.wordpress.org/$slug}

version=$(sed -n 's/^ \* Version: *//p' "$source/$slug.php")
if ! [[ $version =~ ^[0-9]+(\.[0-9]+)+$ ]]; then
	echo "No usable version in $source/$slug.php. Run bin/build-zip.sh first." >&2
	exit 1
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

svn checkout -q --non-interactive --depth immediates "$url" "$work"
for folder in trunk assets tags; do
	[ -d "$work/$folder" ] || svn mkdir -q "$work/$folder"
done
svn update -q --non-interactive --set-depth infinity "$work/trunk" "$work/assets"
svn update -q --non-interactive --set-depth immediates "$work/tags"

# WordPress.org does not allow a released version to change.
if [ -e "$work/tags/$version" ]; then
	echo "Version $version is already on WordPress.org. Release a new version instead." >&2
	exit 1
fi

rsync -rc --delete --exclude=.svn "$source/" "$work/trunk/"
rsync -rc --delete --exclude=.svn .wordpress-org/ "$work/assets/"

# "@" at the end keeps svn from reading an "@" in a file name as a revision.
svn status "$work/trunk" "$work/assets" | sed -n 's/^! \{7\}//p' | while IFS= read -r file; do
	svn delete -q --force "$file@"
done
svn add -q --force --no-ignore "$work/trunk" "$work/assets"

# Without a type, browsers download the listing images instead of showing them.
find "$work/assets" -name '*.png' -not -path '*/.svn/*' -exec svn propset -q svn:mime-type image/png {} +

svn copy -q "$work/trunk" "$work/tags/$version"

echo "Changes for version $version:"
svn status "$work" | grep -v "/tags/$version/" | sed "s#$work/##"

if [ -n "$dry_run" ]; then
	echo 'Dry run: nothing was published.'
	exit 0
fi

login=()
if [ -n "${SVN_USERNAME:-}" ]; then
	login=(--username "$SVN_USERNAME" --password-from-stdin)
fi
svn commit --non-interactive --no-auth-cache "${login[@]}" -m "Release $version" "$work" <<< "${SVN_PASSWORD:-}"

echo "Published $version to $url."
