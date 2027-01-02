import {
    buildMpmPayload,
    emptyAdjustmentDraft,
    emptyMpmDraft,
    MPM_BASE_SUBTOTALS,
    MPM_SIGNS,
    mpmToDraft,
    toggleAccountCode,
    validateMpmDraft,
    type MpmAccountOption,
    type MpmAdjustmentDefinition,
    type MpmBaseSubtotal,
    type MpmDefinition,
    type MpmDraft,
    type MpmSign,
} from '@/components/reports/financial/psak118-mpm';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { ChevronDown, Pencil, Plus, Trash2, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';

interface Psak118MpmManagerDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly fiscalYearId?: number;
}

const API_BASE = '/api/management-performance-measures';

function AccountMultiSelect({
    accounts,
    value,
    onChange,
}: Readonly<{
    accounts: readonly MpmAccountOption[];
    value: readonly string[];
    onChange: (next: string[]) => void;
}>) {
    const { t } = useTranslation();
    const [popoverOpen, setPopoverOpen] = useState(false);
    const [search, setSearch] = useState('');

    const filtered = useMemo(() => {
        const keyword = search.trim().toLowerCase();
        if (keyword === '') {
            return accounts;
        }

        return accounts.filter(
            (account) =>
                account.code.toLowerCase().includes(keyword) ||
                account.name.toLowerCase().includes(keyword),
        );
    }, [accounts, search]);

    return (
        <div className="space-y-1.5">
            <Popover open={popoverOpen} onOpenChange={setPopoverOpen}>
                <PopoverTrigger asChild>
                    <Button
                        type="button"
                        variant="outline"
                        className="w-full justify-between font-normal"
                        aria-label={t('psak118.mpm.field.accounts')}
                    >
                        <span className="truncate text-left">
                            {value.length > 0
                                ? value.join(', ')
                                : t('psak118.mpm.field.accounts_placeholder')}
                        </span>
                        <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent className="w-80 p-2" align="start">
                    <Input
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('psak118.mpm.field.search_accounts')}
                        className="mb-2 h-8"
                    />
                    <ScrollArea className="h-52">
                        {filtered.length === 0 ? (
                            <p className="px-2 py-4 text-center text-xs text-muted-foreground">
                                {t('psak118.mpm.field.no_accounts_found')}
                            </p>
                        ) : (
                            <div className="space-y-1 pr-2">
                                {filtered.map((account) => {
                                    const checked = value.includes(
                                        account.code,
                                    );
                                    return (
                                        <Label
                                            key={account.code}
                                            className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm font-normal hover:bg-muted"
                                        >
                                            <Checkbox
                                                checked={checked}
                                                onCheckedChange={() =>
                                                    onChange(
                                                        toggleAccountCode(
                                                            value,
                                                            account.code,
                                                        ),
                                                    )
                                                }
                                            />
                                            <span className="font-mono text-xs text-muted-foreground">
                                                {account.code}
                                            </span>
                                            <span className="min-w-0 flex-1 truncate">
                                                {account.name}
                                            </span>
                                        </Label>
                                    );
                                })}
                            </div>
                        )}
                    </ScrollArea>
                </PopoverContent>
            </Popover>
            {value.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {value.map((code) => (
                        <Badge
                            key={code}
                            variant="secondary"
                            className="gap-1 font-mono text-xs"
                        >
                            {code}
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={`${t('psak118.mpm.remove_adjustment')} ${code}`}
                                className="size-4 p-0 hover:bg-transparent hover:text-foreground"
                                onClick={() =>
                                    onChange(toggleAccountCode(value, code))
                                }
                            >
                                <X className="size-3" />
                            </Button>
                        </Badge>
                    ))}
                </div>
            )}
        </div>
    );
}

function extractErrorMessage(error: unknown, fallback: string): string {
    if (isAxiosError(error)) {
        const message = error.response?.data?.message;
        if (typeof message === 'string' && message.trim() !== '') {
            return message;
        }
    }

    return fallback;
}

