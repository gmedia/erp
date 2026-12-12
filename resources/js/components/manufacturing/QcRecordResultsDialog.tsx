'use client';

import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    QcInspection,
    QcInspectionPlan,
    QcInspectionResult,
} from '@/types/manufacturing-advanced';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';

import {
    ManufacturingField,
    ManufacturingFormDialog,
    ManufacturingSection,
} from './manufacturing-ui';

type ChecklistEntry = {
    result: 'pass' | 'fail' | 'na';
    notes: string;
};

const NEXT_STATUSES: Record<string, string[]> = {
    draft: ['in_progress', 'passed', 'failed', 'conditional'],
    in_progress: ['passed', 'failed', 'conditional'],
};

function existingChecklist(
    inspection: QcInspection,
): Record<string, ChecklistEntry> {
    return Object.fromEntries(
        (inspection.results ?? []).map((result) => [
            result.label,
            {
                result: result.result,
                notes: result.notes ?? '',
            },
        ]),
    );
}

export function QcRecordResultsDialog({
    inspection,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    inspection: QcInspection;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const allowedStatuses = NEXT_STATUSES[inspection.status] ?? [];
    const [status, setStatus] = useState(
        allowedStatuses[0] ?? inspection.status,
    );
    const [inspectedQty, setInspectedQty] = useState(inspection.inspected_qty);
    const [passedQty, setPassedQty] = useState(inspection.passed_qty);
    const [failedQty, setFailedQty] = useState(inspection.failed_qty);
    const [notes, setNotes] = useState(inspection.notes ?? '');
    const [rawResults, setRawResults] = useState(
        JSON.stringify(inspection.results ?? [], null, 2),
    );
    const [resultsError, setResultsError] = useState(false);

    const planQuery = useQuery({
        queryKey: [
            'qc-inspection-plan-detail',
            inspection.plan?.ulid ?? 'none',
        ],
        queryFn: async () => {
            const { data } = await axios.get<{ data: QcInspectionPlan }>(
                `/api/qc-inspection-plans/${inspection.plan?.ulid}`,
            );

            return data.data;
        },
        enabled: inspection.plan !== null,
    });

    const criteria = useMemo(
        () =>
            (planQuery.data?.criteria ?? [])
                .map((criterion) => criterion.label)
                .filter((label) => label.trim() !== ''),
        [planQuery.data],
    );

    const existingResults = useMemo(
        () => existingChecklist(inspection),
        [inspection],
    );

    const [checklist, setChecklist] = useState<Record<string, ChecklistEntry>>(
        {},
    );

    const entryFor = (label: string): ChecklistEntry =>
        checklist[label] ??
        existingResults[label] ?? {
            result: 'pass',
            notes: '',
        };

    const planLoading = inspection.plan !== null && planQuery.isLoading;
    const quantitiesValid =
        Number(passedQty) + Number(failedQty) <= Number(inspectedQty);

    const canSubmit =
        allowedStatuses.length > 0 &&
        status !== '' &&
        quantitiesValid &&
        !planLoading &&
        (criteria.length === 0 ? !resultsError : true);

    const buildResults = (): QcInspectionResult[] | null => {
        if (criteria.length === 0) {
            try {
                const parsed = JSON.parse(rawResults) as unknown;

                return Array.isArray(parsed)
                    ? (parsed as QcInspectionResult[])
                    : null;
            } catch {
                return null;
            }
        }

        return criteria.map((label) => ({
            label,
            result: entryFor(label).result,
            notes: entryFor(label).notes.trim() || null,
        }));
    };

    const handleSubmit = () => {
        const results = buildResults();

        if (results === null) {
            setResultsError(true);

            return;
        }

        setResultsError(false);
        onSubmit({
            status,
            inspected_qty: inspectedQty.trim() || '0',
            passed_qty: passedQty.trim() || '0',
            failed_qty: failedQty.trim() || '0',
            results,
            notes: notes.trim() === '' ? null : notes,
        });
    };

    return (
        <ManufacturingFormDialog
            title={t('page.qc_inspections.record_title')}
            description={t('page.qc_inspections.record_description', {
                number: inspection.inspection_number,
            })}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="lg"
        >
            {allowedStatuses.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('page.qc_inspections.terminal_status')}
                </p>
            ) : (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <ManufacturingField
                            label={t('page.qc_inspections.status')}
                            htmlFor="qc-record-status"
                        >
                            <Select
                                value={status}
                                onValueChange={(value) => setStatus(value)}
                            >
                                <SelectTrigger id="qc-record-status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {allowedStatuses.map((allowed) => (
                                        <SelectItem
                                            key={allowed}
                                            value={allowed}
                                        >
                                            {t(
                                                `page.qc_inspections.status_${allowed}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </ManufacturingField>
                        <ManufacturingField
                            label={t('page.qc_inspections.inspected_qty')}
                            htmlFor="qc-record-inspected-qty"
                        >
                            <Input
                                id="qc-record-inspected-qty"
                                inputMode="decimal"
                                value={inspectedQty}
                                onChange={(event) =>
                                    setInspectedQty(event.target.value)
                                }
                            />
                        </ManufacturingField>
                        <ManufacturingField
                            label={t('page.qc_inspections.passed_qty')}
                            htmlFor="qc-record-passed-qty"
                        >
                            <Input
                                id="qc-record-passed-qty"
                                inputMode="decimal"
                                value={passedQty}
                                onChange={(event) =>
                                    setPassedQty(event.target.value)
                                }
                            />
                        </ManufacturingField>
                        <ManufacturingField
                            label={t('page.qc_inspections.failed_qty')}
                            htmlFor="qc-record-failed-qty"
                        >
                            <Input
                                id="qc-record-failed-qty"
                                inputMode="decimal"
                                value={failedQty}
                                onChange={(event) =>
                                    setFailedQty(event.target.value)
                                }
                            />
                        </ManufacturingField>
                    </div>

                    {!quantitiesValid ? (
                        <p className="text-sm text-destructive-foreground">
                            {t('page.qc_inspections.quantity_invariant')}
                        </p>
                    ) : null}

                    {criteria.length > 0 ? (
                        <ManufacturingSection
                            title={t('page.qc_inspections.checklist')}
                            description={t(
                                'page.qc_inspections.checklist_hint',
                            )}
                        >
                            <div className="space-y-2">
                                {criteria.map((label) => {
                                    const entry = entryFor(label);

                                    return (
                                        <div
                                            key={label}
                                            className="grid gap-2 rounded-md border p-2 sm:grid-cols-12"
                                        >
                                            <div className="self-center text-sm sm:col-span-4">
                                                {label}
                                            </div>
                                            <div className="sm:col-span-3">
                                                <Select
                                                    value={entry.result}
                                                    onValueChange={(value) =>
                                                        setChecklist(
                                                            (previous) => ({
                                                                ...previous,
                                                                [label]: {
                                                                    ...entry,
                                                                    result: value as ChecklistEntry['result'],
                                                                },
                                                            }),
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger
                                                        aria-label={label}
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="pass">
                                                            {t(
                                                                'page.qc_inspections.result_pass',
                                                            )}
                                                        </SelectItem>
                                                        <SelectItem value="fail">
                                                            {t(
                                                                'page.qc_inspections.result_fail',
                                                            )}
                                                        </SelectItem>
                                                        <SelectItem value="na">
                                                            {t(
                                                                'page.qc_inspections.result_na',
                                                            )}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="sm:col-span-5">
                                                <Input
                                                    aria-label={t(
                                                        'page.qc_inspections.criterion_notes',
                                                    )}
                                                    placeholder={t(
                                                        'page.qc_inspections.criterion_notes',
                                                    )}
                                                    value={entry.notes}
                                                    onChange={(event) =>
                                                        setChecklist(
                                                            (previous) => ({
                                                                ...previous,
                                                                [label]: {
                                                                    ...entry,
                                                                    notes: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            }),
                                                        )
                                                    }
                                                />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </ManufacturingSection>
                    ) : (
                        <ManufacturingField
                            label={t('page.qc_inspections.results_json')}
                            htmlFor="qc-record-results"
                        >
                            <Textarea
                                id="qc-record-results"
                                value={rawResults}
                                onChange={(event) => {
                                    setRawResults(event.target.value);
                                    try {
                                        const parsed = JSON.parse(
                                            event.target.value,
                                        ) as unknown;
                                        setResultsError(!Array.isArray(parsed));
                                    } catch {
                                        setResultsError(true);
                                    }
                                }}
                                rows={6}
                                className="font-mono text-xs"
                            />
                            {resultsError ? (
                                <p className="text-xs text-destructive-foreground">
                                    {t(
                                        'page.qc_inspections.results_json_invalid',
                                    )}
                                </p>
                            ) : null}
                        </ManufacturingField>
                    )}

                    <ManufacturingField
                        label={t('page.qc_inspections.notes')}
                        htmlFor="qc-record-notes"
                    >
                        <Textarea
                            id="qc-record-notes"
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                            rows={2}
                            maxLength={2000}
                        />
                    </ManufacturingField>
                </>
            )}
        </ManufacturingFormDialog>
    );
}
