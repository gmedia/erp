'use client';

import { PageHeader } from '@/components/common/PageHeader';
import {
    LeaseJournalMobileList,
    LeaseScheduleMobileList,
} from '@/components/leases/LeaseDetailMobile';
import {
    journalBookVariant,
    journalStatusLabel,
    scheduleStatusVariant,
    ui,
    type LeaseSchedule,
    type LeaseScheduleJournal,
} from '@/components/leases/lease-display';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import { toDateInputValue } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import {
    formatCurrency,
    formatDate,
    formatNumber,
    formatPercent,
} from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MoreHorizontal } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';
import { z } from 'zod';

const API = '/api/leases';
const ALL = 'all';
const NONE = 'none';
const STATUSES = [
    'draft',
    'active',
    'modified',
    'terminated',
    'completed',
] as const;
const TIMINGS = ['arrears', 'advance'] as const;
const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const DECIMAL = /^\d+(?:\.\d+)?$/;

const dateString = z.string().trim().regex(DATE_ONLY);
const decimalString = z.string().trim().regex(DECIMAL);
const optionalDecimalString = z.union([z.literal(''), decimalString]);
const optionalIdString = z.string().regex(/^\d*$/);

const createLeaseSchema = z.object({
    branch_id: z.string().trim().regex(/^\d+$/),
    contract_number: z.string().trim().min(1).max(60),
    asset_description: z.string().trim().min(1).max(255),
    commencement_date: dateString,
    term_months: z
        .string()
        .trim()
        .regex(/^\d+$/)
        .refine((value) => Number.parseInt(value, 10) >= 1),
    payment_timing: z.enum(TIMINGS),
    monthly_payment_amount: decimalString,
    annual_ibr_percent: decimalString,
    initial_direct_cost: optionalDecimalString,
    restoration_provision: optionalDecimalString,
    residual_guarantee: optionalDecimalString,
    tax_book_treatment: z.enum([
        'operating_straight_line',
        'same_as_statutory',
    ]),
    is_short_term_exempt: z.boolean(),
    is_low_value_exempt: z.boolean(),
    rou_account_id: optionalIdString,
    accum_depr_account_id: optionalIdString,
    liability_account_id: optionalIdString,
    interest_expense_account_id: optionalIdString,
    depreciation_expense_account_id: optionalIdString,
    rent_clearing_account_id: optionalIdString,
    restoration_provision_account_id: optionalIdString,
    fiscal_rent_expense_account_id: optionalIdString,
});

type LeaseFormState = z.infer<typeof createLeaseSchema>;

const previewSchema = createLeaseSchema.pick({
    commencement_date: true,
    term_months: true,
    payment_timing: true,
    monthly_payment_amount: true,
    annual_ibr_percent: true,
    initial_direct_cost: true,
    restoration_provision: true,
    residual_guarantee: true,
    is_short_term_exempt: true,
    is_low_value_exempt: true,
});

const remeasureSchema = z.object({
    new_monthly_payment_amount: decimalString,
    new_annual_ibr_percent: decimalString,
    new_term_months: z
        .string()
        .trim()
        .regex(/^\d+$/)
        .refine((value) => Number.parseInt(value, 10) >= 1),
    remeasurement_date: dateString,
    exchange_rate: z.union([
        z.literal(''),
        z
            .string()
            .trim()
            .regex(DECIMAL)
            .refine((value) => Number.parseFloat(value) > 0),
    ]),
});

type RemeasureFormState = z.infer<typeof remeasureSchema>;

type AccountFieldKey =
    | 'rou_account_id'
    | 'accum_depr_account_id'
    | 'liability_account_id'
    | 'interest_expense_account_id'
    | 'depreciation_expense_account_id'
    | 'rent_clearing_account_id'
    | 'restoration_provision_account_id'
    | 'fiscal_rent_expense_account_id';

interface LeaseContract {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    contract_number: string;
    asset_description: string;
    currency_code: string;
    exchange_rate: string;
    commencement_date: string;
    end_date: string;
    term_months: number;
    payment_timing: 'arrears' | 'advance';
    monthly_payment_amount: string;
    annual_ibr_percent: string;
    initial_direct_cost: string;
    restoration_provision: string;
    residual_guarantee: string;
    is_short_term_exempt: boolean;
    is_low_value_exempt: boolean;
    tax_book_treatment: string;
    initial_liability_amount: string;
    initial_rou_amount: string;
    initial_liability_functional: string;
    initial_rou_functional: string;
    status: string;
    version: number;
    notes: string | null;
    schedules?: LeaseSchedule[];
    schedule_journals?: LeaseScheduleJournal[];
}

interface LeasePreview {
    initial_liability_amount: string;
    initial_rou_amount: string;
    initial_liability_functional: string;
    initial_rou_functional: string;
    schedule: Array<Record<string, unknown>>;
}

interface PaginatedResponse<T> {
    data: T[];
    current_page?: number;
    last_page?: number;
    per_page?: number;
    total?: number;
}

interface BranchOption {
    id: number;
    name: string;
}

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

interface PreviewPayload {
    term_months: number;
    payment_timing: 'arrears' | 'advance';
    monthly_payment_amount: string;
    annual_ibr_percent: string;
    initial_direct_cost: string;
    restoration_provision: string;
    residual_guarantee: string;
    exchange_rate: string;
    commencement_date: string;
    is_short_term_exempt: boolean;
    is_low_value_exempt: boolean;
}

interface CreateLeasePayload {
    branch_id: number;
    contract_number: string;
    asset_description: string;
    commencement_date: string;
    end_date: string;
    term_months: number;
    payment_timing: 'arrears' | 'advance';
    monthly_payment_amount: string;
    annual_ibr_percent: string;
    initial_direct_cost: string;
    restoration_provision: string;
    residual_guarantee: string;
    tax_book_treatment: 'operating_straight_line' | 'same_as_statutory';
    is_short_term_exempt: boolean;
    is_low_value_exempt: boolean;
    rou_account_id: number | null;
    accum_depr_account_id: number | null;
    liability_account_id: number | null;
    interest_expense_account_id: number | null;
    depreciation_expense_account_id: number | null;
    rent_clearing_account_id: number | null;
    restoration_provision_account_id: number | null;
    fiscal_rent_expense_account_id: number | null;
}

interface RemeasurePayload {
    new_monthly_payment_amount: string;
    new_annual_ibr_percent: string;
    new_term_months: number;
    remeasurement_date: string;
    exchange_rate?: string;
}

const EMPTY_LEASES: LeaseContract[] = [];
const EMPTY_BRANCHES: BranchOption[] = [];
const EMPTY_ACCOUNTS: AccountOption[] = [];

const ACCOUNT_FIELDS: Array<{
    key: AccountFieldKey;
    labelKey: string;
    id: string;
}> = [
    {
        key: 'rou_account_id',
        labelKey: 'create.rou_account',
        id: 'leases-rou-account',
    },
    {
        key: 'accum_depr_account_id',
        labelKey: 'create.accum_depr_account',
        id: 'leases-accum-depr-account',
    },
    {
        key: 'liability_account_id',
        labelKey: 'create.liability_account',
        id: 'leases-liability-account',
    },
    {
        key: 'interest_expense_account_id',
        labelKey: 'create.interest_expense_account',
        id: 'leases-interest-expense-account',
    },
    {
        key: 'depreciation_expense_account_id',
        labelKey: 'create.depreciation_expense_account',
        id: 'leases-depreciation-expense-account',
    },
    {
        key: 'rent_clearing_account_id',
        labelKey: 'create.rent_clearing_account',
        id: 'leases-rent-clearing-account',
    },
    {
        key: 'restoration_provision_account_id',
        labelKey: 'create.restoration_provision_account',
        id: 'leases-restoration-provision-account',
    },
    {
        key: 'fiscal_rent_expense_account_id',
        labelKey: 'create.fiscal_rent_expense_account',
        id: 'leases-fiscal-rent-expense-account',
    },
];

function exchangeRateText(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    return formatNumber(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 6,
    });
}

