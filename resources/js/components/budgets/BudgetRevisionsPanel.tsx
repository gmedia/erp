'use client';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { statusBadgeVariant } from '@/lib/status-badge';
import {
    type BudgetRevision,
    type BudgetRevisionPaginatedResponse,
} from '@/types/budget';
import { handleApiError } from '@/utils/errorHandling';
import { formatCurrency, formatDateTime } from '@/utils/formatters';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';
import { BudgetRevisionCreateDialog } from './BudgetRevisionCreateDialog';
import { BudgetRevisionDetailDialog } from './BudgetRevisionDetailDialog';
import { BudgetRevisionReviewDialog } from './BudgetRevisionReviewDialog';

function deltaClass(value: string): string {
    const numeric = Number(value);

    if (numeric < 0) {
        return 'text-destructive-foreground';
    }

    if (numeric > 0) {
        return 'text-success';
    }

    return 'text-muted-foreground';
}

function signedCurrency(value: string): string {
    return `${Number(value) > 0 ? '+' : ''}${formatCurrency(value)}`;
}

export function BudgetRevisionsPanel() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [page, setPage] = useState(1);
    const [createOpen, setCreateOpen] = useState(false);
    const [detailRevision, setDetailRevision] = useState<BudgetRevision | null>(
        null,
    );
    const [reviewTarget, setReviewTarget] = useState<{
        revision: BudgetRevision;
        mode: 'approve' | 'reject';
    } | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<BudgetRevision | null>(
        null,
    );
    const [deleting, setDeleting] = useState(false);

    const canRevise = can('budget.revise');
    const canApprove = can('budget.approve_revision');

    const query = useQuery({
        queryKey: ['budget-revisions', page],
        queryFn: async () => {
            const response = await axios.get<BudgetRevisionPaginatedResponse>(
                '/api/budget-revisions',
                { params: { page, per_page: 10 } },
            );

            return response.data;
        },
    });

    const revisions = query.data?.data ?? [];
    const meta = query.data?.meta;

    const invalidate = async () => {
        await queryClient.invalidateQueries({
            queryKey: ['budget-revisions'],
        });
        await queryClient.invalidateQueries({ queryKey: ['budgets'] });
    };

    const handleDelete = async () => {
        const budgetUlid = deleteTarget?.budget?.ulid ?? '';
        if (!deleteTarget || budgetUlid === '') {
            return;
        }

        setDeleting(true);

        try {
            await axios.delete(
                `/api/budgets/${budgetUlid}/revisions/${deleteTarget.ulid}`,
            );
            toast.success(t('budgets.revision.deleted'));
            setDeleteTarget(null);
            await invalidate();
        } catch (error) {
            handleApiError(error, t('budgets.revision.action_failed'));
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-muted-foreground">
                    {t('budgets.revision.dialog_description')}
                </p>
                {canRevise ? (
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => setCreateOpen(true)}
                    >
                        {t('budgets.revision.new')}
                    </Button>
                ) : null}
            </div>

            {query.isLoading ? (
                <p className="text-sm text-muted-foreground">
                    {t('budgets.revision.loading')}
                </p>
            ) : query.isError ? (
                <p className="text-sm text-destructive-foreground">
                    {t('budgets.revision.load_failed')}
                </p>
            ) : revisions.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('budgets.revision.empty')}
                </p>
            ) : (
                <div className="min-w-0 overflow-x-auto rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('budgets.revision.column_budget')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.revision.column_revision')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.revision.column_status')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.revision.column_reason')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.revision.column_previous')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.revision.column_new')}
                                </TableHead>
                                <TableHead className="text-right tabular-nums">
                                    {t('budgets.revision.column_delta')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.revision.column_requested_by')}
                                </TableHead>
                                <TableHead>
                                    {t('budgets.revision.column_created_at')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {revisions.map((revision) => (
                                <TableRow key={revision.ulid}>
                                    <TableCell className="font-medium">
                                        {revision.budget?.name ?? '-'}
                                    </TableCell>
                                    <TableCell>
                                        #{revision.revision_number}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={statusBadgeVariant(
                                                revision.status,
                                            )}
                                        >
                                            {t(
                                                `budgets.revision.status.${revision.status}`,
                                            )}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="max-w-48 truncate">
                                        {revision.reason}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(
                                            revision.previous_total_amount,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(
                                            revision.new_total_amount,
                                        )}
                                    </TableCell>
                                    <TableCell
                                        className={`text-right tabular-nums ${deltaClass(revision.delta_amount)}`}
                                    >
                                        {signedCurrency(revision.delta_amount)}
                                    </TableCell>
                                    <TableCell>
                                        {revision.requested_by?.name ?? '-'}
                                    </TableCell>
                                    <TableCell>
                                        {formatDateTime(revision.created_at)}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap justify-end gap-1">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    setDetailRevision(revision)
                                                }
                                            >
                                                {t('budgets.revision.view')}
                                            </Button>
                                            {revision.status === 'draft' &&
                                            canApprove ? (
                                                <>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setReviewTarget({
                                                                revision,
                                                                mode: 'approve',
                                                            })
                                                        }
                                                    >
                                                        {t(
                                                            'budgets.revision.approve',
                                                        )}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="destructive-soft"
                                                        onClick={() =>
                                                            setReviewTarget({
                                                                revision,
                                                                mode: 'reject',
                                                            })
                                                        }
                                                    >
                                                        {t(
                                                            'budgets.revision.reject',
                                                        )}
                                                    </Button>
                                                </>
                                            ) : null}
                                            {revision.status === 'draft' &&
                                            canRevise ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setDeleteTarget(
                                                            revision,
                                                        )
                                                    }
                                                >
                                                    {t(
                                                        'budgets.revision.delete',
                                                    )}
                                                </Button>
                                            ) : null}
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}

            {meta && meta.last_page > 1 ? (
                <div className="flex items-center justify-end gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={page <= 1}
                        onClick={() => setPage((current) => current - 1)}
                    >
                        {t('pagination.previous')}
                    </Button>
                    <span className="text-sm text-muted-foreground tabular-nums">
                        {meta.current_page} / {meta.last_page}
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={page >= meta.last_page}
                        onClick={() => setPage((current) => current + 1)}
                    >
                        {t('pagination.next')}
                    </Button>
                </div>
            ) : null}

            <BudgetRevisionCreateDialog
                open={createOpen}
                onClose={() => setCreateOpen(false)}
                onCreated={() => void invalidate()}
            />
            <BudgetRevisionReviewDialog
                revision={reviewTarget?.revision ?? null}
                mode={reviewTarget?.mode ?? 'approve'}
                onClose={() => setReviewTarget(null)}
                onDone={() => void invalidate()}
            />
            <BudgetRevisionDetailDialog
                revision={detailRevision}
                onClose={() => setDetailRevision(null)}
            />

            <AlertDialog
                open={deleteTarget !== null}
                onOpenChange={(next) => {
                    if (!next && !deleting) {
                        setDeleteTarget(null);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('budgets.revision.confirm_delete')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('budgets.revision.delete_description', {
                                number: String(
                                    deleteTarget?.revision_number ?? '',
                                ),
                                budget: deleteTarget?.budget?.name ?? '',
                            })}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={deleting}>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            onClick={(event) => {
                                event.preventDefault();
                                void handleDelete();
                            }}
                            disabled={deleting}
                        >
                            {deleting
                                ? t('common.deleting')
                                : t('budgets.revision.delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}
