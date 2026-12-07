'use client';

import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { cn, formatDate } from '@/lib/utils';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { CornerDownRight } from 'lucide-react';
import { useMemo, useState } from 'react';
import { ProjectTaskStatusBadge } from './ProjectBadges';
import {
    ChildDeleteDialog,
    EmptyRows,
    ProjectSection,
    RowActions,
    useChildDialogs,
} from './ProjectChildParts';
import { ProjectMoney } from './ProjectMoney';
import { ProjectTaskFormDialog } from './ProjectTaskFormDialog';
import { useProjectTasks } from './project-api';
import { useProjectChildMutations } from './project-mutations';
import {
    flattenTaskTree,
    type ProjectPermissions,
    type ProjectTaskItem,
} from './project-types';

/** Tab WBS: pohon tugas berindentasi (induk → anak) dengan CRUD lewat dialog. */
export function ProjectTasksTab({
    projectUlid,
    currency,
    permissions,
}: Readonly<{
    projectUlid: string;
    currency?: string | null;
    permissions: ProjectPermissions;
}>) {
    const { t } = useTranslation();
    const tasks = useProjectTasks(projectUlid);
    const { remove } = useProjectChildMutations(projectUlid, 'tasks');
    const dialogs = useChildDialogs<ProjectTaskItem>();
    const [parentId, setParentId] = useState<number | null>(null);

    const rows = useMemo(() => flattenTaskTree(tasks.data ?? []), [tasks.data]);

    const addChild = (parent: ProjectTaskItem) => {
        setParentId(parent.id);
        dialogs.openAdd();
    };

    return (
        <ProjectSection
            testId="project-wbs-tab"
            title={t('page.projects.task.section_title')}
            addLabel={t('page.projects.task.add')}
            onAdd={
                permissions.canCreate
                    ? () => {
                          setParentId(null);
                          dialogs.openAdd();
                      }
                    : undefined
            }
        >
            {rows.length === 0 ? (
                <EmptyRows message={t('page.projects.task.empty')} />
            ) : (
                <ul className="divide-y divide-border" role="tree">
                    {rows.map(({ task, depth }) => (
                        <li
                            key={task.id}
                            role="treeitem"
                            aria-level={depth + 1}
                            data-testid="project-task-row"
                            data-depth={depth}
                            className="flex items-start gap-2 py-3"
                            style={{ paddingLeft: `${depth * 1.5}rem` }}
                        >
                            {depth > 0 ? (
                                <CornerDownRight
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                            ) : null}
                            <div className="min-w-0 flex-1 space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-xs font-medium text-muted-foreground tabular-nums">
                                        {task.code}
                                    </span>
                                    <span
                                        className={cn(
                                            'font-medium break-words',
                                            depth === 0 && 'text-foreground',
                                        )}
                                    >
                                        {task.name}
                                    </span>
                                    <ProjectTaskStatusBadge
                                        status={task.status}
                                    />
                                </div>
                                <div className="flex flex-wrap gap-x-4 gap-y-0.5 text-xs text-muted-foreground">
                                    <span className="tabular-nums">
                                        {formatNumberByRegionalSettings(
                                            task.estimated_hours,
                                            { maximumFractionDigits: 2 },
                                        )}{' '}
                                        {t('page.projects.task.hours_unit')}
                                    </span>
                                    {Number(task.budget_amount) > 0 ? (
                                        <ProjectMoney
                                            value={task.budget_amount}
                                            currency={currency}
                                        />
                                    ) : null}
                                    {task.due_date ? (
                                        <span>
                                            {t('page.projects.task.due_date')}:{' '}
                                            {formatDate(task.due_date)}
                                        </span>
                                    ) : null}
                                </div>
                            </div>
                            <RowActions
                                item={task}
                                extraItems={
                                    permissions.canCreate
                                        ? [
                                              <DropdownMenuItem
                                                  key="add-child"
                                                  onSelect={() =>
                                                      addChild(task)
                                                  }
                                              >
                                                  {t(
                                                      'page.projects.task.add_child',
                                                  )}
                                              </DropdownMenuItem>,
                                          ]
                                        : undefined
                                }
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
            )}

            <ProjectTaskFormDialog
                projectUlid={projectUlid}
                open={dialogs.open}
                onOpenChange={dialogs.onOpenChange}
                entity={dialogs.entity}
                defaultParentId={parentId}
                allTasks={tasks.data ?? []}
            />
            <ChildDeleteDialog
                item={dialogs.toDelete}
                title={t('page.projects.task.delete_title')}
                getMessage={(task) => `${task.code} · ${task.name}`}
                remove={(task) => remove.mutateAsync(task.ulid)}
                onClose={dialogs.cancelDelete}
            />
        </ProjectSection>
    );
}
