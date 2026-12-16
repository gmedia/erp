import DashboardPageShell from '@/components/common/DashboardPageShell';
import { PipelineFilter } from '@/components/pipeline-dashboard/PipelineFilter';
import { StaleEntitiesTable } from '@/components/pipeline-dashboard/StaleEntitiesTable';
import { StateDistributionChart } from '@/components/pipeline-dashboard/StateDistributionChart';
import { StateSummaryCards } from '@/components/pipeline-dashboard/StateSummaryCards';
import { useTranslation } from '@/contexts/i18n-context';
import { usePipelineDashboard } from '@/hooks/usePipelineDashboard';
import axios from '@/lib/axios';
import { BreadcrumbItem } from '@/types';
import { useQuery } from '@tanstack/react-query';

export default function PipelineDashboard() {
    const { t } = useTranslation();
    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('menu.pipeline_dashboard'),
            href: '/pipeline-dashboard',
        },
    ];
    const {
        data: pipelinesResponse,
        isLoading: pipelinesLoading,
        isError: pipelinesError,
        error: pipelinesErrorObject,
        refetch: refetchPipelines,
    } = useQuery({
        queryKey: ['pipelines-list'],
        queryFn: async () => {
            const res = await axios.get('/api/pipelines?per_page=100');
            return res.data;
        },
    });

    const pipelines = Array.isArray(pipelinesResponse?.data)
        ? pipelinesResponse.data
        : [];

    // If there's only one pipeline, pre-select it
    const defaultPipelineId =
        pipelines.length === 1 ? pipelines[0].id : undefined;

    const {
        data,
        isLoading,
        isError,
        error,
        refetch,
        filters,
        handleFilterChange,
    } = usePipelineDashboard({
        pipeline_id: defaultPipelineId,
        stale_days: 7,
    });

    const isLoadingData = pipelinesLoading || isLoading;

    const onPipelineChange = (val: string) => {
        handleFilterChange(
            'pipeline_id',
            val === 'all' ? undefined : Number(val),
        );
    };

    const onStaleDaysChange = (val: string) => {
        handleFilterChange('stale_days', Number(val));
    };

    const onBranchChange = (val: string) => {
        handleFilterChange('branch_id', val ? Number(val) : undefined);
    };

    const summaryData = Array.isArray(data?.summary) ? data.summary : [];
    const staleEntitiesData = Array.isArray(data?.stale_entities)
        ? data.stale_entities
        : [];

    return (
        <DashboardPageShell
            title={`${t('menu.pipeline_dashboard')} - ${import.meta.env.VITE_APP_NAME || 'ERP'}`}
            heading="Pipeline Dashboard"
            headingKey="menu.pipeline_dashboard"
            description="Monitor state distributions and identify bottlenecks across your active pipelines."
            descriptionKey="page.pipeline_dashboard.description"
            breadcrumbs={breadcrumbs}
            toolbar={
                <PipelineFilter
                    pipelines={pipelines}
                    selectedPipelineId={filters.pipeline_id}
                    onChange={onPipelineChange}
                    staleDays={filters.stale_days || 7}
                    onStaleDaysChange={onStaleDaysChange}
                    selectedBranchId={filters.branch_id}
                    onBranchChange={onBranchChange}
                />
            }
            isLoading={isLoadingData}
            isError={isError || pipelinesError}
            error={error ?? pipelinesErrorObject}
            errorMessage={t('common.load_error')}
            refetch={() => {
                void refetch();
                void refetchPipelines();
            }}
        >
            <div className="flex flex-col gap-6">
                <StateSummaryCards
                    data={summaryData}
                    isLoading={isLoadingData}
                />

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-4">
                    <div className="min-w-0 lg:col-span-1">
                        <StateDistributionChart
                            data={summaryData}
                            isLoading={isLoadingData}
                        />
                    </div>

                    <div className="min-w-0 lg:col-span-3">
                        <StaleEntitiesTable
                            data={staleEntitiesData}
                            isLoading={isLoadingData}
                            staleDaysThreshold={filters.stale_days || 7}
                        />
                    </div>
                </div>
            </div>
        </DashboardPageShell>
    );
}
