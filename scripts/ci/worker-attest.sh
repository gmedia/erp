#!/usr/bin/env bash
# Signed worker test attestation producer (issue #1580).
#
# Runs the full non-mutating quality/Pest/E2E verification locally on a worker,
# writes attestation.json + attestation.sig + coverage.xml.gz into
# /tmp/erp-attest-$$/, then pushes the files as a commit to
# refs/notes/ci-attest/<HEAD_SHA> and verifies the remote ref.
#
# Usage:
#   bash scripts/ci/worker-attest.sh [--dry-run] [--base-ref main] [--key-file PATH]
#   bash scripts/ci/worker-attest.sh --self-test
#
# The HMAC key is read directly from ~/.config/erp-ci/attestation.key (0600)
# by PHP after all test child processes have exited. CI_ATTESTATION_HMAC_SECRET
# and CI_ATTESTATION_HMAC_SECRET_PREV are explicitly unset at startup.

set -uo pipefail
set +x
unset CI_ATTESTATION_HMAC_SECRET CI_ATTESTATION_HMAC_SECRET_PREV

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LOCK_FILE="${WORKER_ATTEST_LOCK_FILE:-/tmp/erp-worker-attest.lock}"
KEY_FILE="${WORKER_ATTEST_KEY_FILE:-$HOME/.config/erp-ci/attestation.key}"
BASE_BRANCH="${WORKER_ATTEST_BASE_REF:-main}"
DRY_RUN=0
SELF_TEST=0
WORKSPACE_COV_FILE=""

log() { printf '[worker-attest] %s\n' "$*"; }
warn() { printf '[worker-attest] WARNING: %s\n' "$*" >&2; }
err() { printf '[worker-attest] ERROR: %s\n' "$*" >&2; }

usage() {
  sed -n '2,17p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

while [ "$#" -gt 0 ]; do
  case "$1" in
    --dry-run) DRY_RUN=1; shift ;;
    --self-test) SELF_TEST=1; shift ;;
    --base-ref)
      BASE_BRANCH="${2:-}"
      shift 2
      ;;
    --base-ref=*)
      BASE_BRANCH="${1#*=}"
      shift
      ;;
    --key-file)
      KEY_FILE="${2:-}"
      shift 2
      ;;
    --key-file=*)
      KEY_FILE="${1#*=}"
      shift
      ;;
    --help|-h)
      usage
      exit 0
      ;;
    *)
      err "unknown argument: $1"
      usage >&2
      exit 2
      ;;
  esac
done

pest_tests_passed() {
  local log_file="$1"
  php -r '
    $raw = (string) @file_get_contents($argv[1]);
    $plain = preg_replace("/\x1B\[[0-9;]*[A-Za-z]/", "", $raw);
    if (preg_match_all("/^[[:space:]]*Tests:.*$/m", (string) $plain, $m) === 0) { exit(1); }
    $line = end($m[0]);
    if (preg_match_all("/([0-9]+)[[:space:]]+passed/", $line, $p) === 0) { exit(1); }
    echo (int) end($p[1]);
  ' "$log_file"
}

parse_playwright_summary() {
  local log_file="$1"
  php -r '
    $raw = (string) @file_get_contents($argv[1]);
    if (preg_match_all("/flaky=([0-9]+) failed=([0-9]+) skipped=([0-9]+) passed=([0-9]+)/", $raw, $m, PREG_SET_ORDER) === 0) { exit(1); }
    $last = end($m);
    echo (int) $last[4], " ", (int) $last[1], " ", (int) $last[2], " ", (int) $last[3];
  ' "$log_file"
}

coverage_statements_total() {
  local xml_file="$1"
  php -r '
    libxml_use_internal_errors(true);
    $reader = new XMLReader();
    if (! $reader->open($argv[1], null, LIBXML_NONET)) { exit(1); }
    $projectDepth = null;
    $statements = null;
    while ($reader->read()) {
      if ($reader->nodeType !== XMLReader::ELEMENT) { continue; }
      if ($reader->name === "project") {
        $projectDepth = $reader->depth;
      } elseif ($reader->name === "metrics" && $projectDepth !== null && $reader->depth === $projectDepth + 1) {
        $raw = $reader->getAttribute("statements");
        if ($raw !== null && ctype_digit($raw)) { $statements = (int) $raw; }
      }
    }
    $reader->close();
    if ($statements === null || $statements < 1) { exit(1); }
    echo $statements;
  ' "$xml_file"
}

is_global_guard_group() {
  case "$1" in
    architecture|locale|permissions|route-permission-scan|migrations|demo-integrity|sample-data-seeders|sales-o2c-demo-seeder|ulid|uploads|security|exports|export-number-format) return 0 ;;
    *) return 1 ;;
  esac
}

partition_pest_groups() {
  local has_changed_app_php="$1"
  shift
  local all=("$@")
  local cov=() guard=() g preferred pick="" picked=0
  local cov_sel=() guard_rem=()

  for g in "${all[@]}"; do
    if is_global_guard_group "$g"; then
      guard+=("$g")
    else
      cov+=("$g")
    fi
  done

  if [ "${#cov[@]}" -gt 0 ]; then
    printf 'COV=%s\nGUARD=%s\n' "${cov[*]}" "${guard[*]}"
    return 0
  fi

  if [ "$has_changed_app_php" = "1" ]; then
    printf 'COV=%s\nGUARD=\n' "${all[*]}"
    return 0
  fi

  for preferred in architecture locale migrations exports export-number-format security uploads; do
    for g in "${guard[@]}"; do
      if [ "$g" = "$preferred" ]; then
        pick="$g"
        break 2
      fi
    done
  done
  if [ -z "$pick" ] && [ "${#guard[@]}" -gt 0 ]; then
    pick="${guard[0]}"
  fi

  for g in "${all[@]}"; do
    if [ "$picked" -eq 0 ] && [ "$g" = "$pick" ]; then
      cov_sel+=("$g")
      picked=1
    else
      guard_rem+=("$g")
    fi
  done

  printf 'COV=%s\nGUARD=%s\n' "${cov_sel[*]}" "${guard_rem[*]}"
}

