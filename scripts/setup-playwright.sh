#!/usr/bin/env bash
# Install the Playwright Chromium browser used by the Roth vault tests.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
if [[ ! -f package.json ]]; then
  echo "package.json is missing" >&2
  exit 1
fi
npm install
npx playwright install --with-deps chromium
echo "Playwright Chromium is ready. Run: npm run test:vault"
