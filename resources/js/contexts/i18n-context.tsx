'use client';

import { useAuth } from '@/contexts/auth-context';
import { getStoredLocale, setStoredLocale } from '@/lib/locale-storage';
import { type Translations } from '@/types/i18n';
import { registerErrorTranslator } from '@/utils/errorHandling';
import {
    createContext,
    ReactNode,
    useCallback,
    useContext,
    useEffect,
    useMemo,
} from 'react';

// Shared page props interface

// i18n context value interface
interface I18nContextValue {
    locale: string;
    availableLocales: string[];
    translations: Translations;
    setLocale: (locale: string) => void;
    t: (key: string, params?: Record<string, string>) => string;
}

// Create context with default values
const I18nContext = createContext<I18nContextValue | null>(null);

// Default fallback translations (English)
const defaultTranslations: Translations = {
    common: {
        save: 'Save',
        cancel: 'Cancel',
        delete: 'Delete',
        edit: 'Edit',
        add: 'Add',
        create: 'Create',
        update: 'Update',
        submit: 'Submit',
        view: 'View',
        close: 'Close',
        loading: 'Loading...',
        saving: 'Saving...',
        deleting: 'Deleting...',
        search: 'Search',
        actions: 'Actions',
        export: 'Export',
        reset_filters: 'Reset Filters',
        no_results: 'No results found',
        confirm: 'Confirm',
        success: 'Success',
        error: 'Error',
        warning: 'Warning',
        fill_details: 'Please fill in the details below.',
        view_details: 'Here are the details for this item.',
    },
    stockTransfer: {
        qty_received_label: 'Qty Received',
        qty_received_placeholder: 'Empty = received in full',
    },
    nav: {
        platform: 'Platform',
        dashboard: 'Dashboard',
        employees: 'Employees',
        positions: 'Positions',
        departments: 'Departments',
        repository: 'Repository',
        documentation: 'Documentation',
        settings: 'Settings',
        logout: 'Log Out',
        profile: 'Profile',
    },
    auth: {
        login: 'Log in',
        login_title: 'Log in to your account',
        login_description: 'Enter your email and password below to log in',
        email: 'Email address',
        password: 'Password',
        remember_me: 'Remember me',
        forgot_password: 'Forgot password?',
        session_check_failed:
            "We couldn't verify your session. Please try again.",
        retry: 'Retry',
    },
    employees: {
        title: 'Employees',
        add: 'Add Employee',
        edit: 'Edit Employee',
        view: 'View Employee',
        search_placeholder: 'Search employees...',
        delete_confirm:
            "This action cannot be undone. This will permanently delete {name}'s employee record.",
        columns: {
            name: 'Name',
            email: 'Email',
            department: 'Department',
            position: 'Position',
            hire_date: 'Hire Date',
            created_at: 'Created At',
            updated_at: 'Updated At',
        },
    },
    my_approvals: {
        request_number: 'No. {id}',
        load_failed: 'Failed to load approvals. Please refresh and try again.',
        delegated_badge: 'Delegated',
        delegated_count: '{count} delegated',
        delegated_tooltip: 'Pending steps you can act on as a delegate',
    },
    posted_document: {
        title: 'Posted document',
        values_locked:
            'This document is already posted. Its items and amounts are locked; use cancel or void instead.',
    },
    users: {
        title: 'Users',
        description: 'Manage user accounts linked to employees.',
        add: 'Add User',
        edit_user: 'Edit User',
        dialog_description:
            'Select an employee, then set the account name, email, and password.',
        search_placeholder: 'Search users...',
        loading: 'Loading users...',
        empty_title: 'No users found',
        empty_description:
            'Create a user account for an employee to get started.',
        no_employee: 'No linked employee',
        edit_requires_employee:
            'Link an employee to this user before editing it.',
        status_linked: 'Linked',
        status_unlinked: 'Unlinked',
        columns: {
            name: 'Name',
            email: 'Email',
            employee: 'Employee',
            status: 'Status',
        },
    },
    departments: {
        title: 'Departments',
        add: 'Add Department',
        edit: 'Edit Department',
        view: 'View Department',
        search_placeholder: 'Search departments...',
        delete_confirm:
            "This action cannot be undone. This will permanently delete {name}'s department record.",
        columns: {
            name: 'Name',
            created_at: 'Created At',
            updated_at: 'Updated At',
        },
    },
    positions: {
        title: 'Positions',
        add: 'Add Position',
        edit: 'Edit Position',
        view: 'View Position',
        search_placeholder: 'Search positions...',
        delete_confirm:
            "This action cannot be undone. This will permanently delete {name}'s position record.",
        columns: {
            name: 'Name',
            created_at: 'Created At',
            updated_at: 'Updated At',
        },
    },
    form: {
        name: 'Name',
        name_placeholder: 'Enter name',
        email: 'Email',
        email_placeholder: 'Enter email',
        required: 'This field is required',
    },
    dialog: {
        are_you_sure: 'Are you sure?',
        delete_title: 'Delete Confirmation',
    },
    pagination: {
        previous: 'Previous',
        next: 'Next',
        page: 'Page',
        of: 'of',
        rows_per_page: 'Rows per page',
        showing: 'Showing',
        to: 'to',
        entries: 'entries',
    },
    table: {
        no_data: 'No data available',
        select_all: 'Select all',
        selected: 'selected',
    },
    language: {
        switch: 'Language',
        en: 'English',
        id: 'Indonesian',
    },
    reports: {
        sections: {
            operating_header: 'Cash Flows from Operating Activities',
            net_income_source: 'Net Income',
            depreciation_addback: 'Depreciation',
            working_capital_changes: 'Changes in Working Capital',
            operating_cash_flow: 'Net Cash from Operating Activities',
            investing_header: 'Cash Flows from Investing Activities',
            fixed_asset_activity: 'Fixed Asset Activity',
            investing_cash_flow: 'Net Cash from Investing Activities',
            financing_header: 'Cash Flows from Financing Activities',
            long_term_debt_activity: 'Long-term Borrowings',
            equity_activity: 'Paid-in Capital',
            financing_cash_flow: 'Net Cash from Financing Activities',
            net_change: 'Net Increase/Decrease in Cash',
        },
        selectFilterTitle: 'Select a filter to show the report',
        selectFilterBudget:
            'Choose a budget in the filters to see the budget variance.',
        selectFilterAccount:
            'Choose an account (and period) in the filters to see the ledger.',
        selectFilterFiscalYear:
            'Choose a fiscal year (and period) to see the detailed trial balance.',
        selectFilterCustomer:
            'Choose a customer in the filters to see the statement.',
        selectFilterDefault: 'Choose the required filters to show {entity}.',
        totalRow: 'Total (all filtered results)',
        asOfDate: 'As of {date}',
    },
    admin: {
        selectLogo: 'Select SVG Logo',
        noFileSelected: 'No file selected',
    },
};

