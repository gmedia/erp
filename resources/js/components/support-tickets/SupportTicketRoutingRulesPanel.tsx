'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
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
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { SupportTicketRoutingRuleFormDialog } from './SupportTicketRoutingRuleFormDialog';
import type { SupportTicketAssignmentRule } from './types';
import {
    useSupportTicketAssignmentRules,
    useSupportTicketRoutingMutations,
} from './useSupportTicketRouting';

export function SupportTicketRoutingRulesPanel() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canManage = can('support_ticket.manage_routing');

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<SupportTicketAssignmentRule | null>(
        null,
    );
    const [deleting, setDeleting] =
        useState<SupportTicketAssignmentRule | null>(null);

    const rulesQuery = useSupportTicketAssignmentRules();
    const { create, update, toggleActive, remove } =
        useSupportTicketRoutingMutations();
    const rules = rulesQuery.data ?? [];

    const handleSubmit = async (payload: Record<string, unknown>) => {
        if (editing) {
            await update.mutateAsync({ ulid: editing.ulid, payload });
        } else {
            await create.mutateAsync(payload);
        }
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 className="text-base font-semibold text-foreground">
                        {t('support_tickets.routing.title')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t('support_tickets.routing.description')}
                    </p>
                </div>
                {canManage ? (
                    <Button
                        size="sm"
                        onClick={() => {
                            setEditing(null);
                            setFormOpen(true);
                        }}
                    >
                        <Plus className="mr-1 size-4" />
                        {t('support_tickets.routing.add')}
                    </Button>
                ) : null}
            </div>

            {rulesQuery.isError ? (
                <PageBanner
                    tone="destructive"
                    title={t('support_tickets.routing.load_error')}
                />
            ) : null}

            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-base">
                        {t('support_tickets.routing.title')}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    {rulesQuery.isLoading ? (
                        <div className="space-y-2">
                            <Skeleton className="h-9 w-full" />
                            <Skeleton className="h-9 w-full" />
                            <Skeleton className="h-9 w-full" />
                        </div>
                    ) : rules.length === 0 ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">
                            {t('support_tickets.routing.empty')}
                        </p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.name',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.branch',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.category',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.priority',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.assignee',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.escalation_target',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t(
                                            'support_tickets.routing.column.status',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'support_tickets.routing.column.actions',
                                        )}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rules.map((rule) => (
                                    <TableRow key={rule.ulid}>
                                        <TableCell>
                                            <div className="font-medium text-foreground">
                                                {rule.name}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {t(
                                                    'support_tickets.routing.column.sort_order',
                                                )}
                                                : {rule.sort_order}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {rule.branch?.name ??
                                                t(
                                                    'support_tickets.routing.all_branches',
                                                )}
                                        </TableCell>
                                        <TableCell>
                                            {rule.category
                                                ? t(
                                                      `support_tickets.category.${rule.category}`,
                                                  )
                                                : t(
                                                      'support_tickets.routing.any_category',
                                                  )}
                                        </TableCell>
                                        <TableCell>
                                            {rule.priority ? (
                                                <Badge variant="outline">
                                                    {t(
                                                        `support_tickets.priority.${rule.priority}`,
                                                    )}
                                                </Badge>
                                            ) : (
                                                t(
                                                    'support_tickets.routing.any_priority',
                                                )
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {rule.assignee?.name ?? '—'}
                                        </TableCell>
                                        <TableCell>
                                            {rule.escalation_target?.name ??
                                                t(
                                                    'support_tickets.routing.no_target',
                                                )}
                                        </TableCell>
                                        <TableCell>
                                            <div className="flex items-center gap-2">
                                                <Switch
                                                    checked={rule.is_active}
                                                    disabled={
                                                        toggleActive.isPending
                                                    }
                                                    onCheckedChange={() =>
                                                        toggleActive.mutate({
                                                            ulid: rule.ulid,
                                                            is_active:
                                                                !rule.is_active,
                                                        })
                                                    }
                                                    aria-label={t(
                                                        'support_tickets.routing.action.toggle',
                                                    )}
                                                />
                                                <span className="text-xs text-muted-foreground">
                                                    {rule.is_active
                                                        ? t(
                                                              'support_tickets.routing.active',
                                                          )
                                                        : t(
                                                              'support_tickets.routing.inactive',
                                                          )}
                                                </span>
                                            </div>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {canManage ? (
                                                <div className="flex justify-end gap-1">
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            setEditing(rule);
                                                            setFormOpen(true);
                                                        }}
                                                    >
                                                        {t(
                                                            'support_tickets.routing.action.edit',
                                                        )}
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDeleting(rule)
                                                        }
                                                    >
                                                        {t(
                                                            'support_tickets.routing.action.delete',
                                                        )}
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>

            {formOpen ? (
                <SupportTicketRoutingRuleFormDialog
                    key={editing?.ulid ?? 'new'}
                    rule={editing}
                    isSaving={create.isPending || update.isPending}
                    onClose={() => {
                        setFormOpen(false);
                        setEditing(null);
                    }}
                    onSubmit={handleSubmit}
                />
            ) : null}

            <DeleteConfirmationDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                item={deleting}
                isLoading={remove.isPending}
                onConfirm={() => {
                    if (!deleting) {
                        return;
                    }
                    remove.mutate(deleting.ulid, {
                        onSettled: () => setDeleting(null),
                    });
                }}
                title={t('support_tickets.routing.delete.title')}
                getDeleteMessage={(item) =>
                    t('support_tickets.routing.delete.confirm_message', {
                        name: item.name,
                    })
                }
            />
        </div>
    );
}
