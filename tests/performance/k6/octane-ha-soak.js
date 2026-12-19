/* global __ENV, __ITER, __VU */
import { check, sleep } from 'k6';
import http from 'k6/http';
import { Counter, Rate } from 'k6/metrics';

// Neutral defaults (Rule 0): override BASE_URL / API_TOKEN for the target environment.
const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:82').replace(/\/+$/, '');
const API_TOKEN = __ENV.API_TOKEN || '';
const VUS = positiveInt(__ENV.VUS, 20);
const DURATION = __ENV.DURATION || '2m';
const SUMMARY_FORMAT = String(__ENV.K6_SUMMARY_FORMAT || '').toLowerCase();

// Weighted cycle approximates post-v3.1.1 SPA traffic: list/read endpoints
// dominate, the slim /api/me bootstrap is the normal session path, full /api/me
// remains sampled for backward compatibility, and /api/locale/translations uses
// conditional ETag revalidation (304) to verify zero payload transfer.
const ENDPOINT_WEIGHTS = [
    { name: 'up', path: '/up', auth: false, weight: 25 },
    {
        name: 'me_slim',
        path: '/api/me',
        auth: true,
        weight: 10,
        headers: { 'X-Include-Translations': '0' },
    },
    { name: 'me_full', path: '/api/me', auth: true, weight: 2 },
    {
        name: 'translations_304',
        path: '/api/locale/translations',
        auth: false,
        weight: 4,
        headers: { 'X-Locale': 'en' },
        conditional: true,
    },
    {
        name: 'accounting_books',
        path: '/api/accounting-books',
        auth: true,
        weight: 20,
    },
    {
        name: 'journal_entries',
        path: '/api/journal-entries?per_page=25',
        auth: true,
        weight: 4,
    },
    {
        name: 'products',
        path: '/api/products?per_page=25',
        auth: true,
        weight: 4,
    },
    {
        name: 'gl_journal_lines',
        path: '/api/gl-scale/journal-lines?limit=50',
        auth: true,
        weight: 46,
    },
];

function pickWeighted(weights, iteration, vu) {
    let total = 0;
    for (let i = 0; i < weights.length; i += 1) {
        total += weights[i].weight;
    }
    let state =
        (Math.imul(iteration + 1, 2654435761) ^ Math.imul(vu + 1, 40503)) >>> 0;
    state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
    let ticket = state % total;
    for (let i = 0; i < weights.length; i += 1) {
        if (ticket < weights[i].weight) {
            return weights[i];
        }
        ticket -= weights[i].weight;
    }
    return weights[0];
}

const upstreamRequests = new Counter('octane_upstream_requests');
const upstreamHeaderPresent = new Rate('octane_upstream_header_present');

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

function valuesOf(metric) {
    return metric && metric.values ? metric.values : {};
}

function numOrNull(value) {
    return typeof value === 'number' && isFinite(value) ? value : null;
}

function fmt(value, digits) {
    return numOrNull(value) === null ? 'n/a' : value.toFixed(digits);
}

function parseJsonBody(res) {
    try {
        return JSON.parse(res.body || '');
    } catch {
        return null;
    }
}

