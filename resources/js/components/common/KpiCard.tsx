import { HelpHint } from '@/components/common/HelpHint';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

export interface KpiCardProps {
    title: string;
    icon: LucideIcon;
    formattedValue: string;
    iconColor: string;
    valueClassName?: string;
    hint?: string;
    testId?: string;
    children?: ReactNode;
}

export function KpiCard({
    title,
    icon: Icon,
    formattedValue,
    iconColor,
    valueClassName,
    hint,
    testId,
    children,
}: Readonly<KpiCardProps>) {
    return (
        <Card className="gap-2 overflow-hidden" data-testid={testId}>
            <CardHeader className="flex flex-row items-center justify-between pt-4 pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {hint ? (
                        <span className="inline-flex items-center gap-1.5">
                            {title}
                            <HelpHint term={hint} />
                        </span>
                    ) : (
                        title
                    )}
                </CardTitle>
                <Icon className={`h-4 w-4 ${iconColor}`} />
            </CardHeader>
            <CardContent className="min-w-0">
                <div
                    title={formattedValue}
                    data-testid={testId ? `${testId}-value` : undefined}
                    className={cn(
                        'min-w-0 text-xl font-semibold break-normal tabular-nums min-[1400px]:text-2xl',
                        valueClassName,
                    )}
                >
                    {formattedValue}
                </div>
                {children}
            </CardContent>
        </Card>
    );
}
