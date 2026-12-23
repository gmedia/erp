'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { TaxGroupFormDialog } from '@/components/tax/TaxGroupFormDialog';
import {
    createTaxRuleColumns,
    taxGroupColumns,
} from '@/components/tax/TaxMasterColumns';
import { TaxMasterTabPanel } from '@/components/tax/TaxMasterTabPanel';
import { TaxRuleFormDialog } from '@/components/tax/TaxRuleFormDialog';
import { TaxRuleU6ApprovalDialog } from '@/components/tax/TaxRuleU6ApprovalDialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useApproveTaxRuleU6 } from '@/hooks/useApproveTaxRuleU6';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import {
    type ApproveTaxRuleU6FormData,
    type TaxGroup,
    type TaxGroupFormData,
    type TaxRule,
    type TaxRuleFormData,
} from '@/types/tax';
import { translateOr } from '@/utils/i18nFallback';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

/** Setiap perusahaan punya grup dan aturan sendiri dengan kode yang sama; milik perusahaan lain tidak bisa diubah. */
const OWNED_FILTERS = { search: '', owned: 1 };

export default function TaxRulesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canApproveU6 = can('tax_master.approve_u6');
    const [u6Target, setU6Target] = useState<TaxRule | null>(null);
    const approveU6 = useApproveTaxRuleU6(() => setU6Target(null));
    const ruleColumns = useMemo(
        () =>
            createTaxRuleColumns({
                canApproveU6,
                onApproveU6: setU6Target,
            }),
        [canApproveU6],
    );

    const pageTitle = t('page.tax_rules.title');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/tax-rules' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.tax_rules.description')}
                    />
                    <Tabs defaultValue="rules">
                        <TabsList>
                            <TabsTrigger value="rules">
                                {t('page.tax_rules.tab_rules')}
                            </TabsTrigger>
                            <TabsTrigger value="groups">
                                {t('page.tax_rules.tab_groups')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="rules">
                            <TaxMasterTabPanel<TaxRule, TaxRuleFormData>
                                columns={ruleColumns}
                                apiEndpoint="/api/tax-rules"
                                queryKey={['tax-rules']}
                                initialFilters={OWNED_FILTERS}
                                entityName="Tax Rule"
                                toastEntityName={t('page.tax_rules.tab_rules')}
                                searchPlaceholder={{
                                    key: 'page.tax_rules.search_placeholder',
                                    fallback: 'Search tax rules...',
                                }}
                                FormComponent={TaxRuleFormDialog}
                                getDeleteMessage={(rule) =>
                                    translateOr(
                                        t,
                                        'tax_master.delete_rule_message',
                                        `This action cannot be undone. This will permanently delete ${rule.name}.`,
                                        { name: rule.name },
                                    )
                                }
                            />
                        </TabsContent>
                        <TabsContent value="groups">
                            <TaxMasterTabPanel<TaxGroup, TaxGroupFormData>
                                columns={taxGroupColumns}
                                apiEndpoint="/api/tax-groups"
                                queryKey={['tax-groups']}
                                initialFilters={OWNED_FILTERS}
                                entityName="Tax Group"
                                toastEntityName={t('page.tax_rules.tab_groups')}
                                searchPlaceholder={{
                                    key: 'page.tax_groups.search_placeholder',
                                    fallback: 'Search tax groups...',
                                }}
                                FormComponent={TaxGroupFormDialog}
                                getDeleteMessage={(group) =>
                                    translateOr(
                                        t,
                                        'tax_master.delete_group_message',
                                        `This action cannot be undone. This will permanently delete ${group.name}.`,
                                        { name: group.name },
                                    )
                                }
                            />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>

            <TaxRuleU6ApprovalDialog
                open={u6Target !== null}
                onOpenChange={(open) => !open && setU6Target(null)}
                entity={u6Target}
                isLoading={approveU6.isPending}
                onSubmit={(data: ApproveTaxRuleU6FormData) => {
                    if (u6Target) {
                        approveU6.mutate({
                            ulid: u6Target.ulid,
                            payload: data,
                        });
                    }
                }}
            />
        </>
    );
}
