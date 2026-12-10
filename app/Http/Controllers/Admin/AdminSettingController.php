<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Assistant\AssistantSettings;
use App\Exceptions\LogoUploadException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminSettingRequest;
use App\Http\Requests\CompanyFaviconRequest;
use App\Mail\TestSmtpMail;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Assistant\AssistantConnectionTester;
use App\Support\BrandingStorage;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Controller for application-level settings management.
 *
 * Handles display and update of grouped key-value settings
 * such as company info, regional preferences, etc.
 */
class AdminSettingController extends Controller
{
    private const MAIL_PASSWORD = 'mail_password';

    private const MAIL_PASSWORD_CLEAR = 'mail_password_clear';

    public function __construct(private readonly PromoteChunkedUploadAction $promote) {}

    /**
     * Display the admin settings page.
     */
    public function index(Request $request): JsonResponse
    {
        $settings = Setting::getGrouped();
        $settings[AssistantSettings::GROUP][AssistantSettings::API_KEY] = $this->maskedSecret(
            Setting::get(AssistantSettings::API_KEY),
        );
        $settings['smtp']['mail_password'] = $this->maskedSecret(Setting::get(self::MAIL_PASSWORD));
        $settings['general']['company_logo_url'] = $this->getCompanyLogoUrl();
        $settings['general']['company_favicon_url'] = $this->getCompanyFaviconUrl();
        $settings['general']['branding_limits'] = $this->brandingLimits();

        $accountKeys = [
            'asset_disposal_gain_account_id',
            'asset_disposal_loss_account_id',
            'inventory_in_transit_account_id',
            'tax_ppn_output_default_account_id',
            'tax_ppn_input_default_account_id',
            'tax_pph_prepaid_default_account_id',
            'tax_pph_payable_default_account_id',
            'fx_realized_gain_account_id',
            'fx_realized_loss_account_id',
            'fx_unrealized_gain_account_id',
            'fx_unrealized_loss_account_id',
            'payroll_payable_account_id',
            'payroll_pph21_payable_account_id',
            'payroll_bpjs_kesehatan_payable_account_id',
            'payroll_bpjs_ketenagakerjaan_payable_account_id',
            'payroll_salary_expense_account_id',
            'payroll_allowance_expense_account_id',
            'payroll_bpjs_employer_expense_account_id',
            'payroll_thr_expense_account_id',
            'treasury_petty_cash_default_account_id',
            'treasury_employee_advance_account_id',
            'treasury_expense_payable_account_id',
            'project_unbilled_revenue_account_id',
            'project_revenue_account_id',
            'project_direct_cost_account_id',
            'project_labor_absorption_account_id',
            'subscription_revenue_account_id',
            'subscription_deferred_revenue_account_id',
            'intercompany_receivable_account_id',
            'intercompany_payable_account_id',
            'intercompany_revenue_account_id',
            'intercompany_expense_account_id',
            'translation_reserve_account_id',
            'non_controlling_interest_account_id',
            'manufacturing_wip_account_id',
            'manufacturing_overhead_applied_account_id',
            'manufacturing_variance_account_id',
            'payment_gateway_clearing_account_id',
            'payment_gateway_fee_expense_account_id',
            'pos_cash_register_default_account_id',
            'pos_inventory_shortage_clearing_account_id',
            'pos_cash_overage_account_id',
            'pos_cash_shortage_account_id',
        ];

        foreach ($accountKeys as $key) {
            $accountId = $settings['accounting'][$key] ?? null;
            $labelKey = str_replace('_account_id', '_account_label', $key);
            $settings['accounting'][$key] = $accountId ? (string) $accountId : null;
            $settings['accounting'][$labelKey] = $accountId
                ? Account::query()->whereKey($accountId)->value('name')
                : null;
        }

        return response()->json(['settings' => $settings]);
    }

