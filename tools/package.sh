#!/usr/bin/env bash
# Build the package to install on the OJS plugin page: dist/bulkGalleyAssets-<version>.tar.gz
#
# It contains the last commit, not changes that are not committed yet.
set -euo pipefail
cd "$(dirname "$0")/.."

# Only what the plugin needs to run. New files at the top level must be added here.
contents=(
  BulkGalleyAssetsPlugin.php
  LICENSE
  README.md
  classes
  controllers
  index.php
  js
  locale
  ojs33
  ojs35
  registry
  version.xml
)

if [ -n "$(git status --porcelain -- "${contents[@]}")" ]; then
  echo "Warning: the package will not contain your uncommitted changes." >&2
fi

version=$(git show HEAD:version.xml | sed -n 's:.*<release>\(.*\)</release>.*:\1:p')
package="dist/bulkGalleyAssets-${version}.tar.gz"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# OJS 3.3 only accepts a folder in the package that is named like the start of the file name.
git archive --prefix=bulkGalleyAssets/ HEAD -- "${contents[@]}" | tar -x -C "$work"
mkdir -p dist
# Fixed order, owner and dates: the same commit always gives the same package.
tar --format=ustar --sort=name --owner=0 --group=0 --numeric-owner --mode=u=rwX,go=rX \
  --mtime="@$(git log -1 --format=%ct)" -c -C "$work" bulkGalleyAssets | gzip -9n > "$package"

echo "Created ${package}"
