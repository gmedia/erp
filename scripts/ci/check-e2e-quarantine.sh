#!/usr/bin/env bash
# Guard for .github/ci/e2e-quarantine.txt (issue #827).
#
# Every quarantined spec must reference an OPEN issue via a `# issue N` comment
# on its line. Fails when an entry has no issue reference, or when the referenced
# issue is closed (quarantine must not become permanent).
#
# Requires GH_TOKEN (or gh auth) to read issues.
set -uo pipefail

FILE=".github/ci/e2e-quarantine.txt"
REPO="${GITHUB_REPOSITORY:-gmedia/erp}"
fail=0
checked=0

if [ ! -f "$FILE" ]; then
  echo "quarantine file missing: $FILE" >&2
  exit 1
fi

while IFS= read -r line; do
  # Skip blanks and pure comments.
  case "$line" in
    ''|'#'*) continue ;;
  esac
  spec="$(printf '%s' "$line" | sed -e 's/#.*$//' -e 's/[[:space:]]*$//')"
  [ -n "$spec" ] || continue
  checked=$((checked + 1))

  issue="$(printf '%s' "$line" | sed -n 's/.*#[[:space:]]*issue[[:space:]]*#\{0,1\}\([0-9][0-9]*\).*/\1/p')"
  if [ -z "$issue" ]; then
    echo "::error file=${FILE}::${spec} has no '# issue N' reference"
    fail=1
    continue
  fi

  state="$(gh issue view "$issue" --repo "$REPO" --json state -q .state 2>/dev/null || true)"
  if [ -z "$state" ]; then
    echo "::error file=${FILE}::issue #${issue} for ${spec} could not be read"
    fail=1
  elif [ "$state" != "OPEN" ]; then
    echo "::error file=${FILE}::issue #${issue} for ${spec} is ${state}; remove or re-open the quarantine entry"
    fail=1
  else
    echo "ok: ${spec} -> #${issue} (OPEN)"
  fi
done < "$FILE"

echo "checked ${checked} quarantine entr$( [ "$checked" -eq 1 ] && echo y || echo ies )"
if [ "$checked" -eq 0 ]; then
  echo "::notice::no quarantine entries"
fi
exit "$fail"
