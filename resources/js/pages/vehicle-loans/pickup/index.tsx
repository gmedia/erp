import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { RequiredLabel } from '@/components/vehicle-loans/RequiredLabel';
import { VehicleLoanSummaryCard } from '@/components/vehicle-loans/VehicleLoanSummaryCard';
import { submitVehicleLoanFormData } from '@/components/vehicle-loans/submitVehicleLoanFormData';
import { useVehicleLoanMobileConfig } from '@/components/vehicle-loans/useVehicleLoanMobileConfig';
import { useVehicleLoanPageText } from '@/components/vehicle-loans/useVehicleLoanPageText';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { useToastTranslator } from '@/utils/i18nFallback';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';

interface Loan {
    id: number;
    ulid: string;
    code: string;
    start_at: string;
    end_at: string;
    purpose: string;
    requester_name: string | null;
    plate_number: string | null;
    driver_name: string | null;
    status: string;
}

export default function VehicleLoanPickupPage() {
    const [loans, setLoans] = useState<Loan[]>([]);
    const [loanId, setLoanId] = useState('');
    const [photoMode, setPhotoMode] = useState('with_driver');
    const [selfie, setSelfie] = useState<ChunkedUploadResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [loaded, setLoaded] = useState(false);
    const tToast = useToastTranslator('vehicle_loan_toast');
    const tPage = useVehicleLoanPageText();
    const navigate = useNavigate();
    const { data: mobileConfig } = useVehicleLoanMobileConfig();
    const photoMaxMb = mobileConfig?.photo_max_mb ?? 20;

    async function loadApproved() {
        setLoading(true);
        try {
            const response = await axios.get(
                '/api/vehicle-loans/pickup-queue?per_page=50',
            );
            setLoans(response.data.data);
            setLoaded(true);
        } catch {
            toast.error(
                tToast('pickup_load_failed', 'Gagal memuat daftar permintaan.'),
            );
        } finally {
            setLoading(false);
        }
    }

    const selected = loans.find((loan) => loan.ulid === loanId);

    async function submit() {
        const submittedLoanId = loanId;
        if (!submittedLoanId || !selfie) {
            toast.error(
                tToast(
                    'pickup_select_required',
                    'Pilih permintaan dan unggah foto.',
                ),
            );
            return;
        }

        const body = new FormData();
        body.append('photo_mode', photoMode);
        body.append('selfie_upload_id', selfie.uploadId);

        await submitVehicleLoanFormData({
            url: `/api/vehicle-loans/${submittedLoanId}/pickups`,
            body,
            setLoading,
            successMessage: tToast(
                'pickup_submitted',
                'Form pengambilan dikirim. Ambil kunci di pos keamanan.',
            ),
            failureMessage: tToast(
                'pickup_submit_failed',
                'Gagal mengirim form pengambilan.',
            ),
            onSuccess: () => {
                setLoanId('');
                setSelfie(null);
                void navigate(`/vehicle-loans/my?highlight=${submittedLoanId}`);
            },
        });
    }

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: tPage('request.breadcrumb', 'Peminjaman Kendaraan'),
                    href: '/vehicle-loans/request',
                },
                {
                    title: tPage('pickup.breadcrumb', 'Pengambilan'),
                    href: '/vehicle-loans/pickup',
                },
            ]}
        >
            <Helmet>
                <title>{tPage('pickup.title', 'Pengambilan Kendaraan')}</title>
            </Helmet>
            <div className="mx-auto w-full max-w-2xl space-y-4 p-4 md:p-6">
                <PageHeader
                    title={tPage('pickup.title', 'Pengambilan Kendaraan')}
                    description={tPage(
                        'pickup.description',
                        'Pilih permintaan yang sudah disetujui, unggah bukti, lalu ambil kunci di pos keamanan.',
                    )}
                />

                <Card className="gap-4 py-5">
                    <CardHeader className="pb-0">
                        <CardTitle className="text-base">
                            {tPage('pickup.data_heading', 'Data Pengambilan')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <Button
                            variant="outline"
                            onClick={() => void loadApproved()}
                            disabled={loading}
                            className="min-h-11 w-full"
                        >
                            {loading
                                ? tPage('pickup.loading_button', 'Memuat...')
                                : tPage(
                                      'pickup.load_button',
                                      'Muat Permintaan Disetujui',
                                  )}
                        </Button>

                        <div className="grid gap-2">
                            <RequiredLabel htmlFor="loan">
                                {tPage('pickup.request_label', 'Permintaan')}
                            </RequiredLabel>
                            <Select
                                value={loanId || undefined}
                                onValueChange={setLoanId}
                                disabled={!loans.length}
                            >
                                <SelectTrigger
                                    id="loan"
                                    className="h-11 sm:h-8"
                                >
                                    <SelectValue
                                        placeholder={
                                            loaded && !loans.length
                                                ? tPage(
                                                      'pickup.request_empty_placeholder',
                                                      'Tidak ada permintaan disetujui',
                                                  )
                                                : tPage(
                                                      'pickup.request_placeholder',
                                                      'Pilih permintaan',
                                                  )
                                        }
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {loans.map((loan) => (
                                        <SelectItem
                                            key={loan.id}
                                            value={loan.ulid}
                                        >
                                            {loan.code} —{' '}
                                            {loan.plate_number ??
                                                tPage(
                                                    'pickup.unit_undetermined',
                                                    'unit belum ditentukan',
                                                )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {loaded && !loans.length && (
                                <p className="text-sm text-muted-foreground">
                                    {tPage(
                                        'pickup.request_empty_hint',
                                        'Belum ada permintaan yang disetujui. Ajukan permintaan terlebih dahulu.',
                                    )}
                                </p>
                            )}
                        </div>

                        {selected && <VehicleLoanSummaryCard loan={selected} />}
                    </CardContent>
                </Card>

                <Card className="gap-4 py-5">
                    <CardHeader className="pb-0">
                        <CardTitle className="text-base">
                            {tPage('pickup.proof_heading', 'Foto Bukti')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="photo_mode">
                                {tPage('pickup.photo_mode_label', 'Jenis foto')}
                            </Label>
                            <Select
                                value={photoMode}
                                onValueChange={setPhotoMode}
                            >
                                <SelectTrigger
                                    id="photo_mode"
                                    className="h-11 sm:h-8"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="with_driver">
                                        {tPage(
                                            'pickup.photo_mode_with_driver',
                                            'Selfie bersama pengemudi',
                                        )}
                                    </SelectItem>
                                    <SelectItem value="without_driver">
                                        {tPage(
                                            'pickup.photo_mode_without_driver',
                                            'Selfie dengan SIM (tanpa pengemudi)',
                                        )}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-2">
                            <RequiredLabel htmlFor="selfie">
                                {tPage('pickup.selfie_label', 'Foto selfie')}
                            </RequiredLabel>
                            <ChunkedFileInput
                                id="selfie"
                                purpose="vehicle_loan_selfie"
                                value={selfie}
                                onChange={setSelfie}
                                maxMb={photoMaxMb}
                                accept="image/jpeg,image/png"
                                buttonLabel={tPage(
                                    'pickup.selfie_button',
                                    'Ambil Selfie',
                                )}
                                hint={tPage(
                                    'pickup.selfie_hint',
                                    `Format JPG/PNG, maksimal ${photoMaxMb} MB. Pastikan wajah dan SIM terlihat jelas.`,
                                    { mb: String(photoMaxMb) },
                                )}
                                capture
                                preferCameraIcon
                                buttonClassName="min-h-11"
                            />
                        </div>
                        <Button
                            onClick={() => void submit()}
                            disabled={loading || !loanId || !selfie}
                            className="min-h-11 w-full"
                        >
                            {tPage('pickup.submit_button', 'Kirim Pengambilan')}
                        </Button>
                        {!loanId && (
                            <p className="text-center text-xs text-muted-foreground">
                                {tPage(
                                    'pickup.select_first_hint',
                                    'Pilih permintaan terlebih dahulu.',
                                )}
                            </p>
                        )}
                        {loanId && !selfie && (
                            <p className="text-center text-xs text-muted-foreground">
                                {tPage(
                                    'pickup.upload_first_hint',
                                    'Unggah foto untuk mengirim.',
                                )}
                            </p>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
