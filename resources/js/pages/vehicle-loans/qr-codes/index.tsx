import { PageHeader } from '@/components/common/PageHeader';
import { VehicleLoanQrSheet } from '@/components/vehicle-loans/VehicleLoanQrSheet';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { Helmet } from 'react-helmet-async';

export default function VehicleLoanQrCodesPage() {
    const tPage = useVehicleLoanPageText();
    const { can } = usePermissions();

    const title = tPage('qr_title_page', 'QR Formulir');
    const breadcrumbs = [
        {
            title: tPage('request.breadcrumb', 'Peminjaman Kendaraan'),
            href: '/vehicle-loans/request',
        },
        { title, href: '/vehicle-loans/qr-codes' },
    ];

    if (!can('vehicle_loan.master')) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="mx-auto w-full max-w-7xl p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {tPage(
                            'qr_forbidden',
                            'Anda tidak memiliki akses ke halaman QR Formulir.',
                        )}
                    </p>
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 md:p-6">
                <div className="print:hidden">
                    <PageHeader
                        title={title}
                        description={tPage(
                            'qr_page_description',
                            'Cetak QR per formulir. Setiap formulir memiliki QR URL web dan QR deep link aplikasi.',
                        )}
                    />
                </div>
                <VehicleLoanQrSheet />
            </div>
        </AppLayout>
    );
}
