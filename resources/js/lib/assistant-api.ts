import type { DraftActionItem } from '@/lib/assistant-draft-prefill';
import type { AssistantPageContext } from '@/lib/assistant-page-context';
import { getStoredLocale } from '@/lib/locale-storage';
import { getToken } from '@/lib/token-storage';

/**
 * Klien API Asisten AI (docs/ai-assistant-design.md §3.5).
 *
 * Memakai `fetch` (bukan axios) agar `AbortSignal` dan header `Retry-After`
 * dapat dibaca langsung. Auth dan locale mengikuti `lib/axios.ts`: Bearer dari
 * `token-storage`, `X-Locale` dari `locale-storage`.
 *
 * Bentuk tipe di bawah mengikuti resource backend F0b-2b apa adanya
 * (`AssistantStatusService`, `Assistant*Resource`, `AssistantTurnController`,
 * `AssistantAdminUsageService`). Jangan mengubah nama field tanpa mengubah backend.
 */

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? '';

// ---------------------------------------------------------------------------
// Tipe
// ---------------------------------------------------------------------------

/** Nilai `assistant_mode` di Setting; `off` berarti asisten tidak ditampilkan. */
export type AssistantMode = 'off' | 'guide_only' | 'llm';

export type AssistantMessageStatus =
    'queued' | 'running' | 'done' | 'failed' | 'cancelled';

export type AssistantMessageRole = 'user' | 'assistant';

export interface AssistantQuota {
    /** 0 = tanpa batas (lihat `AssistantUsageTracker::hasExceededDailyBudget`). */
    daily_budget_units: number;
    used_today: number;
    /** `null` bila tanpa batas. */
    remaining: number | null;
    exceeded: boolean;
    installation_used_today: number;
    budget_warning?: boolean;
    budget_utilization_percent?: number;
}

export interface AssistantSuggestedPrompt {
    key: string;
    category: string;
    label: string;
}

export interface AssistantStatusResponse {
    enabled: boolean;
    mode: AssistantMode;
    supports_tools: boolean;
    quota: AssistantQuota;
    suggested_prompts: AssistantSuggestedPrompt[];
    queued_overdue_count?: number | null;
}

export interface AssistantGuideHit {
    /** Slug panduan (`source` di backend). */
    source: string;
    anchor: string | null;
    heading: string;
    snippet: string;
    url: string;
}

export interface AssistantGuideSearchResponse {
    query: string;
    results: AssistantGuideHit[];
}

export interface AssistantConversation {
    id: number;
    ulid: string;
    title: string | null;
    locale: string;
    page_context: AssistantPageContext | null;
    last_message_at: string | null;
    content_purged_at: string | null;
    created_at: string | null;
}

export interface AssistantConversationListMeta {
    current_page: number;
    last_page: number;
    total: number;
}

export interface AssistantMessage {
    id: number;
    ulid: string;
    role: AssistantMessageRole;
    content: string | null;
    status: AssistantMessageStatus;
    finish_reason: string | null;
    error_code: string | null;
    tokens_in: number | null;
    tokens_out: number | null;
    tokens_estimated: boolean;
    created_at: string | null;
    draft_actions?: DraftActionItem[] | null;
}

export type AssistantStreamEventType =
    | 'started'
    | 'status'
    | 'delta'
    | 'tool'
    | 'draft_action'
    | 'guide'
    | 'reconnect'
    | 'cancelled'
    | 'done'
    | 'failed'
    | 'error';

export interface AssistantStreamEvent {
    seq: number;
    type: AssistantStreamEventType;
    data: Record<string, unknown>;
}

/**
 * Respons `GET /api/assistant/messages/{ulid}/stream`. `content` terisi penuh
 * saat pesan sudah terminal; selama `queued`/`running` klien membangun teks dari `delta`.
 */
export interface AssistantStreamResponse {
    message_ulid: string;
    status: AssistantMessageStatus;
    content: string | null;
    finish_reason: string | null;
    error_code: string | null;
    tokens_in: number | null;
    tokens_out: number | null;
    tokens_estimated: boolean;
    /** Seq terakhir yang dikirim; klien memakainya sebagai `after` berikutnya. */
    last_seq: number;
    events: AssistantStreamEvent[];
    finished: boolean;
}

export interface AssistantSendMessageResponse {
    message_ulid: string;
    conversation_ulid: string;
    user_message: AssistantMessage;
    assistant_message: AssistantMessage;
}

export interface AssistantCancelResponse {
    message_ulid: string;
    /** `cancelled`, `cancelling` (sedang berjalan), atau status terminal lain. */
    status: AssistantMessageStatus | 'cancelling';
}

export type AssistantFeedbackRating = -1 | 1;

export interface AssistantFeedbackResponse {
    message_ulid: string;
    rating: AssistantFeedbackRating;
    comment: string | null;
}

