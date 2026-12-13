'use client';

import { AlertCircle } from 'lucide-react';

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { parseApiError } from '@/utils/errorHandling';

export function RecruitmentQueryError({
    error,
    onRetry,
    isRetrying,
}: Readonly<{
    error: unknown;
    onRetry: () => void;
    isRetrying: boolean;
}>) {
    const { t } = useTranslation();

    return (
        <Alert variant="destructive" role="alert">
            <AlertCircle className="size-4" />
            <AlertTitle>{t('page.recruitment.load_error')}</AlertTitle>
            <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                <span>{parseApiError(error).message}</span>
                <Button
                    size="sm"
                    variant="secondary"
                    onClick={onRetry}
                    disabled={isRetrying}
                >
                    {t('page.recruitment.retry')}
                </Button>
            </AlertDescription>
        </Alert>
    );
}
