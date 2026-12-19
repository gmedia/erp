# Octane HA Load/Soak Benchmark — 2026-12-19

> **Issue:** #1781 (`feat(ops): add reproducible k6 Octane HA load/soak test suite and empirical benchmark report`)
> **Suite:** `tests/performance/k6/` + `scripts/ops/run-octane-soak.sh`
> **Status:** Empirical run completed on a development worker, 2026-12-19 UTC.
> **Data hygiene:** This report intentionally omits hostnames, server addresses, tokens, and `.env` contents. Upstream identities are shown as one-way hashed labels.

## 1. Environment

| Item | Value |
|---|---|
| Host | 4 vCPU / 8 GB RAM Linux VM running Docker |
| Application topology | 2-node Laravel Octane Swoole behind Nginx round-robin load balancer |
| Swoole per node | `--workers=2 --task-workers=1 --max-requests=500` |
| Data tier | MariaDB 11.4 + Valkey (shared by both Octane nodes) |
| Load generator | k6 `0.55.0` (pinned `grafana/k6:0.55.0` Docker image; `run-octane-soak.sh` prefers local `k6` when present) |
| Benchmark dataset | Seeded demo data: 9 users, 449 journal entries, 942 journal lines, 148 stock movements, 27 products, 3 accounting books |
| Rate limiting | Disabled for the HA benchmark via the HA compose environment (`DISABLE_RATE_LIMITING: 'true'`); `.env` was not modified |
| Config | `php artisan config:cache` applied once, then both Octane nodes restarted |

The HA topology was started from the same compose pair used by the weekly Octane E2E workflow:

```bash
export SAIL_FILES=docker-compose.yml:docker/compose/docker-compose.octane-ha.yml
./vendor/bin/sail down
./vendor/bin/sail up -d --wait
./vendor/bin/sail artisan migrate:fresh --seed --force
./vendor/bin/sail artisan config:cache
./vendor/bin/sail restart laravel.test laravel.test-2
```

> `migrate:fresh --seed` is used only to establish a reproducible demo dataset for benchmarking; never run it against production data. The normal development stack on this worker uses a tmpfs-backed MariaDB override, so it was re-seeded after restoring normal Sail.

Round-robin preflight observed **2 unique `X-Octane-Upstream` values across 10 `/up` probes** before every k6 run. Both Octane nodes reported `octane:status` running.

## 2. Reproducing the Suite

```bash
# 2-minute, 20-VU multi-endpoint soak (defaults)
SOAK_VUS=20 SOAK_DURATION=2m bash scripts/ops/run-octane-soak.sh

# Quick sanity smoke: 5 VUs × 15s
SOAK_VUS=5 SOAK_DURATION=15s \
  SCRIPT=tests/performance/k6/smoke.js \
  bash scripts/ops/run-octane-soak.sh

# GL keyset cursor pagination read test: 5 VUs × 30s
SOAK_VUS=5 SOAK_DURATION=30s \
  SCRIPT=tests/performance/k6/gl-scale-read.js \
  bash scripts/ops/run-octane-soak.sh
```

Optional overrides: `BASE_URL` (default `http://127.0.0.1:${APP_PORT:-82}`), `DEMO_EMAIL`, `DEMO_PASSWORD`, `PER_PAGE`, `ROUND_ROBIN_PROBES`. Use environment variables for custom test environments and never commit credentials. The runner:

- auto-detects local `k6` and otherwise runs pinned `grafana/k6:0.55.0` via `docker run --rm --network host -v "$PWD:/work" -w /work ...`;
- obtains a temporary Sanctum personal access token through `POST /api/login`;
- verifies at least two unique `X-Octane-Upstream` headers via `/up` before loading;
- captures `docker stats --no-stream --format '{{.Name}}\t{{.MemUsage}}\t{{.CPUPerc}}'` before and after k6;
- revokes the temporary token and removes temp files via an `EXIT` trap;
- emits sanitized JSON and Markdown summaries (no tokens, passwords, or raw upstream addresses).

Cleanup after benchmarking:

