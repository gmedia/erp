'use client';

import { ApprovalHistoryTimeline } from '@/components/approvals/ApprovalHistoryTimeline';
import { AssetProfileTabSelect } from '@/components/assets/AssetProfileTabSelect';
import { PageHeader } from '@/components/common/PageHeader';
import { EntityStateActions } from '@/components/pipeline/EntityStateActions';
import { EntityStateTimeline } from '@/components/pipeline/EntityStateTimeline';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { Separator } from '@/components/ui/separator';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import {
    Asset,
    AssetDepreciationLine,
    AssetMovement,
    AssetStocktakeItem,
} from '@/types/asset';
import { type AssetMaintenance } from '@/types/asset-maintenance';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { LucideIcon } from 'lucide-react';
import {
    Activity,
    AlertCircle,
    Barcode,
    Building2,
    Calendar,
    CalendarDays,
    CircleDollarSign,
    ClipboardCheck,
    Clock,
    Hash,
    History,
    Info,
    Loader2,
    MapPin,
    Package,
    Printer,
    Settings,
    ShieldCheck,
    TrendingDown,
    User,
    Wrench,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useCallback, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useParams } from 'react-router-dom';

type ProfileTabValue =
    | 'summary'
    | 'movements'
    | 'maintenance'
    | 'stocktake'
    | 'depreciation'
    | 'timeline'
    | 'approvals';

const PROFILE_TAB_OPTIONS: {
    value: ProfileTabValue;
    icon: LucideIcon;
    labelKey: string;
}[] = [
    { value: 'summary', icon: Info, labelKey: 'tab_summary' },
    { value: 'movements', icon: History, labelKey: 'tab_movements' },
    { value: 'maintenance', icon: Wrench, labelKey: 'tab_maintenance' },
    { value: 'stocktake', icon: ClipboardCheck, labelKey: 'tab_stocktake' },
    { value: 'depreciation', icon: TrendingDown, labelKey: 'tab_depreciation' },
    { value: 'timeline', icon: History, labelKey: 'tab_timeline' },
    { value: 'approvals', icon: History, labelKey: 'tab_approvals' },
];

const HISTORY_RIGHT_ALIGNED_COLUMNS = new Set([
    'col_cost',
    'col_amount',
    'col_accum_after',
    'col_book_value',
]);

function HistoryTableHeader({ columnKeys }: { columnKeys: string[] }) {
    const { t } = useTranslation();

    return (
        <TableHeader>
            <TableRow className="bg-muted/50">
                {columnKeys.map((key) => (
                    <TableHead
                        key={key}
                        className={
                            HISTORY_RIGHT_ALIGNED_COLUMNS.has(key)
                                ? 'text-right'
                                : undefined
                        }
                    >
                        {t(`assets.profile.${key}`)}
                    </TableHead>
                ))}
            </TableRow>
        </TableHeader>
    );
}

function HistoryEmptyState({
    icon: Icon,
    title,
    hint,
}: {
    icon: LucideIcon;
    title: string;
    hint: string;
}) {
    return (
        <div className="flex flex-col items-center justify-center py-16 text-center">
            <div className="mb-4 rounded-full bg-muted p-4">
                <Icon className="h-8 w-8 text-muted-foreground" />
            </div>
            <h3 className="mb-1 text-lg font-medium">{title}</h3>
            <p className="max-w-sm text-sm text-muted-foreground">{hint}</p>
        </div>
    );
}