function endpointLatency(metrics, name) {
    const values = valuesOf(metrics[`http_req_duration{endpoint:${name}}`]);
    return {
        p50: numOrNull(values.med),
        p90: numOrNull(values['p(90)']),
        p95: numOrNull(values['p(95)']),
        p99: numOrNull(values['p(99)']),
        avg: numOrNull(values.avg),
        min: numOrNull(values.min),
        max: numOrNull(values.max),
    };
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
    const state = data.state || {};

    const upstreamDistribution = {};
    const upstreamPattern = /^octane_upstream_requests\{upstream:([^}]+)\}$/;
    Object.keys(metrics).forEach((key) => {
        const match = upstreamPattern.exec(key);
        if (match) {
            const count = valuesOf(metrics[key]).count;
            upstreamDistribution[match[1]] =
                numOrNull(count) === null ? 0 : count;
        }
    });

    const vusMaxValue =
        numOrNull(vusMax.value) !== null ? vusMax.value : numOrNull(vusMax.max);

    return {
        script: 'octane-ha-soak.js',
        duration_ms: numOrNull(state.testRunDurationMs),
        metrics: {
            http_reqs_total:
                numOrNull(requests.count) === null ? 0 : requests.count,
            http_reqs_rate:
                numOrNull(requests.rate) === null ? 0 : requests.rate,
            http_req_failed_rate:
                numOrNull(failed.rate) === null ? 0 : failed.rate,
            http_req_duration_ms: {
                p50: numOrNull(duration.med),
                p90: numOrNull(duration['p(90)']),
                p95: numOrNull(duration['p(95)']),
                p99: numOrNull(duration['p(99)']),
                avg: numOrNull(duration.avg),
                min: numOrNull(duration.min),
                max: numOrNull(duration.max),
            },
            endpoint_latency_ms: {
                me_slim: endpointLatency(metrics, 'me_slim'),
                me_full: endpointLatency(metrics, 'me_full'),
                translations_304: endpointLatency(metrics, 'translations_304'),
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
}

function formatEndpointLatency(label, latency) {
    return `endpoint_${label}_ms: p50=${fmt(latency.p50, 2)} p90=${fmt(latency.p90, 2)} p95=${fmt(latency.p95, 2)} p99=${fmt(latency.p99, 2)} max=${fmt(latency.max, 2)}`;
}

function formatText(summary) {
    const metrics = summary.metrics;
    const latency = metrics.http_req_duration_ms;
    return (
        [
            `script: ${summary.script}`,
            `duration_ms: ${fmt(summary.duration_ms, 2)}`,
            `http_reqs_total: ${metrics.http_reqs_total}`,
            `http_reqs_rate: ${fmt(metrics.http_reqs_rate, 2)} req/s`,
            `http_req_failed_rate: ${fmt(metrics.http_req_failed_rate * 100, 3)}%`,
            `http_req_duration_ms: p50=${fmt(latency.p50, 2)} p90=${fmt(latency.p90, 2)} p95=${fmt(latency.p95, 2)} p99=${fmt(latency.p99, 2)} max=${fmt(latency.max, 2)}`,
            formatEndpointLatency(
                'me_slim',
                metrics.endpoint_latency_ms.me_slim,
            ),
            formatEndpointLatency(
                'me_full',
                metrics.endpoint_latency_ms.me_full,
            ),
            formatEndpointLatency(
                'translations_304',
                metrics.endpoint_latency_ms.translations_304,
            ),
            `checks: rate=${fmt(metrics.checks.rate, 4)} passes=${metrics.checks.passes} fails=${metrics.checks.fails}`,
            `unique_upstreams: ${metrics.unique_upstreams}`,
            `upstream_header_present_rate: ${fmt(metrics.upstream_header_present_rate, 4)}`,
            `upstream_distribution: ${JSON.stringify(metrics.upstream_distribution)}`,
        ].join('\n') + '\n'
    );
}

const thresholds = {
    http_req_failed: ['rate<0.005'],
    http_req_duration: ['p(95)<800', 'p(99)<1500'],
    'http_req_duration{endpoint:me_slim}': ['p(95)<650'],
    'http_req_duration{endpoint:me_full}': ['p(95)<750'],
    'http_req_duration{endpoint:translations_304}': ['p(95)<350'],
};

// When the launcher pre-discovers upstream header values, declare tagged
// sub-metric thresholds so k6 exposes per-upstream counters in its summary.
// Labels are hashed inside the script; raw upstream addresses never enter output.
const discoveredUpstreams = String(__ENV.UPSTREAM_VALUES || '')
    .split('|')
    .map((value) => value.trim())
    .filter((value) => value.length > 0);
discoveredUpstreams.forEach((raw) => {
    thresholds[`octane_upstream_requests{upstream:${upstreamLabel(raw)}}`] = [
        'count>=0',
    ];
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

    const res = http.get(`${BASE_URL}/api/locale/translations`, {
        headers: { Accept: 'application/json', 'X-Locale': 'en' },
    });
    if (res.status !== 200) {
        throw new Error(
            `Failed to bootstrap translations ETag: HTTP ${res.status}`,
        );
    }
    const translationsEtag = getHeader(res.headers, 'ETag').trim();
    if (!translationsEtag) {
        throw new Error('Translations response did not include an ETag header');
    }

    return { translationsEtag };
}

export default function (data) {
    const endpoint = pickWeighted(ENDPOINT_WEIGHTS, __ITER, __VU);
    const headers = { Accept: 'application/json' };
    if (endpoint.auth) {
        headers.Authorization = `Bearer ${API_TOKEN}`;
    }
    if (endpoint.headers) {
        Object.keys(endpoint.headers).forEach((name) => {
            headers[name] = endpoint.headers[name];
        });
    }
    if (endpoint.conditional) {
        headers['If-None-Match'] = data.translationsEtag;
    }

    const res = http.get(`${BASE_URL}${endpoint.path}`, {
        headers,
        tags: { endpoint: endpoint.name },
    });

    if (endpoint.name === 'me_slim') {
        const payload = parseJsonBody(res);
        check(res, {
            'me_slim status 200': (response) => response.status === 200,
            'me_slim valid json': () =>
                payload !== null &&
                typeof payload === 'object' &&
                !Array.isArray(payload),
            'me_slim omits translations': () =>
                payload !== null &&
                !Object.prototype.hasOwnProperty.call(payload, 'translations'),
            'me_slim translations_version non-empty': () =>
                payload !== null &&
                typeof payload.translations_version === 'string' &&
                payload.translations_version.length > 0,
        });
    } else if (endpoint.name === 'me_full') {
        check(res, {
            'me_full status 200': (response) => response.status === 200,
        });
    } else if (endpoint.name === 'translations_304') {
        check(res, {
            'translations_304 status 304': (response) =>
                response.status === 304,
            'translations_304 empty body': (response) =>
                (response.body || '').length === 0,
        });
    } else {
        check(res, {
            [`${endpoint.name} status 200`]: (response) =>
                response.status === 200,
        });
    }

    recordUpstream(res);
    sleep(0.2);
}

export function handleSummary(data) {
    const summary = buildSummary(data);
    if (SUMMARY_FORMAT === 'json') {
        return { stdout: JSON.stringify(summary, null, 2) };
    }
    return { stdout: formatText(summary) };
}
