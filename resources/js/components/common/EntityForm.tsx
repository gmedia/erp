'use client';

import * as React from 'react';
import { useEffect } from 'react';

import NameField from '@/components/common/NameField';
import {
    type TranslatableLabel,
    useTranslatableText,
} from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form, FormMessage } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import { simpleEntitySchema } from '@/utils/schemas';
import { zodResolver } from '@hookform/resolvers/zod';
import { FieldValues, useForm, UseFormReturn } from 'react-hook-form';
import * as z from 'zod';

interface EntityFormProps<
    TFieldValues extends FieldValues = FieldValues,
    TTransformedValues extends FieldValues = TFieldValues,
> {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly title: string;
    readonly onSubmit: (values: TTransformedValues) => Promise<void> | void;
    /** Optional – kept for backward compatibility; not used inside EntityForm */
    readonly defaultValues?: Partial<TFieldValues>;
    /** Optional – kept for backward compatibility; not used inside EntityForm */
    readonly schema?: unknown;
    readonly children: React.ReactNode;
    readonly isLoading?: boolean;
    /** The form object returned by react‑hook‑form's useForm */
    readonly form: UseFormReturn<TFieldValues, unknown, TTransformedValues>;
    /** Optional – disable the submit button manually (e.g. for custom validation) */
    readonly submitDisabled?: boolean;
    /** Optional – custom class name for the DialogContent (e.g. for wider forms) */
    readonly className?: string;
    /** Optional – custom label for the submit button */
    readonly submitLabel?: string;
    /** Optional – custom label for the submit button while `isLoading` */
    readonly loadingLabel?: string;
}

/**
 * EntityForm – a reusable dialog‑form wrapper with improved type safety.
 *
 * It renders a Dialog containing a Form (react‑hook‑form) and places any
 * field JSX passed as children inside the form. Validation is optional via a
 * Zod schema.
 */
export default function EntityForm<
    TFieldValues extends FieldValues = FieldValues,
    TTransformedValues extends FieldValues = TFieldValues,
>({
    open,
    onOpenChange,
    title,
    onSubmit,
    children,
    isLoading = false,
    form,
    submitDisabled = false,
    className,
    submitLabel,
    loadingLabel,
}: Readonly<EntityFormProps<TFieldValues, TTransformedValues>>) {
    const { t } = useTranslation();

    const handleSubmit = React.useCallback(
        (values: TTransformedValues) => {
            void onSubmit(values);
        },
        [onSubmit],
    );

    // Determine submit button text based on title
    const submitButtonText = React.useMemo(() => {
        if (isLoading) return loadingLabel ?? t('common.saving');
        if (submitLabel) return submitLabel;

        const lowerTitle = title.toLowerCase();
        if (lowerTitle.includes('add') || lowerTitle.includes('tambah'))
            return t('common.add');
        if (lowerTitle.includes('edit') || lowerTitle.includes('ubah'))
            return t('common.update');
        if (lowerTitle.includes('create') || lowerTitle.includes('buat'))
            return t('common.create');
        return t('common.submit');
    }, [title, isLoading, t, submitLabel, loadingLabel]);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className={cn(
                    'flex max-h-[calc(100dvh-4rem)] flex-col overflow-hidden p-0 sm:max-w-[600px] lg:max-h-[90vh]',
                    'max-sm:max-h-dvh max-sm:pt-0 max-sm:pb-0',
                    className,
                )}
            >
                <div className="shrink-0 px-4 pt-4 pb-1 max-sm:pt-[calc(var(--safe-area-top)+1rem)] max-sm:pr-14">
                    <DialogHeader className="gap-1">
                        <DialogTitle className="text-base leading-tight">
                            {title}
                        </DialogTitle>
                        <DialogDescription className="text-xs">
                            {t('common.fill_details')}
                        </DialogDescription>
                    </DialogHeader>
                </div>
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(handleSubmit)}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div
                            className={cn(
                                'min-h-0 flex-1 overflow-y-auto px-4',
                                'max-sm:[&_input:not([type=checkbox]):not([type=radio])]:min-h-11',
                                'max-sm:[&_[data-slot=select-trigger]]:min-h-11',
                                'max-sm:[&_[role=combobox]]:min-h-11',
                                'max-sm:[&_[data-slot=textarea]]:min-h-11',
                            )}
                        >
                            <div className="space-y-3 py-1 pb-4">
                                {children}
                            </div>
                        </div>
                        <div
                            data-slot="entity-form-footer"
                            className="shrink-0 bg-background px-4 pt-1 pb-4 max-sm:pb-[calc(var(--safe-area-bottom)+1rem)]"
                        >
                            <DialogFooter className="border-t pt-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => onOpenChange(false)}
                                    disabled={isLoading}
                                    className="max-sm:h-11 max-sm:min-h-11"
                                >
                                    {t('common.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={isLoading || submitDisabled}
                                    className="max-sm:h-11 max-sm:min-h-11"
                                >
                                    {submitButtonText}
                                </Button>
                            </DialogFooter>
                        </div>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}

// Re-export for backward compatibility
export type SimpleEntityFormData = z.infer<typeof simpleEntitySchema>;

interface SimpleEntityFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: { name: string } | null;
    onSubmit: (data: SimpleEntityFormData) => void;
    isLoading?: boolean;
    entityName: string;
}

/**
 * SimpleEntityForm – a reusable form for simple entities with just a name field.
 * Used for departments, positions, and other basic entities.
 */
export function SimpleEntityForm({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    entityName,
    formKey,
}: Readonly<SimpleEntityFormProps & { formKey?: string }>) {
    const form = useForm<SimpleEntityFormData>({
        resolver: zodResolver(simpleEntitySchema),
        defaultValues: entity ? { name: entity.name } : { name: '' },
    });

    // Reset form when entity changes (for edit mode)
    useEffect(() => {
        form.reset(entity ? { name: entity.name } : { name: '' });
    }, [form, entity]);

    const ft = (key: string, fallback: string): TranslatableLabel =>
        formKey ? { key: `form_fields.${formKey}.${key}`, fallback } : fallback;

    const title = useTranslatableText(
        entity
            ? ft('edit_title', `Edit ${entityName}`)
            : ft('add_title', `Add New ${entityName}`),
    );

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <NameField
                name="name"
                label={ft('name', 'Name')}
                placeholder={ft('name_placeholder', `e.g., ${entityName}`)}
            >
                <FormMessage />
            </NameField>
        </EntityForm>
    );
}

const simpleEntityFormCache = new Map<
    string,
    React.ComponentType<Readonly<SimpleEntityFormProps>>
>();

/**
 * Komponen dicache per formKey agar identitasnya stabil (tidak remount tiap render).
 */
export function createSimpleEntityForm(
    formKey: string,
): React.ComponentType<Readonly<SimpleEntityFormProps>> {
    const cached = simpleEntityFormCache.get(formKey);
    if (cached) {
        return cached;
    }
    const Component = (props: Readonly<SimpleEntityFormProps>) => (
        <SimpleEntityForm {...props} formKey={formKey} />
    );
    Component.displayName = `SimpleEntityForm(${formKey})`;
    simpleEntityFormCache.set(formKey, Component);
    return Component;
}