function defaultLeaseForm(): LeaseFormState {
    return {
        branch_id: '',
        contract_number: '',
        asset_description: '',
        commencement_date: toDateInputValue(new Date()),
        term_months: '12',
        payment_timing: 'arrears',
        monthly_payment_amount: '',
        annual_ibr_percent: '8',
        initial_direct_cost: '0',
        restoration_provision: '0',
        residual_guarantee: '0',
        tax_book_treatment: 'operating_straight_line',
        is_short_term_exempt: false,
        is_low_value_exempt: false,
        rou_account_id: '',
        accum_depr_account_id: '',
        liability_account_id: '',
        interest_expense_account_id: '',
        depreciation_expense_account_id: '',
        rent_clearing_account_id: '',
        restoration_provision_account_id: '',
        fiscal_rent_expense_account_id: '',
    };
}

function toNullableNumber(value: string): number | null {
    const trimmed = value.trim();

    if (trimmed === '') {
        return null;
    }

    const parsed = Number.parseInt(trimmed, 10);

    return Number.isFinite(parsed) ? parsed : null;
}

function addMonthsMinusOneDay(start: string, months: number): string {
    const [year, month, day] = start
        .split('-')
        .map((part) => Number.parseInt(part, 10));

    if (!year || !month || !day || months < 1) {
        return start;
    }

    const targetMonthIndex = month - 1 + months;
    const lastDay = new Date(
        Date.UTC(year, targetMonthIndex + 1, 0),
    ).getUTCDate();
    const clampedDay = Math.min(day, lastDay);
    const end = new Date(Date.UTC(year, targetMonthIndex, clampedDay));
    end.setUTCDate(end.getUTCDate() - 1);

    return end.toISOString().slice(0, 10);
}

function statusBadgeVariant(status: string): BadgeVariant {
    if (status === 'active') return 'success';
    if (status === 'draft') return 'neutral';
    if (status === 'modified') return 'warning';
    if (status === 'terminated') return 'destructive-soft';
    if (status === 'completed') return 'secondary';

    return 'outline';
}

function Field({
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
        <div className={cn('min-w-0 space-y-1.5', className)}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
        </div>
    );
}

function KpiCard({
    label,
    value,
    meta,
    testId,
    valueTitle,
}: Readonly<{
    label: string;
    value: string;
    meta: string;
    testId: string;
    valueTitle?: string;
}>) {
    return (
        <Card className="min-w-0 gap-1 py-4" data-testid={testId}>
            <CardHeader className="px-3 sm:px-4">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {label}
                </CardTitle>
            </CardHeader>
            <CardContent className="min-w-0 space-y-1 px-3 sm:px-4">
                <p
                    className="truncate text-sm leading-tight font-semibold whitespace-nowrap tabular-nums sm:text-xl xl:text-2xl"
                    data-testid={`${testId}-value`}
                    title={valueTitle ?? value}
                >
                    {value}
                </p>
                <p className="text-xs text-muted-foreground">{meta}</p>
            </CardContent>
        </Card>
    );
}

function DetailItem({
    label,
    children,
    align = 'left',
}: Readonly<{
    label: string;
    children: ReactNode;
    align?: 'left' | 'right';
}>) {
    return (
        <div className="min-w-0 space-y-1 rounded-lg bg-secondary p-3">
            <p className="text-xs text-muted-foreground">{label}</p>
            <div
                className={cn(
                    'min-w-0 text-sm break-words tabular-nums',
                    align === 'right' && 'text-right',
                )}
            >
                {children}
            </div>
        </div>
    );
}

