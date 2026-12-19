/* global __ENV, __ITER */
import http from 'k6/http';
import { check } from 'k6';
import { Counter, Rate } from 'k6/metrics';

// Neutral defaults (Rule 0): override BASE_URL / API_TOKEN for the target environment.
const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:82').replace(/\/+$/, '');
const API_TOKEN = __ENV.API_TOKEN || '';
const VUS = positiveInt(__ENV.VUS, 5);
const DURATION = __ENV.DURATION || '30s';
const PER_PAGE = Math.min(500, positiveInt(__ENV.PER_PAGE, 50));
const SUMMARY_FORMAT = String(__ENV.K6_SUMMARY_FORMAT || '').toLowerCase();

const RESOURCES = ['journal_lines', 'stock_movements'];

// Each k6 VU owns its own runtime/module state, so each VU walks the keyset
// cursors independently and restarts from the first page when it reaches the end.
const cursors = {
  journal_lines: null,
  stock_movements: null,
};

const upstreamRequests = new Counter('octane_upstream_requests');
const upstreamHeaderPresent = new Rate('octane_upstream_header_present');
const pagesFetched = new Counter('gl_scale_pages_fetched');
const rowsFetched = new Counter('gl_scale_rows_fetched');

function positiveInt(raw, fallback) {
  const parsed = Number.parseInt(raw, 10);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
}

function upstreamLabel(raw) {
  let hash = 0x811c9dc5;
  for (let i = 0; i < raw.length; i += 1) {
    hash ^= raw.charCodeAt(i);
    hash = Math.imul(hash, 0x01000193) >>> 0;
  }
  return `node-${hash.toString(16).padStart(8, '0')}`;
}

function getHeader(headers, name) {
  if (!headers) {
    return '';
  }
  const wanted = name.toLowerCase();
  const keys = Object.keys(headers);
  for (let i = 0; i < keys.length; i += 1) {
    if (keys[i].toLowerCase() === wanted) {
      const value = headers[keys[i]];
      return value === null || value === undefined ? '' : String(value);
    }
  }
  return '';
}

function recordUpstream(res) {
  const raw = getHeader(res.headers, 'X-Octane-Upstream').trim();
  const present = raw.length > 0;
  upstreamHeaderPresent.add(present ? 1 : 0);
  if (present) {
    upstreamRequests.add(1, { upstream: upstreamLabel(raw) });
  }
}

function buildUrl(resource, cursor) {
  const params = [`per_page=${PER_PAGE}`];
  if (cursor) {
    if (resource === 'journal_lines') {
      params.push(`cursor_date=${encodeURIComponent(String(cursor.cursor_date))}`);
      params.push(`cursor_entry_id=${encodeURIComponent(String(cursor.cursor_entry_id))}`);
      params.push(`cursor_line_id=${encodeURIComponent(String(cursor.cursor_line_id))}`);
    } else {
      params.push(`cursor_date=${encodeURIComponent(String(cursor.cursor_date))}`);
      params.push(`cursor_id=${encodeURIComponent(String(cursor.cursor_id))}`);
    }
  }
  const path = resource === 'journal_lines' ? 'journal-lines' : 'stock-movements';
  return `${BASE_URL}/api/gl-scale/${path}?${params.join('&')}`;
}

function valuesOf(metric) {
  return metric && metric.values ? metric.values : {};
}

function numOrNull(value) {
  return typeof value === 'number' && isFinite(value) ? value : null;
}

function fmt(value, digits) {
  return numOrNull(value) === null ? 'n/a' : value.toFixed(digits);
}

function buildSummary(data) {
  const metrics = data.metrics || {};
  const duration = valuesOf(metrics.http_req_duration);
  const failed = valuesOf(metrics.http_req_failed);
  const requests = valuesOf(metrics.http_reqs);
  const checks = valuesOf(metrics.checks);
  const iterations = valuesOf(metrics.iterations);
  const vusMax = valuesOf(metrics.vus_max);
  const upstreamPresent = valuesOf(metrics.octane_upstream_header_present);
  const pages = valuesOf(metrics.gl_scale_pages_fetched);
  const rows = valuesOf(metrics.gl_scale_rows_fetched);
  const state = data.state || {};

  const upstreamDistribution = {};
  const upstreamPattern = /^octane_upstream_requests\{upstream:([^}]+)\}$/;
  Object.keys(metrics).forEach((key) => {
    const match = upstreamPattern.exec(key);
    if (match) {
      const count = valuesOf(metrics[key]).count;
      upstreamDistribution[match[1]] = numOrNull(count) === null ? 0 : count;
    }
  });

  const vusMaxValue = numOrNull(vusMax.value) !== null ? vusMax.value : numOrNull(vusMax.max);

  const summary = {
    script: 'gl-scale-read.js',
    duration_ms: numOrNull(state.testRunDurationMs),
    metrics: {
      http_reqs_total: numOrNull(requests.count) === null ? 0 : requests.count,
      http_reqs_rate: numOrNull(requests.rate) === null ? 0 : requests.rate,
      http_req_failed_rate: numOrNull(failed.rate) === null ? 0 : failed.rate,
      http_req_duration_ms: {
        p50: numOrNull(duration.med),
        p90: numOrNull(duration['p(90)']),
        p95: numOrNull(duration['p(95)']),
        p99: numOrNull(duration['p(99)']),
        avg: numOrNull(duration.avg),
        min: numOrNull(duration.min),
        max: numOrNull(duration.max),
      },
      checks: {
        rate: numOrNull(checks.rate),
        passes: numOrNull(checks.passes),
        fails: numOrNull(checks.fails),
      },
      iterations: numOrNull(iterations.count),
      vus_max: numOrNull(vusMaxValue),
      upstream_header_present_rate: numOrNull(upstreamPresent.rate),
      upstream_distribution: upstreamDistribution,
      unique_upstreams: Object.keys(upstreamDistribution).length,
    },
  };

  if (numOrNull(pages.count) !== null) {
    summary.metrics.gl_scale_pages_fetched = pages.count;
  }
  if (numOrNull(rows.count) !== null) {
    summary.metrics.gl_scale_rows_fetched = rows.count;
  }

  return summary;
}

