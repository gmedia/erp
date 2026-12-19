'use client';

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
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    SelectContent,
    SelectItem,
    Select as SelectRoot,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { formatStatusLabel, statusTranslationKey } from '@/lib/status-badge';
import { type SupplierBill } from '@/types/supplier-bill';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Loader2, Scale, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

type Translate = (
    key: string,
    fallback: string,
    params?: Record<string, string>,
) => string;

interface ThreeWayMatchPolicyPayload {
    id: number | null;
    ulid: string | null;
    qty_tolerance_percent: string;
    price_tolerance_percent: string;
    amount_tolerance_base: string;
    action_on_variance: string;
    require_gr_for_stockable_items: boolean;
    is_active: boolean;
}

interface PolicyFormState {
    qty_tolerance_percent: string;
    price_tolerance_percent: string;
    amount_tolerance_base: string;
    action_on_variance: 'hold_for_approval' | 'hard_block';
    require_gr_for_stockable_items: boolean;
    is_active: boolean;
}

interface MatchException {
    id: number;
    ulid: string;
    exception_code: string;
    ordered_qty: string | null;
    net_received_qty: string | null;
    cumulative_billed_qty: string | null;
    po_unit_price: string | null;
    bill_net_unit_price: string | null;
    commercial_price_variance_base: string;
    fx_rate_delta_base: string;
    status: string;
    override_reason: string | null;
    approved_at: string | null;
}

const DEFAULT_POLICY_FORM: PolicyFormState = {
    qty_tolerance_percent: '0.0000',
    price_tolerance_percent: '1.0000',
    amount_tolerance_base: '10000.0000',
    action_on_variance: 'hold_for_approval',
    require_gr_for_stockable_items: true,
    is_active: true,
};

type MatchDialogListener = (bill: SupplierBill | null) => void;
const matchDialogListeners = new Set<MatchDialogListener>();

function subscribeMatchDialog(listener: MatchDialogListener): () => void {
    matchDialogListeners.add(listener);

    return () => {
        matchDialogListeners.delete(listener);
    };
}

function openMatchExceptionsDialog(bill: SupplierBill): void {
    matchDialogListeners.forEach((listener) => listener(bill));
}

function policyToForm(policy: ThreeWayMatchPolicyPayload): PolicyFormState {
    return {
        qty_tolerance_percent: policy.qty_tolerance_percent ?? '0.0000',
        price_tolerance_percent: policy.price_tolerance_percent ?? '1.0000',
        amount_tolerance_base: policy.amount_tolerance_base ?? '10000.0000',
        action_on_variance:
            policy.action_on_variance === 'hard_block'
                ? 'hard_block'
                : 'hold_for_approval',
        require_gr_for_stockable_items:
            policy.require_gr_for_stockable_items ?? true,
        is_active: policy.is_active ?? true,
    };
}

function exceptionSuffix(code: string): string {
    return code.startsWith('exception_')
        ? code.slice('exception_'.length)
        : code;
}

function matchErrorMessage(error: unknown, tr: Translate): string {
    if (isAxiosError(error)) {
        const data = error.response?.data as
            { message?: string; error_code?: string } | undefined;

        if (data?.error_code === 'three_way_match.sod_violation') {
            return tr(
                'three_way_match.sod_violation',
                'The bill creator cannot approve their own three-way match variance override.',
            );
        }

        if (typeof data?.message === 'string' && data.message.trim() !== '') {
            return data.message;
        }
    }

    return tr(
        'three_way_match.ui.approve_failed',
        'Failed to approve match variance.',
    );
}

function formatMatchAmount(
    value: string | null | undefined,
    currency?: string,
): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        currency: currency || undefined,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

