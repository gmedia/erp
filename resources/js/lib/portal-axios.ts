import { getStoredLocale } from '@/lib/locale-storage';
import {
    clearPortalSession,
    getPortalToken,
    PORTAL_SESSION_EXPIRED_EVENT,
} from '@/lib/portal-token-storage';
import baseAxios from 'axios';

/**
 * Instance axios khusus portal eksternal (T5B-PR3, #1294).
 *
 * Sengaja terpisah dari `lib/axios.ts` internal:
 * - hanya mengirim token portal (`portal_api_token`), tidak pernah token staf (`api_token`),
 * - tidak mengirim header `X-Company-Id` internal (perusahaan dikunci oleh token portal),
 * - respons 401 mencabut sesi portal lokal agar guard mengarahkan ulang ke `/portal/login`.
 */
const portalAxios = baseAxios.create({
    baseURL: import.meta.env.VITE_API_BASE_URL ?? '',
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

portalAxios.interceptors.request.use((config) => {
    const token = getPortalToken();
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    config.headers['X-Locale'] = getStoredLocale();

    return config;
});

portalAxios.interceptors.response.use(
    (response) => response,
    (error) => {
        const url = String(error?.config?.url ?? '');

        if (
            error?.response?.status === 401 &&
            !url.endsWith('/api/portal/v1/auth/login')
        ) {
            clearPortalSession();

            if (globalThis.window !== undefined) {
                globalThis.window.dispatchEvent(
                    new Event(PORTAL_SESSION_EXPIRED_EVENT),
                );
            }
        }

        return Promise.reject(error);
    },
);

export default portalAxios;
