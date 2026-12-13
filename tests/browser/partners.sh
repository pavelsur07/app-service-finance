#!/usr/bin/env bash
# Run after the site build and admin dependency installation.
set -euo pipefail
cd "$(dirname "$0")/../.."
if [[ ! -s site/var/partner-tabler.css ]]; then
    curl -fsSL --max-time 25 https://cdn.jsdelivr.net/npm/@tabler/core@1.2.0/dist/css/tabler.min.css -o site/var/partner-tabler.css
fi
mkdir -p site/var/partner-screens
docker run --rm --network none -v "$PWD/apps:/workspace/apps:ro" -v "$PWD/site/public/build:/build:ro" -v "$PWD/tests/browser/partners.cjs":/run.cjs:ro -v "$PWD/site/var/partner-tabler.css":/tabler.css:ro -v "$PWD/site/var/partner-screens":/shots mcr.microsoft.com/playwright:v1.56.1-noble node /run.cjs
