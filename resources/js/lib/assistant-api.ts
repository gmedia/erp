import { getStoredLocale } from '@/lib/locale-storage';
import { getToken } from '@/lib/token-storage';

/**
 * Klien API Asisten AI (docs/ai-assistant-design.md §3.5).
 *
 * Memakai `fetch` (bukan axios) agar `AbortSignal` dan header `Retry-After`
 * dapat dibaca langsung. Auth dan locale mengikuti `lib/axios.ts`: Bearer dari
 * `token-storage`, `X-Locale` dari `locale-storage`.
 */

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? '';

// ---------------------------------------------------------------------------
// Tipe
// ---------------------------------------------------------------------------

export type AssistantMode = 'guide' | 'llm';

export type AssistantMessageStatus =
    | 'queued'
    | 'running'
    | 'done'
    | 'failed'
    | 'cancelled';

export type AssistantMessageRole = 'user' | 'assistant';

export interface AssistantQuota {
    daily_limit: number;
    used_today: number;
    remaining: number;
}

export interface AssistantSuggestedPrompt {
    id: string;
    label: string;
    prompt: string;
}

export interface AssistantStatusResponse {
    enabled: boolean;
    mode: AssistantMode;
    quota: AssistantQuota | null;
    suggested_prompts: AssistantSuggestedPrompt[];
}

export interface AssistantGuideHit {
    source: string;
    anchor: string | null;
    heading: string;
    snippet: string;
    url: string;
}