function formatText(summary) {
  const metrics = summary.metrics;
  const latency = metrics.http_req_duration_ms;
  const lines = [
    `script: ${summary.script}`,
    `duration_ms: ${fmt(summary.duration_ms, 2)}`,
    `http_reqs_total: ${metrics.http_reqs_total}`,
    `http_reqs_rate: ${fmt(metrics.http_reqs_rate, 2)} req/s`,
    `http_req_failed_rate: ${fmt(metrics.http_req_failed_rate * 100, 3)}%`,
    `http_req_duration_ms: p50=${fmt(latency.p50, 2)} p90=${fmt(latency.p90, 2)} p95=${fmt(latency.p95, 2)} p99=${fmt(latency.p99, 2)} max=${fmt(latency.max, 2)}`,
    `checks: rate=${fmt(metrics.checks.rate, 4)} passes=${metrics.checks.passes} fails=${metrics.checks.fails}`,
    `unique_upstreams: ${metrics.unique_upstreams}`,
    `upstream_header_present_rate: ${fmt(metrics.upstream_header_present_rate, 4)}`,
    `upstream_distribution: ${JSON.stringify(metrics.upstream_distribution)}`,
  ];
  if (metrics.gl_scale_pages_fetched !== undefined) {
    lines.push(`gl_scale_pages_fetched: ${metrics.gl_scale_pages_fetched}`);
  }
  if (metrics.gl_scale_rows_fetched !== undefined) {
    lines.push(`gl_scale_rows_fetched: ${metrics.gl_scale_rows_fetched}`);
  }
  return lines.join('\n') + '\n';
}

const thresholds = {
  http_req_failed: ['rate<0.01'],
  http_req_duration: ['p(95)<500', 'p(99)<1000'],
};

// When the launcher pre-discovers upstream header values, declare tagged
// sub-metric thresholds so k6 exposes per-upstream counters in its summary.
// Labels are hashed inside the script; raw upstream addresses never enter output.
const discoveredUpstreams = String(__ENV.UPSTREAM_VALUES || '')
  .split('|')
  .map((value) => value.trim())
  .filter((value) => value.length > 0);
discoveredUpstreams.forEach((raw) => {
  thresholds[`octane_upstream_requests{upstream:${upstreamLabel(raw)}}`] = ['count>=0'];
});

export const options = {
  vus: VUS,
  duration: DURATION,
  summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(90)', 'p(95)', 'p(99)'],
  thresholds,
};

export function setup() {
  if (!API_TOKEN) {
    throw new Error('API_TOKEN environment variable is required');
  }
  return {};
}

export default function () {
  const resource = RESOURCES[__ITER % RESOURCES.length];
  const url = buildUrl(resource, cursors[resource]);
  const res = http.get(url, {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${API_TOKEN}`,
    },
    tags: { endpoint: resource },
  });

  let body = null;
  try {
    body = res.json();
  } catch {
    body = null;
  }

  const hasEnvelope =
    body !== null &&
    typeof body === 'object' &&
    Array.isArray(body.data) &&
    body.meta !== null &&
    typeof body.meta === 'object';
  const rows = hasEnvelope ? body.data.length : 0;

  check(res, {
    [`${resource} status 200`]: (response) => response.status === 200,
    [`${resource} envelope`]: () => hasEnvelope,
    [`${resource} per_page`]: () => hasEnvelope && body.meta.per_page === PER_PAGE,
    [`${resource} keyset metadata`]: () => {
      if (!hasEnvelope || typeof body.meta.has_more !== 'boolean') {
        return false;
      }
      if (body.meta.has_more) {
        return body.meta.next_cursor !== null && typeof body.meta.next_cursor === 'object';
      }
      return body.meta.next_cursor === null;
    },
    [`${resource} cursor shape`]: () => {
      if (!hasEnvelope || !body.meta.has_more) {
        return true;
      }
      const cursor = body.meta.next_cursor;
      if (!cursor || typeof cursor !== 'object') {
        return false;
      }
      if (resource === 'journal_lines') {
        return Boolean(cursor.cursor_date && cursor.cursor_entry_id && cursor.cursor_line_id);
      }
      return Boolean(cursor.cursor_date && cursor.cursor_id);
    },
  });

  if (hasEnvelope) {
    pagesFetched.add(1, { resource });
    rowsFetched.add(rows, { resource });
    cursors[resource] =
      body.meta.has_more && body.meta.next_cursor ? body.meta.next_cursor : null;
  }

  recordUpstream(res);
}

export function handleSummary(data) {
  const summary = buildSummary(data);
  if (SUMMARY_FORMAT === 'json') {
    return { stdout: JSON.stringify(summary, null, 2) };
  }
  return { stdout: formatText(summary) };
}
