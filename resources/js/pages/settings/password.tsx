import axios from '@/lib/axios';
import { isAxiosError } from 'axios';
import { useRef, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { type BreadcrumbItem } from '@/types';

import { Input } from '@/components/ui/input';
import { translateOr, useToastTranslator } from '@/utils/i18nFallback';

export default function Password() {
    const { t } = useTranslation();
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const tToast = useToastTranslator('settings_toast');
    const { user, refreshAuth } = useAuth();

    const tp = (key: string, fallback: string): string =>
        translateOr(t, `settings.password.${key}`, fallback);
    const title = tp('title', 'Password settings');

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title,
            href: '/settings/password',
        },
    ];

    // Social-login accounts start without a password. If one was set meanwhile (e.g. in another
    // tab), the server asks for it: show the field so its error has a place.
    const showCurrentPassword =
        user?.has_password !== false || Boolean(errors.current_password);

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        const formData = new FormData(e.currentTarget);
        const data = Object.fromEntries(formData.entries());

        try {
            await axios.put('/api/password', data);
            setRecentlySuccessful(true);

            // Clear passwords
            if (currentPasswordInput.current)
                currentPasswordInput.current.value = '';
            if (passwordInput.current) passwordInput.current.value = '';
            const confirmInput = document.getElementById(
                'password_confirmation',
            ) as HTMLInputElement;
            if (confirmInput) confirmInput.value = '';

            toast.success(
                tToast('password_updated', 'Password updated successfully'),
            );

            // After a first password, has_password flips and the current-password field appears.
            await refreshAuth();

            setTimeout(() => setRecentlySuccessful(false), 2000);
        } catch (error: unknown) {
            if (isAxiosError(error) && error.response?.status === 422) {
                // Server messages are already localized from the X-Locale header.
                const returnedErrors: Record<string, unknown> =
                    error.response.data.errors || {};
                const formattedErrors: Record<string, string> = {};
                Object.keys(returnedErrors).forEach((key) => {
                    const value = returnedErrors[key];
                    const message = Array.isArray(value) ? value[0] : value;
                    if (typeof message === 'string' && message !== '') {
                        formattedErrors[key] = message;
                    }
                });
                setErrors(formattedErrors);

                if (formattedErrors.password) {
                    passwordInput.current?.focus();
                } else if (formattedErrors.current_password) {
                    currentPasswordInput.current?.focus();
                }
            } else {
                toast.error(
                    tToast(
                        'password_update_failed',
                        'An error occurred. Please try again later.',
                    ),
                );
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>
                    {`${title} - ${import.meta.env.VITE_APP_NAME || 'ERP'}`}
                </title>
            </Helmet>

            <SettingsLayout>
                <SettingsSection
                    title={tp('update_title', 'Update password')}
                    description={tp(
                        'update_description',
                        'Ensure your account is using a long, random password to stay secure',
                    )}
                    actions={
                        <SettingsSaveButton
                            formId="password-form"
                            processing={processing}
                            recentlySuccessful={recentlySuccessful}
                            dataTest="update-password-button"
                            label={tp('save', 'Save password')}
                        />
                    }
                >
                    <form id="password-form" onSubmit={handleSubmit}>
                        {showCurrentPassword && (
                            <SettingsRow
                                label={tp('current_label', 'Current password')}
                                htmlFor="current_password"
                                description={tp(
                                    'current_description',
                                    'Confirm it is you before changing the password.',
                                )}
                                error={errors.current_password}
                            >
                                <Input
                                    id="current_password"
                                    ref={currentPasswordInput}
                                    name="current_password"
                                    type="password"
                                    autoComplete="current-password"
                                    placeholder={tp(
                                        'current_label',
                                        'Current password',
                                    )}
                                    required
                                />
                            </SettingsRow>
                        )}

                        <SettingsRow
                            label={tp('new_label', 'New password')}
                            htmlFor="password"
                            description={tp(
                                'new_description',
                                'Use a long, unique password.',
                            )}
                            error={errors.password}
                        >
                            <Input
                                id="password"
                                ref={passwordInput}
                                name="password"
                                type="password"
                                autoComplete="new-password"
                                placeholder={tp('new_label', 'New password')}
                                required
                            />
                        </SettingsRow>

                        <SettingsRow
                            label={tp('confirm_label', 'Confirm password')}
                            htmlFor="password_confirmation"
                            description={tp(
                                'confirm_description',
                                'Type the new password again.',
                            )}
                            error={errors.password_confirmation}
                        >
                            <Input
                                id="password_confirmation"
                                name="password_confirmation"
                                type="password"
                                autoComplete="new-password"
                                placeholder={tp(
                                    'confirm_label',
                                    'Confirm password',
                                )}
                                required
                            />
                        </SettingsRow>
                    </form>
                </SettingsSection>
            </SettingsLayout>
        </AppLayout>
    );
}
