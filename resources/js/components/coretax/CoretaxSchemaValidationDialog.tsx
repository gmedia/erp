'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type CoretaxExportBatch,
    type CoretaxXmlValidationResult,
} from '@/types/tax';
import { parseApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { Loader2 } from 'lucide-react';
import { type ReactNode } from 'react';

interface CoretaxSchemaValidationDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    batch: CoretaxExportBatch | null;
    result: CoretaxXmlValidationResult | null;
    error: Error | null;
    isLoading: boolean;
    onRetry: () => void;
}

function statusVariant(result: CoretaxXmlValidationResult): BadgeVariant {
    if (!result.applicable) {
        return 'neutral';
    }

    return result.valid ? 'success' : 'destructive-soft';
}

function statusLabel(
    t: (key: string, params?: Record<string, string>) => string,
    result: CoretaxXmlValidationResult,
): string {
    if (!result.applicable) {
        return translateOr(
            t,
            'coretax_export.validate_not_applicable',
            'Not applicable',
        );
    }

    return result.valid
        ? translateOr(t, 'coretax_export.validate_valid', 'XML is valid')
        : translateOr(
              t,
              'coretax_export.validate_invalid',
              'XML failed validation',
          );
}

function MetaRow({
    label,
    value,
}: Readonly<{ label: string; value: ReactNode }>) {
    return (
        <div className="flex min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="min-w-0 text-right text-sm font-medium break-words">
                {value}
            </dd>
        </div>
    );
}

export function CoretaxSchemaValidationDialog({
    open,
    onOpenChange,
    batch,
    result,
    error,
    isLoading,
    onRetry,
}: Readonly<CoretaxSchemaValidationDialogProps>) {
    const { t } = useTranslation();
    const closeLabel = translateOr(
        t,
        'coretax_export.validate_close_dialog',
        'Close dialog',
    );
    const footerCloseLabel = translateOr(
        t,
        'coretax_export.validate_close',
        'Close',
    );
    const errorMessage = error ? parseApiError(error).message : '';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                closeLabel={closeLabel}
                className="max-h-[90vh] overflow-y-auto sm:max-w-lg"
                data-testid="coretax-validation-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {translateOr(
                            t,
                            'coretax_export.validate_title',
                            'Validate Coretax XML schema',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {translateOr(
                            t,
                            'coretax_export.validate_description',
                            'Validate the completed XML export artifact against the official DJP sample.',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-w-0 space-y-3">
                    <dl className="space-y-2 rounded-lg bg-secondary p-3">
                        <MetaRow
                            label={translateOr(
                                t,
                                'coretax_export.validate_batch_number',
                                'Batch number',
                            )}
                            value={batch?.batch_number ?? '-'}
                        />
                        <MetaRow
                            label={translateOr(
                                t,
                                'coretax_export.validate_export_type',
                                'Export type',
                            )}
                            value={batch?.export_type ?? '-'}
                        />
                        <MetaRow
                            label={translateOr(
                                t,
                                'coretax_export.validate_schema',
                                'Schema',
                            )}
                            value={result?.schema ?? '-'}
                        />
                    </dl>

                    {isLoading && (
                        <div
                            data-testid="coretax-validation-loading"
                            role="status"
                            className="flex items-center gap-2 rounded-md bg-muted p-3 text-sm text-muted-foreground"
                        >
                            <Loader2 className="size-4 animate-spin" />
                            <span>
                                {translateOr(
                                    t,
                                    'coretax_export.validate_loading',
                                    'Validating XML against the schema...',
                                )}
                            </span>
                        </div>
                    )}

                    {!isLoading && error && (
                        <div
                            data-testid="coretax-validation-error"
                            role="alert"
                            className="flex flex-col gap-2 rounded-md bg-destructive-soft p-3 text-sm text-destructive-foreground sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div className="min-w-0 space-y-0.5">
                                <p className="font-semibold">
                                    {translateOr(
                                        t,
                                        'coretax_export.validate_error_title',
                                        'Validation failed',
                                    )}
                                </p>
                                <p className="break-words text-destructive-foreground/80">
                                    {errorMessage ||
                                        translateOr(
                                            t,
                                            'coretax_export.validate_error',
                                            'Unable to validate the XML artifact. Please try again.',
                                        )}
                                </p>
                            </div>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                className="shrink-0"
                                onClick={onRetry}
                            >
                                {translateOr(
                                    t,
                                    'coretax_export.validate_retry',
                                    'Retry',
                                )}
                            </Button>
                        </div>
                    )}

                    {!isLoading && !error && result && (
                        <div className="min-w-0 space-y-3">
                            <div className="flex flex-wrap items-center gap-2">
                                <Badge
                                    data-testid="coretax-validation-status"
                                    variant={statusVariant(result)}
                                >
                                    {statusLabel(t, result)}
                                </Badge>
                                <span className="text-sm text-muted-foreground">
                                    {translateOr(
                                        t,
                                        'coretax_export.validate_error_count',
                                        'Errors',
                                    )}
                                    :{' '}
                                    <span className="font-medium text-foreground tabular-nums">
                                        {result.error_count}
                                    </span>
                                </span>
                            </div>

                            {!result.valid && result.errors.length > 0 && (
                                <div className="min-w-0 space-y-2">
                                    <p className="text-sm font-medium">
                                        {translateOr(
                                            t,
                                            'coretax_export.validate_errors',
                                            'Validation errors',
                                        )}
                                    </p>
                                    <ul className="max-h-72 divide-y overflow-y-auto rounded-md border text-sm">
                                        {result.errors.map((item, index) => (
                                            <li
                                                key={`${item.line}-${item.code}-${index}`}
                                                className="min-w-0 space-y-1 p-3"
                                            >
                                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                                                    <span className="tabular-nums">
                                                        {translateOr(
                                                            t,
                                                            'coretax_export.validate_line',
                                                            'Line',
                                                        )}{' '}
                                                        {item.line}
                                                    </span>
                                                    <span className="tabular-nums">
                                                        {translateOr(
                                                            t,
                                                            'coretax_export.validate_code',
                                                            'Code',
                                                        )}{' '}
                                                        {item.code}
                                                    </span>
                                                </div>
                                                <p className="break-words whitespace-pre-wrap">
                                                    {item.message}
                                                </p>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => onOpenChange(false)}
                    >
                        {footerCloseLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
