<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentGateway;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Account;
use App\Models\PaymentGatewayConfig;
use App\Models\Setting;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\PaymentGateway\PaymentGatewayCredentialCatalog;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi simpan/ubah konfigurasi payment gateway (T5B-PG-PR7, #1223).
 *
 * - Cakupan perusahaan dicek di `authorize()` SEBELUM validasi: konfigurasi perusahaan lain = 404 seragam.
 * - `bail` mendahului aturan DB/custom; callback `after()` berhenti bila sudah ada galat dan jatuh ke
 *   atribut `$current` pada PUT parsial.
 * - Kredensial tidak pernah dikembalikan; nilai kosong berarti "pertahankan nilai lama".
 * - Tiga akun GL wajib akun daun aktif pada COA aktif; kliring dan beban biaya mengikuti default `Setting`
 *   saat tidak dikirim pada pembuatan.
 */
class SavePaymentGatewayConfigRequest extends AuthorizedFormRequest
{
    private const CANONICAL_CATEGORIES = ['virtual_account', 'qris', 'ewallet', 'payment_link'];

    public function authorize(): bool
    {
        $current = $this->currentConfig();

        if ($current instanceof PaymentGatewayConfig && ! $this->inActiveCompany($current)) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $current = $this->currentConfig();
        $partial = $current !== null ? ['sometimes'] : [];
        $accountRule = ['bail', 'integer', $this->leafAccountRule()];

        return [
            'driver' => $current !== null
                ? ['prohibited']
                : ['bail', 'required', 'string', 'max:40', $this->registeredDriverRule(), $this->uniqueDriverRule()],
            'display_label' => [...$partial, 'bail', 'required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'bail', 'boolean'],
            'is_sandbox' => ['sometimes', 'bail', 'boolean'],
            'fee_bearing_mode' => [...$partial, 'bail', 'required', 'string', 'in:' . PaymentGatewayConfig::FEE_BEARING_MERCHANT . ',' . PaymentGatewayConfig::FEE_BEARING_CUSTOMER],
            'credentials' => ['sometimes', 'bail', 'nullable', 'array', 'max:20'],
            'credentials.*' => ['nullable', 'bail', $this->credentialValueRule()],
            'clear_credential_keys' => ['sometimes', 'bail', 'nullable', 'array', 'max:20'],
            'clear_credential_keys.*' => ['bail', 'string', 'max:60'],
            'webhook_secret' => ['sometimes', 'bail', 'nullable', 'string', 'min:8', 'max:255'],
            'supported_channels' => [...$partial, 'bail', 'required', 'array', 'min:1', 'max:' . count(self::CANONICAL_CATEGORIES), $this->channelsRule()],
            'clearing_account_id' => [...$partial, ...$accountRule, 'required'],
            'settlement_bank_account_id' => [...$partial, ...$accountRule, 'required'],
            'fee_expense_account_id' => [...$partial, ...$accountRule, 'required'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateCredentialKeys($validator);
            $this->validateActivation($validator);
        });
    }

    /**
     * Default akun kliring dan beban biaya dari `Setting` saat membuat konfigurasi baru.
     */
    protected function prepareForValidation(): void
    {
        if ($this->currentConfig() !== null) {
            return;
        }

        $defaults = [
            'clearing_account_id' => 'payment_gateway_clearing_account_id',
            'fee_expense_account_id' => 'payment_gateway_fee_expense_account_id',
        ];

        $merge = [];

        foreach ($defaults as $field => $settingKey) {
            $value = $this->input($field);

            if ($value === null || $value === '') {
                $default = Setting::get($settingKey);

                if (is_scalar($default) && $default !== '') {
                    $merge[$field] = $default;
                }
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    protected function currentConfig(): ?PaymentGatewayConfig
    {
        $config = $this->route('paymentGatewayConfig');

        return $config instanceof PaymentGatewayConfig ? $config : null;
    }

    /**
     * Driver efektif: dari konfigurasi tersimpan (PUT) atau payload (POST).
     */
    private function effectiveDriver(): string
    {
        $current = $this->currentConfig();

        if ($current !== null) {
            return $current->driver;
        }

        $driver = $this->input('driver');

        return is_string($driver) ? $driver : '';
    }

    private function validateCredentialKeys(Validator $validator): void
    {
        $catalog = PaymentGatewayCredentialCatalog::fieldsFor($this->effectiveDriver());
        $incoming = array_keys((array) ($this->input('credentials') ?? []));
        $clear = (array) ($this->input('clear_credential_keys') ?? []);

        foreach ([...$incoming, ...$clear] as $key) {
            $key = (string) $key;
            $known = $catalog === null
                ? preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $key) === 1
                : array_key_exists($key, $catalog);

            if (! $known) {
                $validator->errors()->add('credentials', __('payment_gateway_api.credentials_key_unknown', ['key' => $key]));

                return;
            }
        }
    }

    /**
     * Konfigurasi aktif wajib punya seluruh kredensial wajib driver dan secret webhook.
     */
    private function validateActivation(Validator $validator): void
    {
        $current = $this->currentConfig();
        $willBeActive = $this->has('is_active') ? $this->boolean('is_active') : (bool) $current?->is_active;

        if (! $willBeActive) {
            return;
        }

        $stored = $current !== null ? (array) $current->credentials_encrypted : [];
        $merged = PaymentGatewayCredentialCatalog::merge(
            $stored,
            (array) ($this->input('credentials') ?? []),
            array_map('strval', (array) ($this->input('clear_credential_keys') ?? [])),
        );
        $configured = PaymentGatewayCredentialCatalog::configuredKeys($merged);
        $missing = array_diff(PaymentGatewayCredentialCatalog::requiredKeys($this->effectiveDriver()), $configured);

        $secretFilled = $this->filled('webhook_secret') || trim((string) $current?->webhook_secret_encrypted) !== '';

        if ($missing !== [] || ! $secretFilled) {
            $validator->errors()->add('is_active', __('payment_gateway_api.credentials_incomplete'));
        }
    }

    private function inActiveCompany(PaymentGatewayConfig $config): bool
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId !== null && (int) $config->company_id === $companyId;
    }

    private function registeredDriverRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! app(PaymentGatewayManager::class)->has($value)) {
                $fail(__('payment_gateway_api.driver_not_registered', ['driver' => is_string($value) ? $value : '?']));
            }
        };
    }

    private function uniqueDriverRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $companyId = app(CompanyScopeResolver::class)->resolve($this);

            if (! is_string($value) || $companyId === null) {
                return;
            }

            $exists = PaymentGatewayConfig::query()
                ->where('company_id', $companyId)
                ->where('driver', $value)
                ->exists();

            if ($exists) {
                $fail(__('payment_gateway_api.driver_already_configured'));
            }
        };
    }

    /**
     * Nilai kredensial: string (maks 500) atau, khusus `allowed_cidrs`, daftar string.
     */
    private function credentialValueRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (is_string($value)) {
                if (strlen($value) > 500) {
                    $fail(__('payment_gateway_api.credentials_key_unknown', ['key' => $attribute]));
                }

                return;
            }

            $isCidrs = str_ends_with($attribute, '.allowed_cidrs') && is_array($value) && array_is_list($value);
            $valid = $isCidrs && count($value) <= 50 && array_reduce(
                $value,
                static fn (bool $carry, mixed $item): bool => $carry && is_string($item) && strlen($item) <= 50,
                true,
            );

            if (! $valid) {
                $fail(__('payment_gateway_api.credentials_key_unknown', ['key' => $attribute]));
            }
        };
    }

    /**
     * `supported_channels`: peta `kategori => [kode => bool|{is_active, flat_fee, percent_fee}]`.
     */
    private function channelsRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value) || ! $this->channelsAreValid($value)) {
                $fail(__('payment_gateway_api.channels_invalid'));
            }
        };
    }

    /**
     * @param  array<mixed>  $channels
     */
    private function channelsAreValid(array $channels): bool
    {
        foreach ($channels as $category => $codes) {
            if (! is_string($category) || ! in_array($category, self::CANONICAL_CATEGORIES, true) || ! is_array($codes) || $codes === [] || count($codes) > 50) {
                return false;
            }

            foreach ($codes as $code => $entry) {
                if (! is_string($code) || preg_match('/\A[A-Za-z0-9_]{1,32}\z/', $code) !== 1 || ! $this->channelEntryIsValid($entry)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function channelEntryIsValid(mixed $entry): bool
    {
        if (is_bool($entry)) {
            return true;
        }

        if (! is_array($entry) || array_diff(array_keys($entry), ['is_active', 'flat_fee', 'percent_fee']) !== []) {
            return false;
        }

        if (array_key_exists('is_active', $entry) && ! is_bool($entry['is_active'])) {
            return false;
        }

        foreach (['flat_fee', 'percent_fee'] as $fee) {
            if (! array_key_exists($fee, $entry) || $entry[$fee] === null || $entry[$fee] === '') {
                continue;
            }

            // Desimal ketat: tanpa notasi ilmiah, maksimal 12 digit bulat + 6 desimal.
            if (! is_string($entry[$fee]) || preg_match('/\A\d{1,12}(\.\d{1,6})?\z/', $entry[$fee]) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Akun daun aktif pada COA aktif (definisi sama dengan `PostableAccountRule`).
     */
    private function leafAccountRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1);

            $postable = $valid && Account::query()
                ->whereKey((int) $value)
                ->where('is_active', true)
                ->whereHas('coaVersion', fn ($query) => $query->where('status', 'active'))
                ->whereDoesntHave('children')
                ->exists();

            if (! $postable) {
                $fail(__('account.not_postable'));
            }
        };
    }
}
