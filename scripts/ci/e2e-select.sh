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
# Optional time-balanced sharding (issue #1571):
#   --shard K/N        split the selected specs into shard K of N using LPT
#                      bin-packing over tests/.e2e/shards.json (equal weights
#                      when the file is missing; median weight for unlisted specs)
#   --self-test        verify full/selective shards partition cleanly
#
# Quarantine is per SPEC (e2e-quarantine.txt) and applies to the blocking modes.
# e2e-excluded.txt is per DIRECTORY and is applied exactly as CI does today.
# Empty output with exit 0 is valid (e.g. docs tier). Exit 2 = bad usage.
set -uo pipefail

SELF="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"
MODE=""
DIRS=""
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SHARD=""
SELF_TEST=0

while [ "$#" -gt 0 ]; do
  case "$1" in
    --mode) MODE="${2:-}"; shift 2 ;;
    --dirs) DIRS="${2:-}"; shift 2 ;;
    --root) ROOT="${2:-}"; shift 2 ;;
    --shard) SHARD="${2:-}"; shift 2 ;;
    --shard=*) SHARD="${1#*=}"; shift ;;
    --self-test) SELF_TEST=1; shift ;;
    *) echo "unknown arg: $1" >&2; exit 2 ;;
  esac
done

SHARD_K=""
SHARD_N=""
if [ -n "$SHARD" ]; then
  if [[ "$SHARD" =~ ^([0-9]+)/([0-9]+)$ ]]; then
    SHARD_K=$((10#${BASH_REMATCH[1]}))
    SHARD_N=$((10#${BASH_REMATCH[2]}))
    if [ "$SHARD_N" -lt 1 ] || [ "$SHARD_K" -lt 1 ] || [ "$SHARD_K" -gt "$SHARD_N" ]; then
      echo "invalid --shard: $SHARD (need 1 <= K <= N)" >&2
      exit 2
    fi
  else
    echo "invalid --shard: $SHARD (expected K/N)" >&2
    exit 2
  fi
fi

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

# Read selected specs from stdin and print shard K of N using LPT bin-packing.
shard_specs() {
  local k="$1" n="$2"
  SHARD_K="$k" SHARD_N="$n" ROOT_DIR="$ROOT" php -r '
    $k = (int) getenv("SHARD_K");
    $n = (int) getenv("SHARD_N");
    $root = (string) getenv("ROOT_DIR");

    $specs = [];
    while (($line = fgets(STDIN)) !== false) {
        $spec = trim($line);
        if ($spec !== "") {
            $specs[] = $spec;
        }
    }
    if ($specs === []) {
        exit(0);
    }

    $file = $root . "/tests/.e2e/shards.json";
    $weights = [];
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && is_array($data["specs"] ?? null)) {
            foreach ($data["specs"] as $path => $weight) {
                if (is_string($path) && is_numeric($weight) && (float) $weight > 0.0) {
                    $weights[$path] = (float) $weight;
                }
            }
        }
    }

    if ($weights === []) {
        foreach ($specs as $spec) {
            $weights[$spec] = 1.0;
        }
    } else {
        $known = array_values($weights);
        sort($known, SORT_NUMERIC);
        $count = count($known);
        $middle = intdiv($count, 2);
        $median = $count % 2 === 1
            ? (float) $known[$middle]
            : ((float) $known[$middle - 1] + (float) $known[$middle]) / 2.0;
        foreach ($specs as $spec) {
            if (! array_key_exists($spec, $weights)) {
                $weights[$spec] = $median;
            }
        }
    }

    usort($specs, static function (string $a, string $b) use ($weights): int {
        if ($weights[$a] === $weights[$b]) {
            return strcmp($a, $b);
        }

        return $weights[$a] > $weights[$b] ? -1 : 1;
    });

    $totals = array_fill(0, $n, 0.0);
    $bins = array_fill(0, $n, []);
    foreach ($specs as $spec) {
        $best = 0;
        for ($i = 1; $i < $n; $i++) {
            if ($totals[$i] < $totals[$best]) {
                $best = $i;
            }
        }
        $totals[$best] += $weights[$spec];
        $bins[$best][] = $spec;
    }

    // Greedy LPT with positive weights fills empty shards first, but guard
    // explicitly so specs >= shards never leaves a shard empty.
    if (count($specs) >= $n) {
        foreach ($bins as $target => $bin) {
            if ($bin !== []) {
                continue;
            }
            $donor = null;
            foreach ($bins as $i => $candidate) {
                if (count($candidate) > 1 && ($donor === null || $totals[$i] > $totals[$donor])) {
                    $donor = $i;
                }
            }
            if ($donor !== null) {
                $moved = array_pop($bins[$donor]);
                $totals[$donor] -= $weights[$moved];
                $bins[$target][] = $moved;
                $totals[$target] += $weights[$moved];
            }
        }
    }

    $out = $bins[$k - 1];
    sort($out, SORT_STRING);
    foreach ($out as $spec) {
        echo $spec, "\n";
    }
  '
}

selected_specs() {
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
      echo "--mode must be full|selective|quarantine" >&2; return 2 ;;
  esac
}

self_test() {
  local tmp fail=0 k count union_count unique_count dup_count full_count sel_count shard_total
  shard_total="$(php -r '
    $raw = @file_get_contents($argv[1]);
    if ($raw === false) { exit(1); }
    try { $d = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); } catch (Throwable $e) { exit(1); }
    $v = is_array($d) ? ($d["e2e"] ?? null) : null;
    if (! is_int($v) || $v < 1) { exit(1); }
    echo $v;
  ' "$ROOT/.github/ci/shards.config.json" 2>/dev/null || true)"
  if [[ ! "$shard_total" =~ ^[1-9][0-9]*$ ]]; then
    echo "FAIL: invalid or missing .github/ci/shards.config.json e2e shard count" >&2
    return 1
  fi
  tmp="$(mktemp -d)"

  bash "$SELF" --root "$ROOT" --mode full > "$tmp/full.txt"
  full_count="$(grep -c . "$tmp/full.txt" || true)"
  if [ "$full_count" -eq 0 ]; then
    echo "FAIL: --mode full returned no specs" >&2
    fail=1
  fi

  : > "$tmp/union.txt"
  for k in $(seq 1 "$shard_total"); do
    bash "$SELF" --root "$ROOT" --mode full --shard "$k/$shard_total" > "$tmp/full-$k.txt"
    count="$(grep -c . "$tmp/full-$k.txt" || true)"
    if [ "$count" -eq 0 ]; then
      echo "FAIL: full shard $k/$shard_total is empty" >&2
      fail=1
    fi
    cat "$tmp/full-$k.txt" >> "$tmp/union.txt"
  done
  sort "$tmp/full.txt" > "$tmp/full.sorted"
  sort "$tmp/union.txt" > "$tmp/union.sorted"
  if ! cmp -s "$tmp/full.sorted" "$tmp/union.sorted"; then
    echo "FAIL: full shards do not partition --mode full" >&2
    comm -23 "$tmp/full.sorted" "$tmp/union.sorted" | sed 's/^/    missing: /' >&2
    comm -13 "$tmp/full.sorted" "$tmp/union.sorted" | sed 's/^/    extra: /' >&2
    fail=1
  fi
  union_count="$(grep -c . "$tmp/union.txt" || true)"
  unique_count="$(sort -u "$tmp/union.txt" | grep -c . || true)"
  dup_count=$((union_count - unique_count))
  if [ "$dup_count" -ne 0 ]; then
    echo "FAIL: full shards contain $dup_count duplicate spec(s)" >&2
    uniq -d "$tmp/union.sorted" | sed 's/^/    /' >&2
    fail=1
  fi

  bash "$SELF" --root "$ROOT" --mode selective --dirs "branches wms" > "$tmp/selective.txt"
  sel_count="$(grep -c . "$tmp/selective.txt" || true)"
  if [ "$sel_count" -eq 0 ]; then
    echo "FAIL: --mode selective --dirs 'branches wms' returned no specs" >&2
    fail=1
  fi

  : > "$tmp/sel-union.txt"
  for k in 1 2; do
    bash "$SELF" --root "$ROOT" --mode selective --dirs "branches wms" --shard "$k/2" > "$tmp/sel-$k.txt"
    count="$(grep -c . "$tmp/sel-$k.txt" || true)"
    if [ "$count" -eq 0 ]; then
      echo "FAIL: selective shard $k/2 is empty" >&2
      fail=1
    fi
    cat "$tmp/sel-$k.txt" >> "$tmp/sel-union.txt"
  done
  sort "$tmp/selective.txt" > "$tmp/sel.sorted"
  sort "$tmp/sel-union.txt" > "$tmp/sel-union.sorted"
  if ! cmp -s "$tmp/sel.sorted" "$tmp/sel-union.sorted"; then
    echo "FAIL: selective shards do not partition --mode selective --dirs 'branches wms'" >&2
    comm -23 "$tmp/sel.sorted" "$tmp/sel-union.sorted" | sed 's/^/    missing: /' >&2
    comm -13 "$tmp/sel.sorted" "$tmp/sel-union.sorted" | sed 's/^/    extra: /' >&2
    fail=1
  fi
  union_count="$(grep -c . "$tmp/sel-union.txt" || true)"
  unique_count="$(sort -u "$tmp/sel-union.txt" | grep -c . || true)"
  dup_count=$((union_count - unique_count))
  if [ "$dup_count" -ne 0 ]; then
    echo "FAIL: selective shards contain $dup_count duplicate spec(s)" >&2
    uniq -d "$tmp/sel-union.sorted" | sed 's/^/    /' >&2
    fail=1
  fi

  rm -rf "$tmp"

  if [ "$fail" -eq 0 ]; then
    echo "e2e-select self-test: OK (full=${full_count} specs, selective=${sel_count} specs)"
  else
    echo "e2e-select self-test: FAILED" >&2
  fi

  return "$fail"
}

if [ "$SELF_TEST" -eq 1 ]; then
  self_test
  exit $?
fi

case "$MODE" in
  full|selective)
    if [ -n "$SHARD" ]; then
      if [ "$SHARD_N" -eq 1 ]; then
        selected_specs
      else
        selected_specs | shard_specs "$SHARD_K" "$SHARD_N"
      fi
    else
      selected_specs
    fi
    ;;
  quarantine)
    if [ -n "$SHARD" ]; then
      echo "--shard is only supported with --mode full|selective" >&2
      exit 2
    fi
    selected_specs
    ;;
  *)
    echo "--mode must be full|selective|quarantine" >&2
    exit 2 ;;
esac
