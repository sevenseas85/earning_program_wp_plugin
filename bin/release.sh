#!/usr/bin/env bash
# Publish the plugin folder of the site repository to the plugin repository and tag a release.
# Usage (from the site repository root): wp-content/plugins/vorwerk-earning-portal/bin/release.sh 2.5.1
set -euo pipefail

VERSION="${1:?Usage: release.sh X.Y.Z}"
PREFIX="wp-content/plugins/vorwerk-earning-portal"
REMOTE="${VW_EP_REMOTE:-plugin}"
BRANCH="${VW_EP_BRANCH:-main}"

cd "$(git rev-parse --show-toplevel)"
git remote get-url "$REMOTE" >/dev/null 2>&1 || { echo "Add the remote first: git remote add $REMOTE <url>"; exit 1; }

HEADER=$(sed -n 's/^ \* Version: *//p' "$PREFIX/vorwerk-earning-portal.php" | tr -d '[:space:]')
CONST=$(sed -n "s/^define('VW_EP_VERSION', '\(.*\)');/\1/p" "$PREFIX/vorwerk-earning-portal.php")
STABLE=$(sed -n 's/^Stable tag: *//p' "$PREFIX/readme.txt" | tr -d '[:space:]')
if [ "$HEADER" != "$VERSION" ] || [ "$CONST" != "$VERSION" ] || [ "$STABLE" != "$VERSION" ]; then
  echo "Version mismatch: header=$HEADER constant=$CONST stable=$STABLE, requested $VERSION"; exit 1
fi
if [ -n "$(git status --porcelain -- "$PREFIX")" ]; then
  echo "Commit the plugin changes first."; exit 1
fi

git subtree split --prefix="$PREFIX" -b plugin-release
git push "$REMOTE" "plugin-release:$BRANCH"
COMMIT=$(git rev-parse plugin-release)
git tag -a "v$VERSION" "$COMMIT" -m "Vorwerk Earning Portal $VERSION"
git push "$REMOTE" "v$VERSION"
git branch -D plugin-release >/dev/null
echo "Pushed v$VERSION. GitHub Actions builds the release zip."
