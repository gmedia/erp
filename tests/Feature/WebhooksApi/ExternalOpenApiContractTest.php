<?php

use App\Models\Company;
use App\Models\Employment;
use App\Models\Setting;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('webhooks-api');

function openApiContractAdmin(): void
{
    $user = CreatesBranchScopedUser::make(null, ['api_key']);
    $companyId = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

    Employment::query()->where('employee_id', $user->employee->id)->update(['company_id' => $companyId]);

    Sanctum::actingAs($user->refresh(), ['*']);
}

/**
 * @return array<string, mixed>
 */
function openApiContractSpec(): array
{
    /** @var array<string, mixed> $spec */
    $spec = getJson('/api/api-keys/openapi.json')->assertOk()->json();

    return $spec;
}

/**
 * @param  array<string, mixed>  $node
 * @return list<string>
 */
function openApiContractPropertyNames(array $node): array
{
    $names = [];

    if (isset($node['properties']) && is_array($node['properties'])) {
        foreach ($node['properties'] as $property => $child) {
            $names[] = (string) $property;

            if (is_array($child)) {
                $names = [...$names, ...openApiContractPropertyNames($child)];
            }
        }
    }

    if (isset($node['items']) && is_array($node['items'])) {
        $names = [...$names, ...openApiContractPropertyNames($node['items'])];
    }

    foreach (['allOf', 'anyOf', 'oneOf'] as $combinator) {
        if (! isset($node[$combinator]) || ! is_array($node[$combinator])) {
            continue;
        }

        foreach ($node[$combinator] as $child) {
            if (is_array($child)) {
                $names = [...$names, ...openApiContractPropertyNames($child)];
            }
        }
    }

    return array_values(array_unique($names));
}

