'use client';

import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import { useState, type ReactNode } from 'react';

export type AnomalyAlertStatus =
    'open' | 'acknowledged' | 'resolved' | 'dismissed';

export type AnomalyAlertSeverity = 'low' | 'medium' | 'high' | 'critical';

export interface AnomalyAlert {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    book_code: string;
    rule_code: string;
    severity: AnomalyAlertSeverity;
    status: AnomalyAlertStatus;
    subject_type: string;
    subject_id: number;
    subject_reference: string | null;
    summary: string;
    evidence_json: Record<string, unknown> | null;
    detected_at: string;
    resolved_by: number | null;
    resolved_at: string | null;
    resolution_note: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface AnomalyResolutionPayload {
    status: 'acknowledged' | 'resolved' | 'dismissed';
    resolution_note: string;
}

type T = (key: string, params?: Record<string, string>) => string;

const RESOLUTION_STATUSES: Array<AnomalyResolutionPayload['status']> = [
    'acknowledged',
    'resolved',
    'dismissed',
];

export function anomalyStatusVariant(status: string): BadgeVariant {
    if (status === 'open') return 'destructive-soft';
    if (status === 'acknowledged') return 'info';
    if (status === 'resolved') return 'success';
    if (status === 'dismissed') return 'neutral';

    return 'neutral';
}

export function anomalySeverityVariant(severity: string): BadgeVariant {
    if (severity === 'critical') return 'destructive-soft';
    if (severity === 'high') return 'warning';
    if (severity === 'medium') return 'info';
    if (severity === 'low') return 'neutral';

    return 'neutral';
}

export function anomalySubjectTypeLabel(t: T, subjectType: string): string {
    const key = `anomaly_alert.subject_type.${subjectType}`;
    const translated = t(key);

    if (translated !== key) {
        return translated;
    }

    const humanized = subjectType
        .replace(/^.*\\/, '')
        .replace(/[_-]+/g, ' ')
        .trim();

    if (humanized === '') {
        return '—';
    }

    const withAcronyms = humanized.replace(/\bap\b/gi, 'AP');

    return withAcronyms.charAt(0).toUpperCase() + withAcronyms.slice(1);
}

function formatEvidenceValue(value: unknown, t: T): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    if (typeof value === 'boolean') {
        return value
            ? t('anomaly_alert.ui.dialog.evidence_yes')
            : t('anomaly_alert.ui.dialog.evidence_no');
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    return String(value);
}

function DetailItem({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 space-y-1 rounded-lg bg-secondary p-3">
            <p className="text-xs text-muted-foreground">{label}</p>
            <div className="min-w-0 text-sm break-words">{children}</div>
        </div>
    );
}

export function AnomalyAlertDetailDialog({
    alert,
    canResolve,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    alert: AnomalyAlert;
    canResolve: boolean;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: AnomalyResolutionPayload) => void;
}>) {
    const { t } = useTranslation();
    const [status, setStatus] = useState<AnomalyResolutionPayload['status']>(
        alert.status === 'open' ? 'acknowledged' : 'resolved',
    );
    const [note, setNote] = useState('');
    const closed = alert.status === 'resolved' || alert.status === 'dismissed';
    const disabled = !canResolve || closed || isSaving;
    const canSubmit = !disabled && note.trim().length >= 3;
    const evidenceEntries = Object.entries(alert.evidence_json ?? {});
    const hasResolution = Boolean(
        alert.resolved_at || alert.resolved_by || alert.resolution_note,
    );

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                closeLabel={t('anomaly_alert.ui.dialog.close')}
                className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                data-testid="anomaly-alert-detail-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('anomaly_alert.ui.dialog.title')}
                    </DialogTitle>
                    <DialogDescription>{alert.summary}</DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <DetailItem label={t('anomaly_alert.ui.dialog.rule')}>
                            <p className="font-medium">
                                {t(`anomaly_alert.rule.${alert.rule_code}`)}
                            </p>
                            <p
                                className="font-mono text-xs text-muted-foreground"
                                data-testid="anomaly-detail-rule-code"
                            >
                                {alert.rule_code}
                            </p>
                        </DetailItem>
                        <DetailItem
                            label={t('anomaly_alert.ui.dialog.severity')}
                        >
                            <Badge
                                variant={anomalySeverityVariant(alert.severity)}
                            >
                                {t(`anomaly_alert.severity.${alert.severity}`)}
                            </Badge>
                        </DetailItem>
                        <DetailItem label={t('anomaly_alert.ui.dialog.status')}>
                            <Badge variant={anomalyStatusVariant(alert.status)}>
                                {t(`anomaly_alert.status.${alert.status}`)}
                            </Badge>
                        </DetailItem>
                        <DetailItem
                            label={t('anomaly_alert.ui.dialog.subject')}
                        >
                            <p className="font-medium">
                                {alert.subject_reference ?? '—'}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {anomalySubjectTypeLabel(t, alert.subject_type)}{' '}
                                #{alert.subject_id}
                            </p>
                        </DetailItem>
                        <DetailItem
                            label={t('anomaly_alert.ui.dialog.detected_at')}
                        >
                            <p className="tabular-nums">
                                {formatDateTime(alert.detected_at, {
                                    fallback: '—',
                                })}
                            </p>
                        </DetailItem>
                        <DetailItem
                            label={t('anomaly_alert.ui.dialog.book_code')}
                        >
                            <p className="font-medium">{alert.book_code}</p>
                        </DetailItem>
                    </div>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('anomaly_alert.ui.dialog.evidence')}
                        </h3>
                        {evidenceEntries.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('anomaly_alert.ui.dialog.evidence_empty')}
                            </p>
                        ) : (
                            <div className="overflow-x-auto rounded-lg bg-secondary">
                                <Table edgeFade={false} className="table-fixed">
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-1/2">
                                                {t(
                                                    'anomaly_alert.ui.dialog.evidence_field',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-1/2 text-right">
                                                {t(
                                                    'anomaly_alert.ui.dialog.evidence_value',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {evidenceEntries.map(([key, value]) => (
                                            <TableRow key={key}>
                                                <TableCell className="font-mono text-xs break-all whitespace-normal">
                                                    {key}
                                                </TableCell>
                                                <TableCell className="text-right break-words whitespace-normal tabular-nums">
                                                    {formatEvidenceValue(
                                                        value,
                                                        t,
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </section>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('anomaly_alert.ui.dialog.audit')}
                        </h3>
                        {hasResolution ? (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <DetailItem
                                    label={t(
                                        'anomaly_alert.ui.dialog.audit_resolved_at',
                                    )}
                                >
                                    <p className="tabular-nums">
                                        {alert.resolved_at
                                            ? formatDateTime(
                                                  alert.resolved_at,
                                                  { fallback: '—' },
                                              )
                                            : '—'}
                                    </p>
                                </DetailItem>
                                <DetailItem
                                    label={t(
                                        'anomaly_alert.ui.dialog.audit_resolved_by',
                                    )}
                                >
                                    <p>
                                        {alert.resolved_by
                                            ? t(
                                                  'anomaly_alert.ui.dialog.user_reference',
                                                  {
                                                      id: String(
                                                          alert.resolved_by,
                                                      ),
                                                  },
                                              )
                                            : '—'}
                                    </p>
                                </DetailItem>
                                <div className="sm:col-span-2">
                                    <DetailItem
                                        label={t(
                                            'anomaly_alert.ui.dialog.audit_note',
                                        )}
                                    >
                                        <p className="whitespace-pre-wrap">
                                            {alert.resolution_note ?? '—'}
                                        </p>
                                    </DetailItem>
                                </div>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {t('anomaly_alert.ui.dialog.audit_empty')}
                            </p>
                        )}
                    </section>

                    <section className="space-y-3">
                        <h3 className="text-sm font-semibold">
                            {t('anomaly_alert.ui.dialog.resolve_title')}
                        </h3>
                        {!canResolve ? (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'anomaly_alert.ui.dialog.resolve_no_permission',
                                )}
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {closed ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'anomaly_alert.ui.dialog.closed_hint',
                                        )}
                                    </p>
                                ) : null}
                                <div className="space-y-1.5">
                                    <Label htmlFor="anomaly-resolution-status">
                                        {t(
                                            'anomaly_alert.ui.dialog.resolve_status',
                                        )}
                                    </Label>
                                    <Select
                                        value={status}
                                        onValueChange={(value) =>
                                            setStatus(
                                                value as AnomalyResolutionPayload['status'],
                                            )
                                        }
                                        disabled={disabled}
                                    >
                                        <SelectTrigger
                                            id="anomaly-resolution-status"
                                            aria-label={t(
                                                'anomaly_alert.ui.dialog.resolve_status',
                                            )}
                                            data-testid="anomaly-resolution-status"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {RESOLUTION_STATUSES.map(
                                                (option) => (
                                                    <SelectItem
                                                        key={option}
                                                        value={option}
                                                    >
                                                        {t(
                                                            `anomaly_alert.status.${option}`,
                                                        )}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="anomaly-resolution-note">
                                        {t(
                                            'anomaly_alert.ui.dialog.resolve_note',
                                        )}
                                    </Label>
                                    <Textarea
                                        id="anomaly-resolution-note"
                                        data-testid="anomaly-resolution-note"
                                        value={note}
                                        onChange={(event) =>
                                            setNote(event.target.value)
                                        }
                                        placeholder={t(
                                            'anomaly_alert.ui.dialog.resolve_note_placeholder',
                                        )}
                                        disabled={disabled}
                                        maxLength={500}
                                        rows={3}
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        {t(
                                            'anomaly_alert.ui.dialog.resolve_note_hint',
                                        )}
                                    </p>
                                </div>
                            </div>
                        )}
                    </section>
                </div>

                <DialogFooter>
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('anomaly_alert.ui.dialog.close')}
                    </Button>
                    <Button
                        onClick={() =>
                            onSubmit({
                                status,
                                resolution_note: note.trim(),
                            })
                        }
                        disabled={!canSubmit}
                        data-testid="anomaly-resolve-submit"
                    >
                        {t(
                            isSaving
                                ? 'anomaly_alert.ui.dialog.submitting'
                                : 'anomaly_alert.ui.dialog.submit',
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
