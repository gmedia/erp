'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { formatIdr, formatRate } from '@/components/fx/fx-helpers';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { FxRevaluationLine } from './FxRevaluationColumns';

interface FxRevaluationLinesTableProps {
    lines: FxRevaluationLine[];
    detailed?: boolean;
}

const headerClass = (align?: 'right') =>
    align === 'right' ? 'text-right' : undefined;

export function FxRevaluationLinesTable({
    lines,
    detailed = false,
}: Readonly<FxRevaluationLinesTableProps>) {
    return (
        <div className="overflow-x-auto rounded-md border">
            <Table>
                <TableHeader>
                    <TableRow>
                        {detailed && (
                            <TableHead>
                                <LabelText
                                    label={{
                                        key: 'fx.column.line_type',
                                        fallback: 'Type',
                                    }}
                                />
                            </TableHead>
                        )}
                        <TableHead>
                            <LabelText
                                label={{
                                    key: 'fx.column.document_number',
                                    fallback: 'Document',
                                }}
                            />
                        </TableHead>
                        <TableHead>
                            <LabelText
                                label={{
                                    key: 'fx.column.partner',
                                    fallback: 'Partner',
                                }}
                            />
                        </TableHead>
                        <TableHead>
                            <LabelText
                                label={{
                                    key: 'fx.column.currency_code',
                                    fallback: 'Currency',
                                }}
                            />
                        </TableHead>
                        {detailed && (
                            <TableHead className={headerClass('right')}>
                                <LabelText
                                    label={{
                                        key: 'fx.column.open_amount',
                                        fallback: 'Open Amount (FX)',
                                    }}
                                />
                            </TableHead>
                        )}
                        {detailed && (
                            <TableHead className={headerClass('right')}>
                                <LabelText
                                    label={{
                                        key: 'fx.column.historical_rate',
                                        fallback: 'Historical Rate',
                                    }}
                                />
                            </TableHead>
                        )}
                        {detailed && (
                            <TableHead className={headerClass('right')}>
                                <LabelText
                                    label={{
                                        key: 'fx.column.closing_rate',
                                        fallback: 'Closing Rate',
                                    }}
                                />
                            </TableHead>
                        )}
                        <TableHead className={headerClass('right')}>
                            <LabelText
                                label={{
                                    key: 'fx.column.unrealized',
                                    fallback: 'Unrealized FX',
                                }}
                            />
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {lines.map((line) => (
                        <TableRow key={`${line.source_type}-${line.source_id}`}>
                            {detailed && (
                                <TableCell>
                                    <LabelText
                                        label={{
                                            key: `fx.source_type.${line.source_type}`,
                                            fallback: line.source_type,
                                        }}
                                    />
                                </TableCell>
                            )}
                            <TableCell>{line.document_number}</TableCell>
                            <TableCell>{line.partner_name ?? '-'}</TableCell>
                            <TableCell>{line.currency}</TableCell>
                            {detailed && (
                                <TableCell className="text-right tabular-nums">
                                    {formatIdr(line.open_foreign_amount)}
                                </TableCell>
                            )}
                            {detailed && (
                                <TableCell className="text-right tabular-nums">
                                    {formatRate(line.historical_rate)}
                                </TableCell>
                            )}
                            {detailed && (
                                <TableCell className="text-right tabular-nums">
                                    {formatRate(line.closing_rate)}
                                </TableCell>
                            )}
                            <TableCell className="text-right tabular-nums">
                                {formatIdr(line.unrealized_fx_gain_loss)}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
