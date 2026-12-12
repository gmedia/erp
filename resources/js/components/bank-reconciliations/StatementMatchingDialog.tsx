import { FORMAT_LOCALE } from '@/utils/formatters';
import { memo, useCallback, useEffect, useState } from 'react';

import { BankReconciliationRulesDialog } from '@/components/bank-reconciliations/BankReconciliationRulesDialog';
import { ImportStatementChunkDialog } from '@/components/bank-reconciliations/ImportStatementChunkDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ScrollArea } from '@/components/ui/scroll-area';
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
import { useTranslation } from '@/contexts/i18n-context';
import { useDebounce } from '@/hooks/useDebounce';
import axios from '@/lib/axios';
import type {
    BankReconciliation,
    BankStatementLine,
    BankStatementLineListMeta,
    BankStatementLineMatchStatus,
    UnmatchedJournalLine,
} from '@/types/bank-reconciliation';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import {
    CheckCircle2,
    Link2,
    Link2Off,
    ListChecks,
    Loader2,
    Search,
    Settings2,
    Sparkles,
    X,
} from 'lucide-react';
import { toast } from 'sonner';

interface StatementMatchingDialogProps {
    bankReconciliation: BankReconciliation;
    open: boolean;
    onClose: () => void;
}

interface StatementLinesResponse {
    data: BankStatementLine[];
    meta: BankStatementLineListMeta;
}

interface AutoMatchResponse {
    matched: number;
    proposed: number;
    unmatched: number;
    used_fallback: boolean;
    statement_lines: {
        matched: number;
        proposed: number;
        unmatched: number;
        used_fallback: boolean;
    };
}

const currencyOpts = { locale: FORMAT_LOCALE } as const;

const statusBadgeClass: Record<BankStatementLineMatchStatus, string> = {
    unmatched: '',
    proposed: 'bg-warning-soft text-warning hover:bg-warning-soft',
    matched: 'bg-success-soft text-success hover:bg-success-soft',
    ignored: '',
};

