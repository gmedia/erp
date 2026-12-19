'use client';

import { useQuery } from '@tanstack/react-query';
import { Loader2, Printer, RefreshCw, ScanBarcode } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { RfConflictDialog } from '@/components/wms/RfConflictDialog';
import { RfOutboxPanel } from '@/components/wms/RfOutboxPanel';
import {
    ZplLabelDialog,
    type ZplLabelTarget,
} from '@/components/wms/ZplLabelDialog';
import { parseGs1Barcode } from '@/components/wms/gs1-128';
import {
    enqueueRfOperation,
    extractConflictDetails,
    patchRfOutboxEntry,
    readRfOutbox,
    removeRfOutboxEntry,
    resolveRfConflict,
    RF_OUTBOX_STORAGE_KEY,
} from '@/components/wms/rf-outbox';
import {
    RF_OPERATION_TYPES,
    type RfAlternateBinLot,
    type RfLabelType,
    type RfNewOperationInput,
    type RfOperationType,
    type RfOutboxEntry,
    type RfOutboxLabels,
} from '@/components/wms/rf-scanner-types';
import { useWmsWarehouseOptions } from '@/components/wms/wms-list';
import type { PaginatedResponse, WmsBin } from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { formatDate, formatNumber } from '@/utils/formatters';

type ProductOption = {
    id: number;
    ulid?: string;
    code: string;
    name: string;
};

type ProductLotOption = {
    id: number;
    ulid: string;
    lot_number: string;
    expiry_date: string | null;
    product_id?: number;
    warehouse_id?: number;
};

type SelectOption = {
    value: string;
    label: string;
};

