'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { z } from 'zod';
import type { FxRevaluation } from './FxRevaluationColumns';

interface FxRevaluationReverseDialogProps {
    item: FxRevaluation | null;
    onClose: () => void;
}

const buildReverseSchema = (revaluationDate: string) =>
    z.object({
        reverse_date: z
            .string()
            .optional()
            .nullable()
            .refine((value) => !value || value > revaluationDate, {
                message:
                    'validation.fx_revaluation.reverse_date_after_revaluation',
            }),
    });

type ReverseFormData = { reverse_date: string | null | undefined };

export function FxRevaluationReverseDialog({
    item,
    onClose,
}: Readonly<FxRevaluationReverseDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const form = useEntityForm<ReverseFormData>({
        schema: buildReverseSchema(item?.revaluation_date ?? ''),
        getDefaults: () => ({ reverse_date: '' }),
    });

    const handleReverse = async (values: ReverseFormData) => {
        if (!item) {
            return;
        }
        try {
            await axiosInstance.post(
                `/api/fx-revaluations/${item.ulid}/reverse`,
                {
                    reverse_date: values.reverse_date || null,
                },
            );
            await queryClient.invalidateQueries({
                queryKey: ['fx-revaluations'],
            });
            onClose();
        } catch (error: unknown) {
            handleApiError(error, t('fx.revaluation.reverse_failed'));
        }
    };

    return (
        <EntityForm
            form={form}
            open={item !== null}
            onOpenChange={(next) => {
                if (!next) {
                    form.reset({ reverse_date: '' });
                    onClose();
                }
            }}
            title={t('fx.revaluation.reverse_title')}
            onSubmit={handleReverse}
            submitLabel={t('fx.action.reverse')}
            className="sm:max-w-[480px]"
        >
            <DatePickerField
                name="reverse_date"
                label={{
                    key: 'fx.revaluation.reverse_date_optional',
                    fallback: 'Reverse Date (optional)',
                }}
            />
        </EntityForm>
    );
}
