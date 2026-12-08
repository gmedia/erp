<?php

namespace Tests\Traits;

use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use App\Services\Webhooks\WebhookDnsResolver;
use Laravel\Sanctum\Sanctum;

/**
 * Pembantu tes webhook (T4E-PR2, #1091): DNS palsu deterministik + operator admin webhook.
 */
final class WebhookTestSupport
{
    public const ADMIN_PERMISSIONS = [
        'webhook', 'webhook.create', 'webhook.edit', 'webhook.delete', 'webhook.rotate', 'webhook.replay', 'webhook.test',
    ];

    public static function defaultCompany(): Company
    {
        return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    }

    /**
     * Ganti resolver DNS dengan peta host => daftar IP. Host tak terdaftar = tidak ter-resolve.
     * Peta bisa diubah antar-panggilan (`$map->hosts[...] = [...]`) untuk mensimulasikan DNS rebinding.
     *
     * @param  array<string, list<string>>  $hosts
     */
    public static function fakeDns(array $hosts): object
    {
        $resolver = new class($hosts) implements WebhookDnsResolver
        {
            public int $calls = 0;

            /** @param array<string, list<string>> $hosts */
            public function __construct(public array $hosts) {}

            public function resolve(string $host): array
            {
                $this->calls++;

                return $this->hosts[$host] ?? [];
            }
        };

        app()->instance(WebhookDnsResolver::class, $resolver);

        return $resolver;
    }

    /**
     * @param  list<string>  $permissions
     */
    public static function operator(?int $branchId = null, ?array $permissions = null): User
    {
        $user = CreatesBranchScopedUser::make($branchId, $permissions ?? self::ADMIN_PERMISSIONS);
        Employment::query()->where('employee_id', $user->employee->id)->update(['company_id' => self::defaultCompany()->id]);

        return $user->refresh();
    }

    public static function actAsAdmin(?int $branchId = null): User
    {
        $user = self::operator($branchId);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }
}
