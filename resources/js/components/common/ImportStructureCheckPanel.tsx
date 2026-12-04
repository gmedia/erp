import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ScrollArea } from '@/components/ui/scroll-area';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import axios from '@/lib/axios';
import type {
    EmployeeImportStructureIssue,
    EmployeeImportStructureReport,
} from '@/types/employee-import-structure';
import rawAxios from 'axios';
import { FileSearch, Loader2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface ImportStructureCheckPanelProps {
    readonly upload: ChunkedUploadResult | null;
    readonly checkRoute: string;
}

type StructureCheckError =
    | { kind: 'throttled' }
    | { kind: 'validation'; message: string }
    | { kind: 'network' }
    | { kind: 'unexpected' };

const ISSUE_LABEL_KEYS: Record<string, string> = {
    missing_required_column: 'issue_missing_required_column',
    unexpected_column: 'issue_unexpected_column',
    column_order_mismatch: 'issue_column_order_mismatch',
    ragged_row: 'issue_ragged_row',
    row_limit_reached: 'issue_row_limit_reached',
    column_limit_reached: 'issue_column_limit_reached',
    file_too_large: 'issue_file_too_large',
    empty_file: 'issue_empty_file',
    no_data_rows: 'issue_no_data_rows',
    encoding_issue: 'issue_encoding_issue',
    file_unreadable: 'issue_file_unreadable',
};

function validationMessage(data: unknown): string {
    if (!data || typeof data !== 'object') {
        return '';
    }

    const record = data as Record<string, unknown>;
    const errors = record.errors;

    if (errors && typeof errors === 'object') {
        const fileErrors = (errors as Record<string, unknown>).file;

        if (Array.isArray(fileErrors) && typeof fileErrors[0] === 'string') {
            return fileErrors[0];
        }
    }

    return typeof record.message === 'string' ? record.message : '';
}

/**
 * Advisory CSV structure check for the import dialog.
 *
 * The panel is opt-in: only pages that pass a `structureCheck` config to
 * ImportDialog render it. It never disables the import action.
 */
export function ImportStructureCheckPanel({
    upload,
    checkRoute,
}: Readonly<ImportStructureCheckPanelProps>) {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(false);
    const [report, setReport] = useState<EmployeeImportStructureReport | null>(
        null,
    );
    const [error, setError] = useState<StructureCheckError | null>(null);
    const abortRef = useRef<AbortController | null>(null);
    const uploadId = upload?.uploadId ?? null;

    useEffect(() => {
        abortRef.current?.abort();
        abortRef.current = null;
        setLoading(false);
        setReport(null);
        setError(null);
    }, [uploadId]);

    useEffect(() => () => abortRef.current?.abort(), []);

    const runCheck = async () => {
        if (!uploadId) {
            return;
        }

        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;

        setLoading(true);
        setReport(null);
        setError(null);

        try {
            const response = await axios.post(
                checkRoute,
                { upload_id: uploadId },
                { signal: controller.signal },
            );
            setReport(response.data as EmployeeImportStructureReport);
        } catch (caught: unknown) {
            if (rawAxios.isCancel(caught)) {
                return;
            }

            if (rawAxios.isAxiosError(caught)) {
                const status = caught.response?.status;

                if (status === 429) {
                    setError({ kind: 'throttled' });
                } else if (status === 422) {
                    setError({
                        kind: 'validation',
                        message: validationMessage(caught.response?.data),
                    });
                } else if (!caught.response) {
                    setError({ kind: 'network' });
                } else {
                    setError({ kind: 'unexpected' });
                }
            } else {
                setError({ kind: 'unexpected' });
            }
        } finally {
            if (!controller.signal.aborted) {
                setLoading(false);
            }
        }
    };

    return (
        <div className="space-y-3" data-testid="import-structure-check">
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={runCheck}
                    disabled={!uploadId || loading}
                    aria-busy={loading}
                    className="max-md:h-11 max-md:min-w-11"
                    data-testid="import-structure-check-button"
                >
                    {loading ? (
                        <Loader2
                            className="size-4 animate-spin"
                            aria-hidden="true"
                        />
                    ) : (
                        <FileSearch className="size-4" aria-hidden="true" />
                    )}
                    {loading
                        ? t('employee_import_structure.action_loading')
                        : t('employee_import_structure.action')}
                </Button>
                <p className="text-xs text-muted-foreground">
                    {t('employee_import_structure.advisory_note')}
                </p>
            </div>

            <div aria-live="polite" aria-atomic="true">
                {report && <StructureReport report={report} />}
                {error && <StructureError error={error} />}
            </div>
        </div>
    );
}

function StructureError({ error }: Readonly<{ error: StructureCheckError }>) {
    const { t } = useTranslation();

    if (error.kind === 'throttled') {
        return (
            <div data-testid="import-structure-check-error">
                <PageBanner
                    tone="warning"
                    title={t('employee_import_structure.error_title')}
                >
                    {t('employee_import_structure.error_throttled')}
                </PageBanner>
            </div>
        );
    }

    if (error.kind === 'validation') {
        return (
            <div data-testid="import-structure-check-error">
                <PageBanner
                    tone="destructive"
                    title={t('employee_import_structure.error_title')}
                >
                    {t('employee_import_structure.error_validation', {
                        message:
                            error.message ||
                            t('employee_import_structure.error_unexpected'),
                    })}
                </PageBanner>
            </div>
        );
    }

    return (
        <div data-testid="import-structure-check-error">
            <PageBanner
                tone={error.kind === 'network' ? 'warning' : 'destructive'}
                title={t('employee_import_structure.error_title')}
            >
                {error.kind === 'network'
                    ? t('employee_import_structure.error_network')
                    : t('employee_import_structure.error_unexpected')}
            </PageBanner>
        </div>
    );
}

function StructureReport({
    report,
}: Readonly<{ report: EmployeeImportStructureReport }>) {
    const { t } = useTranslation();
    const issues = report.issues ?? [];
    const issueCount = issues.length;

    if (!report.available) {
        return (
            <div data-testid="import-structure-check-result">
                <PageBanner
                    tone="warning"
                    title={t('employee_import_structure.unavailable_title')}
                >
                    {t('employee_import_structure.unavailable_description')}
                </PageBanner>
            </div>
        );
    }

    if (!report.supported) {
        return (
            <div data-testid="import-structure-check-result">
                <PageBanner
                    tone="warning"
                    title={t('employee_import_structure.unsupported_title')}
                >
                    {report.message ||
                        t('employee_import_structure.unsupported_description')}
                </PageBanner>
            </div>
        );
    }

    return (
        <div
            className="space-y-3"
            data-testid="import-structure-check-result"
            data-status={report.ok ? 'ok' : 'warnings'}
        >
            {report.ok ? (
                <PageBanner
                    tone="success"
                    title={t('employee_import_structure.ok_title')}
                >
                    {t('employee_import_structure.ok_description', {
                        rows: String(report.rows?.data_rows ?? 0),
                    })}
                </PageBanner>
            ) : (
                <PageBanner
                    tone="warning"
                    title={t('employee_import_structure.issues_title', {
                        count: String(issueCount),
                    })}
                >
                    {t('employee_import_structure.issues_description')}
                </PageBanner>
            )}

            <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <Metric
                    label={t('employee_import_structure.summary_rows')}
                    value={report.rows?.data_rows ?? 0}
                />
                <Metric
                    label={t('employee_import_structure.summary_columns')}
                    value={report.rows?.max_columns ?? 0}
                />
                <Metric
                    label={t('employee_import_structure.summary_delimiter')}
                    value={report.delimiter || '-'}
                />
                <Metric
                    label={t('employee_import_structure.summary_encoding')}
                    value={report.encoding || '-'}
                />
            </dl>

            {report.header && (
                <div className="space-y-2 rounded-md bg-muted p-3">
                    <p className="text-sm font-medium">
                        {t('employee_import_structure.header_section')}
                    </p>
                    {report.header.missing.length > 0 && (
                        <ColumnBadges
                            label={t(
                                'employee_import_structure.header_missing',
                            )}
                            columns={report.header.missing}
                            variant="destructive-soft"
                        />
                    )}
                    {report.header.unexpected.length > 0 && (
                        <ColumnBadges
                            label={t(
                                'employee_import_structure.header_unexpected',
                            )}
                            columns={report.header.unexpected}
                            variant="warning"
                        />
                    )}
                    <p className="text-xs text-muted-foreground">
                        {report.header.order_matches
                            ? t('employee_import_structure.header_ok')
                            : t(
                                  'employee_import_structure.header_order_mismatch',
                              )}
                    </p>
                </div>
            )}

            {issueCount > 0 && (
                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {t('employee_import_structure.issues_section')}
                    </p>
                    <ScrollArea className="max-h-48 rounded-md bg-muted">
                        <ul className="space-y-2 p-2 pr-3">
                            {issues.map((issue, index) => (
                                <IssueItem
                                    key={`${issue.code}-${issue.row ?? 'x'}-${issue.column ?? 'x'}-${index}`}
                                    issue={issue}
                                />
                            ))}
                        </ul>
                    </ScrollArea>
                </div>
            )}

            {report.limits?.truncated && (
                <p className="text-xs text-warning">
                    {t('employee_import_structure.limits_truncated')}
                </p>
            )}
            {report.limits?.issues_truncated && (
                <p className="text-xs text-muted-foreground">
                    {t('employee_import_structure.limits_issues_truncated', {
                        count: String(report.limits.max_issues),
                    })}
                </p>
            )}
        </div>
    );
}

function IssueItem({
    issue,
}: Readonly<{ issue: EmployeeImportStructureIssue }>) {
    const { t } = useTranslation();
    const labelKey = ISSUE_LABEL_KEYS[issue.code];
    const label = labelKey
        ? t(`employee_import_structure.${labelKey}`)
        : issue.message || t('employee_import_structure.issue_unknown');

    return (
        <li className="space-y-1 text-sm">
            <div className="flex flex-wrap items-center gap-1.5">
                <Badge
                    variant={
                        issue.severity === 'error'
                            ? 'destructive-soft'
                            : 'warning'
                    }
                >
                    {issue.severity === 'error'
                        ? t('employee_import_structure.severity_error')
                        : t('employee_import_structure.severity_warning')}
                </Badge>
                <span className="min-w-0 break-words">{label}</span>
            </div>
            {(issue.row || issue.column) && (
                <p className="text-xs text-muted-foreground">
                    {issue.row
                        ? t('employee_import_structure.issue_row', {
                              row: String(issue.row),
                          })
                        : null}
                    {issue.row && issue.column ? ' · ' : null}
                    {issue.column
                        ? t('employee_import_structure.issue_column', {
                              column: issue.column,
                          })
                        : null}
                </p>
            )}
        </li>
    );
}

function ColumnBadges({
    label,
    columns,
    variant,
}: Readonly<{
    label: string;
    columns: string[];
    variant: 'destructive-soft' | 'warning';
}>) {
    return (
        <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-xs text-muted-foreground">{label}</span>
            {columns.map((column) => (
                <Badge key={column} variant={variant} className="break-all">
                    {column}
                </Badge>
            ))}
        </div>
    );
}

function Metric({
    label,
    value,
}: Readonly<{ label: string; value: string | number }>) {
    return (
        <div className="rounded-md bg-muted px-2.5 py-2">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="text-sm font-medium break-words tabular-nums">
                {value}
            </dd>
        </div>
    );
}