find_conflicting_test_processes() {
  local mode="${1:-live}"
  local snapshot
  if [ "$mode" = "stdin" ]; then
    snapshot="$(cat)"
  else
    snapshot="$(ps -eo pid=,comm=,args= 2>/dev/null || true)"
  fi

  local -A excluded=()
  local pid="$$"
  local parent=""
  while [ -n "$pid" ] && [ "$pid" != "0" ]; do
    excluded["$pid"]=1
    if [ "$pid" = "1" ]; then
      break
    fi
    parent="$(ps -o ppid= -p "$pid" 2>/dev/null | tr -d '[:space:]' || true)"
    if [ -z "$parent" ] || [ "$parent" = "$pid" ]; then
      break
    fi
    pid="$parent"
  done

  local php_pattern='(artisan[[:space:]]+test|vendor/bin/pest)'
  local node_pattern='playwright(\.js)?[[:space:]]+test'
  local shell_pattern='(scripts/e2e-full\.sh|vendor/bin/sail[[:space:]].*(artisan[[:space:]]+test|test([[:space:]]|$)))'
  local line proc_pid proc_comm proc_args
  local -a conflicts=()
  while IFS= read -r line; do
    [ -n "$line" ] || continue
    if [[ ! "$line" =~ ^[[:space:]]*([0-9]+)[[:space:]]+([^[:space:]]+)[[:space:]]+(.*)$ ]]; then
      continue
    fi
    proc_pid="${BASH_REMATCH[1]}"
    proc_comm="${BASH_REMATCH[2]}"
    proc_args="${BASH_REMATCH[3]}"
    if [ -n "${excluded[$proc_pid]+x}" ]; then
      continue
    fi
    if [[ "$proc_comm" =~ ^php ]] && [[ "$proc_args" =~ $php_pattern ]]; then
      conflicts+=("$line")
      continue
    fi
    if [[ "$proc_comm" =~ ^node ]] && [[ "$proc_args" =~ $node_pattern ]]; then
      conflicts+=("$line")
      continue
    fi
    if [[ "$proc_comm" =~ ^(bash|sh|dash)$ ]] && [[ "$proc_args" =~ $shell_pattern ]]; then
      conflicts+=("$line")
    fi
  done <<< "$snapshot"

  if [ "${#conflicts[@]}" -gt 0 ]; then
    printf '%s\n' "${conflicts[@]}"
    return 0
  fi
  return 1
}

