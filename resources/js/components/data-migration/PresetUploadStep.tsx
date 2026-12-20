'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import {
    downloadMigrationTemplate,
    useCreateMigrationBatch,
    useMigrationPresets,
    type MigrationTemplateFormat,
} from '@/hooks/useDataMigration';
import { cn } from '@/lib/utils';
import type {
    MigrationBatch,
    MigrationEntityType,
    MigrationSourceSystem,
} from '@/types/data-migration';
import { formatDateTime } from '@/utils/formatters';
import { useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { useDataMigrationLabels } from './DataMigrationBadges';
import { FINANCIAL_ENTITY_TYPES } from './data-migration-helpers';

export const MIGRATION_UPLOAD_PURPOSE = 'migration_cutover_spreadsheet';

const FALLBACK_SOURCES: MigrationSourceSystem[] = [
    'accurate',
    'jurnal',
    'odoo',
    'excel_standard',
];

function Field({
    label,
    htmlFor,
    children,
}: Readonly<{ label: string; htmlFor?: string; children: ReactNode }>) {
    return (
        <div className="space-y-1.5">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
        </div>
    );
}

function SummaryItem({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 space-y-0.5">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="truncate text-sm font-medium">{children}</dd>
        </div>
    );
}

export function PresetUploadStep({
    batch,
    canCreate,
    onCreated,
}: Readonly<{
    batch: MigrationBatch | null;
    canCreate: boolean;
    onCreated: (batch: MigrationBatch) => void;
}>) {
    const { t } = useTranslation();
    const { entityLabel, sourceLabel } = useDataMigrationLabels();
    const presets = useMigrationPresets();
    const create = useCreateMigrationBatch();
    const [source, setSource] = useState<MigrationSourceSystem>('accurate');
    const [entity, setEntity] = useState<MigrationEntityType | ''>('');
    const [name, setName] = useState('');
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const [downloadingFormat, setDownloadingFormat] =
        useState<MigrationTemplateFormat | null>(null);

    if (batch) {
        return (
            <dl
                className="grid gap-4 rounded-xl bg-card p-4 sm:grid-cols-2"
                data-testid="batch-summary"
            >
                <SummaryItem label={t('data_migration.ui.upload.file_label')}>
                    {batch.source_filename ?? '-'}
                </SummaryItem>
                <SummaryItem label={t('data_migration.ui.upload.source_label')}>
                    {sourceLabel(batch.source_system)}
                </SummaryItem>
                <SummaryItem label={t('data_migration.ui.upload.entity_label')}>
                    {entityLabel(batch.entity_type)}
                </SummaryItem>
                <SummaryItem label={t('data_migration.ui.upload.created_at')}>
                    {formatDateTime(batch.created_at)}
                </SummaryItem>
                <SummaryItem
                    label={t('data_migration.ui.upload.detected_headers')}
                >
                    {batch.detected_headers.length}
                </SummaryItem>
                <SummaryItem label={t('data_migration.ui.upload.company')}>
                    {batch.company?.name ?? '-'}
                </SummaryItem>
            </dl>
        );
    }

    const catalog = presets.data;
    const sources =
        catalog?.source_systems.map((item) => item.key) ?? FALLBACK_SOURCES;
    const entities = catalog?.entity_types ?? [];
    const selectedEntity = entities.find((item) => item.key === entity);
    const templateHeaders = selectedEntity?.template_headers[source] ?? [];
    const required = new Set(selectedEntity?.required_fields ?? []);
    const canSubmit = canCreate && entity !== '' && upload !== null;

    const renderEntityGroup = (labelKey: string, financial: boolean) => (
        <SelectGroup>
            <SelectLabel>{t(labelKey)}</SelectLabel>
            {entities
                .filter(
                    (item) =>
                        FINANCIAL_ENTITY_TYPES.includes(item.key) === financial,
                )
                .map((item) => (
                    <SelectItem key={item.key} value={item.key}>
                        {entityLabel(item.key)}
                    </SelectItem>
                ))}
        </SelectGroup>
    );

    const submit = () => {
        if (entity === '' || upload === null) {
            return;
        }

        create.mutate(
            {
                name: name.trim() || undefined,
                source_system: source,
                entity_type: entity,
                upload_id: upload.uploadId,
            },
            { onSuccess: onCreated },
        );
    };

    const downloadTemplate = async (format: MigrationTemplateFormat) => {
        if (entity === '') {
            return;
        }

        setDownloadingFormat(format);

        try {
            await downloadMigrationTemplate(source, entity, format, false);
        } catch {
            toast.error(t('data_migration.ui.upload.download_failed'));
        } finally {
            setDownloadingFormat(null);
        }
    };

    return (
        <div className="space-y-5" data-testid="preset-upload-step">
            <Field label={t('data_migration.ui.upload.source_label')}>
                <RadioGroup
                    value={source}
                    onValueChange={(value) =>
                        setSource(value as MigrationSourceSystem)
                    }
                    className="grid gap-2 sm:grid-cols-2"
                    aria-label={t('data_migration.ui.upload.source_label')}
                >
                    {sources.map((key) => (
                        <Label
                            key={key}
                            htmlFor={`source-${key}`}
                            className={cn(
                                'flex cursor-pointer items-start gap-3 rounded-xl p-3 leading-normal transition-colors',
                                source === key
                                    ? 'bg-secondary'
                                    : 'bg-card hover:bg-secondary/60',
                            )}
                        >
                            <RadioGroupItem
                                id={`source-${key}`}
                                value={key}
                                className="mt-0.5"
                                data-testid={`source-${key}`}
                            />
                            <span className="min-w-0 space-y-0.5">
                                <span className="block text-sm font-medium">
                                    {sourceLabel(key)}
                                </span>
                                <span className="block text-xs font-normal text-muted-foreground">
                                    {t(`data_migration.ui.source_hint.${key}`)}
                                </span>
                            </span>
                        </Label>
                    ))}
                </RadioGroup>
            </Field>

            <div className="grid gap-4 md:grid-cols-2">
                <Field
                    label={t('data_migration.ui.upload.entity_label')}
                    htmlFor="cutover-entity"
                >
                    <Select
                        value={entity}
                        onValueChange={(value) =>
                            setEntity(value as MigrationEntityType)
                        }
                    >
                        <SelectTrigger
                            id="cutover-entity"
                            data-testid="entity-select"
                        >
                            <span className="flex-1 truncate text-left">
                                {entity === ''
                                    ? t(
                                          'data_migration.ui.upload.entity_placeholder',
                                      )
                                    : entityLabel(entity)}
                            </span>
                        </SelectTrigger>
                        <SelectContent>
                            {renderEntityGroup(
                                'data_migration.ui.upload.group_master',
                                false,
                            )}
                            {renderEntityGroup(
                                'data_migration.ui.upload.group_financial',
                                true,
                            )}
                        </SelectContent>
                    </Select>
                </Field>
                <Field
                    label={t('data_migration.ui.upload.name_label')}
                    htmlFor="cutover-name"
                >
                    <Input
                        id="cutover-name"
                        value={name}
                        maxLength={150}
                        onChange={(event) => setName(event.target.value)}
                        placeholder={t(
                            'data_migration.ui.upload.name_placeholder',
                        )}
                    />
                </Field>
            </div>

            {selectedEntity && (
                <div className="rounded-xl bg-card p-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div
                            className="min-w-0 flex-1 space-y-2"
                            data-testid="template-headers"
                        >
                            <p className="text-sm font-medium">
                                {t('data_migration.ui.upload.template_headers')}
                            </p>
                            <div className="flex flex-wrap gap-1.5">
                                {templateHeaders.map((header) => (
                                    <Badge key={header} variant="outline">
                                        {header}
                                    </Badge>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t('data_migration.ui.upload.required_fields', {
                                    fields: [...required].join(', '),
                                })}
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => void downloadTemplate('csv')}
                                disabled={downloadingFormat !== null}
                                data-testid="download-template-csv"
                            >
                                {downloadingFormat === 'csv'
                                    ? t('data_migration.ui.upload.downloading')
                                    : t(
                                          'data_migration.ui.upload.download_csv',
                                      )}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => void downloadTemplate('xlsx')}
                                disabled={downloadingFormat !== null}
                                data-testid="download-template-xlsx"
                            >
                                {downloadingFormat === 'xlsx'
                                    ? t('data_migration.ui.upload.downloading')
                                    : t(
                                          'data_migration.ui.upload.download_xlsx',
                                      )}
                            </Button>
                        </div>
                    </div>
                </div>
            )}

            <Field label={t('data_migration.ui.upload.file_label')}>
                <ChunkedFileInput
                    id="cutover-file"
                    purpose={MIGRATION_UPLOAD_PURPOSE}
                    accept=".xlsx,.csv,.txt"
                    maxMb={50}
                    value={upload}
                    onChange={setUpload}
                    disabled={create.isPending}
                    buttonLabel={t('data_migration.ui.upload.file_button')}
                    hint={t('data_migration.ui.upload.file_hint')}
                />
            </Field>

            <div className="flex justify-end">
                <Button
                    onClick={submit}
                    disabled={!canSubmit || create.isPending}
                    data-testid="create-batch"
                >
                    {create.isPending
                        ? t('data_migration.ui.upload.submitting')
                        : t('data_migration.ui.upload.submit')}
                </Button>
            </div>
        </div>
    );
}