function AccountSelect({
    id,
    label,
    value,
    accounts,
    placeholder,
    noneLabel,
    disabled,
    onChange,
}: Readonly<{
    id: string;
    label: string;
    value: string;
    accounts: AccountOption[];
    placeholder: string;
    noneLabel: string;
    disabled?: boolean;
    onChange: (value: string) => void;
}>) {
    return (
        <Field label={label} htmlFor={id}>
            <Select
                value={value || NONE}
                onValueChange={(next) => onChange(next === NONE ? '' : next)}
                disabled={disabled}
            >
                <SelectTrigger id={id} aria-label={label} data-testid={id}>
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={NONE}>{noneLabel}</SelectItem>
                    {accounts.map((account) => (
                        <SelectItem key={account.id} value={String(account.id)}>
                            {`${account.code} ${account.name}`}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    );
}

function CreateLeaseDialog({ onClose }: Readonly<{ onClose: () => void }>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [form, setForm] = useState<LeaseFormState>(defaultLeaseForm);
    const [formError, setFormError] = useState<string | null>(null);
    const [preview, setPreview] = useState<LeasePreview | null>(null);

    const branchesQuery = useQuery<BranchOption[]>({
        queryKey: ['leases-branch-options'],
        queryFn: async () => {
            const response = await axios.get('/api/branches', {
                params: { per_page: 100 },
            });

            return (response.data as { data?: BranchOption[] }).data ?? [];
        },
    });

    const accountsQuery = useQuery<AccountOption[]>({
        queryKey: ['leases-account-options'],
        queryFn: async () => {
            const response = await axios.get('/api/accounts', {
                params: {
                    per_page: 100,
                    is_active: 1,
                    has_children: 0,
                },
            });

            return (response.data as { data?: AccountOption[] }).data ?? [];
        },
    });

    const branches = branchesQuery.data ?? EMPTY_BRANCHES;
    const accounts = accountsQuery.data ?? EMPTY_ACCOUNTS;

    useEffect(() => {
        const firstBranch = branches[0];

        if (!form.branch_id && firstBranch) {
            setForm((prev) =>
                prev.branch_id
                    ? prev
                    : { ...prev, branch_id: String(firstBranch.id) },
            );
        }
    }, [branches, form.branch_id]);

    const updateForm = (patch: Partial<LeaseFormState>) => {
        setForm((prev) => ({ ...prev, ...patch }));
    };

    const previewMutation = useMutation<LeasePreview, unknown, PreviewPayload>({
        mutationFn: async (payload) => {
            const response = await axios.post(`${API}/preview`, payload);

            return response.data.data as LeasePreview;
        },
        onSuccess: (data) => {
            setPreview(data);
            setFormError(null);
        },
        onError: (error) =>
            handleApiError(error, ui(t, 'toast.preview_failed')),
    });

    const createMutation = useMutation<
        LeaseContract,
        unknown,
        CreateLeasePayload
    >({
        mutationFn: async (payload) => {
            const response = await axios.post(API, payload);

            return response.data.data as LeaseContract;
        },
        onSuccess: (contract) => {
            void queryClient.invalidateQueries({ queryKey: ['leases'] });
            toast.success(
                ui(t, 'toast.create_success', {
                    number: contract.contract_number,
                }),
            );
            onClose();
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.create_failed')),
    });

    const handlePreview = () => {
        const parsed = previewSchema.safeParse(form);

        if (!parsed.success) {
            setFormError(ui(t, 'create.preview_required'));
            return;
        }

        setFormError(null);
        previewMutation.mutate({
            term_months: Number.parseInt(parsed.data.term_months, 10),
            payment_timing: parsed.data.payment_timing,
            monthly_payment_amount: parsed.data.monthly_payment_amount,
            annual_ibr_percent: parsed.data.annual_ibr_percent,
            initial_direct_cost: parsed.data.initial_direct_cost || '0.00',
            restoration_provision: parsed.data.restoration_provision || '0.00',
            residual_guarantee: parsed.data.residual_guarantee || '0.00',
            exchange_rate: '1.000000',
            commencement_date: parsed.data.commencement_date,
            is_short_term_exempt: parsed.data.is_short_term_exempt,
            is_low_value_exempt: parsed.data.is_low_value_exempt,
        });
    };

    const handleSubmit = () => {
        const parsed = createLeaseSchema.safeParse(form);

        if (!parsed.success) {
            setFormError(ui(t, 'create.invalid_form'));
            return;
        }

        setFormError(null);
        const data = parsed.data;
        const termMonths = Number.parseInt(data.term_months, 10);

        createMutation.mutate({
            branch_id: Number.parseInt(data.branch_id, 10),
            contract_number: data.contract_number,
            asset_description: data.asset_description,
            commencement_date: data.commencement_date,
            end_date: addMonthsMinusOneDay(data.commencement_date, termMonths),
            term_months: termMonths,
            payment_timing: data.payment_timing,
            monthly_payment_amount: data.monthly_payment_amount,
            annual_ibr_percent: data.annual_ibr_percent,
            initial_direct_cost: data.initial_direct_cost || '0.00',
            restoration_provision: data.restoration_provision || '0.00',
            residual_guarantee: data.residual_guarantee || '0.00',
            tax_book_treatment: data.tax_book_treatment,
            is_short_term_exempt: data.is_short_term_exempt,
            is_low_value_exempt: data.is_low_value_exempt,
            rou_account_id: toNullableNumber(data.rou_account_id),
            accum_depr_account_id: toNullableNumber(data.accum_depr_account_id),
            liability_account_id: toNullableNumber(data.liability_account_id),
            interest_expense_account_id: toNullableNumber(
                data.interest_expense_account_id,
            ),
            depreciation_expense_account_id: toNullableNumber(
                data.depreciation_expense_account_id,
            ),
            rent_clearing_account_id: toNullableNumber(
                data.rent_clearing_account_id,
            ),
            restoration_provision_account_id: toNullableNumber(
                data.restoration_provision_account_id,
            ),
            fiscal_rent_expense_account_id: toNullableNumber(
                data.fiscal_rent_expense_account_id,
            ),
        });
    };

    const termNumber = Number.parseInt(form.term_months, 10);
    const computedEndDate =
        DATE_ONLY.test(form.commencement_date) &&
        Number.isFinite(termNumber) &&
        termNumber >= 1
            ? addMonthsMinusOneDay(form.commencement_date, termNumber)
            : null;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui(t, 'action.close')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-3xl"
                data-testid="leases-create-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'create.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'create.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-w-0 space-y-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <p className="text-sm font-semibold sm:col-span-2">
                            {ui(t, 'create.section_contract')}
                        </p>
                        <Field
                            label={ui(t, 'create.branch')}
                            htmlFor="leases-branch"
                        >
                            <Select
                                value={form.branch_id || undefined}
                                onValueChange={(value) =>
                                    updateForm({ branch_id: value })
                                }
                                disabled={branchesQuery.isLoading}
                            >
                                <SelectTrigger
                                    id="leases-branch"
                                    aria-label={ui(t, 'create.branch')}
                                    data-testid="leases-branch-select"
                                >
                                    <SelectValue
                                        placeholder={ui(
                                            t,
                                            'create.branch_placeholder',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {branches.map((branch) => (
                                        <SelectItem
                                            key={branch.id}
                                            value={String(branch.id)}
                                        >
                                            {branch.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field
                            label={ui(t, 'create.contract_number')}
                            htmlFor="leases-contract-number"
                        >
                            <Input
                                id="leases-contract-number"
                                value={form.contract_number}
                                placeholder={ui(
                                    t,
                                    'create.contract_number_placeholder',
                                )}
                                onChange={(event) =>
                                    updateForm({
                                        contract_number: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.asset_description')}
                            htmlFor="leases-asset-description"
                            className="sm:col-span-2"
                        >
                            <Input
                                id="leases-asset-description"
                                value={form.asset_description}
                                placeholder={ui(
                                    t,
                                    'create.asset_description_placeholder',
                                )}
                                onChange={(event) =>
                                    updateForm({
                                        asset_description: event.target.value,
                                    })
                                }
                            />
                        </Field>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <p className="text-sm font-semibold sm:col-span-2">
                            {ui(t, 'create.section_terms')}
                        </p>
                        <Field
                            label={ui(t, 'create.commencement_date')}
                            htmlFor="leases-commencement-date"
                        >
                            <Input
                                id="leases-commencement-date"
                                type="date"
                                value={form.commencement_date}
                                onChange={(event) =>
                                    updateForm({
                                        commencement_date: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.term_months')}
                            htmlFor="leases-term-months"
                        >
                            <Input
                                id="leases-term-months"
                                type="number"
                                min={1}
                                value={form.term_months}
                                onChange={(event) =>
                                    updateForm({
                                        term_months: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.payment_timing')}
                            htmlFor="leases-payment-timing"
                        >
                            <Select
                                value={form.payment_timing}
                                onValueChange={(value) =>
                                    updateForm({
                                        payment_timing:
                                            value as LeaseFormState['payment_timing'],
                                    })
                                }
                            >
                                <SelectTrigger
                                    id="leases-payment-timing"
                                    aria-label={ui(t, 'create.payment_timing')}
                                    data-testid="leases-payment-timing"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {TIMINGS.map((timing) => (
                                        <SelectItem key={timing} value={timing}>
                                            {ui(t, `timing.${timing}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field
                            label={ui(t, 'create.monthly_payment_amount')}
                            htmlFor="leases-monthly-payment"
                        >
                            <Input
                                id="leases-monthly-payment"
                                type="number"
                                min={0}
                                step="0.01"
                                value={form.monthly_payment_amount}
                                onChange={(event) =>
                                    updateForm({
                                        monthly_payment_amount:
                                            event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.annual_ibr_percent')}
                            htmlFor="leases-annual-ibr"
                        >
                            <Input
                                id="leases-annual-ibr"
                                type="number"
                                min={0}
                                step="0.0001"
                                value={form.annual_ibr_percent}
                                onChange={(event) =>
                                    updateForm({
                                        annual_ibr_percent: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.initial_direct_cost')}
                            htmlFor="leases-initial-direct-cost"
                        >
                            <Input
                                id="leases-initial-direct-cost"
                                type="number"
                                min={0}
                                step="0.01"
                                value={form.initial_direct_cost}
                                onChange={(event) =>
                                    updateForm({
                                        initial_direct_cost: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.restoration_provision')}
                            htmlFor="leases-restoration-provision"
                        >
                            <Input
                                id="leases-restoration-provision"
                                type="number"
                                min={0}
                                step="0.01"
                                value={form.restoration_provision}
                                onChange={(event) =>
                                    updateForm({
                                        restoration_provision:
                                            event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.residual_guarantee')}
                            htmlFor="leases-residual-guarantee"
                        >
                            <Input
                                id="leases-residual-guarantee"
                                type="number"
                                min={0}
                                step="0.01"
                                value={form.residual_guarantee}
                                onChange={(event) =>
                                    updateForm({
                                        residual_guarantee: event.target.value,
                                    })
                                }
                            />
                        </Field>
                        <Field
                            label={ui(t, 'create.tax_book_treatment')}
                            htmlFor="leases-tax-book-treatment"
                        >
                            <Select
                                value={form.tax_book_treatment}
                                onValueChange={(value) =>
                                    updateForm({
                                        tax_book_treatment:
                                            value as LeaseFormState['tax_book_treatment'],
                                    })
                                }
                            >
                                <SelectTrigger
                                    id="leases-tax-book-treatment"
                                    aria-label={ui(
                                        t,
                                        'create.tax_book_treatment',
                                    )}
                                    data-testid="leases-tax-book-treatment"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="operating_straight_line">
                                        {ui(
                                            t,
                                            'tax_treatment.operating_straight_line',
                                        )}
                                    </SelectItem>
                                    <SelectItem value="same_as_statutory">
                                        {ui(
                                            t,
                                            'tax_treatment.same_as_statutory',
                                        )}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </Field>
                        {computedEndDate ? (
                            <p className="text-xs text-muted-foreground sm:col-span-2">
                                {ui(t, 'create.end_date_preview', {
                                    date: formatDate(computedEndDate, {
                                        fallback: '—',
                                    }),
                                })}
                            </p>
                        ) : null}
                        <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2">
                            <Label htmlFor="leases-short-term-exempt">
                                {ui(t, 'create.short_term_exempt')}
                            </Label>
                            <Switch
                                id="leases-short-term-exempt"
                                checked={form.is_short_term_exempt}
                                onCheckedChange={(checked) =>
                                    updateForm({
                                        is_short_term_exempt: checked,
                                    })
                                }
                                data-testid="leases-short-term-exempt"
                            />
                        </div>
                        <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2">
                            <Label htmlFor="leases-low-value-exempt">
                                {ui(t, 'create.low_value_exempt')}
                            </Label>
                            <Switch
                                id="leases-low-value-exempt"
                                checked={form.is_low_value_exempt}
                                onCheckedChange={(checked) =>
                                    updateForm({
                                        is_low_value_exempt: checked,
                                    })
                                }
                                data-testid="leases-low-value-exempt"
                            />
                        </div>
                        {form.is_short_term_exempt ||
                        form.is_low_value_exempt ? (
                            <p className="text-xs text-warning sm:col-span-2">
                                {ui(t, 'create.exempt_hint')}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <p className="text-sm font-semibold sm:col-span-2">
                            {ui(t, 'create.section_posting')}
                        </p>
                        {ACCOUNT_FIELDS.map((field) => (
                            <AccountSelect
                                key={field.key}
                                id={field.id}
                                label={ui(t, field.labelKey)}
                                value={form[field.key]}
                                accounts={accounts}
                                placeholder={ui(
                                    t,
                                    'create.account_placeholder',
                                )}
                                noneLabel={ui(t, 'create.account_none')}
                                disabled={accountsQuery.isLoading}
                                onChange={(value) =>
                                    updateForm({ [field.key]: value })
                                }
                            />
                        ))}
                    </div>

                    <div
                        className="min-w-0 space-y-3 rounded-xl bg-card p-4"
                        data-testid="leases-preview-panel"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="text-sm font-semibold">
                                {ui(t, 'create.preview_title')}
                            </p>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={handlePreview}
                                disabled={previewMutation.isPending}
                                data-testid="leases-preview-button"
                            >
                                {ui(
                                    t,
                                    previewMutation.isPending
                                        ? 'action.previewing'
                                        : 'action.preview',
                                )}
                            </Button>
                        </div>
                        {preview ? (
                            <div className="grid grid-cols-2 gap-3">
                                <DetailItem
                                    label={ui(t, 'create.preview_liability')}
                                    align="right"
                                >
                                    {formatCurrency(
                                        preview.initial_liability_amount,
                                    )}
                                </DetailItem>
                                <DetailItem
                                    label={ui(t, 'create.preview_rou')}
                                    align="right"
                                >
                                    {formatCurrency(preview.initial_rou_amount)}
                                </DetailItem>
                                <DetailItem
                                    label={ui(
                                        t,
                                        'create.preview_liability_functional',
                                    )}
                                    align="right"
                                >
                                    {formatCurrency(
                                        preview.initial_liability_functional,
                                    )}
                                </DetailItem>
                                <DetailItem
                                    label={ui(
                                        t,
                                        'create.preview_rou_functional',
                                    )}
                                    align="right"
                                >
                                    {formatCurrency(
                                        preview.initial_rou_functional,
                                    )}
                                </DetailItem>
                                <DetailItem label={ui(t, 'detail.period')}>
                                    {ui(t, 'create.preview_periods', {
                                        count: String(preview.schedule.length),
                                    })}
                                </DetailItem>
                            </div>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                {ui(t, 'create.preview_hint')}
                            </p>
                        )}
                    </div>

                    {formError ? (
                        <p
                            className="text-sm text-destructive-foreground"
                            role="alert"
                        >
                            {formError}
                        </p>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={createMutation.isPending}
                        data-testid="leases-create-cancel"
                    >
                        {ui(t, 'create.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={handleSubmit}
                        disabled={createMutation.isPending}
                        data-testid="leases-submit-button"
                    >
                        {ui(
                            t,
                            createMutation.isPending
                                ? 'create.submitting'
                                : 'create.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function LeaseDetailDialog({
    leaseUlid,
    canPost,
    canRemeasure,
    onClose,
    onRemeasure,
}: Readonly<{
    leaseUlid: string;
    canPost: boolean;
    canRemeasure: boolean;
    onClose: () => void;
    onRemeasure: (lease: LeaseContract) => void;
}>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const isMobile = useIsMobile();

    const detailQuery = useQuery<LeaseContract>({
        queryKey: ['lease', leaseUlid],
        queryFn: async () => {
            const response = await axios.get(`${API}/${leaseUlid}`);

            return response.data.data as LeaseContract;
        },
    });

    const postMutation = useMutation<
        LeaseSchedule,
        unknown,
        { scheduleUlid: string; periodNumber: number }
    >({
        mutationFn: async ({ scheduleUlid }) => {
            const response = await axios.post(
                `${API}/${leaseUlid}/schedules/${scheduleUlid}/post`,
            );

            return response.data.data as LeaseSchedule;
        },
        onSuccess: (_schedule, variables) => {
            void queryClient.invalidateQueries({
                queryKey: ['lease', leaseUlid],
            });
            void queryClient.invalidateQueries({ queryKey: ['leases'] });
            toast.success(
                ui(t, 'toast.post_success', {
                    period: String(variables.periodNumber),
                }),
            );
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.post_failed')),
    });

    const lease = detailQuery.data;
    const schedules = useMemo(
        () =>
            [...(lease?.schedules ?? [])].sort(
                (left, right) =>
                    left.contract_version - right.contract_version ||
                    left.period_number - right.period_number,
            ),
        [lease?.schedules],
    );
    const scheduleJournals = lease?.schedule_journals ?? [];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui(t, 'action.close')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-5xl"
                data-testid="leases-detail-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {lease
                            ? `${ui(t, 'detail.title')} · ${lease.contract_number}`
                            : ui(t, 'detail.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {lease
                            ? lease.asset_description
                            : ui(t, 'detail.description')}
                    </DialogDescription>
                </DialogHeader>

                {detailQuery.isLoading ? (
                    <p className="py-6 text-sm text-muted-foreground">
                        {ui(t, 'detail.loading')}
                    </p>
                ) : null}
                {detailQuery.isError ? (
                    <p className="py-6 text-sm text-destructive-foreground">
                        {ui(t, 'detail.load_error')}
                    </p>
                ) : null}

                {lease ? (
                    <div className="min-w-0 space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <DetailItem label={ui(t, 'detail.contract_number')}>
                                {lease.contract_number}
                            </DetailItem>
                            <DetailItem label={ui(t, 'detail.status')}>
                                <Badge
                                    variant={statusBadgeVariant(lease.status)}
                                >
                                    {ui(t, `status.${lease.status}`)}
                                </Badge>
                            </DetailItem>
                            <DetailItem label={ui(t, 'detail.timing')}>
                                {ui(t, `timing.${lease.payment_timing}`)}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.commencement_date')}
                            >
                                {formatDate(lease.commencement_date, {
                                    fallback: '—',
                                })}
                            </DetailItem>
                            <DetailItem label={ui(t, 'detail.end_date')}>
                                {formatDate(lease.end_date, {
                                    fallback: '—',
                                })}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.term_months')}
                                align="right"
                            >
                                {lease.term_months}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.monthly_payment')}
                                align="right"
                            >
                                {formatCurrency(lease.monthly_payment_amount, {
                                    currency: lease.currency_code,
                                })}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.annual_ibr')}
                                align="right"
                            >
                                {formatPercent(lease.annual_ibr_percent, {
                                    minimumFractionDigits: 2,
                                    maximumFractionDigits: 4,
                                })}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.version')}
                                align="right"
                            >
                                {lease.version}
                            </DetailItem>
                            <DetailItem label={ui(t, 'detail.currency')}>
                                {lease.currency_code}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.exchange_rate')}
                                align="right"
                            >
                                {exchangeRateText(lease.exchange_rate)}
                            </DetailItem>
                            <DetailItem label={ui(t, 'detail.tax_treatment')}>
                                {ui(
                                    t,
                                    `tax_treatment.${lease.tax_book_treatment}`,
                                )}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.initial_rou')}
                                align="right"
                            >
                                {formatCurrency(lease.initial_rou_amount, {
                                    currency: lease.currency_code,
                                })}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.initial_liability')}
                                align="right"
                            >
                                {formatCurrency(
                                    lease.initial_liability_amount,
                                    { currency: lease.currency_code },
                                )}
                            </DetailItem>
                            <DetailItem
                                label={ui(t, 'detail.initial_rou_functional')}
                                align="right"
                            >
                                {formatCurrency(lease.initial_rou_functional)}
                            </DetailItem>
                            <DetailItem
                                label={ui(
                                    t,
                                    'detail.initial_liability_functional',
                                )}
                                align="right"
                            >
                                {formatCurrency(
                                    lease.initial_liability_functional,
                                )}
                            </DetailItem>
                            {lease.is_short_term_exempt ? (
                                <DetailItem
                                    label={ui(t, 'detail.exempt_short_term')}
                                >
                                    <Badge variant="warning">
                                        {ui(t, 'detail.exempt_short_term')}
                                    </Badge>
                                </DetailItem>
                            ) : null}
                            {lease.is_low_value_exempt ? (
                                <DetailItem
                                    label={ui(t, 'detail.exempt_low_value')}
                                >
                                    <Badge variant="warning">
                                        {ui(t, 'detail.exempt_low_value')}
                                    </Badge>
                                </DetailItem>
                            ) : null}
                        </div>

                        <Tabs defaultValue="schedule" className="min-w-0">
                            <TabsList
                                scrollHint
                                className="max-w-full justify-start overflow-x-auto [&>[data-slot=tabs-trigger]]:shrink-0"
                            >
                                <TabsTrigger value="schedule">
                                    {ui(t, 'detail.schedule_tab')}
                                </TabsTrigger>
                                <TabsTrigger value="journals">
                                    {ui(t, 'detail.journals_tab')}
                                </TabsTrigger>
                            </TabsList>

                            <TabsContent value="schedule" className="min-w-0">
                                {schedules.length === 0 ? (
                                    <p className="rounded-xl bg-card p-4 text-sm text-muted-foreground">
                                        {ui(t, 'detail.schedule_empty')}
                                    </p>
                                ) : null}
                                {schedules.length > 0 && isMobile ? (
                                    <LeaseScheduleMobileList
                                        schedules={schedules}
                                        journals={scheduleJournals}
                                        currency={lease.currency_code}
                                        canPost={
                                            canPost && lease.status === 'active'
                                        }
                                        isPosting={postMutation.isPending}
                                        onPost={(schedule) =>
                                            postMutation.mutate({
                                                scheduleUlid: schedule.ulid,
                                                periodNumber:
                                                    schedule.period_number,
                                            })
                                        }
                                    />
                                ) : null}
                                {schedules.length > 0 && !isMobile ? (
                                    <Table className="min-w-[1080px]">
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(t, 'detail.period')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.opening_liability',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(t, 'detail.payment')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(t, 'detail.interest')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(t, 'detail.principal')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.closing_liability',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.rou_depreciation',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.closing_rou_nbv',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'detail.journals')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.schedule_status',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'detail.action')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {schedules.map((schedule) => {
                                                const linkedJournals =
                                                    scheduleJournals.filter(
                                                        (journal) =>
                                                            journal.lease_schedule_id ===
                                                            schedule.id,
                                                    );
                                                const canPostRow =
                                                    canPost &&
                                                    lease.status === 'active' &&
                                                    schedule.status ===
                                                        'scheduled' &&
                                                    !postMutation.isPending;

                                                return (
                                                    <TableRow
                                                        key={schedule.ulid}
                                                    >
                                                        <TableCell>
                                                            <div className="space-y-0.5">
                                                                <p className="font-medium tabular-nums">
                                                                    {ui(
                                                                        t,
                                                                        'detail.period',
                                                                    )}{' '}
                                                                    {
                                                                        schedule.period_number
                                                                    }
                                                                </p>
                                                                <p className="text-xs text-muted-foreground tabular-nums">
                                                                    {formatDate(
                                                                        schedule.due_date,
                                                                        {
                                                                            fallback:
                                                                                '—',
                                                                        },
                                                                    )}{' '}
                                                                    · v
                                                                    {
                                                                        schedule.contract_version
                                                                    }
                                                                </p>
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.opening_liability,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.payment_amount,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.interest_amount,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.principal_reduction,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.closing_liability,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.rou_depreciation_amount,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right tabular-nums">
                                                            {formatCurrency(
                                                                schedule.closing_rou_nbv,
                                                                {
                                                                    currency:
                                                                        lease.currency_code,
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            <div className="flex flex-wrap gap-1">
                                                                {linkedJournals.length >
                                                                0 ? (
                                                                    linkedJournals.map(
                                                                        (
                                                                            journal,
                                                                        ) => (
                                                                            <Badge
                                                                                key={
                                                                                    journal.id
                                                                                }
                                                                                variant={journalBookVariant(
                                                                                    journal.book_code,
                                                                                )}
                                                                            >
                                                                                {
                                                                                    journal.book_code
                                                                                }
                                                                                {journal
                                                                                    .journal_entry
                                                                                    ?.entry_number
                                                                                    ? ` · ${journal.journal_entry.entry_number}`
                                                                                    : ''}
                                                                            </Badge>
                                                                        ),
                                                                    )
                                                                ) : (
                                                                    <span className="text-xs text-muted-foreground">
                                                                        {ui(
                                                                            t,
                                                                            'detail.no_journal',
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={scheduleStatusVariant(
                                                                    schedule.status,
                                                                )}
                                                            >
                                                                {ui(
                                                                    t,
                                                                    `detail.schedule_status.${schedule.status}`,
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell>
                                                            {schedule.status ===
                                                            'scheduled' ? (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="secondary"
                                                                    disabled={
                                                                        !canPostRow
                                                                    }
                                                                    onClick={() =>
                                                                        postMutation.mutate(
                                                                            {
                                                                                scheduleUlid:
                                                                                    schedule.ulid,
                                                                                periodNumber:
                                                                                    schedule.period_number,
                                                                            },
                                                                        )
                                                                    }
                                                                    data-testid={`lease-post-schedule-${schedule.ulid}`}
                                                                >
                                                                    {ui(
                                                                        t,
                                                                        postMutation.isPending
                                                                            ? 'action.posting'
                                                                            : 'action.post_accrual',
                                                                    )}
                                                                </Button>
                                                            ) : (
                                                                <span className="text-xs text-muted-foreground">
                                                                    —
                                                                </span>
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                ) : null}
                            </TabsContent>

                            <TabsContent value="journals" className="min-w-0">
                                {scheduleJournals.length === 0 ? (
                                    <p className="rounded-xl bg-card p-4 text-sm text-muted-foreground">
                                        {ui(t, 'detail.journals_empty')}
                                    </p>
                                ) : null}
                                {scheduleJournals.length > 0 && isMobile ? (
                                    <LeaseJournalMobileList
                                        journals={scheduleJournals}
                                        schedules={schedules}
                                    />
                                ) : null}
                                {scheduleJournals.length > 0 && !isMobile ? (
                                    <Table className="min-w-[720px]">
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(t, 'detail.book')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'detail.stage')}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.journal_number',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.journal_status',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.journal_date',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'detail.period')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {scheduleJournals.map((journal) => {
                                                const period = schedules.find(
                                                    (schedule) =>
                                                        schedule.id ===
                                                        journal.lease_schedule_id,
                                                )?.period_number;

                                                return (
                                                    <TableRow key={journal.id}>
                                                        <TableCell>
                                                            <Badge
                                                                variant={journalBookVariant(
                                                                    journal.book_code,
                                                                )}
                                                            >
                                                                {
                                                                    journal.book_code
                                                                }
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell>
                                                            {ui(
                                                                t,
                                                                `detail.stage.${journal.posting_stage}`,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="font-mono text-xs">
                                                            {journal
                                                                .journal_entry
                                                                ?.entry_number ??
                                                                '—'}
                                                        </TableCell>
                                                        <TableCell>
                                                            {journalStatusLabel(
                                                                t,
                                                                journal
                                                                    .journal_entry
                                                                    ?.status,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="tabular-nums">
                                                            {formatDate(
                                                                journal
                                                                    .journal_entry
                                                                    ?.entry_date,
                                                                {
                                                                    fallback:
                                                                        '—',
                                                                },
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="tabular-nums">
                                                            {period
                                                                ? String(period)
                                                                : '—'}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                        </TableBody>
                                    </Table>
                                ) : null}
                            </TabsContent>
                        </Tabs>
                    </div>
                ) : null}

                <DialogFooter>
                    {lease && lease.status === 'active' && canRemeasure ? (
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => onRemeasure(lease)}
                            data-testid="leases-detail-remeasure"
                        >
                            {ui(t, 'action.remeasure')}
                        </Button>
                    ) : null}
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        data-testid="leases-detail-close"
                    >
                        {ui(t, 'action.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function RemeasureLeaseDialog({
    lease,
    onClose,
}: Readonly<{ lease: LeaseContract; onClose: () => void }>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [form, setForm] = useState<RemeasureFormState>(() => ({
        new_monthly_payment_amount: String(lease.monthly_payment_amount ?? ''),
        new_annual_ibr_percent: String(lease.annual_ibr_percent ?? ''),
        new_term_months: String(lease.term_months ?? 1),
        remeasurement_date: toDateInputValue(new Date()),
        exchange_rate: String(lease.exchange_rate ?? ''),
    }));
    const [formError, setFormError] = useState<string | null>(null);

    const updateForm = (patch: Partial<RemeasureFormState>) => {
        setForm((prev) => ({ ...prev, ...patch }));
    };

    const remeasureMutation = useMutation<
        LeaseContract,
        unknown,
        RemeasurePayload
    >({
        mutationFn: async (payload) => {
            const response = await axios.post(
                `${API}/${lease.ulid}/remeasure`,
                payload,
            );

            return response.data.data as LeaseContract;
        },
        onSuccess: (contract) => {
            void queryClient.invalidateQueries({ queryKey: ['leases'] });
            void queryClient.invalidateQueries({
                queryKey: ['lease', lease.ulid],
            });
            toast.success(
                ui(t, 'toast.remeasure_success', {
                    version: String(contract.version),
                }),
            );
            onClose();
        },
        onError: (error) =>
            handleApiError(error, ui(t, 'toast.remeasure_failed')),
    });

    const handleSubmit = () => {
        const parsed = remeasureSchema.safeParse(form);

        if (!parsed.success) {
            setFormError(ui(t, 'remeasure.invalid_form'));
            return;
        }

        setFormError(null);
        const data = parsed.data;
        const payload: RemeasurePayload = {
            new_monthly_payment_amount: data.new_monthly_payment_amount,
            new_annual_ibr_percent: data.new_annual_ibr_percent,
            new_term_months: Number.parseInt(data.new_term_months, 10),
            remeasurement_date: data.remeasurement_date,
        };

        if (data.exchange_rate !== '') {
            payload.exchange_rate = data.exchange_rate;
        }

        remeasureMutation.mutate(payload);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui(t, 'action.close')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-testid="leases-remeasure-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'remeasure.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'remeasure.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 sm:grid-cols-2">
                    <Field
                        label={ui(t, 'remeasure.new_monthly_payment')}
                        htmlFor="leases-remeasure-monthly-payment"
                    >
                        <Input
                            id="leases-remeasure-monthly-payment"
                            type="number"
                            min={0}
                            step="0.01"
                            value={form.new_monthly_payment_amount}
                            onChange={(event) =>
                                updateForm({
                                    new_monthly_payment_amount:
                                        event.target.value,
                                })
                            }
                        />
                    </Field>
                    <Field
                        label={ui(t, 'remeasure.new_annual_ibr')}
                        htmlFor="leases-remeasure-annual-ibr"
                    >
                        <Input
                            id="leases-remeasure-annual-ibr"
                            type="number"
                            min={0}
                            step="0.0001"
                            value={form.new_annual_ibr_percent}
                            onChange={(event) =>
                                updateForm({
                                    new_annual_ibr_percent: event.target.value,
                                })
                            }
                        />
                    </Field>
                    <Field
                        label={ui(t, 'remeasure.new_term_months')}
                        htmlFor="leases-remeasure-term-months"
                    >
                        <Input
                            id="leases-remeasure-term-months"
                            type="number"
                            min={1}
                            value={form.new_term_months}
                            onChange={(event) =>
                                updateForm({
                                    new_term_months: event.target.value,
                                })
                            }
                        />
                    </Field>
                    <Field
                        label={ui(t, 'remeasure.remeasurement_date')}
                        htmlFor="leases-remeasure-date"
                    >
                        <Input
                            id="leases-remeasure-date"
                            type="date"
                            value={form.remeasurement_date}
                            onChange={(event) =>
                                updateForm({
                                    remeasurement_date: event.target.value,
                                })
                            }
                        />
                    </Field>
                    <Field
                        label={ui(t, 'remeasure.exchange_rate')}
                        htmlFor="leases-remeasure-exchange-rate"
                        className="sm:col-span-2"
                    >
                        <Input
                            id="leases-remeasure-exchange-rate"
                            type="number"
                            min={0}
                            step="0.000001"
                            value={form.exchange_rate}
                            onChange={(event) =>
                                updateForm({
                                    exchange_rate: event.target.value,
                                })
                            }
                        />
                        <p className="text-xs text-muted-foreground">
                            {ui(t, 'remeasure.exchange_rate_hint', {
                                rate: exchangeRateText(lease.exchange_rate),
                            })}
                        </p>
                    </Field>
                    {formError ? (
                        <p
                            className="text-sm text-destructive-foreground sm:col-span-2"
                            role="alert"
                        >
                            {formError}
                        </p>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={remeasureMutation.isPending}
                    >
                        {ui(t, 'remeasure.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={handleSubmit}
                        disabled={remeasureMutation.isPending}
                        data-testid="leases-remeasure-submit"
                    >
                        {ui(
                            t,
                            remeasureMutation.isPending
                                ? 'remeasure.submitting'
                                : 'remeasure.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DeleteLeaseDialog({
    lease,
    isDeleting,
    onClose,
    onConfirm,
}: Readonly<{
    lease: LeaseContract;
    isDeleting: boolean;
    onClose: () => void;
    onConfirm: () => void;
}>) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={ui(t, 'action.close')}
                className="sm:max-w-md"
                data-testid="leases-delete-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'delete.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'delete.description', {
                            number: lease.contract_number,
                        })}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={isDeleting}
                    >
                        {ui(t, 'delete.cancel')}
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        onClick={onConfirm}
                        disabled={isDeleting}
                        data-testid="leases-delete-confirm"
                    >
                        {ui(
                            t,
                            isDeleting ? 'delete.deleting' : 'delete.confirm',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function LeasesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const isMobile = useIsMobile();
    const [statusFilter, setStatusFilter] = useState<string>(ALL);
    const [timingFilter, setTimingFilter] = useState<string>(ALL);
    const [createOpen, setCreateOpen] = useState(false);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [remeasureLease, setRemeasureLease] = useState<LeaseContract | null>(
        null,
    );
    const [deleteLease, setDeleteLease] = useState<LeaseContract | null>(null);

    const listQuery = useQuery<PaginatedResponse<LeaseContract>>({
        queryKey: ['leases'],
        queryFn: async () => {
            const response = await axios.get(API, {
                params: { per_page: 100 },
            });
            const payload = response.data as Partial<
                PaginatedResponse<LeaseContract>
            >;

            return {
                ...payload,
                data: Array.isArray(payload.data) ? payload.data : [],
            };
        },
    });

    const commenceMutation = useMutation<LeaseContract, unknown, LeaseContract>(
        {
            mutationFn: async (lease) => {
                const response = await axios.post(
                    `${API}/${lease.ulid}/commence`,
                );

                return response.data.data as LeaseContract;
            },
            onSuccess: (contract) => {
                void queryClient.invalidateQueries({ queryKey: ['leases'] });
                void queryClient.invalidateQueries({
                    queryKey: ['lease', contract.ulid],
                });
                toast.success(
                    ui(t, 'toast.commence_success', {
                        number: contract.contract_number,
                    }),
                );
            },
            onError: (error) =>
                handleApiError(error, ui(t, 'toast.commence_failed')),
        },
    );

    const deleteMutation = useMutation<void, unknown, LeaseContract>({
        mutationFn: async (lease) => {
            await axios.delete(`${API}/${lease.ulid}`);
        },
        onSuccess: (_result, lease) => {
            void queryClient.invalidateQueries({ queryKey: ['leases'] });
            void queryClient.invalidateQueries({
                queryKey: ['lease', lease.ulid],
            });
            toast.success(ui(t, 'toast.delete_success'));
            setDeleteLease(null);
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.delete_failed')),
    });

    const leases = listQuery.data?.data ?? EMPTY_LEASES;

    const filteredLeases = useMemo(
        () =>
            leases.filter((lease) => {
                if (statusFilter !== ALL && lease.status !== statusFilter) {
                    return false;
                }

                if (
                    timingFilter !== ALL &&
                    lease.payment_timing !== timingFilter
                ) {
                    return false;
                }

                return true;
            }),
        [leases, statusFilter, timingFilter],
    );

    const activeLeases = useMemo(
        () => leases.filter((lease) => lease.status === 'active'),
        [leases],
    );

    const totals = useMemo(() => {
        const rou = activeLeases.reduce(
            (sum, lease) => sum + Number(lease.initial_rou_functional || 0),
            0,
        );
        const liability = activeLeases.reduce(
            (sum, lease) =>
                sum + Number(lease.initial_liability_functional || 0),
            0,
        );
        const exemptOrDraft = leases.filter(
            (lease) =>
                lease.status === 'draft' ||
                lease.is_short_term_exempt ||
                lease.is_low_value_exempt,
        ).length;

        return { rou, liability, exemptOrDraft };
    }, [activeLeases, leases]);

    const filtersAreDefault = statusFilter === ALL && timingFilter === ALL;

    const formatKpiCurrency = (value: number) => {
        const full = formatCurrency(value);

        return {
            value: isMobile
                ? formatCurrency(value, { maximumFractionDigits: 0 })
                : full,
            title: full,
        };
    };
    const rouKpi = formatKpiCurrency(totals.rou);
    const liabilityKpi = formatKpiCurrency(totals.liability);

    const renderLeaseActions = (lease: LeaseContract) => (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-8 text-muted-foreground hover:text-foreground max-md:size-11"
                    aria-label={ui(t, 'action.actions')}
                    data-testid={`lease-actions-${lease.ulid}`}
                >
                    <MoreHorizontal className="size-4" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={() => setDetailUlid(lease.ulid)}>
                    {ui(t, 'action.view_schedule')}
                </DropdownMenuItem>
                {lease.status === 'draft' ? (
                    <DropdownMenuItem
                        disabled={
                            !can('lease.post') ||
                            lease.is_short_term_exempt ||
                            lease.is_low_value_exempt ||
                            commenceMutation.isPending
                        }
                        onSelect={() => commenceMutation.mutate(lease)}
                    >
                        {ui(t, 'action.commence')}
                    </DropdownMenuItem>
                ) : null}
                {lease.status === 'active' ? (
                    <DropdownMenuItem
                        disabled={!can('lease.remeasure')}
                        onSelect={() => setRemeasureLease(lease)}
                    >
                        {ui(t, 'action.remeasure')}
                    </DropdownMenuItem>
                ) : null}
                {lease.status === 'draft' ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            disabled={!can('lease.delete')}
                            onSelect={() => setDeleteLease(lease)}
                        >
                            {ui(t, 'action.delete')}
                        </DropdownMenuItem>
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );

    return (
        <>
            <Helmet>
                <title>{ui(t, 'title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: ui(t, 'title'), href: '/leases' },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={ui(t, 'title')}
                        description={ui(t, 'description')}
                        actions={
                            can('lease.create') ? (
                                <Button
                                    type="button"
                                    onClick={() => setCreateOpen(true)}
                                    data-testid="leases-create-button"
                                >
                                    {ui(t, 'new_contract')}
                                </Button>
                            ) : undefined
                        }
                    />

                    <div
                        className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                        data-testid="leases-kpi-grid"
                    >
                        <KpiCard
                            label={ui(t, 'kpi.active_contracts')}
                            value={String(activeLeases.length)}
                            meta={ui(t, 'kpi.active_meta')}
                            testId="leases-kpi-active"
                        />
                        <KpiCard
                            label={ui(t, 'kpi.total_rou')}
                            value={rouKpi.value}
                            valueTitle={rouKpi.title}
                            meta={ui(t, 'kpi.functional_meta')}
                            testId="leases-kpi-rou"
                        />
                        <KpiCard
                            label={ui(t, 'kpi.total_liability')}
                            value={liabilityKpi.value}
                            valueTitle={liabilityKpi.title}
                            meta={ui(t, 'kpi.functional_meta')}
                            testId="leases-kpi-liability"
                        />
                        <KpiCard
                            label={ui(t, 'kpi.exempt_draft')}
                            value={String(totals.exemptOrDraft)}
                            meta={ui(t, 'kpi.exempt_draft_meta')}
                            testId="leases-kpi-exempt-draft"
                        />
                    </div>

                    <section
                        className="grid gap-3 rounded-xl bg-card p-3 sm:grid-cols-2 lg:grid-cols-4"
                        data-testid="leases-filters"
                    >
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="leases-filter-status">
                                {ui(t, 'filter.status')}
                            </Label>
                            <Select
                                value={statusFilter}
                                onValueChange={setStatusFilter}
                            >
                                <SelectTrigger
                                    id="leases-filter-status"
                                    aria-label={ui(t, 'filter.status')}
                                    data-testid="leases-filter-status"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {ui(t, 'filter.all_statuses')}
                                    </SelectItem>
                                    {STATUSES.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {ui(t, `status.${status}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="min-w-0 space-y-1.5">
                            <Label htmlFor="leases-filter-timing">
                                {ui(t, 'filter.timing')}
                            </Label>
                            <Select
                                value={timingFilter}
                                onValueChange={setTimingFilter}
                            >
                                <SelectTrigger
                                    id="leases-filter-timing"
                                    aria-label={ui(t, 'filter.timing')}
                                    data-testid="leases-filter-timing"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>
                                        {ui(t, 'filter.all_timings')}
                                    </SelectItem>
                                    {TIMINGS.map((timing) => (
                                        <SelectItem key={timing} value={timing}>
                                            {ui(t, `timing.${timing}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="flex items-end sm:col-span-2 lg:col-span-1">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => {
                                    setStatusFilter(ALL);
                                    setTimingFilter(ALL);
                                }}
                                disabled={filtersAreDefault}
                                data-testid="leases-filter-reset"
                            >
                                {ui(t, 'filter.reset')}
                            </Button>
                        </div>
                    </section>

                    {isMobile ? (
                        <div
                            className="min-w-0 space-y-2 md:hidden"
                            data-testid="leases-table"
                        >
                            {listQuery.isLoading ? (
                                <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                    {ui(t, 'loading')}
                                </div>
                            ) : null}
                            {listQuery.isError ? (
                                <div className="rounded-xl bg-card p-6 text-center text-sm text-destructive-foreground">
                                    {ui(t, 'load_error')}
                                </div>
                            ) : null}
                            {!listQuery.isLoading &&
                            !listQuery.isError &&
                            filteredLeases.length === 0 ? (
                                <div className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                                    {ui(t, 'empty')}
                                </div>
                            ) : null}
                            {filteredLeases.length > 0 ? (
                                <table className="block w-full">
                                    <thead className="sr-only">
                                        <tr>
                                            <th scope="col">
                                                {ui(
                                                    t,
                                                    'column.contract_number',
                                                )}
                                            </th>
                                            <th scope="col">
                                                {ui(
                                                    t,
                                                    'column.asset_description',
                                                )}
                                            </th>
                                            <th scope="col">
                                                {ui(
                                                    t,
                                                    'column.monthly_payment',
                                                )}
                                            </th>
                                            <th scope="col">
                                                {ui(t, 'column.annual_ibr')}
                                            </th>
                                            <th scope="col">
                                                {ui(t, 'column.initial_rou')}
                                            </th>
                                            <th scope="col">
                                                {ui(
                                                    t,
                                                    'column.initial_liability',
                                                )}
                                            </th>
                                            <th scope="col">
                                                {ui(t, 'column.status')}
                                            </th>
                                            <th scope="col">
                                                {ui(t, 'column.actions')}
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="block space-y-2">
                                        {filteredLeases.map((lease) => (
                                            <tr
                                                key={lease.ulid}
                                                className="block min-w-0 rounded-xl bg-card p-3"
                                            >
                                                <td
                                                    colSpan={8}
                                                    className="block p-0"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="min-w-0 flex-1 space-y-0.5">
                                                            <p className="font-medium">
                                                                {
                                                                    lease.contract_number
                                                                }
                                                            </p>
                                                            <p
                                                                className="truncate text-sm text-muted-foreground"
                                                                title={
                                                                    lease.asset_description
                                                                }
                                                            >
                                                                {
                                                                    lease.asset_description
                                                                }
                                                            </p>
                                                            <p className="text-xs text-muted-foreground tabular-nums">
                                                                {formatDate(
                                                                    lease.commencement_date,
                                                                    {
                                                                        fallback:
                                                                            '—',
                                                                    },
                                                                )}{' '}
                                                                · v
                                                                {lease.version}
                                                            </p>
                                                        </div>
                                                        <div className="shrink-0">
                                                            {renderLeaseActions(
                                                                lease,
                                                            )}
                                                        </div>
                                                    </div>
                                                    <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                        <Badge
                                                            variant={statusBadgeVariant(
                                                                lease.status,
                                                            )}
                                                        >
                                                            {ui(
                                                                t,
                                                                `status.${lease.status}`,
                                                            )}
                                                        </Badge>
                                                        <Badge variant="outline">
                                                            {ui(
                                                                t,
                                                                `timing.${lease.payment_timing}`,
                                                            )}
                                                        </Badge>
                                                        <span className="text-xs text-muted-foreground tabular-nums">
                                                            {ui(
                                                                t,
                                                                'meta.term_months',
                                                                {
                                                                    months: String(
                                                                        lease.term_months,
                                                                    ),
                                                                },
                                                            )}
                                                        </span>
                                                        {lease.is_short_term_exempt ? (
                                                            <Badge variant="warning">
                                                                {ui(
                                                                    t,
                                                                    'detail.exempt_short_term',
                                                                )}
                                                            </Badge>
                                                        ) : null}
                                                        {lease.is_low_value_exempt ? (
                                                            <Badge variant="warning">
                                                                {ui(
                                                                    t,
                                                                    'detail.exempt_low_value',
                                                                )}
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                    <div className="mt-2 grid grid-cols-2 gap-2 text-xs">
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    t,
                                                                    'column.monthly_payment',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {formatCurrency(
                                                                    lease.monthly_payment_amount,
                                                                    {
                                                                        currency:
                                                                            lease.currency_code,
                                                                    },
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    t,
                                                                    'column.annual_ibr',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {formatPercent(
                                                                    lease.annual_ibr_percent,
                                                                    {
                                                                        minimumFractionDigits: 2,
                                                                        maximumFractionDigits: 4,
                                                                    },
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    t,
                                                                    'column.initial_rou',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {formatCurrency(
                                                                    lease.initial_rou_amount,
                                                                    {
                                                                        currency:
                                                                            lease.currency_code,
                                                                    },
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div className="min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    t,
                                                                    'column.initial_liability',
                                                                )}
                                                            </p>
                                                            <p className="text-right font-medium tabular-nums">
                                                                {formatCurrency(
                                                                    lease.initial_liability_amount,
                                                                    {
                                                                        currency:
                                                                            lease.currency_code,
                                                                    },
                                                                )}
                                                            </p>
                                                        </div>
                                                        <div className="col-span-2 min-w-0 rounded-lg bg-secondary/60 p-2">
                                                            <p className="text-muted-foreground">
                                                                {ui(
                                                                    t,
                                                                    'column.tax_treatment',
                                                                )}
                                                            </p>
                                                            <p className="font-medium">
                                                                {ui(
                                                                    t,
                                                                    `tax_treatment.${lease.tax_book_treatment}`,
                                                                )}
                                                            </p>
                                                        </div>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            ) : null}
                        </div>
                    ) : (
                        <div
                            className="hidden min-w-0 rounded-xl bg-card p-2 md:block"
                            data-testid="leases-table"
                        >
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {ui(t, 'column.contract_number')}
                                        </TableHead>
                                        <TableHead>
                                            {ui(t, 'column.asset_description')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {ui(t, 'column.monthly_payment')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {ui(t, 'column.annual_ibr')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {ui(t, 'column.initial_rou')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {ui(t, 'column.initial_liability')}
                                        </TableHead>
                                        <TableHead>
                                            {ui(t, 'column.status')}
                                        </TableHead>
                                        <TableHead className="sticky right-0 bg-card text-right">
                                            {ui(t, 'column.actions')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {listQuery.isLoading ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={8}
                                                className="py-8 text-center text-sm text-muted-foreground"
                                            >
                                                {ui(t, 'loading')}
                                            </TableCell>
                                        </TableRow>
                                    ) : null}
                                    {listQuery.isError ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={8}
                                                className="py-8 text-center text-sm text-destructive-foreground"
                                            >
                                                {ui(t, 'load_error')}
                                            </TableCell>
                                        </TableRow>
                                    ) : null}
                                    {!listQuery.isLoading &&
                                    !listQuery.isError &&
                                    filteredLeases.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={8}
                                                className="py-8 text-center text-sm text-muted-foreground"
                                            >
                                                {ui(t, 'empty')}
                                            </TableCell>
                                        </TableRow>
                                    ) : null}
                                    {filteredLeases.map((lease) => (
                                        <TableRow key={lease.ulid}>
                                            <TableCell>
                                                <div className="space-y-0.5">
                                                    <p className="font-medium">
                                                        {lease.contract_number}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground tabular-nums">
                                                        {formatDate(
                                                            lease.commencement_date,
                                                            { fallback: '—' },
                                                        )}{' '}
                                                        · v{lease.version}
                                                    </p>
                                                </div>
                                            </TableCell>
                                            <TableCell className="whitespace-normal">
                                                <div className="min-w-0 space-y-1">
                                                    <span
                                                        className="block max-w-[240px] truncate text-sm"
                                                        title={
                                                            lease.asset_description
                                                        }
                                                    >
                                                        {
                                                            lease.asset_description
                                                        }
                                                    </span>
                                                    <div className="flex flex-wrap items-center gap-1">
                                                        <Badge variant="outline">
                                                            {ui(
                                                                t,
                                                                `timing.${lease.payment_timing}`,
                                                            )}
                                                        </Badge>
                                                        <span className="text-xs text-muted-foreground tabular-nums">
                                                            {ui(
                                                                t,
                                                                'meta.term_months',
                                                                {
                                                                    months: String(
                                                                        lease.term_months,
                                                                    ),
                                                                },
                                                            )}
                                                        </span>
                                                        <span className="text-xs text-muted-foreground">
                                                            {ui(
                                                                t,
                                                                `tax_treatment.${lease.tax_book_treatment}`,
                                                            )}
                                                        </span>
                                                        {lease.is_short_term_exempt ? (
                                                            <Badge variant="warning">
                                                                {ui(
                                                                    t,
                                                                    'detail.exempt_short_term',
                                                                )}
                                                            </Badge>
                                                        ) : null}
                                                        {lease.is_low_value_exempt ? (
                                                            <Badge variant="warning">
                                                                {ui(
                                                                    t,
                                                                    'detail.exempt_low_value',
                                                                )}
                                                            </Badge>
                                                        ) : null}
                                                    </div>
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatCurrency(
                                                    lease.monthly_payment_amount,
                                                    {
                                                        currency:
                                                            lease.currency_code,
                                                    },
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatPercent(
                                                    lease.annual_ibr_percent,
                                                    {
                                                        minimumFractionDigits: 2,
                                                        maximumFractionDigits: 4,
                                                    },
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatCurrency(
                                                    lease.initial_rou_amount,
                                                    {
                                                        currency:
                                                            lease.currency_code,
                                                    },
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatCurrency(
                                                    lease.initial_liability_amount,
                                                    {
                                                        currency:
                                                            lease.currency_code,
                                                    },
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={statusBadgeVariant(
                                                        lease.status,
                                                    )}
                                                >
                                                    {ui(
                                                        t,
                                                        `status.${lease.status}`,
                                                    )}
                                                </Badge>
                                            </TableCell>
                                            <TableCell className="sticky right-0 bg-card text-right">
                                                {renderLeaseActions(lease)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            </AppLayout>

            {createOpen ? (
                <CreateLeaseDialog onClose={() => setCreateOpen(false)} />
            ) : null}
            {detailUlid ? (
                <LeaseDetailDialog
                    leaseUlid={detailUlid}
                    canPost={can('lease.post')}
                    canRemeasure={can('lease.remeasure')}
                    onClose={() => setDetailUlid(null)}
                    onRemeasure={(lease) => {
                        setDetailUlid(null);
                        setRemeasureLease(lease);
                    }}
                />
            ) : null}
            {remeasureLease ? (
                <RemeasureLeaseDialog
                    lease={remeasureLease}
                    onClose={() => setRemeasureLease(null)}
                />
            ) : null}
            {deleteLease ? (
                <DeleteLeaseDialog
                    lease={deleteLease}
                    isDeleting={deleteMutation.isPending}
                    onClose={() => setDeleteLease(null)}
                    onConfirm={() => deleteMutation.mutate(deleteLease)}
                />
            ) : null}
        </>
    );
}
