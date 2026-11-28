import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { BreadcrumbItem } from '@/types';
import { RefreshCw } from 'lucide-react';
import { Helmet } from 'react-helmet-async';

const translateOr = (
    t: (key: string) => string,
    key: string,
    fallback: string,
): string => {
    const translated = t(key);
    return translated === key ? fallback : translated;
};

interface DashboardPageShellProps {
    title: string;
    heading: string;
    headingKey?: string;
    description: string;
    descriptionKey?: string;
    breadcrumbs: BreadcrumbItem[];
    toolbar?: React.ReactNode;
    contentClassName?: string;
    isLoading: boolean;
    isError: boolean;
    error?: Error | null;
    errorTitle?: string;
    errorMessage?: string;
    refetch: () => void;
    children: React.ReactNode;
}

export default function DashboardPageShell({
    title,
    heading: fallbackHeading,
    headingKey,
    description: fallbackDescription,
    descriptionKey,
    breadcrumbs,
    toolbar,
    contentClassName = 'max-w-7xl',
    isLoading,
    isError,
    error,
    errorTitle = 'Error Loading Dashboard',
    errorMessage = 'Failed to fetch dashboard data from the server. Please try refreshing.',
    refetch,
    children,
}: Readonly<DashboardPageShellProps>) {
    const { t } = useTranslation();
    const heading = headingKey
        ? translateOr(t, headingKey, fallbackHeading)
        : fallbackHeading;
    const description = descriptionKey
        ? translateOr(t, descriptionKey, fallbackDescription)
        : fallbackDescription;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <div
                className={`mx-auto flex w-full flex-1 flex-col gap-6 p-4 pb-12 md:p-6 ${contentClassName}`}
            >
                <div className="flex flex-col gap-3">
                    <PageHeader
                        title={heading}
                        description={description}
                        actions={
                            <>
                                <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
                                    {toolbar}
                                </div>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => refetch()}
                                    disabled={isLoading}
                                    className="w-full shrink-0 gap-2 sm:ml-auto sm:w-auto"
                                >
                                    <RefreshCw
                                        className={`h-4 w-4 ${isLoading ? 'animate-spin' : ''}`}
                                    />
                                    {t('shell.refresh')}
                                </Button>
                            </>
                        }
                    />
                </div>

                {isError && (
                    <PageBanner tone="destructive" title={errorTitle}>
                        {error instanceof Error ? error.message : errorMessage}
                    </PageBanner>
                )}

                {children}
            </div>
        </AppLayout>
    );
}