export function Psak118MpmManagerDialog({
    open,
    onOpenChange,
    fiscalYearId,
}: Psak118MpmManagerDialogProps) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();

    const canCreate = can('management_performance_measure.create');
    const canEdit = can('management_performance_measure.edit');
    const canDelete = can('management_performance_measure.delete');

    const [editingUlid, setEditingUlid] = useState<string | null>(null);
    const [formOpen, setFormOpen] = useState(false);
    const [draft, setDraft] = useState<MpmDraft>(emptyMpmDraft);
    const [formError, setFormError] = useState<string | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<MpmDefinition | null>(
        null,
    );

    const measuresQuery = useQuery<MpmDefinition[]>({
        queryKey: ['management-performance-measures'],
        enabled: open,
        queryFn: async () => {
            const response = await axios.get(API_BASE);
            return Array.isArray(response.data?.data) ? response.data.data : [];
        },
    });

    const accountsQuery = useQuery<MpmAccountOption[]>({
        queryKey: ['management-performance-measures-accounts', fiscalYearId],
        enabled: open && formOpen,
        queryFn: async () => {
            const response = await axios.get(`${API_BASE}/accounts`, {
                params: fiscalYearId ? { fiscal_year_id: fiscalYearId } : {},
            });
            return Array.isArray(response.data?.data) ? response.data.data : [];
        },
    });

    const invalidateAll = async () => {
        await Promise.all([
            queryClient.invalidateQueries({
                queryKey: ['management-performance-measures'],
            }),
            queryClient.invalidateQueries({ queryKey: ['income-statement'] }),
        ]);
    };

    const saveMutation = useMutation({
        mutationFn: async () => {
            const payload = buildMpmPayload(draft);
            if (editingUlid) {
                return axios.put(`${API_BASE}/${editingUlid}`, payload);
            }

            return axios.post(API_BASE, payload);
        },
        onSuccess: async () => {
            toast.success(
                t(
                    editingUlid
                        ? 'psak118.mpm.toast.updated'
                        : 'psak118.mpm.toast.created',
                ),
            );
            setFormOpen(false);
            setEditingUlid(null);
            setDraft(emptyMpmDraft());
            setFormError(null);
            await invalidateAll();
        },
        onError: (error) => {
            const message = extractErrorMessage(
                error,
                t('psak118.mpm.toast.save_failed'),
            );
            setFormError(message);
            toast.error(message);
        },
    });

    const deleteMutation = useMutation({
        mutationFn: async (ulid: string) => axios.delete(`${API_BASE}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('psak118.mpm.toast.deleted'));
            setDeleteTarget(null);
            await invalidateAll();
        },
        onError: (error) => {
            toast.error(
                extractErrorMessage(
                    error,
                    t('psak118.mpm.toast.delete_failed'),
                ),
            );
        },
    });

    const openCreate = () => {
        setEditingUlid(null);
        setDraft(emptyMpmDraft());
        setFormError(null);
        setFormOpen(true);
    };

    const openEdit = (measure: MpmDefinition) => {
        setEditingUlid(measure.ulid);
        setDraft(mpmToDraft(measure));
        setFormError(null);
        setFormOpen(true);
    };

    const updateAdjustment = (
        index: number,
        patch: Partial<MpmAdjustmentDefinition>,
    ) => {
        setDraft((prev) => ({
            ...prev,
            adjustments: prev.adjustments.map((item, idx) =>
                idx === index ? { ...item, ...patch } : item,
            ),
        }));
    };

    const handleSubmit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const [firstError] = validateMpmDraft(draft);
        if (firstError) {
            setFormError(t(firstError.messageKey));
            return;
        }

        setFormError(null);
        saveMutation.mutate();
    };

    const measures = measuresQuery.data ?? [];
    const accounts = accountsQuery.data ?? [];

    return (
        <>
            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (!next) {
                        setFormOpen(false);
                        setEditingUlid(null);
                        setFormError(null);
                    }
                    onOpenChange(next);
                }}
            >
                <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle>
                            {t('psak118.mpm.dialog_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('psak118.mpm.dialog_description')}
                        </DialogDescription>
                    </DialogHeader>

                    {!formOpen ? (
                        <div className="space-y-4">
                            {canCreate && (
                                <div className="flex justify-end">
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={openCreate}
                                    >
                                        <Plus className="size-4" />
                                        {t('psak118.mpm.create_button')}
                                    </Button>
                                </div>
                            )}

                            {measuresQuery.isLoading ? (
                                <p className="py-6 text-center text-sm text-muted-foreground">
                                    {t('reports.financial.loading')}
                                </p>
                            ) : measures.length === 0 ? (
                                <div className="rounded-lg border border-dashed border-border px-4 py-8 text-center">
                                    <p className="text-sm font-medium text-foreground">
                                        {t('psak118.mpm.empty_title')}
                                    </p>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {t('psak118.mpm.empty_description')}
                                    </p>
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    {measures.map((measure) => (
                                        <div
                                            key={measure.ulid}
                                            className="flex flex-col gap-3 rounded-lg border border-border bg-card p-3 sm:flex-row sm:items-start sm:justify-between"
                                        >
                                            <div className="min-w-0 space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Badge
                                                        variant="outline"
                                                        className="font-mono text-xs"
                                                    >
                                                        {measure.code}
                                                    </Badge>
                                                    <span className="text-sm font-semibold text-foreground">
                                                        {measure.name}
                                                    </span>
                                                    <Badge
                                                        variant={
                                                            measure.is_active
                                                                ? 'default'
                                                                : 'secondary'
                                                        }
                                                    >
                                                        {t(
                                                            measure.is_active
                                                                ? 'psak118.mpm.status.active'
                                                                : 'psak118.mpm.status.inactive',
                                                        )}
                                                    </Badge>
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        `psak118.subtotal.${measure.base_subtotal}`,
                                                    )}{' '}
                                                    ·{' '}
                                                    {measure.adjustments.length}{' '}
                                                    {t(
                                                        'psak118.mpm.adjustments',
                                                    ).toLowerCase()}
                                                </p>
                                                {measure.description && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {measure.description}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex shrink-0 items-center gap-2">
                                                {canEdit && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            openEdit(measure)
                                                        }
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        {t(
                                                            'psak118.mpm.edit_button',
                                                        )}
                                                    </Button>
                                                )}
                                                {canDelete && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDeleteTarget(
                                                                measure,
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                        {t(
                                                            'psak118.mpm.delete_button',
                                                        )}
                                                    </Button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('psak118.mpm.close_button')}
                                </Button>
                            </DialogFooter>
                        </div>
                    ) : (
                        <form onSubmit={handleSubmit} className="space-y-4">
                            {formError && (
                                <div
                                    role="alert"
                                    className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive-foreground"
                                >
                                    {formError}
                                </div>
                            )}

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label htmlFor="mpm-code">
                                        {t('psak118.mpm.field.code')}
                                    </Label>
                                    <Input
                                        id="mpm-code"
                                        value={draft.code}
                                        onChange={(event) =>
                                            setDraft((prev) => ({
                                                ...prev,
                                                code: event.target.value,
                                            }))
                                        }
                                        placeholder={t(
                                            'psak118.mpm.field.code_placeholder',
                                        )}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="mpm-name">
                                        {t('psak118.mpm.field.name')}
                                    </Label>
                                    <Input
                                        id="mpm-name"
                                        value={draft.name}
                                        onChange={(event) =>
                                            setDraft((prev) => ({
                                                ...prev,
                                                name: event.target.value,
                                            }))
                                        }
                                        placeholder={t(
                                            'psak118.mpm.field.name_placeholder',
                                        )}
                                    />
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="mpm-description">
                                    {t('psak118.mpm.field.description')}
                                </Label>
                                <Textarea
                                    id="mpm-description"
                                    value={draft.description}
                                    onChange={(event) =>
                                        setDraft((prev) => ({
                                            ...prev,
                                            description: event.target.value,
                                        }))
                                    }
                                    placeholder={t(
                                        'psak118.mpm.field.description_placeholder',
                                    )}
                                    rows={2}
                                />
                            </div>

                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="space-y-1.5 sm:col-span-2">
                                    <Label htmlFor="mpm-base-subtotal">
                                        {t('psak118.mpm.field.base_subtotal')}
                                    </Label>
                                    <Select
                                        value={draft.base_subtotal}
                                        onValueChange={(value) =>
                                            setDraft((prev) => ({
                                                ...prev,
                                                base_subtotal:
                                                    value as MpmBaseSubtotal,
                                            }))
                                        }
                                    >
                                        <SelectTrigger id="mpm-base-subtotal">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {MPM_BASE_SUBTOTALS.map(
                                                (subtotal) => (
                                                    <SelectItem
                                                        key={subtotal}
                                                        value={subtotal}
                                                    >
                                                        {t(
                                                            `psak118.subtotal.${subtotal}`,
                                                        )}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="mpm-sort-order">
                                        {t('psak118.mpm.field.sort_order')}
                                    </Label>
                                    <Input
                                        id="mpm-sort-order"
                                        type="number"
                                        min={0}
                                        value={draft.sort_order}
                                        onChange={(event) =>
                                            setDraft((prev) => ({
                                                ...prev,
                                                sort_order: event.target.value,
                                            }))
                                        }
                                    />
                                </div>
                            </div>

                            <div className="flex items-center gap-2">
                                <Switch
                                    id="mpm-active"
                                    checked={draft.is_active}
                                    onCheckedChange={(checked) =>
                                        setDraft((prev) => ({
                                            ...prev,
                                            is_active: checked,
                                        }))
                                    }
                                />
                                <Label htmlFor="mpm-active">
                                    {t('psak118.mpm.field.active')}
                                </Label>
                            </div>

                            <div className="space-y-3 border-t border-border pt-3">
                                <div className="flex items-center justify-between gap-2">
                                    <div>
                                        <p className="text-sm font-medium text-foreground">
                                            {t('psak118.mpm.adjustments')}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {t('psak118.mpm.sign_note')}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="shrink-0"
                                        onClick={() =>
                                            setDraft((prev) => ({
                                                ...prev,
                                                adjustments: [
                                                    ...prev.adjustments,
                                                    emptyAdjustmentDraft(),
                                                ],
                                            }))
                                        }
                                    >
                                        <Plus className="size-3.5" />
                                        {t('psak118.mpm.add_adjustment')}
                                    </Button>
                                </div>

                                {draft.adjustments.map((adjustment, index) => (
                                    <div
                                        key={index}
                                        className="space-y-3 rounded-lg border border-border bg-muted/20 p-3"
                                    >
                                        <div className="grid gap-3 sm:grid-cols-3">
                                            <div className="space-y-1.5 sm:col-span-2">
                                                <Label
                                                    htmlFor={`mpm-adj-label-${index}`}
                                                >
                                                    {t(
                                                        'psak118.mpm.field.adjustment_label',
                                                    )}
                                                </Label>
                                                <Input
                                                    id={`mpm-adj-label-${index}`}
                                                    value={adjustment.label}
                                                    onChange={(event) =>
                                                        updateAdjustment(
                                                            index,
                                                            {
                                                                label: event
                                                                    .target
                                                                    .value,
                                                            },
                                                        )
                                                    }
                                                    placeholder={t(
                                                        'psak118.mpm.field.adjustment_label_placeholder',
                                                    )}
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor={`mpm-adj-sign-${index}`}
                                                >
                                                    {t(
                                                        'psak118.mpm.field.sign',
                                                    )}
                                                </Label>
                                                <Select
                                                    value={adjustment.sign}
                                                    onValueChange={(value) =>
                                                        updateAdjustment(
                                                            index,
                                                            {
                                                                sign: value as MpmSign,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger
                                                        id={`mpm-adj-sign-${index}`}
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {MPM_SIGNS.map(
                                                            (sign) => (
                                                                <SelectItem
                                                                    key={sign}
                                                                    value={sign}
                                                                >
                                                                    {t(
                                                                        `psak118.mpm.sign.${sign}`,
                                                                    )}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>

                                        <div className="space-y-1.5">
                                            <Label>
                                                {t(
                                                    'psak118.mpm.field.accounts',
                                                )}
                                            </Label>
                                            <AccountMultiSelect
                                                accounts={accounts}
                                                value={adjustment.account_codes}
                                                onChange={(nextCodes) =>
                                                    updateAdjustment(index, {
                                                        account_codes:
                                                            nextCodes,
                                                    })
                                                }
                                            />
                                        </div>

                                        {draft.adjustments.length > 1 && (
                                            <div className="flex justify-end">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        setDraft((prev) => ({
                                                            ...prev,
                                                            adjustments:
                                                                prev.adjustments.filter(
                                                                    (_, idx) =>
                                                                        idx !==
                                                                        index,
                                                                ),
                                                        }))
                                                    }
                                                >
                                                    <Trash2 className="size-3.5" />
                                                    {t(
                                                        'psak118.mpm.remove_adjustment',
                                                    )}
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => {
                                        setFormOpen(false);
                                        setEditingUlid(null);
                                        setFormError(null);
                                    }}
                                >
                                    {t('psak118.mpm.cancel_button')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={saveMutation.isPending}
                                >
                                    {t('psak118.mpm.save_button')}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            <AlertDialog
                open={deleteTarget !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setDeleteTarget(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('psak118.mpm.confirm_delete_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('psak118.mpm.confirm_delete_description')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('psak118.mpm.cancel_button')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            disabled={deleteMutation.isPending}
                            onClick={() => {
                                if (deleteTarget) {
                                    deleteMutation.mutate(deleteTarget.ulid);
                                }
                            }}
                        >
                            {t('psak118.mpm.delete_button')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
