<?php

declare(strict_types=1);

namespace App\Http\Controllers\PaymentGateway;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentGateway\SavePaymentGatewayConfigRequest;
use App\Http\Resources\PaymentGateway\PaymentGatewayConfigResource;
use App\Models\PaymentGatewayConfig;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\PaymentGateway\PaymentGatewayChannelCatalog;
use App\Support\PaymentGateway\PaymentGatewayCredentialCatalog;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Konfigurasi payment gateway per perusahaan (T5B-PG-PR7, #1223). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif; konfigurasi perusahaan lain = 404 seragam, dicek SEBELUM validasi
 * payload (anti-oracle). Respons TIDAK PERNAH memuat kredensial maupun secret webhook.
 */
class PaymentGatewayConfigController extends Controller
{
    use ResolvesCompanyScope;

    private const SORTABLE = ['display_label', 'driver', 'created_at', 'is_active'];

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [];
    }

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $search = $request->query('search');
        $perPage = max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));

        $configs = $this->scopedQuery($request)
            ->with(['clearingAccount:id,code,name', 'settlementBankAccount:id,code,name', 'feeExpenseAccount:id,code,name'])
            ->when(is_string($search) && $search !== '', fn (Builder $q) => $q->where('display_label', 'like', '%' . $search . '%'))
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return PaymentGatewayConfigResource::collection($configs)->response();
    }

    /**
     * Katalog driver terdaftar beserta field kredensial dan kanal yang boleh dipilih.
     */
    public function catalog(): JsonResponse
    {
        $manager = app(PaymentGatewayManager::class);
        $drivers = [];

        foreach (array_keys((array) config('payment-gateways.drivers', [])) as $driver) {
            $driver = (string) $driver;

            if (! $manager->has($driver)) {
                continue;
            }

            $drivers[] = [
                'key' => $driver,
                'credential_fields' => PaymentGatewayCredentialCatalog::describe($driver),
                'channels' => PaymentGatewayChannelCatalog::forDriver($driver),
            ];
        }

        return response()->json(['data' => $drivers]);
    }

    /**
     * Konfigurasi aktif perusahaan untuk dialog bayar faktur: hanya metadata kanal, tanpa akun GL
     * maupun indikator kredensial. Diakses dengan izin penerbitan payment intent.
     */
    public function available(Request $request): JsonResponse
    {
        $configs = $this->scopedQuery($request)
            ->where('is_active', true)
            ->orderBy('display_label')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $configs->map(fn (PaymentGatewayConfig $config): array => [
                'id' => $config->id,
                'ulid' => $config->ulid,
                'driver' => $config->driver,
                'display_label' => $config->display_label,
                'is_sandbox' => $config->is_sandbox,
                'fee_bearing_mode' => $config->fee_bearing_mode,
                'channels' => $this->activeChannels($config),
            ])->values()->all(),
        ]);
    }

    public function store(SavePaymentGatewayConfigRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);

        $config = new PaymentGatewayConfig([
            'company_id' => $companyId,
            'driver' => $validated['driver'],
            'display_label' => trim((string) $validated['display_label']),
            'is_active' => (bool) ($validated['is_active'] ?? false),
            'is_sandbox' => (bool) ($validated['is_sandbox'] ?? true),
            'fee_bearing_mode' => $validated['fee_bearing_mode'],
            'credentials_encrypted' => PaymentGatewayCredentialCatalog::merge([], (array) ($validated['credentials'] ?? [])),
            'webhook_secret_encrypted' => (string) ($validated['webhook_secret'] ?? ''),
            'supported_channels' => $validated['supported_channels'],
            'clearing_account_id' => (int) $validated['clearing_account_id'],
            'settlement_bank_account_id' => (int) $validated['settlement_bank_account_id'],
            'fee_expense_account_id' => (int) $validated['fee_expense_account_id'],
        ]);
        $config->save();

        return (new PaymentGatewayConfigResource($this->withAccounts($config->refresh())))->response()->setStatusCode(201);
    }

    public function show(Request $request, PaymentGatewayConfig $paymentGatewayConfig): JsonResponse
    {
        $this->ensureInScope($request, $paymentGatewayConfig);

        return (new PaymentGatewayConfigResource($this->withAccounts($paymentGatewayConfig)))->response();
    }

    public function update(SavePaymentGatewayConfigRequest $request, PaymentGatewayConfig $paymentGatewayConfig): JsonResponse
    {
        $validated = $request->validated();
        $attributes = [];

        foreach (['display_label', 'is_active', 'is_sandbox', 'fee_bearing_mode', 'supported_channels'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $field === 'display_label' ? trim((string) $validated[$field]) : $validated[$field];
            }
        }

        foreach (['clearing_account_id', 'settlement_bank_account_id', 'fee_expense_account_id'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = (int) $validated[$field];
            }
        }

        // Rahasia lama dipertahankan bila input kosong; hanya `clear_credential_keys` yang menghapus.
        if (array_key_exists('credentials', $validated) || array_key_exists('clear_credential_keys', $validated)) {
            $current = (array) $paymentGatewayConfig->credentials_encrypted;
            $attributes['credentials_encrypted'] = PaymentGatewayCredentialCatalog::merge(
                $current,
                (array) ($validated['credentials'] ?? []),
                array_map('strval', (array) ($validated['clear_credential_keys'] ?? [])),
            );
        }

        if (isset($validated['webhook_secret']) && trim((string) $validated['webhook_secret']) !== '') {
            $attributes['webhook_secret_encrypted'] = (string) $validated['webhook_secret'];
        }

        $paymentGatewayConfig->update($attributes);

        return (new PaymentGatewayConfigResource($this->withAccounts($paymentGatewayConfig->refresh())))->response();
    }

    public function destroy(Request $request, PaymentGatewayConfig $paymentGatewayConfig): JsonResponse
    {
        $this->ensureInScope($request, $paymentGatewayConfig);

        $inUse = DB::table('payment_intents')->where('payment_gateway_config_id', $paymentGatewayConfig->id)->exists()
            || DB::table('payment_webhook_events')->where('payment_gateway_config_id', $paymentGatewayConfig->id)->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'payment_gateway.config_in_use', 'payment_gateway_api.config_in_use');
        }

        return $this->destroyModel($paymentGatewayConfig);
    }

    /**
     * @return Builder<PaymentGatewayConfig>
     */
    private function scopedQuery(Request $request): Builder
    {
        return PaymentGatewayConfig::query()->where('company_id', $this->activeCompanyId($request));
    }

    private function ensureInScope(Request $request, PaymentGatewayConfig $config): void
    {
        if ((int) $config->company_id !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }
    }

    private function withAccounts(PaymentGatewayConfig $config): PaymentGatewayConfig
    {
        return $config->load(['clearingAccount:id,code,name', 'settlementBankAccount:id,code,name', 'feeExpenseAccount:id,code,name']);
    }

    /**
     * @return array<string, list<array{code: string, flat_fee: string|null, percent_fee: string|null}>>
     */
    private function activeChannels(PaymentGatewayConfig $config): array
    {
        $result = [];

        foreach ((array) $config->supported_channels as $category => $codes) {
            if (! is_array($codes)) {
                continue;
            }

            $entries = [];

            foreach ($codes as $key => $entry) {
                // Bentuk daftar `[kode, ...]` atau peta `[kode => bool|{...}]` (sama dengan CreatePaymentIntentAction).
                $code = is_int($key) ? (string) $entry : (string) $key;
                $settings = is_array($entry) ? $entry : [];

                if ($entry === false || (array_key_exists('is_active', $settings) && ! filter_var($settings['is_active'], FILTER_VALIDATE_BOOLEAN))) {
                    continue;
                }

                $entries[] = [
                    'code' => $code,
                    'flat_fee' => isset($settings['flat_fee']) ? (string) $settings['flat_fee'] : null,
                    'percent_fee' => isset($settings['percent_fee']) ? (string) $settings['percent_fee'] : null,
                ];
            }

            if ($entries !== []) {
                $result[(string) $category] = $entries;
            }
        }

        return $result;
    }
}