function PolicyDialog({
    open,
    onOpenChange,
}: Readonly<{ open: boolean; onOpenChange: (open: boolean) => void }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const tr: Translate = (key, fallback, params) =>
        translateOr(t, key, fallback, params);
    const canManage = can('three_way_match_policy.manage');
    const [form, setForm] = useState<PolicyFormState>(DEFAULT_POLICY_FORM);

    const policyQuery = useQuery({
        queryKey: ['three-way-match-policy'],
        queryFn: async () => {
            const response = await axios.get<{
                data: ThreeWayMatchPolicyPayload;
            }>('/api/three-way-match/policy');

            return response.data.data;
        },
        enabled: open,
    });

    useEffect(() => {
        if (open && policyQuery.data) {
            setForm(policyToForm(policyQuery.data));
        }
    }, [open, policyQuery.data]);

    const saveMutation = useMutation({
        mutationFn: async () => {
            const action =
                form.action_on_variance === 'hard_block'
                    ? 'hard_block'
                    : 'hold_for_approval';
            const response = await axios.put<{
                data: ThreeWayMatchPolicyPayload;
            }>('/api/three-way-match/policy', {
                qty_tolerance_percent: Number(form.qty_tolerance_percent || 0),
                price_tolerance_percent: Number(
                    form.price_tolerance_percent || 0,
                ),
                amount_tolerance_base: Number(form.amount_tolerance_base || 0),
                action_on_variance: action,
                require_gr_for_stockable_items:
                    form.require_gr_for_stockable_items,
                is_active: form.is_active,
            });

            return response.data.data;
        },
        onSuccess: (policy) => {
            queryClient.setQueryData(['three-way-match-policy'], policy);
            toast.success(
                tr(
                    'three_way_match.ui.policy_saved',
                    'Three-way match policy saved.',
                ),
            );
        },
        onError: () => {
            toast.error(
                tr(
                    'three_way_match.ui.policy_save_failed',
                    'Failed to save three-way match policy.',
                ),
            );
        },
    });

    const actionHelp =
        form.action_on_variance === 'hard_block'
            ? tr(
                  'three_way_match.ui.action_block_help',
                  'Reject confirmation when a bill has unapproved variances.',
              )
            : tr(
                  'three_way_match.ui.action_hold_help',
                  'Hold bills with variances in Pending Match Approval until an authorized user overrides them.',
              );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90dvh] overflow-y-auto sm:max-w-lg"
            >
                <DialogHeader>
                    <DialogTitle>
                        {tr(
                            'three_way_match.ui.policy_title',
                            'Three-Way Match Policy',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {tr(
                            'three_way_match.ui.policy_description',
                            'Configure PO, goods receipt, and supplier bill matching tolerances and variance handling.',
                        )}
                    </DialogDescription>
                </DialogHeader>

                {policyQuery.isLoading ? (
                    <p className="text-sm text-muted-foreground">
                        {tr(
                            'three_way_match.ui.policy_loading',
                            'Loading policy...',
                        )}
                    </p>
                ) : null}
                {policyQuery.isError ? (
                    <p
                        className="text-sm text-destructive-foreground"
                        role="alert"
                    >
                        {tr(
                            'three_way_match.ui.policy_load_failed',
                            'Failed to load three-way match policy.',
                        )}
                    </p>
                ) : null}
                {!canManage ? (
                    <p className="text-xs text-muted-foreground">
                        {tr(
                            'three_way_match.ui.read_only',
                            'You can view this policy but need the manage permission to change it.',
                        )}
                    </p>
                ) : null}

                <div className="grid gap-4 py-2">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="three-way-qty-tolerance">
                                {tr(
                                    'three_way_match.policy.qty_tolerance_percent',
                                    'Quantity tolerance (%)',
                                )}
                            </Label>
                            <Input
                                id="three-way-qty-tolerance"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={form.qty_tolerance_percent}
                                disabled={!canManage}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        qty_tolerance_percent:
                                            event.target.value,
                                    }))
                                }
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="three-way-price-tolerance">
                                {tr(
                                    'three_way_match.policy.price_tolerance_percent',
                                    'Price tolerance (%)',
                                )}
                            </Label>
                            <Input
                                id="three-way-price-tolerance"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={form.price_tolerance_percent}
                                disabled={!canManage}
                                onChange={(event) =>
                                    setForm((current) => ({
                                        ...current,
                                        price_tolerance_percent:
                                            event.target.value,
                                    }))
                                }
                            />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="three-way-amount-tolerance">
                            {tr(
                                'three_way_match.policy.amount_tolerance_base',
                                'Amount tolerance (base currency)',
                            )}
                        </Label>
                        <Input
                            id="three-way-amount-tolerance"
                            type="number"
                            min="0"
                            step="0.01"
                            value={form.amount_tolerance_base}
                            disabled={!canManage}
                            onChange={(event) =>
                                setForm((current) => ({
                                    ...current,
                                    amount_tolerance_base: event.target.value,
                                }))
                            }
                        />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="three-way-action-on-variance">
                            {tr(
                                'three_way_match.policy.action_on_variance',
                                'Action on variance',
                            )}
                        </Label>
                        <SelectRoot
                            value={form.action_on_variance}
                            onValueChange={(value) =>
                                setForm((current) => ({
                                    ...current,
                                    action_on_variance:
                                        value === 'hard_block'
                                            ? 'hard_block'
                                            : 'hold_for_approval',
                                }))
                            }
                            disabled={!canManage}
                        >
                            <SelectTrigger
                                id="three-way-action-on-variance"
                                aria-label={tr(
                                    'three_way_match.policy.action_on_variance',
                                    'Action on variance',
                                )}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="hold_for_approval">
                                    {tr(
                                        'three_way_match.action.hold_for_approval',
                                        'Hold for approval',
                                    )}
                                </SelectItem>
                                <SelectItem value="hard_block">
                                    {tr(
                                        'three_way_match.action.hard_block',
                                        'Hard block',
                                    )}
                                </SelectItem>
                            </SelectContent>
                        </SelectRoot>
                        <p className="text-xs text-muted-foreground">
                            {actionHelp}
                        </p>
                    </div>

                    <div className="flex items-center justify-between gap-3 rounded-md bg-secondary/60 px-3 py-2">
                        <Label
                            htmlFor="three-way-require-gr"
                            className="text-sm"
                        >
                            {tr(
                                'three_way_match.policy.require_gr_for_stockable_items',
                                'Require goods receipt for stockable items',
                            )}
                        </Label>
                        <Switch
                            id="three-way-require-gr"
                            checked={form.require_gr_for_stockable_items}
                            onCheckedChange={(checked) =>
                                setForm((current) => ({
                                    ...current,
                                    require_gr_for_stockable_items: checked,
                                }))
                            }
                            disabled={!canManage}
                        />
                    </div>

                    <div className="flex items-center justify-between gap-3 rounded-md bg-secondary/60 px-3 py-2">
                        <Label
                            htmlFor="three-way-is-active"
                            className="text-sm"
                        >
                            {tr(
                                'three_way_match.policy.is_active',
                                'Policy active',
                            )}
                        </Label>
                        <Switch
                            id="three-way-is-active"
                            checked={form.is_active}
                            onCheckedChange={(checked) =>
                                setForm((current) => ({
                                    ...current,
                                    is_active: checked,
                                }))
                            }
                            disabled={!canManage}
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.close')}
                    </Button>
                    {canManage ? (
                        <Button
                            type="button"
                            onClick={() => saveMutation.mutate()}
                            disabled={
                                saveMutation.isPending ||
                                policyQuery.isLoading ||
                                policyQuery.isError
                            }
                        >
                            {saveMutation.isPending ? (
                                <Loader2 className="size-3.5 animate-spin" />
                            ) : null}
                            {saveMutation.isPending
                                ? tr('three_way_match.ui.saving', 'Saving...')
                                : tr(
                                      'three_way_match.ui.save_policy',
                                      'Save Policy',
                                  )}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function MatchDialogHeader({ tr }: Readonly<{ tr: Translate }>) {
    return (
        <DialogHeader>
            <DialogTitle>
                {tr(
                    'three_way_match.ui.match_title',
                    'Three-Way Match Exceptions',
                )}
            </DialogTitle>
            <DialogDescription>
                {tr(
                    'three_way_match.ui.match_description',
                    'Review PO, goods receipt, and bill variances before overriding.',
                )}
            </DialogDescription>
        </DialogHeader>
    );
}

function MatchExceptionsDialog({
    bill,
    open,
    onOpenChange,
    onSelectBill,
}: Readonly<{
    bill: SupplierBill | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSelectBill: (bill: SupplierBill) => void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { user } = useAuth();
    const queryClient = useQueryClient();
    const tr: Translate = (key, fallback, params) =>
        translateOr(t, key, fallback, params);
    const billUlid = bill?.ulid ?? '';
    const [overrideReason, setOverrideReason] = useState('');
    const [submitError, setSubmitError] = useState<string | null>(null);

    useEffect(() => {
        setOverrideReason('');
        setSubmitError(null);
    }, [billUlid, open]);

    const pendingBillsQuery = useQuery({
        queryKey: ['supplier-bills', 'pending-match-approval'],
        queryFn: async () => {
            const response = await axios.get<{ data?: SupplierBill[] }>(
                '/api/supplier-bills',
                { params: { per_page: 100 } },
            );

            return (response.data.data ?? []).filter(
                (row) => String(row.status) === 'pending_match_approval',
            );
        },
        enabled: open && bill === null,
    });

    const exceptionsQuery = useQuery({
        queryKey: ['supplier-bill-match-exceptions', billUlid],
        queryFn: async () => {
            const response = await axios.get<{ data: MatchException[] }>(
                `/api/supplier-bills/${billUlid}/match-exceptions`,
            );

            return response.data.data ?? [];
        },
        enabled: open && bill !== null,
    });

    const approveMutation = useMutation({
        mutationFn: async () => {
            const response = await axios.post(
                `/api/supplier-bills/${billUlid}/approve-match-variance`,
                { override_reason: overrideReason.trim() },
            );

            return response.data;
        },
        onSuccess: () => {
            toast.success(
                tr(
                    'three_way_match.ui.approved',
                    'Match variance approved and bill confirmed.',
                ),
            );
            void queryClient.invalidateQueries({
                queryKey: ['supplier-bills'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['supplier-bill-match-exceptions', billUlid],
            });
            onOpenChange(false);
        },
        onError: (error) => {
            const message = matchErrorMessage(error, tr);
            setSubmitError(message);
            toast.error(message);
        },
    });

    if (!bill) {
        const pendingBills = pendingBillsQuery.data ?? [];

        return (
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent
                    mobileFullscreen
                    className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl"
                >
                    <MatchDialogHeader tr={tr} />

                    <div className="grid gap-3 py-2">
                        {pendingBillsQuery.isLoading ? (
                            <p className="text-sm text-muted-foreground">
                                {tr(
                                    'three_way_match.ui.match_loading',
                                    'Loading match exceptions...',
                                )}
                            </p>
                        ) : null}
                        {pendingBillsQuery.isError ? (
                            <p
                                className="text-sm text-destructive-foreground"
                                role="alert"
                            >
                                {tr(
                                    'three_way_match.ui.match_load_failed',
                                    'Failed to load match exceptions.',
                                )}
                            </p>
                        ) : null}
                        {!pendingBillsQuery.isLoading &&
                        !pendingBillsQuery.isError &&
                        pendingBills.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {tr(
                                    'three_way_match.ui.match_empty',
                                    'No match exceptions found for this supplier bill.',
                                )}
                            </p>
                        ) : null}
                        {pendingBills.map((pendingBill) => (
                            <Button
                                key={pendingBill.ulid}
                                type="button"
                                variant="outline"
                                className="h-auto w-full justify-between gap-3 rounded-xl p-4 text-left"
                                data-testid={`match-pending-bill-${pendingBill.ulid}`}
                                onClick={() => onSelectBill(pendingBill)}
                            >
                                <span className="min-w-0 space-y-1">
                                    <span className="block truncate text-sm font-semibold">
                                        {pendingBill.bill_number ?? '-'}
                                    </span>
                                    <span className="block truncate text-xs font-normal text-muted-foreground">
                                        {pendingBill.supplier?.name ?? '-'}
                                    </span>
                                </span>
                                <span className="shrink-0 text-sm font-semibold tabular-nums">
                                    {formatMatchAmount(
                                        pendingBill.grand_total,
                                        pendingBill.currency,
                                    )}
                                </span>
                            </Button>
                        ))}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    const exceptions = exceptionsQuery.data ?? [];
    const canApprove = can('supplier_bill.approve_match_variance');
    const isPending = String(bill.status) === 'pending_match_approval';
    const isCreator = bill.created_by?.id === user?.id;
    const trimmedReason = overrideReason.trim();
    const billStatusKey = statusTranslationKey(bill.status);
    const billStatusLabel = billStatusKey
        ? tr(billStatusKey, formatStatusLabel(bill.status))
        : formatStatusLabel(bill.status);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90dvh] overflow-y-auto sm:max-w-3xl"
            >
                <MatchDialogHeader tr={tr} />

                <div className="grid gap-4 py-2">
                    <div className="grid grid-cols-1 gap-3 rounded-xl bg-card p-4 sm:grid-cols-3">
                        <div className="min-w-0">
                            <p className="text-[11px] text-muted-foreground uppercase">
                                {tr(
                                    'three_way_match.ui.bill_label',
                                    'Supplier bill',
                                )}
                            </p>
                            <p className="truncate text-sm font-semibold">
                                {bill.bill_number ?? '-'}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-[11px] text-muted-foreground uppercase">
                                {tr(
                                    'three_way_match.ui.supplier_label',
                                    'Supplier',
                                )}
                            </p>
                            <p className="truncate text-sm">
                                {bill.supplier?.name ?? '-'}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-[11px] text-muted-foreground uppercase">
                                {tr(
                                    'three_way_match.ui.exception_status',
                                    'Status',
                                )}
                            </p>
                            <Badge
                                variant={isPending ? 'warning' : 'secondary'}
                            >
                                {billStatusLabel}
                            </Badge>
                        </div>
                    </div>

                    {exceptionsQuery.isLoading ? (
                        <p className="text-sm text-muted-foreground">
                            {tr(
                                'three_way_match.ui.match_loading',
                                'Loading match exceptions...',
                            )}
                        </p>
                    ) : null}
                    {exceptionsQuery.isError ? (
                        <p
                            className="text-sm text-destructive-foreground"
                            role="alert"
                        >
                            {tr(
                                'three_way_match.ui.match_load_failed',
                                'Failed to load match exceptions.',
                            )}
                        </p>
                    ) : null}
                    {!exceptionsQuery.isLoading &&
                    !exceptionsQuery.isError &&
                    exceptions.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {tr(
                                'three_way_match.ui.match_empty',
                                'No match exceptions found for this supplier bill.',
                            )}
                        </p>
                    ) : null}

                    <div className="grid gap-3">
                        {exceptions.map((exception) => {
                            const suffix = exceptionSuffix(
                                exception.exception_code,
                            );
                            const approved = exception.status === 'approved';
                            const exceptionLabel = tr(
                                `three_way_match.status.${exception.exception_code}`,
                                formatStatusLabel(exception.exception_code),
                            );
                            const exceptionDescription = tr(
                                `three_way_match.exception.${suffix}`,
                                exceptionLabel,
                            );

                            return (
                                <article
                                    key={exception.ulid}
                                    className="grid gap-3 rounded-xl bg-card p-4"
                                    data-testid={`match-exception-${exception.ulid}`}
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="min-w-0 space-y-1">
                                            <p className="text-sm font-semibold">
                                                {exceptionLabel}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {exceptionDescription}
                                            </p>
                                        </div>
                                        <Badge
                                            variant={
                                                approved ? 'success' : 'warning'
                                            }
                                        >
                                            {approved
                                                ? tr(
                                                      'three_way_match.ui.exception_status_approved',
                                                      'Approved',
                                                  )
                                                : tr(
                                                      'three_way_match.ui.exception_status_open',
                                                      'Open',
                                                  )}
                                        </Badge>
                                    </div>

                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.ordered_qty',
                                                'Ordered qty',
                                            )}
                                            value={exception.ordered_qty ?? '-'}
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.net_received_qty',
                                                'Net received qty',
                                            )}
                                            value={
                                                exception.net_received_qty ??
                                                '-'
                                            }
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.cumulative_billed_qty',
                                                'Cumulative billed qty',
                                            )}
                                            value={
                                                exception.cumulative_billed_qty ??
                                                '-'
                                            }
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.po_unit_price',
                                                'PO unit price',
                                            )}
                                            value={formatMatchAmount(
                                                exception.po_unit_price,
                                                bill.currency,
                                            )}
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.bill_net_unit_price',
                                                'Bill net unit price',
                                            )}
                                            value={formatMatchAmount(
                                                exception.bill_net_unit_price,
                                                bill.currency,
                                            )}
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.commercial_variance',
                                                'Commercial variance (base)',
                                            )}
                                            value={formatMatchAmount(
                                                exception.commercial_price_variance_base,
                                                bill.currency,
                                            )}
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.fx_variance',
                                                'FX variance (base)',
                                            )}
                                            value={formatMatchAmount(
                                                exception.fx_rate_delta_base,
                                                bill.currency,
                                            )}
                                        />
                                        <MatchValue
                                            label={tr(
                                                'three_way_match.ui.exception_label',
                                                'Exception',
                                            )}
                                            value={exceptionLabel}
                                        />
                                    </div>

                                    {approved && exception.override_reason ? (
                                        <div className="grid gap-1 rounded-md bg-secondary/60 p-3 text-xs">
                                            <p className="font-medium">
                                                {tr(
                                                    'three_way_match.ui.override_reason_label',
                                                    'Approved reason',
                                                )}
                                            </p>
                                            <p className="text-muted-foreground">
                                                {exception.override_reason}
                                            </p>
                                        </div>
                                    ) : null}
                                </article>
                            );
                        })}
                    </div>

                    {canApprove && isPending ? (
                        <section className="grid gap-3 rounded-xl bg-card p-4">
                            {isCreator ? (
                                <p className="text-xs text-warning">
                                    {tr(
                                        'three_way_match.ui.sod_creator_hint',
                                        'You created this bill. Another authorized approver must approve the variance override.',
                                    )}
                                </p>
                            ) : null}
                            <div className="grid gap-1.5">
                                <Label htmlFor="three-way-override-reason">
                                    {tr(
                                        'three_way_match.ui.override_reason',
                                        'Override reason',
                                    )}
                                </Label>
                                <Textarea
                                    id="three-way-override-reason"
                                    value={overrideReason}
                                    onChange={(event) => {
                                        setOverrideReason(event.target.value);
                                        setSubmitError(null);
                                    }}
                                    placeholder={tr(
                                        'three_way_match.ui.override_reason_placeholder',
                                        'Explain why this variance is approved (minimum 10 characters).',
                                    )}
                                    rows={3}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {tr(
                                        'three_way_match.ui.override_reason_hint',
                                        'Minimum 10 characters. The approver must be different from the bill creator.',
                                    )}
                                </p>
                            </div>
                            {submitError ? (
                                <p
                                    className="text-sm text-destructive-foreground"
                                    role="alert"
                                >
                                    {submitError}
                                </p>
                            ) : null}
                            <div className="flex justify-end">
                                <Button
                                    type="button"
                                    onClick={() => approveMutation.mutate()}
                                    disabled={
                                        approveMutation.isPending ||
                                        trimmedReason.length < 10
                                    }
                                    data-testid="three-way-approve-variance"
                                >
                                    {approveMutation.isPending ? (
                                        <Loader2 className="size-3.5 animate-spin" />
                                    ) : (
                                        <Scale className="size-3.5" />
                                    )}
                                    {approveMutation.isPending
                                        ? tr(
                                              'three_way_match.ui.approving',
                                              'Approving...',
                                          )
                                        : tr(
                                              'three_way_match.ui.approve_variance',
                                              'Approve Variance',
                                          )}
                                </Button>
                            </div>
                        </section>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function MatchValue({
    label,
    value,
}: Readonly<{ label: string; value: string }>) {
    return (
        <div className="min-w-0">
            <p className="text-[11px] text-muted-foreground uppercase">
                {label}
            </p>
            <p className="text-right text-sm tabular-nums sm:text-left">
                {value}
            </p>
        </div>
    );
}

export function SupplierBillMatchExceptionsAction({
    bill,
}: Readonly<{ bill: SupplierBill }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    if (!can('supplier_bill') && !can('supplier_bill.approve_match_variance')) {
        return null;
    }

    return (
        <DropdownMenuItem
            data-testid="supplier-bill-match-exceptions"
            onSelect={() => openMatchExceptionsDialog(bill)}
        >
            {translateOr(
                t,
                'three_way_match.ui.match_exceptions_action',
                'Match Exceptions',
            )}
        </DropdownMenuItem>
    );
}

export function SupplierBillThreeWayMatchToolbar() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [policyOpen, setPolicyOpen] = useState(false);
    const [exceptionsOpen, setExceptionsOpen] = useState(false);
    const [selectedBill, setSelectedBill] = useState<SupplierBill | null>(null);

    useEffect(
        () =>
            subscribeMatchDialog((bill) => {
                setSelectedBill(bill);
                setExceptionsOpen(bill !== null);
            }),
        [],
    );

    const canViewPolicy =
        can('three_way_match_policy') || can('three_way_match_policy.manage');
    const canViewMatch =
        can('supplier_bill') || can('supplier_bill.approve_match_variance');
    const policyLabel = translateOr(
        t,
        'three_way_match.ui.policy_button',
        '3-Way Match Policy',
    );
    const matchLabel = translateOr(
        t,
        'three_way_match.ui.match_exceptions_action',
        'Match Exceptions',
    );

    return (
        <>
            {canViewPolicy ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            aria-label={policyLabel}
                            data-testid="three-way-match-policy-open"
                            onClick={() => setPolicyOpen(true)}
                        >
                            <Scale className="size-4" />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent>{policyLabel}</TooltipContent>
                </Tooltip>
            ) : null}
            {canViewMatch ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            aria-label={matchLabel}
                            data-testid="three-way-match-exceptions-open"
                            onClick={() => {
                                setSelectedBill(null);
                                setExceptionsOpen(true);
                            }}
                        >
                            <Search className="size-4" />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent>{matchLabel}</TooltipContent>
                </Tooltip>
            ) : null}
            {canViewPolicy ? (
                <PolicyDialog open={policyOpen} onOpenChange={setPolicyOpen} />
            ) : null}
            <MatchExceptionsDialog
                bill={selectedBill}
                open={exceptionsOpen}
                onSelectBill={setSelectedBill}
                onOpenChange={(open) => {
                    setExceptionsOpen(open);
                    if (!open) {
                        setSelectedBill(null);
                    }
                }}
            />
        </>
    );
}
