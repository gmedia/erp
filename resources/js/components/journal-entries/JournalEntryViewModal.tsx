import { DocumentAttachmentSection } from '@/components/common/DocumentAttachmentSection';
import { StatusText } from '@/components/common/StatusBadgeLabel';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { JournalEntryAuditHistory } from '@/components/journal-entries/JournalEntryAuditHistory';
import { JournalEntryReverseDialog } from '@/components/journal-entries/JournalEntryReverseDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useJournalEntryDetail } from '@/hooks/useJournalEntryReversal';
import { usePermissions } from '@/hooks/usePermissions';
import { statusBadgeVariant } from '@/lib/status-badge';
import { JournalEntry } from '@/types/journal-entry';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useState } from 'react';

interface JournalEntryViewModalProps {
    item: JournalEntry | null;
    open: boolean;
    onClose: () => void;
}

export function JournalEntryViewModal({
    item,
    open,
    onClose,
}: Readonly<JournalEntryViewModalProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [reverseOpen, setReverseOpen] = useState(false);
    const { data: detail } = useJournalEntryDetail(item?.ulid, open);
    const tr = (key: string, fallback: string) => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };

    if (!item) return null;

    const entry = detail ?? item;
    const canReverse =
        detail?.can_be_reversed === true && can('posting_journal.edit');
    const linkedEntries = [
        {
            labelKey: 'page.journal_entries.reverse.reversed_by',
            link: entry.reversed_by,
        },
        {
            labelKey: 'page.journal_entries.reverse.reverses',
            link: entry.reverses,
        },
    ];

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={tr(
                'page.journal_entries.view_title',
                'Journal Entry Details',
            )}
            description={tr(
                'page.journal_entries.view_description',
                'View complete details of this journal entry',
            )}
            contentClassName="sm:max-w-7xl"
            footer={
                canReverse ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setReverseOpen(true)}
                    >
                        {t('page.journal_entries.reverse.action')}
                    </Button>
                ) : undefined
            }
        >
            <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                <div className="space-y-6 py-2">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.entry_number', 'Entry Number')}
                            </p>
                            <p>{entry.entry_number}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.date', 'Date')}
                            </p>
                            <p>
                                {formatDateByRegionalSettings(entry.entry_date)}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.reference', 'Reference')}
                            </p>
                            <p>{entry.reference || '-'}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.status', 'Status')}
                            </p>
                            <Badge variant={statusBadgeVariant(entry.status)}>
                                <StatusText status={entry.status} />
                            </Badge>
                        </div>
                        <div className="min-w-0 sm:col-span-2">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.description', 'Description')}
                            </p>
                            <p>{entry.description}</p>
                        </div>
                        {linkedEntries.map(({ labelKey, link }) =>
                            link ? (
                                <div key={labelKey} className="min-w-0">
                                    <p className="text-sm font-medium text-muted-foreground">
                                        {t(labelKey)}
                                    </p>
                                    <p>
                                        {link.entry_number} (
                                        {formatDateByRegionalSettings(
                                            link.entry_date,
                                        )}
                                        )
                                    </p>
                                </div>
                            ) : null,
                        )}
                    </div>

                    <div className="min-w-0 rounded-md border">
                        <Table className="min-w-[600px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {tr(
                                            'form_fields.journal_entries.column_account',
                                            'Account',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {tr('column.department', 'Department')}
                                    </TableHead>
                                    <TableHead className="text-right tabular-nums">
                                        {tr('column.debit', 'Debit')}
                                    </TableHead>
                                    <TableHead className="text-right tabular-nums">
                                        {tr('column.credit', 'Credit')}
                                    </TableHead>
                                    <TableHead>
                                        {tr(
                                            'form_fields.journal_entries.column_memo',
                                            'Memo',
                                        )}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {entry.lines.map((line) => (
                                    <TableRow key={line.id}>
                                        <TableCell>
                                            <div>{line.account_code}</div>
                                            <div className="text-sm text-muted-foreground">
                                                {line.account_name}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {line.department_name || '-'}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrencyByRegionalSettings(
                                                line.debit,
                                                { locale: FORMAT_LOCALE },
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrencyByRegionalSettings(
                                                line.credit,
                                                { locale: FORMAT_LOCALE },
                                            )}
                                        </TableCell>
                                        <TableCell>{line.memo}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                            <TableFooter>
                                <TableRow>
                                    <TableCell className="font-bold">
                                        {tr('column.total', 'Total')}
                                    </TableCell>
                                    <TableCell></TableCell>
                                    <TableCell className="text-right font-bold tabular-nums">
                                        {formatCurrencyByRegionalSettings(
                                            entry.total_debit,
                                            { locale: FORMAT_LOCALE },
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right font-bold tabular-nums">
                                        {formatCurrencyByRegionalSettings(
                                            entry.total_credit,
                                            { locale: FORMAT_LOCALE },
                                        )}
                                    </TableCell>
                                    <TableCell></TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </div>

                    <DocumentAttachmentSection
                        key={entry.ulid}
                        resource="journal-entries"
                        ulid={entry.ulid}
                        record={entry}
                    />

                    <div className="space-y-2">
                        <p className="text-sm font-medium text-muted-foreground">
                            {t('page.journal_entries.audit_history_title')}
                        </p>
                        <JournalEntryAuditHistory journalEntryId={item.id} />
                    </div>
                </div>
            </div>
            {detail ? (
                <JournalEntryReverseDialog
                    open={reverseOpen}
                    onOpenChange={setReverseOpen}
                    entry={detail}
                />
            ) : null}
        </ViewModalShell>
    );
}
