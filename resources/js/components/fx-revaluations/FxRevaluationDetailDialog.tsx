'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { FxRevaluationStatusBadge } from '@/components/fx/FxStatusBadge';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import type { FxRevaluation } from './FxRevaluationColumns';
import { FxRevaluationLinesTable } from './FxRevaluationLinesTable';
import { FxRevaluationSummary } from './FxRevaluationSummary';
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
                    <FxRevaluationSummary
                        totalUnrealizedGain={revaluation.total_unrealized_gain}
                        totalUnrealizedLoss={revaluation.total_unrealized_loss}
                        netUnrealizedFx={revaluation.net_unrealized_fx}
                    />
                    <FxRevaluationLinesTable
                        lines={revaluation.lines ?? []}
                        detailed
                    />
                </div>
            )}
        </ViewModalShell>
    );
}
