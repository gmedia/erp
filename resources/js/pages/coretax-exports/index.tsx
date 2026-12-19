'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import { LabelText, TranslatedText } from '@/components/common/TranslatedText';
import { CoretaxBatchCreateDialog } from '@/components/coretax/CoretaxBatchCreateDialog';
import {
    canDownloadCoretaxBatch,
    canValidateCoretaxBatch,
} from '@/components/coretax/coretaxBatchGate';
import { CoretaxSchemaValidationDialog } from '@/components/coretax/CoretaxSchemaValidationDialog';
import { U6ApprovalDialog } from '@/components/tax/U6ApprovalDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useApproveCoretaxTemplateU6 } from '@/hooks/useApproveCoretaxTemplateU6';
import { useCoretaxBatchDownload } from '@/hooks/useCoretaxBatchDownload';
import { useCoretaxExportTemplates } from '@/hooks/useCoretaxExportTemplates';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useValidateCoretaxBatch } from '@/hooks/useValidateCoretaxBatch';
import AppLayout from '@/layouts/app-layout';
import {
    type ApproveTaxRuleU6FormData,
    type CoretaxExportBatch,
    type CoretaxExportBatchFormData,
    type CoretaxExportTemplate,
} from '@/types/tax';
import {
    createDateColumn,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { translateOr } from '@/utils/i18nFallback';
import { type ColumnDef } from '@tanstack/react-table';
import { Download, FileCheck2 } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const BATCH_ENDPOINT = '/api/coretax-exports';
const BATCH_QUERY_KEY = ['coretax-exports'];

function BatchModeBadge({ isSimulation }: Readonly<{ isSimulation: boolean }>) {
    return (
        <Badge variant={isSimulation ? 'outline' : 'secondary'}>
            <TranslatedText
                k={
                    isSimulation
                        ? 'coretax_exports.mode_simulation'
                        : 'coretax_exports.mode_production'
                }
                fallback={isSimulation ? 'Simulation' : 'Production'}
            />
        </Badge>
    );
}

function BatchDownloadButton({
    batch,
    disabled,
    onDownload,
}: Readonly<{
    batch: CoretaxExportBatch;
    disabled: boolean;
    onDownload: (batch: CoretaxExportBatch) => void;
}>) {
    const { t } = useTranslation();
    const enabled = canDownloadCoretaxBatch(batch);

    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            disabled={disabled || !enabled}
            onClick={() => onDownload(batch)}
            aria-label={translateOr(t, 'coretax_exports.download', 'Download')}
        >
            <Download className="size-4" />
        </Button>
    );
}

function BatchValidateButton({
    batch,
    disabled,
    onValidate,
}: Readonly<{
    batch: CoretaxExportBatch;
    disabled: boolean;
    onValidate: (batch: CoretaxExportBatch) => void;
}>) {
    const { t } = useTranslation();
    const enabled = canValidateCoretaxBatch(batch);

    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            disabled={disabled || !enabled}
            onClick={() => onValidate(batch)}
            aria-label={translateOr(
                t,
                'coretax_export.validate_action',
                'Validate XML schema',
            )}
            data-testid="coretax-validate-schema"
        >
            <FileCheck2 className="size-4" />
        </Button>
    );
}

function BatchesTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('coretax_export.create');
    const download = useCoretaxBatchDownload();
    const {
        mutate: validateBatch,
        reset: resetValidation,
        isPending: isValidationPending,
        data: validationData,
        error: validationError,
    } = useValidateCoretaxBatch();
    const [validationTarget, setValidationTarget] =
        useState<CoretaxExportBatch | null>(null);

    const handleValidate = useCallback(
        (batch: CoretaxExportBatch) => {
            resetValidation();
            setValidationTarget(batch);
            validateBatch(batch);
        },
        [resetValidation, validateBatch],
    );

    const handleValidationOpenChange = useCallback(
        (open: boolean) => {
            if (!open) {
                setValidationTarget(null);
                resetValidation();
            }
        },
        [resetValidation],
    );

    const handleValidationRetry = useCallback(() => {
        if (validationTarget) {
            resetValidation();
            validateBatch(validationTarget);
        }
    }, [resetValidation, validateBatch, validationTarget]);

    const crud = useCrudPage<CoretaxExportBatch, CoretaxExportBatchFormData>({
        entityName: 'Coretax Export Batch',
        toastEntityName: t('page.coretax_exports.title'),
        apiEndpoint: BATCH_ENDPOINT,
        queryKey: BATCH_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: () => '',
    });

    const columns = useMemo<ColumnDef<CoretaxExportBatch>[]>(
        () => [
            createTextColumn<CoretaxExportBatch>({
                accessorKey: 'batch_number',
                label: { key: 'column.batch_number', fallback: 'Batch number' },
                primary: true,
                mobile: 'title',
                description: (row) => row.export_type,
            }),
            createDateColumn<CoretaxExportBatch>({
                accessorKey: 'completed_at',
                label: { key: 'column.completed_at', fallback: 'Completed at' },
                mobile: 'detail',
            }),
            {
                id: 'mode',
                accessorFn: (row) =>
                    row.is_simulation ? 'simulation' : 'production',
                header: () => (
                    <LabelText
                        label={{ key: 'column.mode', fallback: 'Mode' }}
                    />
                ),
                meta: {
                    mobile: 'badge',
                    mobileLabel: { key: 'column.mode', fallback: 'Mode' },
                },
                cell: ({ row }) => (
                    <BatchModeBadge isSimulation={row.original.is_simulation} />
                ),
            },
            createStatusBadgeColumn<CoretaxExportBatch>({
                accessorKey: 'status',
                label: { key: 'column.status', fallback: 'Status' },
                mobile: 'badge',
            }),
            {
                id: 'checksum_sha256',
                accessorFn: (row) => row.checksum_sha256 ?? '',
                header: () => (
                    <LabelText
                        label={{ key: 'column.checksum', fallback: 'Checksum' }}
                    />
                ),
                cell: ({ row }) => (
                    <code className="text-xs">
                        {row.original.checksum_sha256
                            ? row.original.checksum_sha256.slice(0, 12)
                            : '-'}
                    </code>
                ),
            },
            {
                id: 'download',
                header: () => null,
                meta: {
                    mobile: 'detail',
                    mobileLabel: {
                        key: 'coretax_export.validate_actions',
                        fallback: 'Actions',
                    },
                },
                cell: ({ row }) => (
                    <div className="flex items-center gap-1">
                        <BatchDownloadButton
                            batch={row.original}
                            disabled={download.isPending}
                            onDownload={(batch) => download.mutate(batch)}
                        />
                        <BatchValidateButton
                            batch={row.original}
                            disabled={isValidationPending}
                            onValidate={handleValidate}
                        />
                    </div>
                ),
            },
        ],
        [download, handleValidate, isValidationPending],
    );

    const filterFields: FieldDescriptor[] = createSimpleEntityFilterFields({
        key: 'page.coretax_exports.search_placeholder',
        fallback: 'Search batch number...',
    });

    return (
        <>
            <DataTable<CoretaxExportBatch>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={crud.handleFilterChange}
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                entityName={t('page.coretax_exports.title')}
                exportEndpoint=""
                onAdd={canCreate ? crud.handleAdd : undefined}
            />

            <CoretaxBatchCreateDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating}
            />

            <CoretaxSchemaValidationDialog
                open={validationTarget !== null}
                onOpenChange={handleValidationOpenChange}
                batch={validationTarget}
                result={validationData ?? null}
                error={validationError}
                isLoading={isValidationPending}
                onRetry={handleValidationRetry}
            />
        </>
    );
}

function TemplatesTab() {
    const { can } = usePermissions();
    const canApproveU6 = can('tax_master.approve_u6');
    const templates = useCoretaxExportTemplates();
    const [u6Target, setU6Target] = useState<CoretaxExportTemplate | null>(
        null,
    );
    const approveU6 = useApproveCoretaxTemplateU6(() => setU6Target(null));
    const rows = templates.data ?? [];

    return (
        <>
            <div className="flex flex-col gap-2">
                {rows.map((template) => (
                    <div
                        key={template.ulid}
                        className="flex flex-col gap-2 rounded-md border p-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div className="flex flex-col gap-1">
                            <span className="font-medium">{template.name}</span>
                            <span className="text-xs text-muted-foreground">
                                {template.code} · {template.export_type} ·{' '}
                                {template.schema_version}
                            </span>
                            {template.consultant_license_ref && (
                                <span className="text-xs text-muted-foreground">
                                    {template.consultant_license_ref}
                                </span>
                            )}
                        </div>
                        <div className="flex items-center gap-2">
                            <Badge
                                variant={
                                    template.is_u6_approved
                                        ? 'success'
                                        : 'warning'
                                }
                            >
                                <TranslatedText
                                    k={
                                        template.is_u6_approved
                                            ? 'coretax_exports.u6_approved'
                                            : 'coretax_exports.u6_pending'
                                    }
                                    fallback={
                                        template.is_u6_approved
                                            ? 'U6 approved'
                                            : 'U6 pending'
                                    }
                                />
                            </Badge>
                            {canApproveU6 && !template.is_u6_approved && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => setU6Target(template)}
                                >
                                    <TranslatedText
                                        k="tax_master.approve_u6_action"
                                        fallback="Approve U6"
                                    />
                                </Button>
                            )}
                        </div>
                    </div>
                ))}
            </div>

            <U6ApprovalDialog<CoretaxExportTemplate>
                open={u6Target !== null}
                onOpenChange={(open) => !open && setU6Target(null)}
                entity={u6Target}
                textPrefix="form_fields.coretax_export_templates"
                titleKey="u6_title"
                titleFallback="Approve export template (U6)"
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

export default function CoretaxExportsPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.coretax_exports.title');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/coretax-exports' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.coretax_exports.description')}
                    />
                    <Tabs defaultValue="batches">
                        <TabsList>
                            <TabsTrigger value="batches">
                                <TranslatedText
                                    k="coretax_exports.tab_batches"
                                    fallback="Export batches"
                                />
                            </TabsTrigger>
                            <TabsTrigger value="templates">
                                <TranslatedText
                                    k="coretax_exports.tab_templates"
                                    fallback="Templates & U6"
                                />
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="batches">
                            <BatchesTab />
                        </TabsContent>
                        <TabsContent value="templates">
                            <TemplatesTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
