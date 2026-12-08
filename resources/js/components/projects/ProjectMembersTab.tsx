'use client';

import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import {
    ChildDeleteDialog,
    EmptyRows,
    ProjectSection,
    RowActions,
    useChildDialogs,
} from './ProjectChildParts';
import { ProjectMemberFormDialog } from './ProjectMemberFormDialog';
import { ProjectMoney } from './ProjectMoney';
import { useProjectMembers } from './project-api';
import { useProjectChildMutations } from './project-mutations';
import type { ProjectMemberItem, ProjectPermissions } from './project-types';

export function ProjectMembersTab({
    projectUlid,
    currency,
    permissions,
}: Readonly<{
    projectUlid: string;
    currency?: string | null;
    permissions: ProjectPermissions;
}>) {
    const { t } = useTranslation();
    const members = useProjectMembers(projectUlid);
    const { remove } = useProjectChildMutations(projectUlid, 'members');
    const dialogs = useChildDialogs<ProjectMemberItem>();
    const rows = members.data ?? [];
    const hasActions = permissions.canEdit || permissions.canDelete;

    return (
        <ProjectSection
            testId="project-members-tab"
            title={t('page.projects.member.section_title')}
            addLabel={t('page.projects.member.add')}
            onAdd={permissions.canCreate ? dialogs.openAdd : undefined}
        >
            {rows.length === 0 ? (
                <EmptyRows message={t('page.projects.member.empty')} />
            ) : (
                <>
                    <div className="max-md:hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('page.projects.member.employee')}
                                    </TableHead>
                                    <TableHead>
                                        {t('page.projects.member.role')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'page.projects.member.hourly_cost_rate',
                                        )}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'page.projects.member.hourly_bill_rate',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t('page.projects.member.is_active')}
                                    </TableHead>
                                    {hasActions ? (
                                        <TableHead className="w-14" />
                                    ) : null}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((member) => (
                                    <TableRow
                                        key={member.id}
                                        data-testid="project-member-row"
                                    >
                                        <TableCell className="font-medium">
                                            {member.employee?.name ?? '-'}
                                        </TableCell>
                                        <TableCell>
                                            {member.role || '-'}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <ProjectMoney
                                                value={member.hourly_cost_rate}
                                                currency={currency}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <ProjectMoney
                                                value={member.hourly_bill_rate}
                                                currency={currency}
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <ActiveBadge
                                                active={member.is_active}
                                            />
                                        </TableCell>
                                        {hasActions ? (
                                            <TableCell>
                                                <RowActions
                                                    item={member}
                                                    onEdit={
                                                        permissions.canEdit
                                                            ? dialogs.openEdit
                                                            : undefined
                                                    }
                                                    onDelete={
                                                        permissions.canDelete
                                                            ? dialogs.askDelete
                                                            : undefined
                                                    }
                                                />
                                            </TableCell>
                                        ) : null}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <ul className="space-y-2 md:hidden">
                        {rows.map((member) => (
                            <li
                                key={member.id}
                                data-testid="project-member-card"
                                className="flex items-start gap-2 rounded-lg border border-border bg-card p-3"
                            >
                                <div className="min-w-0 flex-1 space-y-1">
                                    <div className="font-medium">
                                        {member.employee?.name ?? '-'}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {member.role || '-'}
                                    </div>
                                    <div className="flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                                        <span>
                                            {t(
                                                'page.projects.member.hourly_cost_rate',
                                            )}
                                            :{' '}
                                            <ProjectMoney
                                                value={member.hourly_cost_rate}
                                                currency={currency}
                                            />
                                        </span>
                                        <span>
                                            {t(
                                                'page.projects.member.hourly_bill_rate',
                                            )}
                                            :{' '}
                                            <ProjectMoney
                                                value={member.hourly_bill_rate}
                                                currency={currency}
                                            />
                                        </span>
                                    </div>
                                    <ActiveBadge active={member.is_active} />
                                </div>
                                <RowActions
                                    item={member}
                                    onEdit={
                                        permissions.canEdit
                                            ? dialogs.openEdit
                                            : undefined
                                    }
                                    onDelete={
                                        permissions.canDelete
                                            ? dialogs.askDelete
                                            : undefined
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                </>
            )}

            <ProjectMemberFormDialog
                projectUlid={projectUlid}
                open={dialogs.open}
                onOpenChange={dialogs.onOpenChange}
                entity={dialogs.entity}
            />
            <ChildDeleteDialog
                item={dialogs.toDelete}
                title={t('page.projects.member.delete_title')}
                getMessage={(member) => member.employee?.name ?? ''}
                remove={(member) => remove.mutateAsync(member.ulid)}
                onClose={dialogs.cancelDelete}
            />
        </ProjectSection>
    );
}

function ActiveBadge({ active }: Readonly<{ active: boolean }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={active ? 'success' : 'neutral'}>
            {active
                ? t('page.projects.member.active')
                : t('page.projects.member.inactive')}
        </Badge>
    );
}
