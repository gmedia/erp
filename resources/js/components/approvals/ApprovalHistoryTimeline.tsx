import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityApprovalHistory } from '@/hooks/useEntityApprovalHistory';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import {
    AlertCircle,
    CheckCircle2,
    Clock,
    RefreshCw,
    Send,
    SkipForward,
    XCircle,
} from 'lucide-react';
import { useEffect } from 'react';

interface Props {
    entityType: string;
    entityId: string | number;
}

export function ApprovalHistoryTimeline({
    entityType,
    entityId,
}: Readonly<Props>) {
    const { t } = useTranslation();
    const { history, loading, fetchHistory } = useEntityApprovalHistory({
        entityType,
        entityId,
    });

    useEffect(() => {
        void fetchHistory();
    }, [fetchHistory]);

    if (loading && history.length === 0) {
        return (
            <Card>
                <CardHeader>
                    <Skeleton className="h-6 w-48" />
                    <Skeleton className="h-4 w-64" />
                </CardHeader>
                <CardContent className="space-y-4">
                    {[1, 2, 3].map((i) => (
                        <div key={i} className="flex gap-4">
                            <Skeleton className="h-10 w-10 rounded-full" />
                            <div className="flex-1 space-y-2">
                                <Skeleton className="h-4 w-full" />
                                <Skeleton className="h-4 w-3/4" />
                            </div>
                        </div>
                    ))}
                </CardContent>
            </Card>
        );
    }

    if (history.length === 0) {
        return (
            <Card>
                <CardHeader className="border-b border-border/50 pb-3">
                    <CardTitle className="text-lg">
                        {t('approval_history.title')}
                    </CardTitle>
                    <CardDescription>
                        {t('approval_history.empty')}
                    </CardDescription>
                </CardHeader>
            </Card>
        );
    }

    const getStatusIcon = (status: string) => {
        switch (status) {
            case 'approved':
                return <CheckCircle2 className="h-4 w-4 text-success" />;
            case 'rejected':
                return (
                    <XCircle className="h-4 w-4 text-destructive-foreground" />
                );
            case 'pending':
                return <Clock className="h-4 w-4 text-warning" />;
            case 'skipped':
                return (
                    <SkipForward className="h-4 w-4 text-muted-foreground" />
                );
            case 'cancelled':
                return (
                    <AlertCircle className="h-4 w-4 text-muted-foreground" />
                );
            default:
                return <Clock className="h-4 w-4" />;
        }
    };

    const getStatusBadge = (status: string) => {
        switch (status) {
            case 'approved':
                return (
                    <Badge
                        variant="outline"
                        className="border-success/20 bg-success/10 text-success"
                    >
                        {t('status.approved')}
                    </Badge>
                );
            case 'rejected':
                return (
                    <Badge
                        variant="outline"
                        className="border-destructive/20 bg-destructive/10 text-destructive-foreground"
                    >
                        {t('status.rejected')}
                    </Badge>
                );
            case 'pending':
                return (
                    <Badge
                        variant="outline"
                        className="border-warning/20 bg-warning/10 text-warning"
                    >
                        {t('status.pending')}
                    </Badge>
                );
            case 'skipped':
                return (
                    <Badge
                        variant="outline"
                        className="border-border bg-muted text-muted-foreground"
                    >
                        {t('approval_history.status_skipped')}
                    </Badge>
                );
            case 'cancelled':
                return (
                    <Badge
                        variant="outline"
                        className="border-border bg-muted text-muted-foreground"
                    >
                        {t('status.cancelled')}
                    </Badge>
                );
            case 'in_progress':
                return (
                    <Badge
                        variant="outline"
                        className="border-info/20 bg-info/10 text-info"
                    >
                        {t('status.in_progress')}
                    </Badge>
                );
            default:
                return <Badge variant="outline">{status}</Badge>;
        }
    };

    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between border-b border-border/50 pb-3">
                <div>
                    <CardTitle className="text-lg">
                        {t('approval_history.title')}
                    </CardTitle>
                    <CardDescription>
                        {t('approval_history.subtitle')}
                    </CardDescription>
                </div>
                <Badge
                    variant="secondary"
                    className="cursor-pointer font-normal"
                    onClick={fetchHistory}
                >
                    <RefreshCw className="mr-1 h-3 w-3" />{' '}
                    {t('approval_history.refresh')}
                </Badge>
            </CardHeader>
            <CardContent className="p-0">
                <ScrollArea className="h-[500px] p-6 lg:p-8">
                    <div className="space-y-10">
                        {history.map((request, reqIndex) => (
                            <div key={request.id} className="relative">
                                {/* Request Header */}
                                <div className="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border/50 bg-muted/30 p-4">
                                    <div className="flex min-w-0 flex-col gap-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                                            <Send className="h-4 w-4 text-muted-foreground" />
                                            <span className="text-sm font-semibold">
                                                {t(
                                                    'approval_history.request_title',
                                                    { id: String(request.id) },
                                                )}
                                            </span>
                                            {reqIndex === 0 && (
                                                <Badge
                                                    variant="secondary"
                                                    className="ml-2"
                                                >
                                                    {t(
                                                        'approval_history.latest',
                                                    )}
                                                </Badge>
                                            )}
                                            {getStatusBadge(request.status)}
                                        </div>
                                        <div className="mt-1 text-xs text-muted-foreground">
                                            {t('approval_history.submitted_by')}{' '}
                                            <span className="font-medium text-foreground">
                                                {request.submitter?.name}
                                            </span>{' '}
                                            {t('approval_history.submitted_on')}{' '}
                                            {formatDateTimeByRegionalSettings(
                                                request.submitted_at,
                                            )}
                                        </div>
                                    </div>
                                    {request.completed_at && (
                                        <div className="border-l border-border/50 pl-4 text-left text-xs text-muted-foreground sm:text-right">
                                            {t('approval_history.completed_at')}
                                            <br />
                                            {formatDateTimeByRegionalSettings(
                                                request.completed_at,
                                            )}
                                        </div>
                                    )}
                                </div>

                                {/* Request Steps Timeline */}
                                <div className="relative ml-6 space-y-8 border-l-2 border-muted pl-6">
                                    {request.steps &&
                                    request.steps.length > 0 ? (
                                        request.steps.map((step) => (
                                            <div
                                                key={step.id}
                                                className="relative"
                                            >
                                                {/* Timeline Node */}
                                                <span className="absolute -left-[35px] flex h-8 w-8 items-center justify-center rounded-full border-4 border-background bg-background shadow-sm">
                                                    {getStatusIcon(step.status)}
                                                </span>

                                                <div className="flex flex-col gap-1.5">
                                                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <span className="text-sm font-semibold">
                                                                {t(
                                                                    'approval_history.step_title',
                                                                    {
                                                                        order: String(
                                                                            step.step_order,
                                                                        ),
                                                                        name:
                                                                            step
                                                                                .flow_step
                                                                                ?.name ||
                                                                            t(
                                                                                'approval_history.step_fallback',
                                                                                {
                                                                                    order: String(
                                                                                        step.step_order,
                                                                                    ),
                                                                                },
                                                                            ),
                                                                    },
                                                                )}
                                                            </span>
                                                            <span className="mx-1 hidden text-xs text-muted-foreground sm:inline">
                                                                &bull;
                                                            </span>
                                                            {getStatusBadge(
                                                                step.status,
                                                            )}
                                                        </div>
                                                        {step.acted_at ? (
                                                            <time
                                                                className="shrink-0 text-xs text-muted-foreground"
                                                                dateTime={
                                                                    step.acted_at
                                                                }
                                                            >
                                                                {formatDateTimeByRegionalSettings(
                                                                    step.acted_at,
                                                                )}
                                                            </time>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground italic">
                                                                {t(
                                                                    'approval_history.no_action_yet',
                                                                )}
                                                            </span>
                                                        )}
                                                    </div>

                                                    <div className="text-sm text-foreground/80">
                                                        {step.status ===
                                                        'pending' ? (
                                                            <span className="italic">
                                                                {t(
                                                                    'approval_history.waiting_for_approval',
                                                                )}
                                                            </span>
                                                        ) : (
                                                            <>
                                                                {t(
                                                                    'approval_history.acted_by_prefix',
                                                                )}{' '}
                                                                <span className="font-medium text-foreground">
                                                                    {step.actor
                                                                        ?.name ||
                                                                        step
                                                                            .acted_by_user
                                                                            ?.name ||
                                                                        t(
                                                                            'approval_history.system',
                                                                        )}
                                                                </span>
                                                                {(step.delegator ||
                                                                    step.delegated_from_user) && (
                                                                    <span className="text-muted-foreground">
                                                                        {' '}
                                                                        {t(
                                                                            'approval_history.delegated_from',
                                                                            {
                                                                                name:
                                                                                    step
                                                                                        .delegator
                                                                                        ?.name ||
                                                                                    step
                                                                                        .delegated_from_user
                                                                                        ?.name ||
                                                                                    '',
                                                                            },
                                                                        )}
                                                                    </span>
                                                                )}
                                                                {step.is_self_approval && (
                                                                    <span className="text-muted-foreground">
                                                                        {' '}
                                                                        {t(
                                                                            'approval_history.self_approval',
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </>
                                                        )}
                                                    </div>

                                                    {step.comments && (
                                                        <div className="mt-2 flex items-start gap-2 rounded-md border border-border/30 bg-muted/20 p-3 text-sm text-muted-foreground">
                                                            <span className="italic">
                                                                "{step.comments}
                                                                "
                                                            </span>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        ))
                                    ) : (
                                        <div className="py-2 text-sm text-muted-foreground italic">
                                            {t('approval_history.no_steps')}
                                        </div>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </ScrollArea>
            </CardContent>
        </Card>
    );
}
