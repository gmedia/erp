import { AsyncSelect } from '@/components/common/AsyncSelect';
import { PageHeader } from '@/components/common/PageHeader';
import { ReportPageDescription } from '@/components/common/ReportDataTablePage';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { formatStatusLabel } from '@/lib/status-badge';
import { useQuery } from '@tanstack/react-query';
import {
    ArrowLeftRight,
    Building2,
    Filter,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

type BreadcrumbItem = {
    title: string;
    href: string;
};

export type FinancialReportFiscalYear = {
    id: number;
    name: string;
    start_date: string;
    end_date: string;
    status: string;
};

import type { ComputedSection } from './ComputedSectionsCard';

type ComparisonReportResponse<TReport> = {
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    comparisonYearId?: number;
    report: TReport;
    computed_sections: ComputedSection[];
};

type ComparisonFinancialReportPageOptions<TReport> = {
    queryKey: string;
    endpoint: string;
    emptyReport: TReport;
};

type FinancialReportPageShellProps = {
    title: string;
    titleKey?: string;
    description?: string;
    descriptionKey?: string;
    path: string;
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    comparisonYearId?: number;
    onYearChange: (value: string) => void;
    onComparisonChange?: (value: string) => void;
    branchId?: string | null;
    onBranchChange?: (value: string) => void;
    departmentId?: string | null;
    onDepartmentChange?: (value: string) => void;
    headerMeta?: ReactNode;
    headerActions?: ReactNode;
    preContent?: ReactNode;
    showFiscalYearStatus?: boolean;
    isLoading?: boolean;
    hasError?: boolean;
    children?: ReactNode;
};

export const translateOr = (
    t: (key: string) => string,
    key: string,
    fallback: string,
): string => {
    const translated = t(key);
    return translated === key ? fallback : translated;
};

const buildBreadcrumbs = (
    t: (key: string) => string,
    title: string,
    path: string,
): BreadcrumbItem[] => [
    { title: t('reports.breadcrumbGroup'), href: '#' },
    { title, href: path },
];

export function useComparisonReportSearchParams() {
    const [searchParams, setSearchParams] = useSearchParams();
    const urlYearId = searchParams.get('fiscal_year_id');
    const urlComparisonId = searchParams.get('comparison_year_id');
    const urlBranchId = searchParams.get('branch_id');
    const urlDepartmentId = searchParams.get('department_id');

    const handleYearChange = (value: string) => {
        const params: Record<string, string> = { fiscal_year_id: value };

        if (urlComparisonId) {
            params.comparison_year_id = urlComparisonId;
        }

        if (urlBranchId) {
            params.branch_id = urlBranchId;
        }

        if (urlDepartmentId) {
            params.department_id = urlDepartmentId;
        }

        setSearchParams(params);
    };

    const handleComparisonChange = (value: string, selectedYearId: number) => {
        const params: Record<string, string> = {
            fiscal_year_id: String(selectedYearId),
        };

        if (value !== 'none') {
            params.comparison_year_id = value;
        }

        if (urlBranchId) {
            params.branch_id = urlBranchId;
        }

        if (urlDepartmentId) {
            params.department_id = urlDepartmentId;
        }

        setSearchParams(params);
    };

    const handleBranchChange = (value: string, selectedYearId: number) => {
        const params: Record<string, string> = {
            fiscal_year_id: String(selectedYearId),
        };

        if (urlComparisonId) {
            params.comparison_year_id = urlComparisonId;
        }

        if (value) {
            params.branch_id = value;
        }

        if (urlDepartmentId) {
            params.department_id = urlDepartmentId;
        }

        setSearchParams(params);
    };

    const handleDepartmentChange = (value: string, selectedYearId: number) => {
        const params: Record<string, string> = {
            fiscal_year_id: String(selectedYearId),
        };

        if (urlComparisonId) {
            params.comparison_year_id = urlComparisonId;
        }

        if (urlBranchId) {
            params.branch_id = urlBranchId;
        }

        if (value) {
            params.department_id = value;
        }

        setSearchParams(params);
    };

    return {
        urlYearId,
        urlComparisonId,
        urlBranchId,
        urlDepartmentId,
        handleYearChange,
        handleComparisonChange,
        handleBranchChange,
        handleDepartmentChange,
    };
}

export function useComparisonFinancialReportQuery<TReport>(
    queryKey: string,
    endpoint: string,
    urlYearId: string | null,
    urlComparisonId: string | null,
    urlBranchId: string | null,
    urlDepartmentId: string | null = null,
) {
    return useQuery<ComparisonReportResponse<TReport>>({
        queryKey: [
            queryKey,
            urlYearId,
            urlComparisonId,
            urlBranchId,
            urlDepartmentId,
        ],
        queryFn: async () => {
            const params = new URLSearchParams();

            if (urlYearId) {
                params.append('fiscal_year_id', urlYearId);
            }

            if (urlComparisonId) {
                params.append('comparison_year_id', urlComparisonId);
            }

            if (urlBranchId) {
                params.append('branch_id', urlBranchId);
            }

            if (urlDepartmentId) {
                params.append('department_id', urlDepartmentId);
            }

            const response = await axios.get(
                `/api/reports/${endpoint}?${params.toString()}`,
            );

            return response.data;
        },
    });
}

export function resolveComparisonFiscalYears(
    fiscalYears: FinancialReportFiscalYear[],
    selectedYearId: number,
    comparisonYearId?: number,
) {
    return {
        selectedFiscalYear: fiscalYears.find((fy) => fy.id === selectedYearId),
        selectedComparisonFiscalYear: comparisonYearId
            ? fiscalYears.find((fy) => fy.id === comparisonYearId)
            : undefined,
    };
}

export function useComparisonFinancialReportPage<TReport>({
    queryKey,
    endpoint,
    emptyReport,
}: ComparisonFinancialReportPageOptions<TReport>) {
    const {
        urlYearId,
        urlComparisonId,
        urlBranchId,
        urlDepartmentId,
        handleYearChange,
        handleComparisonChange,
        handleBranchChange,
        handleDepartmentChange,
    } = useComparisonReportSearchParams();

    const { data, isLoading, error } =
        useComparisonFinancialReportQuery<TReport>(
            queryKey,
            endpoint,
            urlYearId,
            urlComparisonId,
            urlBranchId,
            urlDepartmentId,
        );

    const fiscalYears = data?.fiscalYears || [];
    const selectedYearId = data?.selectedYearId || 0;
    const comparisonYearId = data?.comparisonYearId;
    const report = data?.report ?? emptyReport;
    const computedSections = data?.computed_sections || [];
    const { selectedFiscalYear, selectedComparisonFiscalYear } =
        resolveComparisonFiscalYears(
            fiscalYears,
            selectedYearId,
            comparisonYearId,
        );

    return {
        fiscalYears,
        selectedYearId,
        comparisonYearId,
        branchId: urlBranchId,
        departmentId: urlDepartmentId,
        report,
        computedSections,
        selectedFiscalYear,
        selectedComparisonFiscalYear,
        handleYearChange,
        handleComparisonChange,
        handleBranchChange,
        handleDepartmentChange,
        isLoading,
        error,
    };
}

type FinancialReportHeaderMetaProps = {
    fiscalYear?: FinancialReportFiscalYear;
    comparisonFiscalYear?: FinancialReportFiscalYear;
    showComparisonBadge?: boolean;
    children?: ReactNode;
};

export function FinancialReportHeaderMeta({
    fiscalYear,
    comparisonFiscalYear,
    showComparisonBadge = false,
    children,
}: Readonly<FinancialReportHeaderMetaProps>) {
    const { t } = useTranslation();

    if (!fiscalYear && !showComparisonBadge && !children) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
            {fiscalYear && (
                <span>
                    {fiscalYear.name} ·{' '}
                    {translateOr(
                        t,
                        `reports.financial.fiscal_status.${fiscalYear.status}`,
                        formatStatusLabel(fiscalYear.status),
                    )}
                </span>
            )}
            {showComparisonBadge && (
                // Di ponsel info pembanding tampil sebagai chip filter di bawah bar filter.
                <Badge variant="outline" className="max-md:hidden">
                    {comparisonFiscalYear
                        ? t('reports.financial.compare_with', {
                              year: comparisonFiscalYear.name,
                          })
                        : t('reports.financial.compare_none')}
                </Badge>
            )}
            {children}
        </div>
    );
}

