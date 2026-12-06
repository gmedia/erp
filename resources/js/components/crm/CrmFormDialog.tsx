'use client';

import { type ReactNode } from 'react';
import { type FieldValues, type UseFormReturn } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { TextareaField } from '@/components/common/TextareaField';
import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';

import { namedOptionLabel, namedOptionValue } from './crm-helpers';

type CrmFormDialogProps<TValues extends FieldValues> = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    isCreate: boolean;
    title: { create: TranslatableLabel; edit: TranslatableLabel };
    form: UseFormReturn<TValues>;
    branchLabel: TranslatableLabel;
    notesLabel: TranslatableLabel;
    onSubmit: (values: TValues) => void;
    isLoading: boolean;
    children: ReactNode;
};

export function CrmFormDialog<TValues extends FieldValues>({
    open,
    onOpenChange,
    isCreate,
    title,
    form,
    branchLabel,
    notesLabel,
    onSubmit,
    isLoading,
    children,
}: Readonly<CrmFormDialogProps<TValues>>) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[640px]">
                <DialogHeader>
                    <DialogTitle>
                        <LabelText
                            label={isCreate ? title.create : title.edit}
                        />
                    </DialogTitle>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3 sm:grid-cols-2"
                        onSubmit={form.handleSubmit(onSubmit)}
                    >
                        {isCreate && (
                            <AsyncSelectField
                                name="branch_id"
                                label={branchLabel}
                                url="/api/branches"
                                labelFn={namedOptionLabel}
                                valueFn={namedOptionValue}
                            />
                        )}
                        {children}
                        <TextareaField
                            name="notes"
                            className="sm:col-span-2"
                            rows={3}
                            label={notesLabel}
                        />
                        <DialogFooter className="sm:col-span-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                <LabelText
                                    label={{
                                        key: 'common.cancel',
                                        fallback: 'Cancel',
                                    }}
                                />
                            </Button>
                            <Button type="submit" disabled={isLoading}>
                                <LabelText
                                    label={{
                                        key: 'common.save',
                                        fallback: 'Save',
                                    }}
                                />
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}
