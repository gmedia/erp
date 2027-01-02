'use client';

import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { BudgetRevisionsPanel } from './BudgetRevisionsPanel';
import { BudgetThresholdAlertsPanel } from './BudgetThresholdAlertsPanel';

interface BudgetInsightsDialogProps {
    open: boolean;
    onClose: () => void;
}

export function BudgetInsightsDialog({
    open,
    onClose,
}: Readonly<BudgetInsightsDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canViewAlerts = can('budget.view_alerts');

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={t('budgets.revision.dialog_title')}
            description={t('budgets.revision.dialog_description')}
            contentClassName="sm:max-w-6xl"
        >
            <Tabs defaultValue="revisions" className="w-full py-1">
                <TabsList scrollHint className="max-w-full">
                    <TabsTrigger value="revisions">
                        {t('budgets.revision.tab')}
                    </TabsTrigger>
                    {canViewAlerts ? (
                        <TabsTrigger value="alerts">
                            {t('budgets.alert.tab')}
                        </TabsTrigger>
                    ) : null}
                </TabsList>

                <TabsContent value="revisions" className="pt-2">
                    <BudgetRevisionsPanel />
                </TabsContent>

                {canViewAlerts ? (
                    <TabsContent value="alerts" className="pt-2">
                        <BudgetThresholdAlertsPanel />
                    </TabsContent>
                ) : null}
            </Tabs>
        </ViewModalShell>
    );
}
