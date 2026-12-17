'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { CutoverBatchList } from '@/components/data-migration/CutoverBatchList';
import { CutoverWizard } from '@/components/data-migration/CutoverWizard';
import {
    stepFromParam,
    type WizardStep,
} from '@/components/data-migration/data-migration-helpers';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import type { MigrationBatch } from '@/types/data-migration';
import { Plus } from 'lucide-react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

export default function DataMigrationPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [params, setParams] = useSearchParams();

    const batchUlid = params.get('batch');
    const creating = params.get('new') === '1';
    const inWizard = batchUlid !== null || creating;
    const pageTitle = t('data_migration.ui.title');

    const openBatch = (ulid: string, step?: WizardStep) =>
        setParams(step ? { batch: ulid, step } : { batch: ulid });

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    {
                        title: t('menu.data_migration'),
                        href: '/settings/data-migration',
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={pageTitle}
                        description={t('data_migration.ui.description')}
                        actions={
                            !inWizard && can('data_migration.create') ? (
                                <Button
                                    onClick={() => setParams({ new: '1' })}
                                    data-testid="new-batch"
                                >
                                    <Plus />
                                    {t('data_migration.ui.new_batch')}
                                </Button>
                            ) : undefined
                        }
                    />

                    <PageBanner
                        tone="info"
                        title={t('data_migration.ui.banner.title')}
                    >
                        {t('data_migration.ui.banner.body')}
                    </PageBanner>

                    {!can('data_migration') ? (
                        <PageBanner
                            tone="warning"
                            title={t('data_migration.ui.no_permission')}
                        />
                    ) : inWizard ? (
                        <CutoverWizard
                            batchUlid={batchUlid}
                            requestedStep={stepFromParam(params.get('step'))}
                            onStepChange={(step) =>
                                batchUlid
                                    ? openBatch(batchUlid, step)
                                    : undefined
                            }
                            onCreated={(batch: MigrationBatch) =>
                                openBatch(batch.ulid, 'mapping')
                            }
                            onClose={() => setParams({})}
                        />
                    ) : (
                        <CutoverBatchList
                            onOpen={(batch) => openBatch(batch.ulid)}
                        />
                    )}
                </div>
            </AppLayout>
        </>
    );
}
