import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { ReactNode } from 'react';

type FinancialStatusBadgeProps = {
    isPositive: boolean;
    positiveLabel: ReactNode;
    negativeLabel: ReactNode;
    className?: string;
};

type FinancialSummaryCardProps = {
    description: ReactNode;
    status: ReactNode;
    children: ReactNode;
    className?: string;
    contentClassName?: string;
};

export function FinancialStatusBadge({
    isPositive,
    positiveLabel,
    negativeLabel,
    className,
}: Readonly<FinancialStatusBadgeProps>) {
    return (
        <Badge
            variant={isPositive ? 'success' : 'destructive-soft'}
            className={className}
        >
            {isPositive ? positiveLabel : negativeLabel}
        </Badge>
    );
}

export function FinancialSummaryCard({
    description,
    status,
    children,
    className,
    contentClassName,
}: Readonly<FinancialSummaryCardProps>) {
    const { t } = useTranslation();

    return (
        <Card
            className={cn(
                'min-w-0 overflow-hidden max-md:gap-4 max-md:py-4',
                className,
            )}
        >
            <CardHeader className="max-md:px-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1 space-y-1">
                        <CardTitle className="text-base font-semibold">
                            {t('reports.financial.summary')}
                        </CardTitle>
                        <CardDescription className="text-xs break-words">
                            {description}
                        </CardDescription>
                    </div>
                    {status}
                </div>
            </CardHeader>
            <CardContent
                className={cn('grid gap-4 max-md:px-3', contentClassName)}
            >
                {children}
            </CardContent>
        </Card>
    );
}