// Provider props - accepts translations as props for flexibility
interface I18nProviderProps {
    readonly children: ReactNode;
    readonly locale?: string;
    readonly availableLocales?: string[];
    readonly translations?: Translations;
}

interface AppI18nProviderProps {
    readonly children: ReactNode;
}

/**
 * Base I18nProvider component that accepts translations as props.
 * Use AppI18nProvider for automatic app integration.
 */
export function I18nProvider({
    children,
    locale = 'en',
    availableLocales = ['en', 'id'],
    translations = defaultTranslations,
}: I18nProviderProps) {
    const setLocale = useCallback((newLocale: string) => {
        setStoredLocale(newLocale);
        globalThis.window.location.reload();
    }, []);

    /**
     * Translation function that supports nested keys (e.g., 'common.save')
     * and parameter interpolation (e.g., '{name}' -> 'John')
     */
    const t = useCallback(
        (key: string, params?: Record<string, string>): string => {
            const keys = key.split('.');
            // eslint-disable-next-line @typescript-eslint/no-explicit-any
            let value: any = translations;

            for (const k of keys) {
                if (value && typeof value === 'object' && k in value) {
                    value = value[k];
                } else {
                    value = undefined;
                    break;
                }
            }

            if (typeof value !== 'string') {
                // Sebagian kunci di lang/*.json disimpan datar (mis.
                // "system_health.backup.none") agar bisa dibaca `__()` Laravel.
                // Frontend tetap harus bisa memakai kunci yang sama.
                const flat = (
                    translations as unknown as Record<string, unknown>
                )[key];

                if (typeof flat !== 'string') {
                    return key;
                }

                value = flat;
            }

            // Interpolate parameters. Frontend keys use `{name}` while Laravel-style
            // JSON keys (e.g. system_health.backup.stale) use `:name`.
            if (params) {
                return Object.entries(params).reduce(
                    (str, [paramKey, paramValue]) => {
                        const replacement = String(paramValue);

                        return str
                            .replaceAll(`{${paramKey}}`, replacement)
                            .replaceAll(`:${paramKey}`, replacement);
                    },
                    value,
                );
            }

            return value;
        },
        [translations],
    );

    useEffect(() => {
        registerErrorTranslator(t);

        return () => registerErrorTranslator(null);
    }, [t]);

    useEffect(() => {
        document.documentElement.lang = locale;
    }, [locale]);

    const contextValue = useMemo<I18nContextValue>(
        () => ({
            locale,
            availableLocales,
            translations,
            setLocale,
            t,
        }),
        [locale, availableLocales, translations, setLocale, t],
    );

    return (
        <I18nContext.Provider value={contextValue}>
            {children}
        </I18nContext.Provider>
    );
}

