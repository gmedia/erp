'use client';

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
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

// prettier-ignore
export type BpaConditionLeaf = { field: string; operator: string; value?: unknown };
// prettier-ignore
export type BpaConditionNode = BpaConditionLeaf | { all: BpaConditionNode[] } | { any: BpaConditionNode[] };
// prettier-ignore
export type BpaActionParamKey = 'title' | 'message' | 'subject' | 'note' | 'webhook_endpoint_ulid';
// prettier-ignore
export type BpaActionConfig = { type: string; title?: string; message?: string; subject?: string; note?: string; webhook_endpoint_ulid?: string };
// prettier-ignore
export type BpaRule = { id: number; ulid: string; company_id: number; branch_id: number | null; branch?: { id: number; name: string } | null; name: string; description: string | null; event_name: string; conditions_json: BpaConditionNode; actions_json: BpaActionConfig[]; priority: number; is_active: boolean; executions_count?: number; created_at: string | null; updated_at: string | null };
// prettier-ignore
export type BpaCatalogEvent = { event_name: string; name: string; fields: string[] };
// prettier-ignore
export type BpaCatalog = { events: BpaCatalogEvent[]; operators: string[]; actions: string[]; limits: { max_condition_depth: number; max_condition_predicates: number; max_active_rules_per_event: number; max_recipients: number; max_actions: number } };
// prettier-ignore
export type BpaRulePayload = { name: string; description: string | null; event_name: string; conditions_json: BpaConditionNode; actions_json: BpaActionConfig[]; priority: number; is_active: boolean; branch_id: number | null };
// prettier-ignore
export type BpaExecution = { id: number; ulid: string; event_name: string; event_idempotency_key: string; subject_type: string | null; subject_ulid: string | null; status: string; actions_summary_json: unknown; error_message: string | null; executed_at: string | null; created_at: string | null };

// prettier-ignore
export const BPA_ACTION_FIELDS: Record<string, Array<{ key: BpaActionParamKey; labelKey: string }>> = {
    send_in_app_notification: [{ key: 'title', labelKey: 'dialog.action.title' }, { key: 'message', labelKey: 'dialog.action.message' }],
    send_email_notification: [{ key: 'subject', labelKey: 'dialog.action.subject' }, { key: 'message', labelKey: 'dialog.action.message' }],
    dispatch_webhook: [{ key: 'webhook_endpoint_ulid', labelKey: 'dialog.action.webhook_ulid' }],
    create_follow_up_note: [{ key: 'note', labelKey: 'dialog.action.note' }],
};

const UNARY_OPERATORS = new Set(['is_empty', 'not_empty']);
const NUMERIC_OPERATORS = new Set(['gt', 'gte', 'lt', 'lte']);

export type BpaTranslate = (
    key: string,
    params?: Record<string, string>,
) => string;
export const bpaText = (
    t: BpaTranslate,
    key: string,
    params?: Record<string, string>,
) => t(`bpa_rules.ui.${key}`, params);

// prettier-ignore
function flattenLeaves(node: BpaConditionNode): BpaConditionLeaf[] {
    if ('all' in node) return node.all.flatMap(flattenLeaves);
    if ('any' in node) return node.any.flatMap(flattenLeaves);
    return [node];
}

// prettier-ignore
function rawValue(value: unknown): string {
    if (Array.isArray(value)) return value.map((item) => String(item)).join(', ');
    return value === undefined || value === null ? '' : String(value);
}

// prettier-ignore
function parseValue(operator: string, raw: string): unknown {
    if (UNARY_OPERATORS.has(operator)) return undefined;
    if (operator === 'in' || operator === 'not_in') return raw.split(',').map((item) => item.trim()).filter((item) => item !== '');
    if (NUMERIC_OPERATORS.has(operator)) {
        const numeric = Number(raw);
        return raw.trim() !== '' && Number.isFinite(numeric) ? numeric : raw;
    }
    return raw;
}

// prettier-ignore
type ConditionRow = { field: string; operator: string; value: string };

// prettier-ignore
interface BpaRuleDialogProps { entity: BpaRule | null; catalog: BpaCatalog; isSaving: boolean; onClose: () => void; onSubmit: (payload: BpaRulePayload) => void; }

