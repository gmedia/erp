import { PageBanner } from '@/components/common/PageBanner';
import { ConsolidationEquityBreakdown } from '@/components/consolidation/ConsolidationEquityBreakdown';
import { ConsolidationRateSnapshots } from '@/components/consolidation/ConsolidationRateSnapshots';
import { ConsolidationStatementTable } from '@/components/consolidation/ConsolidationStatementTable';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import type {
    ConsolidationRunDetail,
    ConsolidationStatementKey,
} from '@/types/consolidation';

export const CONSOLIDATION_STATEMENTS: ConsolidationStatementKey[] = [
    'trial_balance',
    'income_statement',
    'balance_sheet',
];

interface ConsolidationWorkspaceContentProps {
    run: ConsolidationRunDetail;
    statement: ConsolidationStatementKey;
    onStatementChange: (statement: ConsolidationStatementKey) => void;
}

export function ConsolidationWorkspaceContent({
    run,
    statement,
    onStatementChange,
}: Readonly<ConsolidationWorkspaceContentProps>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    return (
        <>
            {run.status === 'locked' && (
                <PageBanner tone="warning" title={p('locked_notice')} />
            )}

            <ConsolidationRateSnapshots snapshots={run.rate_snapshots} />

            <ConsolidationEquityBreakdown report={run.report} />

            <Tabs
                value={statement}
                onValueChange={(value) =>
                    onStatementChange(value as ConsolidationStatementKey)
                }
            >
                <TabsList>
                    {CONSOLIDATION_STATEMENTS.map((key) => (
                        <TabsTrigger key={key} value={key}>
                            {p(`tab_${key}`)}
                        </TabsTrigger>
                    ))}
                </TabsList>
                {CONSOLIDATION_STATEMENTS.map((key) => (
                    <TabsContent key={key} value={key} className="min-w-0">
                        <ConsolidationStatementTable
                            report={run.report}
                            statement={key}
                        />
                    </TabsContent>
                ))}
            </Tabs>
        </>
    );
}
