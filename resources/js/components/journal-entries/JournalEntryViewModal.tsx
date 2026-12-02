import { StatusText } from '@/components/common/StatusBadgeLabel';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { JournalEntryAuditHistory } from '@/components/journal-entries/JournalEntryAuditHistory';
import { Badge } from '@/components/ui/badge';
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
import { JournalEntry } from '@/types/journal-entry';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

interface JournalEntryViewModalProps {
    item: JournalEntry | null;
    open: boolean;
    onClose: () => void;
}

function getJournalStatusVariant(status: JournalEntry['status']) {
    if (status === 'posted') {
        return 'default';
    }
    if (status === 'draft') {
        return 'secondary';
    }

    return 'destructive';
}

export function JournalEntryViewModal({
    item,
    open,
    onClose,
}: Readonly<JournalEntryViewModalProps>) {
    const { t } = useTranslation();
    const tr = (key: string, fallback: string) => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };

    if (!item) return null;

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
            contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
        >
            <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                <div className="space-y-6 py-2">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.entry_number', 'Entry Number')}
                            </p>
                            <p>{item.entry_number}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.date', 'Date')}
                            </p>
                            <p>
                                {formatDateByRegionalSettings(item.entry_date)}
                            </p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.reference', 'Reference')}
                            </p>
                            <p>{item.reference || '-'}</p>
                        </div>
                        <div className="min-w-0">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.status', 'Status')}
                            </p>
                            <Badge
                                variant={getJournalStatusVariant(item.status)}
                            >
                                <StatusText status={item.status} />
                            </Badge>
                        </div>
                        <div className="min-w-0 sm:col-span-2">
                            <p className="text-sm font-medium text-muted-foreground">
                                {tr('column.description', 'Description')}
                            </p>
                            <p>{item.description}</p>
                        </div>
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
                                    <TableHead className="text-right">
                                        {tr('column.debit', 'Debit')}
                                    </TableHead>
                                    <TableHead className="text-right">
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
                                {item.lines.map((line) => (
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
                                        <TableCell className="text-right">
                                            {formatCurrencyByRegionalSettings(
                                                line.debit,
                                                { locale: FORMAT_LOCALE },
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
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
                                    <TableCell className="text-right font-bold">
                                        {formatCurrencyByRegionalSettings(
                                            item.total_debit,
                                            { locale: FORMAT_LOCALE },
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right font-bold">
                                        {formatCurrencyByRegionalSettings(
                                            item.total_credit,
                                            { locale: FORMAT_LOCALE },
                                        )}
                                    </TableCell>
                                    <TableCell></TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </div>

                    <div className="space-y-2">
                        <p className="text-sm font-medium text-muted-foreground">
                            {t('page.journal_entries.audit_history_title')}
                        </p>
                        <JournalEntryAuditHistory journalEntryId={item.id} />
                    </div>
                </div>
            </div>
        </ViewModalShell>
    );
}
