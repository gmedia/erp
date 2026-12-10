import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import {
    useSubmitVendorBill,
    useVendorPurchaseOrder,
    useVendorPurchaseOrders,
} from '@/hooks/usePortalVendor';
import portalApi from '@/lib/portal-api';
import {
    buildVendorBillPayload,
    extractPortalErrorMessage,
    extractPortalFieldErrors,
    isPortalDateRangeValid,
    isPortalPercent,
    isPositivePortalDecimal,
    isValidPortalDecimal,
    PORTAL_UPLOAD_CHUNK_SIZE,
    PORTAL_VENDOR_UPLOAD_BASE_PATH,
    VENDOR_BILL_ATTACHMENT_ACCEPT,
    VENDOR_BILL_ATTACHMENT_MAX_MB,
    VENDOR_BILL_ATTACHMENT_PURPOSE,
} from '@/lib/portal-vendor';
import { LoaderCircle, Upload } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

interface PortalSubmitBillDialogProps {
    open: boolean;
    onClose: () => void;
}

interface BillLineState {
    quantity: string;
    unitPrice: string;
    discountPercent: string;
    taxPercent: string;
}

function localDateIso(date: Date = new Date()): string {
    const offset = date.getTimezoneOffset();

    return new Date(date.getTime() - offset * 60_000)
        .toISOString()
        .slice(0, 10);
}

function localDatePlusDays(days: number): string {
    const date = new Date();
    date.setDate(date.getDate() + days);

    return localDateIso(date);
}

