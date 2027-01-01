import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { formatRate } from '@/lib/consolidation-statements';
import type { ConsolidationRateSnapshot } from '@/types/consolidation';
import { formatDateByRegionalSettings } from '@/utils/date-format';

interface ConsolidationRateSnapshotsProps {
    snapshots: ConsolidationRateSnapshot[];
}

const NUMERIC = 'text-right tabular-nums whitespace-nowrap';

/** Viewer snapshot kurs imutabel per entitas (PSAK 221): hanya baca, tidak pernah dihitung ulang. */
export function ConsolidationRateSnapshots({
    snapshots,
}: Readonly<ConsolidationRateSnapshotsProps>) {
    const { t } = useTranslation();

    return (
        <Card data-testid="consolidation-rate-snapshots">
            <CardHeader className="gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <CardTitle className="text-base">
                        {t('page.consolidation_reports.rate_snapshots_title')}
                    </CardTitle>
                    <Badge variant="outline">
                        {t(
                            'page.consolidation_reports.rate_snapshots_immutable',
                        )}
                    </Badge>
                </div>
                <CardDescription>
                    {t('page.consolidation_reports.rate_snapshots_description')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <div className="hidden md:block">
                    <Table
                        edgeFadeOnPhone
                        className="min-w-[760px]"
                        data-testid="consolidation-rate-snapshots-table"
                    >
                        <TableHeader className="[&_th]:text-muted-foreground">
                            <TableRow>
                                <TableHead>
                                    {t('page.consolidation_reports.col_entity')}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'page.consolidation_reports.col_functional_currency',
                                    )}
                                </TableHead>
                                <TableHead>
                                    {t(
                                        'page.consolidation_reports.col_reporting_currency',
                                    )}
                                </TableHead>
                                <TableHead className={NUMERIC}>
                                    {t(
                                        'page.consolidation_reports.col_closing_rate',
                                    )}
                                </TableHead>
                                <TableHead className={NUMERIC}>
                                    {t(
                                        'page.consolidation_reports.col_average_rate',
                                    )}
                                </TableHead>
                                <TableHead className={NUMERIC}>
                                    {t(
                                        'page.consolidation_reports.col_historical_rate',
                                    )}
                                </TableHead>
                                <TableHead className={NUMERIC}>
                                    {t(
                                        'page.consolidation_reports.col_rate_as_of_date',
                                    )}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {snapshots.map((snapshot) => (
                                <TableRow key={snapshot.company_id}>
                                    <TableCell className="whitespace-normal">
                                        <div className="font-medium">
                                            {snapshot.company_name ??
                                                snapshot.company_code}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {snapshot.company_code} ·{' '}
                                            {formatRate(
                                                snapshot.ownership_percentage,
                                            )}
                                            %
                                        </div>
                                    </TableCell>
                                    <TableCell data-testid="snapshot-functional-currency">
                                        {snapshot.functional_currency_code}
                                    </TableCell>
                                    <TableCell data-testid="snapshot-reporting-currency">
                                        {snapshot.reporting_currency_code}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatRate(snapshot.closing_rate)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatRate(snapshot.average_rate)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatRate(snapshot.historical_rate)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatDateByRegionalSettings(
                                            snapshot.rate_as_of_date,
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <div
                    className="space-y-2 md:hidden"
                    data-testid="consolidation-rate-snapshots-cards"
                >
                    {snapshots.map((snapshot) => (
                        <article
                            key={snapshot.company_id}
                            className="min-w-0 space-y-2 rounded-lg bg-secondary/50 p-3"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="truncate font-medium">
                                        {snapshot.company_name ??
                                            snapshot.company_code}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {snapshot.company_code} ·{' '}
                                        {formatRate(
                                            snapshot.ownership_percentage,
                                        )}
                                        %
                                    </p>
                                </div>
                                <span className="shrink-0 text-right text-xs text-muted-foreground">
                                    <span className="block">
                                        {t(
                                            'page.consolidation_reports.col_rate_as_of_date',
                                        )}
                                    </span>
                                    <span className="text-foreground tabular-nums">
                                        {formatDateByRegionalSettings(
                                            snapshot.rate_as_of_date,
                                        )}
                                    </span>
                                </span>
                            </div>
                            <dl className="grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs">
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'page.consolidation_reports.col_functional_currency',
                                        )}
                                    </dt>
                                    <dd>{snapshot.functional_currency_code}</dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'page.consolidation_reports.col_reporting_currency',
                                        )}
                                    </dt>
                                    <dd>{snapshot.reporting_currency_code}</dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'page.consolidation_reports.col_closing_rate',
                                        )}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {formatRate(snapshot.closing_rate)}
                                    </dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'page.consolidation_reports.col_average_rate',
                                        )}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {formatRate(snapshot.average_rate)}
                                    </dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'page.consolidation_reports.col_historical_rate',
                                        )}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {formatRate(snapshot.historical_rate)}
                                    </dd>
                                </div>
                            </dl>
                        </article>
                    ))}
                </div>
            </CardContent>
        </Card>
    );
}
