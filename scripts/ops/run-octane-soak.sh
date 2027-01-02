#!/usr/bin/env bash
set -euo pipefail

# Reproducible k6 load/soak runner for the 2-node Octane HA topology.
# - Uses local k6 when available, otherwise the pinned grafana/k6:0.55.0 image.
# - Authenticates via /api/login and passes the token only through env vars.
# - Verifies Nginx round-robin via X-Octane-Upstream before running k6.
# - Captures docker stats memory/CPU before and after the run.
# - Revokes the temporary Sanctum token and cleans temp files via trap.
# - Emits sanitized JSON and Markdown summaries (no tokens, passwords, or raw IPs).

BASE_URL="${BASE_URL:-http://127.0.0.1:${APP_PORT:-82}}"
BASE_URL="${BASE_URL%/}"
SOAK_VUS="${SOAK_VUS:-20}"
SOAK_DURATION="${SOAK_DURATION:-2m}"
SCRIPT="${SCRIPT:-tests/performance/k6/octane-ha-soak.js}"
DEMO_EMAIL="${DEMO_EMAIL:-rina.kartika@example.com}"
DEMO_PASSWORD="${DEMO_PASSWORD:-password}"
PER_PAGE="${PER_PAGE:-50}"
K6_IMAGE="grafana/k6:0.55.0"
ROUND_ROBIN_PROBES="${ROUND_ROBIN_PROBES:-10}"
CONTAINERS=(erp-laravel.test-1 erp-laravel.test-2-1 erp-octane-lb-1)

if [[ ! -f "$SCRIPT" ]]; then
  echo "k6 script not found: $SCRIPT" >&2
  exit 1
fi

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/octane-soak.XXXXXX")"
chmod 700 "$TMP_DIR"
SUMMARY_FILE="$TMP_DIR/k6-summary.json"
K6_LOG_FILE="$TMP_DIR/k6.log"
UPSTREAM_FILE="$TMP_DIR/upstreams.txt"
BEFORE_STATS="$TMP_DIR/before.tsv"
AFTER_STATS="$TMP_DIR/after.tsv"
TOKEN_ID=""
API_TOKEN=""
UPSTREAM_VALUES=""
K6_EXIT=0
RUNNER=""

cleanup() {
  local exit_code=$?
  trap - EXIT

  if [[ -n "${TOKEN_ID:-}" ]]; then
    local php_code="Laravel\\Sanctum\\PersonalAccessToken::whereKey((int) ${TOKEN_ID})->delete();"
    if [[ -x ./vendor/bin/sail ]] && ./vendor/bin/sail artisan tinker --execute="$php_code" >/dev/null 2>&1; then
      echo "Temporary Sanctum token revoked." >&2
    elif docker exec -u sail erp-laravel.test-1 php artisan tinker --execute="$php_code" >/dev/null 2>&1; then
      echo "Temporary Sanctum token revoked." >&2
    else
      echo "Warning: could not revoke temporary Sanctum token id ${TOKEN_ID}." >&2
    fi
    TOKEN_ID=""
  fi

  unset API_TOKEN UPSTREAM_VALUES || true
  rm -rf "$TMP_DIR"
  exit "$exit_code"
}
trap cleanup EXIT

