'use client';

import { useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';

import type {
    AccountOption,
    GatewayOption,
    NamedOption,
    PosTerminal,
    TerminalPayload,
} from './pos-types';

type TerminalFormState = {
    code: string;
    name: string;
    branch_id: string;
    warehouse_id: string;
    cash_drawer_account_id: string;
    default_walkin_customer_id: string;
    payment_gateway_config_id: string;
    require_payment_proof: boolean;
    rounding_step: string;
    receipt_header: string;
    receipt_footer: string;
    is_active: boolean;
};

function initialFormState(terminal: PosTerminal | null): TerminalFormState {
    return {
        code: terminal?.code ?? '',
        name: terminal?.name ?? '',
        branch_id: terminal ? String(terminal.branch_id) : '',
        warehouse_id: terminal ? String(terminal.warehouse_id) : '',
        cash_drawer_account_id: terminal
            ? String(terminal.cash_drawer_account_id)
            : '',
        default_walkin_customer_id:
            terminal?.default_walkin_customer_id !== null &&
            terminal?.default_walkin_customer_id !== undefined
                ? String(terminal.default_walkin_customer_id)
                : '',
        payment_gateway_config_id:
            terminal?.payment_gateway_config_id !== null &&
            terminal?.payment_gateway_config_id !== undefined
                ? String(terminal.payment_gateway_config_id)
                : '',
        require_payment_proof: terminal?.require_payment_proof ?? false,
        rounding_step: terminal ? String(terminal.rounding_step) : '0',
        receipt_header: terminal?.receipt_header ?? '',
        receipt_footer: terminal?.receipt_footer ?? '',
        is_active: terminal?.is_active ?? true,
    };
}

function optionalNumber(value: string): number | null {
    return value === '' ? null : Number(value);
}

export function TerminalFormDialog({
    terminal,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    terminal: PosTerminal | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: TerminalPayload) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<TerminalFormState>(() =>
        initialFormState(terminal),
    );

    const canSubmit =
        form.code.trim() !== '' &&
        form.name.trim() !== '' &&
        form.branch_id !== '' &&
        form.warehouse_id !== '' &&
        form.cash_drawer_account_id !== '';

    const set = <K extends keyof TerminalFormState>(
        key: K,
        value: TerminalFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            terminal === null
                                ? 'page.pos_terminals.add_title'
                                : 'page.pos_terminals.edit_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.pos_terminals.description')}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!canSubmit) {
                            return;
                        }
                        onSubmit({
                            code: form.code.trim(),
                            name: form.name.trim(),
                            branch_id: Number(form.branch_id),
                            warehouse_id: Number(form.warehouse_id),
                            cash_drawer_account_id: Number(
                                form.cash_drawer_account_id,
                            ),
                            default_walkin_customer_id: optionalNumber(
                                form.default_walkin_customer_id,
                            ),
                            payment_gateway_config_id: optionalNumber(
                                form.payment_gateway_config_id,
                            ),
                            require_payment_proof: form.require_payment_proof,
                            rounding_step: Number(form.rounding_step || 0),
                            receipt_header: form.receipt_header.trim() || null,
                            receipt_footer: form.receipt_footer.trim() || null,
                            is_active: form.is_active,
                        });
                    }}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-code">
                                {t('page.pos_terminals.code')}
                            </Label>
                            <Input
                                id="pos-terminal-code"
                                value={form.code}
                                maxLength={50}
                                required
                                onChange={(event) =>
                                    set('code', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-name">
                                {t('page.pos_terminals.name')}
                            </Label>
                            <Input
                                id="pos-terminal-name"
                                value={form.name}
                                maxLength={150}
                                required
                                onChange={(event) =>
                                    set('name', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>{t('page.pos_terminals.branch')}</Label>
                            <AsyncSelect<NamedOption>
                                url="/api/branches"
                                label={t('page.pos_terminals.branch')}
                                value={form.branch_id || undefined}
                                initialLabel={
                                    terminal?.branch_name ?? undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_branch',
                                )}
                                onValueChange={(value) => {
                                    set('branch_id', value);
                                    set('warehouse_id', '');
                                }}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>{t('page.pos_terminals.warehouse')}</Label>
                            <AsyncSelect<NamedOption>
                                url={
                                    form.branch_id === ''
                                        ? '/api/warehouses'
                                        : `/api/warehouses?branch_id=${form.branch_id}`
                                }
                                label={t('page.pos_terminals.warehouse')}
                                value={form.warehouse_id || undefined}
                                initialLabel={
                                    terminal?.warehouse_name ?? undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_warehouse',
                                )}
                                onValueChange={(value) =>
                                    set('warehouse_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t('page.pos_terminals.cash_drawer_account')}
                            </Label>
                            <AsyncSelect<AccountOption>
                                url="/api/accounts?postable=1"
                                label={t(
                                    'page.pos_terminals.cash_drawer_account',
                                )}
                                value={form.cash_drawer_account_id || undefined}
                                initialLabel={
                                    terminal?.cash_drawer_account_label ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_account',
                                )}
                                labelFn={(item) =>
                                    `${item.code} — ${item.name}`
                                }
                                onValueChange={(value) =>
                                    set('cash_drawer_account_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t(
                                    'page.pos_terminals.default_walkin_customer',
                                )}
                            </Label>
                            <AsyncSelect<NamedOption>
                                url="/api/customers"
                                label={t(
                                    'page.pos_terminals.default_walkin_customer',
                                )}
                                value={
                                    form.default_walkin_customer_id || undefined
                                }
                                initialLabel={
                                    terminal?.default_walkin_customer_name ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_customer',
                                )}
                                leadingOption={{
                                    value: '',
                                    label: t('page.pos_terminals.optional'),
                                }}
                                onValueChange={(value) =>
                                    set('default_walkin_customer_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label>
                                {t('page.pos_terminals.payment_gateway_config')}
                            </Label>
                            <AsyncSelect<GatewayOption>
                                url="/api/payment-gateway-configs"
                                label={t(
                                    'page.pos_terminals.payment_gateway_config',
                                )}
                                value={
                                    form.payment_gateway_config_id || undefined
                                }
                                initialLabel={
                                    terminal?.payment_gateway_config_label ??
                                    undefined
                                }
                                placeholder={t(
                                    'page.pos_terminals.select_gateway',
                                )}
                                labelFn={(item) => item.display_label}
                                leadingOption={{
                                    value: '',
                                    label: t('page.pos_terminals.optional'),
                                }}
                                onValueChange={(value) =>
                                    set('payment_gateway_config_id', value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-rounding">
                                {t('page.pos_terminals.rounding_step')}
                            </Label>
                            <Input
                                id="pos-terminal-rounding"
                                type="number"
                                min={0}
                                max={1000000}
                                step={1}
                                value={form.rounding_step}
                                onChange={(event) =>
                                    set('rounding_step', event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-header">
                                {t('page.pos_terminals.receipt_header')}
                            </Label>
                            <Textarea
                                id="pos-terminal-header"
                                rows={2}
                                maxLength={1000}
                                value={form.receipt_header}
                                onChange={(event) =>
                                    set('receipt_header', event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="pos-terminal-footer">
                                {t('page.pos_terminals.receipt_footer')}
                            </Label>
                            <Textarea
                                id="pos-terminal-footer"
                                rows={2}
                                maxLength={1000}
                                value={form.receipt_footer}
                                onChange={(event) =>
                                    set('receipt_footer', event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-6">
                        <div className="flex items-center gap-2">
                            <Switch
                                id="pos-terminal-proof"
                                checked={form.require_payment_proof}
                                onCheckedChange={(checked) =>
                                    set('require_payment_proof', checked)
                                }
                            />
                            <Label htmlFor="pos-terminal-proof">
                                {t('page.pos_terminals.require_payment_proof')}
                            </Label>
                        </div>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="pos-terminal-active"
                                checked={form.is_active}
                                onCheckedChange={(checked) =>
                                    set('is_active', checked)
                                }
                            />
                            <Label htmlFor="pos-terminal-active">
                                {t('page.pos_terminals.is_active')}
                            </Label>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('item_dialog.cancel')}
                        </Button>
                        <Button type="submit" disabled={isSaving || !canSubmit}>
                            {t(
                                terminal === null
                                    ? 'page.pos_terminals.submit_create'
                                    : 'page.pos_terminals.submit_edit',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
