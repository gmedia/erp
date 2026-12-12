'use client';

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { useTranslation } from '@/contexts/i18n-context';
import {
    formatStatusLabel,
    statusBadgeVariant,
    statusTranslationKey,
} from '@/lib/status-badge';
import { cn } from '@/lib/utils';
import { parseApiError } from '@/utils/errorHandling';
import type { ReactNode } from 'react';

export function ManufacturingStatusBadge({
    status,
}: Readonly<{ status: string | null | undefined }>) {
    const { t } = useTranslation();
    const key = statusTranslationKey(status);
    const label = key ? t(key) : formatStatusLabel(status);

    return <Badge variant={statusBadgeVariant(status)}>{label}</Badge>;
}

export function ManufacturingErrorAlert({
    error,
    onRetry,
    title,
}: Readonly<{
    error: unknown;
    onRetry: () => void;
    title?: string;
}>) {
    const { t } = useTranslation();

    return (
        <Alert variant="destructive">
            <AlertTitle>{title ?? t('common.load_error')}</AlertTitle>
            <AlertDescription className="flex items-center justify-between gap-2">
                <span>{parseApiError(error).message}</span>
                <Button
                    type="button"
                    variant="link"
                    size="sm"
                    className="h-auto p-0 text-current"
                    onClick={onRetry}
                >
                    {t('common.retry')}
                </Button>
            </AlertDescription>
        </Alert>
    );
}

export function ManufacturingEmptyState({
    title,
    description,
}: Readonly<{ title: string; description?: string }>) {
    return (
        <div className="flex flex-col items-center gap-1 py-6 text-center">
            <p className="text-sm font-medium text-foreground">{title}</p>
            {description ? (
                <p className="max-w-md text-sm text-muted-foreground">
                    {description}
                </p>
            ) : null}
        </div>
    );
}

export function ManufacturingSelectFilter({
    value,
    onChange,
    ariaLabel,
    options,
    allLabel,
    className = 'w-full sm:w-48',
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
    ariaLabel: string;
    options: Array<{ value: string; label: string }>;
    allLabel?: string;
    className?: string;
}>) {
    const { t } = useTranslation();

    return (
        <div className={className}>
            <Select
                value={value === '' ? 'all' : value}
                onValueChange={(nextValue) =>
                    onChange(nextValue === 'all' ? '' : nextValue)
                }
            >
                <SelectTrigger aria-label={ariaLabel}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">
                        {allLabel ?? t('common.all')}
                    </SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

export function ManufacturingActiveFilter({
    value,
    onChange,
    ariaLabel,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
    ariaLabel: string;
}>) {
    const { t } = useTranslation();

    return (
        <ManufacturingSelectFilter
            value={value}
            onChange={onChange}
            ariaLabel={ariaLabel}
            options={[
                { value: '1', label: t('common.active') },
                { value: '0', label: t('common.inactive') },
            ]}
        />
    );
}

export function ManufacturingField({
    label,
    htmlFor,
    children,
    className,
}: Readonly<{
    label: string;
    htmlFor?: string;
    children: ReactNode;
    className?: string;
}>) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
        </div>
    );
}

export function ManufacturingFormDialog({
    title,
    description,
    isSaving,
    canSubmit = true,
    submitLabel,
    onClose,
    onSubmit,
    children,
    size = 'md',
}: Readonly<{
    title: string;
    description?: string;
    isSaving: boolean;
    canSubmit?: boolean;
    submitLabel?: string;
    onClose: () => void;
    onSubmit: () => void;
    children: ReactNode;
    size?: 'md' | 'lg' | 'xl';
}>) {
    const { t } = useTranslation();
    const widthClass =
        size === 'xl'
            ? 'sm:max-w-5xl'
            : size === 'lg'
              ? 'sm:max-w-3xl'
              : 'sm:max-w-xl';

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent
                className={cn('max-h-[90vh] overflow-y-auto', widthClass)}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description ? (
                        <DialogDescription>{description}</DialogDescription>
                    ) : null}
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (canSubmit && !isSaving) {
                            onSubmit();
                        }
                    }}
                >
                    {children}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={isSaving}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!canSubmit || isSaving}>
                            {isSaving
                                ? t('common.saving')
                                : (submitLabel ?? t('common.save'))}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function ManufacturingSection({
    title,
    description,
    children,
    actions,
}: Readonly<{
    title: string;
    description?: string;
    children: ReactNode;
    actions?: ReactNode;
}>) {
    return (
        <section className="space-y-3">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 className="text-sm font-semibold text-foreground">
                        {title}
                    </h2>
                    {description ? (
                        <p className="text-xs text-muted-foreground">
                            {description}
                        </p>
                    ) : null}
                </div>
                {actions}
            </div>
            {children}
        </section>
    );
}
