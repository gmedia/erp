'use client';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { FinanceListPage } from '@/components/finance/FinanceListPage';
import { type FinanceDateFilter } from '@/components/finance/FinanceListToolbar';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import {
    KONTRABON_ENDPOINT,
    KONTRABON_QUERY_KEY,
    KONTRABON_STATUSES,
    type Kontrabon,
} from './kontrabon-helpers';
import { KontrabonAcknowledgeDialog } from './KontrabonAcknowledgeDialog';
import { createKontrabonColumns } from './KontrabonColumns';
import { KontrabonDetailDialog } from './KontrabonDetailDialog';
import { KontrabonFormDialog } from './KontrabonFormDialog';
import { KontrabonSummaryCards } from './KontrabonSummaryCards';
import { useKontrabonMutations } from './useKontrabonMutations';

// Kunci filter di UI -> parameter query API.
const LIST_PARAMS = {
    direction: 'type',
    status: 'status',
    dateFrom: 'date_from',
    dateTo: 'date_to',
} as const;

const DATE_FILTERS: readonly FinanceDateFilter[] = [
    {
        key: 'dateFrom',
        labelKey: 'date_from',
        testIdSuffix: 'date-from',
        widthClass: 'w-[10.5rem]',
    },
    {
        key: 'dateTo',
        labelKey: 'date_to',
        testIdSuffix: 'date-to',
        widthClass: 'w-[10.5rem]',
    },
];

export default function KontrabonPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const list = useFinanceList<Kontrabon>({
        endpoint: KONTRABON_ENDPOINT,
        queryKey: KONTRABON_QUERY_KEY,
        params: LIST_PARAMS,
    });
    const [createOpen, setCreateOpen] = useState(false);
    const [ackItem, setAckItem] = useState<Kontrabon | null>(null);
    const [completeItem, setCompleteItem] = useState<Kontrabon | null>(null);
    const [cancelItem, setCancelItem] = useState<Kontrabon | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);

    const canCreate = can('kontrabon.create');
    const canEdit = can('kontrabon.edit');
    const canAcknowledge = can('kontrabon.acknowledge');

    const mutations = useKontrabonMutations();
    const columns = useMemo(() => createKontrabonColumns(), []);

    const renderRowActions = (item: Kontrabon) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setDetailUlid(item.ulid)}
            >
                {t('page.kontrabon.action.view')}
            </DropdownMenuItem>,
        ];

        if (
            canAcknowledge &&
            (item.status === 'draft' || item.status === 'submitted')
        ) {
            items.push(
                <DropdownMenuItem
                    key="acknowledge"
                    onClick={() => setAckItem(item)}
                >
                    {t('page.kontrabon.action.acknowledge')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && item.status === 'acknowledged') {
            items.push(
                <DropdownMenuItem
                    key="complete"
                    onClick={() => setCompleteItem(item)}
                >
                    {t('page.kontrabon.action.complete')}
                </DropdownMenuItem>,
            );
        }

        if (
            canEdit &&
            ['draft', 'submitted', 'acknowledged'].includes(item.status)
        ) {
            items.push(
                <DropdownMenuItem
                    key="cancel"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setCancelItem(item)}
                >
                    {t('page.kontrabon.action.cancel')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    const actionConfig = completeItem
        ? {
              action: 'complete' as const,
              label: t('page.kontrabon.action.complete'),
              title: t('page.kontrabon.complete.title'),
              description: t('page.kontrabon.complete.description'),
              confirmLabel: t('page.kontrabon.complete.submit'),
          }
        : cancelItem
          ? {
                action: 'cancel' as const,
                label: t('page.kontrabon.action.cancel'),
                title: t('page.kontrabon.cancel.title'),
                description: t('page.kontrabon.cancel.description'),
                confirmLabel: t('page.kontrabon.cancel.submit'),
            }
          : undefined;

    const processing =
        mutations.completeMutation.isPending ||
        mutations.cancelMutation.isPending;

    return (
        <>
            <FinanceListPage<Kontrabon>
                i18nPrefix="page.kontrabon"
                testIdPrefix="kontrabon"
                breadcrumbHref="/finance/kontrabon"
                list={list}
                columns={columns}
                summary={<KontrabonSummaryCards />}
                statuses={KONTRABON_STATUSES}
                dateFilters={DATE_FILTERS}
                canCreate={canCreate}
                onCreate={() => setCreateOpen(true)}
                getExtraActionItems={renderRowActions}
            />

            {createOpen ? (
                <KontrabonFormDialog
                    isSaving={mutations.createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={(payload) =>
                        mutations.createMutation.mutate(payload, {
                            onSuccess: () => setCreateOpen(false),
                        })
                    }
                />
            ) : null}

            {ackItem ? (
                <KontrabonAcknowledgeDialog
                    kontrabon={ackItem}
                    isSaving={mutations.acknowledgeMutation.isPending}
                    onClose={() => setAckItem(null)}
                    onSubmit={(payload) =>
                        mutations.acknowledgeMutation.mutate(
                            { ulid: ackItem.ulid, payload },
                            { onSuccess: () => setAckItem(null) },
                        )
                    }
                />
            ) : null}

            <KontrabonDetailDialog
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
            />

            <StatusActionDialog
                config={actionConfig}
                processing={processing}
                processingLabel={t('common.saving')}
                onConfirm={() => {
                    if (completeItem) {
                        mutations.completeMutation.mutate(
                            { ulid: completeItem.ulid },
                            { onSuccess: () => setCompleteItem(null) },
                        );
                    } else if (cancelItem) {
                        mutations.cancelMutation.mutate(
                            { ulid: cancelItem.ulid },
                            { onSuccess: () => setCancelItem(null) },
                        );
                    }
                }}
                onCancel={() => {
                    setCompleteItem(null);
                    setCancelItem(null);
                }}
            />
        </>
    );
}