function FiscalYearSelectItems({
    fiscalYears,
    showFiscalYearStatus,
    t,
}: Readonly<{
    fiscalYears: FinancialReportFiscalYear[];
    showFiscalYearStatus: boolean;
    t: (key: string) => string;
}>) {
    return (
        <SelectContent>
            {fiscalYears.map((fiscalYear) => (
                <SelectItem key={fiscalYear.id} value={String(fiscalYear.id)}>
                    {fiscalYear.name}
                    {showFiscalYearStatus && (
                        <>
                            {' · '}
                            {translateOr(
                                t,
                                `reports.financial.fiscal_status.${fiscalYear.status}`,
                                formatStatusLabel(fiscalYear.status),
                            )}
                        </>
                    )}
                </SelectItem>
            ))}
        </SelectContent>
    );
}

function ComparisonYearSelectItems({
    fiscalYears,
    selectedYearId,
    t,
}: Readonly<{
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    t: (key: string) => string;
}>) {
    return (
        <SelectContent>
            <SelectItem value="none" className="text-muted-foreground">
                {t('reports.financial.none')}
            </SelectItem>
            {fiscalYears
                .filter((fiscalYear) => fiscalYear.id !== selectedYearId)
                .map((fiscalYear) => (
                    <SelectItem
                        key={fiscalYear.id}
                        value={String(fiscalYear.id)}
                    >
                        {fiscalYear.name}
                    </SelectItem>
                ))}
        </SelectContent>
    );
}

