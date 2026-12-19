import { fetchWithAuthRetry } from '@/lib/auth-refresh';
import axiosInstance from '@/lib/axios';
import { getCachedTranslations, setCachedTranslations } from '@/lib/i18n-cache';
import {
    bindOfflineNamespace,
    unbindOfflineNamespace,
} from '@/lib/offline/session';
import {
    applyThemePreset,
    DEFAULT_THEME_PRESET,
    normalizeThemePreset,
    type ThemePreset,
} from '@/lib/theme-presets';
import {
    clearToken,
    getToken,
    initTokenStorage,
    setToken,
} from '@/lib/token-storage';
import { type Translations } from '@/types/i18n';
import { type Permission } from '@/types/permission';
import { type User } from '@/types/user';
import {
    getRegionalDateFormatSettings,
    setRegionalDateFormatSettings,
    type RegionalDateFormatSettings,
} from '@/utils/date-format';
import {
    getRegionalNumberFormatSettings,
    setRegionalNumberFormatSettings,
    type RegionalNumberFormatSettings,
} from '@/utils/number-format';
import React, {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';

interface Employee {
    id: number;
    name: string;
    branch_id?: number | null;
    current_employment?: {
        id: number;
        employee_id: number;
        branch_id: number | null;
    } | null;
    permissions?: Permission[];
    email?: string;
}

interface MenuItem {
    id: number;
    parent_id: number | null;
    name: string;
    display_name: string;
    url: string | null;
    icon: string;
    order: number;
    children?: MenuItem[];
}

interface AuthMeResponse {
    user: User;
    employee: Employee | null;
    menus?: MenuItem[];
    companyName: string;
    companyLogoUrl: string | null;
    themePreset?: string;
    translations?: Translations | Record<string, never>;
    translations_version?: string;
    locale?: string;
    pendingApprovalsCount?: number;
    contextualHelpEnabled?: boolean;
    regionalSettings?: Partial<
        RegionalNumberFormatSettings & RegionalDateFormatSettings
    >;
}

type RegionalSettings = RegionalNumberFormatSettings &
    RegionalDateFormatSettings;

interface AuthContextType {
    user: User | null;
    employee: Employee | null;
    menus: MenuItem[];
    companyName: string;
    companyLogoUrl: string | null;
    themePreset: ThemePreset;
    translations: Translations | Record<string, never>;
    locale: string;
    regionalSettings: RegionalSettings;
    pendingApprovalsCount: number;
    contextualHelpEnabled: boolean;
    isLoading: boolean;
    authError: boolean;
    login: (
        token: string,
        userData: { user: User; employee: Employee },
    ) => void;
    logout: () => Promise<void>;
    refreshAuth: () => Promise<void>;
}

const defaultRegionalSettings: RegionalSettings = {
    ...getRegionalNumberFormatSettings(),
    ...getRegionalDateFormatSettings(),
};

const AuthContext = createContext<AuthContextType>({
    user: null,
    employee: null,
    menus: [],
    companyName: 'Laravel',
    companyLogoUrl: null,
    themePreset: DEFAULT_THEME_PRESET,
    translations: {},
    locale: 'en',
    regionalSettings: defaultRegionalSettings,
    pendingApprovalsCount: 0,
    contextualHelpEnabled: true,
    isLoading: true,
    authError: false,
    login: () => {},
    logout: async () => {},
    refreshAuth: async () => {},
});

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({
    children,
}) => {
    const [user, setUser] = useState<User | null>(null);
    const userRef = useRef<User | null>(null);
    const updateUser = useCallback((nextUser: User | null) => {
        userRef.current = nextUser;
        setUser(nextUser);
    }, []);
    const [employee, setEmployee] = useState<Employee | null>(null);
    const [menus, setMenus] = useState<MenuItem[]>([]);
    const [companyName, setCompanyName] = useState<string>('Laravel');
    const [companyLogoUrl, setCompanyLogoUrl] = useState<string | null>(null);
    const [themePreset, setThemePreset] =
        useState<ThemePreset>(DEFAULT_THEME_PRESET);
    const [translations, setTranslations] = useState<
        Translations | Record<string, never>
    >({});
    const [locale, setLocale] = useState<string>('en');
    const [regionalSettings, setRegionalSettings] = useState<RegionalSettings>(
        defaultRegionalSettings,
    );
    const [pendingApprovalsCount, setPendingApprovalsCount] =
        useState<number>(0);
    const [contextualHelpEnabled, setContextualHelpEnabled] =
        useState<boolean>(true);
    const [isLoading, setIsLoading] = useState<boolean>(true);
    const [authError, setAuthError] = useState<boolean>(false);
    const refreshInFlightRef = useRef<{
        token: string | null;
        promise: Promise<void>;
    } | null>(null);
    const refreshRunIdRef = useRef(0);

    const refreshAuth = useCallback(async () => {
        await initTokenStorage();
        const token = getToken();
        const existing = refreshInFlightRef.current;

        if (existing && existing.token === token) {
            return existing.promise;
        }

        const runId = ++refreshRunIdRef.current;
        const isCurrent = () => refreshRunIdRef.current === runId;

        const run = (async () => {
            if (!token) {
                setAuthError(false);

                try {
                    const { data } = await axiosInstance.get<{
                        locale: string;
                        version?: string;
                        translations_version?: string;
                        translations: Translations;
                    }>('/api/locale/translations');
                    if (!isCurrent()) return;
                    const resolvedLocale = data.locale || 'en';
                    const resolvedVersion =
                        data.translations_version || data.version || '';
                    if (resolvedVersion && data.translations) {
                        setCachedTranslations(
                            resolvedLocale,
                            resolvedVersion,
                            data.translations,
                        );
                    }
                    setTranslations(data.translations || {});
                    setLocale(resolvedLocale);
                } catch {
                    if (!isCurrent()) return;
                    setTranslations({});
                    setLocale('en');
                }

                try {
                    const { data } = await axiosInstance.get<{
                        companyName?: string;
                        companyLogoUrl?: string | null;
                        themePreset?: string;
                    }>('/api/app-config');
                    if (!isCurrent()) return;
                    if (data.companyName) setCompanyName(data.companyName);
                    setCompanyLogoUrl(data.companyLogoUrl ?? null);
                    setThemePreset(normalizeThemePreset(data.themePreset));
                } catch {
                    if (!isCurrent()) return;
                    setThemePreset(DEFAULT_THEME_PRESET);
                }

                if (!isCurrent()) return;
                setIsLoading(false);
                return;
            }

            // Background refresh (e.g. after saving profile/admin settings) must
            // keep the current page mounted; only show the global loader when no
            // user is loaded yet.
            if (userRef.current === null) {
                setIsLoading(true);
            }
            setAuthError(false);

            const outcome = await fetchWithAuthRetry(
                () =>
                    axiosInstance
                        .get<AuthMeResponse>('/api/me', {
                            headers: { 'X-Include-Translations': '0' },
                        })
                        .then((response) => response.data),
                {
                    shouldStop: () => !isCurrent(),
                    onRetry: ({ attempt, delayMs, error }) => {
                        console.warn(
                            `Auth refresh failed (attempt ${attempt}), retrying in ${delayMs}ms`,
                            error,
                        );
                    },
                },
            );

            if (!isCurrent()) return;

            if (outcome.status === 'success') {
                const data = outcome.data;
                const nextLocale = data.locale || 'en';
                const nextVersion =
                    typeof data.translations_version === 'string'
                        ? data.translations_version.trim()
                        : '';
                let resolvedTranslations:
                    Translations | Record<string, never> | null = null;

                if (data.translations !== undefined) {
                    resolvedTranslations = data.translations || {};
                    if (nextVersion !== '') {
                        setCachedTranslations(
                            nextLocale,
                            nextVersion,
                            resolvedTranslations as Translations,
                        );
                    }
                } else if (nextVersion !== '') {
                    const cached = getCachedTranslations(
                        nextLocale,
                        nextVersion,
                    );

                    if (cached !== null) {
                        resolvedTranslations = cached;
                    } else {
                        try {
                            const response = await axiosInstance.get<{
                                locale?: string;
                                version?: string;
                                translations_version?: string;
                                translations?: Translations;
                            }>('/api/locale/translations', {
                                headers: { 'X-Locale': nextLocale },
                            });
                            if (!isCurrent()) return;
                            const fetchedTranslations = (response.data
                                .translations || {}) as Translations;
                            const fetchedLocale =
                                response.data.locale || nextLocale;
                            const fetchedVersion =
                                response.data.translations_version ||
                                response.data.version ||
                                nextVersion;
                            if (fetchedVersion !== '') {
                                setCachedTranslations(
                                    fetchedLocale,
                                    fetchedVersion,
                                    fetchedTranslations,
                                );
                            }
                            resolvedTranslations = fetchedTranslations;
                        } catch (error) {
                            if (!isCurrent()) return;
                            console.warn(
                                'Failed to load translations after auth refresh',
                                error,
                            );
                            resolvedTranslations = null;
                        }
                    }
                } else {
                    // Minimal responses (e.g. E2E mocks) omit translations
                    // and their version; keep the shell renderable.
                    resolvedTranslations = {};
                }

                if (!isCurrent()) return;

                const syncedRegionalNumberSettings =
                    setRegionalNumberFormatSettings(
                        data.regionalSettings ?? {},
                    );
                const syncedRegionalDateSettings =
                    setRegionalDateFormatSettings(data.regionalSettings ?? {});
                const syncedRegionalSettings: RegionalSettings = {
                    ...syncedRegionalNumberSettings,
                    ...syncedRegionalDateSettings,
                };

                updateUser(data.user);
                bindOfflineNamespace({
                    company: data.companyName,
                    userId: data.user.id,
                });
                setEmployee(data.employee);
                setMenus(data.menus || []);
                setCompanyName(data.companyName);
                setCompanyLogoUrl(data.companyLogoUrl);
                setThemePreset(normalizeThemePreset(data.themePreset));
                if (resolvedTranslations !== null) {
                    setTranslations(resolvedTranslations);
                }
                setLocale(nextLocale);
                setRegionalSettings(syncedRegionalSettings);
                setPendingApprovalsCount(data.pendingApprovalsCount || 0);
                setContextualHelpEnabled(data.contextualHelpEnabled ?? true);

                // Make translations available globally if needed by unhandled context cases
                (
                    globalThis as typeof globalThis & {
                        __APP_COMPANY_NAME__?: string;
                    }
                ).__APP_COMPANY_NAME__ = data.companyName;

                setAuthError(false);
                setIsLoading(false);
                return;
            }

            if (outcome.status === 'unauthorized') {
                console.error('Failed to fetch auth state', outcome.error);
                clearToken();
                updateUser(null);
                setAuthError(false);
                void unbindOfflineNamespace().catch(() => undefined);
                setIsLoading(false);
                return;
            }

            // 429/5xx/network (after bounded retries) or other non-401 errors:
            // keep the token and any existing user instead of logging out.
            console.error('Failed to fetch auth state', outcome.error);
            setAuthError(true);
            setIsLoading(false);
        })();

        refreshInFlightRef.current = { token, promise: run };

        try {
            await run;
        } finally {
            if (refreshInFlightRef.current?.promise === run) {
                refreshInFlightRef.current = null;
            }
        }
    }, [updateUser]);

    useEffect(() => {
        void refreshAuth();
    }, [refreshAuth]);

    useEffect(() => {
        applyThemePreset(themePreset);
    }, [themePreset]);

    const login = useCallback(
        (token: string, data: { user: User; employee: Employee }) => {
            setToken(token);
            if (data.user) updateUser(data.user);
            void refreshAuth();
        },
        [refreshAuth, updateUser],
    );

    const logout = useCallback(async () => {
        try {
            await axiosInstance.post('/api/logout');
        } catch (e) {
            console.error(e);
        }
        try {
            await unbindOfflineNamespace();
        } catch (e) {
            console.error(e);
        }
        clearToken();
        updateUser(null);
        globalThis.location.href = '/login';
    }, [updateUser]);

    const authContextValue = useMemo(
        () => ({
            user,
            employee,
            menus,
            companyName,
            companyLogoUrl,
            themePreset,
            translations,
            locale,
            regionalSettings,
            pendingApprovalsCount,
            contextualHelpEnabled,
            isLoading,
            authError,
            login,
            logout,
            refreshAuth,
        }),
        [
            user,
            employee,
            menus,
            companyName,
            companyLogoUrl,
            themePreset,
            regionalSettings,
            translations,
            locale,
            pendingApprovalsCount,
            contextualHelpEnabled,
            isLoading,
            authError,
            login,
            logout,
            refreshAuth,
        ],
    );

    return (
        <AuthContext.Provider value={authContextValue}>
            {children}
        </AuthContext.Provider>
    );
};

export const useAuth = () => useContext(AuthContext);
