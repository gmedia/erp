import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import type { PivotAxisEntry, PivotChartType } from '@/types/pivot-analytics';
import { formatNumber } from '@/utils/formatters';
import { memo } from 'react';

const SERIES_COLORS = [
    'var(--chart-1)',
    'var(--chart-2)',
    'var(--chart-3)',
    'var(--chart-4)',
    'var(--chart-5)',
] as const;

const LINE_WIDTH = 640;
const LINE_HEIGHT = 240;
const LINE_PADDING = 28;

interface PivotChartProps {
    readonly title: string;
    readonly chartType: PivotChartType;
    readonly rows: PivotAxisEntry[];
    readonly columns: PivotAxisEntry[];
    readonly matrix: Record<string, Record<string, string>>;
}

function seriesColor(index: number): string {
    return SERIES_COLORS[index % SERIES_COLORS.length] ?? SERIES_COLORS[0];
}

function cellValue(
    matrix: Record<string, Record<string, string>>,
    rowKey: string,
    colKey: string,
): number {
    const raw = matrix[rowKey]?.[colKey] ?? '0';
    const parsed = Number.parseFloat(raw);

    return Number.isFinite(parsed) ? parsed : 0;
}

function maxOf(values: number[]): number {
    return values.reduce((max, value) => (value > max ? value : max), 0);
}

