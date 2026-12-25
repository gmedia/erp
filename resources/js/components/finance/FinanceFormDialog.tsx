'use client';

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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { FormEvent, ReactNode } from 'react';

/** Props bersama dialog Kontrabon/Giro Mundur yang mengirim payload ke API. */
export interface FinanceDialogProps {
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}

export interface FinanceFieldProps {
    label: string;
    htmlFor?: string;
    children: ReactNode;
    className?: string;
    hint?: string;
    error?: string;
}

export function FinanceField({
    label,
    htmlFor,
    children,
    className,
    hint,
    error,
}: Readonly<FinanceFieldProps>) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint ? (
                <p className="text-xs text-muted-foreground">{hint}</p>
            ) : null}
            {error ? (
                <p role="alert" className="text-xs text-destructive-foreground">
                    {error}
                </p>
            ) : null}
        </div>
    );
}

export function FinanceTextareaField({
    label,
    id,
    value,
    onChange,
    placeholder,
    error,
}: Readonly<{
    label: string;
    id: string;
    value: string;
    onChange: (value: string) => void;
    placeholder: string;
    error?: string;
}>) {
    return (
        <FinanceField label={label} htmlFor={id} error={error}>
            <Textarea
                id={id}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                aria-invalid={error ? true : undefined}
            />
        </FinanceField>
    );
}

export function FinanceFormError({
    message,
}: Readonly<{ message: string | null }>) {
    return message ? (
        <p role="alert" className="text-sm text-destructive-foreground">
            {message}
        </p>
    ) : null;
}

const DIALOG_WIDTH_CLASS = {
    md: 'sm:max-w-xl',
    lg: 'sm:max-w-2xl',
    xl: 'sm:max-w-5xl',
} as const;

export interface FinanceFormDialogProps {
    title: string;
    description?: string;
    isSaving: boolean;
    canSubmit?: boolean;
    submitLabel?: string;
    onClose: () => void;
    onSubmit: () => void;
    children: ReactNode;
    size?: keyof typeof DIALOG_WIDTH_CLASS;
}

export function FinanceFormDialog({
    title,
    description,
    isSaving,
    canSubmit = true,
    submitLabel,
    onClose,
    onSubmit,
    children,
    size = 'lg',
}: Readonly<FinanceFormDialogProps>) {
    const { t } = useTranslation();
    const widthClass = DIALOG_WIDTH_CLASS[size];
    const submitText = isSaving
        ? t('common.saving')
        : (submitLabel ?? t('common.save'));

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (canSubmit && !isSaving) {
            onSubmit();
        }
    };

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
                mobileFullscreen
                closeLabel={t('common.close')}
                className={cn(
                    'max-h-dvh overflow-y-auto sm:max-h-[90vh]',
                    widthClass,
                )}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description ? (
                        <DialogDescription>{description}</DialogDescription>
                    ) : null}
                </DialogHeader>

                <form className="space-y-4" onSubmit={handleSubmit}>
                    {children}

                    <DialogFooter className="max-sm:flex-row max-sm:justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={isSaving}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!canSubmit || isSaving}>
                            {submitText}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
