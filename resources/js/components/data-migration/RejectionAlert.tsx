'use client';

import { PageBanner } from '@/components/common/PageBanner';
import type { CutoverRejection } from '@/types/data-migration';
import { formatAmount } from './data-migration-math';

export function RejectionAlert({
    rejection,
}: Readonly<{ rejection: CutoverRejection }>) {
    const hasDetails =
        rejection.reasons.length > 0 || rejection.nonZeroBranches.length > 0;

    return (
        <PageBanner tone="destructive" title={rejection.message}>
            {hasDetails && (
                <ul
                    className="mt-1 list-disc space-y-0.5 pl-5"
                    data-testid="rejection-details"
                >
                    {rejection.reasons.map((reason, index) => (
                        <li key={`${reason.code}-${index}`}>
                            {reason.message}
                        </li>
                    ))}
                    {rejection.nonZeroBranches.map((branch, index) => (
                        <li key={`${branch.branch_name}-${index}`}>
                            {branch.branch_name}:{' '}
                            <span className="tabular-nums">
                                {formatAmount(branch.net_39900_balance)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </PageBanner>
    );
}
