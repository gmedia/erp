<?php

namespace App\Services\Subscriptions;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use Illuminate\Validation\ValidationException;

/**
 * Resolusi akun GL langganan (T4A-PR2b, #1090): pendapatan `41200` dan pendapatan ditangguhkan `21310`.
 *
 * Akun pendapatan: override paket (`revenue_account_id`, bila aktif), selain itu Setting
 * `subscription_revenue_account_id`. Akun ditangguhkan hanya dari Setting `subscription_deferred_revenue_account_id`
 * (paket belum punya override). Keduanya lewat `ResolveControlAccountAction::resolveSettingAccount()` (fail-closed).
 */
class SubscriptionAccountResolver
{
    public const REVENUE_SETTING = 'subscription_revenue_account_id';

    public const REVENUE_CODE = '41200';

    public const DEFERRED_SETTING = 'subscription_deferred_revenue_account_id';

    public const DEFERRED_CODE = '21310';

    public function __construct(private readonly ResolveControlAccountAction $control) {}

    public function revenue(SubscriptionPlan $plan, string $entryDate): Account
    {
        if ($plan->revenue_account_id !== null) {
            $override = Account::query()->whereKey($plan->revenue_account_id)->where('is_active', true)->first();

            if ($override !== null) {
                return $override;
            }
        }

        return $this->control->resolveSettingAccount(self::REVENUE_SETTING, self::REVENUE_CODE, $this->versionId($entryDate));
    }

    /**
     * Akun `21310` untuk penagihan di muka. null = belum dikonfigurasi (setting kosong dan akun tidak ada),
     * sehingga penagihan memakai pengakuan langsung. Setting yang terisi tetapi rusak tetap fail-closed (422).
     */
    public function deferredOrNull(string $entryDate): ?Account
    {
        try {
            return $this->deferred($entryDate);
        } catch (ValidationException|ApiErrorException $exception) {
            $value = Setting::get(self::DEFERRED_SETTING);

            if ($value === null || (is_scalar($value) && trim((string) $value) === '')) {
                return null;
            }

            throw $exception;
        }
    }

    public function deferred(string $entryDate): Account
    {
        return $this->control->resolveSettingAccount(self::DEFERRED_SETTING, self::DEFERRED_CODE, $this->versionId($entryDate));
    }

    private function versionId(string $entryDate): int
    {
        return $this->control->resolveVersion($entryDate)->id;
    }
}