export function FinancialReportPageShell({
    title: fallbackTitle,
    titleKey,
    description,
    descriptionKey,
    path,
    fiscalYears,
    selectedYearId,
    comparisonYearId,
    onYearChange,
    onComparisonChange,
    branchId,
    onBranchChange,
    departmentId,
    onDepartmentChange,
    headerMeta,
    headerActions,
    preContent,
    showFiscalYearStatus = false,
    isLoading = false,
    hasError = false,
    children,
}: Readonly<FinancialReportPageShellProps>) {
    const { t } = useTranslation();
    const [mobileFiltersOpen, setMobileFiltersOpen] = useState(false);
    const title = titleKey
        ? translateOr(t, titleKey, fallbackTitle)
        : fallbackTitle;
    const breadcrumbs = buildBreadcrumbs(t, title, path);
    const fiscalYearLabel = translateOr(t, 'column.fiscal_year', 'Fiscal Year');
    const compareYearLabel = translateOr(
        t,
        'column.compare_fiscal_year',
        'Compare fiscal year',
    );
    const branchLabel = translateOr(t, 'column.branch', 'Branch');
    const departmentLabel = translateOr(t, 'column.department', 'Department');
    const hasSecondaryFilters = Boolean(
        onComparisonChange || onBranchChange || onDepartmentChange,
    );
    const activeFilterChips: {
        key: string;
        icon: LucideIcon;
        label: string;
    }[] = [];

    if (onComparisonChange && comparisonYearId) {
        activeFilterChips.push({
            key: 'comparison',
            icon: ArrowLeftRight,
            label: t('reports.financial.compare_with', {
                year:
                    fiscalYears.find((fy) => fy.id === comparisonYearId)
                        ?.name ?? '',
            }),
        });
    }

    if (onBranchChange && branchId) {
        activeFilterChips.push({
            key: 'branch',
            icon: Building2,
            label: branchLabel,
        });
    }

    if (onDepartmentChange && departmentId) {
        activeFilterChips.push({
            key: 'department',
            icon: Users,
            label: departmentLabel,
        });
    }

    const activeFilterCount = activeFilterChips.length;

    let content: ReactNode;
    if (isLoading) {
        content = (
            <div
                role="status"
                className="flex h-full items-center justify-center p-4 text-muted-foreground"
            >
                {t('reports.financial.loading')}
            </div>
        );
    } else if (hasError) {
        content = (
            <div
                role="alert"
                className="flex h-full items-center justify-center p-4 text-destructive-foreground"
            >
                {t('reports.financial.error')}
            </div>
        );
    } else {
        // Breakpoint filter mobile memakai `md` (768px) secara konsisten dengan
        // useIsMobile() dan utilitas `max-md:*` di tabel/kartu laporan ini.
        content = (
            <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-3 max-md:py-1">
                <PageHeader
                    title={title}
                    description={
                        descriptionKey ? (
                            <ReportPageDescription
                                descriptionKey={descriptionKey}
                            />
                        ) : (
                            description
                        )
                    }
                    meta={headerMeta}
                    actionsClassName="w-full sm:w-full md:w-auto"
                    actions={
                        <>
                            <div className="flex w-full flex-col gap-2 md:hidden">
                                <div
                                    className="flex w-full items-center gap-2"
                                    data-testid="financial-mobile-filter-bar"
                                >
                                    {hasSecondaryFilters && (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="icon"
                                            className="relative size-11 shrink-0"
                                            aria-label={t('shell.filters')}
                                            data-testid="financial-mobile-filter-button"
                                            onClick={() =>
                                                setMobileFiltersOpen(true)
                                            }
                                        >
                                            <Filter className="size-4" />
                                            {activeFilterCount > 0 && (
                                                <span className="absolute top-0.5 right-0.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] leading-none font-semibold text-primary-foreground">
                                                    {activeFilterCount}
                                                </span>
                                            )}
                                        </Button>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <Select
                                            value={String(selectedYearId)}
                                            onValueChange={onYearChange}
                                        >
                                            <SelectTrigger
                                                aria-label={fiscalYearLabel}
                                                className="h-11 w-full min-w-0"
                                                data-testid="financial-mobile-year-trigger"
                                            >
                                                <SelectValue
                                                    placeholder={
                                                        fiscalYearLabel
                                                    }
                                                />
                                            </SelectTrigger>
                                            <FiscalYearSelectItems
                                                fiscalYears={fiscalYears}
                                                showFiscalYearStatus={
                                                    showFiscalYearStatus
                                                }
                                                t={t}
                                            />
                                        </Select>
                                    </div>
                                    {headerActions ? (
                                        <div className="flex shrink-0 items-center [&_button]:h-11 [&_button]:min-w-11 [&_button]:px-3">
                                            {headerActions}
                                        </div>
                                    ) : null}
                                </div>
                                {activeFilterChips.length > 0 && (
                                    <div
                                        className="flex flex-wrap items-center gap-x-2 gap-y-3"
                                        data-testid="financial-mobile-active-filters"
                                    >
                                        {activeFilterChips.map(
                                            ({ key, icon: Icon, label }) => (
                                                <Button
                                                    key={key}
                                                    type="button"
                                                    variant="secondary"
                                                    size="sm"
                                                    className="relative max-w-full after:absolute after:inset-x-0 after:-inset-y-1.5"
                                                    aria-haspopup="dialog"
                                                    onClick={() =>
                                                        setMobileFiltersOpen(
                                                            true,
                                                        )
                                                    }
                                                >
                                                    <Icon className="size-3.5" />
                                                    <span className="min-w-0 truncate">
                                                        {label}
                                                    </span>
                                                </Button>
                                            ),
                                        )}
                                    </div>
                                )}
                            </div>

                            <div className="hidden md:flex md:w-auto md:flex-row md:flex-wrap md:items-end md:justify-end md:gap-2">
                                <div className="flex flex-col gap-1 md:w-[220px] md:shrink-0">
                                    <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                        {fiscalYearLabel}
                                    </span>
                                    <Select
                                        value={String(selectedYearId)}
                                        onValueChange={onYearChange}
                                    >
                                        <SelectTrigger
                                            aria-label={fiscalYearLabel}
                                        >
                                            <SelectValue
                                                placeholder={fiscalYearLabel}
                                            />
                                        </SelectTrigger>
                                        <FiscalYearSelectItems
                                            fiscalYears={fiscalYears}
                                            showFiscalYearStatus={
                                                showFiscalYearStatus
                                            }
                                            t={t}
                                        />
                                    </Select>
                                </div>
                                {onComparisonChange && (
                                    <div className="flex flex-col gap-1 md:w-[220px] md:shrink-0">
                                        <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                            <LabelText
                                                label={{
                                                    key: 'column.compare_fiscal_year',
                                                    fallback: 'Compare',
                                                }}
                                            />
                                        </span>
                                        <Select
                                            value={
                                                comparisonYearId
                                                    ? String(comparisonYearId)
                                                    : 'none'
                                            }
                                            onValueChange={onComparisonChange}
                                        >
                                            <SelectTrigger
                                                aria-label={compareYearLabel}
                                                className={
                                                    comparisonYearId
                                                        ? undefined
                                                        : 'text-muted-foreground'
                                                }
                                            >
                                                <SelectValue
                                                    placeholder={translateOr(
                                                        t,
                                                        'column.compare_with',
                                                        'Compare With...',
                                                    )}
                                                />
                                            </SelectTrigger>
                                            <ComparisonYearSelectItems
                                                fiscalYears={fiscalYears}
                                                selectedYearId={selectedYearId}
                                                t={t}
                                            />
                                        </Select>
                                    </div>
                                )}
                                {onBranchChange && (
                                    <div className="flex flex-col gap-1 md:w-[200px] md:shrink-0">
                                        <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                            <LabelText
                                                label={{
                                                    key: 'column.branch',
                                                    fallback: 'Branch',
                                                }}
                                            />
                                        </span>
                                        <AsyncSelect
                                            url="/api/branches"
                                            placeholder={translateOr(
                                                t,
                                                'column.all_branches',
                                                'All Branches',
                                            )}
                                            value={branchId ?? ''}
                                            onValueChange={onBranchChange}
                                            label={branchLabel}
                                        />
                                    </div>
                                )}
                                {onDepartmentChange && (
                                    <div className="flex flex-col gap-1 md:w-[200px] md:shrink-0">
                                        <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                            <LabelText
                                                label={{
                                                    key: 'column.department',
                                                    fallback: 'Department',
                                                }}
                                            />
                                        </span>
                                        <AsyncSelect
                                            url="/api/departments"
                                            placeholder={translateOr(
                                                t,
                                                'column.all_departments',
                                                'All Departments',
                                            )}
                                            value={departmentId ?? ''}
                                            onValueChange={onDepartmentChange}
                                            leadingOption={{
                                                value: 'none',
                                                label: translateOr(
                                                    t,
                                                    'column.without_department',
                                                    'Without Department',
                                                ),
                                            }}
                                            label={departmentLabel}
                                        />
                                    </div>
                                )}
                                {headerActions}
                            </div>

                            {hasSecondaryFilters && (
                                <Sheet
                                    open={mobileFiltersOpen}
                                    onOpenChange={setMobileFiltersOpen}
                                >
                                    <SheetContent
                                        side="right"
                                        className="w-[85vw] max-w-sm gap-0 overflow-y-auto p-0 sm:max-w-sm"
                                        data-testid="financial-mobile-filter-sheet"
                                    >
                                        <SheetHeader className="border-b border-border p-4 pr-12">
                                            <SheetTitle>
                                                {t('common.filter_modal.title')}
                                            </SheetTitle>
                                            <SheetDescription>
                                                {t(
                                                    'common.filter_modal.description',
                                                )}
                                            </SheetDescription>
                                        </SheetHeader>
                                        <div className="flex flex-col gap-4 p-4">
                                            {onComparisonChange && (
                                                <div className="flex flex-col gap-1.5">
                                                    <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                                        {compareYearLabel}
                                                    </span>
                                                    <Select
                                                        value={
                                                            comparisonYearId
                                                                ? String(
                                                                      comparisonYearId,
                                                                  )
                                                                : 'none'
                                                        }
                                                        onValueChange={
                                                            onComparisonChange
                                                        }
                                                    >
                                                        <SelectTrigger
                                                            aria-label={
                                                                compareYearLabel
                                                            }
                                                            className="h-11 w-full"
                                                        >
                                                            <SelectValue
                                                                placeholder={translateOr(
                                                                    t,
                                                                    'column.compare_with',
                                                                    'Compare With...',
                                                                )}
                                                            />
                                                        </SelectTrigger>
                                                        <ComparisonYearSelectItems
                                                            fiscalYears={
                                                                fiscalYears
                                                            }
                                                            selectedYearId={
                                                                selectedYearId
                                                            }
                                                            t={t}
                                                        />
                                                    </Select>
                                                </div>
                                            )}
                                            {onBranchChange && (
                                                <div className="flex flex-col gap-1.5">
                                                    <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                                        {branchLabel}
                                                    </span>
                                                    <AsyncSelect
                                                        url="/api/branches"
                                                        placeholder={translateOr(
                                                            t,
                                                            'column.all_branches',
                                                            'All Branches',
                                                        )}
                                                        value={branchId ?? ''}
                                                        onValueChange={
                                                            onBranchChange
                                                        }
                                                        label={branchLabel}
                                                        className="h-11"
                                                    />
                                                </div>
                                            )}
                                            {onDepartmentChange && (
                                                <div className="flex flex-col gap-1.5">
                                                    <span className="text-xs font-medium whitespace-nowrap text-muted-foreground">
                                                        {departmentLabel}
                                                    </span>
                                                    <AsyncSelect
                                                        url="/api/departments"
                                                        placeholder={translateOr(
                                                            t,
                                                            'column.all_departments',
                                                            'All Departments',
                                                        )}
                                                        value={
                                                            departmentId ?? ''
                                                        }
                                                        onValueChange={
                                                            onDepartmentChange
                                                        }
                                                        leadingOption={{
                                                            value: 'none',
                                                            label: translateOr(
                                                                t,
                                                                'column.without_department',
                                                                'Without Department',
                                                            ),
                                                        }}
                                                        label={departmentLabel}
                                                        className="h-11"
                                                    />
                                                </div>
                                            )}
                                        </div>
                                        <div className="border-t border-border p-4">
                                            <SheetClose asChild>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    className="h-11 w-full"
                                                >
                                                    {t('common.close')}
                                                </Button>
                                            </SheetClose>
                                        </div>
                                    </SheetContent>
                                </Sheet>
                            )}
                        </>
                    }
                />

                {preContent}
                {children}
            </div>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{title}</title>
            </Helmet>

            {content}
        </AppLayout>
    );
}
