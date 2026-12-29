#!/usr/bin/env bash
# Writes dist/adwave.zip, the file a release carries.
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist
rm -f dist/adwave.zip
zip -qrX dist/adwave.zip adwave -x '*.DS_Store'
unzip -l dist/adwave.zip