export interface AssistantConversation {
    id: number;
    ulid: string;
    title: string | null;
    locale: string;
    last_message_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface AssistantMessage {
    id: number;
    ulid: string;
    conversation_id: number;
    role: AssistantMessageRole;
    content: string | null;
    status: AssistantMessageStatus;
    finish_reason: string | null;
    error_code: string | null;
    tokens_in: number | null;
    tokens_out: number | null;
    tokens_estimated: boolean;
    created_at: string;
    updated_at: string;
}

export type AssistantStreamEventType =
    | 'status'
    | 'delta'
    | 'tool'
    | 'guide'
    | 'done'
    | 'error';

export interface AssistantStreamEvent {
    seq: number;
    type: AssistantStreamEventType;
    data: {
        status?: AssistantMessageStatus;
        text?: string;
        tool?: string;
        guide?: AssistantGuideHit;
        error_code?: string;
    };
}

export interface AssistantStreamResponse {
    message_ulid: string;
    status: AssistantMessageStatus;
    /** Seq terakhir yang dikirim; klien memakainya sebagai `after` berikutnya. */
    last_seq: number;
    events: AssistantStreamEvent[];
    finished: boolean;
}

export type AssistantFeedbackRating = -1 | 1;

export interface AssistantAdminUsageDaily {
    date: string;
    requests: number;
    tokens_in: number;
    tokens_out: number;
}

export interface AssistantAdminUsageResponse {
    totals: {
        requests: number;
        tokens_in: number;
        tokens_out: number;
        estimated_messages: number;
    };
    daily: AssistantAdminUsageDaily[];
    tools: { tool: string; calls: number; denied: number }[];
}

export interface AssistantApiError {
    status: number;
    code: string | null;
    message: string;
}

// ---------------------------------------------------------------------------
// Backoff polling (§3.2 butir 4: 1 dtk -> 2 dtk -> 3 dtk)
// ---------------------------------------------------------------------------

const POLL_DELAY_TIERS = [
    { untilMs: 15000, delayMs: 1000 },
    { untilMs: 45000, delayMs: 2000 },
] as const;
const POLL_DELAY_MAX_MS = 3000;

export function computeAssistantPollDelayMs(
    elapsedMs: number,
    retryAfterSeconds?: number | null,
): number {
    const tier = POLL_DELAY_TIERS.find((t) => elapsedMs < t.untilMs);
    const baseDelay = tier ? tier.delayMs : POLL_DELAY_MAX_MS;

    if (retryAfterSeconds != null && retryAfterSeconds > 0) {
        return Math.max(baseDelay, retryAfterSeconds * 1000);
    }

    return baseDelay;
}

// ---------------------------------------------------------------------------
// Fetch helper
// ---------------------------------------------------------------------------

function buildHeaders(extra?: HeadersInit): Headers {
    const headers = new Headers(extra);
    headers.set('Accept', 'application/json');
    headers.set('X-Requested-With', 'XMLHttpRequest');
    headers.set('X-Locale', getStoredLocale());

    const token = getToken();
    if (token) {
        headers.set('Authorization', `Bearer ${token}`);
    }

    return headers;
}

async function toApiError(response: Response): Promise<AssistantApiError> {
    let code: string | null = null;
    let message = response.statusText || `HTTP ${response.status}`;

    try {
        const body = (await response.json()) as {
            message?: unknown;
            error_code?: unknown;
        };
        if (typeof body.message === 'string') {
            message = body.message;
        }
        if (typeof body.error_code === 'string') {
            code = body.error_code;
        }
    } catch {
        // Body bukan JSON; pakai statusText.
    }

    return { status: response.status, code, message };
}

async function request<T>(
    path: string,
    init: RequestInit & { json?: unknown } = {},
): Promise<T> {
    const { json, headers, ...rest } = init;
    const hasBody = json !== undefined;

    const finalHeaders = buildHeaders(headers);
    if (hasBody) {
        finalHeaders.set('Content-Type', 'application/json');
    }

    const response = await fetch(`${API_BASE_URL}${path}`, {
        ...rest,
        headers: finalHeaders,
        body: hasBody ? JSON.stringify(json) : rest.body,
    });

    if (!response.ok) {
        throw await toApiError(response);
    }

    if (response.status === 204) {
        return undefined as T;
    }

    return (await response.json()) as T;
}

// ---------------------------------------------------------------------------
// Endpoint
// ---------------------------------------------------------------------------

export function getAssistantStatus(
    signal?: AbortSignal,
): Promise<AssistantStatusResponse> {
    return request<AssistantStatusResponse>('/api/assistant/status', {
        method: 'GET',
        signal,
    });
}

export function searchAssistantGuides(
    query: string,
    signal?: AbortSignal,
): Promise<{ data: AssistantGuideHit[] }> {
    const params = new URLSearchParams({ q: query });

    return request<{ data: AssistantGuideHit[] }>(
        `/api/assistant/guides/search?${params.toString()}`,
        { method: 'GET', signal },
    );
}

export function listAssistantConversations(
    signal?: AbortSignal,
): Promise<{ data: AssistantConversation[] }> {
    return request<{ data: AssistantConversation[] }>(
        '/api/assistant/conversations',
        { method: 'GET', signal },
    );
}

export function createAssistantConversation(
    signal?: AbortSignal,
): Promise<AssistantConversation> {
    return request<AssistantConversation>('/api/assistant/conversations', {
        method: 'POST',
        json: {},
        signal,
    });
}

export function getAssistantConversation(
    conversationUlid: string,
    signal?: AbortSignal,
): Promise<{
    conversation: AssistantConversation;
    messages: AssistantMessage[];
}> {
    return request(
        `/api/assistant/conversations/${encodeURIComponent(conversationUlid)}`,
        { method: 'GET', signal },
    );
}

export function deleteAssistantConversation(
    conversationUlid: string,
    signal?: AbortSignal,
): Promise<void> {
    return request<void>(
        `/api/assistant/conversations/${encodeURIComponent(conversationUlid)}`,
        { method: 'DELETE', signal },
    );
}

export function sendAssistantMessage(
    conversationUlid: string,
    content: string,
    pageContext?: { route: string } | null,
    signal?: AbortSignal,
): Promise<{ message_ulid: string }> {
    return request<{ message_ulid: string }>(
        `/api/assistant/conversations/${encodeURIComponent(conversationUlid)}/messages`,
        {
            method: 'POST',
            json: { content, page_context: pageContext ?? null },
            signal,
        },
    );
}

/**
 * Satu kali polling stream. Bila server mengirim `Retry-After`, nilainya
 * dikembalikan agar pemanggil bisa meneruskannya ke `computeAssistantPollDelayMs`.
 */
export async function pollAssistantStream(
    messageUlid: string,
    after: number,
    signal?: AbortSignal,
): Promise<{
    stream: AssistantStreamResponse;
    retryAfterSeconds: number | null;
}> {
    const params = new URLSearchParams({ after: String(after) });
    const path = `/api/assistant/messages/${encodeURIComponent(messageUlid)}/stream?${params.toString()}`;

    const response = await fetch(`${API_BASE_URL}${path}`, {
        method: 'GET',
        headers: buildHeaders(),
        signal,
    });

    if (!response.ok) {
        throw await toApiError(response);
    }

    const retryAfterRaw = response.headers.get('Retry-After');
    const parsedRetryAfter =
        retryAfterRaw !== null ? Number.parseInt(retryAfterRaw, 10) : NaN;
    const retryAfterSeconds =
        Number.isFinite(parsedRetryAfter) && parsedRetryAfter > 0
            ? parsedRetryAfter
            : null;

    const stream = (await response.json()) as AssistantStreamResponse;

    return { stream, retryAfterSeconds };
}

export function cancelAssistantMessage(
    messageUlid: string,
    signal?: AbortSignal,
): Promise<void> {
    return request<void>(
        `/api/assistant/messages/${encodeURIComponent(messageUlid)}/cancel`,
        { method: 'POST', json: {}, signal },
    );
}

export function submitAssistantFeedback(
    messageUlid: string,
    rating: AssistantFeedbackRating,
    comment?: string | null,
    signal?: AbortSignal,
): Promise<void> {
    return request<void>(
        `/api/assistant/messages/${encodeURIComponent(messageUlid)}/feedback`,
        {
            method: 'POST',
            json: { rating, comment: comment ?? null },
            signal,
        },
    );
}

export function getAssistantAdminUsage(
    signal?: AbortSignal,
): Promise<AssistantAdminUsageResponse> {
    return request<AssistantAdminUsageResponse>('/api/assistant/admin/usage', {
        method: 'GET',
        signal,
    });
}
