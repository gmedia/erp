'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { formatIdr } from '@/components/fx/fx-helpers';

interface FxRevaluationSummaryProps {
    totalUnrealizedGain: string;
    totalUnrealizedLoss: string;
    netUnrealizedFx: string;
}

export function FxRevaluationSummary({
    totalUnrealizedGain,
    totalUnrealizedLoss,
    netUnrealizedFx,
}: Readonly<FxRevaluationSummaryProps>) {
    return (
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
                    {formatIdr(totalUnrealizedGain)}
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
                    {formatIdr(totalUnrealizedLoss)}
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
                    {formatIdr(netUnrealizedFx)}
                </span>
            </p>
        </div>
    );
}
