#!/usr/bin/env bash
#
# Builds the plugin as it is published: dist/social-card-studio.zip, holding what git
# tracks minus .distignore, plus the built editor script and the runtime dependencies.
#
# Usage: bin/build-zip.sh
set -euo pipefail

cd "$(dirname "$0")/.."

slug=social-card-studio
target="dist/package/$slug"

version=$(sed -n 's/^ \* Version: *//p' "$slug.php")
constant=$(sed -n "s/^define( 'SCSTUDIO_VERSION', '\(.*\)' );/\1/p" "$slug.php")
stable=$(sed -n 's/^Stable tag: *//p' readme.txt)

if [ "$version" != "$constant" ] || [ "$version" != "$stable" ]; then
	echo "Versions differ: header $version, constant $constant, readme.txt $stable." >&2
	exit 1
fi

rm -rf dist
mkdir -p "$target"

git ls-files -z | rsync -a --from0 --files-from=- ./ dist/source/
rsync -a --exclude-from=.distignore dist/source/ "$target/"

# Built from a clean copy, so nothing left over in a working directory gets published.
( cd dist/source/editor && npm ci --no-audit --no-fund && npm run build )
cp -R dist/source/build "$target/build"

cp composer.lock "$target/"
composer install --working-dir="$target" --no-dev --optimize-autoloader --prefer-dist --no-interaction --no-progress
rm "$target/composer.lock"

rm -rf dist/source
( cd dist/package && zip -qr "../$slug.zip" "$slug" )

echo "Built dist/$slug.zip, version $version, $(du -h "dist/$slug.zip" | cut -f1)."
