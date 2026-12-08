'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { ProjectStatusBadge } from '@/components/projects/ProjectBadges';
import { ProjectBillingWizard } from '@/components/projects/ProjectBillingWizard';
import { ProjectFormDialog } from '@/components/projects/ProjectFormDialog';
import { KpiGrid } from '@/components/projects/ProjectKpiRow';
import { ProjectMembersTab } from '@/components/projects/ProjectMembersTab';
import { ProjectMilestonesTab } from '@/components/projects/ProjectMilestonesTab';
import { formatProjectAmount } from '@/components/projects/ProjectMoney';
import { ProjectOverviewTab } from '@/components/projects/ProjectOverviewTab';
import { ProjectRevenueDrawer } from '@/components/projects/ProjectRevenueDrawer';
import { ProjectTasksTab } from '@/components/projects/ProjectTasksTab';
import {
    PROJECTS_ENDPOINT,
    PROJECTS_QUERY_KEY,
    useProject,
    useProjectSummary,
    useProjectTasks,
} from '@/components/projects/project-api';
import type { ProjectPermissions } from '@/components/projects/project-types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type { BreadcrumbItem } from '@/types';
import { handleApiError } from '@/utils/errorHandling';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import {
    ArrowLeft,
    ChartNoAxesCombined,
    Flag,
    ListChecks,
    Pencil,
    ReceiptText,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { toast } from 'sonner';

export default function ProjectDetailPage() {
    const { t } = useTranslation();
    const { ulid = '' } = useParams<{ ulid: string }>();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const permissions: ProjectPermissions = {
        canCreate: can('project.create'),
        canEdit: can('project.edit'),
        canDelete: can('project.delete'),
    };

    const canBill = can('project.bill');
    const canRecognize = can('project.recognize_revenue');
    const canViewProfitability = can('project_profitability_report');

    const project = useProject(ulid);
    const tasks = useProjectTasks(ulid);
    const summary = useProjectSummary(ulid);
    const [editOpen, setEditOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const [billingOpen, setBillingOpen] = useState(false);
    const [recognitionOpen, setRecognitionOpen] = useState(false);

    const item = project.data;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Projects', titleKey: 'menu.projects', href: '#' },
        {
            title: 'Project List',
            titleKey: 'menu.projects_list',
            href: '/projects',
        },
        { title: item?.project_number ?? ulid, href: `/projects/${ulid}` },
    ];

    const saveProject = async (payload: Record<string, unknown>) => {
        setSaving(true);
        try {
            await axios.put(`${PROJECTS_ENDPOINT}/${ulid}`, payload);
            await queryClient.invalidateQueries({
                queryKey: [...PROJECTS_QUERY_KEY],
            });
            setEditOpen(false);
            toast.success(t('page.projects.saved'));
        } catch (error: unknown) {
            handleApiError(error, t('page.projects.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    const allTasks = tasks.data ?? [];
    const doneTasks = allTasks.filter((task) => task.status === 'completed');
    const milestones = summary.data?.milestones ?? [];
    const doneMilestones = milestones.filter(
        (m) => m.status === 'achieved' || m.status === 'billed',
    );
    const plannedHours = allTasks.reduce(
        (sum, task) => sum + Number(task.estimated_hours || 0),
        0,
    );

    let body = null;
    if (project.isError) {
        body = (
            <PageBanner tone="destructive" title={t('page.projects.not_found')}>
                {t('page.projects.not_found_hint')}
            </PageBanner>
        );
    } else if (item) {
        body = (
            <>
                {tasks.isError || summary.isError ? (
                    <PageBanner
                        tone="destructive"
                        title={t('page.projects.detail.load_error_title')}
                    >
                        <span data-testid="project-detail-load-error">
                            {t('page.projects.detail.load_error')}
                        </span>
                    </PageBanner>
                ) : null}
                <KpiGrid
                    items={[
                        {
                            key: 'contract',
                            title: t('page.projects.kpi.contract_value'),
                            icon: Wallet,
                            value: formatProjectAmount(
                                item.contract_value,
                                item.currency?.code,
                            ),
                            iconColor: 'text-muted-foreground',
                        },
                        {
                            key: 'tasks',
                            title: t('page.projects.kpi.tasks_progress'),
                            icon: ListChecks,
                            value: `${doneTasks.length} / ${allTasks.length} · ${formatNumberByRegionalSettings(plannedHours, { maximumFractionDigits: 2 })} ${t('page.projects.task.hours_unit')}`,
                            iconColor: 'text-info',
                        },
                        {
                            key: 'members',
                            title: t('page.projects.kpi.members'),
                            icon: Users,
                            value: String(summary.data?.memberCount ?? 0),
                            iconColor: 'text-muted-foreground',
                        },
                        {
                            key: 'milestones',
                            title: t('page.projects.kpi.milestones_progress'),
                            icon: Flag,
                            value: `${doneMilestones.length} / ${milestones.length}`,
                            iconColor: 'text-success',
                        },
                    ]}
                />
                <Tabs defaultValue="wbs" className="w-full">
                    <TabsList className="max-w-full overflow-x-auto">
                        <TabsTrigger value="wbs">
                            {t('page.projects.tab.wbs')}
                        </TabsTrigger>
                        <TabsTrigger value="members">
                            {t('page.projects.tab.members')}
                        </TabsTrigger>
                        <TabsTrigger value="milestones">
                            {t('page.projects.tab.milestones')}
                        </TabsTrigger>
                        <TabsTrigger value="documents">
                            {t('page.projects.tab.documents')}
                        </TabsTrigger>
                    </TabsList>
                    <TabsContent value="wbs">
                        <ProjectTasksTab
                            projectUlid={ulid}
                            currency={item.currency?.code}
                            permissions={permissions}
                        />
                    </TabsContent>
                    <TabsContent value="members">
                        <ProjectMembersTab
                            projectUlid={ulid}
                            currency={item.currency?.code}
                            permissions={permissions}
                        />
                    </TabsContent>
                    <TabsContent value="milestones">
                        <ProjectMilestonesTab
                            projectUlid={ulid}
                            currency={item.currency?.code}
                            permissions={permissions}
                        />
                    </TabsContent>
                    <TabsContent value="documents">
                        <ProjectOverviewTab
                            project={item}
                            permissions={permissions}
                        />
                    </TabsContent>
                </Tabs>
                {canBill ? (
                    <ProjectBillingWizard
                        projectUlid={ulid}
                        currency={item.currency?.code}
                        open={billingOpen}
                        onOpenChange={setBillingOpen}
                    />
                ) : null}
                {canBill || canRecognize ? (
                    <ProjectRevenueDrawer
                        project={item}
                        canRecognize={canRecognize}
                        open={recognitionOpen}
                        onOpenChange={setRecognitionOpen}
                    />
                ) : null}
                <ProjectFormDialog
                    open={editOpen}
                    onOpenChange={setEditOpen}
                    entity={item}
                    isLoading={saving}
                    onSubmit={(payload) => void saveProject(payload)}
                />
            </>
        );
    }

    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle={item?.name ?? 'Project'}
            title={
                <span className="flex flex-wrap items-center gap-2">
                    <Badge variant="outline" data-testid="project-number-badge">
                        {item?.project_number ?? '…'}
                    </Badge>
                    <span className="break-words">{item?.name ?? ''}</span>
                    {item ? <ProjectStatusBadge status={item.status} /> : null}
                </span>
            }
            description={
                <LabelText
                    label={{
                        key: 'page.projects.detail.description',
                        fallback:
                            'Work breakdown, team rates, milestones, and contract documents.',
                    }}
                />
            }
            actions={
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" asChild>
                        <Link to="/projects">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            {t('page.projects.detail.back')}
                        </Link>
                    </Button>
                    {item && canViewProfitability ? (
                        <Button variant="outline" size="sm" asChild>
                            <Link
                                to={`/reports/project-profitability?search=${encodeURIComponent(item.project_number)}`}
                                data-testid="project-profitability-shortcut"
                            >
                                <ChartNoAxesCombined
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('page.projects.detail.profitability')}
                            </Link>
                        </Button>
                    ) : null}
                    {item && (canBill || canRecognize) ? (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setRecognitionOpen(true)}
                            data-testid="open-recognition-drawer"
                        >
                            <TrendingUp className="size-4" aria-hidden="true" />
                            {t('page.projects.detail.recognition')}
                        </Button>
                    ) : null}
                    {item && canBill ? (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setBillingOpen(true)}
                            data-testid="open-billing-wizard"
                        >
                            <ReceiptText
                                className="size-4"
                                aria-hidden="true"
                            />
                            {t('page.projects.detail.bill')}
                        </Button>
                    ) : null}
                    {item && permissions.canEdit ? (
                        <Button size="sm" onClick={() => setEditOpen(true)}>
                            <Pencil className="size-4" aria-hidden="true" />
                            {t('page.projects.detail.edit')}
                        </Button>
                    ) : null}
                </div>
            }
        >
            {body}
        </FxPageShell>
    );
}