export function PortalSubmitBillDialog({
    open,
    onClose,
}: Readonly<PortalSubmitBillDialogProps>) {
    const { t } = useTranslation();
    const purchaseOrders = useVendorPurchaseOrders(1, 100, open);
    const [purchaseOrderUlid, setPurchaseOrderUlid] = useState('');
    const detail = useVendorPurchaseOrder(purchaseOrderUlid || null);
    const submitBill = useSubmitVendorBill();

    const [supplierInvoiceNumber, setSupplierInvoiceNumber] = useState('');
    const [supplierInvoiceDate, setSupplierInvoiceDate] = useState('');
    const [billDate, setBillDate] = useState(localDateIso());
    const [dueDate, setDueDate] = useState(localDatePlusDays(30));
    const [paymentTerms, setPaymentTerms] = useState('');
    const [notes, setNotes] = useState('');
    const [lines, setLines] = useState<Record<number, BillLineState>>({});
    const [attachment, setAttachment] = useState<ChunkedUploadResult | null>(
        null,
    );
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        setPurchaseOrderUlid('');
        setSupplierInvoiceNumber('');
        setSupplierInvoiceDate(localDateIso());
        setBillDate(localDateIso());
        setDueDate(localDatePlusDays(30));
        setPaymentTerms('');
        setNotes('');
        setLines({});
        setAttachment(null);
        setFieldErrors({});
        setFormError(null);
    }, [open]);

    useEffect(() => {
        if (!detail.data) {
            return;
        }

        const nextLines: Record<number, BillLineState> = {};

        for (const item of detail.data.items) {
            nextLines[item.id] = {
                quantity: item.quantity,
                unitPrice: item.unit_price,
                discountPercent: item.discount_percent,
                taxPercent: item.tax_percent,
            };
        }

        setLines(nextLines);
        setPaymentTerms(detail.data.payment_terms ?? '');
    }, [detail.data]);

    const selectedPurchaseOrders = useMemo(
        () => purchaseOrders.data?.data ?? [],
        [purchaseOrders.data],
    );

    const selectedLines = useMemo(
        () =>
            Object.entries(lines)
                .map(([itemId, line]) => ({
                    purchaseOrderItemId: Number(itemId),
                    ...line,
                }))
                .filter((line) => isPositivePortalDecimal(line.quantity)),
        [lines],
    );

    const updateLine = (itemId: number, patch: Partial<BillLineState>) => {
        setLines((current) => {
            const existing = current[itemId];

            if (!existing) {
                return current;
            }

            return {
                ...current,
                [itemId]: {
                    ...existing,
                    ...patch,
                },
            };
        });
    };

    const validate = (): Record<string, string> => {
        const errors: Record<string, string> = {};

        if (!purchaseOrderUlid) {
            errors.purchase_order_id = t('portal_vendor.error_po_required');
        }

        if (supplierInvoiceNumber.trim() === '') {
            errors.supplier_invoice_number = t(
                'portal_vendor.error_invoice_required',
            );
        }

        if (!isPortalDateRangeValid(billDate, dueDate)) {
            errors.due_date = t('portal_vendor.error_due_date');
        }

        if (selectedLines.length === 0) {
            errors.items = t('portal_vendor.error_items_required');
        }

        for (const line of selectedLines) {
            if (
                !isValidPortalDecimal(line.quantity) ||
                !isValidPortalDecimal(line.unitPrice) ||
                !isValidPortalDecimal(line.discountPercent) ||
                !isValidPortalDecimal(line.taxPercent)
            ) {
                errors.items = t('portal_vendor.error_decimal');
                break;
            }

            if (
                !isPortalPercent(line.discountPercent) ||
                !isPortalPercent(line.taxPercent)
            ) {
                errors.items = t('portal_vendor.error_percent_range');
                break;
            }
        }

        if (!attachment) {
            errors.attachment_upload_id = t(
                'portal_vendor.error_attachment_required',
            );
        }

        return errors;
    };

    const handleSubmit = () => {
        const errors = validate();
        setFieldErrors(errors);
        setFormError(null);

        if (Object.keys(errors).length > 0) {
            return;
        }

        if (!detail.data || !attachment) {
            return;
        }

        const payload = buildVendorBillPayload({
            purchaseOrderId: detail.data.id,
            supplierInvoiceNumber,
            supplierInvoiceDate,
            billDate,
            dueDate,
            paymentTerms,
            notes,
            attachmentUploadId: attachment.uploadId,
            items: selectedLines.map((line) => ({
                purchaseOrderItemId: line.purchaseOrderItemId,
                quantity: line.quantity,
                unitPrice: line.unitPrice,
                discountPercent: line.discountPercent,
                taxPercent: line.taxPercent,
            })),
        });

        submitBill.mutate(payload, {
            onSuccess: (bill) => {
                toast.success(
                    t('portal_vendor.bill_submitted', {
                        number: bill.bill_number,
                    }),
                );
                onClose();
            },
            onError: (error) => {
                setFieldErrors(extractPortalFieldErrors(error));
                setFormError(extractPortalErrorMessage(error));
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-dvh gap-3 p-4 sm:max-w-4xl"
            >
                <DialogHeader>
                    <DialogTitle>{t('portal_vendor.submit_bill')}</DialogTitle>
                    <DialogDescription>
                        {t('portal_vendor.submit_bill_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto">
                    {formError ? (
                        <Alert variant="destructive">
                            <AlertTitle>
                                {t('portal_vendor.submit_failed')}
                            </AlertTitle>
                            <AlertDescription>{formError}</AlertDescription>
                        </Alert>
                    ) : null}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-po">
                                {t('portal_vendor.purchase_order')}
                            </Label>
                            <Select
                                value={purchaseOrderUlid}
                                onValueChange={(value) => {
                                    setPurchaseOrderUlid(value);
                                    setLines({});
                                    setFieldErrors({});
                                }}
                            >
                                <SelectTrigger
                                    id="portal-bill-po"
                                    aria-invalid={
                                        fieldErrors.purchase_order_id
                                            ? true
                                            : undefined
                                    }
                                >
                                    <SelectValue
                                        placeholder={t(
                                            'portal_vendor.select_po',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {selectedPurchaseOrders.map(
                                        (purchaseOrder) => (
                                            <SelectItem
                                                key={purchaseOrder.ulid}
                                                value={purchaseOrder.ulid}
                                            >
                                                {purchaseOrder.po_number}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <InputError
                                message={fieldErrors.purchase_order_id}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-invoice">
                                {t('portal_vendor.supplier_invoice_number')}
                            </Label>
                            <Input
                                id="portal-bill-invoice"
                                value={supplierInvoiceNumber}
                                aria-invalid={
                                    fieldErrors.supplier_invoice_number
                                        ? true
                                        : undefined
                                }
                                onChange={(event) =>
                                    setSupplierInvoiceNumber(event.target.value)
                                }
                            />
                            <InputError
                                message={fieldErrors.supplier_invoice_number}
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-invoice-date">
                                {t('portal_vendor.supplier_invoice_date')}
                            </Label>
                            <Input
                                id="portal-bill-invoice-date"
                                type="date"
                                value={supplierInvoiceDate}
                                onChange={(event) =>
                                    setSupplierInvoiceDate(event.target.value)
                                }
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-payment-terms">
                                {t('portal_vendor.payment_terms')}
                            </Label>
                            <Input
                                id="portal-bill-payment-terms"
                                value={paymentTerms}
                                onChange={(event) =>
                                    setPaymentTerms(event.target.value)
                                }
                            />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-date">
                                {t('portal_vendor.bill_date')}
                            </Label>
                            <Input
                                id="portal-bill-date"
                                type="date"
                                value={billDate}
                                aria-invalid={
                                    fieldErrors.bill_date ? true : undefined
                                }
                                onChange={(event) =>
                                    setBillDate(event.target.value)
                                }
                            />
                            <InputError message={fieldErrors.bill_date} />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="portal-bill-due-date">
                                {t('portal_vendor.due_date')}
                            </Label>
                            <Input
                                id="portal-bill-due-date"
                                type="date"
                                value={dueDate}
                                aria-invalid={
                                    fieldErrors.due_date ? true : undefined
                                }
                                onChange={(event) =>
                                    setDueDate(event.target.value)
                                }
                            />
                            <InputError message={fieldErrors.due_date} />
                        </div>
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <Label>{t('portal_vendor.bill_lines')}</Label>
                            {detail.isLoading ? (
                                <LoaderCircle
                                    className="size-3.5 animate-spin text-muted-foreground"
                                    aria-hidden="true"
                                />
                            ) : null}
                        </div>

                        {!purchaseOrderUlid ? (
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.select_po_hint')}
                            </p>
                        ) : detail.isLoading ? (
                            <Skeleton className="h-32 w-full bg-muted" />
                        ) : detail.data ? (
                            <div className="rounded-xl bg-secondary p-2">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('portal_vendor.product')}
                                            </TableHead>
                                            <TableHead className="w-24">
                                                {t('portal_vendor.quantity')}
                                            </TableHead>
                                            <TableHead className="w-28">
                                                {t('portal_vendor.unit_price')}
                                            </TableHead>
                                            <TableHead className="w-20">
                                                {t('portal_vendor.discount')}
                                            </TableHead>
                                            <TableHead className="w-20">
                                                {t('portal_vendor.tax')}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {detail.data.items.map((item) => {
                                            const line = lines[item.id];

                                            if (!line) {
                                                return null;
                                            }

                                            return (
                                                <TableRow key={item.id}>
                                                    <TableCell>
                                                        <p className="font-medium">
                                                            {item.product_name ??
                                                                '-'}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground">
                                                            {item.unit ?? '-'}
                                                        </p>
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="0.01"
                                                            value={
                                                                line.quantity
                                                            }
                                                            aria-label={t(
                                                                'portal_vendor.quantity_for',
                                                                {
                                                                    product:
                                                                        item.product_name ??
                                                                        '',
                                                                },
                                                            )}
                                                            onChange={(event) =>
                                                                updateLine(
                                                                    item.id,
                                                                    {
                                                                        quantity:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="0.01"
                                                            value={
                                                                line.unitPrice
                                                            }
                                                            aria-label={t(
                                                                'portal_vendor.unit_price_for',
                                                                {
                                                                    product:
                                                                        item.product_name ??
                                                                        '',
                                                                },
                                                            )}
                                                            onChange={(event) =>
                                                                updateLine(
                                                                    item.id,
                                                                    {
                                                                        unitPrice:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            max="100"
                                                            step="0.01"
                                                            value={
                                                                line.discountPercent
                                                            }
                                                            aria-label={t(
                                                                'portal_vendor.discount_for',
                                                                {
                                                                    product:
                                                                        item.product_name ??
                                                                        '',
                                                                },
                                                            )}
                                                            onChange={(event) =>
                                                                updateLine(
                                                                    item.id,
                                                                    {
                                                                        discountPercent:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            max="100"
                                                            step="0.01"
                                                            value={
                                                                line.taxPercent
                                                            }
                                                            aria-label={t(
                                                                'portal_vendor.tax_for',
                                                                {
                                                                    product:
                                                                        item.product_name ??
                                                                        '',
                                                                },
                                                            )}
                                                            onChange={(event) =>
                                                                updateLine(
                                                                    item.id,
                                                                    {
                                                                        taxPercent:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
                            </div>
                        ) : (
                            <p className="text-xs text-destructive-foreground">
                                {extractPortalErrorMessage(detail.error)}
                            </p>
                        )}
                        <InputError message={fieldErrors.items} />
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="portal-bill-notes">
                            {t('portal_vendor.notes')}
                        </Label>
                        <Textarea
                            id="portal-bill-notes"
                            rows={3}
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                        />
                    </div>

                    <div className="space-y-1.5">
                        <Label>{t('portal_vendor.attachment')}</Label>
                        <ChunkedFileInput
                            id="portal-bill-attachment"
                            purpose={VENDOR_BILL_ATTACHMENT_PURPOSE}
                            basePath={PORTAL_VENDOR_UPLOAD_BASE_PATH}
                            client={portalApi}
                            chunkSize={PORTAL_UPLOAD_CHUNK_SIZE}
                            maxMb={VENDOR_BILL_ATTACHMENT_MAX_MB}
                            accept={VENDOR_BILL_ATTACHMENT_ACCEPT}
                            value={attachment}
                            onChange={setAttachment}
                            hint={t('portal_vendor.attachment_hint')}
                            buttonLabel={t('portal_vendor.attachment_choose')}
                        />
                        <InputError
                            message={fieldErrors.attachment_upload_id}
                        />
                    </div>
                </div>

                <DialogFooter className="shrink-0 gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={submitBill.isPending}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={handleSubmit}
                        disabled={submitBill.isPending}
                    >
                        {submitBill.isPending ? (
                            <LoaderCircle
                                className="size-3.5 animate-spin"
                                aria-hidden="true"
                            />
                        ) : (
                            <Upload className="size-3.5" aria-hidden="true" />
                        )}
                        {t('portal_vendor.submit_bill')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
