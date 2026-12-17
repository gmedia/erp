'use client';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { useTranslation } from '@/contexts/i18n-context';
import type { MigrationBatch } from '@/types/data-migration';
import { useState } from 'react';
import { batchDisplayName } from './data-migration-helpers';

export type RollbackScope = 'batch' | 'group';

export function RollbackConfirmDialog({
    open,
    onOpenChange,
    batch,
    isPending,
    onConfirm,
}: Readonly<{
    open: boolean;
    onOpenChange: (open: boolean) => void;
    batch: MigrationBatch;
    isPending: boolean;
    onConfirm: (scope: RollbackScope) => void;
}>) {
    const { t } = useTranslation();
    const [scope, setScope] = useState<RollbackScope>('group');
    const [acknowledged, setAcknowledged] = useState(false);
    const groupSize = batch.metadata.commit?.batch_ulids?.length ?? 1;
    const hasGroup = groupSize > 1;
    const effectiveScope: RollbackScope = hasGroup ? scope : 'batch';

    const handleOpenChange = (next: boolean) => {
        if (!next) {
            setAcknowledged(false);
        }

        onOpenChange(next);
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent
                closeLabel={t('common.close')}
                data-testid="rollback-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('data_migration.ui.rollback.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('data_migration.ui.rollback.description', {
                            name: batchDisplayName(batch),
                        })}
                    </DialogDescription>
                </DialogHeader>

                <ol className="space-y-3 text-sm">
                    <li className="space-y-0.5">
                        <p className="font-medium">
                            {t('data_migration.ui.rollback.tier1_title')}
                        </p>
                        <p className="text-muted-foreground">
                            {t('data_migration.ui.rollback.tier1_body')}
                        </p>
                    </li>
                    <li className="space-y-0.5">
                        <p className="font-medium">
                            {t('data_migration.ui.rollback.tier2_title')}
                        </p>
                        <p className="text-muted-foreground">
                            {t('data_migration.ui.rollback.tier2_body')}
                        </p>
                    </li>
                </ol>

                {hasGroup && (
                    <RadioGroup
                        value={scope}
                        onValueChange={(value) =>
                            setScope(value as RollbackScope)
                        }
                        aria-label={t('data_migration.ui.rollback.scope_label')}
                        className="gap-2"
                    >
                        <Label className="gap-3 leading-normal">
                            <RadioGroupItem
                                value="group"
                                data-testid="rollback-scope-group"
                            />
                            {t('data_migration.ui.rollback.scope_group', {
                                count: String(groupSize),
                            })}
                        </Label>
                        <Label className="gap-3 leading-normal">
                            <RadioGroupItem
                                value="batch"
                                data-testid="rollback-scope-batch"
                            />
                            {t('data_migration.ui.rollback.scope_batch')}
                        </Label>
                    </RadioGroup>
                )}

                <Label className="items-start gap-3 leading-normal">
                    <Checkbox
                        checked={acknowledged}
                        onCheckedChange={(checked) =>
                            setAcknowledged(checked === true)
                        }
                        className="mt-0.5"
                        data-testid="rollback-acknowledge"
                    />
                    {t('data_migration.ui.rollback.acknowledge')}
                </Label>

                <DialogFooter className="gap-2">
                    <Button
                        variant="secondary"
                        onClick={() => handleOpenChange(false)}
                        disabled={isPending}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        variant="destructive"
                        onClick={() => onConfirm(effectiveScope)}
                        disabled={!acknowledged || isPending}
                        data-testid="confirm-rollback"
                    >
                        {isPending
                            ? t('data_migration.ui.rollback.running')
                            : t('data_migration.ui.rollback.confirm')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