export const StatementMatchingDialog = memo<StatementMatchingDialogProps>(
    function StatementMatchingDialog({ bankReconciliation, open, onClose }) {
        const { t } = useTranslation();
        const queryClient = useQueryClient();
        const [lines, setLines] = useState<BankStatementLine[]>([]);
        const [meta, setMeta] = useState<BankStatementLineListMeta | null>(
            null,
        );
        const [statusFilter, setStatusFilter] = useState<string>('all');
        const [loading, setLoading] = useState(false);
        const [autoMatchLoading, setAutoMatchLoading] = useState(false);
        const [rulesOpen, setRulesOpen] = useState(false);
        const [matchingLine, setMatchingLine] =
            useState<BankStatementLine | null>(null);
        const [jeSearch, setJeSearch] = useState('');
        const debouncedSearch = useDebounce(jeSearch, 300);
        const [jeLines, setJeLines] = useState<UnmatchedJournalLine[]>([]);
        const [jeLoading, setJeLoading] = useState(false);
        const [actingLineId, setActingLineId] = useState<number | null>(null);

        const fetchLines = useCallback(async () => {
            setLoading(true);
            try {
                const response = await axios.get<StatementLinesResponse>(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/statement-lines`,
                    {
                        params: {
                            per_page: 100,
                            ...(statusFilter === 'all'
                                ? {}
                                : { match_status: statusFilter }),
                        },
                    },
                );
                setLines(response.data.data);
                setMeta(response.data.meta);
            } catch {
                toast.error(t('bank_reconciliation.statement_lines_failed'));
            } finally {
                setLoading(false);
            }
        }, [bankReconciliation.ulid, statusFilter, t]);

        useEffect(() => {
            if (open) {
                void fetchLines();
            }
        }, [open, fetchLines]);

        useEffect(() => {
            if (!matchingLine) return;

            let cancelled = false;
            setJeLoading(true);

            axios
                .get<{ data: UnmatchedJournalLine[] }>(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/unmatched-journal-lines`,
                    {
                        params: {
                            ...(debouncedSearch
                                ? { search: debouncedSearch }
                                : {}),
                        },
                    },
                )
                .then((response) => {
                    if (!cancelled) setJeLines(response.data.data);
                })
                .catch(() => {
                    if (!cancelled) {
                        toast.error(
                            t('bank_reconciliation.journal_lines_failed'),
                        );
                    }
                })
                .finally(() => {
                    if (!cancelled) setJeLoading(false);
                });

            return () => {
                cancelled = true;
            };
        }, [matchingLine, debouncedSearch, bankReconciliation.ulid, t]);

        const invalidate = async () => {
            await queryClient.invalidateQueries({
                queryKey: ['bank-reconciliation-statement-lines'],
            });
            await queryClient.invalidateQueries({
                queryKey: ['bank-reconciliations'],
            });
        };

        const handleAutoMatch = async () => {
            setAutoMatchLoading(true);
            try {
                const response = await axios.post<AutoMatchResponse>(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/auto-match`,
                );
                const summary = response.data.statement_lines;
                toast.success(t('bank_reconciliation.auto_match_complete'), {
                    description: t('bank_reconciliation.auto_match_summary', {
                        matched: String(summary.matched),
                        proposed: String(summary.proposed),
                        unmatched: String(summary.unmatched),
                    }),
                });
                await fetchLines();
                await invalidate();
            } catch {
                toast.error(t('bank_reconciliation.auto_match_failed'));
            } finally {
                setAutoMatchLoading(false);
            }
        };

        const confirmLine = async (line: BankStatementLine) => {
            setActingLineId(line.id);
            try {
                await axios.post(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/statement-lines/${line.ulid}/confirm-match`,
                );
                toast.success(t('bank_reconciliation.match_confirmed'));
                await fetchLines();
                await invalidate();
            } catch {
                toast.error(t('bank_reconciliation.match_confirm_failed'));
            } finally {
                setActingLineId(null);
            }
        };

        const unmatchLine = async (line: BankStatementLine) => {
            setActingLineId(line.id);
            try {
                await axios.post(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/statement-lines/${line.ulid}/unmatch`,
                );
                toast.success(t('bank_reconciliation.match_released'));
                await fetchLines();
                await invalidate();
            } catch {
                toast.error(t('bank_reconciliation.match_release_failed'));
            } finally {
                setActingLineId(null);
            }
        };

        const confirmManualMatch = async (journalLineId: number) => {
            if (!matchingLine) return;

            setActingLineId(matchingLine.id);
            try {
                await axios.post(
                    `/api/bank-reconciliations/${bankReconciliation.ulid}/statement-lines/${matchingLine.ulid}/confirm-match`,
                    { journal_entry_line_id: journalLineId },
                );
                toast.success(t('bank_reconciliation.match_confirmed'));
                setMatchingLine(null);
                await fetchLines();
                await invalidate();
            } catch {
                toast.error(t('bank_reconciliation.match_confirm_failed'));
            } finally {
                setActingLineId(null);
            }
        };

        return (
            <>
                <Dialog
                    open={open}
                    onOpenChange={(value) => !value && onClose()}
                >
                    <DialogContent
                        mobileFullscreen
                        className="flex max-h-[90vh] flex-col max-sm:max-h-dvh sm:max-w-6xl"
                    >
                        <DialogHeader className="shrink-0">
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div>
                                    <DialogTitle className="flex items-center gap-2">
                                        <ListChecks className="size-5" />
                                        {t(
                                            'bank_reconciliation.statement_lines',
                                        )}
                                    </DialogTitle>
                                    <DialogDescription>
                                        {t(
                                            'bank_reconciliation.statement_lines_description',
                                        )}
                                    </DialogDescription>
                                </div>
                                <div className="flex shrink-0 flex-wrap items-center gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setRulesOpen(true)}
                                    >
                                        <Settings2 className="mr-2 size-4" />
                                        {t(
                                            'bank_reconciliation.matching_rules',
                                        )}
                                    </Button>
                                    <ImportStatementChunkDialog
                                        bankReconciliationUlid={
                                            bankReconciliation.ulid
                                        }
                                        onImported={() => void fetchLines()}
                                    />
                                    <Button
                                        size="sm"
                                        onClick={handleAutoMatch}
                                        disabled={autoMatchLoading}
                                    >
                                        {autoMatchLoading ? (
                                            <Loader2 className="mr-2 size-4 animate-spin" />
                                        ) : (
                                            <Sparkles className="mr-2 size-4" />
                                        )}
                                        {t('bank_reconciliation.auto_match')}
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={onClose}
                                    >
                                        <X className="size-4" />
                                    </Button>
                                </div>
                            </div>

                            <div className="mt-3 flex flex-wrap items-center gap-3 text-sm">
                                <Select
                                    value={statusFilter}
                                    onValueChange={setStatusFilter}
                                >
                                    <SelectTrigger className="h-8 w-[170px]">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            {t(
                                                'bank_reconciliation.all_statuses',
                                            )}
                                        </SelectItem>
                                        <SelectItem value="unmatched">
                                            {t('bank_reconciliation.unmatched')}
                                        </SelectItem>
                                        <SelectItem value="proposed">
                                            {t('bank_reconciliation.proposed')}
                                        </SelectItem>
                                        <SelectItem value="matched">
                                            {t('bank_reconciliation.matched')}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                {meta && (
                                    <div className="flex flex-wrap items-center gap-3 text-muted-foreground">
                                        <span>
                                            {t('bank_reconciliation.total')}:{' '}
                                            <strong className="text-foreground">
                                                {meta.total}
                                            </strong>
                                        </span>
                                        <span className="text-warning">
                                            {t('bank_reconciliation.proposed')}:{' '}
                                            {meta.status_counts.proposed}
                                        </span>
                                        <span className="text-success">
                                            {t('bank_reconciliation.matched')}:{' '}
                                            {meta.status_counts.matched}
                                        </span>
                                        <span>
                                            {t('bank_reconciliation.unmatched')}
                                            : {meta.status_counts.unmatched}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </DialogHeader>

                        <ScrollArea className="min-h-0 flex-1">
                            <div className="min-w-[820px] pr-4">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-[110px]">
                                                {t('bank_reconciliation.date')}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'bank_reconciliation.description',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[130px]">
                                                {t(
                                                    'bank_reconciliation.reference',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[110px] text-right">
                                                {t('bank_reconciliation.debit')}
                                            </TableHead>
                                            <TableHead className="w-[110px] text-right">
                                                {t(
                                                    'bank_reconciliation.credit',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[110px]">
                                                {t(
                                                    'bank_reconciliation.status',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[160px]">
                                                {t(
                                                    'bank_reconciliation.matched_entry',
                                                )}
                                            </TableHead>
                                            <TableHead className="w-[170px] text-right">
                                                {t('common.actions')}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {lines.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={8}
                                                    className="py-10 text-center text-muted-foreground"
                                                >
                                                    {loading
                                                        ? t('common.loading')
                                                        : t(
                                                              'bank_reconciliation.no_statement_lines',
                                                          )}
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            lines.map((line) => (
                                                <TableRow key={line.ulid}>
                                                    <TableCell className="text-sm">
                                                        {line.transaction_date}
                                                    </TableCell>
                                                    <TableCell className="max-w-[220px] truncate text-sm">
                                                        {line.description ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="max-w-[130px] truncate text-sm text-muted-foreground">
                                                        {line.reference_number ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right text-sm">
                                                        {Number(
                                                            line.debit_amount,
                                                        ) > 0
                                                            ? formatCurrencyByRegionalSettings(
                                                                  Number(
                                                                      line.debit_amount,
                                                                  ),
                                                                  currencyOpts,
                                                              )
                                                            : '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right text-sm">
                                                        {Number(
                                                            line.credit_amount,
                                                        ) > 0
                                                            ? formatCurrencyByRegionalSettings(
                                                                  Number(
                                                                      line.credit_amount,
                                                                  ),
                                                                  currencyOpts,
                                                              )
                                                            : '—'}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge
                                                            variant={
                                                                line.match_status ===
                                                                'matched'
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                            className={
                                                                statusBadgeClass[
                                                                    line
                                                                        .match_status
                                                                ]
                                                            }
                                                        >
                                                            {t(
                                                                `bank_reconciliation.${line.match_status}`,
                                                            )}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-sm text-muted-foreground">
                                                        {line
                                                            .matched_journal_entry_line
                                                            ?.journal_entry
                                                            ?.entry_number ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        {actingLineId ===
                                                        line.id ? (
                                                            <Loader2 className="ml-auto size-4 animate-spin text-muted-foreground" />
                                                        ) : (
                                                            <div className="flex justify-end gap-1">
                                                                {line.match_status ===
                                                                    'proposed' && (
                                                                    <Button
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className="h-7 px-2 text-xs"
                                                                        onClick={() =>
                                                                            void confirmLine(
                                                                                line,
                                                                            )
                                                                        }
                                                                    >
                                                                        <CheckCircle2 className="mr-1 size-3" />
                                                                        {t(
                                                                            'bank_reconciliation.confirm',
                                                                        )}
                                                                    </Button>
                                                                )}
                                                                {line.match_status ===
                                                                    'unmatched' && (
                                                                    <Button
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className="h-7 px-2 text-xs"
                                                                        onClick={() => {
                                                                            setJeSearch(
                                                                                '',
                                                                            );
                                                                            setJeLines(
                                                                                [],
                                                                            );
                                                                            setMatchingLine(
                                                                                line,
                                                                            );
                                                                        }}
                                                                    >
                                                                        <Link2 className="mr-1 size-3" />
                                                                        {t(
                                                                            'bank_reconciliation.match',
                                                                        )}
                                                                    </Button>
                                                                )}
                                                                {line.match_status !==
                                                                    'unmatched' && (
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="sm"
                                                                        className="h-7 px-2 text-xs text-destructive-foreground hover:bg-destructive-soft"
                                                                        onClick={() =>
                                                                            void unmatchLine(
                                                                                line,
                                                                            )
                                                                        }
                                                                    >
                                                                        <Link2Off className="mr-1 size-3" />
                                                                        {t(
                                                                            'bank_reconciliation.unmatch',
                                                                        )}
                                                                    </Button>
                                                                )}
                                                            </div>
                                                        )}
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

                <Dialog
                    open={matchingLine !== null}
                    onOpenChange={(value) => !value && setMatchingLine(null)}
                >
                    <DialogContent
                        mobileFullscreen
                        className="flex max-h-[80vh] flex-col max-sm:max-h-dvh sm:max-w-3xl"
                    >
                        <DialogHeader>
                            <DialogTitle>
                                {t('bank_reconciliation.select_journal_line')}
                            </DialogTitle>
                            <DialogDescription>
                                {t(
                                    'bank_reconciliation.select_journal_line_hint',
                                )}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="relative">
                            <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={jeSearch}
                                onChange={(event) =>
                                    setJeSearch(event.target.value)
                                }
                                placeholder={t(
                                    'bank_reconciliation.search_journal_lines',
                                )}
                                className="pl-9"
                            />
                        </div>

                        <ScrollArea className="min-h-0 flex-1">
                            <div className="space-y-1 pr-3">
                                {jeLoading ? (
                                    <div className="flex items-center justify-center py-8 text-muted-foreground">
                                        <Loader2 className="mr-2 size-4 animate-spin" />
                                        {t('common.loading')}
                                    </div>
                                ) : jeLines.length === 0 ? (
                                    <p className="py-8 text-center text-sm text-muted-foreground">
                                        {t(
                                            'bank_reconciliation.no_journal_lines',
                                        )}
                                    </p>
                                ) : (
                                    jeLines.map((journalLine) => (
                                        <button
                                            key={journalLine.id}
                                            type="button"
                                            className="flex w-full items-center justify-between rounded-md border px-3 py-2 text-left text-sm transition-colors hover:bg-muted"
                                            onClick={() =>
                                                void confirmManualMatch(
                                                    journalLine.id,
                                                )
                                            }
                                        >
                                            <div>
                                                <p className="font-medium">
                                                    {
                                                        journalLine
                                                            .journal_entry
                                                            .entry_number
                                                    }{' '}
                                                    —{' '}
                                                    {
                                                        journalLine
                                                            .journal_entry
                                                            .entry_date
                                                    }
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {journalLine.journal_entry
                                                        .description ||
                                                        journalLine.memo ||
                                                        '—'}
                                                </p>
                                            </div>
                                            <span className="font-medium">
                                                {formatCurrencyByRegionalSettings(
                                                    Number(journalLine.debit) >
                                                        0
                                                        ? Number(
                                                              journalLine.debit,
                                                          )
                                                        : Number(
                                                              journalLine.credit,
                                                          ),
                                                    currencyOpts,
                                                )}
                                            </span>
                                        </button>
                                    ))
                                )}
                            </div>
                        </ScrollArea>
                    </DialogContent>
                </Dialog>

                <BankReconciliationRulesDialog
                    open={rulesOpen}
                    onClose={() => setRulesOpen(false)}
                />
            </>
        );
    },
);
