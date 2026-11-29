#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

echo "=== Running Jinishpotro Test Suites ==="
FAIL=0

for t in tests/test_*.php tests/redis/test_*.php; do
  [ -f "$t" ] || continue
  echo ""
  echo ">>> Running $t"
  if ! php "$t"; then
    echo "FAILED: $t"
    FAIL=1
  fi
done

if [ "$FAIL" -ne 0 ]; then
  echo ""
  echo "=== SOME TESTS FAILED ==="
  exit 1
fi

echo ""
echo "=== ALL TEST SUITES PASSED ==="
