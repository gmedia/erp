'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { ViewField } from '@/components/common/ViewField';
import { SalesPromotionCouponsSection } from '@/components/sales-promotions/SalesPromotionCouponsSection';
import { SalesPromotionFormDialog } from '@/components/sales-promotions/SalesPromotionFormDialog';
import { SalesPromotionRedemptionsSection } from '@/components/sales-promotions/SalesPromotionRedemptionsSection';
import { SalesPromotionTargetsSection } from '@/components/sales-promotions/SalesPromotionTargetsSection';
import {
    PROMOTION_STATUS_VARIANT,
    promotionDiscountText,
    promotionWindowText,
} from '@/components/sales-promotions/display';
import {
    promotionStatus,
    type SalesPromotion,
} from '@/components/sales-promotions/types';
import {
    useSalesPromotionDetail,
    useSalesPromotionMutations,
} from '@/components/sales-promotions/useSalesPromotions';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useCanonicalUlidRedirect } from '@/hooks/useCanonicalUlidRedirect';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateTime } from '@/utils/formatters';
import { ArrowLeft } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useParams } from 'react-router-dom';

function yesNo(value: boolean, yes: string, no: string): string {
    return value ? yes : no;
}

export default function SalesPromotionDetailPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const { ulid } = useParams<{ ulid: string }>();
    const query = useSalesPromotionDetail(ulid);
    const { update, remove } = useSalesPromotionMutations();
    const [editOpen, setEditOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);

    const promotion = query.data;

    useCanonicalUlidRedirect(
        ulid,
        promotion?.ulid,
        (canonicalUlid) => `/sales-promotions/${canonicalUlid}`,
    );

    const canEdit = can('sales_promotion.edit');
    const canDelete = can('sales_promotion.delete');

    const breadcrumbs = [
        {
            title: t('sales_promotions.title'),
            href: '/sales-promotions',
        },
        {
            title: promotion?.code ?? t('sales_promotions.detail.title'),
            href: `/sales-promotions/${promotion?.ulid ?? ulid ?? ''}`,
        },
    ];

    if (query.isLoading) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4">
                    <p className="text-sm text-muted-foreground">
                        {t('sales_promotions.detail.loading')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    if (query.isError || !promotion) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="space-y-3 p-4">
                    <PageBanner
                        tone="destructive"
                        title={t('sales_promotions.detail.load_error')}
                    />
                    <Button variant="secondary" asChild>
                        <Link to="/sales-promotions">
                            <ArrowLeft className="size-3.5" />
                            {t('sales_promotions.action.back')}
                        </Link>
                    </Button>
                </div>
            </AppLayout>
        );
    }

    const status = promotionStatus(promotion);
    const statusBadge = (
        <Badge variant={PROMOTION_STATUS_VARIANT[status]}>
            {t(`sales_promotions.status.${status}`)}
        </Badge>
    );
    const usage =
        promotion.max_total_uses !== null
            ? t('sales_promotions.usage.used_of_max', {
                  used: String(promotion.used_count),
                  max: String(promotion.max_total_uses),
              })
            : t('sales_promotions.usage.used', {
                  used: String(promotion.used_count),
              });

    return (
        <>
            <Helmet>
                <title>{`${promotion.code} - ${t('sales_promotions.title')}`}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={promotion.name}
                        description={t('sales_promotions.detail.description')}
                        actions={
                            <div className="flex flex-wrap gap-2">
                                <Button variant="secondary" asChild>
                                    <Link to="/sales-promotions">
                                        <ArrowLeft className="size-3.5" />
                                        {t('sales_promotions.action.back')}
                                    </Link>
                                </Button>
                                {canEdit ? (
                                    <Button
                                        type="button"
                                        onClick={() => setEditOpen(true)}
                                    >
                                        {t('sales_promotions.action.edit')}
                                    </Button>
                                ) : null}
                                {canDelete ? (
                                    <Button
                                        type="button"
                                        variant="destructive-soft"
                                        onClick={() => setDeleteOpen(true)}
                                    >
                                        {t('sales_promotions.action.delete')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />

                    <Tabs defaultValue="overview" className="w-full">
                        <TabsList scrollHint className="max-w-full">
                            <TabsTrigger value="overview">
                                {t('sales_promotions.detail.overview')}
                            </TabsTrigger>
                            <TabsTrigger value="targets">
                                {t('sales_promotions.detail.targets')}
                            </TabsTrigger>
                            <TabsTrigger value="coupons">
                                {t('sales_promotions.detail.coupons')}
                            </TabsTrigger>
                            <TabsTrigger value="redemptions">
                                {t('sales_promotions.detail.redemptions')}
                            </TabsTrigger>
                        </TabsList>

                        <TabsContent value="overview">
                            <Card className="gap-3 py-4">
                                <CardHeader className="px-4">
                                    <CardTitle className="text-base">
                                        {promotion.code}
                                    </CardTitle>
                                    <CardDescription>
                                        {t('sales_promotions.detail.overview')}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="grid gap-3 px-4 sm:grid-cols-2 lg:grid-cols-3">
                                    <ViewField
                                        label={t(
                                            'sales_promotions.column.status',
                                        )}
                                        value={statusBadge}
                                    />
                                    <ViewField
                                        label={t('sales_promotions.form.code')}
                                        value={promotion.code}
                                    />
                                    <ViewField
                                        label={t('sales_promotions.form.name')}
                                        value={promotion.name}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.form.discount_type',
                                        )}
                                        value={t(
                                            `sales_promotions.type.${promotion.discount_type}`,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.column.discount',
                                        )}
                                        value={promotionDiscountText(promotion)}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.form.min_subtotal',
                                        )}
                                        value={formatCurrency(
                                            promotion.min_subtotal,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.form.applies_to',
                                        )}
                                        value={t(
                                            `sales_promotions.applies.${promotion.applies_to}`,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.window',
                                        )}
                                        value={promotionWindowText(
                                            promotion,
                                            t(
                                                'sales_promotions.detail.no_window',
                                            ),
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.usage',
                                        )}
                                        value={usage}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.priority',
                                        )}
                                        value={String(promotion.priority)}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.stackable',
                                        )}
                                        value={yesNo(
                                            promotion.is_stackable,
                                            t('sales_promotions.yes'),
                                            t('sales_promotions.no'),
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.requires_coupon',
                                        )}
                                        value={yesNo(
                                            promotion.requires_coupon,
                                            t('sales_promotions.yes'),
                                            t('sales_promotions.no'),
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.branch',
                                        )}
                                        value={
                                            promotion.branch?.name ??
                                            t('sales_promotions.branch_all')
                                        }
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.created_by',
                                        )}
                                        value={promotion.creator?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.updated_by',
                                        )}
                                        value={promotion.updater?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.form.description',
                                        )}
                                        value={promotion.description ?? '—'}
                                        className="sm:col-span-2 lg:col-span-3"
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.created_at',
                                        )}
                                        value={formatDateTime(
                                            promotion.created_at,
                                            { fallback: '—' },
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'sales_promotions.detail.updated_at',
                                        )}
                                        value={formatDateTime(
                                            promotion.updated_at,
                                            { fallback: '—' },
                                        )}
                                    />
                                </CardContent>
                            </Card>
                        </TabsContent>

                        <TabsContent value="targets">
                            <SalesPromotionTargetsSection
                                promotion={promotion}
                                canEdit={canEdit}
                                isSaving={update.isPending}
                                onSaveTargets={(targets) =>
                                    update.mutate({
                                        ulid: promotion.ulid,
                                        payload: { targets },
                                    })
                                }
                            />
                        </TabsContent>

                        <TabsContent value="coupons">
                            <SalesPromotionCouponsSection
                                promotion={promotion}
                                canEdit={canEdit}
                            />
                        </TabsContent>

                        <TabsContent value="redemptions">
                            <SalesPromotionRedemptionsSection
                                ulid={promotion.ulid}
                            />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>

            {editOpen ? (
                <SalesPromotionFormDialog
                    open={editOpen}
                    onOpenChange={setEditOpen}
                    entity={promotion}
                    isSaving={update.isPending}
                    onSubmit={(payload) =>
                        update.mutate(
                            { ulid: promotion.ulid, payload },
                            { onSuccess: () => setEditOpen(false) },
                        )
                    }
                />
            ) : null}

            <DeleteConfirmationDialog<SalesPromotion>
                open={deleteOpen}
                onOpenChange={(open) => {
                    if (!open && !remove.isPending) {
                        setDeleteOpen(false);
                    }
                }}
                item={promotion}
                isLoading={remove.isPending}
                title={t('sales_promotions.delete_title')}
                getDeleteMessage={(item) =>
                    t('sales_promotions.delete_description', {
                        code: item.code,
                    })
                }
                onConfirm={() =>
                    remove.mutate(promotion.ulid, {
                        onSuccess: () => {
                            setDeleteOpen(false);
                            void navigate('/sales-promotions');
                        },
                    })
                }
            />
        </>
    );
}