export interface AssistantAdminUsageResponse {
    range: { from: string; to: string; days: number };
    totals: {
        requests: number;
        tokens_in: number;
        tokens_out: number;
        active_users: number;
        /** `null` bila harga belum diset di Pengaturan. */
        estimated_cost: number | null;
    };
    daily: {
        date: string;
        requests: number;
        tokens_in: number;
        tokens_out: number;
        estimated_cost: number | null;
    }[];
    tools: {
        tool: string;
        total: number;
        ok: number;
        denied: number;
        error: number;
        avg_duration_ms: number | null;
    }[];
    pricing: {
        input_per_million: number | null;
        output_per_million: number | null;
    };
}

export interface AssistantApiError {
    status: number;
    code: string | null;
    message: string;
    /** Detik dari header `Retry-After` pada respons galat (mis. 429), bila ada. */
    retryAfterSeconds: number | null;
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

function parseRetryAfter(raw: string | null): number | null {
    if (raw === null) {
        return null;
    }

    const parsed = Number.parseInt(raw, 10);

    return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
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

    return {
        status: response.status,
        code,
        message,
        retryAfterSeconds: parseRetryAfter(response.headers.get('Retry-After')),
    };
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
): Promise<AssistantGuideSearchResponse> {
    const params = new URLSearchParams({ q: query });

    return request<AssistantGuideSearchResponse>(
        `/api/assistant/guides/search?${params.toString()}`,
        { method: 'GET', signal },
    );
}

export function listAssistantConversations(signal?: AbortSignal): Promise<{
    data: AssistantConversation[];
    meta: AssistantConversationListMeta;
}> {
    return request('/api/assistant/conversations', { method: 'GET', signal });
}

export function createAssistantConversation(
    pageContext?: AssistantPageContext | null,
    signal?: AbortSignal,
): Promise<AssistantConversation> {
    return request<AssistantConversation>('/api/assistant/conversations', {
        method: 'POST',
        json: pageContext ? { page_context: pageContext } : {},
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
    pageContext?: AssistantPageContext | null,
    signal?: AbortSignal,
): Promise<AssistantSendMessageResponse> {
    return request<AssistantSendMessageResponse>(
        `/api/assistant/conversations/${encodeURIComponent(conversationUlid)}/messages`,
        {
            method: 'POST',
            json: { content, page_context: pageContext ?? null },
            signal,
        },
    );
}

/**
 * Satu kali polling stream. `retryAfterSeconds` dari header `Retry-After`
 * (backend mengirim `1` selama belum terminal) diteruskan ke
 * `computeAssistantPollDelayMs`.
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

    const stream = (await response.json()) as AssistantStreamResponse;

    return {
        stream,
        retryAfterSeconds: parseRetryAfter(response.headers.get('Retry-After')),
    };
}

export interface AssistantStreamCallbacks {
    onEvent?: (event: AssistantStreamEvent) => void;
    /** Dipanggil saat stream selesai (terminal). `source` menandai jalur yang dipakai. */
    onFinished?: (result: AssistantStreamFinish) => void;
}

export interface AssistantStreamFinish {
    status: AssistantMessageStatus;
    content: string | null;
    finish_reason: string | null;
    error_code: string | null;
    draft_actions: DraftActionItem[];
    source: 'sse' | 'poll';
}

const SSE_MAX_RECONNECTS = 5;
const SSE_RECONNECT_BASE_MS = 500;

function parseSseFrame(raw: string): {
    id: number | null;
    event: string;
    data: string;
} {
    let id: number | null = null;
    let event = 'message';
    const dataLines: string[] = [];

    for (const line of raw.replace(/\r/g, '').split('\n')) {
        if (line.startsWith('id:')) {
            const parsed = Number.parseInt(line.slice(3).trim(), 10);
            id = Number.isFinite(parsed) ? parsed : null;
        } else if (line.startsWith('event:')) {
            event = line.slice(6).trim();
        } else if (line.startsWith('data:')) {
            dataLines.push(line.slice(5).replace(/^ /, ''));
        }
    }

    return { id, event, data: dataLines.join('\n') };
}

function parseJsonRecord(raw: string): Record<string, unknown> | null {
    try {
        const parsed: unknown = JSON.parse(raw);

        return typeof parsed === 'object' && parsed !== null
            ? (parsed as Record<string, unknown>)
            : null;
    } catch {
        return null;
    }
}

function asStringOrNull(value: unknown): string | null {
    return typeof value === 'string' ? value : null;
}

function sleep(ms: number, signal: AbortSignal): Promise<void> {
    if (signal.aborted) {
        return Promise.reject(new DOMException('Aborted', 'AbortError'));
    }

    return new Promise((resolve, reject) => {
        const onAbort = () => {
            globalThis.clearTimeout(timer);
            reject(new DOMException('Aborted', 'AbortError'));
        };
        const timer = globalThis.setTimeout(() => {
            signal.removeEventListener('abort', onAbort);
            resolve();
        }, ms);
        signal.addEventListener('abort', onAbort, { once: true });
    });
}

/**
 * Stream SSE opt-in untuk satu pesan asisten. Jika server mengembalikan JSON
 * (SSE nonaktif), koneksi terputus tanpa `done`, atau reconnect melampaui batas,
 * klien otomatis beralih ke polling JSON (`pollAssistantStream`) dari seq terakhir.
 *
 * Pada `done`, percakapan diambil ulang agar `draft_actions` berasal dari data
 * tersimpan (otoritatif), bukan dari payload stream.
 */
export async function streamAssistantMessage(
    messageUlid: string,
    conversationUlid: string,
    callbacks: AssistantStreamCallbacks,
    signal: AbortSignal,
): Promise<void> {
    let lastSeq = 0;
    let reconnects = 0;

    const finishWithAuthoritative = async (
        fallback: Omit<AssistantStreamFinish, 'draft_actions'>,
    ): Promise<void> => {
        const detail = await getAssistantConversation(
            conversationUlid,
            signal,
        ).catch(() => null);
        const message = detail?.messages.find(
            (item) => item.ulid === messageUlid,
        );

        if (signal.aborted) {
            return;
        }

        callbacks.onFinished?.({
            status: message?.status ?? fallback.status,
            content: message?.content ?? fallback.content,
            finish_reason: message?.finish_reason ?? fallback.finish_reason,
            error_code: message?.error_code ?? fallback.error_code,
            draft_actions: message?.draft_actions ?? [],
            source: fallback.source,
        });
    };

    const handlePollTick = async (
        stream: AssistantStreamResponse,
    ): Promise<boolean> => {
        lastSeq = stream.last_seq;
        stream.events.forEach((event) => callbacks.onEvent?.(event));

        if (!stream.finished) {
            return false;
        }

        await finishWithAuthoritative({
            status: stream.status,
            content: stream.content,
            finish_reason: stream.finish_reason,
            error_code: stream.error_code,
            source: 'poll',
        });

        return true;
    };

    const pollUntilFinished = async (
        firstTick?: AssistantStreamResponse,
        firstRetryAfterSeconds: number | null = null,
    ): Promise<void> => {
        const startedAt = Date.now();

        if (firstTick !== undefined) {
            if (await handlePollTick(firstTick)) {
                return;
            }

            await sleep(
                computeAssistantPollDelayMs(
                    Date.now() - startedAt,
                    firstRetryAfterSeconds,
                ),
                signal,
            );
        }

        while (!signal.aborted) {
            const { stream, retryAfterSeconds } = await pollAssistantStream(
                messageUlid,
                lastSeq,
                signal,
            );

            if (await handlePollTick(stream)) {
                return;
            }

            await sleep(
                computeAssistantPollDelayMs(
                    Date.now() - startedAt,
                    retryAfterSeconds,
                ),
                signal,
            );
        }
    };

    while (!signal.aborted) {
        const headers = buildHeaders();
        headers.set('Accept', 'text/event-stream');
        if (lastSeq > 0) {
            headers.set('Last-Event-ID', String(lastSeq));
        }

        const params = new URLSearchParams({ after: String(lastSeq) });
        const path = `/api/assistant/messages/${encodeURIComponent(messageUlid)}/stream?${params.toString()}`;

        let response: Response;
        try {
            response = await fetch(`${API_BASE_URL}${path}`, {
                method: 'GET',
                headers,
                signal,
            });
        } catch {
            if (signal.aborted) {
                return;
            }
            await pollUntilFinished();
            return;
        }

        if (response.status === 406) {
            await response.body?.cancel().catch(() => undefined);
            await pollUntilFinished();
            return;
        }

        if (!response.ok) {
            throw await toApiError(response);
        }

        const contentType = response.headers.get('Content-Type') ?? '';
        if (contentType.includes('application/json')) {
            const tick = (await response.json()) as AssistantStreamResponse;
            await pollUntilFinished(
                tick,
                parseRetryAfter(response.headers.get('Retry-After')),
            );
            return;
        }

        if (!contentType.includes('text/event-stream') || !response.body) {
            await response.body?.cancel().catch(() => undefined);
            await pollUntilFinished();
            return;
        }

        const outcome = await readSseBody(response.body, signal, (frame) => {
            if (frame.id !== null) {
                lastSeq = Math.max(lastSeq, frame.id);
            }

            if (frame.event === 'reconnect') {
                const resume = parseJsonRecord(frame.data);
                if (typeof resume?.last_seq === 'number') {
                    lastSeq = Math.max(lastSeq, resume.last_seq);
                }
                return 'reconnect';
            }

            if (frame.event === 'done') {
                return 'done';
            }

            if (frame.data === '') {
                return 'continue';
            }

            const payload = parseJsonRecord(frame.data);
            if (payload === null) {
                return 'continue';
            }

            const seq =
                typeof payload.seq === 'number' ? payload.seq : frame.id;
            if (typeof seq === 'number') {
                lastSeq = Math.max(lastSeq, seq);
            }

            callbacks.onEvent?.({
                seq: seq ?? lastSeq,
                type: frame.event as AssistantStreamEventType,
                data: payload,
            });

            return 'continue';
        });

        if (signal.aborted) {
            return;
        }

        if (outcome.kind === 'done') {
            await finishWithAuthoritative({
                status: outcome.status,
                content: outcome.content,
                finish_reason: outcome.finish_reason,
                error_code: outcome.error_code,
                source: 'sse',
            });
            return;
        }

        reconnects += 1;
        if (reconnects > SSE_MAX_RECONNECTS) {
            await pollUntilFinished();
            return;
        }

        await sleep(SSE_RECONNECT_BASE_MS * reconnects, signal);
    }
}

interface SseBodyOutcome {
    kind: 'done' | 'reconnect' | 'ended';
    status: AssistantMessageStatus;
    content: string | null;
    finish_reason: string | null;
    error_code: string | null;
}

async function readSseBody(
    body: ReadableStream<Uint8Array>,
    signal: AbortSignal,
    onFrame: (frame: {
        id: number | null;
        event: string;
        data: string;
    }) => 'continue' | 'done' | 'reconnect',
): Promise<SseBodyOutcome> {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    const outcome: SseBodyOutcome = {
        kind: 'ended',
        status: 'running',
        content: null,
        finish_reason: null,
        error_code: null,
    };

    const abortHandler = () => {
        void reader.cancel().catch(() => undefined);
    };
    signal.addEventListener('abort', abortHandler, { once: true });

    const drainFrames = async (): Promise<SseBodyOutcome | null> => {
        let boundary = buffer.indexOf('\n\n');

        while (boundary !== -1) {
            const raw = buffer.slice(0, boundary);
            buffer = buffer.slice(boundary + 2);
            boundary = buffer.indexOf('\n\n');

            const frame = parseSseFrame(raw);
            const verdict = onFrame(frame);

            if (frame.event === 'done') {
                const payload = parseJsonRecord(frame.data);
                outcome.status = (payload?.status ??
                    'done') as AssistantMessageStatus;
                outcome.content = asStringOrNull(payload?.content);
                outcome.finish_reason = asStringOrNull(payload?.finish_reason);
                outcome.error_code = asStringOrNull(payload?.error_code);
            }

            if (verdict === 'done' || verdict === 'reconnect') {
                outcome.kind = verdict;
                await reader.cancel().catch(() => undefined);
                return outcome;
            }
        }

        return null;
    };

    try {
        while (true) {
            const { done, value } = await reader.read();

            if (done) {
                buffer += decoder.decode().replace(/\r\n/g, '\n');
                if (buffer.trim() !== '') {
                    buffer += '\n\n';
                    const early = await drainFrames();
                    if (early !== null) {
                        return early;
                    }
                }
                break;
            }

            buffer = (buffer + decoder.decode(value, { stream: true })).replace(
                /\r\n/g,
                '\n',
            );

            const early = await drainFrames();
            if (early !== null) {
                return early;
            }
        }
    } catch (caught) {
        if (signal.aborted) {
            throw caught;
        }
    } finally {
        signal.removeEventListener('abort', abortHandler);
    }

    return outcome;
}

export function cancelAssistantMessage(
    messageUlid: string,
    signal?: AbortSignal,
): Promise<AssistantCancelResponse> {
    return request<AssistantCancelResponse>(
        `/api/assistant/messages/${encodeURIComponent(messageUlid)}/cancel`,
        { method: 'POST', json: {}, signal },
    );
}

export function submitAssistantFeedback(
    messageUlid: string,
    rating: AssistantFeedbackRating,
    comment?: string | null,
    signal?: AbortSignal,
): Promise<AssistantFeedbackResponse> {
    return request<AssistantFeedbackResponse>(
        `/api/assistant/messages/${encodeURIComponent(messageUlid)}/feedback`,
        {
            method: 'POST',
            json: { rating, comment: comment ?? null },
            signal,
        },
    );
}

export function getAssistantAdminUsage(
    days = 30,
    signal?: AbortSignal,
): Promise<AssistantAdminUsageResponse> {
    const params = new URLSearchParams({ days: String(days) });

    return request<AssistantAdminUsageResponse>(
        `/api/assistant/admin/usage?${params.toString()}`,
        { method: 'GET', signal },
    );
}
