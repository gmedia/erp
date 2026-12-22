#!/usr/bin/env bash
# Fleet signed attestation producer for core_full (issue #1668).
#
# Usage:
#   bash scripts/ci/fleet-attest.sh [--dry-run] [--local-only] [--base-ref main] [--key-file PATH]
#   bash scripts/ci/fleet-attest.sh --self-test
#
# Workers are read from FLEET_ATTEST_WORKERS_FILE (default
# ~/.config/erp-ci/fleet-workers); --local-only runs on the current host only.

set -uo pipefail
set +x
unset CI_ATTESTATION_HMAC_SECRET CI_ATTESTATION_HMAC_SECRET_PREV

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SELF_PATH="${BASH_SOURCE[0]}"
KEY_FILE="${FLEET_ATTEST_KEY_FILE:-$HOME/.config/erp-ci/attestation.key}"
BASE_BRANCH="${FLEET_ATTEST_BASE_REF:-main}"
WORKERS_FILE="${FLEET_ATTEST_WORKERS_FILE:-$HOME/.config/erp-ci/fleet-workers}"
REMOTE_DIR="${FLEET_ATTEST_REMOTE_DIR:-$ROOT_DIR}"
DRY_RUN=0
SELF_TEST=0
LOCAL_ONLY=0
WORKERS=()
PEST_TOTAL=""
E2E_TOTAL=""

log() { printf '[fleet-attest] %s\n' "$*"; }
err() { printf '[fleet-attest] ERROR: %s\n' "$*" >&2; }

load_shard_totals() {
  if [ -n "$PEST_TOTAL" ] && [ -n "$E2E_TOTAL" ]; then
    return 0
  fi
  if ! command -v php >/dev/null 2>&1; then
    err "php not found in PATH"
    return 1
  fi
  local config="$ROOT_DIR/.github/ci/shards.config.json" parsed
  if [ ! -f "$config" ] || [ -L "$config" ]; then
    err "shards config missing: .github/ci/shards.config.json"
    return 1
  fi
  parsed="$(php -r '
    $raw = file_get_contents($argv[1]);
    if ($raw === false) { exit(1); }
    try { $d = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); } catch (Throwable $e) { exit(1); }
    if (! is_array($d)) { exit(1); }
    foreach (["pest", "e2e"] as $key) {
      $v = $d[$key] ?? null;
      if (! is_int($v) || $v < 1) { exit(1); }
      echo $key, "=", $v, "\n";
    }
  ' "$config" 2>/dev/null || true)"
  PEST_TOTAL="$(printf '%s\n' "$parsed" | sed -n 's/^pest=//p')"
  E2E_TOTAL="$(printf '%s\n' "$parsed" | sed -n 's/^e2e=//p')"
  if [[ ! "$PEST_TOTAL" =~ ^[1-9][0-9]*$ ]] || [[ ! "$E2E_TOTAL" =~ ^[1-9][0-9]*$ ]]; then
    err "shards config missing or invalid: .github/ci/shards.config.json"
    PEST_TOTAL=""
    E2E_TOTAL=""
    return 1
  fi
  return 0
}

usage() {
  sed -n '2,11p' "$SELF_PATH" | sed 's/^# \{0,1\}//'
}

while [ "$#" -gt 0 ]; do
  case "$1" in
    --dry-run) DRY_RUN=1; shift ;;
    --self-test) SELF_TEST=1; shift ;;
    --local-only) LOCAL_ONLY=1; shift ;;
    --base-ref) BASE_BRANCH="${2:-}"; shift 2 ;;
    --base-ref=*) BASE_BRANCH="${1#*=}"; shift ;;
    --key-file) KEY_FILE="${2:-}"; shift 2 ;;
    --key-file=*) KEY_FILE="${1#*=}"; shift ;;
    --help|-h) usage; exit 0 ;;
    *) err "unknown argument: $1"; usage >&2; exit 2 ;;
  esac
done

live_demo_guard_command() {
  printf '%s' '[ "$(hostname -s)" != "bang-2" ] && [ ! -e /etc/erp-live-demo ] && [ "${ERP_ROLE:-}" != "live-demo" ] || exit 99'
}

validate_worker_target() {
  local target="${1:-}"
  if [ -z "$target" ] || [ "${#target}" -gt 253 ]; then
    return 1
  fi
  if [[ ! "$target" =~ ^[A-Za-z0-9][A-Za-z0-9._@-]*$ ]]; then
    return 1
  fi
  if printf '%s' "$target" | grep -Eiq '(^|[@.-])(bang-2|demo|prod)([.-]|$)'; then
    return 99
  fi
  return 0
}

load_workers() {
  WORKERS=()
  if [ "$LOCAL_ONLY" -eq 1 ]; then
    WORKERS=("local")
    return 0
  fi
  if [ ! -r "$WORKERS_FILE" ]; then
    err "workers file is missing or unreadable (set FLEET_ATTEST_WORKERS_FILE or pass --local-only)"
    return 1
  fi
  local line cleaned rc
  while IFS= read -r line || [ -n "$line" ]; do
    cleaned="${line%%#*}"
    cleaned="$(printf '%s' "$cleaned" | tr -d '[:space:]')"
    if [ -z "$cleaned" ]; then
      continue
    fi
    validate_worker_target "$cleaned"
    rc=$?
    if [ "$rc" -ne 0 ]; then
      err "refusing worker target at index ${#WORKERS[@]} (guard rc=$rc)"
      return 1
    fi
    WORKERS+=("$cleaned")
  done < "$WORKERS_FILE"
  if [ "${#WORKERS[@]}" -eq 0 ]; then
    err "workers file has no usable workers"
    return 1
  fi
  return 0
}

shards_for_worker() {
  local total="$1" workers="$2" index="$3" shard
  for ((shard = 1; shard <= total; shard++)); do
    if [ $(( (shard - 1) % workers )) -eq "$index" ]; then
      printf '%s\n' "$shard"
    fi
  done
}

