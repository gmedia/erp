'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect } from 'react';
import { useForm, type UseFormReturn } from 'react-hook-form';
import * as z from 'zod';

import EntityForm from '@/components/common/EntityForm';
import { HelpHint } from '@/components/common/HelpHint';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import {
    INCOME_STATEMENT_CATEGORIES,
    type Account,
    type AccountType,
    type IncomeStatementCategory,
    type NormalBalance,
} from '@/types/account';

const accountSchema = z.object({
    coa_version_id: z.number(),
    parent_id: z.number().nullable(),
    code: z.string().min(1, 'validation.account.code_required'),
    name: z.string().min(1, 'validation.account.name_required'),
    type: z.enum(['asset', 'liability', 'equity', 'revenue', 'expense']),
    sub_type: z.string().optional().nullable(),
    income_statement_category: z.enum(INCOME_STATEMENT_CATEGORIES).nullable(),
    normal_balance: z.enum(['debit', 'credit']),
    level: z.number().min(1),
    is_active: z.boolean().default(true),
    is_cash_flow: z.boolean().default(false),
    description: z.string().optional().nullable(),
});

const DEFAULT_CATEGORY = 'default';

const isProfitLossType = (type: AccountType) =>
    type === 'revenue' || type === 'expense';

export type AccountFormData = z.infer<typeof accountSchema>;

interface AccountFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    coaVersionId: number;
    parentAccount?: Account | null;
    account?: Account | null;
    onSubmit: (data: AccountFormData) => void;
    isLoading?: boolean;
}

