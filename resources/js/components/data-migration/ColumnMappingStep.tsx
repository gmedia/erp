'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useMigrationPresets,
    useStageMigrationBatch,
} from '@/hooks/useDataMigration';
import type { MigrationBatch } from '@/types/data-migration';
import { useState } from 'react';
import {
    isPreCommitStatus,
    missingRequiredFields,
} from './data-migration-helpers';

const NOT_MAPPED = '__not_mapped__';

export function ColumnMappingStep({
    batch,
    canEdit,
    onStaged,
}: Readonly<{
    batch: MigrationBatch;
    canEdit: boolean;
    onStaged: () => void;
}>) {
    const { t } = useTranslation();
    const presets = useMigrationPresets();
    const stage = useStageMigrationBatch();
    const [draft, setDraft] = useState<Record<string, string>>(() => ({
        ...batch.column_mapping,
    }));

    const entity = presets.data?.entity_types.find(
        (item) => item.key === batch.entity_type,
    );
    const fields = entity?.fields ?? [];
    const locked = !isPreCommitStatus(batch.status);
    const missing = missingRequiredFields(draft, entity?.required_fields ?? []);
    const usedHeaders = new Set(Object.values(draft));
    const unusedHeaders = batch.detected_headers.filter(
        (header) => !usedHeaders.has(header),
    );
    const mappedCount = fields.filter((field) => draft[field.field]).length;

    const setField = (field: string, header: string) =>
        setDraft((current) => {
            const next = { ...current };

            if (header === NOT_MAPPED) {
                delete next[field];
            } else {
                next[field] = header;
            }

            return next;
        });

    const stageRows = () =>
        stage.mutate(
            { ulid: batch.ulid, column_mapping: draft },
            { onSuccess: onStaged },
        );

    return (
        <div className="space-y-4" data-testid="column-mapping-step">
            {locked && (
                <PageBanner
                    tone="info"
                    title={t('data_migration.ui.mapping.locked')}
                />
            )}

            <div className="space-y-2 rounded-xl bg-card p-4">
                <p className="text-sm font-medium">
                    {t('data_migration.ui.mapping.detected_headers')}
                </p>
                <div className="flex flex-wrap gap-1.5">
                    {batch.detected_headers.map((header) => (
                        <Badge
                            key={header}
                            variant={
                                usedHeaders.has(header) ? 'info' : 'outline'
                            }
                        >
                            {header}
                        </Badge>
                    ))}
                </div>
                <p
                    className="text-xs text-muted-foreground"
                    data-testid="mapping-summary"
                >
                    {t('data_migration.ui.mapping.summary', {
                        mapped: String(mappedCount),
                        total: String(fields.length),
                    })}
                    {unusedHeaders.length > 0 &&
                        ` ${t('data_migration.ui.mapping.unused_headers', {
                            headers: unusedHeaders.join(', '),
                        })}`}
                </p>
            </div>

            {missing.length > 0 && !locked && (
                <PageBanner
                    tone="warning"
                    title={t('data_migration.ui.mapping.missing_required', {
                        fields: missing.join(', '),
                    })}
                />
            )}

            <div className="divide-y divide-border rounded-xl bg-card px-4">
                {fields.map((field) => (
                    <div
                        key={field.field}
                        className="grid gap-2 py-3 md:grid-cols-[minmax(0,1fr)_minmax(0,18rem)] md:items-center md:gap-8"
                        data-testid={`mapping-row-${field.field}`}
                    >
                        <div className="min-w-0 space-y-0.5">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-sm font-medium">
                                    {field.label}
                                </span>
                                <Badge
                                    variant={
                                        field.required ? 'warning' : 'outline'
                                    }
                                >
                                    {field.required
                                        ? t(
                                              'data_migration.ui.mapping.required',
                                          )
                                        : t(
                                              'data_migration.ui.mapping.optional',
                                          )}
                                </Badge>
                            </div>
                            <p className="truncate text-xs text-muted-foreground">
                                {field.field} - {field.type}
                            </p>
                        </div>
                        <Select
                            value={draft[field.field] ?? NOT_MAPPED}
                            onValueChange={(value) =>
                                setField(field.field, value)
                            }
                            disabled={locked || !canEdit}
                        >
                            <SelectTrigger
                                aria-label={field.label}
                                aria-invalid={
                                    field.required && !draft[field.field]
                                        ? true
                                        : undefined
                                }
                                data-testid={`mapping-select-${field.field}`}
                            >
                                <span className="flex-1 truncate text-left">
                                    {draft[field.field] ??
                                        t(
                                            'data_migration.ui.mapping.not_mapped',
                                        )}
                                </span>
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={NOT_MAPPED}>
                                    {t('data_migration.ui.mapping.not_mapped')}
                                </SelectItem>
                                {batch.detected_headers.map((header) => (
                                    <SelectItem key={header} value={header}>
                                        {header}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                ))}
            </div>

            {!locked && canEdit && (
                <div className="flex flex-wrap justify-end gap-2">
                    <Button
                        variant="secondary"
                        onClick={() =>
                            setDraft({ ...(batch.auto_map?.mapping ?? {}) })
                        }
                        disabled={stage.isPending}
                    >
                        {t('data_migration.ui.mapping.reset')}
                    </Button>
                    <Button
                        onClick={stageRows}
                        disabled={missing.length > 0 || stage.isPending}
                        data-testid="stage-batch"
                    >
                        {stage.isPending
                            ? t('data_migration.ui.mapping.staging')
                            : t('data_migration.ui.mapping.stage')}
                    </Button>
                </div>
            )}
        </div>
    );
}
