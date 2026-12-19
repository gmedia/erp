'use client';

import { FinanceListPage } from '@/components/finance/FinanceListPage';
import { type FinanceDateFilter } from '@/components/finance/FinanceListToolbar';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import {
    POST_DATED_CHECK_ENDPOINT,
    POST_DATED_CHECK_QUERY_KEY,
    POST_DATED_CHECK_STATUSES,
    type PostDatedCheck,
} from './post-dated-checks-helpers';
import {
    PostDatedCheckBounceDialog,
    PostDatedCheckClearDialog,
    PostDatedCheckDepositDialog,
} from './PostDatedCheckActionDialogs';
import { createPostDatedCheckColumns } from './PostDatedCheckColumns';
import { PostDatedCheckDetailDialog } from './PostDatedCheckDetailDialog';
import { PostDatedCheckFormDialog } from './PostDatedCheckFormDialog';
import { PostDatedCheckSummaryCards } from './PostDatedCheckSummaryCards';
import { usePostDatedCheckMutations } from './usePostDatedCheckMutations';

// Kunci filter di UI -> parameter query API.
const LIST_PARAMS = {
    direction: 'direction',
    status: 'status',
    maturityDate: 'maturity_date',
} as const;

const DATE_FILTERS: readonly FinanceDateFilter[] = [
    {
        key: 'maturityDate',
        labelKey: 'maturity_date',
        testIdSuffix: 'maturity-date',
        widthClass: 'w-[14rem]',
    },
];

export default function PostDatedChecksPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const list = useFinanceList<PostDatedCheck>({
        endpoint: POST_DATED_CHECK_ENDPOINT,
        queryKey: POST_DATED_CHECK_QUERY_KEY,
        params: LIST_PARAMS,
    });
    const [createOpen, setCreateOpen] = useState(false);
    const [depositItem, setDepositItem] = useState<PostDatedCheck | null>(null);
    const [clearItem, setClearItem] = useState<PostDatedCheck | null>(null);
    const [bounceItem, setBounceItem] = useState<PostDatedCheck | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);

    const canCreate = can('post_dated_check.create');
    const canEdit = can('post_dated_check.edit');

    const mutations = usePostDatedCheckMutations();
    const columns = useMemo(() => createPostDatedCheckColumns(), []);

    const renderRowActions = (item: PostDatedCheck) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setDetailUlid(item.ulid)}
            >
                {t('page.post_dated_checks.action.view')}
            </DropdownMenuItem>,
        ];

        const actionable =
            item.status === 'received' || item.status === 'deposited';

        if (
            canEdit &&
            item.direction === 'receivable' &&
            item.status === 'received'
        ) {
            items.push(
                <DropdownMenuItem
                    key="deposit"
                    onClick={() => setDepositItem(item)}
                >
                    {t('page.post_dated_checks.action.deposit')}
                </DropdownMenuItem>,
            );
        }

        if (canEdit && actionable) {
            items.push(
                <DropdownMenuItem
                    key="clear"
                    onClick={() => setClearItem(item)}
                >
                    {t('page.post_dated_checks.action.clear')}
                </DropdownMenuItem>,
                <DropdownMenuItem
                    key="bounce"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setBounceItem(item)}
                >
                    {t('page.post_dated_checks.action.bounce')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <>
            <FinanceListPage<PostDatedCheck>
                i18nPrefix="page.post_dated_checks"
                testIdPrefix="post-dated-checks"
                breadcrumbHref="/finance/post-dated-checks"
                list={list}
                columns={columns}
                summary={<PostDatedCheckSummaryCards />}
                statuses={POST_DATED_CHECK_STATUSES}
                dateFilters={DATE_FILTERS}
                canCreate={canCreate}
                onCreate={() => setCreateOpen(true)}
                getExtraActionItems={renderRowActions}
            />

            {createOpen ? (
                <PostDatedCheckFormDialog
                    isSaving={mutations.createMutation.isPending}
                    onClose={() => setCreateOpen(false)}
                    onSubmit={(payload) =>
                        mutations.createMutation.mutate(payload, {
                            onSuccess: () => setCreateOpen(false),
                        })
                    }
                />
            ) : null}

            {depositItem ? (
                <PostDatedCheckDepositDialog
                    check={depositItem}
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setDepositItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: depositItem.ulid,
                                action: 'deposit',
                                payload,
                            },
                            { onSuccess: () => setDepositItem(null) },
                        )
                    }
                />
            ) : null}

            {clearItem ? (
                <PostDatedCheckClearDialog
                    check={clearItem}
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setClearItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: clearItem.ulid,
                                action: 'clear',
                                payload,
                            },
                            { onSuccess: () => setClearItem(null) },
                        )
                    }
                />
            ) : null}

            {bounceItem ? (
                <PostDatedCheckBounceDialog
                    isSaving={mutations.actionMutation.isPending}
                    onClose={() => setBounceItem(null)}
                    onSubmit={(payload) =>
                        mutations.actionMutation.mutate(
                            {
                                ulid: bounceItem.ulid,
                                action: 'bounce',
                                payload,
                            },
                            { onSuccess: () => setBounceItem(null) },
                        )
                    }
                />
            ) : null}

            <PostDatedCheckDetailDialog
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
            />
        </>
    );
}
