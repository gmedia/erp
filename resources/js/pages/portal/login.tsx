'use client';

import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import {
    PortalAuthProvider,
    usePortalAuth,
} from '@/contexts/portal-auth-context';
import { usePublicBranding } from '@/hooks/usePortalQueries';
import { resolveApiAssetUrl } from '@/lib/api-assets';
import type { PortalAccount } from '@/types/portal';
import { Building2, LoaderCircle } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useLocation, useNavigate } from 'react-router-dom';

function errorMessageKey(error: unknown): string {
    const code = (
        error as {
            response?: { data?: { error_code?: string } };
        }
    )?.response?.data?.error_code;

    if (code === 'portal.disabled') {
        return 'portal_ui.login.disabled';
    }

    if (code === 'portal.account_inactive') {
        return 'portal_ui.login.inactive';
    }

    return 'portal_ui.login.failed';
}

type PortalLoginLocationState = { portalNotice?: string };

function PortalLoginForm() {
    const { t } = useTranslation();
    const { account, isLoading, login, logout } = usePortalAuth();
    const branding = usePublicBranding();
    const navigate = useNavigate();
    const location = useLocation();
    const [companyCode, setCompanyCode] = useState('');
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [errorKey, setErrorKey] = useState<string | null>(
        () =>
            (location.state as PortalLoginLocationState | null)?.portalNotice ??
            null,
    );
    const [processing, setProcessing] = useState(false);
    const companyName =
        branding.data?.companyName ?? t('portal_ui.brand_fallback');
    const logoUrl = resolveApiAssetUrl(branding.data?.companyLogoUrl);

    const routeAfterLogin = useCallback(
        async (next: PortalAccount): Promise<void> => {
            if (next.portal_type === 'customer') {
                void navigate('/portal/customer', { replace: true });

                return;
            }

            // Portal vendor belum tersedia di build ini: jangan biarkan akun pemasok
            // masuk ke /portal/customer (setiap request akan 403 portal.type_mismatch).
            await logout();
            setErrorKey('portal_ui.login.customer_only');
        },
        [logout, navigate],
    );

    useEffect(() => {
        if (!isLoading && account !== null) {
            void routeAfterLogin(account);
        }
    }, [account, isLoading, routeAfterLogin]);

    const submit = async (event: React.SubmitEvent<HTMLFormElement>) => {
        event.preventDefault();
        setErrorKey(null);
        setProcessing(true);

        try {
            await login(companyCode.trim(), email.trim(), password);
        } catch (error) {
            setErrorKey(errorMessageKey(error));
        } finally {
            setProcessing(false);
        }
    };

    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6">
            <div className="flex w-full max-w-sm flex-col items-center gap-4">
                {logoUrl ? (
                    <img
                        src={logoUrl}
                        alt={companyName}
                        className="size-10 rounded-md object-contain"
                    />
                ) : (
                    <div className="flex size-10 items-center justify-center rounded-md bg-secondary">
                        <Building2 className="size-5 text-muted-foreground" />
                    </div>
                )}
                <div className="space-y-1 text-center">
                    <h1 className="text-xl font-semibold">{companyName}</h1>
                    <p className="text-sm text-muted-foreground">
                        {t('portal_ui.login.title')}
                    </p>
                </div>
            </div>

            <Card className="w-full max-w-sm">
                <CardHeader>
                    <CardTitle>{t('portal_ui.login.title')}</CardTitle>
                    <CardDescription>
                        {t('portal_ui.login.subtitle')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form
                        className="space-y-4"
                        onSubmit={submit}
                        data-testid="portal-login-form"
                    >
                        <div className="space-y-1.5">
                            <Label htmlFor="portal-company-code">
                                {t('portal_ui.login.company_code')}
                            </Label>
                            <Input
                                id="portal-company-code"
                                name="company_code"
                                autoComplete="organization"
                                required
                                value={companyCode}
                                onChange={(event) =>
                                    setCompanyCode(event.target.value)
                                }
                                placeholder={t(
                                    'portal_ui.login.company_code_placeholder',
                                )}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="portal-email">
                                {t('portal_ui.login.email')}
                            </Label>
                            <Input
                                id="portal-email"
                                name="email"
                                type="email"
                                autoComplete="email"
                                required
                                value={email}
                                onChange={(event) =>
                                    setEmail(event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="portal-password">
                                {t('portal_ui.login.password')}
                            </Label>
                            <Input
                                id="portal-password"
                                name="password"
                                type="password"
                                autoComplete="current-password"
                                required
                                value={password}
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                            />
                        </div>

                        {errorKey ? (
                            <p
                                className="text-sm text-destructive-foreground"
                                data-testid="portal-login-error"
                            >
                                {t(errorKey)}
                            </p>
                        ) : null}

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                            data-testid="portal-login-submit"
                        >
                            {processing ? (
                                <LoaderCircle className="mr-2 size-4 animate-spin" />
                            ) : null}
                            {processing
                                ? t('portal_ui.login.submitting')
                                : t('portal_ui.login.submit')}
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Link
                to="/login"
                className="text-sm text-muted-foreground underline-offset-4 hover:underline"
            >
                {t('portal_ui.back_to_app')}
            </Link>
        </div>
    );
}

export default function PortalLoginPage() {
    const { t } = useTranslation();

    return (
        <>
            <Helmet>
                <title>{t('portal_ui.login.title')}</title>
            </Helmet>
            <PortalAuthProvider>
                <PortalLoginForm />
            </PortalAuthProvider>
        </>
    );
}
