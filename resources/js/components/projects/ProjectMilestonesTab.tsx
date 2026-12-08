'use client';

import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDate } from '@/lib/utils';
import { ProjectMilestoneStatusBadge } from './ProjectBadges';
import {
    ChildDeleteDialog,
    EmptyRows,
    ProjectSection,
    RowActions,
    useChildDialogs,
} from './ProjectChildParts';
import { ProjectMilestoneFormDialog } from './ProjectMilestoneFormDialog';
import { ProjectMoney } from './ProjectMoney';
import { useProjectMilestones } from './project-api';
import { useProjectChildMutations } from './project-mutations';
import type { ProjectMilestoneItem, ProjectPermissions } from './project-types';

/** Milestone yang sudah ditagih dikunci backend (422); UI tidak menawarkan Edit/Hapus. */
const isLocked = (milestone: ProjectMilestoneItem) =>
    milestone.status === 'billed' || milestone.customer_invoice_id !== null;

export function ProjectMilestonesTab({
    projectUlid,
    currency,
    permissions,
}: Readonly<{
    projectUlid: string;
    currency?: string | null;
    permissions: ProjectPermissions;
}>) {
    const { t } = useTranslation();
    const milestones = useProjectMilestones(projectUlid);
    const { remove } = useProjectChildMutations(projectUlid, 'milestones');
    const dialogs = useChildDialogs<ProjectMilestoneItem>();
    const rows = milestones.data ?? [];
    const nextSequence =
        rows.reduce((max, row) => Math.max(max, row.sequence), 0) + 1;
    const hasActions = permissions.canEdit || permissions.canDelete;

    const actionsFor = (milestone: ProjectMilestoneItem) => (
        <RowActions
            item={milestone}
            onEdit={
                permissions.canEdit && !isLocked(milestone)
                    ? dialogs.openEdit
                    : undefined
            }
            onDelete={
                permissions.canDelete && !isLocked(milestone)
                    ? dialogs.askDelete
                    : undefined
            }
        />
    );

    return (
        <ProjectSection
            testId="project-milestones-tab"
            title={t('page.projects.milestone.section_title')}
            addLabel={t('page.projects.milestone.add')}
            onAdd={permissions.canCreate ? dialogs.openAdd : undefined}
        >
            {rows.length === 0 ? (
                <EmptyRows message={t('page.projects.milestone.empty')} />
            ) : (
                <>
                    <div className="max-md:hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-16">
                                        {t('page.projects.milestone.sequence')}
                                    </TableHead>
                                    <TableHead>
                                        {t('page.projects.milestone.name')}
                                    </TableHead>
                                    <TableHead>
                                        {t('page.projects.milestone.due_date')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('page.projects.milestone.amount')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t(
                                            'page.projects.milestone.percentage',
                                        )}
                                    </TableHead>
                                    <TableHead>
                                        {t('page.projects.milestone.status')}
                                    </TableHead>
                                    {hasActions ? (
                                        <TableHead className="w-14" />
                                    ) : null}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((milestone) => (
                                    <TableRow
                                        key={milestone.id}
                                        data-testid="project-milestone-row"
                                    >
                                        <TableCell className="tabular-nums">
                                            {milestone.sequence}
                                        </TableCell>
                                        <TableCell className="font-medium">
                                            {milestone.name}
                                        </TableCell>
                                        <TableCell>
                                            {milestone.due_date
                                                ? formatDate(milestone.due_date)
                                                : '-'}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <ProjectMoney
                                                value={milestone.amount}
                                                currency={currency}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {milestone.percentage === null
                                                ? '-'
                                                : `${Number(milestone.percentage)}%`}
                                        </TableCell>
                                        <TableCell>
                                            <ProjectMilestoneStatusBadge
                                                status={milestone.status}
                                            />
                                        </TableCell>
                                        {hasActions ? (
                                            <TableCell>
                                                {actionsFor(milestone)}
                                            </TableCell>
                                        ) : null}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <ul className="space-y-2 md:hidden">
                        {rows.map((milestone) => (
                            <li
                                key={milestone.id}
                                data-testid="project-milestone-card"
                                className="flex items-start gap-2 rounded-lg border border-border bg-card p-3"
                            >
                                <div className="min-w-0 flex-1 space-y-1">
                                    <div className="font-medium">
                                        {milestone.sequence}. {milestone.name}
                                    </div>
                                    <div className="flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                                        {milestone.due_date ? (
                                            <span>
                                                {formatDate(milestone.due_date)}
                                            </span>
                                        ) : null}
                                        <ProjectMoney
                                            value={milestone.amount}
                                            currency={currency}
                                        />
                                    </div>
                                    <ProjectMilestoneStatusBadge
                                        status={milestone.status}
                                    />
                                </div>
                                {actionsFor(milestone)}
                            </li>
                        ))}
                    </ul>
                </>
            )}

            <ProjectMilestoneFormDialog
                projectUlid={projectUlid}
                open={dialogs.open}
                onOpenChange={dialogs.onOpenChange}
                entity={dialogs.entity}
                nextSequence={nextSequence}
            />
            <ChildDeleteDialog
                item={dialogs.toDelete}
                title={t('page.projects.milestone.delete_title')}
                getMessage={(milestone) => milestone.name}
                remove={(milestone) => remove.mutateAsync(milestone.ulid)}
                onClose={dialogs.cancelDelete}
            />
        </ProjectSection>
    );
}
