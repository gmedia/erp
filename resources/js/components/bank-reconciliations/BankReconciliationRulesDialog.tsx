import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { memo, useCallback, useEffect, useState } from 'react';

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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type { BankReconciliationRule } from '@/types/bank-reconciliation';
import { Pencil, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { toast } from 'sonner';

interface BankReconciliationRulesDialogProps {
    open: boolean;
    onClose: () => void;
}

interface RuleFormState {
    name: string;
    bank_account_id: number | null;
    priority: string;
    date_tolerance_days: string;
    amount_tolerance: string;
    reference_pattern: string;
    description_keyword: string;
    auto_confirm_exact: boolean;
    is_active: boolean;
}

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

const emptyForm: RuleFormState = {
    name: '',
    bank_account_id: null,
    priority: '100',
    date_tolerance_days: '3',
    amount_tolerance: '0.00',
    reference_pattern: '',
    description_keyword: '',
    auto_confirm_exact: false,
    is_active: true,
};

function formFromRule(rule: BankReconciliationRule): RuleFormState {
    return {
        name: rule.name,
        bank_account_id: rule.bank_account_id,
        priority: String(rule.priority),
        date_tolerance_days: String(rule.date_tolerance_days),
        amount_tolerance: rule.amount_tolerance,
        reference_pattern: rule.reference_pattern ?? '',
        description_keyword: rule.description_keyword ?? '',
        auto_confirm_exact: rule.auto_confirm_exact,
        is_active: rule.is_active,
    };
}

export const BankReconciliationRulesDialog =
    memo<BankReconciliationRulesDialogProps>(
        function BankReconciliationRulesDialog({ open, onClose }) {
            const { t } = useTranslation();
            const [rules, setRules] = useState<BankReconciliationRule[]>([]);
            const [loading, setLoading] = useState(false);
            const [formOpen, setFormOpen] = useState(false);
            const [editingRule, setEditingRule] =
                useState<BankReconciliationRule | null>(null);
            const [form, setForm] = useState<RuleFormState>(emptyForm);
            const [saving, setSaving] = useState(false);
            const [deletingRule, setDeletingRule] =
                useState<BankReconciliationRule | null>(null);
            const [deleting, setDeleting] = useState(false);

            const fetchRules = useCallback(async () => {
                setLoading(true);
                try {
                    const response = await axios.get<{
                        data: BankReconciliationRule[];
                    }>('/api/bank-reconciliation-rules', {
                        params: { per_page: 100 },
                    });
                    setRules(response.data.data);
                } catch {
                    toast.error(t('bank_reconciliation.rules_load_failed'));
                } finally {
                    setLoading(false);
                }
            }, [t]);

            useEffect(() => {
                if (open) {
                    void fetchRules();
                }
            }, [open, fetchRules]);

            const openCreate = () => {
                setEditingRule(null);
                setForm(emptyForm);
                setFormOpen(true);
            };

            const openEdit = (rule: BankReconciliationRule) => {
                setEditingRule(rule);
                setForm(formFromRule(rule));
                setFormOpen(true);
            };

            const saveRule = async () => {
                if (form.name.trim() === '') {
                    toast.error(t('bank_reconciliation.rule_name_required'));
                    return;
                }

                setSaving(true);
                const payload = {
                    name: form.name.trim(),
                    bank_account_id: form.bank_account_id,
                    priority: Number(form.priority || 100),
                    date_tolerance_days: Number(form.date_tolerance_days || 0),
                    amount_tolerance: form.amount_tolerance || '0.00',
                    reference_pattern: form.reference_pattern.trim() || null,
                    description_keyword:
                        form.description_keyword.trim() || null,
                    auto_confirm_exact: form.auto_confirm_exact,
                    is_active: form.is_active,
                };

                try {
                    if (editingRule) {
                        await axios.put(
                            `/api/bank-reconciliation-rules/${editingRule.ulid}`,
                            payload,
                        );
                    } else {
                        await axios.post(
                            '/api/bank-reconciliation-rules',
                            payload,
                        );
                    }

                    toast.success(t('bank_reconciliation.rule_saved'));
                    setFormOpen(false);
                    await fetchRules();
                } catch {
                    toast.error(t('bank_reconciliation.rule_save_failed'));
                } finally {
                    setSaving(false);
                }
            };

            const deleteRule = async () => {
                if (!deletingRule) return;

                setDeleting(true);
                try {
                    await axios.delete(
                        `/api/bank-reconciliation-rules/${deletingRule.ulid}`,
                    );
                    toast.success(t('bank_reconciliation.rule_deleted'));
                    setDeletingRule(null);
                    await fetchRules();
                } catch {
                    toast.error(t('bank_reconciliation.rule_delete_failed'));
                } finally {
                    setDeleting(false);
                }
            };

            const updateForm = <K extends keyof RuleFormState>(
                key: K,
                value: RuleFormState[K],
            ) => setForm((prev) => ({ ...prev, [key]: value }));

            return (
                <>
                    <Dialog
                        open={open}
                        onOpenChange={(value) => !value && onClose()}
                    >
                        <DialogContent
                            mobileFullscreen
                            className="flex max-h-[90vh] flex-col sm:max-w-5xl"
                        >
                            <DialogHeader>
                                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div>
                                        <DialogTitle>
                                            {t(
                                                'bank_reconciliation.matching_rules',
                                            )}
                                        </DialogTitle>
                                        <DialogDescription>
                                            {t(
                                                'bank_reconciliation.matching_rules_description',
                                            )}
                                        </DialogDescription>
                                    </div>
                                    <div className="flex shrink-0 gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => void fetchRules()}
                                            disabled={loading}
                                        >
                                            <RefreshCw className="mr-2 size-4" />
                                            {t('common.refresh')}
                                        </Button>
                                        <Button size="sm" onClick={openCreate}>
                                            <Plus className="mr-2 size-4" />
                                            {t('bank_reconciliation.add_rule')}
                                        </Button>
                                    </div>
                                </div>
                            </DialogHeader>

                            <ScrollArea className="min-h-0 flex-1">
                                <div className="min-w-[760px] pr-4">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'bank_reconciliation.rule_name',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'bank_reconciliation.bank_account',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[90px]">
                                                    {t(
                                                        'bank_reconciliation.priority',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[110px]">
                                                    {t(
                                                        'bank_reconciliation.date_tolerance',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[120px]">
                                                    {t(
                                                        'bank_reconciliation.amount_tolerance',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[140px]">
                                                    {t(
                                                        'bank_reconciliation.match_criteria',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[110px]">
                                                    {t(
                                                        'bank_reconciliation.status',
                                                    )}
                                                </TableHead>
                                                <TableHead className="w-[100px] text-right">
                                                    {t('common.actions')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rules.length === 0 ? (
                                                <TableRow>
                                                    <TableCell
                                                        colSpan={8}
                                                        className="py-10 text-center text-muted-foreground"
                                                    >
                                                        {loading
                                                            ? t(
                                                                  'common.loading',
                                                              )
                                                            : t(
                                                                  'bank_reconciliation.no_rules',
                                                              )}
                                                    </TableCell>
                                                </TableRow>
                                            ) : (
                                                rules.map((rule) => (
                                                    <TableRow key={rule.ulid}>
                                                        <TableCell>
                                                            <div className="flex flex-col">
                                                                <span className="font-medium">
                                                                    {rule.name}
                                                                </span>
                                                                {rule.auto_confirm_exact && (
                                                                    <span className="text-xs text-muted-foreground">
                                                                        {t(
                                                                            'bank_reconciliation.auto_confirm_enabled',
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell className="text-sm text-muted-foreground">
                                                            {rule.bank_account
                                                                ? `${rule.bank_account.code} — ${rule.bank_account.name}`
                                                                : t(
                                                                      'bank_reconciliation.all_accounts',
                                                                  )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {rule.priority}
                                                        </TableCell>
                                                        <TableCell>
                                                            {
                                                                rule.date_tolerance_days
                                                            }{' '}
                                                            {t(
                                                                'bank_reconciliation.days',
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            {
                                                                rule.amount_tolerance
                                                            }
                                                        </TableCell>
                                                        <TableCell className="text-xs text-muted-foreground">
                                                            {rule.reference_pattern
                                                                ? `${t('bank_reconciliation.reference')}: ${rule.reference_pattern}`
                                                                : null}
                                                            {rule.reference_pattern &&
                                                            rule.description_keyword
                                                                ? ' · '
                                                                : null}
                                                            {rule.description_keyword
                                                                ? `${t('bank_reconciliation.keyword')}: ${rule.description_keyword}`
                                                                : null}
                                                            {!rule.reference_pattern &&
                                                                !rule.description_keyword &&
                                                                '—'}
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={
                                                                    rule.is_active
                                                                        ? 'default'
                                                                        : 'secondary'
                                                                }
                                                            >
                                                                {rule.is_active
                                                                    ? t(
                                                                          'bank_reconciliation.active',
                                                                      )
                                                                    : t(
                                                                          'bank_reconciliation.inactive',
                                                                      )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            <div className="flex justify-end gap-1">
                                                                <Button
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    onClick={() =>
                                                                        openEdit(
                                                                            rule,
                                                                        )
                                                                    }
                                                                    aria-label={t(
                                                                        'common.edit',
                                                                    )}
                                                                >
                                                                    <Pencil className="size-4" />
                                                                </Button>
                                                                <Button
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    className="text-destructive-foreground"
                                                                    onClick={() =>
                                                                        setDeletingRule(
                                                                            rule,
                                                                        )
                                                                    }
                                                                    aria-label={t(
                                                                        'common.delete',
                                                                    )}
                                                                >
                                                                    <Trash2 className="size-4" />
                                                                </Button>
                                                            </div>
                                                        </TableCell>
                                                    </TableRow>
                                                ))
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            </ScrollArea>
                        </DialogContent>
                    </Dialog>

                    <Dialog open={formOpen} onOpenChange={setFormOpen}>
                        <DialogContent mobileFullscreen className="sm:max-w-lg">
                            <DialogHeader>
                                <DialogTitle>
                                    {editingRule
                                        ? t('bank_reconciliation.edit_rule')
                                        : t('bank_reconciliation.add_rule')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'bank_reconciliation.rule_form_description',
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-4 py-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="rule-name">
                                        {t('bank_reconciliation.rule_name')}
                                    </Label>
                                    <Input
                                        id="rule-name"
                                        value={form.name}
                                        onChange={(event) =>
                                            updateForm(
                                                'name',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label>
                                        {t('bank_reconciliation.bank_account')}
                                    </Label>
                                    <AsyncSelect<AccountOption>
                                        url="/api/accounts"
                                        label={t(
                                            'bank_reconciliation.bank_account',
                                        )}
                                        value={
                                            form.bank_account_id
                                                ? String(form.bank_account_id)
                                                : ''
                                        }
                                        onValueChange={(value) =>
                                            updateForm(
                                                'bank_account_id',
                                                value ? Number(value) : null,
                                            )
                                        }
                                        labelFn={(account) =>
                                            `${account.code} — ${account.name}`
                                        }
                                        valueFn={(account) =>
                                            String(account.id)
                                        }
                                        initialLabel={
                                            editingRule?.bank_account
                                                ? `${editingRule.bank_account.code} — ${editingRule.bank_account.name}`
                                                : undefined
                                        }
                                        leadingOption={{
                                            value: '',
                                            label: t(
                                                'bank_reconciliation.all_accounts',
                                            ),
                                        }}
                                        placeholder={t(
                                            'bank_reconciliation.all_accounts',
                                        )}
                                    />
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <div className="grid gap-2">
                                        <Label htmlFor="rule-priority">
                                            {t('bank_reconciliation.priority')}
                                        </Label>
                                        <Input
                                            id="rule-priority"
                                            type="number"
                                            min={1}
                                            max={10000}
                                            value={form.priority}
                                            onChange={(event) =>
                                                updateForm(
                                                    'priority',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rule-date-tolerance">
                                            {t(
                                                'bank_reconciliation.date_tolerance_days',
                                            )}
                                        </Label>
                                        <Input
                                            id="rule-date-tolerance"
                                            type="number"
                                            min={0}
                                            max={30}
                                            value={form.date_tolerance_days}
                                            onChange={(event) =>
                                                updateForm(
                                                    'date_tolerance_days',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rule-amount-tolerance">
                                            {t(
                                                'bank_reconciliation.amount_tolerance',
                                            )}
                                        </Label>
                                        <Input
                                            id="rule-amount-tolerance"
                                            type="number"
                                            min={0}
                                            step="0.01"
                                            value={form.amount_tolerance}
                                            onChange={(event) =>
                                                updateForm(
                                                    'amount_tolerance',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="rule-reference-pattern">
                                        {t(
                                            'bank_reconciliation.reference_pattern',
                                        )}
                                    </Label>
                                    <Input
                                        id="rule-reference-pattern"
                                        value={form.reference_pattern}
                                        onChange={(event) =>
                                            updateForm(
                                                'reference_pattern',
                                                event.target.value,
                                            )
                                        }
                                        placeholder={t(
                                            'bank_reconciliation.reference_pattern_hint',
                                        )}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="rule-description-keyword">
                                        {t(
                                            'bank_reconciliation.description_keyword',
                                        )}
                                    </Label>
                                    <Input
                                        id="rule-description-keyword"
                                        value={form.description_keyword}
                                        onChange={(event) =>
                                            updateForm(
                                                'description_keyword',
                                                event.target.value,
                                            )
                                        }
                                        placeholder={t(
                                            'bank_reconciliation.description_keyword_hint',
                                        )}
                                    />
                                </div>

                                <div className="flex items-center justify-between rounded-md border p-3">
                                    <div>
                                        <p className="text-sm font-medium">
                                            {t(
                                                'bank_reconciliation.auto_confirm_exact',
                                            )}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'bank_reconciliation.auto_confirm_exact_hint',
                                            )}
                                        </p>
                                    </div>
                                    <Switch
                                        checked={form.auto_confirm_exact}
                                        onCheckedChange={(checked) =>
                                            updateForm(
                                                'auto_confirm_exact',
                                                checked,
                                            )
                                        }
                                    />
                                </div>

                                <div className="flex items-center justify-between rounded-md border p-3">
                                    <div>
                                        <p className="text-sm font-medium">
                                            {t('bank_reconciliation.active')}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'bank_reconciliation.active_hint',
                                            )}
                                        </p>
                                    </div>
                                    <Switch
                                        checked={form.is_active}
                                        onCheckedChange={(checked) =>
                                            updateForm('is_active', checked)
                                        }
                                    />
                                </div>
                            </div>

                            <DialogFooter>
                                <Button
                                    variant="secondary"
                                    onClick={() => setFormOpen(false)}
                                    disabled={saving}
                                >
                                    {t('common.cancel')}
                                </Button>
                                <Button onClick={saveRule} disabled={saving}>
                                    {saving
                                        ? t('common.saving')
                                        : t('common.save')}
                                </Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>

                    <DeleteConfirmationDialog
                        open={deletingRule !== null}
                        onOpenChange={(value) =>
                            !value && setDeletingRule(null)
                        }
                        item={deletingRule}
                        onConfirm={() => void deleteRule()}
                        isLoading={deleting}
                        title={t('bank_reconciliation.delete_rule')}
                        getDeleteMessage={(rule) =>
                            t('bank_reconciliation.delete_rule_message', {
                                name: rule.name,
                            })
                        }
                    />
                </>
            );
        },
    );
