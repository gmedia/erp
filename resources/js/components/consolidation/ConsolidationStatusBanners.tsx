import { PageBanner } from '@/components/common/PageBanner';
import { useTranslation } from '@/contexts/i18n-context';
import { Layers } from 'lucide-react';

interface QueryState {
    isLoading: boolean;
    isError: boolean;
}

interface ConsolidationStatusBannersProps {
    canView: boolean;
    activeUlid: string | null;
    runsQuery: QueryState;
    runQuery: QueryState;
    runCount: number;
}

export function ConsolidationStatusBanners({
    canView,
    activeUlid,
    runsQuery,
    runQuery,
    runCount,
}: Readonly<ConsolidationStatusBannersProps>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    const isLoading = runsQuery.isLoading || (activeUlid && runQuery.isLoading);
    const hasError = runsQuery.isError || runQuery.isError;
    const isEmpty = !runsQuery.isLoading && !hasError && runCount === 0;

    return (
        <>
            {!canView && (
                <div data-testid="consolidation-forbidden">
                    <PageBanner tone="destructive" title={p('forbidden_title')}>
                        {p('forbidden_description')}
                    </PageBanner>
                </div>
            )}

            {isLoading && (
                <div className="flex items-center justify-center p-8 text-muted-foreground">
                    {t('reports.financial.loading')}
                </div>
            )}

            {canView && hasError && (
                <PageBanner tone="destructive" title={p('load_error')} />
            )}

            {canView && isEmpty && (
                <div data-testid="consolidation-empty">
                    <PageBanner
                        tone="info"
                        icon={Layers}
                        title={p('empty_title')}
                    >
                        {p('empty_description')}
                    </PageBanner>
                </div>
            )}
        </>
    );
}
