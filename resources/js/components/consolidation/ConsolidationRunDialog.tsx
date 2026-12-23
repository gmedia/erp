import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { TextareaField } from '@/components/common/TextareaField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import type {
    ConsolidationRunPayload,
    MutationResult,
} from '@/hooks/useConsolidationRuns';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2 } from 'lucide-react';
import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

const runFormSchema = z.object({
    parent_company_id: z.string().min(1, {
        message: 'validation.consolidation_run.parent_company_required',
    }),
    fiscal_year_id: z.string().min(1, {
        message: 'validation.consolidation_run.fiscal_year_required',
    }),
    as_of_date: z.string().min(1, {
        message: 'validation.consolidation_run.as_of_date_required',
    }),
    reporting_currency_id: z.string().min(1, {
        message: 'validation.consolidation_run.reporting_currency_required',
    }),
    notes: z.string().max(2000).optional(),
});

type RunFormValues = z.infer<typeof runFormSchema>;

const EMPTY_VALUES: RunFormValues = {
    parent_company_id: '',
    fiscal_year_id: '',
    as_of_date: '',
    reporting_currency_id: '',
    notes: '',
};

interface Named {
    id: number;
    name: string;
    code?: string;
}

interface ConsolidationRunDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    loading: boolean;
    onSubmit: (
        payload: ConsolidationRunPayload,
    ) => Promise<MutationResult<unknown>>;
}

const labelOf = (item: Named): string =>
    item.code ? `${item.code} - ${item.name}` : item.name;

export function ConsolidationRunDialog({
    open,
    onOpenChange,
    loading,
    onSubmit,
}: Readonly<ConsolidationRunDialogProps>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`form_fields.consolidation_runs.${key}`);
    const form = useForm<RunFormValues>({
        resolver: zodResolver(runFormSchema),
        defaultValues: EMPTY_VALUES,
    });

    // Reset penuh setiap dialog dibuka agar tidak membawa sisa input run sebelumnya.
    useEffect(() => {
        if (open) {
            form.reset(EMPTY_VALUES);
        }
    }, [open, form]);

    const handleSubmit = async (values: RunFormValues) => {
        const result = await onSubmit({
            parent_company_id: Number(values.parent_company_id),
            fiscal_year_id: Number(values.fiscal_year_id),
            as_of_date: values.as_of_date,
            reporting_currency_id: Number(values.reporting_currency_id),
            ...(values.notes ? { notes: values.notes } : {}),
        });

        if (result.errors) {
            Object.entries(result.errors).forEach(([field, messages]) => {
                form.setError(field as keyof RunFormValues, {
                    type: 'server',
                    message: messages[0],
                });
            });

            return;
        }

        if (result.data) {
            onOpenChange(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent mobileFullscreen className="sm:max-w-[480px]">
                <Form {...form}>
                    <form
                        onSubmit={form.handleSubmit(handleSubmit)}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <DialogHeader>
                            <DialogTitle>{p('run_title')}</DialogTitle>
                            <DialogDescription>
                                {p('run_description')}
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-4 py-4">
                            <AsyncSelectField<Named>
                                name="parent_company_id"
                                label={p('parent_company')}
                                placeholder={p('parent_company_placeholder')}
                                url="/api/companies/options?is_active=1"
                                labelFn={labelOf}
                                valueFn={(item) => String(item.id)}
                            />
                            <AsyncSelectField<Named>
                                name="fiscal_year_id"
                                label={p('fiscal_year')}
                                placeholder={p('fiscal_year_placeholder')}
                                url="/api/fiscal-years"
                                labelFn={labelOf}
                                valueFn={(item) => String(item.id)}
                            />
                            <DatePickerField
                                name="as_of_date"
                                label={p('as_of_date')}
                                placeholder={p('as_of_date_placeholder')}
                            />
                            <AsyncSelectField<Named>
                                name="reporting_currency_id"
                                label={p('reporting_currency')}
                                placeholder={p(
                                    'reporting_currency_placeholder',
                                )}
                                url="/api/currencies?is_active=1"
                                labelFn={labelOf}
                                valueFn={(item) => String(item.id)}
                            />
                            <TextareaField
                                name="notes"
                                label={p('notes')}
                                placeholder={p('notes_placeholder')}
                                rows={2}
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={loading}
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" disabled={loading}>
                                {loading && (
                                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                )}
                                {p('run_submit')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}
