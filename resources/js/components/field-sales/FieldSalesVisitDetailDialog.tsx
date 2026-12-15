'use client';

import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { OfflineSyncBadge } from '@/components/common/OfflineSyncBadge';
import { ViewField } from '@/components/common/ViewField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useOfflineOperation } from '@/hooks/useOfflineOperation';
import axios from '@/lib/axios';
import {
    buildFieldSalesNotesPayload,
    buildFieldSalesPhotoAttachPayload,
    buildOperationUrl,
    FIELD_SALES_VISIT_PHOTO_PURPOSE,
} from '@/lib/offline/operations';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { handleApiError } from '@/utils/errorHandling';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Image as ImageIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

import { FieldSalesStatusBadge } from './FieldSalesStatusBadge';
import {
    FIELD_SALES_VISIT_QUERY_KEY,
    FIELD_SALES_VISITS_QUERY_KEY,
    fieldSalesVisitParty,
    fieldSalesVisitQueryKey,
    fieldSalesVisitTitle,
    formatCoordinates,
    formatPhotoSize,
    type FieldSalesVisit,
    type FieldSalesVisitDetailResponse,
} from './field-sales-helpers';

type TimelineEvent = {
    key: string;
    timestamp: string;
    title: string;
    description: string | null;
    meta: string | null;
};

function buildTimeline(
    visit: FieldSalesVisit,
    t: (key: string) => string,
): TimelineEvent[] {
    const events: TimelineEvent[] = [
        {
            key: 'check-in',
            timestamp: visit.check_in_at,
            title: t('field_sales.page.detail.timeline_check_in'),
            description: visit.purpose,
            meta: formatCoordinates(visit.check_in_lat, visit.check_in_lng),
        },
    ];

    if (visit.consent_given_at) {
        events.push({
            key: 'consent',
            timestamp: visit.consent_given_at,
            title: t('field_sales.page.detail.timeline_consent'),
            description: null,
            meta: null,
        });
    }

    for (const photo of visit.photos) {
        const timestamp = photo.taken_at ?? photo.created_at;

        if (!timestamp) {
            continue;
        }

        events.push({
            key: `photo-${photo.ulid}`,
            timestamp,
            title: t('field_sales.page.detail.timeline_photo'),
            description: photo.original_name,
            meta: formatCoordinates(photo.lat, photo.lng),
        });
    }

    if (visit.check_out_at) {
        events.push({
            key: 'check-out',
            timestamp: visit.check_out_at,
            title: t('field_sales.page.detail.timeline_check_out'),
            description: visit.notes,
            meta: formatCoordinates(visit.check_out_lat, visit.check_out_lng),
        });
    }

    if (visit.status === 'cancelled') {
        events.push({
            key: 'cancelled',
            timestamp:
                visit.updated_at ?? visit.created_at ?? visit.check_in_at,
            title: t('field_sales.page.detail.timeline_cancelled'),
            description: visit.notes,
            meta: null,
        });
    }

    return events.sort(
        (left, right) =>
            new Date(left.timestamp).getTime() -
            new Date(right.timestamp).getTime(),
    );
}

type FieldSalesVisitDetailDialogProps = {
    visit: FieldSalesVisit | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    canEdit: boolean;
    canCheckOut: boolean;
    onCheckOut: (visit: FieldSalesVisit) => void;
    onCancel: (visit: FieldSalesVisit) => void;
};