// prettier-ignore
function BpaRuleDialog({ entity, catalog, isSaving, onClose, onSubmit }: Readonly<BpaRuleDialogProps>) {
    const { t } = useTranslation();
    const ui = (key: string, params?: Record<string, string>) => bpaText(t, key, params);
    const root = entity?.conditions_json;
    const initialMode: 'all' | 'any' = root && 'any' in root ? 'any' : 'all';
    const initialEvent = entity?.event_name ?? catalog.events[0]?.event_name ?? '';
    const initialFields = catalog.events.find((event) => event.event_name === initialEvent)?.fields ?? [];
    const initialLeaves = root ? flattenLeaves(root) : [];
    const [name, setName] = useState(entity?.name ?? '');
    const [description, setDescription] = useState(entity?.description ?? '');
    const [eventName, setEventName] = useState(initialEvent);
    const [priority, setPriority] = useState(String(entity?.priority ?? 100));
    const [isActive, setIsActive] = useState(entity?.is_active ?? true);
    const [branch, setBranch] = useState(entity?.branch_id ? String(entity.branch_id) : 'all');
    const [mode, setMode] = useState<'all' | 'any'>(initialMode);
    const [rows, setRows] = useState<ConditionRow[]>(() => initialLeaves.length > 0
        ? initialLeaves.map((leaf) => ({ field: leaf.field, operator: leaf.operator, value: rawValue(leaf.value) }))
        : [{ field: initialFields[0] ?? '', operator: catalog.operators[0] ?? 'eq', value: '' }]);
    const [actionRows, setActionRows] = useState<BpaActionConfig[]>(() => entity?.actions_json?.length
        ? entity.actions_json.map((action) => ({ ...action }))
        : [{ type: catalog.actions[0] ?? 'send_in_app_notification' }]);
    const eventFields = catalog.events.find((event) => event.event_name === eventName)?.fields ?? [];
    const changeEvent = (next: string) => {
        setEventName(next);
        const fields = catalog.events.find((event) => event.event_name === next)?.fields ?? [];
        setRows((current) => current.map((row) => (fields.includes(row.field) ? row : { ...row, field: fields[0] ?? '' })));
    };
    const updateRow = (index: number, patch: Partial<ConditionRow>) => setRows((current) => current.map((row, i) => (i === index ? { ...row, ...patch } : row)));
    const updateAction = (index: number, next: BpaActionConfig) => setActionRows((current) => current.map((action, i) => (i === index ? next : action)));
    const valuePlaceholder = (operator: string) => operator === 'in' || operator === 'not_in' ? ui('dialog.value_list_placeholder') : ui('dialog.value_placeholder');
    const canSubmit = name.trim() !== '' && eventName !== '' && rows.length > 0 && actionRows.length > 0;
    const submit = () => {
        const leaves = rows.map((row) => {
            const leaf: BpaConditionLeaf = { field: row.field, operator: row.operator };
            if (!UNARY_OPERATORS.has(row.operator)) leaf.value = parseValue(row.operator, row.value);
            return leaf;
        });
        const conditions: BpaConditionNode = mode === 'all' ? { all: leaves } : { any: leaves };
        const actions = actionRows.map((action) => {
            const result: BpaActionConfig = { type: action.type };
            for (const field of BPA_ACTION_FIELDS[action.type] ?? []) {
                const value = String(action[field.key] ?? '').trim();
                if (value !== '') result[field.key] = value;
            }
            return result;
        });
        onSubmit({ name: name.trim(), description: description.trim() === '' ? null : description.trim(), event_name: eventName, conditions_json: conditions, actions_json: actions, priority: Number(priority) || 0, is_active: isActive, branch_id: branch === 'all' ? null : Number(branch) });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent mobileFullscreen className="max-h-[90vh] overflow-y-auto sm:max-w-2xl" data-testid="bpa-rule-dialog">
                <DialogHeader>
                    <DialogTitle>{ui(entity ? 'dialog.title.edit' : 'dialog.title.create')}</DialogTitle>
                    <DialogDescription>{ui('dialog.description')}</DialogDescription>
                </DialogHeader>
                <div className="space-y-4">
                    <div className="grid gap-3 md:grid-cols-2">
                        <div className="space-y-1.5"><Label htmlFor="bpa-rule-name">{ui('dialog.name')}</Label><Input id="bpa-rule-name" value={name} maxLength={160} onChange={(event) => setName(event.target.value)} /></div>
                        <div className="space-y-1.5"><Label htmlFor="bpa-rule-priority">{ui('dialog.priority')}</Label><Input id="bpa-rule-priority" type="number" min={0} max={1000} value={priority} className="tabular-nums" onChange={(event) => setPriority(event.target.value)} /></div>
                        <div className="space-y-1.5 md:col-span-2"><Label htmlFor="bpa-rule-description">{ui('dialog.description_field')}</Label><Textarea id="bpa-rule-description" value={description} rows={2} maxLength={500} onChange={(event) => setDescription(event.target.value)} /></div>
                        <div className="space-y-1.5"><Label htmlFor="bpa-rule-event">{ui('dialog.event')}</Label>
                            <Select value={eventName || undefined} onValueChange={changeEvent}>
                                <SelectTrigger id="bpa-rule-event"><SelectValue placeholder={ui('dialog.event_placeholder')} /></SelectTrigger>
                                <SelectContent>{catalog.events.map((event) => <SelectItem key={event.event_name} value={event.event_name}>{event.event_name}</SelectItem>)}</SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1.5"><Label htmlFor="bpa-rule-branch">{ui('dialog.branch')}</Label>
                            <AsyncSelect<{ id: number; name: string }> value={branch} onValueChange={setBranch} url="/api/branches" label={ui('dialog.branch')} placeholder={ui('dialog.branch_placeholder')} leadingOption={{ value: 'all', label: ui('dialog.branch_all') }} initialLabel={entity?.branch?.name} />
                        </div>
                        <div className="flex items-center justify-between gap-3 rounded-md bg-secondary px-3 py-2 md:col-span-2"><Label htmlFor="bpa-rule-active">{ui('dialog.active')}</Label><Switch id="bpa-rule-active" checked={isActive} onCheckedChange={setIsActive} /></div>
                    </div>
                    <section className="space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h3 className="text-base font-semibold">{ui('dialog.conditions')}</h3>
                            <Select value={mode} onValueChange={(value) => setMode(value === 'any' ? 'any' : 'all')}>
                                <SelectTrigger className="w-auto min-w-52" aria-label={ui('dialog.conditions')}><SelectValue /></SelectTrigger>
                                <SelectContent><SelectItem value="all">{ui('dialog.condition_mode.all')}</SelectItem><SelectItem value="any">{ui('dialog.condition_mode.any')}</SelectItem></SelectContent>
                            </Select>
                        </div>
                        {rows.map((row, index) => (
                            <div key={index} className="grid gap-2 md:grid-cols-[1fr_1fr_1.2fr_auto]">
                                <Select value={row.field || undefined} onValueChange={(value) => updateRow(index, { field: value })}>
                                    <SelectTrigger aria-label={ui('dialog.field')}><SelectValue /></SelectTrigger>
                                    <SelectContent>{(eventFields.length > 0 ? eventFields : [row.field]).filter(Boolean).map((field) => <SelectItem key={field} value={field}>{field}</SelectItem>)}</SelectContent>
                                </Select>
                                <Select value={row.operator} onValueChange={(value) => updateRow(index, { operator: value, value: UNARY_OPERATORS.has(value) ? '' : row.value })}>
                                    <SelectTrigger aria-label={ui('dialog.operator')}><SelectValue /></SelectTrigger>
                                    <SelectContent>{catalog.operators.map((operator) => <SelectItem key={operator} value={operator}>{ui(`operator.${operator}`)}</SelectItem>)}</SelectContent>
                                </Select>
                                <Input aria-label={ui('dialog.value')} value={row.value} disabled={UNARY_OPERATORS.has(row.operator)} placeholder={valuePlaceholder(row.operator)} onChange={(event) => updateRow(index, { value: event.target.value })} />
                                <Button type="button" variant="ghost" size="icon" aria-label={ui('dialog.remove')} disabled={rows.length === 1} onClick={() => setRows((current) => current.filter((_, i) => i !== index))}><Trash2 className="size-4" /></Button>
                            </div>
                        ))}
                        <Button type="button" variant="secondary" size="sm" onClick={() => setRows((current) => [...current, { field: eventFields[0] ?? '', operator: catalog.operators[0] ?? 'eq', value: '' }])}><Plus className="size-3.5" />{ui('dialog.add_condition')}</Button>
                    </section>
                    <section className="space-y-2">
                        <h3 className="text-base font-semibold">{ui('dialog.actions')}</h3>
                        {actionRows.map((action, index) => (
                            <div key={index} className="space-y-2 rounded-lg bg-card p-3">
                                <div className="flex items-center gap-2">
                                    <Select value={action.type} onValueChange={(value) => updateAction(index, { type: value })}>
                                        <SelectTrigger aria-label={ui('dialog.action_type')}><SelectValue /></SelectTrigger>
                                        <SelectContent>{catalog.actions.map((type) => <SelectItem key={type} value={type}>{ui(`action_type.${type}`)}</SelectItem>)}</SelectContent>
                                    </Select>
                                    <Button type="button" variant="ghost" size="icon" aria-label={ui('dialog.remove')} disabled={actionRows.length === 1} onClick={() => setActionRows((current) => current.filter((_, i) => i !== index))}><Trash2 className="size-4" /></Button>
                                </div>
                                <div className="grid gap-3 md:grid-cols-2">
                                    {(BPA_ACTION_FIELDS[action.type] ?? []).map((field) => (
                                        <div key={field.key} className="space-y-1.5">
                                            <Label htmlFor={`bpa-action-${index}-${field.key}`}>{ui(field.labelKey)}</Label>
                                            <Input id={`bpa-action-${index}-${field.key}`} value={String(action[field.key] ?? '')} placeholder={field.key === 'webhook_endpoint_ulid' ? ui('dialog.action.webhook_placeholder') : undefined} onChange={(event) => updateAction(index, { ...action, [field.key]: event.target.value })} />
                                        </div>
                                    ))}
                                </div>
                            </div>
                        ))}
                        <Button type="button" variant="secondary" size="sm" disabled={actionRows.length >= (catalog.limits.max_actions ?? 10)} onClick={() => setActionRows((current) => [...current, { type: catalog.actions[0] ?? 'send_in_app_notification' }])}><Plus className="size-3.5" />{ui('dialog.add_action')}</Button>
                    </section>
                </div>
                <DialogFooter>
                    <Button type="button" variant="secondary" onClick={onClose} disabled={isSaving}>{ui('dialog.cancel')}</Button>
                    <Button type="button" onClick={submit} disabled={!canSubmit || isSaving} data-testid="bpa-rule-save">{ui(isSaving ? 'dialog.saving' : 'dialog.save')}</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export { BpaRuleDialog };