ensure_key_file() {
  local key_file="$1"
  if [ -z "$key_file" ] || [ ! -f "$key_file" ] || [ -L "$key_file" ]; then
    err "attestation key file missing or symlink: $key_file"
    return 1
  fi
  local mode
  mode="$(stat -c '%a' "$key_file" 2>/dev/null || true)"
  if [ -z "$mode" ] || [ $((8#$mode & 8#077)) -ne 0 ] || [ $((8#$mode & 8#400)) -eq 0 ]; then
    err "attestation key file must be mode 0600 (found ${mode:-unknown}): $key_file"
    return 1
  fi
  return 0
}

sign_attestation() {
  local json_file="$1" sig_file="$2" key_file="$3"
  php -r '
    $jsonPath = $argv[1];
    $sigPath = $argv[2];
    $keyPath = $argv[3];
    if (! is_file($keyPath) || is_link($keyPath)) { fwrite(STDERR, "key file missing or symlink\n"); exit(1); }
    $perms = fileperms($keyPath);
    if ($perms === false || (($perms & 0077) !== 0)) { fwrite(STDERR, "key file permissions must be 0600\n"); exit(1); }
    $keyHex = trim((string) file_get_contents($keyPath));
    if (preg_match("/\A[0-9a-fA-F]{64}\z/", $keyHex) !== 1) { fwrite(STDERR, "key file must contain 64 hex characters\n"); exit(1); }
    $keyBytes = hex2bin($keyHex);
    if ($keyBytes === false || strlen($keyBytes) !== 32) { exit(1); }
    $raw = file_get_contents($jsonPath);
    if ($raw === false) { exit(1); }
    $mac = hash_hmac("sha256", "erp-ci-attestation-v2\n" . $raw, $keyBytes);
    if (file_put_contents($sigPath, $mac) === false) { exit(1); }
  ' "$json_file" "$sig_file" "$key_file"
}

clear_config_cache() {
  if [ -x ./vendor/bin/sail ]; then
    ./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || true
  fi
  rm -f bootstrap/cache/config.php
}

reset_config_cache() {
  if [ ! -x ./vendor/bin/sail ]; then
    err "./vendor/bin/sail not found or not executable"
    return 1
  fi
  local status=0
  ./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || status=$?
  rm -f bootstrap/cache/config.php
  return "$status"
}

require_clean_git() {
  local dirty
  dirty="$(git status --porcelain=v1 --untracked-files=all)"
  if [ -n "$dirty" ]; then
    err "working tree is not clean (git status --porcelain=v1 --untracked-files=all):"
    printf '%s\n' "$dirty" >&2
    return 1
  fi
  return 0
}

detect_repository() {
  if [ -n "${GITHUB_REPOSITORY:-}" ]; then
    printf '%s' "$GITHUB_REPOSITORY"
    return 0
  fi
  local url
  url="$(git remote get-url origin 2>/dev/null || true)"
  case "$url" in
    https://github.com/*) url="${url#https://github.com/}" ;;
    git@github.com:*) url="${url#git@github.com:}" ;;
    ssh://git@github.com/*) url="${url#ssh://git@github.com/}" ;;
    *) return 1 ;;
  esac
  url="${url%.git}"
  if [ -z "$url" ]; then
    return 1
  fi
  printf '%s' "$url"
}

build_note_commit() {
  local repo_dir="$1" art_dir="$2" head_sha="$3" note_ref="$4" dry_run="${5:-0}"
  local json_blob sig_blob gz_blob tree_oid note_oid
  local parent_args=() existing_oid fetched_oid remote_line
  json_blob="$(git -C "$repo_dir" hash-object -w "$art_dir/attestation.json")" || return 1
  sig_blob="$(git -C "$repo_dir" hash-object -w "$art_dir/attestation.sig")" || return 1
  gz_blob="$(git -C "$repo_dir" hash-object -w "$art_dir/coverage.xml.gz")" || return 1
  tree_oid="$(printf '100644 blob %s\tattestation.json\n100644 blob %s\tattestation.sig\n100644 blob %s\tcoverage.xml.gz\n' \
    "$json_blob" "$sig_blob" "$gz_blob" | git -C "$repo_dir" mktree)" || return 1
  if [ "$dry_run" != "1" ]; then
    remote_line="$(git -C "$repo_dir" ls-remote --refs origin "$note_ref" 2>/dev/null || true)"
    if [ -n "$remote_line" ]; then
      existing_oid="$(printf '%s\n' "$remote_line" | awk 'NR==1 {print $1}')"
      if ! git -C "$repo_dir" fetch --no-tags --quiet origin "$note_ref"; then
        err "failed to fetch existing note ref $note_ref"
        return 1
      fi
      fetched_oid="$(git -C "$repo_dir" rev-parse FETCH_HEAD 2>/dev/null || true)"
      if [ -z "$fetched_oid" ] || [ "$fetched_oid" != "$existing_oid" ]; then
        err "FETCH_HEAD mismatch for $note_ref"
        return 1
      fi
      parent_args=(-p "$fetched_oid")
    fi
  fi
  note_oid="$(GIT_AUTHOR_NAME="${GIT_AUTHOR_NAME:-erp-worker-attest}" \
    GIT_AUTHOR_EMAIL="${GIT_AUTHOR_EMAIL:-erp-worker-attest@localhost}" \
    GIT_COMMITTER_NAME="${GIT_COMMITTER_NAME:-erp-worker-attest}" \
    GIT_COMMITTER_EMAIL="${GIT_COMMITTER_EMAIL:-erp-worker-attest@localhost}" \
    git -C "$repo_dir" commit-tree "$tree_oid" "${parent_args[@]}" -m "ci-attest: ${head_sha}")" || return 1
  printf '%s\n' "$note_oid"
}

run_self_test() {
  local tmp fail=0 got oid1 oid2 expected
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' RETURN

  printf '\033[32;1m  Tests:    25 passed (135 assertions)\033[39;22m\n' > "$tmp/pest.log"
  got="$(pest_tests_passed "$tmp/pest.log" || true)"
  if [ "$got" != "25" ]; then
    err "self-test: pest parser expected 25, got ${got:-empty}"
    fail=1
  fi

  printf '[e2e-full]   flaky=1 failed=0 skipped=2 passed=7\n' > "$tmp/e2e.log"
  got="$(parse_playwright_summary "$tmp/e2e.log" || true)"
  if [ "$got" != "7 1 0 2" ]; then
    err "self-test: playwright parser expected '7 1 0 2', got '${got:-empty}'"
    fail=1
  fi

  printf '<coverage><project><package><file name="app/Foo.php"><metrics statements="5"/></file></package><metrics statements="12"/></project></coverage>' > "$tmp/cov.xml"
  got="$(coverage_statements_total "$tmp/cov.xml" || true)"
  if [ "$got" != "12" ]; then
    err "self-test: coverage statements parser expected 12, got '${got:-empty}'"
    fail=1
  fi

  got="$(partition_pest_groups 1 architecture demo-integrity finite-crp ulid)"
  expected="$(printf 'COV=finite-crp\nGUARD=architecture demo-integrity ulid')"
  if [ "$got" != "$expected" ]; then
    err "self-test: partition mixed groups mismatch: '${got//$'\n'/ | }'"
    fail=1
  fi

  got="$(partition_pest_groups 0 demo-integrity architecture ulid)"
  expected="$(printf 'COV=architecture\nGUARD=demo-integrity ulid')"
  if [ "$got" != "$expected" ]; then
    err "self-test: partition guard-only (no app change) mismatch: '${got//$'\n'/ | }'"
    fail=1
  fi

  got="$(partition_pest_groups 1 architecture demo-integrity ulid)"
  expected="$(printf 'COV=architecture demo-integrity ulid\nGUARD=')"
  if [ "$got" != "$expected" ]; then
    err "self-test: partition guard-only (app change) mismatch: '${got//$'\n'/ | }'"
    fail=1
  fi

  printf '{"schema_version":2}' > "$tmp/att.json"
  printf '%064d\n' 0 > "$tmp/key"
  chmod 600 "$tmp/key"
  if ! ensure_key_file "$tmp/key"; then
    err "self-test: 0600 key rejected"
    fail=1
  fi
  chmod 644 "$tmp/key"
  if ensure_key_file "$tmp/key" 2>/dev/null; then
    err "self-test: 0644 key accepted"
    fail=1
  fi
  chmod 600 "$tmp/key"
  if ! sign_attestation "$tmp/att.json" "$tmp/att.sig" "$tmp/key"; then
    err "self-test: signing failed"
    fail=1
  elif ! [[ "$(cat "$tmp/att.sig")" =~ ^[0-9a-f]{64}$ ]]; then
    err "self-test: signature is not 64 lowercase hex"
    fail=1
  else
    expected="$(php -r '
      $raw = (string) file_get_contents($argv[1]);
      $key = hex2bin(trim((string) file_get_contents($argv[2])));
      echo hash_hmac("sha256", "erp-ci-attestation-v2\n" . $raw, $key);
    ' "$tmp/att.json" "$tmp/key" 2>/dev/null || true)"
    if [ "$(cat "$tmp/att.sig")" != "$expected" ]; then
      err "self-test: signature does not use erp-ci-attestation-v2 prefix"
      fail=1
    fi
  fi

  mkdir -p "$tmp/repo" "$tmp/remote.git" "$tmp/art"
  git -C "$tmp/repo" init -q -b main
  git -C "$tmp/repo" config user.name 'Worker Attest Self Test'
  git -C "$tmp/repo" config user.email 'worker-selftest@example.com'
  printf 'seed\n' > "$tmp/repo/seed.txt"
  git -C "$tmp/repo" add seed.txt
  git -C "$tmp/repo" commit -q -m seed
  git -C "$tmp/remote.git" init -q --bare
  git -C "$tmp/repo" remote add origin "$tmp/remote.git"

  cp "$tmp/att.json" "$tmp/art/attestation.json"
  cp "$tmp/att.sig" "$tmp/art/attestation.sig"
  printf 'gz-fixture\n' | gzip -9 -n > "$tmp/art/coverage.xml.gz"

  oid1="$(build_note_commit "$tmp/repo" "$tmp/art" '1111111111111111111111111111111111111111' 'refs/notes/ci-attest/1111111111111111111111111111111111111111' 1)" || {
    err "self-test: build_note_commit (dry-run) failed"
    fail=1
  }
  if [ -n "${oid1:-}" ]; then
    expected="$(printf '%s\n' attestation.json attestation.sig coverage.xml.gz | sort)"
    got="$(git -C "$tmp/repo" ls-tree -r --name-only "$oid1" | sort)"
    if [ "$got" != "$expected" ]; then
      err "self-test: note tree files mismatch"
      fail=1
    fi
    if ! git -C "$tmp/repo" push -q origin "${oid1}:refs/notes/ci-attest/1111111111111111111111111111111111111111"; then
      err "self-test: push of note commit failed"
      fail=1
    fi
    oid2="$(build_note_commit "$tmp/repo" "$tmp/art" '1111111111111111111111111111111111111111' 'refs/notes/ci-attest/1111111111111111111111111111111111111111' 0)" || {
      err "self-test: build_note_commit (fast-forward) failed"
      fail=1
    }
    if [ -n "${oid2:-}" ]; then
      got="$(git -C "$tmp/repo" rev-parse "${oid2}^" 2>/dev/null || true)"
      if [ "$got" != "$oid1" ]; then
        err "self-test: re-attestation note commit is not parented on the existing note"
        fail=1
      fi
    fi
  fi

  local non_conflict_line conflict_line ancestor_pid
  local -a non_conflict_lines=(
    '4242 opencode opencode run "php artisan test; bash scripts/e2e-full.sh"'
    '4243 claude claude --prompt "php artisan test and e2e-full.sh"'
    '4244 ssh ssh user@host "php artisan test; bash scripts/e2e-full.sh"'
    '4245 sshd sshd: user@pts/0'
    '4246 tmux tmux new-session -d "php artisan test"'
    '4247 node node /usr/local/bin/other-script.js test'
    '4248 php php scripts/ci/other.php'
    '4249 bash bash scripts/ci/worker-attest.sh --self-test'
  )
  ancestor_pid="$(ps -o ppid= -p "$$" 2>/dev/null | tr -d '[:space:]' || true)"
  if [ -n "$ancestor_pid" ]; then
    non_conflict_lines+=("$ancestor_pid php php artisan test --group=accounts")
  fi
  for non_conflict_line in "${non_conflict_lines[@]}"; do
    if got="$(printf '%s\n' "$non_conflict_line" | find_conflicting_test_processes stdin)"; then
      err "self-test: false positive test-process conflict: $non_conflict_line -> $got"
      fail=1
    fi
  done

  local -a conflict_lines=(
    '4301 php php artisan test --group=accounts'
    '4302 php php vendor/bin/pest --group=accounts'
    '4303 node node /home/runner/work/erp/node_modules/.bin/playwright test tests/e2e/accounts'
    '4304 node node /opt/playwright/playwright.js test tests/e2e/accounts'
    '4305 bash bash scripts/e2e-full.sh tests/e2e/accounts'
    '4306 bash bash -c vendor/bin/sail test --group=accounts'
    '4307 sh sh vendor/bin/sail artisan test --group=accounts'
  )
  for conflict_line in "${conflict_lines[@]}"; do
    if ! got="$(printf '%s\n' "$conflict_line" | find_conflicting_test_processes stdin)"; then
      err "self-test: expected test-process conflict for: $conflict_line"
      fail=1
    elif [ -z "$got" ]; then
      err "self-test: conflict output was empty for: $conflict_line"
      fail=1
    fi
  done
  if ( got="$(printf '%s\n' '4301 php php artisan test --group=accounts' | find_conflicting_test_processes stdin || true)"; [ -n "$got" ] && exit 1 ); then
    err "self-test: conflicting runner check did not exit non-zero"
    fail=1
  fi

  rm -rf "$tmp"
  trap - RETURN
  if [ "$fail" -eq 0 ]; then
    echo 'worker-attest self-test: OK'
    return 0
  fi
  echo 'worker-attest self-test: FAILED' >&2
  return 1
}

run_gate() {
  local name="$1"
  shift
  log "quality gate: $name"
  if ! "$@"; then
    err "quality gate failed: $name"
    exit 1
  fi
}

run_main() {
  cd "$ROOT_DIR" || exit 1
  if [ ! -x ./vendor/bin/sail ]; then
    err "./vendor/bin/sail not found or not executable"
    exit 1
  fi
  if ! command -v php >/dev/null 2>&1; then
    err "php not found in PATH"
    exit 1
  fi
  if ! command -v flock >/dev/null 2>&1; then
    err "flock not found"
    exit 1
  fi

  exec 9>"$LOCK_FILE"
  if ! flock -n 9; then
    err "another worker-attest run holds $LOCK_FILE"
    exit 1
  fi

  local busy
  busy="$(find_conflicting_test_processes || true)"
  if [ -n "$busy" ]; then
    err "another Pest/E2E process is running:"
    printf '%s\n' "$busy" >&2
    exit 1
  fi

  ensure_key_file "$KEY_FILE" || exit 1
  require_clean_git || exit 1

  local HEAD_SHA TREE_SHA MERGE_BASE_SHA BASE_TIP_SHA REPOSITORY BASE_REF ART_DIR CHANGED_FILE CHANGED_STATUS_FILE ATTEST_TIER E2E_MODE MOBILE_NEEDED
  cleanup() {
    clear_config_cache
    if [ -n "${WORKSPACE_COV_FILE:-}" ]; then
      rm -f "$WORKSPACE_COV_FILE"
    fi
  }
  trap cleanup EXIT

  HEAD_SHA="$(git rev-parse --verify HEAD)" || {
    err "cannot resolve HEAD"
    exit 1
  }
  TREE_SHA="$(git rev-parse --verify "${HEAD_SHA}^{tree}")" || {
    err "cannot resolve HEAD tree"
    exit 1
  }
  if ! git fetch --no-tags --quiet origin "$BASE_BRANCH"; then
    err "failed to fetch origin/$BASE_BRANCH"
    exit 1
  fi
  MERGE_BASE_SHA="$(git merge-base "origin/${BASE_BRANCH}" "$HEAD_SHA")" || {
    err "cannot compute merge-base with origin/$BASE_BRANCH"
    exit 1
  }
  BASE_TIP_SHA="$(git rev-parse --verify "origin/${BASE_BRANCH}")" || {
    err "cannot resolve origin/$BASE_BRANCH"
    exit 1
  }
  if [ "$BASE_TIP_SHA" != "$MERGE_BASE_SHA" ]; then
    warn "origin/${BASE_BRANCH} has moved ahead of git merge-base HEAD origin/${BASE_BRANCH} (base=${BASE_TIP_SHA}, merge-base=${MERGE_BASE_SHA}); rebase or merge before attesting to avoid stale attestation"
  fi
  REPOSITORY="$(detect_repository)" || {
    err "cannot detect GitHub repository from GITHUB_REPOSITORY or origin remote"
    exit 1
  }
  BASE_REF="refs/heads/${BASE_BRANCH}"

  ART_DIR="/tmp/erp-attest-$$"
  rm -rf "$ART_DIR"
  mkdir -p "$ART_DIR" || {
    err "cannot create $ART_DIR"
    exit 1
  }
  chmod 700 "$ART_DIR"

  log "HEAD=$HEAD_SHA tree=$TREE_SHA merge-base=$MERGE_BASE_SHA base-ref=$BASE_REF repo=$REPOSITORY"

  CHANGED_FILE="$ART_DIR/changed.txt"
  CHANGED_STATUS_FILE="$ART_DIR/changed-status.txt"
  git diff --name-only --no-renames "${MERGE_BASE_SHA}...${HEAD_SHA}" > "$CHANGED_FILE" || {
    err "git diff --name-only failed"
    exit 1
  }
  git diff --name-status --no-renames "${MERGE_BASE_SHA}...${HEAD_SHA}" > "$CHANGED_STATUS_FILE" || {
    err "git diff --name-status failed"
    exit 1
  }
  php scripts/ci/affected-tests.php \
    --files "$CHANGED_FILE" \
    --name-status "$CHANGED_STATUS_FILE" \
    --git-ref "$HEAD_SHA" \
    --base-ref "$MERGE_BASE_SHA" \
    --repo "$ROOT_DIR" > "$ART_DIR/affected.json" || {
    err "affected-tests.php failed"
    exit 1
  }
  php -r '
    $path = $argv[1];
    $art = $argv[2];
    $d = json_decode((string) file_get_contents($path), true);
    if (! is_array($d)) { fwrite(STDERR, "invalid affected-tests JSON\n"); exit(1); }
    $groups = array_values(array_filter(array_map("strval", (array) ($d["pest_groups"] ?? [])), static fn ($v) => $v !== ""));
    $dirs = array_values(array_filter(array_map("strval", (array) ($d["e2e_dirs"] ?? [])), static fn ($v) => $v !== ""));
    $smoke = array_values(array_filter(array_map("strval", (array) ($d["e2e_smoke_specs"] ?? [])), static fn ($v) => $v !== ""));
    file_put_contents($art . "/pest_groups.txt", $groups === [] ? "" : implode("\n", $groups) . "\n");
    file_put_contents($art . "/e2e_dirs.txt", $dirs === [] ? "" : implode("\n", $dirs) . "\n");
    file_put_contents($art . "/e2e_smoke_specs.txt", $smoke === [] ? "" : implode("\n", $smoke) . "\n");
    echo "TIER=" . (string) ($d["tier"] ?? "core") . "\n";
    echo "ATTEST_TIER=" . (string) ($d["attest_tier"] ?? "core_full") . "\n";
    echo "E2E_MODE=" . (string) ($d["attest_e2e_mode"] ?? $d["e2e_mode"] ?? "none") . "\n";
    echo "MOBILE_NEEDED=" . (! empty($d["mobile_needed"]) ? "true" : "false") . "\n";
  ' "$ART_DIR/affected.json" "$ART_DIR" > "$ART_DIR/affected.env" || {
    err "cannot parse affected-tests JSON"
    exit 1
  }
  ATTEST_TIER="$(sed -n 's/^ATTEST_TIER=//p' "$ART_DIR/affected.env" | head -n 1)"
  E2E_MODE="$(sed -n 's/^E2E_MODE=//p' "$ART_DIR/affected.env" | head -n 1)"
  MOBILE_NEEDED="$(sed -n 's/^MOBILE_NEEDED=//p' "$ART_DIR/affected.env" | head -n 1)"
  if [ "$ATTEST_TIER" = "core_full" ]; then
    err "attest_tier=core_full requires bash scripts/ci/fleet-attest.sh"
    exit 2
  fi
  if [ "$ATTEST_TIER" = "infra" ]; then
    err "refusing attestation: attest_tier=infra"
    exit 2
  fi
  if [ "$ATTEST_TIER" != "module" ] && [ "$ATTEST_TIER" != "core_additive" ]; then
    err "refusing attestation: unsupported attest_tier=${ATTEST_TIER:-unknown}"
    exit 2
  fi
  case "$E2E_MODE" in
    none|selective) ;;
    *)
      err "refusing attestation: unsupported attest_e2e_mode=${E2E_MODE:-unknown}"
      exit 2
      ;;
  esac

  mapfile -t PEST_GROUPS < <(grep -v '^$' "$ART_DIR/pest_groups.txt" 2>/dev/null || true)
  mapfile -t E2E_DIRS < <(grep -v '^$' "$ART_DIR/e2e_dirs.txt" 2>/dev/null || true)
  mapfile -t E2E_SMOKE_SPECS < <(grep -v '^$' "$ART_DIR/e2e_smoke_specs.txt" 2>/dev/null || true)
  if [ "${#PEST_GROUPS[@]}" -eq 0 ]; then
    err "refusing attestation: pest_groups is empty"
    exit 2
  fi
  for g in "${PEST_GROUPS[@]}"; do
    if [[ ! "$g" =~ ^[a-z0-9][a-z0-9-]*$ ]]; then
      err "invalid Pest group name: '$g'"
      exit 2
    fi
  done
  for d in "${E2E_DIRS[@]}"; do
    if [[ ! "$d" =~ ^[a-z0-9-]+$ ]]; then
      err "invalid E2E dir name: '$d'"
      exit 2
    fi
  done
  for s in "${E2E_SMOKE_SPECS[@]}"; do
    if [[ ! "$s" =~ ^tests/e2e/[a-z0-9-]+/[A-Za-z0-9._/-]+\.spec\.ts$ ]]; then
      err "invalid E2E smoke spec: '$s'"
      exit 2
    fi
  done

  local E2E_SPECS=() E2E_TESTS_PASSED=0 E2E_TESTS_FAILED=0 E2E_TESTS_FLAKY=0
  : > "$ART_DIR/e2e-specs.txt"
  if [ "$E2E_MODE" = "selective" ]; then
    : > "$ART_DIR/e2e-selected.txt"
    if [ "${#E2E_DIRS[@]}" -gt 0 ]; then
      local E2E_DIRS_STR
      E2E_DIRS_STR="$(printf '%s ' "${E2E_DIRS[@]}")"
      E2E_DIRS_STR="${E2E_DIRS_STR% }"
      bash scripts/ci/e2e-select.sh --root "$ROOT_DIR" --mode selective --dirs "$E2E_DIRS_STR" > "$ART_DIR/e2e-selected.txt" || {
        err "e2e-select.sh failed"
        exit 1
      }
      if ! grep -q . "$ART_DIR/e2e-selected.txt"; then
        err "E2E selection returned 0 specs for dirs: $E2E_DIRS_STR"
        exit 1
      fi
    fi
    {
      grep -v '^$' "$ART_DIR/e2e-selected.txt" || true
      if [ "${#E2E_SMOKE_SPECS[@]}" -gt 0 ]; then
        printf '%s\n' "${E2E_SMOKE_SPECS[@]}"
      fi
    } | sort -u > "$ART_DIR/e2e-specs.txt"
    mapfile -t E2E_SPECS < "$ART_DIR/e2e-specs.txt"
    if [ "${#E2E_SPECS[@]}" -eq 0 ]; then
      err "refusing attestation: e2e_mode=selective but no E2E specs resolved"
      exit 2
    fi
  else
    if [ "${#E2E_DIRS[@]}" -gt 0 ] || [ "${#E2E_SMOKE_SPECS[@]}" -gt 0 ]; then
      err "refusing attestation: e2e_mode=none but E2E dirs/smoke specs are present"
      exit 2
    fi
  fi

  reset_config_cache || {
    err "failed to clear config cache before quality gates"
    exit 1
  }

  # --- 17 non-mutating quality gates ---
  mapfile -t CHANGED_PHP < <(git diff --name-only --diff-filter=ACMR "${MERGE_BASE_SHA}...${HEAD_SHA}" -- '*.php' | grep -v '^$' || true)
  if [ "${#CHANGED_PHP[@]}" -gt 0 ]; then
    run_gate duster_lint ./vendor/bin/sail bin duster lint --no-interaction "${CHANGED_PHP[@]}"
  else
    log "quality gate: duster_lint (no changed PHP files)"
  fi
  run_gate date_schemas bash scripts/check-date-schemas.sh
  if command -v composer >/dev/null 2>&1; then
    run_gate composer_validate composer validate --strict
  else
    run_gate composer_validate ./vendor/bin/sail composer validate --strict
  fi
  # package.json only exposes blade:formatter (--write); --check-formatted is its non-mutating check.
  run_gate blade_formatter ./vendor/bin/sail npx blade-formatter --check-formatted resources/**/*.blade.php
  run_gate format_check ./vendor/bin/sail npm run format:check
  # package.json lint runs eslint --fix; lint:check is the non-mutating equivalent.
  run_gate lint ./vendor/bin/sail npm run lint:check
  run_gate phpstan ./vendor/bin/sail bin phpstan analyze
  run_gate types ./vendor/bin/sail npm run types
  run_gate check_menu_icons ./vendor/bin/sail npm run check:menu-icons
  run_gate check_raw_colors ./vendor/bin/sail npm run check:raw-colors
  run_gate check_formatters ./vendor/bin/sail npm run check:formatters
  run_gate check_backend_lang_keys ./vendor/bin/sail npm run check:backend-lang-keys
  run_gate check_filter_labels ./vendor/bin/sail npm run check:filter-labels
  run_gate check_duplication ./vendor/bin/sail npm run check:duplication
  run_gate check_data_migration_wording ./vendor/bin/sail npm run check:data-migration-wording
  run_gate frontend_unit ./vendor/bin/sail npm run test:frontend-unit
  run_gate npm_build ./vendor/bin/sail npm run build
  local MOBILE_SYNC_STATUS="skip"
  if [ "$MOBILE_NEEDED" = "true" ]; then
    run_gate mobile_sync ./vendor/bin/sail npm run mobile:sync
    require_clean_git || {
      err "mobile_sync changed the working tree"
      exit 1
    }
    MOBILE_SYNC_STATUS="pass"
  fi

  # --- Pest affected groups with Clover coverage ---
  reset_config_cache || {
    err "failed to clear config cache before Pest"
    exit 1
  }
  local HAS_CHANGED_APP_PHP=0
  if git diff --name-only --diff-filter=ACMR "${MERGE_BASE_SHA}...${HEAD_SHA}" -- 'app/*.php' | grep -q .; then
    HAS_CHANGED_APP_PHP=1
  fi
  local PARTITION_OUT COV_GROUPS_STR GUARD_GROUPS_STR
  PARTITION_OUT="$(partition_pest_groups "$HAS_CHANGED_APP_PHP" "${PEST_GROUPS[@]}")"
  COV_GROUPS_STR="$(printf '%s\n' "$PARTITION_OUT" | sed -n 's/^COV=//p' | head -n 1)"
  GUARD_GROUPS_STR="$(printf '%s\n' "$PARTITION_OUT" | sed -n 's/^GUARD=//p' | head -n 1)"
  local COV_GROUPS=() GUARD_GROUPS=()
  if [ -n "$COV_GROUPS_STR" ]; then
    read -r -a COV_GROUPS <<< "$COV_GROUPS_STR"
  fi
  if [ -n "$GUARD_GROUPS_STR" ]; then
    read -r -a GUARD_GROUPS <<< "$GUARD_GROUPS_STR"
  fi
  if [ "${#COV_GROUPS[@]}" -eq 0 ]; then
    err "refusing attestation: no Pest coverage groups selected"
    exit 2
  fi
  local COV_PEST_ARGS=(--colors=never)
  for g in "${COV_GROUPS[@]}"; do
    COV_PEST_ARGS+=("--group=$g")
  done
  local GUARD_PEST_ARGS=(--colors=never)
  for g in "${GUARD_GROUPS[@]}"; do
    GUARD_PEST_ARGS+=("--group=$g")
  done
  WORKSPACE_COV_FILE="$ROOT_DIR/coverage-attest-$$.xml"
  rm -f "$WORKSPACE_COV_FILE"
  local PEST_LOG="$ART_DIR/pest.log"
  ./vendor/bin/sail php -d pcov.directory=app artisan test "${COV_PEST_ARGS[@]}" \
    --coverage-clover="/var/www/html/$(basename "$WORKSPACE_COV_FILE")" 2>&1 | tee "$ART_DIR/pest-cov.log"
  local COV_STATUS=${PIPESTATUS[0]}
  if [ "$COV_STATUS" -ne 0 ]; then
    err "Pest coverage pass failed (exit $COV_STATUS)"
    exit 1
  fi
  if [ ! -s "$WORKSPACE_COV_FILE" ]; then
    err "Pest coverage Clover XML was not created"
    exit 1
  fi
  local COV_PASSED
  COV_PASSED="$(pest_tests_passed "$ART_DIR/pest-cov.log" || true)"
  if ! [[ "$COV_PASSED" =~ ^[0-9]+$ ]] || [ "$COV_PASSED" -lt 1 ]; then
    err "Pest coverage pass ran 0 passing tests; refusing attestation"
    exit 1
  fi
  local PEST_TESTS_PASSED
  if [ "${#GUARD_GROUPS[@]}" -gt 0 ]; then
    ./vendor/bin/sail php -d pcov.enabled=0 artisan test "${GUARD_PEST_ARGS[@]}" 2>&1 | tee "$ART_DIR/pest-guard.log"
    local GUARD_STATUS=${PIPESTATUS[0]}
    if [ "$GUARD_STATUS" -ne 0 ]; then
      err "Pest guard pass failed (exit $GUARD_STATUS)"
      exit 1
    fi
    local GUARD_PASSED
    GUARD_PASSED="$(pest_tests_passed "$ART_DIR/pest-guard.log" || true)"
    if ! [[ "$GUARD_PASSED" =~ ^[0-9]+$ ]] || [ "$GUARD_PASSED" -lt 1 ]; then
      err "Pest guard pass ran 0 passing tests; refusing attestation"
      exit 1
    fi
    cat "$ART_DIR/pest-cov.log" "$ART_DIR/pest-guard.log" > "$PEST_LOG"
    PEST_TESTS_PASSED=$((COV_PASSED + GUARD_PASSED))
  else
    cp "$ART_DIR/pest-cov.log" "$PEST_LOG"
    PEST_TESTS_PASSED="$COV_PASSED"
  fi
  sed -i 's#/var/www/html/app/#app/#g' "$WORKSPACE_COV_FILE"
  local COVERAGE_STATEMENTS
  COVERAGE_STATEMENTS="$(coverage_statements_total "$WORKSPACE_COV_FILE" || true)"
  if ! [[ "$COVERAGE_STATEMENTS" =~ ^[0-9]+$ ]] || [ "$COVERAGE_STATEMENTS" -lt 1 ]; then
    err "coverage statements total is 0 or unreadable; refusing attestation"
    exit 1
  fi
  local COVERAGE_XML_SHA256 COVERAGE_GZ_SHA256
  COVERAGE_XML_SHA256="$(sha256sum "$WORKSPACE_COV_FILE" | awk '{print $1}')"
  gzip -9 -n -c "$WORKSPACE_COV_FILE" > "$ART_DIR/coverage.xml.gz" || {
    err "gzip of coverage.xml failed"
    exit 1
  }
  COVERAGE_GZ_SHA256="$(sha256sum "$ART_DIR/coverage.xml.gz" | awk '{print $1}')"
  mv "$WORKSPACE_COV_FILE" "$ART_DIR/coverage.xml"
  WORKSPACE_COV_FILE=""

  local MIGRATE_FRESH_SEED_STATUS="skip"
  if [ "$ATTEST_TIER" = "core_additive" ]; then
    log "running migrate:fresh --seed for core_additive"
    if ! ./vendor/bin/sail artisan migrate:fresh --seed --force; then
      err "migrate:fresh --seed failed"
      exit 1
    fi
    MIGRATE_FRESH_SEED_STATUS="pass"
  fi

  # --- Optional selective E2E ---
  if [ "$E2E_MODE" = "selective" ]; then
    reset_config_cache || {
      err "failed to clear config cache before E2E"
      exit 1
    }
    local E2E_LOG="$ART_DIR/e2e.log"
    PLAYWRIGHT_PHP_BINARY="${PLAYWRIGHT_PHP_BINARY:-$ROOT_DIR/scripts/sail-php}" VITE_E2E=1 \
      bash scripts/e2e-full.sh "${E2E_SPECS[@]}" --reporter=line 2>&1 | tee "$E2E_LOG"
    local E2E_STATUS=${PIPESTATUS[0]}
    if [ "$E2E_STATUS" -ne 0 ]; then
      err "E2E failed (exit $E2E_STATUS)"
      exit 1
    fi
    local E2E_COUNTS E2E_PASSED E2E_FLAKY E2E_FAILED E2E_SKIPPED
    E2E_COUNTS="$(parse_playwright_summary "$E2E_LOG" || true)"
    if [ -z "$E2E_COUNTS" ]; then
      err "cannot parse Playwright summary from $E2E_LOG"
      exit 1
    fi
    read -r E2E_PASSED E2E_FLAKY E2E_FAILED E2E_SKIPPED <<< "$E2E_COUNTS"
    if ! [[ "$E2E_PASSED" =~ ^[0-9]+$ && "$E2E_FLAKY" =~ ^[0-9]+$ && "$E2E_FAILED" =~ ^[0-9]+$ ]]; then
      err "invalid Playwright counts: $E2E_COUNTS"
      exit 1
    fi
    if [ "$E2E_FAILED" -ne 0 ]; then
      err "Playwright reported failed=$E2E_FAILED; refusing attestation"
      exit 1
    fi
    E2E_TESTS_PASSED=$((E2E_PASSED + E2E_FLAKY))
    E2E_TESTS_FAILED=$E2E_FAILED
    E2E_TESTS_FLAKY=$E2E_FLAKY
    if [ "$E2E_TESTS_PASSED" -lt 1 ]; then
      err "Playwright ran 0 passing/flaky tests; refusing attestation"
      exit 1
    fi
  fi

  # --- Re-verify workspace invariants ---
  reset_config_cache || {
    err "failed to clear config cache before attestation"
    exit 1
  }
  if [ -f bootstrap/cache/config.php ]; then
    err "bootstrap/cache/config.php still exists"
    exit 1
  fi
  require_clean_git || {
    err "working tree changed during attestation run"
    exit 1
  }
  local CURRENT_HEAD
  CURRENT_HEAD="$(git rev-parse --verify HEAD)"
  if [ "$CURRENT_HEAD" != "$HEAD_SHA" ]; then
    err "HEAD moved during attestation run: $CURRENT_HEAD != $HEAD_SHA"
    exit 1
  fi
  ensure_key_file "$KEY_FILE" || exit 1

  # --- Build and sign attestation.json ---
  ATT_ART_DIR="$ART_DIR" \
  ATT_REPOSITORY="$REPOSITORY" \
  ATT_BASE_REF="$BASE_REF" \
  ATT_MERGE_BASE_SHA="$MERGE_BASE_SHA" \
  ATT_HEAD_SHA="$HEAD_SHA" \
  ATT_TREE_SHA="$TREE_SHA" \
  ATT_ATTEST_TIER="$ATTEST_TIER" \
  ATT_ATTEST_E2E_MODE="$E2E_MODE" \
  ATT_MOBILE_SYNC="$MOBILE_SYNC_STATUS" \
  ATT_MIGRATE_FRESH_SEED="$MIGRATE_FRESH_SEED_STATUS" \
  ATT_COVERAGE_XML_SHA256="$COVERAGE_XML_SHA256" \
  ATT_COVERAGE_GZ_SHA256="$COVERAGE_GZ_SHA256" \
  ATT_COVERAGE_STATEMENTS="$COVERAGE_STATEMENTS" \
  ATT_PEST_TESTS_PASSED="$PEST_TESTS_PASSED" \
  ATT_E2E_TESTS_PASSED="$E2E_TESTS_PASSED" \
  ATT_E2E_TESTS_FAILED="$E2E_TESTS_FAILED" \
  ATT_E2E_TESTS_FLAKY="$E2E_TESTS_FLAKY" \
  php -r '
    $art = (string) getenv("ATT_ART_DIR");
    $readList = static function (string $file): array {
      if (! is_file($file)) { return []; }
      $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
      return array_values(array_filter(array_map("trim", $lines), static fn ($v) => $v !== ""));
    };
    $pestGroups = $readList($art . "/pest_groups.txt");
    $e2eDirs = $readList($art . "/e2e_dirs.txt");
    $e2eSpecs = $readList($art . "/e2e-specs.txt");
    $e2eSmokeSpecs = $readList($art . "/e2e_smoke_specs.txt");
    $quality = [];
    foreach ([
      "duster_lint", "date_schemas", "composer_validate", "blade_formatter",
      "format_check", "lint", "phpstan", "types", "check_menu_icons",
      "check_raw_colors", "check_formatters", "check_backend_lang_keys",
      "check_filter_labels", "check_duplication", "check_data_migration_wording", "frontend_unit", "npm_build",
    ] as $check) { $quality[$check] = "pass"; }
    $quality["mobile_sync"] = (string) getenv("ATT_MOBILE_SYNC");
    $quality["migrate_fresh_seed"] = (string) getenv("ATT_MIGRATE_FRESH_SEED");
    $attestTier = (string) getenv("ATT_ATTEST_TIER");
    $attestE2eMode = (string) getenv("ATT_ATTEST_E2E_MODE");
    $payload = [
      "schema_version" => 2,
      "repository" => (string) getenv("ATT_REPOSITORY"),
      "base_ref" => (string) getenv("ATT_BASE_REF"),
      "merge_base_sha" => (string) getenv("ATT_MERGE_BASE_SHA"),
      "head_sha" => (string) getenv("ATT_HEAD_SHA"),
      "tree_sha" => (string) getenv("ATT_TREE_SHA"),
      "generated_at_utc" => gmdate("Y-m-d\TH:i:s\Z"),
      "tier" => $attestTier,
      "attest_tier" => $attestTier,
      "e2e_mode" => $attestE2eMode,
      "attest_e2e_mode" => $attestE2eMode,
      "pest_groups" => $pestGroups,
      "e2e_dirs" => $e2eDirs,
      "e2e_smoke_specs" => $e2eSmokeSpecs,
      "coverage_xml_sha256" => (string) getenv("ATT_COVERAGE_XML_SHA256"),
      "coverage_gz_sha256" => (string) getenv("ATT_COVERAGE_GZ_SHA256"),
      "gates" => [
        "quality" => $quality,
        "pest" => [
          "groups_executed" => $pestGroups,
          "tests_passed" => (int) getenv("ATT_PEST_TESTS_PASSED"),
          "tests_failed" => 0,
          "coverage_statements_total" => (int) getenv("ATT_COVERAGE_STATEMENTS"),
        ],
        "e2e" => [
          "specs_executed" => $e2eSpecs,
          "tests_passed" => (int) getenv("ATT_E2E_TESTS_PASSED"),
          "tests_failed" => (int) getenv("ATT_E2E_TESTS_FAILED"),
          "tests_flaky" => (int) getenv("ATT_E2E_TESTS_FLAKY"),
        ],
      ],
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($art . "/attestation.json", $json) === false) { exit(1); }
  ' || {
    err "failed to write attestation.json"
    exit 1
  }
  local JSON_SIZE
  JSON_SIZE="$(stat -c '%s' "$ART_DIR/attestation.json")"
  if [ "$JSON_SIZE" -gt 65536 ]; then
    err "attestation.json exceeds 64 KB"
    exit 1
  fi

  sign_attestation "$ART_DIR/attestation.json" "$ART_DIR/attestation.sig" "$KEY_FILE" || {
    err "failed to sign attestation.json"
    exit 1
  }
  local SIG
  SIG="$(cat "$ART_DIR/attestation.sig")"
  if [[ ! "$SIG" =~ ^[0-9a-f]{64}$ ]]; then
    err "attestation.sig is not 64 lowercase hex characters"
    exit 1
  fi

  local NOTE_REF="refs/notes/ci-attest/${HEAD_SHA}"
  local NOTE_OID
  NOTE_OID="$(build_note_commit "$ROOT_DIR" "$ART_DIR" "$HEAD_SHA" "$NOTE_REF" "$DRY_RUN")" || {
    err "failed to build note commit"
    exit 1
  }
  if [ -z "$NOTE_OID" ]; then
    err "empty note commit OID"
    exit 1
  fi

  if [ "$DRY_RUN" = "1" ]; then
    log "dry-run: signed note commit $NOTE_OID for $NOTE_REF (not pushed)"
    log "artifacts: $ART_DIR"
    exit 0
  fi

  if command -v rtk >/dev/null 2>&1; then
    rtk git push origin "${NOTE_OID}:refs/notes/ci-attest/${HEAD_SHA}" || {
      err "failed to push note ref $NOTE_REF"
      exit 1
    }
  else
    git push origin "${NOTE_OID}:refs/notes/ci-attest/${HEAD_SHA}" || {
      err "failed to push note ref $NOTE_REF"
      exit 1
    }
  fi
  local REMOTE_OID
  REMOTE_OID="$(git ls-remote --refs origin "refs/notes/ci-attest/${HEAD_SHA}" | awk 'NR==1 {print $1}')"
  if [ -z "$REMOTE_OID" ] || [ "$REMOTE_OID" != "$NOTE_OID" ]; then
    err "remote note ref verification failed: expected $NOTE_OID, got ${REMOTE_OID:-empty}"
    exit 1
  fi
  log "attestation pushed and verified: $NOTE_REF -> $NOTE_OID"
  log "artifacts: $ART_DIR"
}

if [ "$SELF_TEST" -eq 1 ]; then
  run_self_test
  exit $?
fi

run_main