it('menyajikan OpenAPI 3.1 hanya untuk /api/external/v1 dan mematikan docs bawaan Scramble', function () {
    openApiContractAdmin();

    $spec = openApiContractSpec();

    expect($spec['openapi'] ?? null)->toMatch('/^3\.1\.\d+$/')
        ->and(config('scramble.api_path'))->toBe('api/external/v1');

    $expectedPaths = [
        '/products',
        '/products/{code}',
        '/sales-orders',
        '/sales-orders/{ulid}',
        '/customer-invoices',
        '/customer-invoices/{invoiceNumber}',
        '/stock-on-hand',
        '/subscriptions',
        '/subscriptions/{ulid}',
        '/production-orders',
        '/production-orders/{ulid}',
        '/projects',
        '/projects/{ulid}',
    ];

    expect(array_keys($spec['paths']))->toEqualCanonicalizing($expectedPaths);

    foreach (array_keys($spec['paths']) as $path) {
        expect(str_starts_with($path, '/api/'))->toBeFalse("Path internal bocor ke OpenAPI: {$path}");
    }

    expect($spec['servers'] ?? [])->not->toBeEmpty();

    foreach ($spec['servers'] as $server) {
        expect($server['url'])->toEndWith('/api/external/v1');
    }

    expect(Route::has('scramble.docs.ui'))->toBeFalse()
        ->and(Route::has('scramble.docs.document'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->contains(
            fn ($route): bool => in_array($route->uri(), ['docs/api', 'docs/api.json'], true),
        ))->toBeFalse();
});

it('mendokumentasikan skema keamanan scoped API key', function () {
    openApiContractAdmin();

    $spec = openApiContractSpec();
    $schemes = $spec['components']['securitySchemes'] ?? [];
    $security = $spec['security'] ?? [];

    expect($schemes)->toHaveKeys(['bearerAuth', 'apiKeyHeader'])
        ->and($schemes['bearerAuth'])->toMatchArray([
            'type' => 'http',
            'scheme' => 'bearer',
            'bearerFormat' => 'Scoped API Key',
        ])
        ->and($schemes['apiKeyHeader'])->toMatchArray([
            'type' => 'apiKey',
            'in' => 'header',
            'name' => 'X-API-Key',
        ])
        ->and(collect($security)->contains(fn (array $requirement): bool => array_key_exists('bearerAuth', $requirement)))->toBeTrue()
        ->and(collect($security)->contains(fn (array $requirement): bool => array_key_exists('apiKeyHeader', $requirement)))->toBeTrue();
});

it('mendokumentasikan parameter query sesuai endpoint tanpa parameter asing', function () {
    openApiContractAdmin();

    $spec = openApiContractSpec();

    $expectedQueryParameters = [
        '/products' => ['search', 'per_page'],
        '/sales-orders' => ['status', 'per_page'],
        '/customer-invoices' => ['status', 'per_page'],
        '/stock-on-hand' => ['product_code', 'warehouse_code', 'per_page'],
        '/subscriptions' => ['status', 'search', 'per_page'],
        '/production-orders' => ['status', 'search', 'per_page'],
        '/projects' => ['status', 'search', 'per_page'],
    ];

    foreach ($expectedQueryParameters as $path => $expectedNames) {
        $parameters = collect($spec['paths'][$path]['get']['parameters'] ?? [])
            ->where('in', 'query')
            ->pluck('name')
            ->all();

        expect($parameters)->toEqualCanonicalizing($expectedNames);
    }

    $detailPaths = [
        '/products/{code}',
        '/sales-orders/{ulid}',
        '/customer-invoices/{invoiceNumber}',
        '/subscriptions/{ulid}',
        '/production-orders/{ulid}',
        '/projects/{ulid}',
    ];

    foreach ($detailPaths as $path) {
        $parameters = collect($spec['paths'][$path]['get']['parameters'] ?? []);

        expect($parameters->where('in', 'query')->all())->toBe([])
            ->and($parameters->where('in', 'path')->count())->toBe(1);
    }
});

it('mendokumentasikan respons 200 persis sesuai FieldAllowlistFilter::SAFE_FIELDS', function () {
    openApiContractAdmin();

    $spec = openApiContractSpec();

    $pathsByResource = [
        FieldAllowlistFilter::PRODUCTS => ['/products', '/products/{code}'],
        FieldAllowlistFilter::SALES_ORDERS => ['/sales-orders', '/sales-orders/{ulid}'],
        FieldAllowlistFilter::CUSTOMER_INVOICES => ['/customer-invoices', '/customer-invoices/{invoiceNumber}'],
        FieldAllowlistFilter::STOCK => ['/stock-on-hand', null],
        FieldAllowlistFilter::SUBSCRIPTIONS => ['/subscriptions', '/subscriptions/{ulid}'],
        FieldAllowlistFilter::PRODUCTION_ORDERS => ['/production-orders', '/production-orders/{ulid}'],
        FieldAllowlistFilter::PROJECTS => ['/projects', '/projects/{ulid}'],
    ];

    foreach ($pathsByResource as $resource => [$listPath, $detailPath]) {
        $safeFields = FieldAllowlistFilter::SAFE_FIELDS[$resource];

        $listSchema = $spec['paths'][$listPath]['get']['responses']['200']['content']['application/json']['schema'];
        $listRowProperties = $listSchema['properties']['data']['items']['properties'] ?? null;

        expect($listRowProperties)->not->toBeNull()
            ->and(array_keys($listRowProperties))->toBe($safeFields);

        if ($detailPath === null) {
            continue;
        }

        $detailSchema = $spec['paths'][$detailPath]['get']['responses']['200']['content']['application/json']['schema'];
        $detailRowProperties = $detailSchema['properties']['data']['properties'] ?? null;

        expect($detailRowProperties)->not->toBeNull()
            ->and(array_keys($detailRowProperties))->toBe($safeFields);
    }

    $sensitivePattern = '/password|secret|token|key_hash|api_key|private_key|nik|npwp|email|phone|address|notes|description/i';

    foreach ($spec['paths'] as $path => $operations) {
        foreach ($operations as $operation) {
            $schema = $operation['responses']['200']['content']['application/json']['schema'] ?? null;

            if (! is_array($schema)) {
                continue;
            }

            foreach (openApiContractPropertyNames($schema) as $propertyName) {
                expect(preg_match($sensitivePattern, $propertyName))->toBe(0, "{$path} membocorkan properti sensitif: {$propertyName}");
            }
        }
    }
});

it('hanya dapat diakses operator berizin api_key dan menolak akses tanpa sesi atau tanpa izin', function () {
    getJson('/api/api-keys/openapi.json')->assertUnauthorized();

    Sanctum::actingAs(CreatesBranchScopedUser::make(null, []), ['*']);
    getJson('/api/api-keys/openapi.json')->assertForbidden();

    openApiContractAdmin();

    $response = getJson('/api/api-keys/openapi.json')->assertOk();

    expect($response->json('openapi'))->toMatch('/^3\.1\.\d+$/')
        ->and($response->json('paths'))->toBeArray();
});

it('memakai nama perusahaan dari Setting dan bebas brand hardcoded di JSON OpenAPI', function () {
    Setting::set('company_name', 'PT Contoh Netral');

    openApiContractAdmin();

    $spec = openApiContractSpec();
    $json = json_encode($spec, JSON_THROW_ON_ERROR);

    expect($spec['info']['title'])->toBe('PT Contoh Netral')
        ->and(strtolower($json))->not->toContain('gmedia')
        ->and(strtolower($json))->not->toContain('gmedia.co.id');
});

it('jatuh ke config app.name saat company_name kosong', function () {
    Setting::query()->where('key', 'company_name')->update(['value' => '']);
    config(['app.name' => 'Neutral ERP']);

    openApiContractAdmin();

    $spec = openApiContractSpec();

    expect($spec['info']['title'])->toBe('Neutral ERP');
});