/**
 * App-aware I18nProvider that reads locale and translations from auth context.
 * Use this at the app level to wrap the entire application.
 */
export function AppI18nProvider({ children }: AppI18nProviderProps) {
    const { locale, translations } = useAuth();

    // We can fetch availableLocales from an environment variable or globally define it
    const availableLocales = ['en', 'id'];

    const hasTranslations =
        translations != null && Object.keys(translations).length > 0;

    return (
        <I18nProvider
            locale={locale || getStoredLocale()}
            availableLocales={availableLocales}
            translations={
                hasTranslations
                    ? (translations as Translations)
                    : defaultTranslations
            }
        >
            {children}
        </I18nProvider>
    );
}

/**
 * Hook to access the translation function.
 * Returns { t, locale, setLocale }
 */
export function useTranslation() {
    const context = useContext(I18nContext);
    if (!context) {
        throw new Error('useTranslation must be used within an I18nProvider');
    }
    return {
        t: context.t,
        locale: context.locale,
        setLocale: context.setLocale,
    };
}

/**
 * Hook to access locale information.
 * Returns { locale, availableLocales, setLocale }
 */
export function useLocale() {
    const context = useContext(I18nContext);
    if (!context) {
        throw new Error('useLocale must be used within an I18nProvider');
    }
    return {
        locale: context.locale,
        availableLocales: context.availableLocales,
        setLocale: context.setLocale,
    };
}

/**
 * Hook to get raw translations object.
 * Useful for accessing the entire translations structure.
 */
export function useOptionalTranslation(): {
    t: (key: string, params?: Record<string, string>) => string;
} {
    const context = useContext(I18nContext);
    const t = useCallback(
        (key: string, params?: Record<string, string>) =>
            context ? context.t(key, params) : key,
        [context],
    );
    return useMemo(() => ({ t }), [t]);
}

export function useTranslations(): Translations {
    const context = useContext(I18nContext);
    if (!context) {
        throw new Error('useTranslations must be used within an I18nProvider');
    }
    return context.translations;
}