capture_stats() {
  local out="$1"
  : > "$out"
  local available=()
  local container
  for container in "${CONTAINERS[@]}"; do
    if docker inspect -f '{{.Name}}' "$container" >/dev/null 2>&1; then
      available+=("$container")
    else
      printf '%s\tunavailable\tunavailable\n' "$container" >> "$out"
    fi
  done
  if [[ ${#available[@]} -gt 0 ]]; then
    docker stats --no-stream --format '{{.Name}}\t{{.MemUsage}}\t{{.CPUPerc}}' "${available[@]}" >> "$out" 2>/dev/null || true
  fi
}

# 1. Round-robin preflight via /up.
for _ in $(seq 1 "$ROUND_ROBIN_PROBES"); do
  header=$(curl -fsS -D - -o /dev/null "${BASE_URL}/up" \
    | tr -d '\r' \
    | awk -F': ' 'tolower($1) == "x-octane-upstream" {print $2; exit}' || true)
  if [[ -n "$header" ]]; then
    printf '%s\n' "$header" >> "$UPSTREAM_FILE"
  fi
done

if [[ ! -s "$UPSTREAM_FILE" ]]; then
  echo "Round-robin preflight failed: no X-Octane-Upstream header observed at ${BASE_URL}/up." >&2
  exit 1
fi

sort -u "$UPSTREAM_FILE" -o "$UPSTREAM_FILE"
UNIQUE_UPSTREAMS=$(grep -c . "$UPSTREAM_FILE" || true)
if [[ "$UNIQUE_UPSTREAMS" -lt 2 ]]; then
  echo "Round-robin preflight failed: only ${UNIQUE_UPSTREAMS} unique X-Octane-Upstream value(s) observed across ${ROUND_ROBIN_PROBES} probes." >&2
  exit 1
fi
UPSTREAM_VALUES=$(paste -sd'|' "$UPSTREAM_FILE")
export UPSTREAM_VALUES
echo "Round-robin preflight OK: ${UNIQUE_UPSTREAMS} unique upstreams observed across ${ROUND_ROBIN_PROBES} probes." >&2

# 2. Obtain a temporary Sanctum personal access token through the public login endpoint.
LOGIN_PAYLOAD=$(DEMO_EMAIL="$DEMO_EMAIL" DEMO_PASSWORD="$DEMO_PASSWORD" python3 -c \
  'import json, os; print(json.dumps({"email": os.environ["DEMO_EMAIL"], "password": os.environ["DEMO_PASSWORD"], "device_name": "octane-ha-soak"}))')
LOGIN_RESPONSE=$(printf '%s' "$LOGIN_PAYLOAD" | curl -sS -w '\n%{http_code}' -X POST "${BASE_URL}/api/login" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data-binary @-)
unset LOGIN_PAYLOAD

LOGIN_HTTP="${LOGIN_RESPONSE##*$'\n'}"
LOGIN_BODY="${LOGIN_RESPONSE%$'\n'*}"
unset LOGIN_RESPONSE

if [[ "$LOGIN_HTTP" != "200" ]]; then
  echo "Login failed at ${BASE_URL}/api/login with HTTP ${LOGIN_HTTP}." >&2
  exit 1
fi

if ! read -r TOKEN_ID API_TOKEN < <(printf '%s' "$LOGIN_BODY" | python3 -c \
  'import json, sys; data = json.load(sys.stdin); token = data.get("token") or ""; parts = token.split("|", 1); print(parts[0] if len(parts) == 2 else "", parts[1] if len(parts) == 2 else "")'); then
  echo "Login response did not contain a Sanctum personal access token." >&2
  exit 1
fi
unset LOGIN_BODY

if [[ -z "$TOKEN_ID" || -z "$API_TOKEN" ]]; then
  echo "Login response did not contain a Sanctum personal access token." >&2
  exit 1
fi
export API_TOKEN

# 3. Capture pre-run container stats, then run k6 (local binary or pinned Docker image).
capture_stats "$BEFORE_STATS"

if command -v k6 >/dev/null 2>&1; then
  RUNNER="local"
else
  RUNNER="docker"
  if ! command -v docker >/dev/null 2>&1; then
    echo "Neither k6 nor docker is available." >&2
    exit 1
  fi
fi

set +e
if [[ "$RUNNER" == "local" ]]; then
  BASE_URL="$BASE_URL" \
    VUS="$SOAK_VUS" \
    DURATION="$SOAK_DURATION" \
    PER_PAGE="$PER_PAGE" \
    K6_SUMMARY_FORMAT=json \
    k6 run --quiet "$SCRIPT" >"$SUMMARY_FILE" 2>"$K6_LOG_FILE"
  K6_EXIT=$?
else
  docker run --rm --network host \
    -v "$PWD:/work" \
    -w /work \
    -e BASE_URL="$BASE_URL" \
    -e API_TOKEN \
    -e UPSTREAM_VALUES \
    -e VUS="$SOAK_VUS" \
    -e DURATION="$SOAK_DURATION" \
    -e PER_PAGE="$PER_PAGE" \
    -e K6_SUMMARY_FORMAT=json \
    "$K6_IMAGE" run --quiet "$SCRIPT" >"$SUMMARY_FILE" 2>"$K6_LOG_FILE"
  K6_EXIT=$?
fi
set -e

capture_stats "$AFTER_STATS"

if ! python3 -c 'import json, sys; json.load(open(sys.argv[1], encoding="utf-8"))' "$SUMMARY_FILE" >/dev/null 2>&1; then
  echo "k6 did not emit a valid JSON summary (exit=${K6_EXIT})." >&2
  if [[ -s "$K6_LOG_FILE" ]]; then
    echo "--- k6 stderr (tail) ---" >&2
    tail -n 40 "$K6_LOG_FILE" >&2 || true
  fi
  if [[ "$K6_EXIT" -ne 0 ]]; then
    exit "$K6_EXIT"
  fi
  exit 1
fi

python3 - "$SUMMARY_FILE" "$BEFORE_STATS" "$AFTER_STATS" "$SCRIPT" "$RUNNER" "$K6_EXIT" "$ROUND_ROBIN_PROBES" "$UNIQUE_UPSTREAMS" <<'PY'
import json
import re
import sys
from datetime import datetime, timezone

summary_path, before_path, after_path, script, runner, k6_exit, probes, unique_upstreams = sys.argv[1:10]

with open(summary_path, encoding="utf-8") as handle:
    k6_summary = json.load(handle)


def parse_cpu(raw):
    if not raw or raw == "unavailable":
        return None
    try:
        return round(float(raw.rstrip("%")), 2)
    except ValueError:
        return None


def parse_mem_mib(raw):
    if not raw or raw == "unavailable":
        return None
    used = raw.split("/")[0].strip()
    match = re.match(r"^([0-9.]+)\s*([KMGTP]?i?B)$", used, re.IGNORECASE)
    if not match:
        return None
    value = float(match.group(1))
    unit = match.group(2).lower()
    factors = {
        "b": 1 / (1024 * 1024),
        "kb": 1 / 1024,
        "kib": 1 / 1024,
        "mb": 1.0,
        "mib": 1.0,
        "gb": 1024.0,
        "gib": 1024.0,
        "tb": 1024.0 * 1024.0,
        "tib": 1024.0 * 1024.0,
    }
    return round(value * factors.get(unit, 1.0), 2)


def parse_stats(path):
    stats = {}
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            parts = line.rstrip("\n").split("\t")
            if len(parts) < 3:
                continue
            name, mem, cpu = parts[0], parts[1], parts[2]
            stats[name] = {"mem_usage": mem, "cpu_percent": parse_cpu(cpu)}
    return stats


before = parse_stats(before_path)
after = parse_stats(after_path)

containers = {}
for name in sorted(set(before) | set(after)):
    before_entry = before.get(name, {})
    after_entry = after.get(name, {})
    entry = {
        "before": {
            "mem_usage": before_entry.get("mem_usage", "unavailable"),
            "mem_used_mib": parse_mem_mib(before_entry.get("mem_usage")),
            "cpu_percent": before_entry.get("cpu_percent"),
        },
        "after": {
            "mem_usage": after_entry.get("mem_usage", "unavailable"),
            "mem_used_mib": parse_mem_mib(after_entry.get("mem_usage")),
            "cpu_percent": after_entry.get("cpu_percent"),
        },
    }
    if entry["before"]["mem_used_mib"] is not None and entry["after"]["mem_used_mib"] is not None:
        entry["mem_used_mib_delta"] = round(
            entry["after"]["mem_used_mib"] - entry["before"]["mem_used_mib"], 2
        )
    containers[name] = entry

final = {
    "generated_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    "script": script,
    "runner": runner,
    "k6_exit_code": int(k6_exit),
    "round_robin": {
        "probes": int(probes),
        "unique_upstreams": int(unique_upstreams),
        "ok": int(unique_upstreams) >= 2,
    },
    "k6": k6_summary,
    "containers": containers,
}

print("===== OCTANE SOAK SUMMARY JSON =====")
print(json.dumps(final, indent=2))

metrics = k6_summary.get("metrics", {})
latency = metrics.get("http_req_duration_ms", {})
checks = metrics.get("checks", {})
upstream = metrics.get("upstream_distribution", {}) or {}


def fmt(value, digits=2):
    return f"{value:.{digits}f}" if isinstance(value, (int, float)) else "n/a"


duration_ms = k6_summary.get("duration_ms")
duration_s = f"{duration_ms / 1000.0:.2f}" if isinstance(duration_ms, (int, float)) else "n/a"
failed_rate = metrics.get("http_req_failed_rate")
failed_pct = f"{failed_rate * 100:.3f}%" if isinstance(failed_rate, (int, float)) else "n/a"

lines = [
    "===== OCTANE SOAK SUMMARY MARKDOWN =====",
    f"### Octane HA k6 summary (`{k6_summary.get('script', script)}`)",
    "",
    f"- Runner: `{runner}`; k6 exit code: `{k6_exit}`",
    f"- Round-robin preflight: `{unique_upstreams}` unique upstreams across `{probes}` `/up` probes",
    f"- Requests: `{metrics.get('http_reqs_total', 0)}` over `{duration_s}s` (`{fmt(metrics.get('http_reqs_rate'))}` req/s)",
    f"- HTTP error rate: `{failed_pct}`",
    f"- Latency ms: p50=`{fmt(latency.get('p50'))}` p90=`{fmt(latency.get('p90'))}` p95=`{fmt(latency.get('p95'))}` p99=`{fmt(latency.get('p99'))}` max=`{fmt(latency.get('max'))}`",
    f"- Checks: rate=`{fmt(checks.get('rate'), 4)}` passes=`{checks.get('passes')}` fails=`{checks.get('fails')}`",
]
if upstream:
    split = ", ".join(f"`{label}`={count}" for label, count in sorted(upstream.items()))
    lines.append(f"- Upstream split (hashed labels): {split}")
if metrics.get("gl_scale_pages_fetched") is not None:
    lines.append(
        f"- GL scale pages fetched: `{metrics.get('gl_scale_pages_fetched')}`; rows fetched: `{metrics.get('gl_scale_rows_fetched')}`"
    )
lines.append("- Container memory before -> after:")
for name, entry in containers.items():
    before_mem = entry["before"]["mem_used_mib"]
    after_mem = entry["after"]["mem_used_mib"]
    delta = entry.get("mem_used_mib_delta")
    if before_mem is None or after_mem is None:
        lines.append(f"  - `{name}`: `{entry['before']['mem_usage']}` -> `{entry['after']['mem_usage']}`")
    else:
        sign = "+" if delta is not None and delta >= 0 else ""
        lines.append(
            f"  - `{name}`: `{before_mem:.2f} MiB` -> `{after_mem:.2f} MiB` (`{sign}{fmt(delta)} MiB`)"
        )
print("\n".join(lines))
PY

if [[ "$K6_EXIT" -ne 0 ]]; then
  exit "$K6_EXIT"
fi