export default function AssetProfile() {
    const { t } = useTranslation();
    const { id } = useParams<{ id: string }>();
    const [timelineKey, setTimelineKey] = useState(Date.now());
    const [activeTab, setActiveTab] = useState<ProfileTabValue>('summary');
    const handleTabChange = useCallback((value: string) => {
        const next = PROFILE_TAB_OPTIONS.find(
            (option) => option.value === value,
        );
        if (next) {
            setActiveTab(next.value);
        }
    }, []);
    const queryClient = useQueryClient();

    const {
        data: assetData,
        isLoading,
        error,
    } = useQuery({
        queryKey: ['asset-profile', id],
        queryFn: async () => {
            const res = await axios.get(`/api/assets/${id}/profile`);
            return res.data;
        },
        enabled: !!id,
    });

    const item: Asset = assetData?.asset?.data;

    const handleStateChange = useCallback(() => {
        setTimelineKey(Date.now());
        void queryClient.invalidateQueries({ queryKey: ['asset-profile', id] });
    }, [queryClient, id]);

    const formatDate = (dateString: string | null) => {
        return formatDateByRegionalSettings(dateString, {
            fallback: 'N/A',
        });
    };

    const formatCurrency = (value: string | number) => {
        return formatCurrencyByRegionalSettings(value, {
            locale: FORMAT_LOCALE,
            currency: item?.currency || undefined,
            minimumFractionDigits: 0,
        });
    };

    const translateKey = (key: string, fallback: string) => {
        const translated = t(key);

        return translated === key ? fallback : translated;
    };

    if (isLoading || !item) {
        return (
            <AppLayout
                breadcrumbs={[
                    { title: t('page.assets.title'), href: '/assets' },
                    { title: t('common.loading'), href: '#' },
                ]}
            >
                <div className="flex min-h-[50vh] items-center justify-center">
                    <Loader2 className="h-8 w-8 animate-spin text-muted-foreground" />
                </div>
            </AppLayout>
        );
    }

    if (error) {
        return (
            <AppLayout
                breadcrumbs={[
                    { title: t('page.assets.title'), href: '/assets' },
                    { title: t('common.error'), href: '#' },
                ]}
            >
                <div className="flex min-h-[50vh] items-center justify-center">
                    <p className="text-destructive">
                        {t('assets.profile.failed_to_load')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const getDepreciationProgress = () => {
        const purchaseCost = Number(item.purchase_cost) || 0;
        const accumulatedDep = Number(item.accumulated_depreciation) || 0;
        if (purchaseCost === 0) return 0;
        return Math.min((accumulatedDep / purchaseCost) * 100, 100);
    };

    const handlePrint = () => {
        const printWindow = window.open('', '_blank');
        if (!printWindow) return;

        const qrSvg = document.querySelector('.qr-code-svg');
        const deepLinkSvg = document.querySelector('.qr-code-deeplink-svg');
        const printDocument = printWindow.document;

        const title = printDocument.createElement('title');
        title.textContent = t('assets.profile.print_qr_title', {
            code: item.asset_code,
        });

        const style = printDocument.createElement('style');
        style.textContent = `
            body {
                font-family: system-ui, -apple-system, sans-serif;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                height: 100vh;
                margin: 0;
                text-align: center;
            }
            .container {
                border: 2px solid #eee;
                padding: 40px;
                border-radius: 20px;
            }
            .qr-pair {
                display: flex;
                gap: 32px;
                justify-content: center;
            }
            .qr-item {
                display: flex;
                flex-direction: column;
                align-items: center;
            }
            .qr-wrapper svg {
                width: 200px;
                height: 200px;
            }
            .qr-label {
                margin-top: 8px;
                font-size: 14px;
                color: #666;
            }
            .info {
                margin-top: 20px;
            }
            .code {
                font-size: 24px;
                font-weight: bold;
                font-family: monospace;
                margin: 10px 0;
            }
            .name {
                font-size: 18px;
                color: #666;
            }
            @media print {
                body { height: auto; }
                .container { border: none; }
            }
        `;

        printDocument.head.replaceChildren(title, style);
        // DOM dibangun dengan createElement + textContent (bukan innerHTML) agar kode/nama
        // aset tidak pernah diparse sebagai HTML di jendela cetak (anti stored DOM XSS).
        const createElement = (
            tag: string,
            className?: string,
            text?: string,
        ): HTMLElement => {
            const element = printDocument.createElement(tag);
            if (className) element.className = className;
            if (text !== undefined) element.textContent = text;
            return element;
        };

        const createQrItem = (
            source: Element | null,
            label: string,
        ): HTMLElement => {
            const wrapper = createElement('div', 'qr-wrapper');
            if (source) {
                wrapper.append(printDocument.importNode(source, true));
            }
            const itemElement = createElement('div', 'qr-item');
            itemElement.append(
                wrapper,
                createElement('div', 'qr-label', label),
            );
            return itemElement;
        };

        const pair = createElement('div', 'qr-pair');
        pair.append(createQrItem(qrSvg, t('assets.profile.qr_web_label')));
        if (deepLinkSvg !== null) {
            pair.append(
                createQrItem(
                    deepLinkSvg,
                    t('assets.profile.qr_deeplink_label'),
                ),
            );
        }

        const info = createElement('div', 'info');
        info.append(
            createElement('div', 'code', String(item.asset_code ?? '')),
            createElement('div', 'name', String(item.name ?? '')),
        );

        const container = createElement('div', 'container');
        container.append(pair, info);

        printDocument.body.replaceChildren(container);

        setTimeout(() => {
            printWindow.print();
            printWindow.close();
        }, 500);
    };

    const breadcrumbs = [
        { title: t('page.assets.title'), href: '/assets' },
        { title: item.asset_code, href: '#' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{`${t('assets.profile.title')} - ${item.asset_code}`}</title>
            </Helmet>

            <div className="flex flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title={item.name}
                    meta={
                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <Badge
                                variant="outline"
                                className="font-mono text-xs"
                            >
                                {item.asset_code}
                            </Badge>
                            <span className="inline-flex items-center gap-1">
                                <Package className="h-3.5 w-3.5" />
                                {item.category?.name ||
                                    t('assets.profile.uncategorized')}
                            </span>
                            <span className="hidden text-muted-foreground sm:inline">
                                ·
                            </span>
                            <span className="inline-flex items-center gap-1">
                                <Settings className="h-3.5 w-3.5" />
                                {item.model?.model_name ||
                                    t('assets.profile.generic_model')}
                            </span>
                            {item.model?.manufacturer ? (
                                <>
                                    <span className="hidden text-muted-foreground sm:inline">
                                        ·
                                    </span>
                                    <span>{item.model.manufacturer}</span>
                                </>
                            ) : null}
                        </div>
                    }
                    actions={
                        <>
                            {item.qrcode_url ? (
                                <div className="flex items-center gap-2">
                                    <div className="flex flex-col items-center gap-0.5">
                                        <div className="rounded-md border bg-background p-1">
                                            <QRCodeSVG
                                                value={item.qrcode_url || ''}
                                                size={56}
                                                level="H"
                                                className="qr-code-svg h-14 w-14"
                                            />
                                        </div>
                                        <span className="text-[10px] leading-none text-muted-foreground">
                                            {t('assets.profile.qr_web_label')}
                                        </span>
                                    </div>
                                    {item.qrcode_deep_link ? (
                                        <div className="flex flex-col items-center gap-0.5">
                                            <div className="rounded-md border bg-background p-1">
                                                <QRCodeSVG
                                                    value={
                                                        item.qrcode_deep_link
                                                    }
                                                    size={56}
                                                    level="M"
                                                    className="qr-code-deeplink-svg h-14 w-14"
                                                />
                                            </div>
                                            <span className="text-[10px] leading-none text-muted-foreground">
                                                {t(
                                                    'assets.profile.qr_deeplink_label',
                                                )}
                                            </span>
                                        </div>
                                    ) : null}
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="h-8 gap-1.5 text-xs"
                                        onClick={handlePrint}
                                    >
                                        <Printer className="h-3.5 w-3.5" />
                                        {t('assets.profile.print_qr')}
                                    </Button>
                                </div>
                            ) : null}
                            <EntityStateActions
                                entityType="asset"
                                entityId={item.ulid}
                                onStateChange={handleStateChange}
                            />
                        </>
                    }
                />

                <Tabs
                    value={activeTab}
                    onValueChange={handleTabChange}
                    className="w-full"
                >
                    <div className="mb-2 sm:hidden">
                        <AssetProfileTabSelect
                            options={PROFILE_TAB_OPTIONS}
                            value={activeTab}
                            onValueChange={handleTabChange}
                        />
                    </div>
                    <TabsList
                        scrollHint
                        className="mb-2 flex !h-auto w-full flex-nowrap justify-start gap-1 overflow-x-auto bg-muted/50 p-1 max-sm:hidden sm:grid sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-7 [&>[data-slot=tabs-trigger]]:shrink-0"
                    >
                        <TabsTrigger
                            value="summary"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <Info className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_summary')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="movements"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <History className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_movements')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="maintenance"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <Wrench className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_maintenance')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="stocktake"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <ClipboardCheck className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_stocktake')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="depreciation"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <TrendingDown className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_depreciation')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="timeline"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <History className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_timeline')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="approvals"
                            className="gap-1.5 text-xs data-[state=active]:bg-background data-[state=active]:shadow-sm sm:text-sm"
                        >
                            <History className="hidden h-3.5 w-3.5 sm:block" />
                            {t('assets.profile.tab_approvals')}
                        </TabsTrigger>
                    </TabsList>

                    {/* Summary Tab */}
                    <TabsContent value="summary" className="mt-3 space-y-4">
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                            {/* General Information */}
                            <Card
                                className="group transition-all duration-200 hover:border-primary/30 hover:shadow-md"
                                data-testid="summary-general-info"
                            >
                                <CardHeader className="px-4 py-3">
                                    <CardTitle className="flex items-center gap-2 text-sm font-medium">
                                        <Info className="h-4 w-4 text-info" />
                                        <span>
                                            {t(
                                                'assets.profile.general_information',
                                            )}
                                        </span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3 px-4 pb-4">
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <Hash className="h-3.5 w-3.5" />
                                            {t('assets.profile.serial_number')}
                                        </span>
                                        <span className="font-mono font-medium">
                                            {item.serial_number || '-'}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <Barcode className="h-3.5 w-3.5" />
                                            {t('assets.profile.barcode')}
                                        </span>
                                        <span className="font-mono font-medium">
                                            {item.barcode || '-'}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <CalendarDays className="h-3.5 w-3.5" />
                                            {t('assets.profile.purchase_date')}
                                        </span>
                                        <span className="font-medium">
                                            {formatDate(item.purchase_date)}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <ShieldCheck className="h-3.5 w-3.5" />
                                            {t('assets.profile.warranty_until')}
                                        </span>
                                        <span className="font-medium">
                                            {formatDate(item.warranty_end_date)}
                                        </span>
                                    </div>
                                </CardContent>
                            </Card>

                            {/* Location & Assignment */}
                            <Card
                                className="group transition-all duration-200 hover:border-primary/30 hover:shadow-md"
                                data-testid="summary-location-info"
                            >
                                <CardHeader className="px-4 py-3">
                                    <CardTitle className="flex items-center gap-2 text-sm font-medium">
                                        <MapPin className="h-4 w-4 text-success" />
                                        <span>
                                            {t(
                                                'assets.profile.current_location_pic',
                                            )}
                                        </span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3 px-4 pb-4">
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <Building2 className="h-3.5 w-3.5" />
                                            {t('assets.profile.branch')}
                                        </span>
                                        <span
                                            className="font-medium"
                                            data-testid="asset-branch"
                                        >
                                            {item.branch?.name || '-'}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <MapPin className="h-3.5 w-3.5" />
                                            {t('assets.profile.location')}
                                        </span>
                                        <span
                                            className="font-medium"
                                            data-testid="asset-location"
                                        >
                                            {item.location?.name || '-'}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <Activity className="h-3.5 w-3.5" />
                                            {t('assets.profile.department')}
                                        </span>
                                        <span
                                            className="font-medium"
                                            data-testid="asset-department"
                                        >
                                            {item.department?.name || '-'}
                                        </span>
                                    </div>
                                    <Separator />
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="flex items-center gap-2 text-muted-foreground">
                                            <User className="h-3.5 w-3.5" />
                                            {t(
                                                'assets.profile.person_in_charge',
                                            )}
                                        </span>
                                        <Badge
                                            variant="outline"
                                            className="font-medium"
                                            data-testid="asset-employee"
                                        >
                                            {item.employee?.name ||
                                                t('assets.profile.unassigned')}
                                        </Badge>
                                    </div>
                                </CardContent>
                            </Card>

                            {/* Financial Summary - Enhanced */}
                            <Card
                                className="group transition-all duration-200 hover:border-primary/30 hover:shadow-md"
                                data-testid="summary-financial-info"
                            >
                                <CardHeader className="px-4 py-3">
                                    <CardTitle className="flex items-center gap-2 text-sm font-medium">
                                        <CircleDollarSign className="h-4 w-4 text-warning" />
                                        <span>
                                            {t(
                                                'assets.profile.financial_summary',
                                            )}
                                        </span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-3 px-4 pb-4">
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="text-muted-foreground">
                                            {t('assets.profile.purchase_cost')}
                                        </span>
                                        <span className="font-semibold">
                                            {formatCurrency(item.purchase_cost)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between text-sm">
                                        <span className="text-muted-foreground">
                                            {t('assets.profile.useful_life')}
                                        </span>
                                        <span className="font-medium">
                                            {t('assets.profile.months', {
                                                count: String(
                                                    item.useful_life_months,
                                                ),
                                            })}
                                        </span>
                                    </div>
                                    <Separator />
                                    {/* Depreciation Progress */}
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between text-xs">
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'assets.profile.depreciation_progress',
                                                )}
                                            </span>
                                            <span className="font-medium">
                                                {getDepreciationProgress().toFixed(
                                                    1,
                                                )}
                                                %
                                            </span>
                                        </div>
                                        <Progress
                                            value={getDepreciationProgress()}
                                            className="h-2"
                                        />
                                        <div className="flex items-center justify-between text-xs text-muted-foreground">
                                            <span>
                                                {t(
                                                    'assets.profile.accumulated',
                                                    {
                                                        amount: formatCurrency(
                                                            item.accumulated_depreciation,
                                                        ),
                                                    },
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                    <Separator />
                                    {/* Book Value Highlight */}
                                    <div className="rounded-lg bg-primary/5 p-3">
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-muted-foreground">
                                                {t(
                                                    'assets.profile.current_book_value',
                                                )}
                                            </span>
                                            <span className="text-lg font-bold text-primary">
                                                {formatCurrency(
                                                    item.book_value,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        {item.notes && (
                            <Card className="transition-all duration-200 hover:shadow-md">
                                <CardHeader className="px-4 py-3">
                                    <CardTitle className="flex items-center gap-2 text-sm font-medium">
                                        <Info className="h-4 w-4 text-muted-foreground" />
                                        <span>{t('assets.profile.notes')}</span>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="px-4 pb-4">
                                    <p className="text-sm leading-relaxed whitespace-pre-wrap text-muted-foreground">
                                        {item.notes}
                                    </p>
                                </CardContent>
                            </Card>
                        )}
                    </TabsContent>

                    {/* Movements Tab */}
                    <TabsContent value="movements" className="mt-3">
                        <Card className="overflow-hidden">
                            <CardContent className="p-0">
                                {item.movements?.length ? (
                                    <Table>
                                        <HistoryTableHeader
                                            columnKeys={[
                                                'col_type',
                                                'col_date',
                                                'col_origin',
                                                'col_destination',
                                                'col_ref_notes',
                                                'col_pic',
                                            ]}
                                        />
                                        <TableBody>
                                            {item.movements?.map(
                                                (m: AssetMovement) => (
                                                    <TableRow
                                                        key={m.id}
                                                        className="hover:bg-muted/30"
                                                    >
                                                        <TableCell>
                                                            <Badge
                                                                variant="outline"
                                                                className="font-medium capitalize"
                                                            >
                                                                {translateKey(
                                                                    `movement_type.${m.movement_type}`,
                                                                    m.movement_type,
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell className="text-sm whitespace-nowrap">
                                                            {formatDate(
                                                                m.moved_at ||
                                                                    null,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-xs">
                                                            {m.from_branch && (
                                                                <div className="font-medium">
                                                                    {
                                                                        m
                                                                            .from_branch
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                            {m.from_location && (
                                                                <div className="text-muted-foreground">
                                                                    {
                                                                        m
                                                                            .from_location
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                            {m.from_employee && (
                                                                <div className="text-primary">
                                                                    {
                                                                        m
                                                                            .from_employee
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-xs">
                                                            {m.to_branch && (
                                                                <div className="font-medium">
                                                                    {
                                                                        m
                                                                            .to_branch
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                            {m.to_location && (
                                                                <div className="text-muted-foreground">
                                                                    {
                                                                        m
                                                                            .to_location
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                            {m.to_employee && (
                                                                <div className="text-primary">
                                                                    {
                                                                        m
                                                                            .to_employee
                                                                            .name
                                                                    }
                                                                </div>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="max-w-[200px]">
                                                            {m.reference && (
                                                                <div className="text-xs font-semibold">
                                                                    {
                                                                        m.reference
                                                                    }
                                                                </div>
                                                            )}
                                                            {m.notes && (
                                                                <div className="truncate text-xs text-muted-foreground">
                                                                    {m.notes}
                                                                </div>
                                                            )}
                                                            {m.movement_type ===
                                                                'dispose' && (
                                                                <div className="mt-1 text-xs">
                                                                    {m.sale_amount ? (
                                                                        <span>
                                                                            {t(
                                                                                'assets.disposal.saleValue',
                                                                                {
                                                                                    amount: formatCurrencyByRegionalSettings(
                                                                                        m.sale_amount,
                                                                                    ),
                                                                                },
                                                                            )}
                                                                        </span>
                                                                    ) : (
                                                                        <span className="text-muted-foreground">
                                                                            {t(
                                                                                'assets.disposal.noSale',
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                    {m.disposal_journal_id ? (
                                                                        <a
                                                                            href={
                                                                                m.disposal_journal_number
                                                                                    ? `/journal-entries?search=${encodeURIComponent(m.disposal_journal_number)}`
                                                                                    : '/journal-entries'
                                                                            }
                                                                            className="ml-2 text-primary underline"
                                                                            data-testid="disposal-journal-link"
                                                                            data-journal-id={
                                                                                m.disposal_journal_id
                                                                            }
                                                                        >
                                                                            {t(
                                                                                'assets.disposal.viewJournal',
                                                                            )}
                                                                        </a>
                                                                    ) : (
                                                                        <span
                                                                            className="ml-2 text-muted-foreground"
                                                                            data-testid="disposal-no-journal"
                                                                        >
                                                                            {t(
                                                                                'assets.disposal.noJournal',
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-xs whitespace-nowrap">
                                                            {m.created_by}
                                                        </TableCell>
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <HistoryEmptyState
                                        icon={History}
                                        title={t(
                                            'assets.profile.movements_empty_title',
                                        )}
                                        hint={t(
                                            'assets.profile.movements_empty_hint',
                                        )}
                                    />
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* Maintenance Tab */}
                    <TabsContent value="maintenance" className="mt-3">
                        <Card className="overflow-hidden">
                            <CardContent className="p-0">
                                {item.maintenances?.length ? (
                                    <Table>
                                        <HistoryTableHeader
                                            columnKeys={[
                                                'col_type',
                                                'col_status',
                                                'col_date',
                                                'col_supplier',
                                                'col_cost',
                                                'col_notes',
                                            ]}
                                        />
                                        <TableBody>
                                            {item.maintenances?.map(
                                                (m: AssetMaintenance) => (
                                                    <TableRow
                                                        key={m.id}
                                                        className="hover:bg-muted/30"
                                                    >
                                                        <TableCell>
                                                            <Badge
                                                                variant="outline"
                                                                className="font-medium capitalize"
                                                            >
                                                                {translateKey(
                                                                    `form_fields.asset_maintenances.maintenance_type_${m.maintenance_type}`,
                                                                    m.maintenance_type,
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={
                                                                    m.status ===
                                                                    'completed'
                                                                        ? 'default'
                                                                        : 'secondary'
                                                                }
                                                                className="capitalize"
                                                            >
                                                                {translateKey(
                                                                    `status.${m.status}`,
                                                                    m.status,
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell className="text-xs whitespace-nowrap">
                                                            <div className="flex items-center gap-1">
                                                                <Calendar className="h-3 w-3 text-muted-foreground" />
                                                                {formatDate(
                                                                    m.scheduled_at,
                                                                )}
                                                            </div>
                                                            {m.performed_at && (
                                                                <div className="mt-1 flex items-center gap-1 text-muted-foreground">
                                                                    <Clock className="h-3 w-3" />
                                                                    {formatDate(
                                                                        m.performed_at,
                                                                    )}
                                                                </div>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-sm">
                                                            {m.supplier || '-'}
                                                        </TableCell>
                                                        <TableCell className="text-right font-medium">
                                                            {formatCurrency(
                                                                m.cost,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="max-w-[200px] truncate text-xs text-muted-foreground">
                                                            {m.notes}
                                                        </TableCell>
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <HistoryEmptyState
                                        icon={Wrench}
                                        title={t(
                                            'assets.profile.maintenance_empty_title',
                                        )}
                                        hint={t(
                                            'assets.profile.maintenance_empty_hint',
                                        )}
                                    />
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* Stocktake Tab */}
                    <TabsContent value="stocktake" className="mt-3">
                        <Card className="overflow-hidden">
                            <CardContent className="p-0">
                                {item.stocktake_items?.length ? (
                                    <Table>
                                        <HistoryTableHeader
                                            columnKeys={[
                                                'col_reference',
                                                'col_date',
                                                'col_branch',
                                                'col_expect_found',
                                                'col_result',
                                                'col_notes',
                                            ]}
                                        />
                                        <TableBody>
                                            {item.stocktake_items?.map(
                                                (s: AssetStocktakeItem) => (
                                                    <TableRow
                                                        key={s.id}
                                                        className="hover:bg-muted/30"
                                                    >
                                                        <TableCell className="font-mono font-medium">
                                                            {
                                                                s.stocktake_reference
                                                            }
                                                        </TableCell>
                                                        <TableCell className="text-sm whitespace-nowrap">
                                                            {s.stocktake_date}
                                                        </TableCell>
                                                        <TableCell>
                                                            {s.branch}
                                                        </TableCell>
                                                        <TableCell className="text-xs">
                                                            <div className="flex items-center gap-1 text-muted-foreground">
                                                                <AlertCircle className="h-3 w-3" />
                                                                {
                                                                    s.expected_location
                                                                }
                                                            </div>
                                                            <div className="mt-1 flex items-center gap-1 font-medium text-primary">
                                                                <MapPin className="h-3 w-3" />
                                                                {
                                                                    s.found_location
                                                                }
                                                            </div>
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={
                                                                    s.result ===
                                                                    'found'
                                                                        ? 'default'
                                                                        : 'destructive'
                                                                }
                                                                className="capitalize"
                                                            >
                                                                {translateKey(
                                                                    `status.${s.result}`,
                                                                    String(
                                                                        s.result ??
                                                                            '',
                                                                    ),
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                        <TableCell className="max-w-[200px] truncate text-xs text-muted-foreground">
                                                            {s.notes}
                                                        </TableCell>
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <HistoryEmptyState
                                        icon={ClipboardCheck}
                                        title={t(
                                            'assets.profile.stocktake_empty_title',
                                        )}
                                        hint={t(
                                            'assets.profile.stocktake_empty_hint',
                                        )}
                                    />
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* Depreciation Tab */}
                    <TabsContent value="depreciation" className="mt-3">
                        <Card className="overflow-hidden">
                            <CardContent className="p-0">
                                {item.depreciation_lines?.length ? (
                                    <Table>
                                        <HistoryTableHeader
                                            columnKeys={[
                                                'col_period',
                                                'col_fy',
                                                'col_amount',
                                                'col_accum_after',
                                                'col_book_value',
                                                'col_status',
                                            ]}
                                        />
                                        <TableBody>
                                            {item.depreciation_lines?.map(
                                                (d: AssetDepreciationLine) => (
                                                    <TableRow
                                                        key={d.id}
                                                        className="hover:bg-muted/30"
                                                    >
                                                        <TableCell className="font-mono text-sm">
                                                            {d.period}
                                                        </TableCell>
                                                        <TableCell className="text-sm">
                                                            {d.fiscal_year}
                                                        </TableCell>
                                                        <TableCell className="text-right font-medium">
                                                            {formatCurrency(
                                                                d.amount || 0,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right text-sm text-muted-foreground">
                                                            {formatCurrency(
                                                                d.accumulated_after ||
                                                                    0,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right font-semibold text-primary">
                                                            {formatCurrency(
                                                                d.book_value_after ||
                                                                    0,
                                                            )}
                                                        </TableCell>
                                                        <TableCell>
                                                            <Badge
                                                                variant={
                                                                    d.status ===
                                                                    'posted'
                                                                        ? 'default'
                                                                        : 'outline'
                                                                }
                                                                className="text-xs capitalize"
                                                            >
                                                                {translateKey(
                                                                    `status.${d.status}`,
                                                                    d.status,
                                                                )}
                                                            </Badge>
                                                        </TableCell>
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>
                                ) : (
                                    <HistoryEmptyState
                                        icon={TrendingDown}
                                        title={t(
                                            'assets.profile.depreciation_empty_title',
                                        )}
                                        hint={t(
                                            'assets.profile.depreciation_empty_hint',
                                        )}
                                    />
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* Timeline Tab */}
                    <TabsContent value="timeline" className="mt-3">
                        <EntityStateTimeline
                            key={timelineKey}
                            entityType="asset"
                            entityId={item.ulid}
                        />
                    </TabsContent>

                    {/* Approvals Tab */}
                    <TabsContent value="approvals" className="mt-3">
                        <ApprovalHistoryTimeline
                            entityType="asset"
                            entityId={item.ulid}
                        />
                    </TabsContent>
                </Tabs>
            </div>
        </AppLayout>
    );
}