function OptionSelect({
    id,
    value,
    onValueChange,
    options,
    placeholder,
    disabled = false,
    testId,
}: Readonly<{
    id: string;
    value: string;
    onValueChange: (value: string) => void;
    options: SelectOption[];
    placeholder: string;
    disabled?: boolean;
    testId?: string;
}>) {
    return (
        <Select value={value} onValueChange={onValueChange} disabled={disabled}>
            <SelectTrigger id={id} data-testid={testId}>
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function toPositiveInt(value: string): number | null {
    const trimmed = value.trim();

    if (!/^[1-9]\d*$/.test(trimmed)) {
        return null;
    }

    const parsed = Number(trimmed);

    return Number.isSafeInteger(parsed) ? parsed : null;
}

function formatQuantity(value: string | number): string {
    return formatNumber(value, { maximumFractionDigits: 4 });
}

export default function WmsRfScannerPage() {
    const { t } = useTranslation();

    const [barcode, setBarcode] = useState('');
    const [operationType, setOperationType] = useState<RfOperationType>('pick');
    const [warehouseId, setWarehouseId] = useState('');
    const [binId, setBinId] = useState('');
    const [productId, setProductId] = useState('');
    const [lotId, setLotId] = useState('');
    const [quantity, setQuantity] = useState('');
    const [destinationBinId, setDestinationBinId] = useState('');
    const [destinationLotId, setDestinationLotId] = useState('');

    const [entries, setEntries] = useState<RfOutboxEntry[]>(() =>
        readRfOutbox(),
    );
    const [syncing, setSyncing] = useState(false);
    const [conflictEntryId, setConflictEntryId] = useState<string | null>(null);
    const [isOnline, setIsOnline] = useState(() =>
        typeof navigator === 'undefined' ? true : navigator.onLine,
    );

    const [labelType, setLabelType] = useState<RfLabelType>('bin');
    const [labelTargetUlid, setLabelTargetUlid] = useState('');
    const [labelDialogTarget, setLabelDialogTarget] =
        useState<ZplLabelTarget | null>(null);

    const warehousesQuery = useWmsWarehouseOptions('wms-rf-scanner');
    const warehouses = useMemo(
        () => warehousesQuery.data ?? [],
        [warehousesQuery.data],
    );

    const binsQuery = useQuery({
        queryKey: ['wms-rf-scanner', 'bins', warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsBin>>(
                '/api/warehouse-bins',
                {
                    params: {
                        warehouse_id: Number(warehouseId),
                        is_active: 1,
                        per_page: 200,
                    },
                },
            );

            return data.data;
        },
        enabled: warehouseId !== '',
    });
    const bins = useMemo(() => binsQuery.data ?? [], [binsQuery.data]);

    const productsQuery = useQuery({
        queryKey: ['wms-rf-scanner', 'products'],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<ProductOption>>(
                '/api/products',
                { params: { per_page: 200 } },
            );

            return data.data;
        },
    });
    const products = useMemo(
        () => productsQuery.data ?? [],
        [productsQuery.data],
    );

    const lotsQuery = useQuery({
        queryKey: ['wms-rf-scanner', 'lots', warehouseId, productId],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<ProductLotOption>
            >('/api/product-lots', {
                params: {
                    per_page: 200,
                    ...(warehouseId !== ''
                        ? { warehouse_id: Number(warehouseId) }
                        : {}),
                    ...(productId !== ''
                        ? { product_id: Number(productId) }
                        : {}),
                },
            });

            return data.data;
        },
        enabled: warehouseId !== '' || productId !== '',
    });
    const lots = useMemo(() => lotsQuery.data ?? [], [lotsQuery.data]);

    const labelBinsQuery = useQuery({
        queryKey: ['wms-rf-scanner', 'label-bins', warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsBin>>(
                '/api/warehouse-bins',
                {
                    params: {
                        ...(warehouseId !== ''
                            ? { warehouse_id: Number(warehouseId) }
                            : {}),
                        is_active: 1,
                        per_page: 200,
                    },
                },
            );

            return data.data;
        },
        enabled: labelType === 'bin',
    });
    const labelBins = useMemo(
        () => labelBinsQuery.data ?? [],
        [labelBinsQuery.data],
    );

    const labelLotsQuery = useQuery({
        queryKey: ['wms-rf-scanner', 'label-lots', warehouseId, productId],
        queryFn: async () => {
            const { data } = await axios.get<
                PaginatedResponse<ProductLotOption>
            >('/api/product-lots', {
                params: {
                    ...(warehouseId !== ''
                        ? { warehouse_id: Number(warehouseId) }
                        : {}),
                    ...(productId !== ''
                        ? { product_id: Number(productId) }
                        : {}),
                    per_page: 200,
                },
            });

            return data.data;
        },
        enabled: labelType === 'lot',
    });
    const labelLots = useMemo(
        () => labelLotsQuery.data ?? [],
        [labelLotsQuery.data],
    );

    const parsedBarcode = useMemo(() => {
        const trimmed = barcode.trim();

        if (trimmed === '') {
            return null;
        }

        return parseGs1Barcode(trimmed);
    }, [barcode]);

    const warehouseOptions = useMemo<SelectOption[]>(
        () =>
            warehouses.map((warehouse) => ({
                value: String(warehouse.id),
                label: warehouse.code
                    ? `${warehouse.code} — ${warehouse.name}`
                    : warehouse.name,
            })),
        [warehouses],
    );

    const binOptions = useMemo<SelectOption[]>(
        () =>
            bins.map((bin) => ({
                value: String(bin.id),
                label: bin.barcode ? `${bin.code} — ${bin.barcode}` : bin.code,
            })),
        [bins],
    );

    const productOptions = useMemo<SelectOption[]>(
        () =>
            products.map((product) => ({
                value: String(product.id),
                label: `${product.code} — ${product.name}`,
            })),
        [products],
    );

    const lotOptions = useMemo<SelectOption[]>(
        () =>
            lots.map((lot) => ({
                value: String(lot.id),
                label: `${lot.lot_number}${lot.expiry_date ? ` — ${formatDate(lot.expiry_date, { fallback: '—' })}` : ''}`,
            })),
        [lots],
    );

    useEffect(() => {
        const up = () => setIsOnline(true);
        const down = () => setIsOnline(false);
        window.addEventListener('online', up);
        window.addEventListener('offline', down);

        return () => {
            window.removeEventListener('online', up);
            window.removeEventListener('offline', down);
        };
    }, []);

    useEffect(() => {
        if (parsedBarcode?.valid === true && parsedBarcode.quantity !== null) {
            setQuantity(String(parsedBarcode.quantity));
        }
    }, [parsedBarcode]);

    useEffect(() => {
        if (binId !== '' || bins.length === 0 || barcode.trim() === '') {
            return;
        }

        if (parsedBarcode?.valid === true) {
            return;
        }

        const code = barcode.trim();
        const match = bins.find(
            (bin) => bin.code === code || bin.barcode === code,
        );

        if (match) {
            setBinId(String(match.id));
        }
    }, [barcode, binId, bins, parsedBarcode]);

    useEffect(() => {
        if (
            parsedBarcode?.valid !== true ||
            !parsedBarcode.lot_number ||
            lotId !== '' ||
            lots.length === 0
        ) {
            return;
        }

        const match = lots.find(
            (lot) => lot.lot_number === parsedBarcode.lot_number,
        );

        if (match) {
            setLotId(String(match.id));
        }
    }, [lotId, lots, parsedBarcode]);

    useEffect(() => {
        if (
            parsedBarcode?.valid !== true ||
            productId !== '' ||
            products.length === 0
        ) {
            return;
        }

        const candidates = [parsedBarcode.gtin, parsedBarcode.gtin_13].filter(
            (value): value is string =>
                typeof value === 'string' && value !== '',
        );

        if (candidates.length === 0) {
            return;
        }

        const match = products.find((product) =>
            candidates.includes(product.code),
        );

        if (match) {
            setProductId(String(match.id));
        }
    }, [parsedBarcode, productId, products]);

    const refreshOutbox = useCallback(() => {
        setEntries(readRfOutbox());
    }, []);

    useEffect(() => {
        const onStorage = (event: StorageEvent) => {
            if (event.key === RF_OUTBOX_STORAGE_KEY) {
                refreshOutbox();
            }
        };

        window.addEventListener('storage', onStorage);

        return () => window.removeEventListener('storage', onStorage);
    }, [refreshOutbox]);

    const buildOperationInput = (): RfNewOperationInput | null => {
        const warehouseNumeric = toPositiveInt(warehouseId);
        const binNumeric = toPositiveInt(binId);
        const productNumeric = toPositiveInt(productId);
        const lotNumeric = lotId === '' ? null : toPositiveInt(lotId);
        const destinationBinNumeric =
            destinationBinId === '' ? null : toPositiveInt(destinationBinId);
        const destinationLotNumeric =
            destinationLotId === '' ? null : toPositiveInt(destinationLotId);
        const parsedQuantity = Number(quantity.trim());

        if (
            warehouseNumeric === null ||
            binNumeric === null ||
            productNumeric === null ||
            quantity.trim() === '' ||
            !Number.isFinite(parsedQuantity) ||
            parsedQuantity <= 0
        ) {
            return null;
        }

        if (lotId !== '' && lotNumeric === null) {
            return null;
        }

        if (
            operationType === 'bin_transfer' &&
            destinationBinNumeric === null
        ) {
            return null;
        }

        if (destinationLotId !== '' && destinationLotNumeric === null) {
            return null;
        }

        const input: RfNewOperationInput = {
            operation_type: operationType,
            warehouse_id: warehouseNumeric,
            warehouse_bin_id: binNumeric,
            product_id: productNumeric,
            product_lot_id: lotNumeric,
            quantity: quantity.trim(),
            scanned_barcode: barcode.trim() === '' ? null : barcode.trim(),
        };

        if (operationType === 'bin_transfer') {
            input.alternate_warehouse_bin_id = destinationBinNumeric;
            input.alternate_product_lot_id = destinationLotNumeric;
        }

        const labels: RfOutboxLabels = {};
        const selectedWarehouse = warehouses.find(
            (warehouse) => String(warehouse.id) === warehouseId,
        );

        if (selectedWarehouse) {
            labels.warehouse = selectedWarehouse.code
                ? `${selectedWarehouse.code} — ${selectedWarehouse.name}`
                : selectedWarehouse.name;
        }

        const selectedBin = bins.find((bin) => String(bin.id) === binId);

        if (selectedBin) {
            labels.bin = selectedBin.code;
        }

        const selectedProduct = products.find(
            (product) => String(product.id) === productId,
        );

        if (selectedProduct) {
            labels.product = `${selectedProduct.code} — ${selectedProduct.name}`;
        }

        const selectedLot = lots.find((lot) => String(lot.id) === lotId);

        if (selectedLot) {
            labels.lot = selectedLot.lot_number;
        }

        if (Object.keys(labels).length > 0) {
            input.labels = labels;
        }

        return input;
    };

    const operationInput = buildOperationInput();
    const canQueue = operationInput !== null;
    const pendingCount = entries.filter(
        (entry) => entry.status === 'pending' || entry.status === 'syncing',
    ).length;

    const syncOutbox = useCallback(async () => {
        const pending = readRfOutbox().filter(
            (entry) => entry.status === 'pending',
        );

        if (pending.length === 0) {
            refreshOutbox();
            toast.info(t('page.wms_rf_scanner.sync_nothing'));

            return;
        }

        setSyncing(true);
        let synced = 0;
        let failed = 0;
        let conflicts = 0;
        let networkError = false;
        let firstConflictId: string | null = null;

        try {
            for (const entry of pending) {
                patchRfOutboxEntry(entry.clientOperationId, {
                    status: 'syncing',
                    attempts: entry.attempts + 1,
                    lastError: null,
                    lastErrorCode: null,
                });
                refreshOutbox();

                try {
                    const response = await axios.post<Record<string, unknown>>(
                        '/api/wms/offline-scans',
                        entry.payload,
                        {
                            validateStatus: () => true,
                        },
                    );
                    const body = response.data ?? {};

                    if (response.status === 200 || response.status === 201) {
                        removeRfOutboxEntry(entry.clientOperationId);
                        synced += 1;
                    } else if (
                        response.status === 409 &&
                        (body.error_code === 'wms.offline_stock_conflict' ||
                            body.code === 'wms.offline_stock_conflict')
                    ) {
                        const conflict = extractConflictDetails(body);
                        const message =
                            typeof body.message === 'string'
                                ? body.message
                                : t('wms_offline.offline_stock_conflict', {
                                      requested: conflict?.requested_qty ?? '—',
                                      available: conflict?.available_qty ?? '—',
                                  });

                        patchRfOutboxEntry(entry.clientOperationId, {
                            status: 'conflict',
                            conflict,
                            lastError: message,
                            lastErrorCode: 'wms.offline_stock_conflict',
                            response: body,
                        });
                        conflicts += 1;

                        if (firstConflictId === null) {
                            firstConflictId = entry.clientOperationId;
                        }
                    } else {
                        const message =
                            typeof body.message === 'string'
                                ? body.message
                                : t('page.wms_rf_scanner.sync_failed_generic');
                        const errorCode =
                            typeof body.error_code === 'string'
                                ? body.error_code
                                : typeof body.code === 'string'
                                  ? body.code
                                  : null;

                        patchRfOutboxEntry(entry.clientOperationId, {
                            status: 'failed',
                            lastError: message,
                            lastErrorCode: errorCode,
                            response: body,
                        });
                        failed += 1;
                    }
                } catch {
                    networkError = true;
                    patchRfOutboxEntry(entry.clientOperationId, {
                        status: 'pending',
                        lastError: t('page.wms_rf_scanner.network_error'),
                        lastErrorCode: 'network_error',
                    });
                    break;
                }

                refreshOutbox();
            }
        } finally {
            setSyncing(false);
            refreshOutbox();
        }

        if (synced > 0) {
            toast.success(
                t('page.wms_rf_scanner.sync_success', {
                    count: String(synced),
                }),
            );
        }

        if (conflicts > 0) {
            toast.warning(
                t('page.wms_rf_scanner.sync_conflicts', {
                    count: String(conflicts),
                }),
            );

            if (firstConflictId !== null) {
                setConflictEntryId(firstConflictId);
            }
        }

        if (failed > 0) {
            toast.error(
                t('page.wms_rf_scanner.sync_failed', {
                    count: String(failed),
                }),
            );
        }

        if (networkError) {
            toast.error(t('page.wms_rf_scanner.network_error'));
        }
    }, [refreshOutbox, t]);

    const handleQueueOperation = () => {
        const input = buildOperationInput();

        if (input === null) {
            toast.error(t('page.wms_rf_scanner.form_incomplete'));

            return;
        }

        enqueueRfOperation(input);
        refreshOutbox();
        toast.success(t('page.wms_rf_scanner.queued'));
        setBarcode('');
        setBinId('');
        setProductId('');
        setLotId('');
        setQuantity('');
        setDestinationBinId('');
        setDestinationLotId('');
    };

    const handleRemoveEntry = (entry: RfOutboxEntry) => {
        removeRfOutboxEntry(entry.clientOperationId);
        refreshOutbox();
        toast.success(t('page.wms_rf_scanner.outbox_removed'));
    };

    const handleRetryEntry = (entry: RfOutboxEntry) => {
        patchRfOutboxEntry(entry.clientOperationId, {
            status: 'pending',
            lastError: null,
            lastErrorCode: null,
            response: null,
        });
        refreshOutbox();
        void syncOutbox();
    };

    const applyResolution = (
        entry: RfOutboxEntry,
        resolution:
            | { strategy: 'partial_pick' }
            | { strategy: 'use_alternate'; alternate: RfAlternateBinLot },
    ) => {
        const replacement = resolveRfConflict(entry, resolution);

        if (replacement === null) {
            toast.error(t('page.wms_rf_scanner.conflict_not_found'));

            return;
        }

        refreshOutbox();
        setConflictEntryId(null);
        toast.success(t('page.wms_rf_scanner.conflict_queued'));

        if (isOnline) {
            void syncOutbox();
        }
    };

    const openConflictEntry = useMemo<RfOutboxEntry | null>(() => {
        const entry =
            entries.find(
                (item) =>
                    item.clientOperationId === conflictEntryId &&
                    item.status === 'conflict',
            ) ?? null;

        if (entry === null || entry.conflict === null) {
            return entry;
        }

        const details = entry.conflict;
        const formattedAvailable = Number.isInteger(
            Number(details.available_qty),
        )
            ? formatQuantity(details.available_qty)
            : details.available_qty;

        return {
            ...entry,
            conflict: {
                ...details,
                requested_qty: formatQuantity(details.requested_qty),
                available_qty: formattedAvailable,
                shortfall_qty: formatQuantity(details.shortfall_qty),
                alternate_bins_lots: details.alternate_bins_lots.map(
                    (alternate) => ({
                        ...alternate,
                        expiry_date: alternate.expiry_date
                            ? formatDate(alternate.expiry_date, {
                                  fallback: '—',
                              })
                            : null,
                        unreserved_available_qty: formatQuantity(
                            alternate.unreserved_available_qty,
                        ),
                    }),
                ),
            },
        };
    }, [conflictEntryId, entries]);

    const displayEntries = useMemo<RfOutboxEntry[]>(
        () =>
            entries.map((entry) => ({
                ...entry,
                payload: {
                    ...entry.payload,
                    quantity: formatQuantity(entry.payload.quantity),
                },
            })),
        [entries],
    );

    const selectedLabelBin =
        labelType === 'bin'
            ? labelBins.find((bin) => bin.ulid === labelTargetUlid)
            : undefined;
    const selectedLabelLot =
        labelType === 'lot'
            ? labelLots.find((lot) => lot.ulid === labelTargetUlid)
            : undefined;
    const selectedLabelTarget = selectedLabelBin ?? selectedLabelLot;

    const openLabelDialog = () => {
        if (!selectedLabelTarget) {
            return;
        }

        setLabelDialogTarget({
            type: labelType,
            ulid: selectedLabelTarget.ulid,
            code: selectedLabelBin
                ? selectedLabelBin.code
                : (selectedLabelLot?.lot_number ?? null),
        });
    };

    const gs1Fields =
        parsedBarcode?.valid === true
            ? [
                  {
                      key: 'gtin14',
                      label: t('page.wms_rf_scanner.gtin14'),
                      value: parsedBarcode.gtin ?? '—',
                      mono: true,
                      testId: 'rf-gs1-gtin',
                  },
                  {
                      key: 'lot_ai',
                      label: t('page.wms_rf_scanner.lot_ai'),
                      value: parsedBarcode.lot_number ?? '—',
                      mono: true,
                      testId: 'rf-gs1-lot',
                  },
                  {
                      key: 'expiry_ai',
                      label: t('page.wms_rf_scanner.expiry_ai'),
                      value: parsedBarcode.expiry_date
                          ? formatDate(parsedBarcode.expiry_date, {
                                fallback: '—',
                            })
                          : '—',
                      mono: false,
                      testId: 'rf-gs1-expiry',
                  },
                  {
                      key: 'serial_ai',
                      label: t('page.wms_rf_scanner.serial_ai'),
                      value: parsedBarcode.serial_number ?? '—',
                      mono: true,
                      testId: 'rf-gs1-serial',
                  },
                  {
                      key: 'quantity_ai',
                      label: t('page.wms_rf_scanner.quantity_ai'),
                      value:
                          parsedBarcode.quantity === null
                              ? '—'
                              : formatQuantity(parsedBarcode.quantity),
                      mono: false,
                      testId: 'rf-gs1-quantity',
                  },
              ]
            : [];

    return (
        <AppLayout>
            <Helmet>
                <title>{t('page.wms_rf_scanner.title')}</title>
            </Helmet>

            <div
                className="space-y-6 p-4 md:p-6"
                data-testid="wms-rf-scanner-page"
            >
                <PageHeader
                    title={t('page.wms_rf_scanner.title')}
                    description={t('page.wms_rf_scanner.description')}
                    actions={
                        <>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={refreshOutbox}
                            >
                                <RefreshCw className="size-3.5" />
                                {t('page.wms_rf_scanner.refresh')}
                            </Button>
                            <Button
                                type="button"
                                disabled={syncing || pendingCount === 0}
                                onClick={() => {
                                    void syncOutbox();
                                }}
                                data-testid="rf-sync-outbox"
                            >
                                {syncing ? (
                                    <Loader2 className="size-3.5 animate-spin" />
                                ) : (
                                    <RefreshCw className="size-3.5" />
                                )}
                                {syncing
                                    ? t('page.wms_rf_scanner.syncing')
                                    : t('page.wms_rf_scanner.sync_outbox')}
                                <Badge
                                    variant="secondary"
                                    className="tabular-nums"
                                >
                                    {pendingCount}
                                </Badge>
                            </Button>
                        </>
                    }
                />

                {!isOnline ? (
                    <PageBanner
                        tone="warning"
                        title={t('page.wms_rf_scanner.offline_title')}
                    >
                        {t('page.wms_rf_scanner.offline_description')}
                    </PageBanner>
                ) : null}

                <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,0.8fr)]">
                    <div className="space-y-6">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ScanBarcode className="size-4" />
                                    {t('page.wms_rf_scanner.scan_title')}
                                </CardTitle>
                                <CardDescription>
                                    {t('page.wms_rf_scanner.scan_description')}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="space-y-4"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        handleQueueOperation();
                                    }}
                                >
                                    <div className="space-y-1.5">
                                        <Label htmlFor="rf-barcode">
                                            {t(
                                                'page.wms_rf_scanner.scan_barcode',
                                            )}
                                        </Label>
                                        <Input
                                            id="rf-barcode"
                                            className="border-transparent bg-secondary font-mono"
                                            autoFocus
                                            value={barcode}
                                            onChange={(event) =>
                                                setBarcode(event.target.value)
                                            }
                                            placeholder={t(
                                                'page.wms_rf_scanner.scan_barcode_placeholder',
                                            )}
                                            data-testid="rf-barcode-input"
                                        />
                                    </div>

                                    {parsedBarcode ? (
                                        <div
                                            className="rounded-lg bg-secondary/60 p-3"
                                            data-testid="rf-gs1-summary"
                                            data-gs1-valid={
                                                parsedBarcode.valid
                                                    ? 'true'
                                                    : 'false'
                                            }
                                        >
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge
                                                    variant={
                                                        parsedBarcode.valid
                                                            ? 'success'
                                                            : 'neutral'
                                                    }
                                                >
                                                    {parsedBarcode.valid
                                                        ? t(
                                                              'page.wms_rf_scanner.gs1_valid',
                                                          )
                                                        : t(
                                                              'page.wms_rf_scanner.standard_barcode',
                                                          )}
                                                </Badge>
                                                <span className="text-xs text-muted-foreground">
                                                    {parsedBarcode.valid
                                                        ? t(
                                                              'page.wms_rf_scanner.gs1_hint',
                                                          )
                                                        : t(
                                                              'page.wms_rf_scanner.standard_barcode_hint',
                                                          )}
                                                </span>
                                            </div>

                                            {parsedBarcode.valid ? (
                                                <dl className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                                    {gs1Fields.map((field) => (
                                                        <div
                                                            key={field.key}
                                                            className="min-w-0"
                                                        >
                                                            <dt className="text-xs text-muted-foreground">
                                                                {field.label}
                                                            </dt>
                                                            <dd
                                                                className={
                                                                    field.mono
                                                                        ? 'truncate font-mono text-sm'
                                                                        : 'text-sm tabular-nums'
                                                                }
                                                                data-testid={
                                                                    field.testId
                                                                }
                                                            >
                                                                {field.value}
                                                            </dd>
                                                        </div>
                                                    ))}
                                                </dl>
                                            ) : null}
                                        </div>
                                    ) : null}

                                    <div className="space-y-1.5">
                                        <Label htmlFor="rf-operation">
                                            {t('page.wms_rf_scanner.operation')}
                                        </Label>
                                        <Select
                                            value={operationType}
                                            onValueChange={(value) => {
                                                if (
                                                    RF_OPERATION_TYPES.includes(
                                                        value as RfOperationType,
                                                    )
                                                ) {
                                                    setOperationType(
                                                        value as RfOperationType,
                                                    );
                                                }
                                            }}
                                        >
                                            <SelectTrigger
                                                id="rf-operation"
                                                data-testid="rf-operation-select"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {RF_OPERATION_TYPES.map(
                                                    (type) => (
                                                        <SelectItem
                                                            key={type}
                                                            value={type}
                                                        >
                                                            {t(
                                                                `page.wms_rf_scanner.operation_${type}`,
                                                            )}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-1.5">
                                            <Label htmlFor="rf-warehouse">
                                                {t(
                                                    'page.wms_rf_scanner.warehouse',
                                                )}
                                            </Label>
                                            {warehouseOptions.length > 0 ? (
                                                <OptionSelect
                                                    id="rf-warehouse"
                                                    value={warehouseId}
                                                    onValueChange={(value) => {
                                                        setWarehouseId(value);
                                                        setBinId('');
                                                        setDestinationBinId('');
                                                        setLotId('');
                                                        setDestinationLotId('');
                                                    }}
                                                    options={warehouseOptions}
                                                    placeholder={t(
                                                        'page.wms_rf_scanner.select_warehouse',
                                                    )}
                                                    testId="rf-warehouse-select"
                                                />
                                            ) : (
                                                <Input
                                                    id="rf-warehouse"
                                                    inputMode="numeric"
                                                    value={warehouseId}
                                                    onChange={(event) =>
                                                        setWarehouseId(
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        warehousesQuery.isLoading
                                                            ? t(
                                                                  'common.loading',
                                                              )
                                                            : t(
                                                                  'page.wms_rf_scanner.manual_id',
                                                              )
                                                    }
                                                    disabled={
                                                        warehousesQuery.isLoading
                                                    }
                                                    data-testid="rf-warehouse-input"
                                                />
                                            )}
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label htmlFor="rf-bin">
                                                {t('page.wms_rf_scanner.bin')}
                                            </Label>
                                            {binOptions.length > 0 ? (
                                                <OptionSelect
                                                    id="rf-bin"
                                                    value={binId}
                                                    onValueChange={setBinId}
                                                    options={binOptions}
                                                    placeholder={t(
                                                        'page.wms_rf_scanner.select_bin',
                                                    )}
                                                    testId="rf-bin-select"
                                                />
                                            ) : (
                                                <Input
                                                    id="rf-bin"
                                                    inputMode="numeric"
                                                    value={binId}
                                                    onChange={(event) =>
                                                        setBinId(
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        binsQuery.isLoading
                                                            ? t(
                                                                  'common.loading',
                                                              )
                                                            : t(
                                                                  'page.wms_rf_scanner.manual_id',
                                                              )
                                                    }
                                                    disabled={
                                                        binsQuery.isLoading
                                                    }
                                                    data-testid="rf-bin-input"
                                                />
                                            )}
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label htmlFor="rf-product">
                                                {t(
                                                    'page.wms_rf_scanner.product',
                                                )}
                                            </Label>
                                            {productOptions.length > 0 ? (
                                                <OptionSelect
                                                    id="rf-product"
                                                    value={productId}
                                                    onValueChange={(value) => {
                                                        setProductId(value);
                                                        setLotId('');
                                                    }}
                                                    options={productOptions}
                                                    placeholder={t(
                                                        'page.wms_rf_scanner.select_product',
                                                    )}
                                                    testId="rf-product-select"
                                                />
                                            ) : (
                                                <Input
                                                    id="rf-product"
                                                    inputMode="numeric"
                                                    value={productId}
                                                    onChange={(event) =>
                                                        setProductId(
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        productsQuery.isLoading
                                                            ? t(
                                                                  'common.loading',
                                                              )
                                                            : t(
                                                                  'page.wms_rf_scanner.manual_id',
                                                              )
                                                    }
                                                    disabled={
                                                        productsQuery.isLoading
                                                    }
                                                    data-testid="rf-product-input"
                                                />
                                            )}
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label htmlFor="rf-lot">
                                                {t('page.wms_rf_scanner.lot')}
                                            </Label>
                                            {lotOptions.length > 0 ? (
                                                <OptionSelect
                                                    id="rf-lot"
                                                    value={
                                                        lotId === ''
                                                            ? 'none'
                                                            : lotId
                                                    }
                                                    onValueChange={(value) =>
                                                        setLotId(
                                                            value === 'none'
                                                                ? ''
                                                                : value,
                                                        )
                                                    }
                                                    options={[
                                                        {
                                                            value: 'none',
                                                            label: t(
                                                                'page.wms_rf_scanner.no_lot',
                                                            ),
                                                        },
                                                        ...lotOptions,
                                                    ]}
                                                    placeholder={t(
                                                        'page.wms_rf_scanner.select_lot',
                                                    )}
                                                    testId="rf-lot-select"
                                                />
                                            ) : (
                                                <Input
                                                    id="rf-lot"
                                                    inputMode="numeric"
                                                    value={lotId}
                                                    onChange={(event) =>
                                                        setLotId(
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        lotsQuery.isLoading
                                                            ? t(
                                                                  'common.loading',
                                                              )
                                                            : t(
                                                                  'page.wms_rf_scanner.manual_id',
                                                              )
                                                    }
                                                    disabled={
                                                        lotsQuery.isLoading
                                                    }
                                                    data-testid="rf-lot-input"
                                                />
                                            )}
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label htmlFor="rf-quantity">
                                                {t(
                                                    'page.wms_rf_scanner.quantity',
                                                )}
                                            </Label>
                                            <Input
                                                id="rf-quantity"
                                                className="tabular-nums"
                                                inputMode="decimal"
                                                value={quantity}
                                                onChange={(event) =>
                                                    setQuantity(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder={t(
                                                    'page.wms_rf_scanner.quantity_placeholder',
                                                )}
                                                data-testid="rf-quantity-input"
                                            />
                                        </div>

                                        {operationType === 'bin_transfer' ? (
                                            <>
                                                <div className="space-y-1.5">
                                                    <Label htmlFor="rf-destination-bin">
                                                        {t(
                                                            'page.wms_rf_scanner.destination_bin',
                                                        )}
                                                    </Label>
                                                    {binOptions.length > 0 ? (
                                                        <OptionSelect
                                                            id="rf-destination-bin"
                                                            value={
                                                                destinationBinId
                                                            }
                                                            onValueChange={
                                                                setDestinationBinId
                                                            }
                                                            options={binOptions}
                                                            placeholder={t(
                                                                'page.wms_rf_scanner.select_destination_bin',
                                                            )}
                                                            testId="rf-destination-bin-select"
                                                        />
                                                    ) : (
                                                        <Input
                                                            id="rf-destination-bin"
                                                            inputMode="numeric"
                                                            value={
                                                                destinationBinId
                                                            }
                                                            onChange={(event) =>
                                                                setDestinationBinId(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder={t(
                                                                'page.wms_rf_scanner.manual_id',
                                                            )}
                                                            data-testid="rf-destination-bin-input"
                                                        />
                                                    )}
                                                </div>

                                                <div className="space-y-1.5">
                                                    <Label htmlFor="rf-destination-lot">
                                                        {t(
                                                            'page.wms_rf_scanner.destination_lot',
                                                        )}
                                                    </Label>
                                                    {lotOptions.length > 0 ? (
                                                        <OptionSelect
                                                            id="rf-destination-lot"
                                                            value={
                                                                destinationLotId ===
                                                                ''
                                                                    ? 'none'
                                                                    : destinationLotId
                                                            }
                                                            onValueChange={(
                                                                value,
                                                            ) =>
                                                                setDestinationLotId(
                                                                    value ===
                                                                        'none'
                                                                        ? ''
                                                                        : value,
                                                                )
                                                            }
                                                            options={[
                                                                {
                                                                    value: 'none',
                                                                    label: t(
                                                                        'page.wms_rf_scanner.no_lot',
                                                                    ),
                                                                },
                                                                ...lotOptions,
                                                            ]}
                                                            placeholder={t(
                                                                'page.wms_rf_scanner.select_lot',
                                                            )}
                                                            testId="rf-destination-lot-select"
                                                        />
                                                    ) : (
                                                        <Input
                                                            id="rf-destination-lot"
                                                            inputMode="numeric"
                                                            value={
                                                                destinationLotId
                                                            }
                                                            onChange={(event) =>
                                                                setDestinationLotId(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder={t(
                                                                'page.wms_rf_scanner.manual_id',
                                                            )}
                                                            data-testid="rf-destination-lot-input"
                                                        />
                                                    )}
                                                </div>
                                            </>
                                        ) : null}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        <Button
                                            type="submit"
                                            disabled={!canQueue}
                                            data-testid="rf-add-outbox"
                                        >
                                            <ScanBarcode className="size-3.5" />
                                            {t(
                                                'page.wms_rf_scanner.add_to_outbox',
                                            )}
                                        </Button>
                                        {!canQueue ? (
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'page.wms_rf_scanner.form_incomplete_hint',
                                                )}
                                            </p>
                                        ) : null}
                                    </div>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <Printer className="size-4" />
                                    {t('page.wms_rf_scanner.label_title')}
                                </CardTitle>
                                <CardDescription>
                                    {t('page.wms_rf_scanner.label_description')}
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="rf-label-type">
                                            {t(
                                                'page.wms_rf_scanner.label_type',
                                            )}
                                        </Label>
                                        <Select
                                            value={labelType}
                                            onValueChange={(value) => {
                                                setLabelType(
                                                    value === 'lot'
                                                        ? 'lot'
                                                        : 'bin',
                                                );
                                                setLabelTargetUlid('');
                                            }}
                                        >
                                            <SelectTrigger
                                                id="rf-label-type"
                                                data-testid="rf-label-type-select"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="bin">
                                                    {t(
                                                        'page.wms_rf_scanner.label_type_bin',
                                                    )}
                                                </SelectItem>
                                                <SelectItem value="lot">
                                                    {t(
                                                        'page.wms_rf_scanner.label_type_lot',
                                                    )}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="rf-label-target">
                                            {t(
                                                'page.wms_rf_scanner.label_target',
                                            )}
                                        </Label>
                                        {labelType === 'bin' ? (
                                            labelBins.length > 0 ? (
                                                <OptionSelect
                                                    id="rf-label-target"
                                                    value={labelTargetUlid}
                                                    onValueChange={
                                                        setLabelTargetUlid
                                                    }
                                                    options={labelBins.map(
                                                        (bin) => ({
                                                            value: bin.ulid,
                                                            label: bin.barcode
                                                                ? `${bin.code} — ${bin.barcode}`
                                                                : bin.code,
                                                        }),
                                                    )}
                                                    placeholder={t(
                                                        'page.wms_rf_scanner.select_label_target',
                                                    )}
                                                    testId="rf-label-target-select"
                                                />
                                            ) : (
                                                <p className="rounded-md bg-secondary px-2.5 py-1.5 text-sm text-muted-foreground">
                                                    {labelBinsQuery.isLoading
                                                        ? t('common.loading')
                                                        : t(
                                                              'page.wms_rf_scanner.label_no_targets',
                                                          )}
                                                </p>
                                            )
                                        ) : labelLots.length > 0 ? (
                                            <OptionSelect
                                                id="rf-label-target"
                                                value={labelTargetUlid}
                                                onValueChange={
                                                    setLabelTargetUlid
                                                }
                                                options={labelLots.map(
                                                    (lot) => ({
                                                        value: lot.ulid,
                                                        label: `${lot.lot_number}${lot.expiry_date ? ` — ${formatDate(lot.expiry_date, { fallback: '—' })}` : ''}`,
                                                    }),
                                                )}
                                                placeholder={t(
                                                    'page.wms_rf_scanner.select_label_target',
                                                )}
                                                testId="rf-label-target-select"
                                            />
                                        ) : (
                                            <p className="rounded-md bg-secondary px-2.5 py-1.5 text-sm text-muted-foreground">
                                                {labelLotsQuery.isLoading
                                                    ? t('common.loading')
                                                    : t(
                                                          'page.wms_rf_scanner.label_no_targets',
                                                      )}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                {(labelType === 'bin' &&
                                    labelBinsQuery.isError) ||
                                (labelType === 'lot' &&
                                    labelLotsQuery.isError) ? (
                                    <p className="text-xs text-destructive-foreground">
                                        {t(
                                            'page.wms_rf_scanner.label_options_error',
                                        )}
                                    </p>
                                ) : null}

                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        disabled={
                                            selectedLabelTarget === undefined
                                        }
                                        onClick={openLabelDialog}
                                        data-testid="rf-open-label-dialog"
                                    >
                                        <Printer className="size-3.5" />
                                        {t('page.wms_rf_scanner.label_open')}
                                    </Button>
                                    <p className="text-xs text-muted-foreground">
                                        {t('page.wms_rf_scanner.label_hint')}
                                    </p>
                                </div>
                            </CardContent>
                        </Card>
                    </div>

                    <RfOutboxPanel
                        entries={displayEntries}
                        syncing={syncing}
                        onRemove={handleRemoveEntry}
                        onRetry={handleRetryEntry}
                        onResolve={(entry) =>
                            setConflictEntryId(entry.clientOperationId)
                        }
                    />
                </div>
            </div>

            <RfConflictDialog
                entry={openConflictEntry}
                onOpenChange={(open) => {
                    if (!open) {
                        setConflictEntryId(null);
                    }
                }}
                onUseAlternate={(entry, alternate) =>
                    applyResolution(entry, {
                        strategy: 'use_alternate',
                        alternate,
                    })
                }
                onPartialPick={(entry) =>
                    applyResolution(entry, { strategy: 'partial_pick' })
                }
                onRemove={handleRemoveEntry}
            />

            <ZplLabelDialog
                target={labelDialogTarget}
                onOpenChange={(open) => {
                    if (!open) {
                        setLabelDialogTarget(null);
                    }
                }}
            />
        </AppLayout>
    );
}
