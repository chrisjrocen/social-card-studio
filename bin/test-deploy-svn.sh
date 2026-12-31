#!/usr/bin/env bash
#
# Rehearses bin/deploy-svn.sh against a throwaway SVN repository on this machine.
# Needs svn, and the plugin built by bin/build-zip.sh.
set -euo pipefail

cd "$(dirname "$0")/.."

slug=social-card-studio
version=$(sed -n 's/^ \* Version: *//p' "dist/package/$slug/$slug.php")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

fail() {
	echo "FAILED: $1" >&2
	exit 1
}

# As WordPress.org creates it, with leftovers of an older release.
svnadmin create "$work/repo"
url="file://$work/repo"
svn mkdir -q -m 'Set up' "$url/trunk" "$url/tags" "$url/assets"
svn checkout -q "$url/trunk" "$work/old"
echo old > "$work/old/removed file@2x.txt"
echo old > "$work/old/readme.txt"
svn add -q "$work/old/removed file@2x.txt@" "$work/old/readme.txt"
svn commit -q -m 'Older release' "$work/old"

bin/deploy-svn.sh --dry-run "$url" > /dev/null
[ "$(svnlook youngest "$work/repo")" = 2 ] || fail 'a dry run published something'

bin/deploy-svn.sh "$url"
[ "$(svnlook youngest "$work/repo")" = 3 ] || fail 'the release is not one commit'

svn export -q "$url" "$work/out"
diff -r "dist/package/$slug" "$work/out/trunk" || fail 'trunk differs from the package'
diff -r "dist/package/$slug" "$work/out/tags/$version" || fail 'the tag differs from the package'
diff -r .wordpress-org "$work/out/assets" || fail 'the listing images differ'
[ "$(svn propget svn:mime-type "$url/assets/icon-256x256.png")" = image/png ] || fail 'images have no type'

if bin/deploy-svn.sh "$url" 2> /dev/null; then
	fail 'a published version was published again'
fi

echo "OK: rehearsed the release of $version."
