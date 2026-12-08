import { getActiveCompanyId } from '@/lib/active-company';
import { getStoredLocale } from '@/lib/locale-storage';
import { clearToken, getToken } from '@/lib/token-storage';
import baseAxios from 'axios';

const baseURL = import.meta.env.VITE_API_BASE_URL ?? '';

const axios = baseAxios.create({
    baseURL,
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

const COMPANY_HEADER = 'X-Company-Id';
/** Endpoint autentikasi: tidak boleh terikat entitas aktif (ID basi akan memicu 403). */
const AUTH_PATHS = new Set(['/api/me', '/api/logout']);
/** Master perusahaan bersifat lintas-entitas (tidak bergantung pada entitas aktif). */
const COMPANY_MASTER_PATH = '/api/companies';

function requestPathname(config: { url?: string; baseURL?: string }): string {
    try {
        const origin =
            typeof window === 'undefined'
                ? 'http://localhost'
                : window.location.origin;
        const base = config.baseURL
            ? new URL(config.baseURL, origin).toString()
            : origin;

        return new URL(config.url ?? '', base).pathname.replace(/\/+$/, '');
    } catch {
        return '';
    }
}

function hasHeader(headers: unknown, name: string): boolean {
    const candidate = headers as {
        has?: (key: string) => boolean;
    } & Record<string, unknown>;

    return typeof candidate.has === 'function'
        ? candidate.has(name)
        : name in candidate;
}

function shouldSkipCompanyHeader(pathname: string): boolean {
    return (
        AUTH_PATHS.has(pathname) ||
        pathname === COMPANY_MASTER_PATH ||
        pathname.startsWith(`${COMPANY_MASTER_PATH}/`)
    );
}

axios.interceptors.request.use((config) => {
    const token = getToken();
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    config.headers['X-Locale'] = getStoredLocale();
    const activeCompanyId = getActiveCompanyId();
    if (
        token &&
        activeCompanyId &&
        !hasHeader(config.headers, COMPANY_HEADER) &&
        !shouldSkipCompanyHeader(requestPathname(config))
    ) {
        if (typeof config.headers.set === 'function') {
            config.headers.set(COMPANY_HEADER, activeCompanyId);
        } else {
            config.headers[COMPANY_HEADER] = activeCompanyId;
        }
    }
    return config;
});

axios.interceptors.response.use(
    (response) => response,
    (error) => {
        if (error.response?.status === 401) {
            // Clear stale token; ProtectedRoute will handle the redirect
            clearToken();
        }
        return Promise.reject(error);
    },
);

export default axios;
