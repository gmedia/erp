'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { LabelText } from '@/components/common/TranslatedText';
import { formatIdr } from '@/components/fx/fx-helpers';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import {
    fxRevaluationFormSchema,
    type FxRevaluationFormData,
} from '@/utils/schemas';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useWatch } from 'react-hook-form';
import type { FxRevaluationLine } from './FxRevaluationColumns';

interface PreviewResult {
    lines: FxRevaluationLine[];
    total_unrealized_gain: string;
    total_unrealized_loss: string;
    net_unrealized_fx: string;
}

interface FxRevaluationCreateDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

const getDefaults = (): FxRevaluationFormData => ({
    revaluation_date: '',
    branch_id: '',
    auto_reverse: false,
    reverse_date: '',
    notes: '',
});

const toPayload = (values: FxRevaluationFormData) => ({
    revaluation_date: values.revaluation_date,
    branch_id: values.branch_id ? Number(values.branch_id) : null,
    auto_reverse: values.auto_reverse,
    reverse_date: values.auto_reverse ? values.reverse_date || null : null,
    notes: values.notes || null,
});

export function FxRevaluationCreateDialog({
    open,
    onOpenChange,
}: Readonly<FxRevaluationCreateDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [preview, setPreview] = useState<PreviewResult | null>(null);
    const [previewing, setPreviewing] = useState(false);

    const form = useEntityForm<FxRevaluationFormData>({
        schema: fxRevaluationFormSchema,
        getDefaults,
    });

    const autoReverse = useWatch({
        control: form.control,
        name: 'auto_reverse',
    });

    const handleClose = (next: boolean) => {
        if (!next) {
            setPreview(null);
            form.reset(getDefaults());
        }
        onOpenChange(next);
    };

    const handlePreview = async () => {
        const valid = await form.trigger();
        if (!valid) {
            return;
        }
        setPreviewing(true);
        try {
            const response = await axiosInstance.post<{ data: PreviewResult }>(
                '/api/fx-revaluations/preview',
                toPayload(form.getValues()),
            );
            setPreview(response.data.data);
        } catch (error: unknown) {
            setPreview(null);
            handleApiError(error, t('fx.revaluation.preview_failed'));
        } finally {
            setPreviewing(false);
        }
    };

    const handleSaveDraft = async (values: FxRevaluationFormData) => {
        try {
            await axiosInstance.post('/api/fx-revaluations', toPayload(values));
            await queryClient.invalidateQueries({
                queryKey: ['fx-revaluations'],
            });
            handleClose(false);
        } catch (error: unknown) {
            handleApiError(error, t('fx.revaluation.save_failed'));
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={handleClose}
            title={t('fx.revaluation.create_title')}
            onSubmit={handleSaveDraft}
            submitLabel={t('fx.revaluation.save_draft')}
            isLoading={previewing}
            submitDisabled={!preview}
            className="sm:max-w-[720px]"
        >
            <DatePickerField
                name="revaluation_date"
                label={{
                    key: 'fx.column.revaluation_date',
                    fallback: 'Revaluation Date',
                }}
            />
            <div className="flex items-center gap-2">
                <Checkbox
                    id="fx-auto-reverse"
                    checked={autoReverse}
                    onCheckedChange={(checked) => {
                        form.setValue('auto_reverse', checked === true, {
                            shouldValidate: true,
                        });
                        setPreview(null);
                    }}
                />
                <Label htmlFor="fx-auto-reverse">
                    <LabelText
                        label={{
                            key: 'fx.revaluation.auto_reverse',
                            fallback: 'Auto-reverse the journal',
                        }}
                    />
                </Label>
            </div>
            {autoReverse && (
                <DatePickerField
                    name="reverse_date"
                    label={{
                        key: 'fx.revaluation.reverse_date',
                        fallback: 'Reverse Date (after revaluation date)',
                    }}
                />
            )}
            <TextareaField
                name="notes"
                label={{ key: 'fx.form.notes', fallback: 'Notes' }}
            />

            <Button
                type="button"
                variant="outline"
                onClick={handlePreview}
                disabled={previewing}
                className="w-full sm:w-auto"
            >
                <LabelText
                    label={{
                        key: 'fx.revaluation.preview',
                        fallback: 'Preview',
                    }}
                />
            </Button>

            {preview && (
                <div
                    className="grid gap-2"
                    data-testid="fx-revaluation-preview"
                >
                    <div className="overflow-x-auto rounded-md border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        <LabelText
                                            label={{
                                                key: 'fx.column.document_number',
                                                fallback: 'Document',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead>
                                        <LabelText
                                            label={{
                                                key: 'fx.column.partner',
                                                fallback: 'Partner',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead>
                                        <LabelText
                                            label={{
                                                key: 'fx.column.currency_code',
                                                fallback: 'Currency',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead className="text-right">
                                        <LabelText
                                            label={{
                                                key: 'fx.column.unrealized',
                                                fallback: 'Unrealized FX',
                                            }}
                                        />
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {preview.lines.map((line) => (
                                    <TableRow key={line.id}>
                                        <TableCell>
                                            {line.document_number}
                                        </TableCell>
                                        <TableCell>
                                            {line.partner_name ?? '-'}
                                        </TableCell>
                                        <TableCell>{line.currency}</TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatIdr(
                                                line.unrealized_fx_gain_loss,
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <div className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                        <p>
                            <LabelText
                                label={{
                                    key: 'fx.column.gain',
                                    fallback: 'Unrealized Gain',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(preview.total_unrealized_gain)}
                            </span>
                        </p>
                        <p>
                            <LabelText
                                label={{
                                    key: 'fx.column.loss',
                                    fallback: 'Unrealized Loss',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(preview.total_unrealized_loss)}
                            </span>
                        </p>
                        <p className="font-medium">
                            <LabelText
                                label={{
                                    key: 'fx.column.net',
                                    fallback: 'Net Unrealized',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(preview.net_unrealized_fx)}
                            </span>
                        </p>
                    </div>
                </div>
            )}
        </EntityForm>
    );
}
