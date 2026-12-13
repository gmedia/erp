import axiosInstance from '@/lib/axios';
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
    login: () => {},
    logout: async () => {},
    refreshAuth: async () => {},
});

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({
    children,
}) => {
    const [user, setUser] = useState<User | null>(null);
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

    const refreshAuth = useCallback(async () => {
        await initTokenStorage();
        const token = getToken();
        if (!token) {
            try {
                const { data } = await axiosInstance.get<{
                    locale: string;
                    translations: Translations;
                }>('/api/locale/translations');
                setTranslations(data.translations || {});
                setLocale(data.locale || 'en');
            } catch {
                setTranslations({});
                setLocale('en');
            }

            try {
                const { data } = await axiosInstance.get<{
                    companyName?: string;
                    companyLogoUrl?: string | null;
                    themePreset?: string;
                }>('/api/app-config');
                if (data.companyName) setCompanyName(data.companyName);
                setCompanyLogoUrl(data.companyLogoUrl ?? null);
                setThemePreset(normalizeThemePreset(data.themePreset));
            } catch {
                setThemePreset(DEFAULT_THEME_PRESET);
            }

            setIsLoading(false);
            return;
        }

        try {
            const { data } = await axiosInstance.get<AuthMeResponse>('/api/me');
            const syncedRegionalNumberSettings =
                setRegionalNumberFormatSettings(data.regionalSettings ?? {});
            const syncedRegionalDateSettings = setRegionalDateFormatSettings(
                data.regionalSettings ?? {},
            );
            const syncedRegionalSettings: RegionalSettings = {
                ...syncedRegionalNumberSettings,
                ...syncedRegionalDateSettings,
            };

            setUser(data.user);
            bindOfflineNamespace({
                company: data.companyName,
                userId: data.user.id,
            });
            setEmployee(data.employee);
            setMenus(data.menus || []);
            setCompanyName(data.companyName);
            setCompanyLogoUrl(data.companyLogoUrl);
            setThemePreset(normalizeThemePreset(data.themePreset));
            setTranslations(data.translations || {});
            setLocale(data.locale || 'en');
            setRegionalSettings(syncedRegionalSettings);
            setPendingApprovalsCount(data.pendingApprovalsCount || 0);
            setContextualHelpEnabled(data.contextualHelpEnabled ?? true);

            // Make translations available globally if needed by unhandled context cases
            (
                globalThis as typeof globalThis & {
                    __APP_COMPANY_NAME__?: string;
                }
            ).__APP_COMPANY_NAME__ = data.companyName;
        } catch (error) {
            console.error('Failed to fetch auth state', error);
            clearToken();
            setUser(null);
            void unbindOfflineNamespace().catch(() => undefined);
        } finally {
            setIsLoading(false);
        }
    }, []);

    useEffect(() => {
        void refreshAuth();
    }, [refreshAuth]);

    useEffect(() => {
        applyThemePreset(themePreset);
    }, [themePreset]);

    const login = useCallback(
        (token: string, data: { user: User; employee: Employee }) => {
            setToken(token);
            if (data.user) setUser(data.user);
            void refreshAuth();
        },
        [refreshAuth],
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
        setUser(null);
        globalThis.location.href = '/login';
    }, []);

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
