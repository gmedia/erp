<?php

use App\Support\ApiKeys\ApiKeyScopes;
use App\Support\ApiKeys\FieldAllowlistFilter;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\File;

uses()->group('webhooks-api');

/**
 * Ekstrak daftar string literal dari sebuah konstanta/objek di katalog TypeScript.
 *
 * @return list<string>
 */
function catalogStrings(string $source, string $anchor): array
{
    $start = strpos($source, $anchor);
    expect($start)->not->toBeFalse("anchor {$anchor} tidak ditemukan");

    $end = strpos($source, '] as const', $start) ?: strpos($source, "\n];", $start) ?: strpos($source, "\n    ],", $start);
    $slice = substr($source, (int) $start, (int) $end - (int) $start);
    preg_match_all("/'([^']+)'/", $slice, $matches);

    return $matches[1];
}

/**
 * @return array<string, mixed>
 */
function catalogLocale(string $file): array
{
    return json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);
}

it('mencocokkan katalog scope UI dengan ApiKeyScopes backend', function () {
    $source = File::get(resource_path('js/utils/webhook-api-catalog.ts'));

    expect(catalogStrings($source, 'API_KEY_SCOPE_VALUES'))->toBe(ApiKeyScopes::ALLOWED);
});

it('mencocokkan katalog field per resource UI dengan FieldAllowlistFilter backend', function () {
    $source = File::get(resource_path('js/utils/webhook-api-catalog.ts'));

    foreach (FieldAllowlistFilter::SAFE_FIELDS as $resource => $fields) {
        $start = strpos($source, "    {$resource}: [");
        expect($start)->not->toBeFalse("resource {$resource} tidak ada di katalog UI");

        $end = strpos($source, '],', (int) $start);
        preg_match_all("/'([^']+)'/", substr($source, (int) $start, (int) $end - (int) $start), $matches);

        expect($matches[1])->toBe($fields, "field {$resource} berbeda dari backend");
    }
});

it('mencocokkan katalog event UI dengan WebhookEvents backend tanpa ping', function () {
    $source = File::get(resource_path('js/utils/webhook-api-catalog.ts'));
    $expected = array_values(array_diff(WebhookEvents::ALLOWED, [WebhookEvents::WEBHOOK_PING]));

    expect(catalogStrings($source, 'WEBHOOK_EVENT_VALUES'))->toBe($expected);
});

it('memiliki terjemahan en dan id untuk setiap scope, event, status dan resource', function () {
    foreach (['en.json', 'id.json'] as $file) {
        $locale = catalogLocale($file);
        $keyFor = static fn (string $value): string => str_replace([':', '.'], '_', $value);

        foreach (ApiKeyScopes::ALLOWED as $scope) {
            expect($locale['form_fields']['api_keys'])->toHaveKey('scope_' . $keyFor($scope));
        }

        foreach (array_keys(FieldAllowlistFilter::SAFE_FIELDS) as $resource) {
            expect($locale['form_fields']['api_keys'])->toHaveKey('resource_' . $resource);
        }

        foreach (array_diff(WebhookEvents::ALLOWED, [WebhookEvents::WEBHOOK_PING]) as $event) {
            expect($locale['form_fields']['webhooks'])->toHaveKey('event_' . $keyFor($event));
        }

        foreach (['active', 'revoked', 'expired', 'inactive', 'tripped', 'pending', 'delivered', 'failed', 'dead_letter'] as $status) {
            expect($locale['page']['webhooks_api'])->toHaveKey('status_' . $status);
        }
    }
});

it('menggunakan ikon KeyRound dan Webhook untuk menu admin kunci API dan webhook', function () {
    $menu = File::get(database_path('seeders/MenuSeeder.php'));

    expect($menu)->toContain("'icon' => 'KeyRound'")
        ->and($menu)->toContain("'icon' => 'Webhook'")
        ->and($menu)->toContain("'url' => 'admin/api-keys'")
        ->and($menu)->toContain("'url' => 'admin/webhooks'");
});
