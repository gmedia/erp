import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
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
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import type {
    ConsolidationEliminationPayload,
    MutationResult,
} from '@/hooks/useConsolidationRuns';
import { usePermissions } from '@/hooks/usePermissions';
import { formatMoney } from '@/lib/consolidation-statements';
import {
    MANUAL_ELIMINATION_TYPES,
    type ConsolidationElimination,
} from '@/types/consolidation';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2, Trash2 } from 'lucide-react';
import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

const MONEY_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;

const eliminationFormSchema = z
    .object({
        elimination_type: z.string().min(1, {
            message: 'validation.consolidation_elimination.type_required',
        }),
        debit_account_code: z.string().min(1, {
            message: 'validation.consolidation_elimination.debit_required',
        }),
        credit_account_code: z.string().min(1, {
            message: 'validation.consolidation_elimination.credit_required',
        }),
        amount: z
            .string()
            .min(1, {
                message: 'validation.consolidation_elimination.amount_required',
            })
            .regex(MONEY_PATTERN, {
                message: 'validation.consolidation_elimination.amount_invalid',
            })
            .refine((value) => Number(value) > 0, {
                message: 'validation.consolidation_elimination.amount_positive',
            }),
        description: z.string().max(2000).optional(),
    })
    .refine((value) => value.debit_account_code !== value.credit_account_code, {
        path: ['credit_account_code'],
        message: 'validation.consolidation_elimination.accounts_different',
    });

type EliminationFormValues = z.infer<typeof eliminationFormSchema>;

const EMPTY_VALUES: EliminationFormValues = {
    elimination_type: '',
    debit_account_code: '',
    credit_account_code: '',
    amount: '',
    description: '',
};

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

interface ConsolidationEliminationDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    loading: boolean;
    /** Izin tulis (`consolidation_report.run`) pada run yang belum terkunci. */
    canManage: boolean;
    manualEliminations: ConsolidationElimination[];
    onSubmit: (
        payload: ConsolidationEliminationPayload,
    ) => Promise<MutationResult<unknown>>;
    onRemove: (ulid: string) => void;
}

const accountLabel = (item: AccountOption): string =>
    `${item.code} - ${item.name}`;

export function ConsolidationEliminationDialog({
    open,
    onOpenChange,
    loading,
    canManage,
    manualEliminations,
    onSubmit,
    onRemove,
}: Readonly<ConsolidationEliminationDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    // Form memuat lookup `/api/accounts` (izin `account`); tanpa izin itu form tidak dirender.
    const canAdd = canManage && can('account');
    const p = (key: string) =>
        t(`form_fields.consolidation_eliminations.${key}`);
    const form = useForm<EliminationFormValues>({
        resolver: zodResolver(eliminationFormSchema),
        defaultValues: EMPTY_VALUES,
    });

    // Reset penuh setiap dialog dibuka agar tidak membawa sisa input sebelumnya.
    useEffect(() => {
        if (open) {
            form.reset(EMPTY_VALUES);
        }
    }, [open, form]);

    const typeOptions = MANUAL_ELIMINATION_TYPES.map((type) => ({
        value: type,
        label: p(`type_${type}`),
    }));

    const handleSubmit = async (values: EliminationFormValues) => {
        const result = await onSubmit({
            elimination_type: values.elimination_type,
            debit_account_code: values.debit_account_code,
            credit_account_code: values.credit_account_code,
            amount: values.amount,
            ...(values.description ? { description: values.description } : {}),
        });

        if (result.errors) {
            Object.entries(result.errors).forEach(([field, messages]) => {
                form.setError(field as keyof EliminationFormValues, {
                    type: 'server',
                    message: messages[0],
                });
            });

            return;
        }

        if (result.data) {
            form.reset(EMPTY_VALUES);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent mobileFullscreen className="sm:max-w-[560px]">
                <DialogHeader>
                    <DialogTitle>{p('add_title')}</DialogTitle>
                    <DialogDescription>
                        {p('add_description')}
                    </DialogDescription>
                </DialogHeader>
                {canAdd ? (
                    <Form {...form}>
                        <form
                            onSubmit={form.handleSubmit(handleSubmit)}
                            className="grid gap-4 py-2"
                        >
                            <SelectField
                                name="elimination_type"
                                label={p('elimination_type')}
                                placeholder={p('elimination_type_placeholder')}
                                options={typeOptions}
                            />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <AsyncSelectField<AccountOption>
                                    name="debit_account_code"
                                    label={p('debit_account')}
                                    placeholder={p('account_placeholder')}
                                    url="/api/accounts?is_active=1&has_children=0"
                                    labelFn={accountLabel}
                                    valueFn={(item) => item.code}
                                />
                                <AsyncSelectField<AccountOption>
                                    name="credit_account_code"
                                    label={p('credit_account')}
                                    placeholder={p('account_placeholder')}
                                    url="/api/accounts?is_active=1&has_children=0"
                                    labelFn={accountLabel}
                                    valueFn={(item) => item.code}
                                />
                            </div>
                            <InputField
                                name="amount"
                                label={p('amount')}
                                placeholder={p('amount_placeholder')}
                                inputMode="decimal"
                            />
                            <TextareaField
                                name="description"
                                label={p('description')}
                                placeholder={p('description_placeholder')}
                                rows={2}
                            />
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={loading}
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('common.close')}
                                </Button>
                                <Button type="submit" disabled={loading}>
                                    {loading && (
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                    )}
                                    {p('add_submit')}
                                </Button>
                            </DialogFooter>
                        </form>
                    </Form>
                ) : null}

                <div
                    className="grid gap-2 border-t pt-3"
                    data-testid="consolidation-manual-eliminations"
                >
                    <h3 className="text-sm font-semibold">
                        {p('existing_title')}
                    </h3>
                    {manualEliminations.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {p('existing_empty')}
                        </p>
                    ) : (
                        manualEliminations.map((elimination) => (
                            <div
                                key={elimination.ulid}
                                className="flex items-center justify-between gap-3 rounded-lg border p-2"
                            >
                                <div className="min-w-0 text-sm">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge variant="outline">
                                            {p(
                                                `type_${elimination.elimination_type}`,
                                            )}
                                        </Badge>
                                        <span className="font-mono text-xs">
                                            {elimination.debit_account_code} /{' '}
                                            {elimination.credit_account_code}
                                        </span>
                                    </div>
                                    <div className="tabular-nums">
                                        {formatMoney(elimination.amount)}
                                    </div>
                                </div>
                                {canManage ? (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        disabled={loading || !elimination.ulid}
                                        aria-label={p('remove')}
                                        onClick={() =>
                                            elimination.ulid &&
                                            onRemove(elimination.ulid)
                                        }
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </Button>
                                ) : null}
                            </div>
                        ))
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