```bash
./vendor/bin/sail artisan config:clear
SAIL_FILES=docker-compose.yml:docker/compose/docker-compose.octane-ha.yml ./vendor/bin/sail down
./vendor/bin/sail up -d --wait
```

## 3. Measured Results

All three scenarios exited with k6 status `0`; every request returned HTTP `200` (`0.000%` error rate) and every check passed.

| Scenario | VUs × duration | Requests | Throughput | HTTP error rate | p50 (ms) | p90 (ms) | p95 (ms) | p99 (ms) | Max (ms) | Unique upstreams |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Smoke (`smoke.js`) | 5 × 15s | 1,104 | 72.09 req/s | 0.000% | 34.94 | 70.66 | 143.68 | 863.07 | 1,044.52 | 2 |
| GL scale read (`gl-scale-read.js`) | 5 × 30s | 2,548 | 84.70 req/s | 0.000% | 48.33 | 82.40 | 94.66 | 132.87 | 867.49 | 2 |
| Octane HA soak (`octane-ha-soak.js`) | 20 × 2m | 8,004 | 66.43 req/s | 0.000% | 48.11 | 184.93 | 379.34 | 819.21 | 1,485.34 | 2 |

### 3.1 Threshold outcomes

| Scenario | Thresholds | Result |
|---|---|---|
| Smoke | `http_req_failed < 0.01`, `http_req_duration p(95) < 500 ms` | Pass (`p95 = 143.68 ms`, `0%` errors) |
| GL scale read | `http_req_failed < 0.01`, `p(95) < 500 ms`, `p(99) < 1000 ms` | Pass (`p95 = 94.66 ms`, `p99 = 132.87 ms`, `0%` errors) |
| Octane HA soak | `http_req_failed < 0.005`, `p(95) < 800 ms`, `p(99) < 1500 ms` | Pass (`p95 = 379.34 ms`, `p99 = 819.21 ms`, `0%` errors) |

GL scale read fetched **2,548 keyset pages / 125,061 rows** across `/api/gl-scale/journal-lines` and `/api/gl-scale/stock-movements` (alternating resources, `per_page=50`, following `meta.next_cursor` and restarting when `has_more` is false).

### 3.2 Workload notes

- `smoke.js` uses a weighted mix of `/up`, `/api/accounting-books`, `/api/dashboard`, and a light sample of `/api/me` (~2% of requests). The `/api/me` bootstrap payload is large (roughly 0.9 MB) and measured ~0.63–0.75 s per sequential request on this VM; sampling it lightly keeps the 5-VU sanity `p(95) < 500 ms` threshold meaningful for mixed traffic.
- `octane-ha-soak.js` uses a weighted multi-endpoint mix: `/up` 25%, `/api/accounting-books` 20%, `/api/gl-scale/journal-lines?limit=50` 46%, `/api/journal-entries?per_page=25` 4%, `/api/products?per_page=25` 4%, `/api/me` 1%, with a 0.2 s think time per iteration. This approximates SPA traffic (list/read endpoints dominate; `/api/me` is a session-bootstrap call) and avoids one heavy payload monopolizing all four Swoole workers.
- Every scenario recorded `X-Octane-Upstream` on 100% of responses (`upstream_header_present_rate = 1`).

### 3.3 Two-node round-robin distribution

Upstream labels are deterministic FNV-1a hashes of the `X-Octane-Upstream` header value; raw addresses are not recorded in the summary or this report.

| Scenario | Upstream `node-391090f9` | Upstream `node-b9d18456` | Split |
|---|---:|---:|---|
| Smoke | 553 | 551 | 50.09% / 49.91% |
| GL scale read | 1,274 | 1,274 | 50.00% / 50.00% |
| Octane HA soak | 4,002 | 4,002 | 50.00% / 50.00% |

Both Swoole nodes received essentially identical traffic; no sticky-session skew was observed for bearer-token API reads.

### 3.4 Container memory before vs after the 2m soak

`docker stats` `MemUsage` values captured immediately before and after the 20-VU soak (freshly restarted nodes baseline):

