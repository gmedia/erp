'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import api from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { formatNumber } from '@/utils/formatters';
import { useMutation } from '@tanstack/react-query';
import { ScanBarcode } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { LotSerialStatusBadge } from './LotSerialStatusBadge';

interface BarcodeProduct {
    id: number;
    code: string;
    name: string;
}

interface BarcodeLot {
    id: number;
    ulid: string;
    lot_number: string;
    expiry_date: string | null;
    status: string;
    available_quantity: string;
    warehouse?: { id: number; code: string; name: string } | null;
}

interface BarcodeSerial {
    id: number;
    ulid: string;
    serial_number: string;
    status: string;
    warehouse?: { id: number; code: string; name: string } | null;
}

export interface BarcodeLookupResult {
    match_type: 'serial' | 'lot' | 'product' | 'bin';
    code: string;
    product: BarcodeProduct | null;
    serial?: BarcodeSerial;
    lot?: {
        id: number;
        ulid: string;
        lot_number: string;
        expiry_date: string | null;
    } | null;
    lots?: BarcodeLot[];
    available_lots?: BarcodeLot[];
    bin?: {
        ulid: string;
        code: string;
        barcode: string | null;
    } | null;
    gs1?: {
        gtin: string | null;
        lot_number: string | null;
        serial_number: string | null;
        expiry_date: string | null;
        quantity: number | null;
    } | null;
}

interface BarcodeLookupDialogProps {
    open: boolean;
    onClose: () => void;
    warehouseId?: number | null;
}

export function BarcodeLookupDialog({
    open,
    onClose,
    warehouseId = null,
}: Readonly<BarcodeLookupDialogProps>) {
    const { t } = useTranslation();
    const [code, setCode] = useState('');

    const lookup = useMutation({
        mutationFn: async (value: string) => {
            const response = await api.get<{ data: BarcodeLookupResult }>(
                '/api/wms/barcode-lookup',
                {
                    params: {
                        code: value,
                        ...(warehouseId ? { warehouse_id: warehouseId } : {}),
                    },
                },
            );
            return response.data.data;
        },
        onError: (error) =>
            handleApiError(error, t('page.lot_serial.barcode_failed')),
    });

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const trimmed = code.trim();
        if (trimmed === '') return;
        lookup.reset();
        lookup.mutate(trimmed);
    };

    const result = lookup.data;

    const handleClose = () => {
        setCode('');
        lookup.reset();
        onClose();
    };

    return (
        <ViewModalShell
            open={open}
            onClose={handleClose}
            title={
                <LabelText
                    label={{
                        key: 'page.lot_serial.barcode_title',
                        fallback: 'Warehouse Barcode Lookup',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.lot_serial.barcode_description',
                        fallback:
                            'Scan or type a serial number, lot number, or product code.',
                    }}
                />
            }
            contentClassName="sm:max-w-lg"
        >
            <form onSubmit={handleSubmit} className="flex flex-col gap-3">
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor="barcode-lookup-code">
                        <LabelText
                            label={{
                                key: 'page.lot_serial.barcode_code',
                                fallback: 'Code',
                            }}
                        />
                    </Label>
                    <div className="flex gap-2">
                        <Input
                            id="barcode-lookup-code"
                            value={code}
                            onChange={(event) => setCode(event.target.value)}
                            autoComplete="off"
                            maxLength={255}
                        />
                        <Button type="submit" disabled={lookup.isPending}>
                            <ScanBarcode className="size-4" aria-hidden />
                            <LabelText
                                label={{
                                    key: 'page.lot_serial.barcode_search',
                                    fallback: 'Search',
                                }}
                            />
                        </Button>
                    </div>
                </div>
            </form>

            {result && <BarcodeResultView result={result} />}
        </ViewModalShell>
    );
}

function BarcodeResultView({
    result,
}: Readonly<{ result: BarcodeLookupResult }>) {
    return (
        <div className="flex flex-col gap-2 rounded-md border border-border p-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant="secondary">
                    <LabelText
                        label={{
                            key: `page.lot_serial.match_${result.match_type}`,
                            fallback: result.match_type,
                        }}
                    />
                </Badge>
                <span className="font-medium text-foreground">
                    {result.code}
                </span>
            </div>
            {result.product && (
                <p className="text-muted-foreground">
                    {result.product.code} · {result.product.name}
                </p>
            )}
            {result.serial && (
                <div className="flex flex-wrap items-center gap-2">
                    <LotSerialStatusBadge
                        kind="serial"
                        status={result.serial.status}
                    />
                    {result.serial.warehouse && (
                        <span className="text-muted-foreground">
                            {result.serial.warehouse.name}
                        </span>
                    )}
                </div>
            )}
            {result.lot && (
                <p className="text-muted-foreground">
                    <LabelText
                        label={{
                            key: 'column.lot_number',
                            fallback: 'Lot Number',
                        }}
                    />
                    : {result.lot.lot_number}
                </p>
            )}
            {(result.lots ?? result.available_lots ?? []).map((lot) => (
                <div
                    key={lot.ulid}
                    className="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-2"
                >
                    <span className="font-medium">{lot.lot_number}</span>
                    <span className="text-muted-foreground tabular-nums">
                        {formatNumber(lot.available_quantity, {
                            maximumFractionDigits: 4,
                        })}
                    </span>
                    <LotSerialStatusBadge kind="lot" status={lot.status} />
                </div>
            ))}
        </div>
    );
}
