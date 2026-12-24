'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useReverseJournalEntry } from '@/hooks/useJournalEntryReversal';
import type { JournalEntry } from '@/types/journal-entry';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { todayIso } from '@/utils/treasury-helpers';
import { memo, useMemo, useRef } from 'react';
import * as z from 'zod';

const REASON_MAX_LENGTH = 180;

function createReversalSchema(entryDate: string) {
    return z.object({
        reversal_date: z
            .string()
            .refine((value) => value === '' || value >= entryDate, {
                message: 'validation.journal_entry_reversal.date_before_entry',
            }),
        reason: z.string().max(REASON_MAX_LENGTH, {
            message: 'validation.journal_entry_reversal.reason_max',
        }),
    });
}

type ReversalFormData = z.infer<ReturnType<typeof createReversalSchema>>;

interface JournalEntryReverseDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entry: JournalEntry;
}

function getDefaults(entry?: JournalEntry | null): ReversalFormData {
    const today = todayIso();
    const entryDate = entry?.entry_date ?? '';

    return {
        reversal_date: entryDate > today ? entryDate : today,
        reason: '',
    };
}

function ReverseInner({
    open,
    onOpenChange,
    entry,
}: Readonly<JournalEntryReverseDialogProps>) {
    const { t } = useTranslation();
    const schema = useMemo(
        () => createReversalSchema(entry.entry_date),
        [entry.entry_date],
    );
    const form = useEntityForm<ReversalFormData, JournalEntry>({
        schema,
        getDefaults,
        entity: entry,
    });
    const { mutateAsync, isPending } = useReverseJournalEntry(entry.ulid);
    // `isPending` baru berlaku setelah render ulang, jadi klik ganda yang cepat masih mengirim dua kali.
    const submitting = useRef(false);

    const submit = async (values: ReversalFormData) => {
        if (submitting.current) {
            return;
        }
        submitting.current = true;

        try {
            await mutateAsync({
                reversal_date: values.reversal_date || null,
                reason: values.reason.trim() || null,
            });
            onOpenChange(false);
        } catch (error: unknown) {
            handleApiError(error, t('page.journal_entries.reverse.failed'));
            const fieldErrors = mapFirstValidationErrors(error);
            for (const field of ['reversal_date', 'reason'] as const) {
                if (fieldErrors[field]) {
                    form.setError(field, { message: fieldErrors[field] });
                }
            }
        } finally {
            submitting.current = false;
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.journal_entries.reverse.title')}
            submitLabel={t('page.journal_entries.reverse.action')}
            isLoading={isPending}
            className="sm:max-w-[560px]"
            onSubmit={submit}
        >
            <Alert>
                <AlertDescription>
                    {t('page.journal_entries.reverse.description', {
                        number: entry.entry_number,
                    })}
                </AlertDescription>
            </Alert>
            <DatePickerField
                name="reversal_date"
                label={{
                    key: 'page.journal_entries.reverse.date',
                    fallback: 'Reversal Date (optional)',
                }}
            />
            <InputField
                name="reason"
                maxLength={REASON_MAX_LENGTH}
                label={{
                    key: 'page.journal_entries.reverse.reason',
                    fallback: 'Reason (optional)',
                }}
                placeholder={{
                    key: 'page.journal_entries.reverse.reason_placeholder',
                    fallback: 'e.g., Posted to the wrong account',
                }}
            />
        </EntityForm>
    );
}

/** Dialog konfirmasi jurnal pembalik; dipasang ulang tiap dibuka. */
export const JournalEntryReverseDialog = memo<JournalEntryReverseDialogProps>(
    function JournalEntryReverseDialog(props) {
        return (
            <ReverseInner
                key={props.open ? `reverse-${props.entry.ulid}` : 'closed'}
                {...props}
            />
        );
    },
);
