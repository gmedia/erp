'use client';

import { useQuery } from '@tanstack/react-query';
import { Copy, Download, Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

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
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';

import type { RfLabelFormat, RfLabelType } from './rf-scanner-types';

export type ZplLabelTarget = {
    type: RfLabelType;
    ulid: string;
    code?: string | null;
};

type ZplLabelResponse = {
    data: {
        type: RfLabelType;
        format: RfLabelFormat;
        ulid: string;
        code: string;
        zpl: string;
    };
};

type ZplLabelDialogProps = {
    target: ZplLabelTarget | null;
    onOpenChange: (open: boolean) => void;
};

function defaultFormat(type: RfLabelType | undefined): RfLabelFormat {
    return type === 'lot' ? '4x6' : '4x2';
}

function safeFilenamePart(value: string): string {
    const cleaned = value
        .replace(/[^A-Za-z0-9._-]+/g, '-')
        .replace(/^-+|-+$/g, '');

    return cleaned === '' ? 'label' : cleaned;
}

export function ZplLabelDialog({
    target,
    onOpenChange,
}: Readonly<ZplLabelDialogProps>) {
    const { t } = useTranslation();
    const [format, setFormat] = useState<RfLabelFormat>(() =>
        defaultFormat(target?.type),
    );

    useEffect(() => {
        setFormat(defaultFormat(target?.type));
    }, [target?.type, target?.ulid]);

    const labelQuery = useQuery({
        queryKey: ['wms-rf-label', target?.type, target?.ulid, format],
        queryFn: async () => {
            if (!target) {
                throw new Error('label target missing');
            }

            const { data } = await axios.get<ZplLabelResponse>(
                '/api/wms/labels',
                {
                    params: {
                        type: target.type,
                        ulid: target.ulid,
                        format,
                    },
                },
            );

            return data.data;
        },
        enabled: target !== null && target.ulid !== '',
    });

    const zpl = labelQuery.data?.zpl ?? '';
    const labelCode =
        labelQuery.data?.code ?? target?.code ?? target?.ulid ?? '';
    const busy = labelQuery.isLoading || labelQuery.isFetching;

    const handleCopy = async () => {
        if (zpl === '') {
            return;
        }

        try {
            await navigator.clipboard.writeText(zpl);
            toast.success(t('page.wms_rf_scanner.label_copy_success'));
        } catch {
            toast.error(t('page.wms_rf_scanner.label_copy_failed'));
        }
    };

    const handleDownload = () => {
        if (zpl === '') {
            return;
        }

        const blob = new Blob([zpl], { type: 'application/zpl' });
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = `${target?.type ?? 'label'}-${safeFilenamePart(labelCode)}-${format}.zpl`;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        URL.revokeObjectURL(url);
    };

    return (
        <Dialog
            open={target !== null}
            onOpenChange={(nextOpen) => {
                if (!nextOpen) {
                    onOpenChange(false);
                }
            }}
        >
            <DialogContent
                className="max-h-[90vh] overflow-y-auto sm:max-w-3xl"
                data-testid="zpl-label-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('page.wms_rf_scanner.label_dialog_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.wms_rf_scanner.label_dialog_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-wrap items-end gap-3">
                    <div className="w-40 space-y-1.5">
                        <Label htmlFor="zpl-label-format">
                            {t('page.wms_rf_scanner.label_format')}
                        </Label>
                        <Select
                            value={format}
                            onValueChange={(value) =>
                                setFormat(value === '4x6' ? '4x6' : '4x2')
                            }
                        >
                            <SelectTrigger
                                id="zpl-label-format"
                                data-testid="zpl-format-select"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="4x2">
                                    {t('page.wms_rf_scanner.label_format_4x2')}
                                </SelectItem>
                                <SelectItem value="4x6">
                                    {t('page.wms_rf_scanner.label_format_4x6')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="min-w-0 flex-1 text-sm text-muted-foreground">
                        {target
                            ? `${target.type === 'bin' ? t('page.wms_rf_scanner.label_type_bin') : t('page.wms_rf_scanner.label_type_lot')} · ${labelCode}`
                            : ''}
                    </div>
                </div>

                {labelQuery.isError ? (
                    <Alert variant="destructive">
                        <AlertTitle>
                            {t('page.wms_rf_scanner.label_error')}
                        </AlertTitle>
                        <AlertDescription>
                            {parseApiError(labelQuery.error).message}
                        </AlertDescription>
                    </Alert>
                ) : null}

                <div className="space-y-1.5">
                    <Label htmlFor="zpl-preview">
                        {t('page.wms_rf_scanner.label_preview_title')}
                    </Label>
                    {busy && zpl === '' ? (
                        <Skeleton
                            className="h-40 w-full"
                            data-testid="zpl-loading"
                        />
                    ) : (
                        <pre
                            id="zpl-preview"
                            className="max-h-72 overflow-auto rounded-lg bg-secondary p-3 font-mono text-xs leading-relaxed break-all whitespace-pre-wrap"
                            data-testid="zpl-preview"
                        >
                            {zpl}
                        </pre>
                    )}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.close')}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={zpl === '' || busy}
                        onClick={() => {
                            void handleCopy();
                        }}
                        data-testid="zpl-copy"
                    >
                        <Copy className="size-3.5" />
                        {t('page.wms_rf_scanner.label_copy')}
                    </Button>
                    <Button
                        type="button"
                        disabled={zpl === '' || busy}
                        onClick={handleDownload}
                        data-testid="zpl-download"
                    >
                        {busy ? (
                            <Loader2 className="size-3.5 animate-spin" />
                        ) : (
                            <Download className="size-3.5" />
                        )}
                        {t('page.wms_rf_scanner.label_download')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
