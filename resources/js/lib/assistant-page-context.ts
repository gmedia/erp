/**
 * Konteks halaman untuk Asisten AI (issue #2177): dikirim sebagai `page_context`
 * dan dibawa event pembuka drawer asisten.
 *
 * Modul ini sengaja murni (tanpa React, `assistant-api`, atau `import.meta.env`)
 * agar bisa diuji langsung di Node. Hanya kunci yang dikenal dan bernilai valid
 * yang lolos, sehingga query string atau teks bebas tidak ikut terkirim.
 */
export interface AssistantPageContext {
    route?: string;
    guide_slug?: string;
    guide_section?: string;
    locale?: string;
    entity_ulid?: string;
}

export interface AssistantDrawerOpenDetail {
    prompt: string;
    pageContext: AssistantPageContext;
}

/** Event `window` yang meminta drawer asisten di header terbuka. */
export const ASSISTANT_DRAWER_OPEN_EVENT = 'erp:assistant-drawer-open';

const MAX_PROMPT_LENGTH = 4000;
const MAX_ROUTE_LENGTH = 120;
const ROUTE_PATTERN = /^\/(?!\/)[a-zA-Z0-9/_-]+$/;
const GUIDE_KEY_PATTERN = /^[a-z0-9-]{1,80}$/;
const ULID_PATTERN = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

function asRecord(value: unknown): Record<string, unknown> {
    return typeof value === 'object' && value !== null
        ? (value as Record<string, unknown>)
        : {};
}

function stripQueryAndHash(path: string): string {
    return path.split(/[?#]/, 1)[0] ?? '';
}

function matching(value: unknown, pattern: RegExp): string | undefined {
    return typeof value === 'string' && pattern.test(value) ? value : undefined;
}

function sanitizeRoute(value: unknown): string | undefined {
    if (typeof value !== 'string') {
        return undefined;
    }

    const path = stripQueryAndHash(value);

    return path.length <= MAX_ROUTE_LENGTH
        ? matching(path, ROUTE_PATTERN)
        : undefined;
}

function sanitizeLocale(value: unknown): string | undefined {
    if (typeof value !== 'string') {
        return undefined;
    }

    const language = value.split('-', 1)[0]?.toLowerCase();

    return language === 'id' || language === 'en' ? language : undefined;
}

export function sanitizeAssistantPageContext(
    input: unknown,
): AssistantPageContext {
    const source = asRecord(input);
    const candidates: Record<keyof AssistantPageContext, string | undefined> = {
        route: sanitizeRoute(source.route),
        guide_slug: matching(source.guide_slug, GUIDE_KEY_PATTERN),
        guide_section: matching(source.guide_section, GUIDE_KEY_PATTERN),
        locale: sanitizeLocale(source.locale),
        entity_ulid: matching(source.entity_ulid, ULID_PATTERN),
    };

    return Object.fromEntries(
        Object.entries(candidates).filter(([, value]) => value !== undefined),
    );
}

/** ULID publik di segmen terakhir path; id numerik tidak pernah ikut. */
export function extractEntityUlidFromPath(
    pathname: string,
): string | undefined {
    const segments = stripQueryAndHash(pathname).split('/').filter(Boolean);

    return matching(segments.at(-1), ULID_PATTERN);
}

export function buildPageHelpAssistantContext({
    pathname,
    slug,
    section,
    locale,
}: {
    pathname: string;
    slug?: string | null;
    section?: string | null;
    locale?: string;
}): AssistantPageContext {
    return sanitizeAssistantPageContext({
        route: pathname,
        guide_slug: slug,
        guide_section: section,
        locale,
        entity_ulid: extractEntityUlidFromPath(pathname),
    });
}

/** Validasi payload event: datang dari `window`, jadi tidak dipercaya. */
export function buildAssistantDrawerOpenDetail(
    input: unknown,
): AssistantDrawerOpenDetail | null {
    const source = asRecord(input);
    const prompt =
        typeof source.prompt === 'string' ? source.prompt.trim() : '';

    if (prompt === '' || prompt.length > MAX_PROMPT_LENGTH) {
        return null;
    }

    return {
        prompt,
        pageContext: sanitizeAssistantPageContext(source.pageContext),
    };
}

export function requestAssistantDrawerOpen(
    detail: AssistantDrawerOpenDetail,
): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.dispatchEvent(
        new CustomEvent<AssistantDrawerOpenDetail>(
            ASSISTANT_DRAWER_OPEN_EVENT,
            { detail },
        ),
    );
}
