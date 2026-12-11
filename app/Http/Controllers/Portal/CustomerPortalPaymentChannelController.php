<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Models\PaymentGatewayConfig;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\PaymentGateway\ConfiguredChannelReader;
use App\Support\PaymentGateway\PaymentGatewayChannelCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kanal pembayaran online yang tersedia untuk pelanggan portal (T5B-PR3, #1294).
 *
 * Hanya metadata kanal (kategori + kode) dari konfigurasi gateway aktif perusahaan akun portal;
 * kredensial, akun GL, dan identitas penyedia tidak pernah diekspos. Kanal yang dipilih pelanggan
 * divalidasi ulang oleh endpoint `POST customer/invoices/{ulid}/pay` saat instruksi diterbitkan.
 */
class CustomerPortalPaymentChannelController extends Controller
{
    use InteractsWithCustomerPortal;

    public function __invoke(Request $request): JsonResponse
    {
        $companyId = $this->portalCompanyId($request);
        $manager = app(PaymentGatewayManager::class);
        $channels = [];
        $sandbox = false;

        foreach (PaymentGatewayConfig::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get() as $config) {
            if (! $manager->has((string) $config->driver)) {
                continue;
            }

            $sandbox = $sandbox || (bool) $config->is_sandbox;

            foreach (ConfiguredChannelReader::forConfig($config) as $category => $entries) {
                foreach ($entries as $entry) {
                    $channels[$category][$entry['code']] = true;
                }
            }
        }

        return response()->json([
            'data' => [
                'virtual_account' => array_keys($channels['virtual_account'] ?? []),
                'qris' => array_keys($channels['qris'] ?? []),
                'sandbox' => $sandbox,
                'categories' => PaymentGatewayChannelCatalog::CATEGORIES,
            ],
        ]);
    }
}
