import { AsyncSelect } from '@/components/common/AsyncSelect';
import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { PageHeader } from '@/components/common/PageHeader';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudQuery } from '@/hooks/useCrudQuery';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { zodResolver } from '@hookform/resolvers/zod';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2, Plus, RotateCcw } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useForm } from 'react-hook-form';
import { Link, useNavigate } from 'react-router-dom';
import * as z from 'zod';

import {
    formatPercent,
    formatScore,
    GradeBadge,
    gradeLabel,
    profileLabel,
    scopeLabel,
    scoreDelta,
    type BhcListItem,
} from './shared';

const PROFILES = [
    'general_trading',
    'professional_services',
    'manufacturing',
    'retail',
] as const;

const GRADES = [
    'very_healthy',
    'healthy',
    'fair',
    'watch',
    'critical',
] as const;

const bhcFormSchema = z.object({
    title: z
        .string()
        .trim()
        .min(1, { message: 'business_health_check.validation.title_required' })
        .max(150, { message: 'business_health_check.validation.title_max' }),
    period_start: z.string().min(1, {
        message: 'business_health_check.validation.period_start_required',
    }),
    period_end: z.string().min(1, {
        message: 'business_health_check.validation.period_end_required',
    }),
    branch_id: z.string().optional(),
    industry_benchmark_profile: z.enum(PROFILES),
    enrich_with_ai: z.boolean(),
});

type BhcFormValues = z.infer<typeof bhcFormSchema>;

