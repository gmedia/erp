'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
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
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import {
    downloadMigrationTemplate,
    downloadMigrationTemplateBundle,
    useCreateMigrationBatch,
    useMigrationPresets,
    useMigrationReferences,
    type MigrationTemplateFormat,
} from '@/hooks/useDataMigration';
import {
    ACTIVE_COMPANY_CHANGED_EVENT,
    getActiveCompanyId,
} from '@/lib/active-company';
import { cn } from '@/lib/utils';
import type {
    MigrationBatch,
    MigrationEntityType,
    MigrationSourceSystem,
} from '@/types/data-migration';
import { formatDateTime } from '@/utils/formatters';
import { AlertTriangle, ChevronDown, Copy } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { useDataMigrationLabels } from './DataMigrationBadges';
import {
    inspectCsvHeaders,
    parseCsvHeaderLine,
    validateCutoverFileMeta,
    type CutoverFileIssueCode,
} from './cutover-preupload-validation';
import { FINANCIAL_ENTITY_TYPES } from './data-migration-helpers';

export const MIGRATION_UPLOAD_PURPOSE = 'migration_cutover_spreadsheet';

const HEADER_PEEK_BYTES = 64 * 1024;

const CUTOVER_FILE_ISSUE_KEYS: Record<CutoverFileIssueCode, string> = {
    empty_file: 'data_migration.ui.upload.preupload.empty_file',
    legacy_xls: 'data_migration.ui.upload.preupload.legacy_xls',
    unsupported_extension:
        'data_migration.ui.upload.preupload.unsupported_extension',
};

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

