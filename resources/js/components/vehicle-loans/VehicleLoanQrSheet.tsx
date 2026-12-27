import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { deepLink, webUrl } from '@/lib/qr-links';
import { isLoopbackHttpUrl } from '@/lib/vehicle-loan-qr';
import { Printer } from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useVehicleLoanMobileConfig } from './useVehicleLoanMobileConfig';
import { useVehicleLoanPageText } from './useVehicleLoanPageText';

const FORMS = ['request', 'pickup', 'return', 'security'] as const;

type QrForm = (typeof FORMS)[number];

const FORM_TITLES: Record<QrForm, { key: string; fallback: string }> = {
    request: { key: 'form_request', fallback: 'Permintaan' },
    pickup: { key: 'form_pickup', fallback: 'Pengambilan' },
    return: { key: 'form_return', fallback: 'Pengembalian' },
    security: { key: 'form_security', fallback: 'Pos Keamanan' },
};

function splitUrlAtSeparators(value: string) {
    return value.split(/([/:.\-?&=])/).map((part, index) =>
        index % 2 === 1 ? (
            <span key={index}>
                {part}
                <wbr />
            </span>
        ) : (
            part
        ),
    );
}

function QrTile({
    label,
    value,
    unavailableText,
}: Readonly<{ label: string; value: string; unavailableText: string }>) {
    // The tile stays white in both themes for scanner contrast, so its text
    // cannot use theme tokens: they turn near-white in dark mode.
    return (
        <div className="flex flex-col items-center gap-2 rounded-md border bg-white p-3 text-center">
            {value ? (
                <span className="flex h-32 w-32 items-center justify-center">
                    <QRCodeSVG
                        value={value}
                        size={128}
                        level="M"
                        aria-label={label}
                        className="block"
                    />
                </span>
            ) : (
                <span className="flex h-32 w-32 items-center justify-center text-xs text-black/60">
                    {unavailableText}
                </span>
            )}
            <p className="text-sm font-medium text-black">{label}</p>
            <p
                className="max-w-full font-mono text-[10px] break-words text-black/60"
                title={value}
            >
                {splitUrlAtSeparators(value)}
            </p>
        </div>
    );
}

export function VehicleLoanQrSheet() {
    const { data, isLoading, isError } = useVehicleLoanMobileConfig();
    const tPage = useVehicleLoanPageText();

    if (isLoading) {
        return (
            <p className="text-sm text-muted-foreground">
                {tPage('qr_loading', 'Memuat konfigurasi…')}
            </p>
        );
    }

    if (isError || !data) {
        return (
            <p className="text-sm text-destructive">
                {tPage('qr_load_failed', 'Gagal memuat konfigurasi QR.')}
            </p>
        );
    }

    const unavailableText = tPage('qr_unavailable', 'QR belum tersedia');
    const schemeMissing = !data.deep_link_scheme;

    return (
        <div className="space-y-4">
            {isLoopbackHttpUrl(data.public_base_url) && (
                <div
                    data-testid="vehicle-qr-localhost-warning"
                    className="print:hidden"
                >
                    <PageBanner
                        tone="warning"
                        title={tPage(
                            'qr_localhost_warning_title',
                            'QR web mengarah ke localhost',
                        )}
                    >
                        {tPage(
                            'qr_localhost_warning',
                            'QR web hasil cetak akan mengarah ke localhost sehingga tidak bisa dibuka dengan memindai dari ponsel lain. Isi FRONTEND_URL (atau APP_URL) dengan alamat publik, lalu cetak ulang.',
                        )}
                    </PageBanner>
                </div>
            )}

            <div className="flex items-center justify-between gap-3 print:hidden">
                {schemeMissing ? (
                    <p className="text-sm text-muted-foreground">
                        {tPage(
                            'qr_scheme_unconfigured',
                            'Belum dikonfigurasi: atur CAPACITOR_APP_ID.',
                        )}
                    </p>
                ) : (
                    <span />
                )}
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11"
                    onClick={() => window.print()}
                >
                    <Printer className="h-4 w-4" />
                    {tPage('qr_print', 'Cetak')}
                </Button>
            </div>

            <div className="grid gap-4 md:grid-cols-2 print:block">
                {FORMS.map((form) => {
                    const path =
                        data.web_paths?.[form] ?? `/vehicle-loans/${form}`;
                    const deepPath =
                        data.deep_link_paths?.[form] ??
                        `/vehicle-loans/${form}`;
                    const title = FORM_TITLES[form];

                    return (
                        <Card
                            key={form}
                            className="print:mb-6 print:break-inside-avoid print:border-0 print:shadow-none"
                        >
                            <CardHeader>
                                <CardTitle>
                                    {tPage(title.key, title.fallback)}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid grid-cols-2 gap-3">
                                <QrTile
                                    label={tPage('qr_web_label', 'URL web')}
                                    value={webUrl(data.public_base_url, path)}
                                    unavailableText={unavailableText}
                                />
                                <QrTile
                                    label={tPage(
                                        'qr_deeplink_label',
                                        'Deep link aplikasi',
                                    )}
                                    value={deepLink(
                                        data.deep_link_scheme,
                                        deepPath,
                                    )}
                                    unavailableText={unavailableText}
                                />
                            </CardContent>
                        </Card>
                    );
                })}
            </div>
        </div>
    );
}
