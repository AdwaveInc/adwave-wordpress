#!/usr/bin/env bash
# Writes dist/adwave.zip, the file a release carries. Its header names this
# repo as the update source, so WordPress never offers a WordPress.org plugin
# with the same slug as an update. WordPress.org refuses that header: upload
# the adwave folder there, not this zip.
set -euo pipefail
cd "$(dirname "$0")/.."
rm -rf dist
mkdir -p dist
cp -R adwave dist/adwave
awk '{ print } /^ \* Plugin URI:/ { print " * Update URI:        https://github.com/AdwaveInc/adwave-wordpress" }' adwave/adwave.php > dist/adwave/adwave.php
grep -q '^ \* Update URI: ' dist/adwave/adwave.php
(cd dist && zip -qrX adwave.zip adwave -x '*.DS_Store')
unzip -l dist/adwave.zip