function BarChartBody({
    rows,
    columns,
    matrix,
    stacked,
}: {
    readonly rows: PivotAxisEntry[];
    readonly columns: PivotAxisEntry[];
    readonly matrix: Record<string, Record<string, string>>;
    readonly stacked: boolean;
}) {
    const maxValue = maxOf(
        rows.flatMap((row) =>
            stacked
                ? [
                      columns.reduce(
                          (sum, column) =>
                              sum +
                              Math.max(
                                  0,
                                  cellValue(matrix, row.key, column.key),
                              ),
                          0,
                      ),
                  ]
                : columns.map((column) =>
                      Math.max(0, cellValue(matrix, row.key, column.key)),
                  ),
        ),
    );

    return (
        <div className="overflow-x-auto pb-2">
            <div className="flex min-w-max items-end gap-4 px-1">
                {rows.map((row) => (
                    <div
                        key={row.key}
                        className="flex w-16 shrink-0 flex-col items-center gap-2"
                    >
                        <div className="flex h-[180px] w-full items-end justify-center gap-0.5">
                            {stacked ? (
                                <div className="flex h-full w-8 flex-col-reverse overflow-hidden rounded-t">
                                    {columns.map((column, index) => {
                                        const value = Math.max(
                                            0,
                                            cellValue(
                                                matrix,
                                                row.key,
                                                column.key,
                                            ),
                                        );
                                        const height =
                                            maxValue > 0
                                                ? (value / maxValue) * 100
                                                : 0;

                                        return (
                                            <div
                                                key={column.key}
                                                title={`${column.label}: ${formatNumber(
                                                    matrix[row.key]?.[
                                                        column.key
                                                    ] ?? '0',
                                                )}`}
                                                style={{
                                                    height: `${height}%`,
                                                    backgroundColor:
                                                        seriesColor(index),
                                                }}
                                            />
                                        );
                                    })}
                                </div>
                            ) : (
                                columns.map((column, index) => {
                                    const value = Math.max(
                                        0,
                                        cellValue(matrix, row.key, column.key),
                                    );
                                    const height =
                                        maxValue > 0
                                            ? (value / maxValue) * 100
                                            : 0;

                                    return (
                                        <div
                                            key={column.key}
                                            className="w-2 rounded-t"
                                            title={`${column.label}: ${formatNumber(
                                                matrix[row.key]?.[column.key] ??
                                                    '0',
                                            )}`}
                                            style={{
                                                height: `${height}%`,
                                                backgroundColor:
                                                    seriesColor(index),
                                            }}
                                        />
                                    );
                                })
                            )}
                        </div>
                        <span
                            className="w-full truncate text-center text-xs text-muted-foreground"
                            title={row.label}
                        >
                            {row.label}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

function LineChartBody({
    rows,
    columns,
    matrix,
}: {
    readonly rows: PivotAxisEntry[];
    readonly columns: PivotAxisEntry[];
    readonly matrix: Record<string, Record<string, string>>;
}) {
    const width = Math.max(LINE_WIDTH, rows.length * 56);
    const chartWidth = width - LINE_PADDING * 2;
    const chartHeight = LINE_HEIGHT - LINE_PADDING * 2;
    const maxValue = maxOf(
        rows.flatMap((row) =>
            columns.map((column) =>
                Math.max(0, cellValue(matrix, row.key, column.key)),
            ),
        ),
    );
    const xFor = (index: number): number =>
        LINE_PADDING +
        (rows.length <= 1
            ? chartWidth / 2
            : (index / (rows.length - 1)) * chartWidth);
    const yFor = (value: number): number =>
        LINE_PADDING +
        chartHeight -
        (maxValue > 0 ? (Math.max(0, value) / maxValue) * chartHeight : 0);

    return (
        <div className="overflow-x-auto pb-2">
            <div style={{ minWidth: `${width}px` }}>
                <svg
                    width={width}
                    height={LINE_HEIGHT}
                    viewBox={`0 0 ${width} ${LINE_HEIGHT}`}
                    role="img"
                >
                    <line
                        x1={LINE_PADDING}
                        y1={LINE_PADDING + chartHeight}
                        x2={width - LINE_PADDING}
                        y2={LINE_PADDING + chartHeight}
                        stroke="var(--border)"
                        strokeWidth={1}
                    />
                    {columns.map((column, index) => {
                        const points = rows
                            .map((row, rowIndex) => {
                                const value = cellValue(
                                    matrix,
                                    row.key,
                                    column.key,
                                );

                                return `${xFor(rowIndex)},${yFor(value)}`;
                            })
                            .join(' ');

                        return (
                            <g key={column.key}>
                                <polyline
                                    fill="none"
                                    stroke={seriesColor(index)}
                                    strokeWidth={2}
                                    strokeLinejoin="round"
                                    strokeLinecap="round"
                                    points={points}
                                />
                                {rows.map((row, rowIndex) => {
                                    const value = cellValue(
                                        matrix,
                                        row.key,
                                        column.key,
                                    );

                                    return (
                                        <circle
                                            key={`${column.key}-${row.key}`}
                                            cx={xFor(rowIndex)}
                                            cy={yFor(value)}
                                            r={2.5}
                                            fill={seriesColor(index)}
                                        >
                                            <title>{`${row.label} / ${column.label}: ${formatNumber(
                                                matrix[row.key]?.[column.key] ??
                                                    '0',
                                            )}`}</title>
                                        </circle>
                                    );
                                })}
                            </g>
                        );
                    })}
                </svg>
                <div className="flex items-start justify-between gap-1 px-2">
                    {rows.map((row) => (
                        <span
                            key={row.key}
                            className="max-w-16 truncate text-center text-[10px] text-muted-foreground"
                            title={row.label}
                        >
                            {row.label}
                        </span>
                    ))}
                </div>
            </div>
        </div>
    );
}

export const PivotChart = memo<PivotChartProps>(function PivotChart({
    title,
    chartType,
    rows,
    columns,
    matrix,
}) {
    const { t } = useTranslation();

    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-base font-semibold">
                    {title}
                </CardTitle>
                <div className="flex flex-wrap gap-x-4 gap-y-1 pt-1 text-xs text-muted-foreground">
                    {columns.map((column, index) => (
                        <span
                            key={column.key}
                            className="inline-flex items-center gap-1.5"
                        >
                            <span
                                className="inline-block h-2.5 w-2.5 rounded-full"
                                style={{
                                    backgroundColor: seriesColor(index),
                                }}
                            />
                            {column.label}
                        </span>
                    ))}
                </div>
            </CardHeader>
            <CardContent>
                <div role="img" aria-label={t('pivot_analytics.chart_title')}>
                    {chartType === 'line' ? (
                        <LineChartBody
                            rows={rows}
                            columns={columns}
                            matrix={matrix}
                        />
                    ) : (
                        <BarChartBody
                            rows={rows}
                            columns={columns}
                            matrix={matrix}
                            stacked={chartType === 'stacked_bar'}
                        />
                    )}
                </div>
            </CardContent>
        </Card>
    );
});
