'use client';

import { PortalBillsTab } from '@/components/portal/vendor/PortalBillsTab';
import { PortalPaymentsTab } from '@/components/portal/vendor/PortalPaymentsTab';
import { PortalPurchaseOrdersTab } from '@/components/portal/vendor/PortalPurchaseOrdersTab';
import { PortalSummaryCards } from '@/components/portal/vendor/PortalSummaryCards';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePortalAuth } from '@/contexts/portal-auth-context';
import { useVendorSummary } from '@/hooks/usePortalVendor';
import PortalLayout from '@/layouts/portal-layout';
import { LoaderCircle, ShieldAlert } from 'lucide-react';
import { Helmet } from 'react-helmet-async';
import { Navigate } from 'react-router-dom';

export default function PortalVendorPage() {
    const { t } = useTranslation();
    const { account, isLoading, isVendor, logout } = usePortalAuth();
    const summary = useVendorSummary(Boolean(account) && isVendor);

    if (isLoading) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-background">
                <LoaderCircle
                    className="size-6 animate-spin text-muted-foreground"
                    aria-hidden="true"
                />
            </div>
        );
    }

    if (!account) {
        return <Navigate to="/portal/login" replace />;
    }

    if (!isVendor) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-background px-4 py-8">
                <Card className="w-full max-w-md">
                    <CardHeader className="items-center text-center">
                        <ShieldAlert
                            className="mb-2 size-8 text-destructive-foreground"
                            aria-hidden="true"
                        />
                        <CardTitle>
                            {t('portal_vendor.not_vendor_title')}
                        </CardTitle>
                        <CardDescription>
                            {t('portal_vendor.not_vendor_description')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent />
                    <CardFooter className="justify-center">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => void logout()}
                        >
                            {t('portal_vendor.logout')}
                        </Button>
                    </CardFooter>
                </Card>
            </div>
        );
    }

    return (
        <PortalLayout account={account} onLogout={() => void logout()}>
            <Helmet>
                <title>{t('portal_vendor.workspace_title')}</title>
            </Helmet>

            <div className="space-y-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('portal_vendor.workspace_title')}
                </h1>
                <p className="text-sm text-muted-foreground">
                    {t('portal_vendor.workspace_description')}
                </p>
            </div>

            <PortalSummaryCards
                summary={summary.data}
                isLoading={summary.isLoading}
                error={summary.error}
            />

            <Tabs defaultValue="purchase-orders">
                <TabsList
                    scrollHint
                    className="max-w-full justify-start overflow-x-auto"
                >
                    <TabsTrigger value="purchase-orders">
                        {t('portal_vendor.tab_purchase_orders')}
                    </TabsTrigger>
                    <TabsTrigger value="bills">
                        {t('portal_vendor.tab_bills')}
                    </TabsTrigger>
                    <TabsTrigger value="payments">
                        {t('portal_vendor.tab_payments')}
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="purchase-orders">
                    <PortalPurchaseOrdersTab />
                </TabsContent>
                <TabsContent value="bills">
                    <PortalBillsTab />
                </TabsContent>
                <TabsContent value="payments">
                    <PortalPaymentsTab />
                </TabsContent>
            </Tabs>
        </PortalLayout>
    );
}