export default function BusinessHealthCheckIndexPage() {
    const { t, locale } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const canView = can('business_health_check.view');
    const canCreate = can('business_health_check.create');
    const canViewAllBranches = can('view_all_branches');
    const userBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;

    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const [branchFilter, setBranchFilter] = useState('');
    const [gradeFilter, setGradeFilter] = useState('all');
    const [dialogOpen, setDialogOpen] = useState(false);

    const filters = useMemo(() => {
        const params: Record<string, string | number> = {};

        if (branchFilter === 'consolidated') {
            params.consolidated = 1;
        } else if (branchFilter !== '') {
            params.branch_id = Number(branchFilter);
        }

        if (gradeFilter !== 'all') {
            params.health_grade = gradeFilter;
        }

        return params;
    }, [branchFilter, gradeFilter]);

    const listQuery = useCrudQuery<BhcListItem>({
        endpoint: '/api/business-health-checks',
        queryKey: ['business-health-checks'],
        entityName: t('business_health_check.title'),
        pagination: { page, per_page: perPage },
        filters,
        enabled: canView,
    });

    const defaultValues = useMemo<BhcFormValues>(() => {
        const now = new Date();
        const quarterStartMonth = Math.floor(now.getMonth() / 3) * 3;

        return {
            title: '',
            period_start: toDateInputValue(
                new Date(now.getFullYear(), quarterStartMonth, 1),
            ),
            period_end: toDateInputValue(now),
            branch_id: canViewAllBranches
                ? ''
                : userBranchId === null
                  ? ''
                  : String(userBranchId),
            industry_benchmark_profile: 'general_trading',
            enrich_with_ai: false,
        };
    }, [canViewAllBranches, userBranchId]);

    const form = useForm<BhcFormValues>({
        resolver: zodResolver(bhcFormSchema),
        defaultValues,
    });

    useEffect(() => {
        if (dialogOpen) {
            form.reset(defaultValues);
        }
    }, [dialogOpen, defaultValues, form]);

    const createMutation = useMutation({
        mutationFn: async (values: BhcFormValues) => {
            const response = await axios.post('/api/business-health-checks', {
                title: values.title.trim(),
                period_start: values.period_start,
                period_end: values.period_end,
                ...(values.branch_id
                    ? { branch_id: Number(values.branch_id) }
                    : {}),
                industry_benchmark_profile: values.industry_benchmark_profile,
                enrich_with_ai: values.enrich_with_ai,
                locale,
            });

            return response.data.data as BhcListItem;
        },
        onSuccess: (created) => {
            setDialogOpen(false);
            form.reset(defaultValues);
            void queryClient.invalidateQueries({
                queryKey: ['business-health-checks'],
            });
            void navigate(`/reports/business-health-check/${created.ulid}`);
        },
        onError: (error) => {
            const fieldErrors = mapFirstValidationErrors(error);

            (Object.keys(fieldErrors) as Array<keyof BhcFormValues>).forEach(
                (field) => {
                    form.setError(field, {
                        type: 'server',
                        message: fieldErrors[field],
                    });
                },
            );

            handleApiError(error, t('business_health_check.create_failed'));
        },
    });

    const submit = form.handleSubmit((values) => createMutation.mutate(values));

    const resetFilters = () => {
        setBranchFilter('');
        setGradeFilter('all');
        setPage(1);
    };

    const hasActiveFilters = branchFilter !== '' || gradeFilter !== 'all';
    const breadcrumbs = [
        { title: t('reports.breadcrumbGroup'), href: '#' },
        {
            title: t('menu.business_health_check'),
            href: '/reports/business-health-check',
        },
    ];

    const profileOptions = PROFILES.map((profile) => ({
        value: profile,
        label: t(`business_health_check.profiles.${profile}.name`),
    }));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{t('menu.business_health_check')}</title>
            </Helmet>
            <div className="flex w-full min-w-0 flex-col gap-4 p-4">
                <PageHeader
                    title={t('menu.business_health_check')}
                    description={t('business_health_check.description')}
                    actions={
                        canCreate ? (
                            <Button
                                size="sm"
                                className="shrink-0 whitespace-nowrap"
                                data-testid="bhc-create-button"
                                onClick={() => setDialogOpen(true)}
                            >
                                <Plus className="mr-2 h-4 w-4" />
                                {t('business_health_check.new_check')}
                            </Button>
                        ) : null
                    }
                />

                <Card className="gap-0 py-0">
                    <CardContent className="flex flex-col gap-3 px-4 py-3">
                        <div className="flex flex-col gap-2 md:flex-row md:items-center md:justify-between">
                            <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                                {canViewAllBranches && (
                                    <div className="w-full sm:w-56">
                                        <AsyncSelect
                                            value={branchFilter}
                                            onValueChange={(value) => {
                                                setBranchFilter(value);
                                                setPage(1);
                                            }}
                                            url="/api/branches"
                                            placeholder={t(
                                                'business_health_check.filters.all_scopes',
                                            )}
                                            label={t(
                                                'business_health_check.filters.scope',
                                            )}
                                            leadingOption={{
                                                value: 'consolidated',
                                                label: t(
                                                    'business_health_check.scope.consolidated',
                                                ),
                                            }}
                                        />
                                    </div>
                                )}
                                <div className="w-full sm:w-44">
                                    <Select
                                        value={gradeFilter}
                                        onValueChange={(value) => {
                                            setGradeFilter(value);
                                            setPage(1);
                                        }}
                                    >
                                        <SelectTrigger
                                            className="w-full"
                                            aria-label={t(
                                                'business_health_check.filters.grade',
                                            )}
                                            data-testid="bhc-grade-filter"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">
                                                {t(
                                                    'business_health_check.filters.all_grades',
                                                )}
                                            </SelectItem>
                                            {GRADES.map((grade) => (
                                                <SelectItem
                                                    key={grade}
                                                    value={grade}
                                                >
                                                    {gradeLabel(t, grade)}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                {hasActiveFilters && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={resetFilters}
                                    >
                                        <RotateCcw className="mr-2 h-4 w-4" />
                                        {t(
                                            'business_health_check.filters.reset',
                                        )}
                                    </Button>
                                )}
                            </div>
                            <p className="text-sm text-muted-foreground tabular-nums">
                                {t('business_health_check.list.total', {
                                    count: String(listQuery.meta.total),
                                })}
                            </p>
                        </div>

                        <div className="overflow-x-auto rounded-md border">
                            <Table data-testid="bhc-table">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t(
                                                'business_health_check.columns.title',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'business_health_check.columns.period',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'business_health_check.columns.scope',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'business_health_check.columns.profile',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'business_health_check.columns.score',
                                            )}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'business_health_check.columns.grade',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'business_health_check.columns.delta',
                                            )}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t(
                                                'business_health_check.columns.completeness',
                                            )}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {listQuery.isLoading ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={8}
                                                className="py-10 text-center text-muted-foreground"
                                            >
                                                <Loader2 className="mx-auto h-5 w-5 animate-spin" />
                                            </TableCell>
                                        </TableRow>
                                    ) : listQuery.data.length === 0 ? (
                                        <TableRow>
                                            <TableCell
                                                colSpan={8}
                                                className="py-10 text-center text-muted-foreground"
                                                data-testid="bhc-empty"
                                            >
                                                {t(
                                                    'business_health_check.list.empty',
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        listQuery.data.map((item) => {
                                            const delta = scoreDelta(item);

                                            return (
                                                <TableRow
                                                    key={item.ulid}
                                                    data-testid="bhc-row"
                                                >
                                                    <TableCell className="max-w-[280px] font-medium">
                                                        <Link
                                                            to={`/reports/business-health-check/${item.ulid}`}
                                                            className="underline-offset-2 hover:underline"
                                                        >
                                                            {item.title}
                                                        </Link>
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap tabular-nums">
                                                        {item.period_start} –{' '}
                                                        {item.period_end}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {scopeLabel(
                                                            t,
                                                            item.branch,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {profileLabel(
                                                            t,
                                                            item.industry_benchmark_profile,
                                                        )}
                                                    </TableCell>
                                                    <TableCell
                                                        className="text-right font-semibold tabular-nums"
                                                        data-testid="bhc-row-score"
                                                    >
                                                        {formatScore(
                                                            item.overall_score,
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        <GradeBadge
                                                            grade={
                                                                item.health_grade
                                                            }
                                                            label={gradeLabel(
                                                                t,
                                                                item.health_grade,
                                                            )}
                                                        />
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {delta === null
                                                            ? '—'
                                                            : `${delta > 0 ? '+' : ''}${delta.toFixed(1)}`}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatPercent(
                                                            item.data_completeness_pct,
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        <DataTablePagination
                            pagination={{
                                page: listQuery.meta.current_page,
                                per_page: listQuery.meta.per_page,
                                total: listQuery.meta.total,
                                last_page: listQuery.meta.last_page,
                                from: listQuery.meta.from ?? 0,
                                to: listQuery.meta.to ?? 0,
                            }}
                            onPageChange={setPage}
                            onPageSizeChange={(value) => {
                                setPerPage(value);
                                setPage(1);
                            }}
                            disabled={listQuery.isLoading}
                        />
                    </CardContent>
                </Card>
            </div>

            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent mobileFullscreen className="sm:max-w-[520px]">
                    <Form {...form}>
                        <form
                            onSubmit={submit}
                            className="flex min-h-0 flex-1 flex-col"
                            data-testid="bhc-create-form"
                        >
                            <DialogHeader>
                                <DialogTitle>
                                    {t('business_health_check.new_check')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'business_health_check.new_check_description',
                                    )}
                                </DialogDescription>
                            </DialogHeader>
                            <div className="grid gap-4 py-4">
                                <InputField
                                    name="title"
                                    label={t(
                                        'business_health_check.form.title',
                                    )}
                                    placeholder={t(
                                        'business_health_check.form.title_placeholder',
                                    )}
                                    data-testid="bhc-title-input"
                                />
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <DatePickerField
                                        name="period_start"
                                        label={t(
                                            'business_health_check.form.period_start',
                                        )}
                                    />
                                    <DatePickerField
                                        name="period_end"
                                        label={t(
                                            'business_health_check.form.period_end',
                                        )}
                                    />
                                </div>
                                {canViewAllBranches ? (
                                    <AsyncSelectField<{
                                        id: number;
                                        name: string;
                                    }>
                                        name="branch_id"
                                        label={t(
                                            'business_health_check.form.branch',
                                        )}
                                        url="/api/branches"
                                        placeholder={t(
                                            'business_health_check.form.branch_placeholder',
                                        )}
                                        leadingOption={{
                                            value: '',
                                            label: t(
                                                'business_health_check.scope.consolidated',
                                            ),
                                        }}
                                        labelFn={(item) => item.name}
                                    />
                                ) : (
                                    <AsyncSelectField<{
                                        id: number;
                                        name: string;
                                    }>
                                        name="branch_id"
                                        label={t(
                                            'business_health_check.form.branch',
                                        )}
                                        url="/api/branches"
                                        placeholder={t(
                                            'business_health_check.form.branch_placeholder',
                                        )}
                                        labelFn={(item) => item.name}
                                        disabled
                                    />
                                )}
                                <SelectField
                                    name="industry_benchmark_profile"
                                    label={t(
                                        'business_health_check.form.profile',
                                    )}
                                    options={profileOptions}
                                />
                                <SwitchField
                                    name="enrich_with_ai"
                                    label={t(
                                        'business_health_check.form.enrich_with_ai',
                                    )}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'business_health_check.form.enrich_with_ai_hint',
                                    )}
                                </p>
                            </div>
                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={createMutation.isPending}
                                    onClick={() => setDialogOpen(false)}
                                >
                                    {t('common.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={createMutation.isPending}
                                    data-testid="bhc-submit"
                                >
                                    {createMutation.isPending && (
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                    )}
                                    {createMutation.isPending
                                        ? t(
                                              'business_health_check.form.submitting',
                                          )
                                        : t(
                                              'business_health_check.form.submit',
                                          )}
                                </Button>
                            </DialogFooter>
                        </form>
                    </Form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