    /**
     * Update admin settings.
     */
    public function update(AdminSettingRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $logoUploadId = $validated['logo_upload_id'] ?? null;
        $uploadedLogoSvg = $validated['company_logo_svg'] ?? null;
        unset($validated['logo_upload_id']);
        unset($validated['company_logo_svg']);

        foreach (['social_login_allowed_domains', 'social_login_allowed_tenants'] as $listKey) {
            if (! array_key_exists($listKey, $validated)) {
                continue;
            }

            $raw = is_string($validated[$listKey]) ? $validated[$listKey] : '';
            $items = array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                fn (string $v): bool => $v !== '',
            ));
            $validated[$listKey] = $items;
        }

        $clearApiKey = (bool) ($validated[AssistantSettings::API_KEY_CLEAR] ?? false);
        unset($validated[AssistantSettings::API_KEY_CLEAR]);
        $this->resolveApiKeyInput($validated, $clearApiKey);

        $clearMailPassword = (bool) ($validated[self::MAIL_PASSWORD_CLEAR] ?? false);
        unset($validated[self::MAIL_PASSWORD_CLEAR]);
        $this->resolveSecretInput($validated, self::MAIL_PASSWORD, $clearMailPassword);

        $previousLogoPath = Setting::get('company_logo_path');
        $newLogoPath = null;

        try {
            DB::transaction(function () use ($validated, $logoUploadId, $uploadedLogoSvg, &$newLogoPath): void {
                foreach ($validated as $key => $value) {
                    Setting::set($key, $value ?? '');
                }

                // Hanya langkah logo (promosi + menulis path logo) yang dibungkus LogoUploadException.
                // Kegagalan Setting::set() untuk key lain tetap jatuh ke error umum (500).
                $newLogoPath = $this->promoteLogo($logoUploadId, $uploadedLogoSvg);

                if (is_string($newLogoPath)) {
                    $this->persistLogoPath($newLogoPath);
                }
            });
        } catch (LogoUploadException $exception) {
            report($exception);

            return $this->logoUploadFailedResponse();
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => __('admin_setting_api.update_failed'),
            ], 500);
        }

        if (is_string($newLogoPath)) {
            $this->deleteStoredFile($previousLogoPath, $newLogoPath);
        }

        return response()->json([
            'message' => __('admin_setting_api.updated'),
            'company_logo_url' => $this->getCompanyLogoUrl(),
        ]);
    }

    /**
     * Store a company-scoped browser favicon.
     */
    public function uploadFavicon(CompanyFaviconRequest $request): JsonResponse
    {
        $previousPath = Setting::get('company_favicon_path');
        $path = null;

        try {
            DB::transaction(function () use ($request, &$path): void {
                // Token dipromosikan DI DALAM transaksi: rollback mengembalikan berkas ke temp.
                $path = $this->promote->execute((string) $request->validated('favicon_upload_id'), 'company_favicon');

                Setting::set('company_favicon_path', $path);
                Setting::set('company_favicon_version', (string) now()->getTimestampMs());
            });
        } catch (Throwable $exception) {
            report($exception);

            return $this->faviconUploadFailedResponse();
        }

        $this->deleteStoredFile($previousPath, $path);
        cache()->forget('app.favicon');

        return response()->json([
            'message' => __('admin_setting_api.favicon_updated'),
            'company_favicon_url' => $this->getCompanyFaviconUrl(),
            'company_favicon_version' => Setting::get('company_favicon_version'),
        ]);
    }

    /**
     * Remove the custom favicon so the installation falls back to the default icon.
     */
    public function resetFavicon(): JsonResponse
    {
        $previousPath = Setting::get('company_favicon_path');

        DB::transaction(function (): void {
            Setting::set('company_favicon_path', '');
            Setting::set('company_favicon_version', (string) now()->getTimestampMs());
        });

        $this->deleteStoredFile($previousPath);
        cache()->forget('app.favicon');

        return response()->json([
            'message' => __('admin_setting_api.favicon_reset'),
            'company_favicon_url' => null,
            'company_favicon_version' => Setting::get('company_favicon_version'),
        ]);
    }

    /**
     * Send a test SMTP email
     */
    public function testSmtp(Request $request): JsonResponse
    {
        $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
        ]);

        try {
            Mail::to($request->input('test_email'))->send(new TestSmtpMail);

            return response()->json(['message' => __('admin_setting_api.test_email_sent')]);
        } catch (Exception $e) {
            $message = __('admin_setting_api.test_email_failed', ['detail' => $e->getMessage()]);

            return response()->json([
                'message' => $message,
                'errors' => ['test_email' => [$message]],
            ], 422);
        }
    }

    /**
     * Uji koneksi Asisten dengan satu tool dummy. Payload opsional menimpa base_url/model/api_key;
     * kosong berarti memakai konfigurasi tersimpan atau .env. api_key tidak pernah dikembalikan.
     */
    public function testAssistant(Request $request, AssistantConnectionTester $tester): JsonResponse
    {
        $validated = $request->validate([
            'base_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            AssistantSettings::API_KEY => ['nullable', 'string', 'max:512'],
        ]);

        $result = $tester->test([
            'base_url' => $validated['base_url'] ?? null,
            'model' => $validated['model'] ?? null,
            'api_key' => $validated[AssistantSettings::API_KEY] ?? null,
        ]);

        // Pesan dibentuk dari kode stabil (tanpa kunci terjemahan baru) agar lang/*.json tidak berubah.
        $payload = $result->toArray() + [
            'message' => $result->ok
                ? ($result->supportsTools ? 'assistant.test.supports_tools' : 'assistant.test.no_tool_support')
                : ($result->errorCode ?? 'assistant.connection_error'),
        ];

        return response()->json($payload, $result->ok ? 200 : 422);
    }

    /**
     * Uji coba chat Asisten: satu prompt tanpa tools dan tanpa menyimpan percakapan.
     * Payload opsional menimpa base_url/model/api_key; api_key tidak pernah dikembalikan.
     */
    public function testAssistantChat(Request $request, AssistantConnectionTester $tester): JsonResponse
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'min:1', 'max:500'],
            'base_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            AssistantSettings::API_KEY => ['nullable', 'string', 'max:512'],
        ]);

        $result = $tester->testChat($validated['prompt'], [
            'base_url' => $validated['base_url'] ?? null,
            'model' => $validated['model'] ?? null,
            'api_key' => $validated[AssistantSettings::API_KEY] ?? null,
        ]);

        // Pesan memakai kode stabil (kunci terjemahan ada di lang/*.json) agar klien memetakannya.
        $payload = $result->toArray() + [
            'message' => $result->ok
                ? 'assistant.test_chat.success'
                : ($result->errorCode ?? 'assistant.connection_error'),
        ];

        return response()->json($payload, $result->ok ? 200 : 422);
    }

    /**
     * Mempromosikan logo (chunk upload atau SVG langsung). Setiap kegagalan di sini
     * dibungkus LogoUploadException agar catch logo tidak menangkap error simpan setting.
     */
    protected function promoteLogo(mixed $logoUploadId, mixed $uploadedLogoSvg): ?string
    {
        try {
            if (is_string($logoUploadId) && $logoUploadId !== '') {
                // Token dipromosikan DI DALAM transaksi: rollback mengembalikan berkas ke temp.
                $path = $this->promote->execute($logoUploadId, 'company_logo');
                $this->markSvgContentType($path);

                return $path;
            }

            if (is_string($uploadedLogoSvg) && trim($uploadedLogoSvg) !== '') {
                $path = $this->storeLogoSvg($uploadedLogoSvg);

                if ($path === false) {
                    throw new RuntimeException('Logo SVG could not be stored.');
                }

                return $path;
            }
        } catch (Throwable $exception) {
            throw new LogoUploadException($exception->getMessage(), previous: $exception);
        }

        return null;
    }

    /**
     * Path logo yang baru dipromosikan harus ikut tersimpan; gagal di sini tetap
     * dihitung sebagai kegagalan logo (berkas sudah dipindahkan, transaksi di-rollback).
     */
    protected function persistLogoPath(string $path): void
    {
        try {
            Setting::set('company_logo_path', $path);
        } catch (Throwable $exception) {
            throw new LogoUploadException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * API key tidak pernah ikut disimpan lewat jalur umum:
     * - clear=true menghapus kunci;
     * - kosong/null berarti "tidak diubah" dan dibuang agar kunci lama tidak tertimpa.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function resolveApiKeyInput(array &$validated, bool $clearApiKey): void
    {
        $this->resolveSecretInput($validated, AssistantSettings::API_KEY, $clearApiKey);
    }

    /**
     * Pola preserve-unless-changed untuk rahasia (API key, password SMTP): clear eksplisit
     * mengosongkan nilai; kosong/null berarti "tidak diubah" dan dibuang dari payload simpan.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function resolveSecretInput(array &$validated, string $key, bool $clear): void
    {
        if ($clear) {
            $validated[$key] = null;

            return;
        }

        if (! array_key_exists($key, $validated)) {
            return;
        }

        $value = $validated[$key];

        if ($value === null || $value === '') {
            unset($validated[$key]);
        }
    }

    /**
     * Bentuk aman untuk rahasia: hanya status terisi dan 4 karakter terakhir.
     *
     * @return array{is_set: bool, last4: string|null}
     */
    protected function maskedSecret(mixed $plain): array
    {
        $plain = is_string($plain) ? $plain : '';

        return [
            'is_set' => $plain !== '',
            // Secret pendek (< 8 karakter) tidak menampilkan 4 karakter terakhir agar tidak bocor sebagian besar.
            'last4' => strlen($plain) >= 8 ? substr($plain, -4) : null,
        ];
    }

    /**
     * Chunk upload menyimpan berkas tanpa Content-Type; object storage (MinIO/S3)
     * lalu melayani SVG sebagai application/octet-stream dan browser tidak
     * merendernya sebagai logo. Metadata diperbaiki setelah promosi.
     */
    protected function markSvgContentType(string $path): void
    {
        $disk = BrandingStorage::disk();

        if (! str_ends_with(strtolower($path), '.svg')) {
            return;
        }

        $disk->put($path, $disk->get($path), ['ContentType' => 'image/svg+xml']);
    }

    protected function storeLogoSvg(string $svg): string|false
    {
        $path = 'branding/logos/company-logo-' . Str::uuid() . '.svg';

        try {
            $stored = BrandingStorage::disk()->put($path, $svg);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return $stored === true ? $path : false;
    }

    protected function logoUploadFailedResponse(): JsonResponse
    {
        $message = __('admin_settings.logo_upload_failed');

        return response()->json([
            'message' => $message,
            'errors' => ['company_logo' => [$message]],
        ], 422);
    }

    protected function getCompanyLogoUrl(): ?string
    {
        $logoPath = Setting::get('company_logo_path');

        if (! is_string($logoPath) || $logoPath === '') {
            return null;
        }

        return BrandingStorage::url($logoPath);
    }

    protected function getCompanyFaviconUrl(): ?string
    {
        $faviconPath = Setting::get('company_favicon_path');

        if (! is_string($faviconPath) || $faviconPath === '') {
            return null;
        }

        return BrandingStorage::url($faviconPath);
    }

    /**
     * Limits rendered next to the upload fields so the UI matches server validation.
     *
     * @return array<string, array{accept: string, mime_types: list<string>, max_kb: int}>
     */
    protected function brandingLimits(): array
    {
        return [
            'logo' => [
                'accept' => '.svg',
                'mime_types' => AdminSettingRequest::LOGO_MIME_TYPES,
                'max_kb' => AdminSettingRequest::LOGO_MAX_KB,
            ],
            'favicon' => [
                'accept' => CompanyFaviconRequest::ACCEPT,
                'mime_types' => CompanyFaviconRequest::MIME_TYPES,
                'max_kb' => CompanyFaviconRequest::MAX_KB,
            ],
        ];
    }

    protected function faviconUploadFailedResponse(): JsonResponse
    {
        $message = __('admin_settings.favicon_upload_failed');

        return response()->json([
            'message' => $message,
            'errors' => ['company_favicon' => [$message]],
        ], 422);
    }

    /**
     * Best-effort removal of a replaced/reset branding file.
     */
    protected function deleteStoredFile(mixed $path, ?string $keepPath = null): void
    {
        if (! is_string($path) || $path === '' || $path === $keepPath) {
            return;
        }

        try {
            BrandingStorage::deleteIfExists($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