export function FieldSalesVisitDetailDialog({
    visit,
    open,
    onOpenChange,
    canEdit,
    canCheckOut,
    onCheckOut,
    onCancel,
}: Readonly<FieldSalesVisitDetailDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [uploadResult, setUploadResult] =
        useState<ChunkedUploadResult | null>(null);
    const [uploadKey, setUploadKey] = useState(0);

    const detailQuery = useQuery<FieldSalesVisit>({
        queryKey: fieldSalesVisitQueryKey(visit?.ulid ?? 'missing'),
        enabled: open && visit !== null,
        placeholderData: visit ?? undefined,
        queryFn: async () => {
            if (!visit) {
                throw new Error('Visit is required');
            }

            const { data } = await axios.get<FieldSalesVisitDetailResponse>(
                `/api/field-sales/visits/${visit.ulid}`,
            );

            return data.data;
        },
    });

    const current = detailQuery.data ?? visit;
    const [editingNotes, setEditingNotes] = useState(false);
    const [notesDraft, setNotesDraft] = useState('');
    const attachPhotoOperation = useOfflineOperation<unknown>();
    const notesOperation = useOfflineOperation<unknown>();

    const invalidateVisitQueries = () => {
        void queryClient.invalidateQueries({
            queryKey: [FIELD_SALES_VISIT_QUERY_KEY],
        });
        void queryClient.invalidateQueries({
            queryKey: [FIELD_SALES_VISITS_QUERY_KEY],
        });
    };

    const handleAttachPhoto = async () => {
        if (!current || !uploadResult) {
            return;
        }

        try {
            const result = await attachPhotoOperation.run({
                operation: 'fieldSales.attachPhoto',
                documentId: current.ulid,
                body: buildFieldSalesPhotoAttachPayload({
                    upload_id: uploadResult.uploadId,
                }),
            });

            toast.success(
                result.queued
                    ? t('field_sales.page.detail.photo_queued')
                    : t('field_sales.page.detail.photo_saved'),
            );
            setUploadResult(null);
            setUploadKey((key) => key + 1);
            invalidateVisitQueries();
        } catch (error) {
            handleApiError(error, t('field_sales.page.detail.photo_failed'));
        }
    };

    const handleSaveNotes = async () => {
        if (!current) {
            return;
        }

        try {
            const trimmed = notesDraft.trim();
            const result = await notesOperation.run({
                operation: 'fieldSales.updateNotes',
                documentId: current.ulid,
                body: buildFieldSalesNotesPayload(
                    trimmed === '' ? null : trimmed,
                ),
            });

            toast.success(
                result.queued
                    ? t('field_sales.page.detail.notes_queued')
                    : t('field_sales.page.detail.notes_saved'),
            );
            setEditingNotes(false);
            invalidateVisitQueries();
        } catch (error) {
            handleApiError(error, t('field_sales.page.detail.notes_failed'));
        }
    };

    useEffect(() => {
        if (!open) {
            setUploadResult(null);
            setUploadKey((key) => key + 1);
            setEditingNotes(false);
            setNotesDraft('');
        }
    }, [open]);

    useEffect(() => {
        setEditingNotes(false);
        setNotesDraft(current?.notes ?? '');
    }, [current?.ulid, current?.notes]);

    const timeline = useMemo(
        () => (current ? buildTimeline(current, t) : []),
        [current, t],
    );

    const party = current ? fieldSalesVisitParty(current) : null;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl"
                closeLabel={t('common.close')}
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('field_sales.page.detail.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {current
                            ? `${fieldSalesVisitTitle(current)} · ${party ?? t('field_sales.page.no_customer_lead')}`
                            : t('field_sales.page.detail.description')}
                    </DialogDescription>
                </DialogHeader>

                {!current ? (
                    <p className="text-sm text-muted-foreground">
                        {t('common.loading')}
                    </p>
                ) : (
                    <div className="grid gap-4">
                        <section className="grid gap-2 rounded-md border border-border p-3">
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="text-sm font-semibold">
                                    {t('field_sales.page.detail.overview')}
                                </h3>
                                <div className="flex flex-wrap items-center justify-end gap-2">
                                    <OfflineSyncBadge
                                        url={buildOperationUrl(
                                            'fieldSales.updateNotes',
                                            current.ulid,
                                        )}
                                    />
                                    {canEdit &&
                                        current.status !== 'cancelled' &&
                                        !editingNotes && (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() => {
                                                    setNotesDraft(
                                                        current.notes ?? '',
                                                    );
                                                    setEditingNotes(true);
                                                }}
                                            >
                                                {t(
                                                    'field_sales.page.detail.notes_edit',
                                                )}
                                            </Button>
                                        )}
                                    <FieldSalesStatusBadge
                                        status={current.status}
                                    />
                                </div>
                            </div>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.sales_user',
                                    )}
                                    value={current.sales_user?.name ?? '-'}
                                />
                                <ViewField
                                    label={t('field_sales.page.detail.branch')}
                                    value={current.branch?.name ?? '-'}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.customer',
                                    )}
                                    value={current.customer?.name ?? '-'}
                                />
                                <ViewField
                                    label={t('field_sales.page.detail.lead')}
                                    value={current.crm_lead?.lead_number ?? '-'}
                                />
                                <ViewField
                                    label={t('field_sales.page.detail.purpose')}
                                    value={current.purpose ?? '-'}
                                />
                                <ViewField
                                    label={t('field_sales.page.detail.notes')}
                                    value={current.notes ?? '-'}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.check_in_at',
                                    )}
                                    value={formatDateTimeByRegionalSettings(
                                        current.check_in_at,
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.check_in_coordinates',
                                    )}
                                    value={formatCoordinates(
                                        current.check_in_lat,
                                        current.check_in_lng,
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.accuracy',
                                    )}
                                    value={
                                        current.check_in_accuracy_m
                                            ? `${current.check_in_accuracy_m} m`
                                            : '-'
                                    }
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.check_out_at',
                                    )}
                                    value={formatDateTimeByRegionalSettings(
                                        current.check_out_at,
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.check_out_coordinates',
                                    )}
                                    value={formatCoordinates(
                                        current.check_out_lat,
                                        current.check_out_lng,
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.consent_given_at',
                                    )}
                                    value={formatDateTimeByRegionalSettings(
                                        current.consent_given_at,
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'field_sales.page.detail.retention_until',
                                    )}
                                    value={current.retention_until ?? '-'}
                                />
                            </div>
                            {editingNotes && (
                                <div
                                    className="grid gap-2 border-t border-border pt-2"
                                    data-testid="field-sales-notes-editor"
                                >
                                    <Textarea
                                        id="field-sales-notes-editor"
                                        value={notesDraft}
                                        onChange={(event) =>
                                            setNotesDraft(event.target.value)
                                        }
                                        placeholder={t(
                                            'field_sales.page.detail.notes_placeholder',
                                        )}
                                        rows={3}
                                        maxLength={5000}
                                        disabled={notesOperation.isPending}
                                    />
                                    <div className="flex justify-end gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setEditingNotes(false)
                                            }
                                            disabled={notesOperation.isPending}
                                        >
                                            {t('common.cancel')}
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={() =>
                                                void handleSaveNotes()
                                            }
                                            disabled={notesOperation.isPending}
                                        >
                                            {t(
                                                'field_sales.page.detail.notes_save',
                                            )}
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </section>

                        <section className="grid gap-2">
                            <h3 className="text-sm font-semibold">
                                {t('field_sales.page.detail.timeline')}
                            </h3>
                            {timeline.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'field_sales.page.detail.timeline_empty',
                                    )}
                                </p>
                            ) : (
                                <ol
                                    className="ml-1 space-y-3 border-l border-border pl-4"
                                    data-testid="field-sales-timeline"
                                >
                                    {timeline.map((event) => (
                                        <li
                                            key={event.key}
                                            className="relative"
                                        >
                                            <span
                                                className="absolute top-1.5 -left-[1.3rem] size-2 rounded-full bg-primary"
                                                aria-hidden="true"
                                            />
                                            <div className="text-sm font-medium">
                                                {event.title}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {formatDateTimeByRegionalSettings(
                                                    event.timestamp,
                                                )}
                                            </div>
                                            {event.description && (
                                                <div className="text-xs text-muted-foreground">
                                                    {event.description}
                                                </div>
                                            )}
                                            {event.meta &&
                                                event.meta !== '-' && (
                                                    <div className="text-xs text-muted-foreground">
                                                        {event.meta}
                                                    </div>
                                                )}
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </section>

                        <section className="grid gap-2">
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="text-sm font-semibold">
                                    {t('field_sales.page.detail.photos')}
                                </h3>
                                <OfflineSyncBadge
                                    url={buildOperationUrl(
                                        'fieldSales.attachPhoto',
                                        current.ulid,
                                    )}
                                />
                            </div>
                            {current.photos.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('field_sales.page.detail.photos_empty')}
                                </p>
                            ) : (
                                <div
                                    className="grid gap-2 sm:grid-cols-2"
                                    data-testid="field-sales-photo-gallery"
                                >
                                    {current.photos.map((photo) => (
                                        <div
                                            key={photo.ulid}
                                            data-testid="field-sales-photo-item"
                                            className="space-y-1 rounded-md border border-border p-3"
                                        >
                                            <div className="flex items-start gap-2">
                                                <ImageIcon
                                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                                    aria-hidden="true"
                                                />
                                                <div className="min-w-0">
                                                    <div className="truncate text-sm font-medium">
                                                        {photo.original_name ??
                                                            photo.path}
                                                    </div>
                                                    <div className="text-xs text-muted-foreground">
                                                        {photo.mime_type ?? '-'}
                                                    </div>
                                                </div>
                                            </div>
                                            <div className="grid gap-0.5 text-xs text-muted-foreground">
                                                <span>
                                                    {t(
                                                        'field_sales.page.detail.photo_taken_at',
                                                    )}
                                                    :{' '}
                                                    {formatDateTimeByRegionalSettings(
                                                        photo.taken_at ??
                                                            photo.created_at,
                                                    )}
                                                </span>
                                                <span>
                                                    {t(
                                                        'field_sales.page.detail.photo_size',
                                                    )}
                                                    :{' '}
                                                    {formatPhotoSize(
                                                        photo.size_bytes,
                                                    )}
                                                </span>
                                                {(photo.lat || photo.lng) && (
                                                    <span>
                                                        {t(
                                                            'field_sales.page.detail.photo_coordinates',
                                                        )}
                                                        :{' '}
                                                        {formatCoordinates(
                                                            photo.lat,
                                                            photo.lng,
                                                        )}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>

                        {canEdit && current.status !== 'cancelled' && (
                            <section
                                className="grid gap-2 rounded-md border border-border p-3"
                                data-testid="field-sales-photo-upload"
                            >
                                <h3 className="text-sm font-semibold">
                                    {t('field_sales.page.detail.photo_upload')}
                                </h3>
                                <ChunkedFileInput
                                    key={uploadKey}
                                    id="field-sales-photo-input"
                                    purpose={FIELD_SALES_VISIT_PHOTO_PURPOSE}
                                    accept=".jpg,.jpeg,.png,.webp"
                                    maxMb={10}
                                    value={uploadResult}
                                    onChange={setUploadResult}
                                    buttonLabel={t(
                                        'field_sales.page.detail.photo_upload_button',
                                    )}
                                    hint={t(
                                        'field_sales.page.detail.photo_upload_hint',
                                    )}
                                />
                                <Button
                                    type="button"
                                    onClick={() => void handleAttachPhoto()}
                                    disabled={
                                        !uploadResult ||
                                        attachPhotoOperation.isPending
                                    }
                                >
                                    {t('field_sales.page.detail.photo_save')}
                                </Button>
                            </section>
                        )}
                    </div>
                )}

                <DialogFooter>
                    {current &&
                        canEdit &&
                        (current.status === 'planned' ||
                            current.status === 'checked_in') && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onCancel(current)}
                            >
                                {t('field_sales.page.actions.cancel')}
                            </Button>
                        )}
                    {current &&
                        canCheckOut &&
                        current.status === 'checked_in' && (
                            <Button
                                type="button"
                                onClick={() => onCheckOut(current)}
                            >
                                {t('field_sales.page.actions.check_out')}
                            </Button>
                        )}
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.close')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
