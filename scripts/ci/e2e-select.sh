#!/usr/bin/env bash
# E2E selection for CI (issue #827).
#
# Prints the Playwright spec files to run, one per line. Callers pass the list
# to `npx playwright test <files…>` (no --grep, no directory args).
#
#   --mode full        every discovered E2E spec (CI dir rule) minus quarantine
#   --mode selective   specs under --dirs only (mapper e2e_dirs), minus quarantine
#   --mode quarantine  specs listed in e2e-quarantine.txt that still exist on disk
#
# Quarantine is per SPEC (e2e-quarantine.txt) and applies to the blocking modes.
# e2e-excluded.txt is per DIRECTORY and is applied exactly as CI does today.
# Empty output with exit 0 is valid (e.g. docs tier). Exit 2 = bad usage.
set -uo pipefail

MODE=""
DIRS=""
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"

while [ "$#" -gt 0 ]; do
  case "$1" in
    --mode) MODE="${2:-}"; shift 2 ;;
    --dirs) DIRS="${2:-}"; shift 2 ;;
    --root) ROOT="$2"; shift 2 ;;
    *) echo "unknown arg: $1" >&2; exit 2 ;;
  esac
done

cd "$ROOT" || exit 2
EXCLUDED=".github/ci/e2e-excluded.txt"
QUARANTINE=".github/ci/e2e-quarantine.txt"

# Quarantined spec paths: comments, trailing spaces and blank lines removed.
quarantined() {
  [ -f "$QUARANTINE" ] || return 0
  sed -e 's/#.*$//' -e 's/[[:space:]]*$//' -e '/^$/d' "$QUARANTINE"
}

# Spec files (tests/e2e/<dir>/**/*.spec.ts) for the dir names given on stdin.
specs_for_dirs() {
  local d
  while IFS= read -r d; do
    [ -n "$d" ] || continue
    find "tests/e2e/$d" -type f -name '*.spec.ts' 2>/dev/null
  done
}

# CI dir discovery, identical to the "Run Playwright E2E" step in tests.yml.
discovered_dirs() {
  find tests/e2e -mindepth 1 -maxdepth 1 -type d -printf '%f\n' \
    | sort | grep -vxF -f "$EXCLUDED" || true
}

# Drop quarantined specs (stdin -> stdout). Pure filter, no temp files.
drop_quarantined() {
  local q
  q="$(quarantined)"
  grep -vxF -f <(printf '%s\n' "$q" | grep -v '^$' || true) || true
}

case "$MODE" in
  full)
    discovered_dirs | specs_for_dirs | sort -u | drop_quarantined ;;
  selective)
    printf '%s\n' $DIRS | while IFS= read -r d; do
      [ -n "$d" ] || continue
      # Dropped when CI never runs the dir (excluded) or the dir does not exist.
      grep -qxF "$d" "$EXCLUDED" 2>/dev/null && continue
      [ -d "tests/e2e/$d" ] && echo "$d"
    done | specs_for_dirs | sort -u | drop_quarantined ;;
  quarantine)
    quarantined | while IFS= read -r spec; do
      [ -f "$spec" ] && echo "$spec"
    done ;;
  *)
    echo "--mode must be full|selective|quarantine" >&2; exit 2 ;;
esac
