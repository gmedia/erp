'use client';

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
    PortalNotVendorError,
    usePortalAuth,
} from '@/contexts/portal-auth-context';
import { extractPortalErrorMessage } from '@/lib/portal-vendor';
import { Building2, LoaderCircle } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';

export default function PortalLoginPage() {
    const { t } = useTranslation();
    const { account, isLoading, login } = usePortalAuth();
    const navigate = useNavigate();

    const [companyCode, setCompanyCode] = useState('');
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!isLoading && account) {
            void navigate('/portal/vendor', { replace: true });
        }
    }, [account, isLoading, navigate]);

    const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setProcessing(true);
        setError(null);

        try {
            await login({ companyCode, email, password });
            void navigate('/portal/vendor', { replace: true });
        } catch (caught) {
            setError(
                caught instanceof PortalNotVendorError
                    ? t('portal_vendor.not_vendor_description')
                    : extractPortalErrorMessage(caught),
            );
        } finally {
            setProcessing(false);
        }
    };

    if (isLoading) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-background">
                <LoaderCircle
                    className="size-6 animate-spin text-muted-foreground"
                    aria-hidden="true"
                />
            </div>
        );
    }

    return (
        <div className="flex min-h-screen items-center justify-center bg-background px-4 py-8">
            <Helmet>
                <title>{t('portal_vendor.login_title')}</title>
            </Helmet>

            <Card className="w-full max-w-md">
                <CardHeader className="items-center text-center">
                    <div className="mb-2 flex size-11 items-center justify-center rounded-xl bg-primary text-primary-foreground">
                        <Building2 className="size-5" aria-hidden="true" />
                    </div>
                    <CardTitle>{t('portal_vendor.login_title')}</CardTitle>
                    <CardDescription>
                        {t('portal_vendor.login_description')}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form
                        className="space-y-3"
                        onSubmit={(event) => void handleSubmit(event)}
                    >
                        {error ? (
                            <Alert variant="destructive">
                                <AlertTitle>
                                    {t('portal_vendor.login_failed')}
                                </AlertTitle>
                                <AlertDescription>{error}</AlertDescription>
                            </Alert>
                        ) : null}

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-company-code">
                                {t('portal_vendor.company_code')}
                            </Label>
                            <Input
                                id="portal-company-code"
                                value={companyCode}
                                autoComplete="organization"
                                required
                                onChange={(event) =>
                                    setCompanyCode(event.target.value)
                                }
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-email">
                                {t('portal_vendor.email')}
                            </Label>
                            <Input
                                id="portal-email"
                                type="email"
                                value={email}
                                autoComplete="email"
                                required
                                onChange={(event) =>
                                    setEmail(event.target.value)
                                }
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-password">
                                {t('portal_vendor.password')}
                            </Label>
                            <Input
                                id="portal-password"
                                type="password"
                                value={password}
                                autoComplete="current-password"
                                required
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                            />
                        </div>

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing ? (
                                <LoaderCircle
                                    className="size-3.5 animate-spin"
                                    aria-hidden="true"
                                />
                            ) : null}
                            {processing
                                ? t('portal_vendor.signing_in')
                                : t('portal_vendor.sign_in')}
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
}
