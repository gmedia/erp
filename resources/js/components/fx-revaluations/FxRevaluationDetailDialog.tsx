'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { FxRevaluationStatusBadge } from '@/components/fx/FxStatusBadge';
import { formatIdr, formatRate } from '@/components/fx/fx-helpers';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import type { FxRevaluation, FxRevaluationLine } from './FxRevaluationColumns';
import {
    canPostRevaluation,
    canReverseRevaluation,
} from './fx-revaluation-guards';

interface FxRevaluationDetailDialogProps {
    open: boolean;
    onClose: () => void;
    ulid: string | null;
    onPost: (item: FxRevaluation) => void;
    onReverse: (item: FxRevaluation) => void;
}

export function FxRevaluationDetailDialog({
    open,
    onClose,
    ulid,
    onPost,
    onReverse,
}: Readonly<FxRevaluationDetailDialogProps>) {
    const { can } = usePermissions();

    const { data: revaluation, isLoading } = useQuery({
        queryKey: ['fx-revaluations', ulid],
        enabled: open && ulid !== null,
        queryFn: async () => {
            const response = await axiosInstance.get<{ data: FxRevaluation }>(
                `/api/fx-revaluations/${ulid}`,
            );

            return response.data.data;
        },
    });

    const footer = revaluation ? (
        <div className="flex flex-wrap justify-end gap-2">
            {canPostRevaluation(revaluation, can) && (
                <Button type="button" onClick={() => onPost(revaluation)}>
                    <LabelText
                        label={{ key: 'fx.action.post', fallback: 'Post' }}
                    />
                </Button>
            )}
            {canReverseRevaluation(revaluation, can) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => onReverse(revaluation)}
                >
                    <LabelText
                        label={{
                            key: 'fx.action.reverse',
                            fallback: 'Reverse',
                        }}
                    />
                </Button>
            )}
        </div>
    ) : null;

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={revaluation?.revaluation_number ?? ''}
            description={
                <LabelText
                    label={{
                        key: 'fx.revaluation.detail_description',
                        fallback: 'FX revaluation detail',
                    }}
                />
            }
            contentClassName="sm:max-w-[960px]"
            footer={footer}
            hideFooter={!footer}
        >
            {isLoading || !revaluation ? (
                <p className="text-sm text-muted-foreground">
                    <LabelText
                        label={{
                            key: 'common.loading',
                            fallback: 'Loading...',
                        }}
                    />
                </p>
            ) : (
                <div className="grid gap-3">
                    <div className="flex flex-wrap items-center gap-3 text-sm">
                        <FxRevaluationStatusBadge status={revaluation.status} />
                        <span className="tabular-nums">
                            {revaluation.revaluation_date}
                        </span>
                        {revaluation.auto_reverse &&
                            revaluation.reverse_date && (
                                <span className="tabular-nums">
                                    <LabelText
                                        label={{
                                            key: 'fx.revaluation.reverse_on',
                                            fallback: 'Reverses on',
                                        }}
                                    />{' '}
                                    {revaluation.reverse_date}
                                </span>
                            )}
                    </div>
                    <div className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                        <p>
                            <LabelText
                                label={{
                                    key: 'fx.column.gain',
                                    fallback: 'Unrealized Gain',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(revaluation.total_unrealized_gain)}
                            </span>
                        </p>
                        <p>
                            <LabelText
                                label={{
                                    key: 'fx.column.loss',
                                    fallback: 'Unrealized Loss',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(revaluation.total_unrealized_loss)}
                            </span>
                        </p>
                        <p className="font-medium">
                            <LabelText
                                label={{
                                    key: 'fx.column.net',
                                    fallback: 'Net Unrealized',
                                }}
                            />
                            :{' '}
                            <span className="tabular-nums">
                                {formatIdr(revaluation.net_unrealized_fx)}
                            </span>
                        </p>
                    </div>
                    <div className="overflow-x-auto rounded-md border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        <LabelText
                                            label={{
                                                key: 'fx.column.line_type',
                                                fallback: 'Type',
                                            }}
                                        />
                                    </TableHead>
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
                                    <TableHead className="text-right">
                                        <LabelText
                                            label={{
                                                key: 'fx.column.open_amount',
                                                fallback: 'Open Amount (FX)',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead className="text-right">
                                        <LabelText
                                            label={{
                                                key: 'fx.column.historical_rate',
                                                fallback: 'Historical Rate',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead className="text-right">
                                        <LabelText
                                            label={{
                                                key: 'fx.column.closing_rate',
                                                fallback: 'Closing Rate',
                                            }}
                                        />
                                    </TableHead>
                                    <TableHead className="text-right">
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
                                {(revaluation.lines ?? []).map(
                                    (line: FxRevaluationLine) => (
                                        <TableRow key={line.id}>
                                            <TableCell>
                                                {line.source_type}
                                            </TableCell>
                                            <TableCell>
                                                {line.document_number}
                                            </TableCell>
                                            <TableCell>
                                                {line.partner_name ?? '-'}
                                            </TableCell>
                                            <TableCell>
                                                {line.currency}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatIdr(
                                                    line.open_foreign_amount,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatRate(
                                                    line.historical_rate,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatRate(line.closing_rate)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {formatIdr(
                                                    line.unrealized_fx_gain_loss,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ),
                                )}
                            </TableBody>
                        </Table>
                    </div>
                </div>
            )}
        </ViewModalShell>
    );
}