export function AccountForm({
    open,
    onOpenChange,
    coaVersionId,
    parentAccount,
    account,
    onSubmit,
    isLoading = false,
}: Readonly<AccountFormProps>) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.accounts.${key}`);
        return translated === `form_fields.accounts.${key}`
            ? fallback
            : translated;
    };
    const translateAccountMessage = (message?: string) => {
        if (!message) {
            return message;
        }
        const translated = t(message);
        return translated === message ? message : translated;
    };
    const form = useForm<z.input<typeof accountSchema>>({
        resolver: zodResolver(accountSchema),
        defaultValues: {
            coa_version_id: coaVersionId,
            parent_id: null,
            code: '',
            name: '',
            type: 'asset',
            sub_type: '',
            income_statement_category: null,
            normal_balance: 'debit',
            level: 1,
            is_active: true,
            is_cash_flow: false,
            description: '',
        },
    });

    useEffect(() => {
        if (open) {
            if (account) {
                form.reset({
                    coa_version_id: account.coa_version_id,
                    parent_id: account.parent_id,
                    code: account.code,
                    name: account.name,
                    type: account.type,
                    sub_type: account.sub_type || '',
                    income_statement_category:
                        account.income_statement_category,
                    normal_balance: account.normal_balance,
                    level: account.level,
                    is_active: account.is_active,
                    is_cash_flow: account.is_cash_flow,
                    description: account.description || '',
                });
            } else if (parentAccount) {
                form.reset({
                    coa_version_id: coaVersionId,
                    parent_id: parentAccount.id,
                    code: '',
                    name: '',
                    type: parentAccount.type,
                    sub_type: '',
                    income_statement_category: null,
                    normal_balance: parentAccount.normal_balance,
                    level: parentAccount.level + 1,
                    is_active: true,
                    is_cash_flow: false,
                    description: '',
                });
            } else {
                form.reset({
                    coa_version_id: coaVersionId,
                    parent_id: null,
                    code: '',
                    name: '',
                    type: 'asset',
                    sub_type: '',
                    income_statement_category: null,
                    normal_balance: 'debit',
                    level: 1,
                    is_active: true,
                    is_cash_flow: false,
                    description: '',
                });
            }
        }
    }, [open, account, parentAccount, coaVersionId, form]);

    return (
        <EntityForm
            open={open}
            onOpenChange={onOpenChange}
            title={
                account
                    ? fl('edit_title', 'Edit Account')
                    : fl('create_title', 'Create Account')
            }
            form={
                form as unknown as UseFormReturn<
                    AccountFormData,
                    unknown,
                    AccountFormData
                >
            }
            onSubmit={
                onSubmit as unknown as (
                    data: z.input<typeof accountSchema>,
                ) => void
            }
            isLoading={isLoading}
        >
            <div className="grid gap-4 py-4">
                {parentAccount && (
                    <div className="rounded-md bg-muted p-2 text-sm">
                        {fl('parent', 'Parent')}:{' '}
                        <strong>
                            {parentAccount.code} - {parentAccount.name}
                        </strong>
                    </div>
                )}

                <div className="grid grid-cols-4 items-center gap-4">
                    <Label htmlFor="code" className="text-right">
                        {fl('code', 'Code')}
                    </Label>
                    <div className="col-span-3">
                        <Input id="code" {...form.register('code')} />
                        {form.formState.errors.code && (
                            <p className="mt-1 text-xs text-destructive">
                                {translateAccountMessage(
                                    form.formState.errors.code.message,
                                )}
                            </p>
                        )}
                    </div>
                </div>

                <div className="grid grid-cols-4 items-center gap-4">
                    <Label htmlFor="name" className="text-right">
                        {fl('name', 'Name')}
                    </Label>
                    <div className="col-span-3">
                        <Input id="name" {...form.register('name')} />
                        {form.formState.errors.name && (
                            <p className="mt-1 text-xs text-destructive">
                                {translateAccountMessage(
                                    form.formState.errors.name.message,
                                )}
                            </p>
                        )}
                    </div>
                </div>

                <div className="grid grid-cols-4 items-center gap-4">
                    <div className="flex items-center justify-end gap-1">
                        <Label htmlFor="type" className="text-right">
                            {fl('type', 'Type')}
                        </Label>
                        <HelpHint term="account.type" />
                    </div>
                    <div className="col-span-3">
                        <Select
                            value={form.watch('type')}
                            onValueChange={(val) => {
                                const type = val as AccountType;
                                form.setValue('type', type);
                                if (!isProfitLossType(type)) {
                                    form.setValue(
                                        'income_statement_category',
                                        null,
                                    );
                                }
                            }}
                            disabled={!!parentAccount}
                        >
                            <SelectTrigger>
                                <SelectValue
                                    placeholder={fl(
                                        'type_placeholder',
                                        'Select type',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="asset">
                                    {fl('type_asset', 'Asset')}
                                </SelectItem>
                                <SelectItem value="liability">
                                    {fl('type_liability', 'Liability')}
                                </SelectItem>
                                <SelectItem value="equity">
                                    {fl('type_equity', 'Equity')}
                                </SelectItem>
                                <SelectItem value="revenue">
                                    {fl('type_revenue', 'Revenue')}
                                </SelectItem>
                                <SelectItem value="expense">
                                    {fl('type_expense', 'Expense')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                <div className="grid grid-cols-4 items-center gap-4">
                    <div className="flex items-center justify-end gap-1">
                        <Label htmlFor="normal_balance" className="text-right">
                            {fl('normal_balance', 'Normal Balance')}
                        </Label>
                        <HelpHint term="account.normal_balance" />
                    </div>
                    <div className="col-span-3">
                        <Select
                            value={form.watch('normal_balance')}
                            onValueChange={(val) =>
                                form.setValue(
                                    'normal_balance',
                                    val as NormalBalance,
                                )
                            }
                        >
                            <SelectTrigger>
                                <SelectValue
                                    placeholder={fl(
                                        'normal_balance_placeholder',
                                        'Select normal balance',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="debit">
                                    {fl('normal_balance_debit', 'Debit')}
                                </SelectItem>
                                <SelectItem value="credit">
                                    {fl('normal_balance_credit', 'Credit')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                {isProfitLossType(form.watch('type')) && (
                    <div className="grid grid-cols-4 items-start gap-4">
                        <Label
                            htmlFor="income_statement_category"
                            className="mt-2 text-right"
                        >
                            {t('accounts.income_statement_category.label')}
                        </Label>
                        <div className="col-span-3 grid gap-1">
                            <Select
                                value={
                                    form.watch('income_statement_category') ??
                                    DEFAULT_CATEGORY
                                }
                                onValueChange={(val) =>
                                    form.setValue(
                                        'income_statement_category',
                                        val === DEFAULT_CATEGORY
                                            ? null
                                            : (val as IncomeStatementCategory),
                                    )
                                }
                            >
                                <SelectTrigger id="income_statement_category">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={DEFAULT_CATEGORY}>
                                        {t(
                                            'accounts.income_statement_category.default',
                                        )}
                                    </SelectItem>
                                    {INCOME_STATEMENT_CATEGORIES.map(
                                        (category) => (
                                            <SelectItem
                                                key={category}
                                                value={category}
                                            >
                                                {t(
                                                    `psak118.category.${category}`,
                                                )}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <p className="text-xs text-muted-foreground">
                                {t('accounts.income_statement_category.hint')}
                            </p>
                        </div>
                    </div>
                )}

                <div className="grid grid-cols-4 items-center gap-4">
                    <Label htmlFor="is_active" className="text-right">
                        {fl('active', 'Active')}
                    </Label>
                    <div className="col-span-3 flex items-center space-x-2">
                        <Checkbox
                            id="is_active"
                            checked={form.watch('is_active')}
                            onCheckedChange={(checked) =>
                                form.setValue('is_active', !!checked)
                            }
                        />
                        <Label
                            htmlFor="is_active"
                            className="text-sm font-normal"
                        >
                            {fl(
                                'active_hint',
                                'Account is available for transactions',
                            )}
                        </Label>
                    </div>
                </div>

                <div className="grid grid-cols-4 items-center gap-4">
                    <div className="flex items-center justify-end gap-1">
                        <Label htmlFor="is_cash_flow" className="text-right">
                            {fl('cash_flow', 'Cash Flow')}
                        </Label>
                        <HelpHint term="account.cash_flow" />
                    </div>
                    <div className="col-span-3 flex items-center space-x-2">
                        <Checkbox
                            id="is_cash_flow"
                            checked={form.watch('is_cash_flow')}
                            onCheckedChange={(checked) =>
                                form.setValue('is_cash_flow', !!checked)
                            }
                        />
                        <Label
                            htmlFor="is_cash_flow"
                            className="text-sm font-normal"
                        >
                            {fl(
                                'cash_flow_hint',
                                'Include in Cash Flow report',
                            )}
                        </Label>
                    </div>
                </div>

                <div className="grid grid-cols-4 items-start gap-4">
                    <Label htmlFor="description" className="mt-2 text-right">
                        {fl('description', 'Description')}
                    </Label>
                    <div className="col-span-3">
                        <Textarea
                            id="description"
                            {...form.register('description')}
                            rows={3}
                        />
                    </div>
                </div>
            </div>
        </EntityForm>
    );
}
