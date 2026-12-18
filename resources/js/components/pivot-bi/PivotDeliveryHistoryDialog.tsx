'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { downloadBlob } from '@/utils/downloadBlob';
import { useQuery } from '@tanstack/react-query';
import { Download } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import {
    apiErrorMessage,
    formatWibDateTime,
    type PaginatedResponse,
    type PivotDelivery,
    type PivotSchedule,
    type PivotUserOption,
} from './types';

type PivotDeliveryHistoryDialogProps = {
    schedule: PivotSchedule;
    users: PivotUserOption[];
    onClose: () => void;
};

function statusLabelKey(status: string): string {
    if (status === 'delivered') {
        return 'pivot_bi.delivery_status_delivered';
    }

    if (status === 'skipped_unauthorized') {
        return 'pivot_bi.delivery_status_skipped_unauthorized';
    }

    if (status === 'failed') {
        return 'pivot_bi.delivery_status_failed';
    }

    return status;
}

function statusVariant(status: string): BadgeVariant {
    if (status === 'delivered') {
        return 'success';
    }

    if (status === 'skipped_unauthorized') {
        return 'warning';
    }

    if (status === 'failed') {
        return 'destructive-soft';
    }

    return 'outline';
}

function filenameFromDisposition(
    disposition: string,
    fallback: string,
): string {
    const match = /filename="?([^";]+)"?/i.exec(disposition);

    return match?.[1]?.trim() || fallback;
}

export function PivotDeliveryHistoryDialog({
    schedule,
    users,
    onClose,
}: Readonly<PivotDeliveryHistoryDialogProps>) {
    const { t, locale } = useTranslation();
    const { user } = useAuth();
    const [downloadingUlid, setDownloadingUlid] = useState<string | null>(null);

    const deliveriesQuery = useQuery({
        queryKey: ['pivot-schedule-deliveries', schedule.ulid],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<PivotDelivery>>(
                `/api/pivot-schedules/${schedule.ulid}/deliveries`,
                { params: { per_page: 100 } },
            );

            return data.data;
        },
    });

    const userNameById = useMemo(() => {
        const map = new Map<number, string>();

        for (const item of users) {
            map.set(item.id, item.name);
        }

        return map;
    }, [users]);

    const downloadDelivery = async (delivery: PivotDelivery): Promise<void> => {
        setDownloadingUlid(delivery.ulid);

        try {
            const response = await axios.get<Blob>(
                `/api/pivot-deliveries/${delivery.ulid}/download`,
                { responseType: 'blob' },
            );
            const disposition =
                (response.headers['content-disposition'] as
                    string | undefined) ?? '';
            const filename = filenameFromDisposition(
                disposition,
                `pivot-report-${delivery.ulid}.${schedule.export_format}`,
            );
            downloadBlob(response.data, filename);
        } catch (error) {
            toast.error(
                apiErrorMessage(error, t('pivot_bi.schedule_download_failed')),
            );
        } finally {
            setDownloadingUlid(null);
        }
    };

    const deliveries = deliveriesQuery.data ?? [];

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className="max-h-[90dvh] overflow-x-hidden overflow-y-auto sm:max-w-2xl"
            >
                <DialogHeader>
                    <DialogTitle>{t('pivot_bi.deliveries_title')}</DialogTitle>
                    <DialogDescription>
                        {t('pivot_bi.deliveries_description', {
                            name: schedule.name,
                        })}
                    </DialogDescription>
                </DialogHeader>

                <div data-testid="pivot-deliveries-dialog" className="min-w-0">
                    {deliveriesQuery.isLoading ? (
                        <div className="grid gap-2">
                            <Skeleton className="h-8 w-full" />
                            <Skeleton className="h-8 w-full" />
                            <Skeleton className="h-8 w-full" />
                        </div>
                    ) : null}

                    {!deliveriesQuery.isLoading && deliveriesQuery.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('pivot_bi.deliveries_load_failed')}
                        />
                    ) : null}

                    {!deliveriesQuery.isLoading &&
                    !deliveriesQuery.isError &&
                    deliveries.length === 0 ? (
                        <p className="py-8 text-center text-sm text-muted-foreground">
                            {t('pivot_bi.deliveries_empty')}
                        </p>
                    ) : null}

                    {!deliveriesQuery.isLoading &&
                    !deliveriesQuery.isError &&
                    deliveries.length > 0 ? (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('pivot_bi.delivery_recipient')}
                                    </TableHead>
                                    <TableHead>
                                        {t('pivot_bi.delivery_status')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('pivot_bi.delivery_rows')}
                                    </TableHead>
                                    <TableHead>
                                        {t('pivot_bi.delivery_time')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('pivot_bi.delivery_actions')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {deliveries.map((delivery) => {
                                    const canDownload =
                                        delivery.status === 'delivered' &&
                                        delivery.recipient_user_id === user?.id;

                                    return (
                                        <TableRow
                                            key={delivery.ulid}
                                            data-testid="pivot-delivery-row"
                                            data-status={delivery.status}
                                        >
                                            <TableCell className="font-medium">
                                                {userNameById.get(
                                                    delivery.recipient_user_id,
                                                ) ??
                                                    `#${delivery.recipient_user_id}`}
                                            </TableCell>
                                            <TableCell>
                                                <div className="grid gap-1">
                                                    <Badge
                                                        variant={statusVariant(
                                                            delivery.status,
                                                        )}
                                                        className="w-fit"
                                                    >
                                                        {t(
                                                            statusLabelKey(
                                                                delivery.status,
                                                            ),
                                                        )}
                                                    </Badge>
                                                    {delivery.reason_code ? (
                                                        <span className="text-xs text-muted-foreground">
                                                            {
                                                                delivery.reason_code
                                                            }
                                                        </span>
                                                    ) : null}
                                                </div>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {delivery.row_count}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap tabular-nums">
                                                {formatWibDateTime(
                                                    delivery.delivered_at ??
                                                        delivery.created_at,
                                                    locale,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                {canDownload ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        data-testid="pivot-delivery-download"
                                                        disabled={
                                                            downloadingUlid ===
                                                            delivery.ulid
                                                        }
                                                        onClick={() => {
                                                            void downloadDelivery(
                                                                delivery,
                                                            );
                                                        }}
                                                    >
                                                        <Download className="size-3.5" />
                                                        {t(
                                                            'pivot_bi.schedule_download',
                                                        )}
                                                    </Button>
                                                ) : (
                                                    <span className="text-xs text-muted-foreground">
                                                        -
                                                    </span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    ) : null}
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