# Stop workers that have not recorded success (plus the scp/ssh child each subshell blocks on)
# and reap them. Succeeded workers are skipped: their PID may have been recycled.
# Usage: stop_unfinished_workers LOG_DIR PID...   (PID n belongs to worker#n)
stop_unfinished_workers() {
  local log_dir="$1" i pid
  shift
  local -a all=("$@") targets=()
  for ((i = 0; i < ${#all[@]}; i++)); do
    if [ "$(cat "$log_dir/worker-$((i + 1)).status" 2>/dev/null)" != "0" ]; then
      targets+=("${all[$i]}")
    fi
  done
  if [ "${#targets[@]}" -eq 0 ]; then
    return 0
  fi
  log "fail-fast: stopping ${#targets[@]} unfinished worker(s)"
  for pid in "${targets[@]}"; do
    # Freeze the subshell first so it cannot print "Terminated" for its killed child;
    # SIGKILL also ends a stopped process.
    kill -STOP "$pid" 2>/dev/null || true
    pkill -TERM -P "$pid" 2>/dev/null || true
    kill -KILL "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
  done
}

# Poll workers every POLL_SECONDS; on the first failure stop the siblings and return 1.
# Contract: PID n belongs to worker#n, which writes its exit code to LOG_DIR/worker-n.status.
# Usage: wait_workers_fail_fast LOG_DIR POLL_SECONDS PID...
wait_workers_fail_fast() {
  local log_dir="$1" poll="$2" i rc status_file pending
  shift 2
  local -a wpids=("$@")
  while :; do
    pending=0
    for ((i = 0; i < ${#wpids[@]}; i++)); do
      status_file="$log_dir/worker-$((i + 1)).status"
      rc="$(cat "$status_file" 2>/dev/null)" || rc=""
      if [ -z "$rc" ]; then
        if kill -0 "${wpids[$i]}" 2>/dev/null; then
          pending=1
          continue
        fi
        # Liveness is checked before this re-read: once the process is gone its status file is
        # final, so a worker that finished between the two reads is not mistaken for a failure.
        rc="$(cat "$status_file" 2>/dev/null)" || rc=""
      fi
      if [ "$rc" != "0" ]; then
        err "worker#$((i + 1)) failed (see $log_dir/worker-$((i + 1)).log)"
        stop_unfinished_workers "$log_dir" "${wpids[@]}"
        return 1
      fi
    done
    if [ "$pending" -eq 0 ]; then
      wait "${wpids[@]}" 2>/dev/null || true
      return 0
    fi
    sleep "$poll"
  done
}

ensure_key_file() {
  local key_file="$1"
  if [ -z "$key_file" ] || [ ! -f "$key_file" ] || [ -L "$key_file" ]; then
    err "attestation key file missing or symlink"
    return 1
  fi
  local mode
  mode="$(stat -c '%a' "$key_file" 2>/dev/null || true)"
  if [ -z "$mode" ] || [ $((8#$mode & 8#077)) -ne 0 ] || [ $((8#$mode & 8#400)) -eq 0 ]; then
    err "attestation key file must be mode 0600"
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
  [ -n "$url" ] || return 1
  printf '%s' "$url"
}

require_clean_git() {
  local dirty
  dirty="$(git status --porcelain=v1 --untracked-files=all)"
  if [ -n "$dirty" ]; then
    err "working tree is not clean"
    return 1
  fi
  return 0
}

build_worker_script() {
  local worker_index="$1" pest_csv="$2" e2e_csv="$3" has_quality="$4" mobile_needed="$5"
  local art_dir="$6" head_sha="$7" tree_sha="$8" merge_base_sha="$9" repository="${10}" base_ref="${11}"
  if [ -z "$PEST_TOTAL" ] || [ -z "$E2E_TOTAL" ]; then
    err "shard totals not loaded"
    return 1
  fi
  local guard
  guard="$(live_demo_guard_command)"
  printf '#!/usr/bin/env bash\n'
  printf 'set -uo pipefail\n'
  printf '%s || exit 99\n' "$guard"
  printf 'export PATH="$HOME/.local/bin:$PATH"\n'
  printf 'exec </dev/null\n'
  printf 'WORKER_INDEX=%q\n' "$worker_index"
  printf 'ART_DIR=%q\n' "$art_dir"
  printf 'HEAD_SHA=%q\n' "$head_sha"
  printf 'TREE_SHA=%q\n' "$tree_sha"
  printf 'MERGE_BASE_SHA=%q\n' "$merge_base_sha"
  printf 'REPOSITORY=%q\n' "$repository"
  printf 'BASE_REF=%q\n' "$base_ref"
  printf 'REMOTE_DIR=%q\n' "$REMOTE_DIR"
  printf 'PEST_SHARDS=(%s)\n' "$pest_csv"
  printf 'E2E_SHARDS=(%s)\n' "$e2e_csv"
  printf 'PEST_TOTAL=%q\n' "$PEST_TOTAL"
  printf 'E2E_TOTAL=%q\n' "$E2E_TOTAL"
  printf 'HAS_QUALITY=%q\n' "$has_quality"
  printf 'MOBILE_NEEDED=%q\n' "$mobile_needed"
  cat <<'WORKER_SCRIPT'
cd "$REMOTE_DIR" || exit 1
ROOT_DIR="$REMOTE_DIR"
exec 9>/tmp/erp-worker-attest.lock
flock -n 9 || { echo "LOCK_BUSY" >&2; exit 1; }
ORIG_REF="$(git symbolic-ref -q --short HEAD || true)"
ORIG_HEAD="$(git rev-parse HEAD)"
restore_worker() {
  if [ -n "$ORIG_REF" ]; then
    git checkout -q "$ORIG_REF" 2>/dev/null || true
  else
    git checkout -q --detach "$ORIG_HEAD" 2>/dev/null || true
  fi
  ./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || true
  rm -f bootstrap/cache/config.php
}
trap restore_worker EXIT
if ! git cat-file -e "${HEAD_SHA}^{commit}" 2>/dev/null; then
  git fetch --no-tags --quiet origin "$HEAD_SHA" || exit 1
fi
git checkout -q --detach "$HEAD_SHA" || exit 1
require_clean_git() {
  local dirty
  dirty="$(git status --porcelain=v1 --untracked-files=all)"
  [ -z "$dirty" ] || { echo "WORKTREE_DIRTY" >&2; return 1; }
}
[ "$(git rev-parse HEAD)" = "$HEAD_SHA" ] || { echo "HEAD_MISMATCH" >&2; exit 1; }
[ "$(git rev-parse "${HEAD_SHA}^{tree}")" = "$TREE_SHA" ] || { echo "TREE_MISMATCH" >&2; exit 1; }
require_clean_git || exit 1
mkdir -p "$ART_DIR"
chmod 700 "$ART_DIR"
rm -f "$ART_DIR"/result-pest-*.json "$ART_DIR"/result-e2e-*.json "$ART_DIR"/coverage-pest-shard-*.xml "$ART_DIR"/pest-*.log "$ART_DIR"/e2e-*.log
./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || true
rm -f bootstrap/cache/config.php
if [ "$HAS_QUALITY" = "1" ]; then
  mapfile -t CHANGED_PHP < <(git diff --name-only --no-renames --diff-filter=ACMR "${MERGE_BASE_SHA}...${HEAD_SHA}" -- '*.php' | grep -v '^$' || true)
  if [ "${#CHANGED_PHP[@]}" -gt 0 ]; then
    ./vendor/bin/sail bin duster lint --no-interaction "${CHANGED_PHP[@]}" || exit 1
  fi
  bash scripts/check-date-schemas.sh || exit 1
  if command -v composer >/dev/null 2>&1; then
    composer validate --strict || exit 1
  else
    ./vendor/bin/sail composer validate --strict || exit 1
  fi
  ./vendor/bin/sail npx blade-formatter --check-formatted 'resources/**/*.blade.php' || exit 1
  ./vendor/bin/sail npm run format:check || exit 1
  ./vendor/bin/sail npm run lint:check || exit 1
  ./vendor/bin/sail bin phpstan analyze || exit 1
  ./vendor/bin/sail npm run types || exit 1
  ./vendor/bin/sail npm run check:menu-icons || exit 1
  ./vendor/bin/sail npm run check:raw-colors || exit 1
  ./vendor/bin/sail npm run check:formatters || exit 1
  ./vendor/bin/sail npm run check:backend-lang-keys || exit 1
  ./vendor/bin/sail npm run check:filter-labels || exit 1
  ./vendor/bin/sail npm run check:duplication || exit 1
  ./vendor/bin/sail npm run check:data-migration-wording || exit 1
  ./vendor/bin/sail npm run build || exit 1
  if [ "$MOBILE_NEEDED" = "true" ]; then
    ./vendor/bin/sail npm run mobile:sync || exit 1
    require_clean_git || exit 1
  fi
fi
if [ "${#PEST_SHARDS[@]}" -gt 0 ]; then
  ./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || true
  rm -f bootstrap/cache/config.php
  for shard in "${PEST_SHARDS[@]}"; do
    log_file="$ART_DIR/pest-${shard}.log"
    ./vendor/bin/sail php -d pcov.directory=app artisan test --colors=never \
      --shard="${shard}/${PEST_TOTAL}" \
      --coverage-clover="/var/www/html/coverage-pest-shard-${shard}.xml" 2>&1 | tee "$log_file"
    status=${PIPESTATUS[0]}
    [ "$status" -eq 0 ] || exit 1
    host_cov="$ROOT_DIR/coverage-pest-shard-${shard}.xml"
    [ -s "$host_cov" ] || { echo "MISSING_COVERAGE_SHARD_${shard}" >&2; exit 1; }
    mv "$host_cov" "$ART_DIR/coverage-pest-shard-${shard}.xml"
    sed -i 's#/var/www/html/app/#app/#g' "$ART_DIR/coverage-pest-shard-${shard}.xml"
    passed="$(php -r '
      $raw = (string) @file_get_contents($argv[1]);
      $plain = preg_replace("/\x1B\[[0-9;]*[A-Za-z]/", "", $raw);
      if (preg_match_all("/^[[:space:]]*Tests:.*$/m", (string) $plain, $m) === 0) { exit(1); }
      $line = end($m[0]);
      if (preg_match_all("/([0-9]+)[[:space:]]+passed/", $line, $p) === 0) { exit(1); }
      echo (int) end($p[1]);
    ' "$log_file" 2>/dev/null || true)"
    [[ "$passed" =~ ^[0-9]+$ ]] && [ "$passed" -ge 1 ] || { echo "PEST_PASSED_INVALID_${shard}" >&2; exit 1; }
    printf '{"kind":"pest","shard":%d,"tests_passed":%d,"tests_failed":0,"coverage_xml":"coverage-pest-shard-%d.xml"}\n' \
      "$shard" "$passed" "$shard" > "$ART_DIR/result-pest-${shard}.json"
  done
fi
if [ "${#E2E_SHARDS[@]}" -gt 0 ]; then
  ./vendor/bin/sail artisan migrate:fresh --seed --force || exit 1
  ./vendor/bin/sail artisan config:clear >/dev/null 2>&1 || true
  rm -f bootstrap/cache/config.php
  for shard in "${E2E_SHARDS[@]}"; do
    mapfile -t SPECS < <(bash scripts/ci/e2e-select.sh --root "$ROOT_DIR" --mode full --shard "${shard}/${E2E_TOTAL}" | grep -v '^$' || true)
    if [ "${#SPECS[@]}" -eq 0 ]; then
      echo "EMPTY_E2E_SHARD_${shard}" >&2
      exit 1
    fi
    log_file="$ART_DIR/e2e-${shard}.log"
    PLAYWRIGHT_PHP_BINARY="${PLAYWRIGHT_PHP_BINARY:-$ROOT_DIR/scripts/sail-php}" VITE_E2E=1 \
      bash scripts/e2e-full.sh "${SPECS[@]}" --reporter=line 2>&1 | tee "$log_file"
    status=${PIPESTATUS[0]}
    [ "$status" -eq 0 ] || exit 1
    counts="$(php -r '
      $raw = (string) @file_get_contents($argv[1]);
      if (preg_match_all("/flaky=([0-9]+) failed=([0-9]+) skipped=([0-9]+) passed=([0-9]+)/", $raw, $m, PREG_SET_ORDER) === 0) { exit(1); }
      $last = end($m);
      echo (int) $last[4], " ", (int) $last[1], " ", (int) $last[2], " ", (int) $last[3];
    ' "$log_file" 2>/dev/null || true)"
    [ -n "$counts" ] || { echo "E2E_COUNTS_INVALID_${shard}" >&2; exit 1; }
    read -r E2E_PASSED E2E_FLAKY E2E_FAILED E2E_SKIPPED <<< "$counts"
    [[ "$E2E_PASSED" =~ ^[0-9]+$ && "$E2E_FLAKY" =~ ^[0-9]+$ && "$E2E_FAILED" =~ ^[0-9]+$ ]] || exit 1
    [ "$E2E_FAILED" -eq 0 ] || { echo "E2E_FAILED_${shard}" >&2; exit 1; }
    E2E_TOTAL_PASSED=$((E2E_PASSED + E2E_FLAKY))
    [ "$E2E_TOTAL_PASSED" -ge 1 ] || { echo "E2E_PASSED_ZERO_${shard}" >&2; exit 1; }
    php -r '
      $shard = (int) $argv[1];
      $passed = (int) $argv[2];
      $failed = (int) $argv[3];
      $flaky = (int) $argv[4];
      $specs = array_values(array_slice($argv, 5));
      echo json_encode([
        "kind" => "e2e",
        "shard" => $shard,
        "tests_passed" => $passed,
        "tests_failed" => $failed,
        "tests_flaky" => $flaky,
        "specs_executed" => $specs,
      ], JSON_UNESCAPED_SLASHES);
    ' "$shard" "$E2E_TOTAL_PASSED" "$E2E_FAILED" "$E2E_FLAKY" "${SPECS[@]}" > "$ART_DIR/result-e2e-${shard}.json"
  done
fi
WORKER_SCRIPT
}

self_test_fail_fast() {
  local fail=0 dir rc t0 slow failing child ok_fast ok_slow crashed
  dir="$(mktemp -d)"

  ( sleep 60; : ) & slow=$!
  ( echo 1 > "$dir/worker-2.status"; exit 1 ) & failing=$!
  child=""
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    child="$(pgrep -P "$slow" 2>/dev/null | head -n 1)"
    if [ -n "$child" ]; then break; fi
    sleep 0.1
  done
  t0=$SECONDS
  wait_workers_fail_fast "$dir" 0.2 "$slow" "$failing" > /dev/null 2> "$dir/err.txt"
  rc=$?
  if [ "$rc" -eq 0 ]; then
    err "self-test: fail-fast returned success although a worker failed"
    fail=1
  fi
  if [ $((SECONDS - t0)) -ge 20 ]; then
    err "self-test: fail-fast kept waiting for the still-running sibling worker"
    fail=1
  fi
  if ! grep -qF "worker#2 failed (see $dir/worker-2.log)" "$dir/err.txt"; then
    err "self-test: fail-fast did not report 'worker#2 failed (see ...)'"
    fail=1
  fi
  if kill -0 "$slow" 2>/dev/null; then
    err "self-test: fail-fast left the sibling worker running"
    kill -KILL "$slow" 2>/dev/null || true
    fail=1
  fi
  if [ -n "$child" ] && kill -0 "$child" 2>/dev/null; then
    err "self-test: fail-fast left the sibling worker's child process running"
    kill -KILL "$child" 2>/dev/null || true
    fail=1
  fi

  rm -f "$dir"/worker-*.status
  ( echo 0 > "$dir/worker-1.status" ) & ok_fast=$!
  ( sleep 1; echo 0 > "$dir/worker-2.status" ) & ok_slow=$!
  if ! wait_workers_fail_fast "$dir" 0.2 "$ok_fast" "$ok_slow" > /dev/null 2> "$dir/err.txt"; then
    err "self-test: fail-fast rejected workers that all succeeded"
    fail=1
  fi

  rm -f "$dir"/worker-*.status
  ( exit 3 ) & crashed=$!
  if wait_workers_fail_fast "$dir" 0.2 "$crashed" > /dev/null 2> "$dir/err.txt"; then
    err "self-test: fail-fast accepted a worker that died without recording success"
    fail=1
  fi

  rm -rf "$dir"
  return "$fail"
}

run_self_test() {
  local fail=0 tmp rc
  if ! load_shard_totals; then
    echo 'fleet-attest self-test: FAILED' >&2
    return 1
  fi
  for bad in 'bang-2' 'user@bang-2.example.internal' 'demo' 'prod-worker' 'worker.demo.internal' 'worker-1@prod.example.internal'; do
    if validate_worker_target "$bad" 2>/dev/null; then
      err "self-test: forbidden worker target accepted: $bad"
      fail=1
    fi
  done
  for good in 'worker-1' 'user@worker-1.example.internal' 'fleet-worker-03'; do
    if ! validate_worker_target "$good" 2>/dev/null; then
      err "self-test: valid worker target rejected: $good"
      fail=1
    fi
  done
  local guard
  guard="$(live_demo_guard_command)"
  for needle in 'hostname -s' 'bang-2' '/etc/erp-live-demo' 'ERP_ROLE' 'live-demo' 'exit 99'; do
    if ! printf '%s' "$guard" | grep -qF "$needle"; then
      err "self-test: live-demo guard missing '$needle'"
      fail=1
    fi
  done
  if grep -Eq '([0-9]{1,3}\.){3}[0-9]{1,3}' "$SELF_PATH"; then
    err "self-test: raw IPv4 literal found in fleet-attest.sh"
    fail=1
  fi
  local all10 all7
  all10="$(for w in 0 1 2 3 4; do shards_for_worker 10 5 "$w"; done | sort -n | tr '\n' ' ')"
  if [ "$all10" != "1 2 3 4 5 6 7 8 9 10 " ]; then
    err "self-test: 10-shard partition mismatch: $all10"
    fail=1
  fi
  all7="$(for w in 0 1 2 3 4; do shards_for_worker 7 5 "$w"; done | sort -n | tr '\n' ' ')"
  if [ "$all7" != "1 2 3 4 5 6 7 " ]; then
    err "self-test: 7-shard partition mismatch: $all7"
    fail=1
  fi
  local all_pest all_e2e expected_pest expected_e2e
  all_pest="$(for w in 0 1 2 3 4; do shards_for_worker "$PEST_TOTAL" 5 "$w"; done | sort -n | tr '\n' ' ')"
  expected_pest="$(seq 1 "$PEST_TOTAL" | tr '\n' ' ')"
  if [ "$all_pest" != "$expected_pest" ]; then
    err "self-test: configured pest shard partition mismatch: $all_pest"
    fail=1
  fi
  all_e2e="$(for w in 0 1 2 3 4; do shards_for_worker "$E2E_TOTAL" 5 "$w"; done | sort -n | tr '\n' ' ')"
  expected_e2e="$(seq 1 "$E2E_TOTAL" | tr '\n' ' ')"
  if [ "$all_e2e" != "$expected_e2e" ]; then
    err "self-test: configured e2e shard partition mismatch: $all_e2e"
    fail=1
  fi
  tmp="$(mktemp -d)"
  printf 'worker-1\nworker-2\n' > "$tmp/workers"
  WORKERS_FILE="$tmp/workers"
  LOCAL_ONLY=0
  if ! load_workers; then
    err "self-test: valid workers file rejected"
    fail=1
  elif [ "${#WORKERS[@]}" -ne 2 ]; then
    err "self-test: expected 2 workers, got ${#WORKERS[@]}"
    fail=1
  fi
  printf 'worker-1\nbang-2\n' > "$tmp/workers-bad"
  WORKERS_FILE="$tmp/workers-bad"
  if load_workers 2>/dev/null; then
    err "self-test: forbidden worker in file accepted"
    fail=1
  fi
  local script
  script="$(build_worker_script 0 '1 2 3' '1 2' 1 true '/tmp/erp-fleet-test' '1111111111111111111111111111111111111111' '2222222222222222222222222222222222222222' '3333333333333333333333333333333333333333' 'example/erp' 'refs/heads/main')"
  local first_line
  first_line="$(printf '%s\n' "$script" | head -n 1)"
  if [ "$first_line" != '#!/usr/bin/env bash' ]; then
    err "self-test: worker script header missing"
    fail=1
  fi
  if ! printf '%s\n' "$script" | sed -n '2,4p' | grep -qF 'exit 99'; then
    err "self-test: worker script does not start with live-demo guard"
    fail=1
  fi
  local -a needles=(
    'flock -n 9'
    'trap restore_worker EXIT'
    '--shard="${shard}/${PEST_TOTAL}"'
    '--coverage-clover='
    'migrate:fresh --seed --force'
    'e2e-select.sh --root "$ROOT_DIR" --mode full --shard "${shard}/${E2E_TOTAL}"'
    'e2e-full.sh "${SPECS[@]}" --reporter=line'
    "PEST_TOTAL=${PEST_TOTAL}"
    "E2E_TOTAL=${E2E_TOTAL}"
  )
  for needle in "${needles[@]}"; do
    if ! printf '%s' "$script" | grep -qF -- "$needle"; then
      err "self-test: worker script missing '$needle'"
      fail=1
    fi
  done
  rm -rf "$tmp"
  self_test_fail_fast || fail=1
  if [ "$fail" -eq 0 ]; then
    echo 'fleet-attest self-test: OK'
    return 0
  fi
  echo 'fleet-attest self-test: FAILED' >&2
  return 1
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
        err "failed to fetch existing note ref"
        return 1
      fi
      fetched_oid="$(git -C "$repo_dir" rev-parse FETCH_HEAD 2>/dev/null || true)"
      if [ -z "$fetched_oid" ] || [ "$fetched_oid" != "$existing_oid" ]; then
        err "FETCH_HEAD mismatch for note ref"
        return 1
      fi
      parent_args=(-p "$fetched_oid")
    fi
  fi
  note_oid="$(GIT_AUTHOR_NAME="${GIT_AUTHOR_NAME:-erp-fleet-attest}" \
    GIT_AUTHOR_EMAIL="${GIT_AUTHOR_EMAIL:-erp-fleet-attest@localhost}" \
    GIT_COMMITTER_NAME="${GIT_COMMITTER_NAME:-erp-fleet-attest}" \
    GIT_COMMITTER_EMAIL="${GIT_COMMITTER_EMAIL:-erp-fleet-attest@localhost}" \
    git -C "$repo_dir" commit-tree "$tree_oid" "${parent_args[@]}" -m "ci-attest: ${head_sha}")" || return 1
  printf '%s\n' "$note_oid"
}

run_dry_run_plan() {
  load_shard_totals || return 1
  local count="${#WORKERS[@]}" idx pest e2e
  log "dry-run: workers=$count"
  for ((idx = 0; idx < count; idx++)); do
    pest="$(shards_for_worker "$PEST_TOTAL" "$count" "$idx" | tr '\n' ' ')"
    e2e="$(shards_for_worker "$E2E_TOTAL" "$count" "$idx" | tr '\n' ' ')"
    log "dry-run: worker#$((idx + 1)) pest=[${pest% }] e2e=[${e2e% }]"
  done
}

run_main() {
  load_shard_totals || exit 1
  load_workers || exit 1
  if [ "$DRY_RUN" -eq 1 ]; then
    run_dry_run_plan || exit 1
    exit 0
  fi
  cd "$ROOT_DIR" || exit 1
  if [ "$LOCAL_ONLY" -eq 1 ] && [ ! -x ./vendor/bin/sail ]; then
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
  ensure_key_file "$KEY_FILE" || exit 1
  require_clean_git || exit 1

  local HEAD_SHA TREE_SHA MERGE_BASE_SHA REPOSITORY BASE_REF AFFECTED_JSON FULL_E2E MOBILE_NEEDED ATTEST_TIER
  HEAD_SHA="$(git rev-parse --verify HEAD)" || { err "cannot resolve HEAD"; exit 1; }
  TREE_SHA="$(git rev-parse --verify "${HEAD_SHA}^{tree}")" || { err "cannot resolve HEAD tree"; exit 1; }
  if ! git fetch --no-tags --quiet origin "$BASE_BRANCH"; then
    err "failed to fetch origin/$BASE_BRANCH"
    exit 1
  fi
  MERGE_BASE_SHA="$(git merge-base "origin/${BASE_BRANCH}" "$HEAD_SHA")" || {
    err "cannot compute merge-base with origin/$BASE_BRANCH"
    exit 1
  }
  REPOSITORY="$(detect_repository)" || { err "cannot detect repository"; exit 1; }
  BASE_REF="refs/heads/${BASE_BRANCH}"

  local LOCAL_ART="/tmp/erp-fleet-attest-$$"
  local LOG_DIR="$LOCAL_ART/logs"
  local REMOTE_ART="/tmp/erp-fleet-attest-${HEAD_SHA}"
  rm -rf "$LOCAL_ART"
  mkdir -p "$LOCAL_ART" "$LOG_DIR"
  chmod 700 "$LOCAL_ART"
  AFFECTED_JSON="$LOCAL_ART/affected.json"
  local changed_files="$LOCAL_ART/changed.txt"
  local changed_status="$LOCAL_ART/changed-status.txt"
  git diff --name-only --no-renames "${MERGE_BASE_SHA}...${HEAD_SHA}" > "$changed_files" || { err "git diff failed"; exit 1; }
  git diff --name-status --no-renames "${MERGE_BASE_SHA}...${HEAD_SHA}" > "$changed_status" || { err "git diff failed"; exit 1; }
  php scripts/ci/affected-tests.php \
    --files "$changed_files" \
    --name-status "$changed_status" \
    --git-ref "$HEAD_SHA" \
    --base-ref "$MERGE_BASE_SHA" \
    --repo "$ROOT_DIR" > "$AFFECTED_JSON" || { err "affected-tests.php failed"; exit 1; }
  local parsed
  parsed="$(php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    if (! is_array($d)) { exit(1); }
    echo (string) ($d["attest_tier"] ?? "core_full") . "|" . (! empty($d["full_e2e"]) ? "true" : "false") . "|" . (! empty($d["mobile_needed"]) ? "true" : "false");
  ' "$AFFECTED_JSON" 2>/dev/null || true)"
  ATTEST_TIER="${parsed%%|*}"
  local rest="${parsed#*|}"
  FULL_E2E="${rest%%|*}"
  MOBILE_NEEDED="${rest#*|}"
  if [ "$ATTEST_TIER" != "core_full" ]; then
    err "fleet-attest requires attest_tier=core_full (got ${ATTEST_TIER:-unknown}); use worker-attest.sh for module/core_additive"
    exit 2
  fi
  local W="${#WORKERS[@]}"
  local pest_manifest_sha e2e_manifest_sha
  if [ -f tests/.pest/shards.json ]; then pest_manifest_sha="$(sha256sum tests/.pest/shards.json | awk '{print $1}')"; else pest_manifest_sha="$(printf 'pest' | sha256sum | awk '{print $1}')"; fi
  if [ -f tests/.e2e/shards.json ]; then e2e_manifest_sha="$(sha256sum tests/.e2e/shards.json | awk '{print $1}')"; else e2e_manifest_sha="$(printf 'e2e' | sha256sum | awk '{print $1}')"; fi

  local idx pest_csv e2e_csv script log_file status_file
  local pids=()
  for ((idx = 0; idx < W; idx++)); do
    pest_csv="$(shards_for_worker "$PEST_TOTAL" "$W" "$idx" | tr '\n' ' ' | sed 's/ $//')"
    e2e_csv="$(shards_for_worker "$E2E_TOTAL" "$W" "$idx" | tr '\n' ' ' | sed 's/ $//')"
    if [ "$FULL_E2E" != "true" ]; then
      e2e_csv=""
    fi
    local has_quality=0
    if [ "$idx" -eq 0 ]; then has_quality=1; fi
    local worker_art="$LOCAL_ART"
    if [ "$LOCAL_ONLY" -ne 1 ]; then worker_art="$REMOTE_ART"; fi
    script="$(build_worker_script "$idx" "$pest_csv" "$e2e_csv" "$has_quality" "$MOBILE_NEEDED" "$worker_art" "$HEAD_SHA" "$TREE_SHA" "$MERGE_BASE_SHA" "$REPOSITORY" "$BASE_REF")"
    log_file="$LOG_DIR/worker-$((idx + 1)).log"
    status_file="$LOG_DIR/worker-$((idx + 1)).status"
    if [ "$LOCAL_ONLY" -eq 1 ]; then
      bash -c "$script" > "$log_file" 2>&1
      rc=$?
      echo "$rc" > "$status_file"
    else
      local target="${WORKERS[$idx]}" guard remote_script tmp_script
      guard="$(live_demo_guard_command)"
      remote_script="/tmp/erp-fleet-worker-${HEAD_SHA}-${idx}.sh"
      tmp_script="$LOCAL_ART/worker-$((idx + 1)).sh"
      printf '%s\n' "$script" > "$tmp_script"
      chmod 700 "$tmp_script"
      (
        if scp -q -o BatchMode=yes "$tmp_script" "$target:$remote_script" > "$log_file" 2>&1 \
          && ssh -o BatchMode=yes "$target" "$guard || exit 99; trap 'rm -f \"$remote_script\"' EXIT; bash \"$remote_script\" </dev/null" >> "$log_file" 2>&1; then
          if ! scp -q -r "$target:$REMOTE_ART/." "$LOCAL_ART/" >> "$log_file" 2>&1; then
            echo 1 > "$status_file"
            exit 1
          fi
          echo 0 > "$status_file"
        else
          echo 1 > "$status_file"
          exit 1
        fi
      ) &
      pids+=("$!")
    fi
  done
  if [ "$LOCAL_ONLY" -ne 1 ]; then
    wait_workers_fail_fast "$LOG_DIR" 2 "${pids[@]}" || exit 1
  fi
  for ((idx = 0; idx < W; idx++)); do
    status_file="$LOG_DIR/worker-$((idx + 1)).status"
    rc="$(cat "$status_file" 2>/dev/null || echo 1)"
    if [ "$rc" != "0" ]; then
      err "worker#$((idx + 1)) failed (see $LOG_DIR/worker-$((idx + 1)).log)"
      exit 1
    fi
  done

  local pest_count e2e_count
  pest_count="$(find "$LOCAL_ART" -maxdepth 1 -name 'result-pest-*.json' | wc -l | tr -d ' ')"
  e2e_count="$(find "$LOCAL_ART" -maxdepth 1 -name 'result-e2e-*.json' | wc -l | tr -d ' ')"
  if [ "$pest_count" -ne "$PEST_TOTAL" ]; then
    err "expected $PEST_TOTAL pest shard results, got $pest_count"
    exit 1
  fi
  if [ "$FULL_E2E" = "true" ] && [ "$e2e_count" -ne "$E2E_TOTAL" ]; then
    err "expected $E2E_TOTAL e2e shard results, got $e2e_count"
    exit 1
  fi
  shopt -s nullglob
  local coverage_shards=("$LOCAL_ART"/coverage-pest-shard-*.xml)
  if [ "${#coverage_shards[@]}" -ne "$PEST_TOTAL" ]; then
    err "expected $PEST_TOTAL clover shard files, got ${#coverage_shards[@]}"
    exit 1
  fi
  php scripts/ci/verify-attestation.php --merge-clover --out "$LOCAL_ART/coverage.xml" "${coverage_shards[@]}" || {
    err "clover merge failed"
    exit 1
  }
  gzip -9 -n -c "$LOCAL_ART/coverage.xml" > "$LOCAL_ART/coverage.xml.gz" || { err "gzip failed"; exit 1; }
  local cov_xml_sha cov_gz_sha
  cov_xml_sha="$(sha256sum "$LOCAL_ART/coverage.xml" | awk '{print $1}')"
  cov_gz_sha="$(sha256sum "$LOCAL_ART/coverage.xml.gz" | awk '{print $1}')"

  local migrate_status="skip"
  if [ "$FULL_E2E" = "true" ]; then migrate_status="pass"; fi
  local mobile_status="skip"
  if [ "$MOBILE_NEEDED" = "true" ]; then mobile_status="pass"; fi

  FLEET_ART="$LOCAL_ART" \
  FLEET_KEY_FILE="$KEY_FILE" \
  FLEET_REPOSITORY="$REPOSITORY" \
  FLEET_BASE_REF="$BASE_REF" \
  FLEET_MERGE_BASE_SHA="$MERGE_BASE_SHA" \
  FLEET_HEAD_SHA="$HEAD_SHA" \
  FLEET_TREE_SHA="$TREE_SHA" \
  FLEET_FULL_E2E="$FULL_E2E" \
  FLEET_MOBILE_STATUS="$mobile_status" \
  FLEET_MIGRATE_STATUS="$migrate_status" \
  FLEET_COV_XML_SHA="$cov_xml_sha" \
  FLEET_COV_GZ_SHA="$cov_gz_sha" \
  FLEET_PEST_MANIFEST_SHA="$pest_manifest_sha" \
  FLEET_E2E_MANIFEST_SHA="$e2e_manifest_sha" \
  FLEET_PEST_TOTAL="$PEST_TOTAL" \
  FLEET_E2E_TOTAL="$E2E_TOTAL" \
  php -r '
    $art = (string) getenv("FLEET_ART");
    $keyPath = (string) getenv("FLEET_KEY_FILE");
    if (! is_file($keyPath) || is_link($keyPath)) { fwrite(STDERR, "key missing\n"); exit(1); }
    $perms = fileperms($keyPath);
    if ($perms === false || (($perms & 0077) !== 0)) { fwrite(STDERR, "key mode\n"); exit(1); }
    $keyHex = trim((string) file_get_contents($keyPath));
    if (preg_match("/\A[0-9a-fA-F]{64}\z/", $keyHex) !== 1) { exit(1); }
    $keyBytes = hex2bin($keyHex);
    $sort = static function (mixed $v) use (&$sort): mixed {
      if (! is_array($v)) { return $v; }
      if (array_is_list($v)) { return array_map($sort, $v); }
      ksort($v);
      foreach ($v as $k => $item) { $v[$k] = $sort($item); }
      return $v;
    };
    $canonical = static fn (mixed $v): string => (string) json_encode($sort($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $common = [
      "repository" => (string) getenv("FLEET_REPOSITORY"),
      "head_sha" => (string) getenv("FLEET_HEAD_SHA"),
      "tree_sha" => (string) getenv("FLEET_TREE_SHA"),
      "merge_base_sha" => (string) getenv("FLEET_MERGE_BASE_SHA"),
    ];
    $pestTotal = (int) getenv("FLEET_PEST_TOTAL");
    $e2eTotal = (int) getenv("FLEET_E2E_TOTAL");
    if ($pestTotal < 1 || $e2eTotal < 1) { fwrite(STDERR, "shard totals invalid\n"); exit(1); }
    $receipts = [];
    $pestPassed = 0;
    for ($n = 1; $n <= $pestTotal; $n++) {
      $file = $art . "/result-pest-" . $n . ".json";
      if (! is_file($file)) { fwrite(STDERR, "missing pest result $n\n"); exit(1); }
      $r = json_decode((string) file_get_contents($file), true);
      if (! is_array($r)) { exit(1); }
      $receipt = array_merge($common, [
        "kind" => "pest",
        "shard" => $n,
        "total_shards" => $pestTotal,
        "shard_manifest_sha256" => (string) getenv("FLEET_PEST_MANIFEST_SHA"),
        "tests_passed" => (int) ($r["tests_passed"] ?? 0),
        "tests_failed" => (int) ($r["tests_failed"] ?? 0),
      ]);
      $receipt["signature"] = hash_hmac("sha256", "erp-ci-shard-receipt-v2\n" . $canonical($receipt), $keyBytes);
      $receipts[] = $receipt;
      $pestPassed += (int) $receipt["tests_passed"];
    }
    $fullE2e = getenv("FLEET_FULL_E2E") === "true";
    $e2ePassed = 0;
    $e2eFailed = 0;
    $e2eFlaky = 0;
    $e2eSpecs = [];
    if ($fullE2e) {
      for ($n = 1; $n <= $e2eTotal; $n++) {
        $file = $art . "/result-e2e-" . $n . ".json";
        if (! is_file($file)) { fwrite(STDERR, "missing e2e result $n\n"); exit(1); }
        $r = json_decode((string) file_get_contents($file), true);
        if (! is_array($r)) { exit(1); }
        $specs = is_array($r["specs_executed"] ?? null) ? array_values(array_map("strval", $r["specs_executed"])) : [];
        $receipt = array_merge($common, [
          "kind" => "e2e",
          "shard" => $n,
          "total_shards" => $e2eTotal,
          "shard_manifest_sha256" => (string) getenv("FLEET_E2E_MANIFEST_SHA"),
          "tests_passed" => (int) ($r["tests_passed"] ?? 0),
          "tests_failed" => (int) ($r["tests_failed"] ?? 0),
          "tests_flaky" => (int) ($r["tests_flaky"] ?? 0),
          "specs_executed" => $specs,
        ]);
        $receipt["signature"] = hash_hmac("sha256", "erp-ci-shard-receipt-v2\n" . $canonical($receipt), $keyBytes);
        $receipts[] = $receipt;
        $e2ePassed += (int) $receipt["tests_passed"];
        $e2eFailed += (int) $receipt["tests_failed"];
        $e2eFlaky += (int) $receipt["tests_flaky"];
        foreach ($specs as $spec) { $e2eSpecs[$spec] = true; }
      }
    }
    $statements = null;
    libxml_use_internal_errors(true);
    $reader = new XMLReader();
    if (! $reader->open($art . "/coverage.xml", null, LIBXML_NONET)) { exit(1); }
    $projectDepth = null;
    while ($reader->read()) {
      if ($reader->nodeType !== XMLReader::ELEMENT) { continue; }
      if ($reader->name === "project") { $projectDepth = $reader->depth; }
      elseif ($reader->name === "metrics" && $projectDepth !== null && $reader->depth === $projectDepth + 1) {
        $raw = $reader->getAttribute("statements");
        if ($raw !== null && ctype_digit($raw)) { $statements = (int) $raw; }
      }
    }
    $reader->close();
    if ($statements === null || $statements < 1) { fwrite(STDERR, "coverage statements invalid\n"); exit(1); }
    $quality = [];
    foreach ([
      "duster_lint", "date_schemas", "composer_validate", "blade_formatter",
      "format_check", "lint", "phpstan", "types", "check_menu_icons",
      "check_raw_colors", "check_formatters", "check_backend_lang_keys",
      "check_filter_labels", "check_duplication", "check_data_migration_wording", "npm_build",
    ] as $check) { $quality[$check] = "pass"; }
    $quality["mobile_sync"] = (string) getenv("FLEET_MOBILE_STATUS");
    $quality["migrate_fresh_seed"] = (string) getenv("FLEET_MIGRATE_STATUS");
    $e2eSpecsList = array_keys($e2eSpecs);
    sort($e2eSpecsList);
    $payload = [
      "schema_version" => 2,
      "repository" => (string) getenv("FLEET_REPOSITORY"),
      "base_ref" => (string) getenv("FLEET_BASE_REF"),
      "merge_base_sha" => (string) getenv("FLEET_MERGE_BASE_SHA"),
      "head_sha" => (string) getenv("FLEET_HEAD_SHA"),
      "tree_sha" => (string) getenv("FLEET_TREE_SHA"),
      "generated_at_utc" => gmdate("Y-m-d\TH:i:s\Z"),
      "tier" => "core_full",
      "attest_tier" => "core_full",
      "e2e_mode" => $fullE2e ? "full" : "none",
      "attest_e2e_mode" => $fullE2e ? "full" : "none",
      "pest_groups" => [],
      "e2e_dirs" => [],
      "e2e_smoke_specs" => [],
      "coverage_xml_sha256" => (string) getenv("FLEET_COV_XML_SHA"),
      "coverage_gz_sha256" => (string) getenv("FLEET_COV_GZ_SHA"),
      "shard_receipts" => $receipts,
      "gates" => [
        "quality" => $quality,
        "pest" => [
          "mode" => "full",
          "shards_executed" => range(1, $pestTotal),
          "tests_passed" => $pestPassed,
          "tests_failed" => 0,
          "coverage_statements_total" => $statements,
        ],
        "e2e" => [
          "mode" => $fullE2e ? "full" : "none",
          "shards_executed" => $fullE2e ? range(1, $e2eTotal) : [],
          "specs_executed" => $fullE2e ? $e2eSpecsList : [],
          "tests_passed" => $fullE2e ? $e2ePassed : 0,
          "tests_failed" => $fullE2e ? $e2eFailed : 0,
          "tests_flaky" => $fullE2e ? $e2eFlaky : 0,
        ],
      ],
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($art . "/attestation.json", $json) === false) { exit(1); }
    $sig = hash_hmac("sha256", "erp-ci-attestation-v2\n" . $json, $keyBytes);
    if (file_put_contents($art . "/attestation.sig", $sig) === false) { exit(1); }
  ' || { err "failed to build attestation"; exit 1; }
  local json_size
  json_size="$(stat -c '%s' "$LOCAL_ART/attestation.json")"
  if [ "$json_size" -gt 65536 ]; then
    err "attestation.json exceeds 64 KB"
    exit 1
  fi
  local NOTE_REF="refs/notes/ci-attest/${HEAD_SHA}" NOTE_OID
  NOTE_OID="$(build_note_commit "$ROOT_DIR" "$LOCAL_ART" "$HEAD_SHA" "$NOTE_REF" 0)" || {
    err "failed to build note commit"
    exit 1
  }
  if command -v rtk >/dev/null 2>&1; then
    rtk git push origin "${NOTE_OID}:${NOTE_REF}" || { err "failed to push note ref"; exit 1; }
  else
    git push origin "${NOTE_OID}:${NOTE_REF}" || { err "failed to push note ref"; exit 1; }
  fi
  local remote_oid
  remote_oid="$(git ls-remote --refs origin "$NOTE_REF" | awk 'NR==1 {print $1}')"
  if [ -z "$remote_oid" ] || [ "$remote_oid" != "$NOTE_OID" ]; then
    err "remote note ref verification failed"
    exit 1
  fi
  log "attestation pushed and verified: $NOTE_REF -> $NOTE_OID"
  log "artifacts: $LOCAL_ART"
}

if [ "$SELF_TEST" -eq 1 ]; then
  run_self_test
  exit $?
fi

run_main
