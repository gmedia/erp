'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useMigrationBatch } from '@/hooks/useDataMigration';
import { usePermissions } from '@/hooks/usePermissions';
import type { MigrationBatch } from '@/types/data-migration';
import { ArrowLeft } from 'lucide-react';
import { ColumnMappingStep } from './ColumnMappingStep';
import { CommitRollbackStep } from './CommitRollbackStep';
import {
    BatchStatusBadge,
    useDataMigrationLabels,
} from './DataMigrationBadges';
import { DryRunReconciliationStep } from './DryRunReconciliationStep';
import { PresetUploadStep } from './PresetUploadStep';
import { StagingReviewStep } from './StagingReviewStep';
import {
    WIZARD_STEPS,
    batchDisplayName,
    resolveStep,
    unlockedStepIndex,
    type WizardStep,
} from './data-migration-helpers';

export function CutoverWizard({
    batchUlid,
    requestedStep,
    onStepChange,
    onCreated,
    onClose,
}: Readonly<{
    batchUlid: string | null;
    requestedStep: WizardStep | null;
    onStepChange: (step: WizardStep) => void;
    onCreated: (batch: MigrationBatch) => void;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { entityLabel, sourceLabel } = useDataMigrationLabels();
    const query = useMigrationBatch(batchUlid);
    const batch = query.data ?? null;

    const canEdit = can('data_migration.create');
    const unlocked = unlockedStepIndex(batch);
    const current = resolveStep(batch, requestedStep);

    const backButton = (
        <Button
            variant="ghost"
            size="sm"
            onClick={onClose}
            data-testid="back-to-batches"
        >
            <ArrowLeft />
            {t('data_migration.ui.back_to_batches')}
        </Button>
    );

    if (batchUlid && !batch) {
        return (
            <div className="space-y-3">
                {backButton}
                {query.isError ? (
                    <PageBanner
                        tone="destructive"
                        title={t('data_migration.ui.batch_not_found')}
                    />
                ) : (
                    <p className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                        {t('data_migration.ui.list.loading')}
                    </p>
                )}
            </div>
        );
    }

    return (
        <section className="space-y-4" data-testid="cutover-wizard">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                    {backButton}
                    <h2 className="truncate text-lg font-semibold">
                        {batch
                            ? batchDisplayName(batch)
                            : t('data_migration.ui.new_batch')}
                    </h2>
                    <p className="text-sm break-words text-muted-foreground">
                        {batch
                            ? `${sourceLabel(batch.source_system)} - ${entityLabel(batch.entity_type)}`
                            : t('data_migration.ui.upload.description')}
                    </p>
                </div>
                {batch && <BatchStatusBadge status={batch.status} />}
            </div>

            <Tabs
                value={current}
                onValueChange={(value) => onStepChange(value as WizardStep)}
            >
                <div className="max-w-full">
                    <TabsList
                        data-testid="wizard-steps"
                        className="flex h-auto max-w-full flex-wrap justify-start gap-1 group-data-[orientation=horizontal]/tabs:h-auto sm:inline-flex sm:flex-nowrap sm:gap-0 sm:group-data-[orientation=horizontal]/tabs:h-8"
                    >
                        {WIZARD_STEPS.map((step, index) => (
                            <TabsTrigger
                                key={step}
                                value={step}
                                disabled={index > unlocked}
                                data-testid={`step-${step}`}
                            >
                                <span className="tabular-nums">
                                    {index + 1}
                                </span>
                                {t(`data_migration.ui.step.${step}`)}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                </div>
            </Tabs>

            {current === 'upload' && (
                <PresetUploadStep
                    batch={batch}
                    canCreate={canEdit}
                    onCreated={onCreated}
                />
            )}
            {batch && current === 'mapping' && (
                <ColumnMappingStep
                    key={batch.ulid}
                    batch={batch}
                    canEdit={canEdit}
                    onStaged={() => onStepChange('staging')}
                />
            )}
            {batch && current === 'staging' && (
                <StagingReviewStep
                    batch={batch}
                    canEdit={canEdit}
                    onBackToMapping={() => onStepChange('mapping')}
                    onContinue={() => onStepChange('dry_run')}
                />
            )}
            {batch && current === 'dry_run' && (
                <DryRunReconciliationStep
                    key={batch.ulid}
                    batch={batch}
                    canRun={canEdit}
                    onContinue={() => onStepChange('commit')}
                />
            )}
            {batch && current === 'commit' && (
                <CommitRollbackStep
                    batch={batch}
                    canCommit={can('data_migration.commit')}
                    canRollback={can('data_migration.rollback')}
                />
            )}
        </section>
    );
}
