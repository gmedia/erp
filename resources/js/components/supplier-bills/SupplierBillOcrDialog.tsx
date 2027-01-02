'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { statusBadgeVariant } from '@/lib/status-badge';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { FileText, Loader2, Upload } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

const OCR_UPLOAD_PURPOSE = 'supplier_bill_ocr_document';

interface OcrLineItem {
    description?: string | null;
    quantity?: string | number | null;
    unit_price?: string | number | null;
    amount?: string | number | null;
}

interface OcrPayload {
    vendor_name?: string | null;
    supplier_name?: string | null;
    supplier_invoice_number?: string | null;
    invoice_number?: string | null;
    invoice_date?: string | null;
    bill_date?: string | null;
    due_date?: string | null;
    currency?: string | null;
    subtotal?: string | number | null;
    tax_amount?: string | number | null;
    total?: string | number | null;
    total_amount?: string | number | null;
    po_number?: string | null;
    line_items?: OcrLineItem[] | null;
}

interface OcrJob {
    id: number;
    ulid: string;
    branch_id: number;
    driver: string;
    status: string;
    source_original_name: string;
    source_mime_type: string;
    extracted_payload_json: OcrPayload | null;
    matched_supplier_id: number | null;
    po_number?: string | null;
    applied_supplier_bill_id: number | null;
    confidence_score: string | null;
    error_code: string | null;
    error_message: string | null;
    processed_at: string | null;
    created_at: string | null;
}

interface BranchOption {
    id: number;
    name: string;
}

interface CreatedDraftBill {
    ulid: string;
    bill_number: string | null;
    status: string;
}

interface SupplierOption {
    id: number;
    name: string;
}

type Translate = (
    key: string,
    fallback: string,
    params?: Record<string, string>,
) => string;

function apiErrorMessage(
    error: unknown,
    tr: Translate,
    fallbackKey: string,
): string {
    if (isAxiosError(error)) {
        const data = error.response?.data as { message?: string } | undefined;

        if (typeof data?.message === 'string' && data.message.trim() !== '') {
            return data.message;
        }
    }

    return tr(fallbackKey, 'Unexpected error');
}

function highlightBillRow(billNumber: string | null): void {
    if (!billNumber) {
        return;
    }

    let attempts = 0;
    const findAndHighlight = () => {
        attempts += 1;
        const nodes = Array.from(
            document.querySelectorAll<HTMLElement>(
                'tbody tr, [data-testid="mobile-card"]',
            ),
        );
        const target = nodes.find((node) =>
            (node.textContent ?? '').includes(billNumber),
        );

        if (target) {
            target.setAttribute('data-highlighted', 'true');
            target.classList.add(
                'bg-accent',
                'outline-2',
                '-outline-offset-2',
                'outline-primary/60',
                'transition-colors',
            );
            target.scrollIntoView({ behavior: 'smooth', block: 'center' });
            window.setTimeout(() => {
                target.removeAttribute('data-highlighted');
                target.classList.remove(
                    'bg-accent',
                    'outline-2',
                    '-outline-offset-2',
                    'outline-primary/60',
                    'transition-colors',
                );
            }, 4000);
            return;
        }

        if (attempts < 20) {
            window.setTimeout(findAndHighlight, 150);
        }
    };

    window.setTimeout(findAndHighlight, 100);
}

