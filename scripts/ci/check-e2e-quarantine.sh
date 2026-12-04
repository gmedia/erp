#!/usr/bin/env bash
# Guard for .github/ci/e2e-quarantine.txt (issues #827, #844).
#
# Every quarantined spec must reference an OPEN issue via a `# issue N` comment
# on its line. Fails when an entry has no issue reference, or when the referenced
# issue is closed (quarantine must not become permanent).
#
# Sumber aturan (#844):
# - pull_request: aturan dibaca dari BERKAS DI MERGE BASE (kondisi base saat PR
#   dibuat), bukan dari isi branch. Branch yang dibuat sebelum perbaikan karantina
#   masuk main tidak lagi mewarisi berkas lama lalu gagal sendiri.
# - push / schedule / lainnya: aturan dibaca dari berkas di commit itu sendiri.
# - Keberadaan path spec selalu dicek di HEAD (working tree). Spec yang hilang di
#   HEAD hanya dilaporkan sebagai info (bukan gagal). Entri dengan issue tertutup
#   tetap gagal; guard tidak dilemahkan.
#
# Input (env):
#   GITHUB_EVENT_NAME    otomatis di Actions; `pull_request` mengaktifkan jalur merge base
#   QUARANTINE_BASE_REF  nama branch base PR (mis. main); wajib untuk pull_request
#   QUARANTINE_HEAD_SHA  SHA head PR; wajib untuk pull_request
#   GITHUB_REPOSITORY    default gmedia/erp
#   GH_TOKEN             token untuk membaca issue (atau gh auth lokal)
#
# Jalur pull_request membutuhkan riwayat git (fetch-depth: 0 atau minimal sampai
# merge base); skrip sendiri melakukan fetch branch base.
set -uo pipefail

REPO_FILE=".github/ci/e2e-quarantine.txt"
REPO="${GITHUB_REPOSITORY:-gmedia/erp}"
EVENT="${GITHUB_EVENT_NAME:-}"
FILE="$REPO_FILE"
fail=0
checked=0
tmp=""

cleanup() {
  if [ -n "$tmp" ]; then rm -f "$tmp"; fi
}
trap cleanup EXIT

if [ "$EVENT" = "pull_request" ]; then
  base_ref="${QUARANTINE_BASE_REF:-}"
  head_sha="${QUARANTINE_HEAD_SHA:-}"
  if [ -z "$base_ref" ] || [ -z "$head_sha" ]; then
    echo "::error::pull_request membutuhkan QUARANTINE_BASE_REF dan QUARANTINE_HEAD_SHA" >&2
    exit 1
  fi
  if ! git fetch --no-tags --quiet origin "+refs/heads/${base_ref}:refs/remotes/origin/${base_ref}"; then
    echo "::error::gagal fetch base origin/${base_ref}" >&2
    exit 1
  fi
  if ! base="$(git merge-base "origin/${base_ref}" "$head_sha")" || [ -z "$base" ]; then
    echo "::error::tidak ada merge base antara origin/${base_ref} dan ${head_sha}" >&2
    exit 1
  fi
  tmp="$(mktemp)"
  if git cat-file -e "${base}:${REPO_FILE}" 2>/dev/null; then
    if ! git show "${base}:${REPO_FILE}" > "$tmp"; then
      echo "::error::gagal membaca ${REPO_FILE} dari merge base ${base}" >&2
      exit 1
    fi
  else
    # Merge base belum punya berkas karantina: tidak ada entri yang berlaku dari base.
    echo "::notice::${REPO_FILE} tidak ada di merge base ${base}; tidak ada entri karantina dari base"
    : > "$tmp"
  fi
  FILE="$tmp"
  echo "aturan karantina dibaca dari merge base ${base} (origin/${base_ref})"
else
  echo "aturan karantina dibaca dari commit ini (${EVENT:-local})"
fi

if [ ! -f "$FILE" ]; then
  echo "quarantine file missing: $REPO_FILE" >&2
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
    echo "::error file=${REPO_FILE}::${spec} has no '# issue N' reference"
    fail=1
    continue
  fi

  state="$(gh issue view "$issue" --repo "$REPO" --json state -q .state 2>/dev/null || true)"
  if [ -z "$state" ]; then
    echo "::error file=${REPO_FILE}::issue #${issue} for ${spec} could not be read"
    fail=1
  elif [ "$state" != "OPEN" ]; then
    echo "::error file=${REPO_FILE}::issue #${issue} for ${spec} is ${state}; remove or re-open the quarantine entry"
    fail=1
  else
    echo "ok: ${spec} -> #${issue} (OPEN)"
  fi

  # Spec hilang di HEAD = info saja (bukan gagal).
  if [ ! -f "$spec" ]; then
    echo "::notice file=${REPO_FILE}::${spec} tidak ada di HEAD (dihapus/dipindah); pertimbangkan membersihkan entri"
  fi
done < "$FILE"

echo "checked ${checked} quarantine entr$( [ "$checked" -eq 1 ] && echo y || echo ies )"
if [ "$checked" -eq 0 ]; then
  echo "::notice::no quarantine entries"
fi
exit "$fail"