function ReferenceValue({
    label,
    value,
    copyText,
    copyAriaLabel,
    onCopy,
    testId,
    muted = false,
    disabled = false,
}: Readonly<{
    label: string;
    value: string | number;
    copyText: string;
    copyAriaLabel: string;
    onCopy: () => void;
    testId: string;
    muted?: boolean;
    disabled?: boolean;
}>) {
    return (
        <div className="flex min-w-0 flex-wrap items-center gap-2">
            <span className="text-xs text-muted-foreground">{label}</span>
            <code
                className={cn(
                    'min-w-0 flex-1 font-mono text-xs break-all tabular-nums',
                    muted && 'text-muted-foreground',
                )}
            >
                {value}
            </code>
            <Button
                type="button"
                variant="secondary"
                size="sm"
                onClick={onCopy}
                disabled={disabled}
                aria-label={copyAriaLabel}
                data-testid={testId}
            >
                <Copy />
                {copyText}
            </Button>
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
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [csvHeaders, setCsvHeaders] = useState<string[] | null>(null);
    const [fileRejection, setFileRejection] = useState<string | null>(null);
    const [downloadingFormat, setDownloadingFormat] =
        useState<MigrationTemplateFormat | null>(null);
    const [downloadingBundleFormat, setDownloadingBundleFormat] =
        useState<MigrationTemplateFormat | null>(null);
    const [includeSample, setIncludeSample] = useState(false);
    const [referencesOpen, setReferencesOpen] = useState(false);
    const [companyScopeKey, setCompanyScopeKey] = useState<string | null>(() =>
        getActiveCompanyId(),
    );
    const referencesQuery = useMigrationReferences(
        referencesOpen,
        companyScopeKey,
    );

    useEffect(() => {
        const sync = () => setCompanyScopeKey(getActiveCompanyId());
        window.addEventListener(ACTIVE_COMPANY_CHANGED_EVENT, sync);

        return () =>
            window.removeEventListener(ACTIVE_COMPANY_CHANGED_EVENT, sync);
    }, []);

    useEffect(() => {
        if (selectedFile === null) {
            return;
        }

        const { extension } = validateCutoverFileMeta(selectedFile);

        if (extension !== 'csv' && extension !== 'txt') {
            return;
        }

        let cancelled = false;

        void selectedFile
            .slice(0, HEADER_PEEK_BYTES)
            .text()
            .then((text) => {
                if (!cancelled) {
                    setCsvHeaders(parseCsvHeaderLine(text).headers);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setCsvHeaders(null);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [selectedFile]);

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
    const requiredHeaderNames =
        selectedEntity?.required_fields
            .map((field) => {
                const index = selectedEntity.fields.findIndex(
                    (item) => item.field === field,
                );

                return index >= 0 ? templateHeaders[index] : undefined;
            })
            .filter((header): header is string => Boolean(header)) ?? [];
    const headerInspection =
        selectedEntity && csvHeaders !== null
            ? inspectCsvHeaders(
                  csvHeaders,
                  templateHeaders,
                  requiredHeaderNames,
              )
            : null;
    const missingRequiredKeys = new Set(
        (headerInspection?.missingRequired ?? []).map((header) =>
            header.trim().toLowerCase(),
        ),
    );
    const otherMissingHeaders =
        headerInspection?.missingHeaders.filter(
            (header) => !missingRequiredKeys.has(header.trim().toLowerCase()),
        ) ?? [];
    const headerWarningLines = headerInspection
        ? [
              headerInspection.missingRequired.length > 0
                  ? t('data_migration.ui.upload.preupload.missing_required', {
                        fields: headerInspection.missingRequired.join(', '),
                    })
                  : null,
              otherMissingHeaders.length > 0
                  ? t('data_migration.ui.upload.preupload.missing_headers', {
                        headers: otherMissingHeaders.join(', '),
                    })
                  : null,
              headerInspection.unknownHeaders.length > 0
                  ? t('data_migration.ui.upload.preupload.unknown_headers', {
                        headers: headerInspection.unknownHeaders.join(', '),
                    })
                  : null,
          ].filter((line): line is string => line !== null)
        : [];
    const canSubmit = canCreate && entity !== '' && upload !== null;
    const isDownloading =
        downloadingFormat !== null || downloadingBundleFormat !== null;
    const references = referencesQuery.data;
    const branchNames = new Map(
        references?.branches.map((branch) => [branch.id, branch.name]) ?? [],
    );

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

    const handleUploadChange = (result: ChunkedUploadResult | null) => {
        setUpload(result);

        if (result === null) {
            setSelectedFile(null);
            setCsvHeaders(null);
            setFileRejection(null);
        }
    };

    const validateSelectedFile = (file: File): string | null => {
        const result = validateCutoverFileMeta(file);

        return result.code === null
            ? null
            : t(CUTOVER_FILE_ISSUE_KEYS[result.code]);
    };

    const handleFileSelect = (file: File) => {
        setFileRejection(null);
        setCsvHeaders(null);
        setSelectedFile(file);
    };

    const handleFileRejected = (_file: File, reason: string) => {
        setSelectedFile(null);
        setCsvHeaders(null);
        setFileRejection(reason);
    };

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
            await downloadMigrationTemplate(
                source,
                entity,
                format,
                includeSample,
            );
        } catch {
            toast.error(t('data_migration.ui.upload.download_failed'));
        } finally {
            setDownloadingFormat(null);
        }
    };

    const downloadBundle = async (format: MigrationTemplateFormat) => {
        setDownloadingBundleFormat(format);

        try {
            await downloadMigrationTemplateBundle(
                source,
                format,
                includeSample,
            );
        } catch {
            toast.error(t('data_migration.ui.upload.download_bundle_failed'));
        } finally {
            setDownloadingBundleFormat(null);
        }
    };

    const copyToClipboard = async (value: string) => {
        try {
            if (!navigator.clipboard?.writeText) {
                throw new Error('Clipboard unavailable');
            }

            await navigator.clipboard.writeText(value);
            toast.success(t('data_migration.ui.upload.copy_success'));
        } catch {
            toast.error(t('data_migration.ui.upload.copy_failed'));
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
                            className="dark:border-muted-foreground/40"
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
                        className="dark:border-muted-foreground/40"
                    />
                </Field>
            </div>

            <div
                className="space-y-4 rounded-xl bg-card p-4"
                data-testid="template-bundle-bar"
            >
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1 space-y-1">
                        <p className="text-sm font-medium">
                            {t('data_migration.ui.upload.bundle_title')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('data_migration.ui.upload.bundle_hint')}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => void downloadBundle('csv')}
                            disabled={isDownloading}
                            data-testid="download-template-bundle-csv"
                        >
                            {downloadingBundleFormat === 'csv'
                                ? t('data_migration.ui.upload.downloading')
                                : t(
                                      'data_migration.ui.upload.download_bundle_csv',
                                  )}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => void downloadBundle('xlsx')}
                            disabled={isDownloading}
                            data-testid="download-template-bundle-xlsx"
                        >
                            {downloadingBundleFormat === 'xlsx'
                                ? t('data_migration.ui.upload.downloading')
                                : t(
                                      'data_migration.ui.upload.download_bundle_xlsx',
                                  )}
                        </Button>
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="min-w-0 flex-1 space-y-0.5">
                        <Label htmlFor="include-sample-switch">
                            {t('data_migration.ui.upload.include_sample')}
                        </Label>
                        <p className="text-xs text-muted-foreground">
                            {t('data_migration.ui.upload.include_sample_hint')}
                        </p>
                    </div>
                    <Switch
                        id="include-sample-switch"
                        checked={includeSample}
                        onCheckedChange={setIncludeSample}
                        data-testid="include-sample-switch"
                    />
                </div>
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
                                disabled={isDownloading}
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
                                disabled={isDownloading}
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

            <Collapsible open={referencesOpen} onOpenChange={setReferencesOpen}>
                <div className="flex flex-wrap items-start justify-between gap-3 rounded-xl bg-card p-4">
                    <div className="min-w-0 flex-1 space-y-0.5">
                        <p className="text-sm font-medium">
                            {t('data_migration.ui.upload.references_title')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('data_migration.ui.upload.references_hint')}
                        </p>
                    </div>
                    <CollapsibleTrigger asChild>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            data-testid="cutover-references-toggle"
                        >
                            <ChevronDown
                                className={cn(
                                    'transition-transform',
                                    referencesOpen && 'rotate-180',
                                )}
                            />
                            {referencesOpen
                                ? t('data_migration.ui.upload.references_hide')
                                : t('data_migration.ui.upload.references_show')}
                        </Button>
                    </CollapsibleTrigger>
                </div>
                {referencesOpen && (
                    <CollapsibleContent
                        className="mt-2 space-y-4 rounded-xl bg-card p-4"
                        data-testid="cutover-references-panel"
                    >
                        {referencesQuery.isLoading ? (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'data_migration.ui.upload.references_loading',
                                )}
                            </p>
                        ) : referencesQuery.isError ? (
                            <p className="text-sm text-destructive-foreground">
                                {t('data_migration.ui.upload.references_error')}
                            </p>
                        ) : references === undefined ||
                          (references.branches.length === 0 &&
                              references.warehouses.length === 0) ? (
                            <p className="text-sm text-muted-foreground">
                                {t('data_migration.ui.upload.references_empty')}
                            </p>
                        ) : (
                            <div className="space-y-4">
                                {references.branches.length > 0 && (
                                    <section className="min-w-0 space-y-2">
                                        <h3 className="text-sm font-medium">
                                            {t(
                                                'data_migration.ui.upload.references_branch_heading',
                                            )}
                                        </h3>
                                        <ul className="space-y-2">
                                            {references.branches.map(
                                                (branch) => (
                                                    <li
                                                        key={branch.id}
                                                        className="min-w-0 space-y-2 rounded-xl bg-background p-3"
                                                        data-testid={`reference-branch-${branch.id}`}
                                                    >
                                                        <p className="min-w-0 text-sm font-medium break-words">
                                                            {branch.name}
                                                        </p>
                                                        <ReferenceValue
                                                            label={t(
                                                                'data_migration.ui.upload.references_branch_ulid',
                                                            )}
                                                            value={branch.ulid}
                                                            copyText={t(
                                                                'data_migration.ui.upload.copy',
                                                            )}
                                                            copyAriaLabel={t(
                                                                'data_migration.ui.upload.copy_branch_ulid',
                                                            )}
                                                            onCopy={() =>
                                                                void copyToClipboard(
                                                                    branch.ulid,
                                                                )
                                                            }
                                                            testId={`copy-branch-ulid-${branch.id}`}
                                                        />
                                                        <ReferenceValue
                                                            label={t(
                                                                'data_migration.ui.upload.references_branch_id',
                                                            )}
                                                            value={branch.id}
                                                            copyText={t(
                                                                'data_migration.ui.upload.copy',
                                                            )}
                                                            copyAriaLabel={t(
                                                                'data_migration.ui.upload.copy_branch_id',
                                                            )}
                                                            onCopy={() =>
                                                                void copyToClipboard(
                                                                    String(
                                                                        branch.id,
                                                                    ),
                                                                )
                                                            }
                                                            testId={`copy-branch-id-${branch.id}`}
                                                        />
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    </section>
                                )}
                                {references.warehouses.length > 0 && (
                                    <section className="min-w-0 space-y-2">
                                        <h3 className="text-sm font-medium">
                                            {t(
                                                'data_migration.ui.upload.references_warehouse_heading',
                                            )}
                                        </h3>
                                        <ul className="space-y-2">
                                            {references.warehouses.map(
                                                (warehouse) => {
                                                    const branchName =
                                                        warehouse.branch_id !==
                                                        null
                                                            ? branchNames.get(
                                                                  warehouse.branch_id,
                                                              )
                                                            : undefined;

                                                    return (
                                                        <li
                                                            key={warehouse.id}
                                                            className="min-w-0 space-y-2 rounded-xl bg-background p-3"
                                                            data-testid={`reference-warehouse-${warehouse.id}`}
                                                        >
                                                            <p className="min-w-0 text-sm font-medium break-words">
                                                                {warehouse.name}
                                                            </p>
                                                            <ReferenceValue
                                                                label={t(
                                                                    'data_migration.ui.upload.references_warehouse_code',
                                                                )}
                                                                value={
                                                                    warehouse.code ??
                                                                    t(
                                                                        'data_migration.ui.upload.references_warehouse_code_empty',
                                                                    )
                                                                }
                                                                muted={
                                                                    !warehouse.code
                                                                }
                                                                copyText={t(
                                                                    'data_migration.ui.upload.copy',
                                                                )}
                                                                copyAriaLabel={t(
                                                                    'data_migration.ui.upload.copy_warehouse_code',
                                                                )}
                                                                onCopy={() => {
                                                                    if (
                                                                        warehouse.code
                                                                    ) {
                                                                        void copyToClipboard(
                                                                            warehouse.code,
                                                                        );
                                                                    }
                                                                }}
                                                                disabled={
                                                                    !warehouse.code
                                                                }
                                                                testId={`copy-warehouse-code-${warehouse.id}`}
                                                            />
                                                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                                <span className="text-xs text-muted-foreground">
                                                                    {t(
                                                                        'data_migration.ui.upload.references_warehouse_ulid',
                                                                    )}
                                                                </span>
                                                                <code className="min-w-0 flex-1 font-mono text-xs break-all tabular-nums">
                                                                    {
                                                                        warehouse.ulid
                                                                    }
                                                                </code>
                                                            </div>
                                                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                                                <span className="text-xs text-muted-foreground">
                                                                    {t(
                                                                        'data_migration.ui.upload.references_warehouse_branch',
                                                                    )}
                                                                </span>
                                                                <span className="min-w-0 flex-1 text-xs break-words">
                                                                    {branchName ??
                                                                        warehouse.branch_id ??
                                                                        '-'}
                                                                </span>
                                                            </div>
                                                        </li>
                                                    );
                                                },
                                            )}
                                        </ul>
                                    </section>
                                )}
                            </div>
                        )}
                    </CollapsibleContent>
                )}
            </Collapsible>

            <Field label={t('data_migration.ui.upload.file_label')}>
                <ChunkedFileInput
                    id="cutover-file"
                    purpose={MIGRATION_UPLOAD_PURPOSE}
                    accept=".xlsx,.csv,.txt"
                    maxMb={50}
                    value={upload}
                    onChange={handleUploadChange}
                    onFileSelect={handleFileSelect}
                    validateFile={validateSelectedFile}
                    onFileRejected={handleFileRejected}
                    disabled={create.isPending}
                    buttonLabel={t('data_migration.ui.upload.file_button')}
                    hint={t('data_migration.ui.upload.file_hint')}
                />
                {fileRejection && (
                    <Alert
                        variant="destructive"
                        className="border-destructive/30 bg-destructive-soft"
                        data-testid="cutover-file-rejected"
                    >
                        <AlertTriangle />
                        <AlertTitle>
                            {t(
                                'data_migration.ui.upload.preupload.rejected_title',
                            )}
                        </AlertTitle>
                        <AlertDescription>{fileRejection}</AlertDescription>
                    </Alert>
                )}
                {headerWarningLines.length > 0 && (
                    <Alert
                        className="border-warning bg-warning-soft text-foreground"
                        data-testid="cutover-header-warning"
                    >
                        <AlertTriangle className="text-warning" />
                        <AlertTitle>
                            {t(
                                'data_migration.ui.upload.preupload.header_warning_title',
                            )}
                        </AlertTitle>
                        <AlertDescription className="space-y-1 text-current/80">
                            <p>
                                {t(
                                    'data_migration.ui.upload.preupload.header_warning_body',
                                )}
                            </p>
                            {headerWarningLines.map((line) => (
                                <p key={line}>{line}</p>
                            ))}
                        </AlertDescription>
                    </Alert>
                )}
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
