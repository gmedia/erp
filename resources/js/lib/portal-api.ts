import { getStoredLocale } from '@/lib/locale-storage';
import {
    clearPortalSession,
    getPortalToken,
    PORTAL_SESSION_EXPIRED_EVENT,
} from '@/lib/portal-session';
import baseAxios, { type AxiosInstance } from 'axios';

/**
 * Klien HTTP portal eksternal (T5B-PR5, #1296).
 *
 * Hanya mengirim token portal (`portal_api_token`), tidak pernah token staf internal.
 * Respons 401 menghapus sesi portal dan memancarkan `portal-session-expired` agar
 * workspace langsung kembali ke halaman login.
 */

const baseURL = import.meta.env.VITE_API_BASE_URL ?? '';

export const portalApi: AxiosInstance = baseAxios.create({
    baseURL,
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
});

portalApi.interceptors.request.use((config) => {
    const token = getPortalToken();

    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }

    config.headers['X-Locale'] = getStoredLocale();

    return config;
});

portalApi.interceptors.response.use(
    (response) => response,
    (error) => {
        if (error.response?.status === 401) {
            clearPortalSession();

            if (typeof window !== 'undefined') {
                window.dispatchEvent(new Event(PORTAL_SESSION_EXPIRED_EVENT));
            }
        }

        return Promise.reject(error);
    },
);

export default portalApi;