| Container | Before | After | Delta | CPU before → after |
|---|---:|---:|---:|---:|
| Swoole node 1 (`erp-laravel.test-1`) | 235.2 MiB | 280.1 MiB | +44.9 MiB | 3.09% → 2.76% |
| Swoole node 2 (`erp-laravel.test-2-1`) | 233.1 MiB | 279.6 MiB | +46.5 MiB | 3.29% → 2.85% |
| Nginx LB (`erp-octane-lb-1`) | 4.66 MiB | 4.71 MiB | +0.05 MiB | 0.00% → 0.00% |

Both Swoole nodes grew symmetrically by roughly 45 MiB during warm-up and load, while the Nginx load balancer remained flat. Worker recycling (`--max-requests=500`) and shared-state services (MariaDB/Valkey) behaved consistently across nodes; no node divergence or load-balancer memory drift appeared in this 2-minute run.

## 4. Interpretation & On-Premise Sizing Guidance

1. **HA topology is functioning as designed.** Round-robin preflight and k6 per-request `X-Octane-Upstream` counters both show a 2-node split with 0% HTTP errors across 11,656 total requests (1,104 + 2,548 + 8,004). No node-local state was required for authenticated reads.
2. **Capacity observed on this 4 vCPU / 8 GB dev VM:** with the load generator, MariaDB, Valkey, Nginx, and both Swoole nodes sharing the same 4 vCPUs, the 20-VU mixed soak sustained ~66 req/s at p95 379 ms / p99 819 ms. The lighter 5-VU smoke reached ~72 req/s at p95 144 ms, and GL keyset pagination sustained ~85 req/s at p95 95 ms / p99 133 ms. A separate load-generator host or dedicated database host should improve headroom; conversely, running the generator on the same VM consumes CPU that would otherwise serve PHP workers.
3. **Keyset pagination stays bounded.** GL cursor reads showed flat, low tail latency (p99 133 ms) while walking pages and restarting cursors, consistent with the keyset design in `docs/operations/scale-50m-architecture.md`. This run used the small seeded demo dataset (942 journal lines / 148 stock movements); validate large-table latency separately with `php artisan erp:scale-benchmark --json` and production-like data.
4. **Watch the `/api/me` bootstrap payload.** It is roughly 0.9 MB and took ~0.63–0.75 s per sequential request on this VM, making it the dominant per-request cost when hit frequently. Treat it as a session-bootstrap call (low frequency in the soak mix) and consider caching/slimming it before raising concurrency beyond the blueprint's sizing tiers.
5. **Sizing starting point remains the HA blueprint.** Use the node sizing in `docs/ops/ha-blueprint.md` (for example, 2 vCPU / 4 GB minimum or 4 vCPU / 8 GB recommended per app node; dedicated MariaDB/Valkey sizing based on data volume and concurrency) and validate with this suite on production-like data. The 4 vCPU / 8 GB single-VM benchmark here validates the 2-node HA topology and provides a conservative lower bound because all tiers share one host.
6. **Rate limiting matters in production.** The HA compose environment disables rate limiting for reproducible benchmark measurements. Keep production throttles enabled and account for them in capacity plans; run this suite in a non-production environment or with `DISABLE_RATE_LIMITING=true` only in the isolated HA compose override.
7. **Memory monitoring:** the ~45 MiB per-node growth over 2 minutes is consistent with Swoole worker warm-up; for production, monitor RSS/`MemUsage` over longer soak windows (for example, 30–60 minutes) and keep `--max-requests=500` worker recycling enabled.

## 5. Files

- `tests/performance/k6/smoke.js` — 5-VU × 15s sanity load check with upstream tracking.
- `tests/performance/k6/octane-ha-soak.js` — parameterized 20-VU × 2m multi-endpoint soak with strict thresholds and upstream counters.
- `tests/performance/k6/gl-scale-read.js` — cursor keyset pagination load test for `/api/gl-scale/*`.
- `scripts/ops/run-octane-soak.sh` — reproducible runner (local k6 or pinned Docker `grafana/k6:0.55.0`), round-robin preflight, token lifecycle, RSS capture, sanitized summary output.
- `docs/operations/octane-ha-benchmark-2026-12-19.md` — this empirical report.
