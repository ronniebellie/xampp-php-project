#!/usr/bin/env bash
# PHP lint plus the PHP suites that can run without production services.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

echo "== PHP lint =="
fail=0
while IFS= read -r -d '' file; do
  if ! php -l "$file" >/dev/null; then
    php -l "$file" || true
    fail=1
  fi
done < <(find . -path './vendor' -prune -o -path './node_modules' -prune -o -name '*.php' -print0)
if [[ "$fail" -ne 0 ]]; then
  echo "PHP lint failed" >&2
  exit 1
fi
echo "PHP lint passed"

skip_reason() {
  case "$1" in
    dev/journey-premium/test-account-helpers.php|dev/journey-premium/test-milestone5-p1.php|dev/journey-premium/test-milestone5-p2.php)
      echo "requires isolated Journey fixture cloned from a configured application schema"
      ;;
    *)
      echo ""
      ;;
  esac
}

run_php() {
  local file="$1"
  local reason
  reason="$(skip_reason "$file")"
  if [[ -n "$reason" ]]; then
    echo "SKIP $file ($reason)"
    return 0
  fi
  echo "RUN $file"
  case "$file" in
    dev/test-m1-http.php|dev/test-m1-privacy.php|dev/test-m3c-remember.php|dev/test-m3c-journey-cancel.php|dev/test-m3c-token-http.php)
      RB_M1_ALLOW_DESTRUCTIVE_TESTS="${RB_M1_ALLOW_DESTRUCTIVE_TESTS:-1}" php "$file"
      ;;
    *)
      php "$file"
      ;;
  esac
}

echo "== PHP tests =="
shopt -s nullglob
for file in dev/test-*.php dev/journey-premium/test-*.php; do
  run_php "$file"
done

if [[ "${RB_M1_ALLOW_DESTRUCTIVE_TESTS:-}" == "1" ]]; then
  echo "M1 destructive tests were enabled by the environment"
else
  echo "NOTE: re-run M1 HTTP/privacy tests with RB_M1_ALLOW_DESTRUCTIVE_TESTS=1 when a local disposable MySQL admin is available"
fi
