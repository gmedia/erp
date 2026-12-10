import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import { AssetDepreciationLine } from '@/types/asset-depreciation-run';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';

interface RunLinesModalProps {
    runId: string | null;
    open: boolean;
    onClose: () => void;
}

export function RunLinesModal({
    runId,
    open,
    onClose,
}: Readonly<RunLinesModalProps>) {
    const { t } = useTranslation();
    const px = (key: string, fallback: string) => {
        const fullKey = `page.asset_depreciation_runs.${key}`;
        const translated = t(fullKey);

        return translated === fullKey ? fallback : translated;
    };
    const { data: lines, isLoading } = useQuery<AssetDepreciationLine[]>({
        queryKey: ['asset-depreciation-run-lines', runId],
        queryFn: async () => {
            const { data } = await axios.get(
                `/api/asset-depreciation-runs/${runId}/lines`,
            );
            return data.data; // Assumes ResourceCollection format { data: [...] }
        },
        enabled: !!runId && open,
    });

    const formatCurrency = (val: number) =>
        formatCurrencyByRegionalSettings(val, { locale: FORMAT_LOCALE });

    let tableBodyContent: React.ReactNode;
    if (isLoading) {
        tableBodyContent = (
            <TableRow>
                <TableCell colSpan={5} className="h-40 text-center">
                    <div className="flex items-center justify-center gap-2">
                        <Loader2 className="h-6 w-6 animate-spin text-primary" />
                        <span className="text-muted-foreground">
                            {px('loading_lines', 'Loading lines...')}
                        </span>
                    </div>
                </TableCell>
            </TableRow>
        );
    } else if (!lines || lines.length === 0) {
        tableBodyContent = (
            <TableRow>
                <TableCell
                    colSpan={5}
                    className="h-40 text-center text-muted-foreground"
                >
                    {px('no_lines', 'No lines found.')}
                </TableCell>
            </TableRow>
        );
    } else {
        tableBodyContent = lines.map((line) => (
            <TableRow key={line.id}>
                <TableCell>
                    <div className="font-medium">{line.asset?.name}</div>
                    <div className="text-xs text-muted-foreground">
                        {line.asset?.asset_code}
                    </div>
                </TableCell>
                <TableCell className="text-right">
                    {formatCurrency(line.amount)}
                </TableCell>
                <TableCell className="text-right">
                    {formatCurrency(line.accumulated_before)}
                </TableCell>
                <TableCell className="text-right">
                    {formatCurrency(line.accumulated_after)}
                </TableCell>
                <TableCell className="text-right">
                    {formatCurrency(line.book_value_after)}
                </TableCell>
            </TableRow>
        ));
    }

    return (
        <Dialog open={open} onOpenChange={(val) => !val && onClose()}>
            <DialogContent
                mobileFullscreen
                className="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden max-sm:max-h-dvh sm:max-w-7xl"
            >
                <DialogHeader>
                    <DialogTitle>
                        {px('run_lines_title', 'Depreciation Run Lines')}
                    </DialogTitle>
                    <DialogDescription>
                        {px(
                            'run_lines_description',
                            'View detailed depreciation line items for the selected run.',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <div className="min-h-0 flex-1 overflow-y-auto rounded-md border">
                    <Table className="min-w-[720px]">
                        <TableHeader className="sticky top-0 bg-muted">
                            <TableRow>
                                <TableHead>
                                    {px('col_asset', 'Asset')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {px('col_amount', 'Amount')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {px(
                                        'col_accumulated_before',
                                        'Accumulated Before',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {px(
                                        'col_accumulated_after',
                                        'Accumulated After',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {px(
                                        'col_book_value_after',
                                        'Book Value After',
                                    )}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>{tableBodyContent}</TableBody>
                    </Table>
                </div>
            </DialogContent>
        </Dialog>
    );
}
