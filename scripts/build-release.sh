#!/usr/bin/env bash
# Builds the WordPress.org release ZIP on Linux or macOS.
#
# Mirrors scripts/build-phase1-release.ps1: the same exclusions, the same
# root allow-list and the same forbidden-path check, so either script produces
# an archive with the same entries.
#
# Usage: scripts/build-release.sh [output-directory]

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
slug='whitestudio-ai-site-assistant'
out="${1:-$root/dist}"
manifest="$root/$slug.php"

[ -f "$manifest" ] || { echo "Plugin manifest not found: $manifest" >&2; exit 1; }
version="$(sed -n 's/^ \* Version: \([0-9.]*\)$/\1/p' "$manifest" | head -n 1)"
[ -n "$version" ] || { echo 'Unable to read the plugin version from the manifest.' >&2; exit 1; }

stable="$(sed -n 's/^Stable tag: *\([0-9.]*\)$/\1/p' "$root/readme.txt" | head -n 1)"
[ "$stable" = "$version" ] || { echo "readme.txt Stable tag ($stable) does not match the plugin version ($version)." >&2; exit 1; }

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
pkg="$stage/$slug"
mkdir -p "$pkg" "$out"

# Development-only paths. 'languages' stays in the repository for local
# testing; translations ship through translate.wordpress.org language packs.
tar -C "$root" \
	--exclude='./.git' --exclude='./.github' --exclude='./.claude' --exclude='./vendor' \
	--exclude='./node_modules' --exclude='./tests' --exclude='./docs' --exclude='./scripts' \
	--exclude='./dist' --exclude='./test-artifacts' --exclude='./languages' \
	--exclude='./.phpstan.cache' --exclude='./.phpunit.cache' \
	--exclude='./composer.json' --exclude='./composer.lock' --exclude='./phpcs.xml.dist' \
	--exclude='./phpstan.neon' --exclude='./phpunit.xml' --exclude='./phpunit.xml.dist' \
	--exclude='./*.md' --exclude='./test_100_scenarios.php' \
	--exclude='.gitignore' --exclude='.gitattributes' --exclude='.editorconfig' \
	--exclude='.DS_Store' --exclude='Thumbs.db' --exclude='*.log' \
	-cf - . | tar -C "$pkg" -xf -

zip="$out/$slug-$version.zip"
rm -f "$zip"
( cd "$stage" && find "$slug" -type f | LC_ALL=C sort | zip -q -X -9 "$zip" -@ )

entries="$(unzip -Z1 "$zip")"
for required in "$slug/$slug.php" "$slug/readme.txt" "$slug/includes/Core/Plugin.php"; do
	grep -qxF "$required" <<<"$entries" || { echo "Release archive is missing $required" >&2; exit 1; }
done

# The plugin root is an allow-list, so a stray file never ships silently.
unexpected="$(awk -F/ -v s="$slug" 'NF==2 && $2!="" && $2!=s".php" && $2!="uninstall.php" && $2!="readme.txt"' <<<"$entries")"
[ -z "$unexpected" ] || { echo "Unexpected files in the plugin root: $unexpected" >&2; exit 1; }

forbidden="$(grep -E '(^|/)(vendor|node_modules|tests|docs|scripts|dist|test-artifacts|languages|\.git|\.github|\.claude|\.phpstan\.cache|\.phpunit\.cache)(/|$)' <<<"$entries" || true)"
[ -z "$forbidden" ] || { echo "Development files in the archive: $forbidden" >&2; exit 1; }

echo "$zip"
echo "entries: $(wc -l <<<"$entries")  bytes: $(stat -c %s "$zip")  sha256: $(sha256sum "$zip" | cut -d' ' -f1)"