function formatOcrAmount(value: unknown, currency: string): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(String(value), {
        locale: FORMAT_LOCALE,
        currency: currency || undefined,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

function jobStatusLabel(status: string, tr: Translate): string {
    switch (status) {
        case 'queued':
            return tr('ap_ocr.ui.status_queued', 'Queued');
        case 'processing':
            return tr('ap_ocr.ui.status_processing', 'Processing');
        case 'completed':
            return tr('ap_ocr.ui.status_completed', 'Completed');
        case 'failed':
            return tr('ap_ocr.ui.status_failed', 'Failed');
        default:
            return status;
    }
}

interface OcrJobCardProps {
    job: OcrJob;
    selectedSupplierId: string;
    onSupplierChange: (value: string) => void;
    onCreateDraft: () => void;
    creating: boolean;
    canCreateDraft: boolean;
    tr: Translate;
}

function OcrJobCard({
    job,
    selectedSupplierId,
    onSupplierChange,
    onCreateDraft,
    creating,
    canCreateDraft,
    tr,
}: Readonly<OcrJobCardProps>) {
    const payload = job.extracted_payload_json ?? {};
    const currency = String(payload.currency ?? 'IDR');
    const vendorName =
        payload.vendor_name ?? payload.supplier_name ?? job.po_number ?? '-';
    const invoiceNumber =
        payload.supplier_invoice_number ?? payload.invoice_number ?? '-';
    const billDate = payload.invoice_date ?? payload.bill_date ?? null;
    const total = payload.total ?? payload.total_amount ?? payload.subtotal;
    const lineItems = Array.isArray(payload.line_items)
        ? payload.line_items
        : [];
    const isApplied = job.applied_supplier_bill_id !== null;
    const needsSupplier =
        job.matched_supplier_id === null && selectedSupplierId.trim() === '';
    const createDisabled =
        !canCreateDraft ||
        creating ||
        job.status !== 'completed' ||
        isApplied ||
        needsSupplier;

    return (
        <article
            className="grid gap-3 rounded-xl bg-card p-4"
            data-testid={`ocr-job-${job.ulid}`}
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0 space-y-1">
                    <p className="truncate text-sm font-semibold">
                        {job.source_original_name}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {tr('ap_ocr.ui.driver', 'Driver')}: {job.driver}
                        {job.confidence_score
                            ? ` · ${tr('ap_ocr.ui.confidence', 'Confidence')}: ${job.confidence_score}`
                            : ''}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    <Badge variant={statusBadgeVariant(job.status)}>
                        {jobStatusLabel(job.status, tr)}
                    </Badge>
                    {isApplied ? (
                        <Badge variant="success">
                            {tr('ap_ocr.ui.applied', 'Draft bill created')}
                        </Badge>
                    ) : null}
                </div>
            </div>

            {job.status === 'failed' && job.error_message ? (
                <p className="text-xs text-destructive-foreground" role="alert">
                    {job.error_code
                        ? `${tr('ap_ocr.ui.error_code', 'Error code')}: ${job.error_code} · `
                        : ''}
                    {job.error_message}
                </p>
            ) : null}

            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.supplier_name', 'Supplier')}
                    </p>
                    <p className="truncate text-sm font-medium">{vendorName}</p>
                </div>
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.invoice_number', 'Invoice number')}
                    </p>
                    <p className="truncate text-sm font-medium">
                        {invoiceNumber}
                    </p>
                </div>
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.bill_date', 'Bill date')}
                    </p>
                    <p className="text-sm">
                        {formatDateByRegionalSettings(billDate)}
                    </p>
                </div>
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.due_date', 'Due date')}
                    </p>
                    <p className="text-sm">
                        {formatDateByRegionalSettings(payload.due_date)}
                    </p>
                </div>
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.currency', 'Currency')}
                    </p>
                    <p className="text-sm">{currency}</p>
                </div>
                <div className="min-w-0">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.total_amount', 'Total amount')}
                    </p>
                    <p className="text-right text-sm font-semibold tabular-nums sm:text-left">
                        {formatOcrAmount(total, currency)}
                    </p>
                </div>
            </div>

            {job.matched_supplier_id === null ? (
                <div className="grid gap-1.5">
                    <Label
                        htmlFor={`ocr-supplier-${job.ulid}`}
                        className="text-xs"
                    >
                        {tr('ap_ocr.ui.supplier_override', 'Supplier override')}
                    </Label>
                    <p className="text-xs text-muted-foreground">
                        {tr(
                            'ap_ocr.ui.unmatched_supplier',
                            'No supplier matched automatically',
                        )}
                    </p>
                    <AsyncSelect<SupplierOption>
                        value={selectedSupplierId || undefined}
                        onValueChange={onSupplierChange}
                        url="/api/suppliers"
                        label={tr(
                            'ap_ocr.ui.supplier_override',
                            'Supplier override',
                        )}
                        placeholder={tr(
                            'ap_ocr.ui.supplier_override_placeholder',
                            'Select supplier',
                        )}
                        className="max-w-md"
                    />
                </div>
            ) : (
                <div className="grid gap-1">
                    <p className="text-[11px] text-muted-foreground uppercase">
                        {tr('ap_ocr.ui.matched_supplier', 'Matched supplier')}
                    </p>
                    <p className="text-sm font-medium">{vendorName}</p>
                </div>
            )}

            <div className="grid gap-1.5">
                <p className="text-xs font-semibold">
                    {tr('ap_ocr.ui.line_items', 'Line items')}
                </p>
                {lineItems.length === 0 ? (
                    <p className="text-xs text-muted-foreground">
                        {tr(
                            'ap_ocr.ui.no_line_items',
                            'No line items extracted.',
                        )}
                    </p>
                ) : (
                    <Table edgeFade={false} className="text-xs">
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {tr(
                                        'ap_ocr.ui.line_item_description',
                                        'Description',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr('ap_ocr.ui.line_item_qty', 'Qty')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr(
                                        'ap_ocr.ui.line_item_unit_price',
                                        'Unit price',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {tr('ap_ocr.ui.line_item_amount', 'Amount')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lineItems.map((item, index) => (
                                <TableRow key={`${job.ulid}-line-${index}`}>
                                    <TableCell className="whitespace-normal">
                                        {item.description ?? '-'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {item.quantity ?? '-'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatOcrAmount(
                                            item.unit_price,
                                            currency,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatOcrAmount(item.amount, currency)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </div>

            {canCreateDraft ? (
                <div className="flex flex-wrap items-center justify-end gap-2">
                    <Button
                        type="button"
                        size="sm"
                        onClick={onCreateDraft}
                        disabled={createDisabled}
                        data-testid={`ocr-create-draft-${job.ulid}`}
                    >
                        {creating ? (
                            <Loader2 className="size-3.5 animate-spin" />
                        ) : (
                            <FileText className="size-3.5" />
                        )}
                        {creating
                            ? tr(
                                  'ap_ocr.ui.creating_draft_bill',
                                  'Creating draft bill...',
                              )
                            : tr(
                                  'ap_ocr.ui.create_draft_bill',
                                  'Create Draft Bill',
                              )}
                    </Button>
                </div>
            ) : null}
        </article>
    );
}

interface SupplierBillOcrDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

export function SupplierBillOcrDialog({
    open,
    onOpenChange,
}: Readonly<SupplierBillOcrDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const tr: Translate = (key, fallback, params) =>
        translateOr(t, key, fallback, params);
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);
    const [uploadKey, setUploadKey] = useState(0);
    const [branchId, setBranchId] = useState('');
    const [supplierByJob, setSupplierByJob] = useState<Record<string, string>>(
        {},
    );
    const [creatingJobUlid, setCreatingJobUlid] = useState<string | null>(null);

    const branchesQuery = useQuery({
        queryKey: ['branches', 'supplier-bill-ocr-options'],
        queryFn: async () => {
            const response = await axios.get<
                { data?: BranchOption[] } | BranchOption[]
            >('/api/branches', { params: { per_page: 100 } });
            const rows = Array.isArray(response.data)
                ? response.data
                : (response.data.data ?? []);

            return rows;
        },
        enabled: open,
        staleTime: 5 * 60 * 1000,
    });

    const jobsQuery = useQuery({
        queryKey: ['supplier-bill-ocr-jobs'],
        queryFn: async () => {
            const response = await axios.get<{ data?: OcrJob[] }>(
                '/api/supplier-bill-ocr-jobs',
                { params: { per_page: 20 } },
            );

            return response.data.data ?? [];
        },
        enabled: open,
    });

    const branches = branchesQuery.data ?? [];
    const effectiveBranchId =
        branchId ||
        (branches[0]?.id !== undefined ? String(branches[0].id) : '');

    const uploadMutation = useMutation({
        mutationFn: async () => {
            if (!upload) {
                throw new Error('missing upload');
            }

            const response = await axios.post<{ data: OcrJob }>(
                '/api/supplier-bill-ocr-jobs',
                {
                    upload_id: upload.uploadId,
                    branch_id: effectiveBranchId
                        ? Number(effectiveBranchId)
                        : undefined,
                },
            );

            return response.data.data;
        },
        onSuccess: () => {
            toast.success(
                tr(
                    'ap_ocr.ui.upload_submitted',
                    'OCR job queued for extraction.',
                ),
            );
            setUpload(null);
            setUploadKey((value) => value + 1);
            void queryClient.invalidateQueries({
                queryKey: ['supplier-bill-ocr-jobs'],
            });
        },
        onError: (error) => {
            toast.error(
                tr(
                    'ap_ocr.ui.upload_failed',
                    'Failed to start OCR extraction.',
                ),
                {
                    description: apiErrorMessage(
                        error,
                        tr,
                        'ap_ocr.ui.upload_failed',
                    ),
                },
            );
        },
    });

    const draftMutation = useMutation({
        mutationFn: async ({
            job,
            supplierId,
        }: {
            job: OcrJob;
            supplierId?: string;
        }) => {
            const body: Record<string, number> = {};

            if (supplierId && supplierId.trim() !== '') {
                body.supplier_id = Number(supplierId);
            }

            const response = await axios.post<{ data: CreatedDraftBill }>(
                `/api/supplier-bill-ocr-jobs/${job.ulid}/create-draft-bill`,
                body,
            );

            return response.data.data;
        },
        onSuccess: (bill) => {
            toast.success(
                tr(
                    'ap_ocr.ui.draft_created',
                    'Draft supplier bill {bill_number} created.',
                    { bill_number: bill.bill_number ?? '' },
                ),
            );
            setCreatingJobUlid(null);
            void queryClient.invalidateQueries({
                queryKey: ['supplier-bill-ocr-jobs'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['supplier-bills'],
            });
            onOpenChange(false);
            highlightBillRow(bill.bill_number);
        },
        onError: (error) => {
            setCreatingJobUlid(null);
            toast.error(
                tr(
                    'ap_ocr.ui.draft_failed',
                    'Failed to create draft supplier bill.',
                ),
                {
                    description: apiErrorMessage(
                        error,
                        tr,
                        'ap_ocr.ui.draft_failed',
                    ),
                },
            );
        },
    });

    const handleCreateDraft = (job: OcrJob) => {
        const selectedSupplierId = supplierByJob[job.ulid] ?? '';

        if (job.matched_supplier_id === null && selectedSupplierId === '') {
            toast.error(
                tr(
                    'ap_ocr.ui.supplier_required',
                    'Select a supplier before creating the draft bill.',
                ),
            );
            return;
        }

        setCreatingJobUlid(job.ulid);
        draftMutation.mutate({
            job,
            supplierId: selectedSupplierId || undefined,
        });
    };

    const jobs = jobsQuery.data ?? [];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90dvh] overflow-y-auto sm:max-w-4xl"
            >
                <DialogHeader>
                    <DialogTitle>
                        {tr(
                            'ap_ocr.ui.title',
                            'Supplier Bill OCR Upload & Prefill',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {tr(
                            'ap_ocr.ui.description',
                            'Upload a supplier invoice document, review extracted fields, and create a draft supplier bill.',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-5 py-2">
                    <section className="grid gap-3 rounded-xl bg-card p-4">
                        <div className="space-y-1">
                            <h3 className="text-sm font-semibold">
                                {tr(
                                    'ap_ocr.ui.upload_title',
                                    'Upload OCR Document',
                                )}
                            </h3>
                            <p className="text-xs text-muted-foreground">
                                {tr(
                                    'ap_ocr.ui.upload_hint',
                                    'PDF or image up to 10 MB. Uploaded in chunks and stored privately.',
                                )}
                            </p>
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="supplier-bill-ocr-branch">
                                    {tr('ap_ocr.ui.branch_label', 'Branch')}
                                </Label>
                                <Select
                                    value={effectiveBranchId}
                                    onValueChange={setBranchId}
                                    disabled={
                                        branchesQuery.isLoading ||
                                        branches.length === 0
                                    }
                                >
                                    <SelectTrigger
                                        id="supplier-bill-ocr-branch"
                                        aria-label={tr(
                                            'ap_ocr.ui.branch_label',
                                            'Branch',
                                        )}
                                    >
                                        <SelectValue
                                            placeholder={tr(
                                                'ap_ocr.ui.branch_placeholder',
                                                'Select branch',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {branches.map((branch) => (
                                            <SelectItem
                                                key={branch.id}
                                                value={String(branch.id)}
                                            >
                                                {branch.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="supplier-bill-ocr-file">
                                    {tr(
                                        'ap_ocr.ui.file_label',
                                        'Invoice document',
                                    )}
                                </Label>
                                <ChunkedFileInput
                                    key={uploadKey}
                                    id="supplier-bill-ocr-file"
                                    purpose={OCR_UPLOAD_PURPOSE}
                                    value={upload}
                                    accept=".pdf,.png,.jpg,.jpeg,.webp"
                                    onChange={setUpload}
                                />
                            </div>
                        </div>
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => uploadMutation.mutate()}
                                disabled={
                                    !upload ||
                                    uploadMutation.isPending ||
                                    effectiveBranchId === ''
                                }
                                data-testid="supplier-bill-ocr-submit"
                            >
                                {uploadMutation.isPending ? (
                                    <Loader2 className="size-3.5 animate-spin" />
                                ) : (
                                    <Upload className="size-3.5" />
                                )}
                                {uploadMutation.isPending
                                    ? tr('ap_ocr.ui.uploading', 'Uploading...')
                                    : tr(
                                          'ap_ocr.ui.submit_upload',
                                          'Start OCR Extraction',
                                      )}
                            </Button>
                        </div>
                    </section>

                    <section className="grid gap-3">
                        <h3 className="text-sm font-semibold">
                            {tr('ap_ocr.ui.jobs_title', 'Recent OCR Jobs')}
                        </h3>
                        {jobsQuery.isLoading ? (
                            <p className="text-sm text-muted-foreground">
                                {tr(
                                    'ap_ocr.ui.jobs_loading',
                                    'Loading OCR jobs...',
                                )}
                            </p>
                        ) : null}
                        {jobsQuery.isError ? (
                            <p
                                className="text-sm text-destructive-foreground"
                                role="alert"
                            >
                                {tr(
                                    'ap_ocr.ui.jobs_load_failed',
                                    'Failed to load OCR jobs.',
                                )}
                            </p>
                        ) : null}
                        {!jobsQuery.isLoading &&
                        !jobsQuery.isError &&
                        jobs.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {tr('ap_ocr.ui.jobs_empty', 'No OCR jobs yet.')}
                            </p>
                        ) : null}
                        <div className="grid gap-3">
                            {jobs.map((job) => (
                                <OcrJobCard
                                    key={job.ulid}
                                    job={job}
                                    selectedSupplierId={
                                        supplierByJob[job.ulid] ?? ''
                                    }
                                    onSupplierChange={(value) =>
                                        setSupplierByJob((current) => ({
                                            ...current,
                                            [job.ulid]: value,
                                        }))
                                    }
                                    onCreateDraft={() => handleCreateDraft(job)}
                                    creating={creatingJobUlid === job.ulid}
                                    canCreateDraft={can('supplier_bill.create')}
                                    tr={tr}
                                />
                            ))}
                        </div>
                    </section>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function SupplierBillOcrToolbarButton() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [open, setOpen] = useState(false);

    if (!can('supplier_bill.ocr')) {
        return null;
    }

    const label = translateOr(t, 'ap_ocr.ui.button', 'OCR Upload & Prefill');

    return (
        <>
            <Tooltip>
                <TooltipTrigger asChild>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        aria-label={label}
                        data-testid="supplier-bill-ocr-open"
                        onClick={() => setOpen(true)}
                    >
                        <FileText className="size-4" />
                    </Button>
                </TooltipTrigger>
                <TooltipContent>{label}</TooltipContent>
            </Tooltip>
            <SupplierBillOcrDialog open={open} onOpenChange={setOpen} />
        </>
    );
}
