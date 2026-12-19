#!/usr/bin/env bash
# Local/worker pre-push preflight gate (#1732).
#
# Runs read-only checks over files changed between BASE_REF and HEAD:
#   1. backend lang keys
#   2. menu icon map
#   3. PHP CPD duplication (SonarCloud-like, threshold 3.0%)
#   4. Duster lint + PHPStan on changed PHP
#   5. ESLint + Prettier + TypeScript on changed TS/TSX
#   6. sequential demo seeder invariant Pest suite (when database/seeders changes)
#
# Usage:
#   bash scripts/ci/preflight.sh [--base <ref>] [--skip-seeder-tests] [--self-test]
#
# This script is read-only: it never auto-fixes files and never modifies
# .githooks/pre-push.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"

BASE_REF="${BASE_REF:-origin/main}"
SKIP_SEEDER_TESTS=0
SELF_TEST=0
DOCKER_MODE="direct"
ANY_FAILED=0
SELF_TEST_CHECKS=0
SELF_TEST_FAILURES=0

STEP_NAMES=()
STEP_STATUSES=()
STEP_DETAILS=()

usage() {
    cat <<'EOF'
Usage: bash scripts/ci/preflight.sh [options]

Options:
  --base <ref>          Compare changes against <ref> (default: origin/main)
  --skip-seeder-tests   Skip demo seeder invariant Pest tests (lint-only gate)
  --self-test           Validate CLI parsing and run check-cpd.php --self-test
  -h, --help            Show this help

Runs read-only checks on files changed in:
  git diff --name-only --diff-filter=ACMR <base>...HEAD

Checks:
  1. npm run check:backend-lang-keys (when app/**/*.php or lang/** changed)
  2. npm run check:menu-icons (when MenuSeeder/menus/icon-map changed)
  3. php scripts/ci/check-cpd.php --threshold=3.0 (changed app/**/*.php)
  4. sail duster lint + sail phpstan analyse (changed PHP / app PHP)
  5. npx eslint --max-warnings=0 + npx prettier --check + npm run types (changed TS/TSX)
  6. 5 sequential demo seeder Pest tests (when database/seeders/** changed; single-Pest guard)
EOF
}

is_backend_lang_trigger() {
    local file="$1"

    [[ "$file" == app/*.php || "$file" == lang/* ]]
}

is_menu_icon_trigger() {
    local file="$1"

    [[ "$file" == "database/seeders/MenuSeeder.php" || "$file" == database/seeders/menus/* || "$file" == "resources/js/lib/icon-map.ts" ]]
}

is_app_php() {
    local file="$1"

    [[ "$file" == app/*.php ]]
}

is_php() {
    local file="$1"

    [[ "$file" == *.php ]]
}

is_ts_trigger() {
    local file="$1"

    [[ "$file" == resources/js/*.ts || "$file" == resources/js/*.tsx || "$file" == tests/e2e/*.ts ]]
}

is_seeder_trigger() {
    local file="$1"

    [[ "$file" == database/seeders/* ]]
}

parse_args() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --base)
                if [ "$#" -lt 2 ] || [ -z "${2:-}" ]; then
                    echo "error: --base requires a non-empty ref" >&2
                    return 2
                fi
                BASE_REF="$2"
                shift 2
                ;;
            --base=*)
                BASE_REF="${1#*=}"
                if [ -z "$BASE_REF" ]; then
                    echo "error: --base requires a non-empty ref" >&2
                    return 2
                fi
                shift
                ;;
            --skip-seeder-tests)
                SKIP_SEEDER_TESTS=1
                shift
                ;;
            --self-test)
                SELF_TEST=1
                shift
                ;;
            -h|--help)
                usage
                exit 0
                ;;
            *)
                echo "error: unknown argument: $1" >&2
                usage >&2
                return 2
                ;;
        esac
    done

    return 0
}

detect_docker_mode() {
    if docker ps >/dev/null 2>&1; then
        DOCKER_MODE="direct"

        return 0
    fi

    if command -v sg >/dev/null 2>&1 && sg docker -c 'docker ps' >/dev/null 2>&1; then
        DOCKER_MODE="sg"

        return 0
    fi

    DOCKER_MODE="unavailable"

    return 1
}

run_docker() {
    case "$DOCKER_MODE" in
        direct)
            "$@"
            ;;
        sg)
            local quoted=""
            local arg
            for arg in "$@"; do
                quoted+="$(printf '%q ' "$arg")"
            done
            sg docker -c "$quoted"
            ;;
        *)
            echo "error: Docker is not accessible (direct docker ps and sg docker both failed)" >&2
            return 1
            ;;
    esac
}

record_step() {
    STEP_NAMES+=("$1")
    STEP_STATUSES+=("$2")
    STEP_DETAILS+=("$3")
}

record_skip() {
    local name="$1"
    local detail="$2"

    echo
    echo "==> $name"
    echo "    SKIP: $detail"
    record_step "$name" "SKIP" "$detail"
}

run_check() {
    local name="$1"
    local detail="$2"
    shift 2

    echo
    echo "==> $name"
    echo "    \$ $*"

    local rc=0
    "$@" || rc=$?

    if [ "$rc" -eq 0 ]; then
        record_step "$name" "PASS" "$detail"
    else
        record_step "$name" "FAIL" "${detail:+$detail; }exit $rc"
        ANY_FAILED=1
    fi
}

run_cpd() {
    printf '%s\n' "${CHANGED_APP_PHP[@]}" | php "$SCRIPT_DIR/check-cpd.php" --threshold=3.0 --files-from-stdin
}

print_summary() {
    local passed=0
    local failed=0
    local skipped=0
    local i
    local name
    local status
    local detail
    local width_name=6
    local width_status=6
    local width_detail=6

    for i in "${!STEP_STATUSES[@]}"; do
        case "${STEP_STATUSES[$i]}" in
            PASS) passed=$((passed + 1)) ;;
            FAIL) failed=$((failed + 1)) ;;
            SKIP) skipped=$((skipped + 1)) ;;
        esac
    done

    for i in "${!STEP_NAMES[@]}"; do
        name="${STEP_NAMES[$i]}"
        status="${STEP_STATUSES[$i]}"
        detail="${STEP_DETAILS[$i]}"
        [ "${#name}" -gt "$width_name" ] && width_name=${#name}
        [ "${#status}" -gt "$width_status" ] && width_status=${#status}
        [ "${#detail}" -gt "$width_detail" ] && width_detail=${#detail}
    done

    local dashes_name
    local dashes_status
    local dashes_detail
    printf -v dashes_name '%*s' "$width_name" ''
    printf -v dashes_status '%*s' "$width_status" ''
    printf -v dashes_detail '%*s' "$width_detail" ''
    dashes_name="${dashes_name// /-}"
    dashes_status="${dashes_status// /-}"
    dashes_detail="${dashes_detail// /-}"

    echo
    echo "======================================================================"
    echo "PREFLIGHT SUMMARY (base: $BASE_REF)"
    echo "======================================================================"
    printf "| %-*s | %-*s | %-*s |\n" "$width_name" "Step" "$width_status" "Status" "$width_detail" "Detail"
    printf "|-%s-|-%s-|-%s-|\n" "$dashes_name" "$dashes_status" "$dashes_detail"

    for i in "${!STEP_NAMES[@]}"; do
        printf "| %-*s | %-*s | %-*s |\n" \
            "$width_name" "${STEP_NAMES[$i]}" \
            "$width_status" "${STEP_STATUSES[$i]}" \
            "$width_detail" "${STEP_DETAILS[$i]}"
    done

    echo "======================================================================"

    if [ "$failed" -eq 0 ]; then
        echo "Result: PASS (passed: $passed, failed: $failed, skipped: $skipped)"
    else
        echo "Result: FAIL (passed: $passed, failed: $failed, skipped: $skipped)"
    fi
}

self_check() {
    local condition="$1"
    local message="$2"

    SELF_TEST_CHECKS=$((SELF_TEST_CHECKS + 1))

    if [ "$condition" = "1" ]; then
        echo "  [PASS] $message"
    else
        echo "  [FAIL] $message" >&2
        SELF_TEST_FAILURES=$((SELF_TEST_FAILURES + 1))
    fi
}

collect_ancestor_pids() {
    local pid="$$"
    local parent
    local result=""

    while [ -n "$pid" ] && [ "$pid" != "0" ]; do
        result+="$pid "
        if [ "$pid" = "1" ]; then
            break
        fi
        parent="$(ps -o ppid= -p "$pid" 2>/dev/null | tr -d '[:space:]')"
        if [ -z "$parent" ] || [ "$parent" = "$pid" ]; then
            break
        fi
        pid="$parent"
    done

    printf '%s' "$result"
}

find_busy_pest_processes() {
    local ancestors
    local line
    local pid
    local busy=""

    ancestors=" $(collect_ancestor_pids) "

    while IFS= read -r line; do
        [ -n "$line" ] || continue
        pid="${line%% *}"
        if [[ "$ancestors" == *" $pid "* ]]; then
            continue
        fi
        busy+="${line}"$'\n'
    done < <(pgrep -af 'artisan test|vendor/bin/pest' 2>/dev/null || true)

    printf '%s' "$busy"
}

run_self_test() {
    SELF_TEST_CHECKS=0
    SELF_TEST_FAILURES=0

    local parsed
    local rc

    parsed="$( (
        BASE_REF="origin/main"
        SKIP_SEEDER_TESTS=0
        SELF_TEST=0
        parse_args --base origin/develop --skip-seeder-tests >/dev/null 2>&1
        printf '%s|%s|%s' "$BASE_REF" "$SKIP_SEEDER_TESTS" "$SELF_TEST"
    ) )"
    if [ "$parsed" = "origin/develop|1|0" ]; then
        self_check 1 "CLI parsing: --base <ref> and --skip-seeder-tests"
    else
        self_check 0 "CLI parsing: --base <ref> and --skip-seeder-tests (got: $parsed)"
    fi

    parsed="$( (
        BASE_REF="origin/main"
        SKIP_SEEDER_TESTS=0
        SELF_TEST=0
        parse_args --base=origin/develop >/dev/null 2>&1
        printf '%s' "$BASE_REF"
    ) )"
    if [ "$parsed" = "origin/develop" ]; then
        self_check 1 "CLI parsing: --base=<ref>"
    else
        self_check 0 "CLI parsing: --base=<ref> (got: $parsed)"
    fi

    parsed="$( (
        BASE_REF="origin/main"
        SKIP_SEEDER_TESTS=0
        SELF_TEST=0
        parse_args --self-test >/dev/null 2>&1
        printf '%s' "$SELF_TEST"
    ) )"
    if [ "$parsed" = "1" ]; then
        self_check 1 "CLI parsing: --self-test"
    else
        self_check 0 "CLI parsing: --self-test (got: $parsed)"
    fi

    ( BASE_REF="origin/main"; SKIP_SEEDER_TESTS=0; SELF_TEST=0; parse_args --base >/dev/null 2>&1 )
    rc=$?
    if [ "$rc" -eq 2 ]; then
        self_check 1 "CLI parsing: --base without value exits 2"
    else
        self_check 0 "CLI parsing: --base without value exits 2 (got: $rc)"
    fi

    ( BASE_REF="origin/main"; SKIP_SEEDER_TESTS=0; SELF_TEST=0; parse_args --base= >/dev/null 2>&1 )
    rc=$?
    if [ "$rc" -eq 2 ]; then
        self_check 1 "CLI parsing: --base= empty value exits 2"
    else
        self_check 0 "CLI parsing: --base= empty value exits 2 (got: $rc)"
    fi

    ( BASE_REF="origin/main"; SKIP_SEEDER_TESTS=0; SELF_TEST=0; parse_args --unknown >/dev/null 2>&1 )
    rc=$?
    if [ "$rc" -eq 2 ]; then
        self_check 1 "CLI parsing: unknown option exits 2"
    else
        self_check 0 "CLI parsing: unknown option exits 2 (got: $rc)"
    fi

    if is_backend_lang_trigger "app/Http/Controllers/ExampleController.php"; then
        self_check 1 "Path matching: app/**/*.php triggers backend lang keys"
    else
        self_check 0 "Path matching: app/**/*.php triggers backend lang keys"
    fi

    if is_backend_lang_trigger "lang/en/sales.json"; then
        self_check 1 "Path matching: lang/** triggers backend lang keys"
    else
        self_check 0 "Path matching: lang/** triggers backend lang keys"
    fi

    if ! is_backend_lang_trigger "docs/readme.md"; then
        self_check 1 "Path matching: docs do not trigger backend lang keys"
    else
        self_check 0 "Path matching: docs do not trigger backend lang keys"
    fi

    if is_menu_icon_trigger "database/seeders/MenuSeeder.php"; then
        self_check 1 "Path matching: MenuSeeder.php triggers menu icons"
    else
        self_check 0 "Path matching: MenuSeeder.php triggers menu icons"
    fi

    if is_menu_icon_trigger "database/seeders/menus/sales.php"; then
        self_check 1 "Path matching: database/seeders/menus/** triggers menu icons"
    else
        self_check 0 "Path matching: database/seeders/menus/** triggers menu icons"
    fi

    if is_menu_icon_trigger "resources/js/lib/icon-map.ts"; then
        self_check 1 "Path matching: icon-map.ts triggers menu icons"
    else
        self_check 0 "Path matching: icon-map.ts triggers menu icons"
    fi

    if ! is_menu_icon_trigger "resources/js/lib/other.ts"; then
        self_check 1 "Path matching: unrelated JS lib does not trigger menu icons"
    else
        self_check 0 "Path matching: unrelated JS lib does not trigger menu icons"
    fi

    if is_app_php "app/Models/Example.php"; then
        self_check 1 "Path matching: app/**/*.php is app PHP"
    else
        self_check 0 "Path matching: app/**/*.php is app PHP"
    fi

    if ! is_app_php "routes/api.php"; then
        self_check 1 "Path matching: routes PHP is not app PHP"
    else
        self_check 0 "Path matching: routes PHP is not app PHP"
    fi

    if is_ts_trigger "resources/js/pages/example/index.tsx"; then
        self_check 1 "Path matching: resources/js/**/*.tsx triggers TS checks"
    else
        self_check 0 "Path matching: resources/js/**/*.tsx triggers TS checks"
    fi

    if is_ts_trigger "resources/js/lib/example.ts"; then
        self_check 1 "Path matching: resources/js/**/*.ts triggers TS checks"
    else
        self_check 0 "Path matching: resources/js/**/*.ts triggers TS checks"
    fi

    if is_ts_trigger "tests/e2e/example/example.spec.ts"; then
        self_check 1 "Path matching: tests/e2e/**/*.ts triggers TS checks"
    else
        self_check 0 "Path matching: tests/e2e/**/*.ts triggers TS checks"
    fi

    if ! is_ts_trigger "resources/js/lib/example.js"; then
        self_check 1 "Path matching: non-TS JS file does not trigger TS checks"
    else
        self_check 0 "Path matching: non-TS JS file does not trigger TS checks"
    fi

    if is_seeder_trigger "database/seeders/ExampleSeeder.php"; then
        self_check 1 "Path matching: database/seeders/** triggers seeder tests"
    else
        self_check 0 "Path matching: database/seeders/** triggers seeder tests"
    fi

    if ! is_seeder_trigger "database/factories/ExampleFactory.php"; then
        self_check 1 "Path matching: database/factories/** does not trigger seeder tests"
    else
        self_check 0 "Path matching: database/factories/** does not trigger seeder tests"
    fi

    echo
    echo "==> check-cpd.php --self-test"
    if php "$SCRIPT_DIR/check-cpd.php" --self-test; then
        self_check 1 "check-cpd.php --self-test"
    else
        self_check 0 "check-cpd.php --self-test"
    fi

    echo
    if [ "$SELF_TEST_FAILURES" -eq 0 ]; then
        echo "preflight self-test: OK ($SELF_TEST_CHECKS checks)"

        return 0
    fi

    echo "preflight self-test: FAILED ($SELF_TEST_FAILURES/$SELF_TEST_CHECKS checks failed)" >&2

    return 1
}

SEEDER_TESTS=(
    "tests/Feature/Seeders/DemoDataConsistencyTest.php"
    "tests/Feature/Integrity/DemoDataIntegrityTest.php"
    "tests/Feature/Sales/SalesO2cDemoSeederTest.php"
    "tests/Feature/Treasury/FxTreasuryWmsDemoSeederTest.php"
    "tests/Feature/Seeders/DemoThirteenMonthActivityTest.php"
)

parse_args "$@" || exit 2

if [ "$SELF_TEST" = "1" ]; then
    run_self_test
    exit $?
fi

cd "$ROOT_DIR" || {
    echo "error: cannot change directory to $ROOT_DIR" >&2
    exit 2
}

if ! git rev-parse --verify --quiet "${BASE_REF}^{commit}" >/dev/null 2>&1; then
    echo "error: base ref '$BASE_REF' not found. Run: git fetch origin main" >&2
    exit 2
fi

if ! CHANGED_RAW="$(git diff --name-only --diff-filter=ACMR "${BASE_REF}...HEAD")"; then
    echo "error: git diff against '$BASE_REF' failed" >&2
    exit 2
fi

CHANGED_FILES=()

while IFS= read -r line; do
    [ -n "$line" ] || continue
    CHANGED_FILES+=("$line")
done <<< "$CHANGED_RAW"

BACKEND_LANG_TOUCHED=0
MENU_ICONS_TOUCHED=0
SEEDERS_TOUCHED=0
CHANGED_PHP=()
CHANGED_APP_PHP=()
TS_CHANGED=()

if [ "${#CHANGED_FILES[@]}" -gt 0 ]; then
    for file in "${CHANGED_FILES[@]}"; do
        if is_backend_lang_trigger "$file"; then
            BACKEND_LANG_TOUCHED=1
        fi
        if is_menu_icon_trigger "$file"; then
            MENU_ICONS_TOUCHED=1
        fi
        if is_seeder_trigger "$file"; then
            SEEDERS_TOUCHED=1
        fi
        if is_php "$file"; then
            CHANGED_PHP+=("$file")
        fi
        if is_app_php "$file"; then
            CHANGED_APP_PHP+=("$file")
        fi
        if is_ts_trigger "$file"; then
            TS_CHANGED+=("$file")
        fi
    done
fi

echo "Preflight base: $BASE_REF (HEAD: $(git rev-parse --short HEAD))"
echo "Changed files: ${#CHANGED_FILES[@]}"

detect_docker_mode || true
if [ "$DOCKER_MODE" = "sg" ]; then
    echo "Docker: using 'sg docker' fallback"
elif [ "$DOCKER_MODE" = "unavailable" ]; then
    echo "WARNING: Docker is not accessible; sail checks will fail if they run" >&2
fi

if [ "$BACKEND_LANG_TOUCHED" = "1" ]; then
    run_check "1. Backend lang keys" "app PHP / lang changes" npm run check:backend-lang-keys
else
    record_skip "1. Backend lang keys" "no app/**/*.php or lang/** changes"
fi

if [ "$MENU_ICONS_TOUCHED" = "1" ]; then
    run_check "2. Menu icons" "menu seeder / icon-map changes" npm run check:menu-icons
else
    record_skip "2. Menu icons" "no MenuSeeder, menus/**, or icon-map.ts changes"
fi

if [ "${#CHANGED_APP_PHP[@]}" -gt 0 ]; then
    run_check "3. PHP CPD duplication" "${#CHANGED_APP_PHP[@]} changed app PHP file(s)" run_cpd
else
    record_skip "3. PHP CPD duplication" "no changed app/**/*.php files"
fi

if [ "${#CHANGED_PHP[@]}" -gt 0 ]; then
    run_check "4a. Duster lint" "${#CHANGED_PHP[@]} changed PHP file(s)" run_docker ./vendor/bin/sail bin duster lint "${CHANGED_PHP[@]}"
else
    record_skip "4a. Duster lint" "no changed PHP files"
fi

if [ "${#CHANGED_APP_PHP[@]}" -gt 0 ]; then
    run_check "4b. PHPStan" "${#CHANGED_APP_PHP[@]} changed app PHP file(s)" run_docker ./vendor/bin/sail php -d memory_limit=1G ./vendor/bin/phpstan analyse "${CHANGED_APP_PHP[@]}"
else
    record_skip "4b. PHPStan" "no changed app/**/*.php files"
fi

if [ "${#TS_CHANGED[@]}" -gt 0 ]; then
    run_check "5a. ESLint" "${#TS_CHANGED[@]} changed TS/TSX file(s)" npx eslint --max-warnings=0 "${TS_CHANGED[@]}"
    run_check "5b. Prettier check" "${#TS_CHANGED[@]} changed TS/TSX file(s)" npx prettier --check "${TS_CHANGED[@]}"
    run_check "5c. TypeScript types" "changed TS/TSX files" npm run types
else
    record_skip "5a. ESLint" "no changed resources/js/**/*.{ts,tsx} or tests/e2e/**/*.ts files"
    record_skip "5b. Prettier check" "no changed TS/TSX files"
    record_skip "5c. TypeScript types" "no changed TS/TSX files"
fi

if [ "$SEEDERS_TOUCHED" != "1" ]; then
    record_skip "6. Demo seeder invariant tests" "no database/seeders/** changes"
elif [ "$SKIP_SEEDER_TESTS" = "1" ]; then
    record_skip "6. Demo seeder invariant tests" "disabled by --skip-seeder-tests"
else
    echo
    echo "==> 6. Demo seeder invariant tests"
    if ! command -v pgrep >/dev/null 2>&1; then
        echo "    REFUSING: pgrep is unavailable; cannot enforce single-Pest guard" >&2
        record_step "6. Demo seeder invariant tests" "FAIL" "pgrep unavailable; cannot enforce single-Pest guard"
        ANY_FAILED=1
    else
        BUSY_PEST="$(find_busy_pest_processes)"
        if [ -n "$BUSY_PEST" ]; then
            echo "    REFUSING: another Pest process is running:" >&2
            printf '%s\n' "$BUSY_PEST" >&2
            record_step "6. Demo seeder invariant tests" "FAIL" "another Pest process is running; rerun when free"
            ANY_FAILED=1
        else
            echo "    \$ ./vendor/bin/sail test ${SEEDER_TESTS[*]}"
            rc=0
            run_docker ./vendor/bin/sail test "${SEEDER_TESTS[@]}" || rc=$?
            if [ "$rc" -eq 0 ]; then
                record_step "6. Demo seeder invariant tests" "PASS" "5 demo seeder test files"
            else
                record_step "6. Demo seeder invariant tests" "FAIL" "exit $rc"
                ANY_FAILED=1
            fi
        fi
    fi
fi

print_summary

if [ "$ANY_FAILED" -ne 0 ]; then
    exit 1
fi

exit 0
