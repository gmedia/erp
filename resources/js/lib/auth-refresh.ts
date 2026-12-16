/**
 * Helpers for classifying `/api/me` refresh failures and retrying transient
 * failures without destroying the current session.
 *
 * Only HTTP 401 means the session is invalid. Rate limiting (429), server
 * errors (5xx), and network failures are transient and must keep the token.
 */

export const AUTH_REFRESH_MAX_ATTEMPTS = 3;
export const AUTH_REFRESH_BASE_DELAY_MS = 1000;
export const AUTH_REFRESH_MAX_DELAY_MS = 30_000;

interface ErrorWithResponse {
    response?: {
        status?: unknown;
        headers?: unknown;
    };
    status?: unknown;
}

export interface AuthRefreshRetryOptions {
    maxAttempts?: number;
    baseDelayMs?: number;
    maxDelayMs?: number;
    sleep?: (ms: number) => Promise<void>;
    now?: () => number;
    shouldStop?: () => boolean;
    onRetry?: (info: {
        attempt: number;
        delayMs: number;
        error: unknown;
    }) => void;
}

export type AuthRefreshOutcome<T> =
    | { status: 'success'; data: T; attempts: number }
    | { status: 'unauthorized'; error: unknown; attempts: number }
    | { status: 'failed'; error: unknown; attempts: number };

function defaultSleep(ms: number): Promise<void> {
    return new Promise((resolve) => {
        globalThis.setTimeout(resolve, ms);
    });
}

export function getErrorStatus(error: unknown): number | null {
    if (typeof error !== 'object' || error === null) {
        return null;
    }

    const candidate = error as ErrorWithResponse;
    const responseStatus = candidate.response?.status;

    if (typeof responseStatus === 'number' && Number.isFinite(responseStatus)) {
        return responseStatus;
    }

    if (
        typeof candidate.status === 'number' &&
        Number.isFinite(candidate.status)
    ) {
        return candidate.status;
    }

    return null;
}

export function isUnauthorizedError(error: unknown): boolean {
    return getErrorStatus(error) === 401;
}

/** Only 401 may clear the token/session. 429/5xx/network must keep it. */
export function shouldClearAuthSession(error: unknown): boolean {
    return isUnauthorizedError(error);
}

export function isAuthRefreshRetryable(error: unknown): boolean {
    const status = getErrorStatus(error);

    if (status === null) {
        // Network error, timeout, or error without an HTTP response.
        return true;
    }

    return status === 429 || status >= 500;
}

function readHeaderValue(headers: unknown, name: string): unknown {
    if (typeof headers !== 'object' || headers === null) {
        return undefined;
    }

    const candidate = headers as Record<string, unknown> & {
        get?: (key: string) => unknown;
    };

    if (typeof candidate.get === 'function') {
        const value = candidate.get(name);
        if (value !== undefined && value !== null) {
            return value;
        }
    }

    const lowerName = name.toLowerCase();
    for (const [key, value] of Object.entries(candidate)) {
        if (key.toLowerCase() === lowerName) {
            return value;
        }
    }

    return undefined;
}

export function parseRetryAfterMs(
    value: unknown,
    nowMs: number = Date.now(),
): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) && value > 0 ? value * 1000 : null;
    }

    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();
    if (trimmed === '') {
        return null;
    }

    if (/^\d+(?:\.\d+)?$/.test(trimmed)) {
        const seconds = Number(trimmed);

        return Number.isFinite(seconds) && seconds > 0 ? seconds * 1000 : null;
    }

    const timestamp = Date.parse(trimmed);
    if (Number.isNaN(timestamp)) {
        return null;
    }

    const delta = timestamp - nowMs;

    return delta > 0 ? delta : null;
}

export function getRetryAfterMs(
    error: unknown,
    nowMs: number = Date.now(),
): number | null {
    if (typeof error !== 'object' || error === null) {
        return null;
    }

    const headers = (error as ErrorWithResponse).response?.headers;

    return parseRetryAfterMs(readHeaderValue(headers, 'retry-after'), nowMs);
}

export function computeAuthRetryDelayMs(
    attempt: number,
    retryAfterMs: number | null = null,
    options: { baseDelayMs?: number; maxDelayMs?: number } = {},
): number {
    const baseDelayMs = Math.max(
        0,
        options.baseDelayMs ?? AUTH_REFRESH_BASE_DELAY_MS,
    );
    const maxDelayMs = Math.max(
        0,
        options.maxDelayMs ?? AUTH_REFRESH_MAX_DELAY_MS,
    );
    const safeAttempt = Math.max(1, Math.floor(attempt));
    const exponentialDelay = baseDelayMs * 2 ** (safeAttempt - 1);
    const requestedDelay =
        retryAfterMs !== null && retryAfterMs > 0 ? retryAfterMs : 0;

    return Math.min(Math.max(exponentialDelay, requestedDelay), maxDelayMs);
}

export async function fetchWithAuthRetry<T>(
    request: () => Promise<T>,
    options: AuthRefreshRetryOptions = {},
): Promise<AuthRefreshOutcome<T>> {
    const maxAttempts = Math.max(
        1,
        Math.floor(options.maxAttempts ?? AUTH_REFRESH_MAX_ATTEMPTS),
    );
    const sleep = options.sleep ?? defaultSleep;
    const now = options.now ?? Date.now;

    let attempt = 0;

    while (attempt < maxAttempts) {
        if (options.shouldStop?.()) {
            return {
                status: 'failed',
                error: new Error('Auth refresh cancelled'),
                attempts: attempt,
            };
        }

        attempt += 1;

        try {
            const data = await request();

            return { status: 'success', data, attempts: attempt };
        } catch (error) {
            if (shouldClearAuthSession(error)) {
                return { status: 'unauthorized', error, attempts: attempt };
            }

            if (isAuthRefreshRetryable(error) && attempt < maxAttempts) {
                const delayMs = computeAuthRetryDelayMs(
                    attempt,
                    getRetryAfterMs(error, now()),
                    {
                        baseDelayMs: options.baseDelayMs,
                        maxDelayMs: options.maxDelayMs,
                    },
                );

                options.onRetry?.({ attempt, delayMs, error });
                await sleep(delayMs);
                continue;
            }

            return { status: 'failed', error, attempts: attempt };
        }
    }

    return {
        status: 'failed',
        error: new Error('Auth refresh failed'),
        attempts: attempt,
    };
}
