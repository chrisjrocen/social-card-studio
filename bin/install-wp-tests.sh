#!/usr/bin/env bash
#
# Downloads WordPress and its PHPUnit library for the integration suite.
#
# Usage: bin/install-wp-tests.sh <version|latest> <directory> [plugin-slug ...]
#
# Any plugin slugs are downloaded from WordPress.org into the test site, so the suite
# can run against a real SEO plugin (see SCSTUDIO_SEO_PLUGIN in the test bootstrap).

set -euo pipefail

VERSION="${1:?WordPress version, for example 6.4 or latest}"
TARGET="${2:?Directory to install into}"
shift 2

mkdir -p "$TARGET"
TARGET="$(cd "$TARGET" && pwd)"

if [ ! -f "$TARGET/core/wp-settings.php" ]; then
	if [ "$VERSION" = latest ]; then
		url=https://wordpress.org/latest.tar.gz
	else
		url="https://wordpress.org/wordpress-$VERSION.tar.gz"
	fi

	mkdir -p "$TARGET/core"
	curl -fsSL --retry 3 "$url" | tar -xz --strip-components=1 -C "$TARGET/core"
fi

# The library must match core: it replaces parts of its bootstrap.
if [ ! -d "$TARGET/lib/vendor" ]; then
	core_version="$(php -r 'require $argv[1]; echo $wp_version;' "$TARGET/core/wp-includes/version.php")"
	mkdir -p "$TARGET/lib"
	composer require --quiet --no-interaction --working-dir="$TARGET/lib" \
		"wp-phpunit/wp-phpunit:${core_version%%-*}" ||
		composer require --quiet --no-interaction --working-dir="$TARGET/lib" \
			"wp-phpunit/wp-phpunit:$(echo "$core_version" | cut -d. -f1,2).*"
fi

for slug in "$@"; do
	if [ ! -d "$TARGET/core/wp-content/plugins/$slug" ]; then
		archive="$(mktemp)"
		curl -fsSL --retry 3 -o "$archive" "https://downloads.wordpress.org/plugin/$slug.latest-stable.zip"
		unzip -q "$archive" -d "$TARGET/core/wp-content/plugins"
		rm "$archive"
	fi
done

echo "WordPress is ready. Run: SCSTUDIO_WP_DIR=$TARGET composer test:integration"
