<?php

use App\Models\Company;
use App\Models\Employment;
use App\Models\Setting;
use App\Services\ApiKeys\ExternalApiPackExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('webhooks-api');

function integratorPackAdmin(): void
{
    $user = CreatesBranchScopedUser::make(null, ['api_key']);
    $companyId = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

    Employment::query()->where('employee_id', $user->employee->id)->update(['company_id' => $companyId]);

    Sanctum::actingAs($user->refresh(), ['*']);
}

it('mengunduh openapi, postman, dan typescript untuk operator berizin api_key', function () {
    Setting::set('company_name', 'PT Contoh Netral');
    integratorPackAdmin();

    $expected = [
        'openapi' => ['erp-external-v1-openapi.json', 'application/json; charset=utf-8'],
        'postman' => ['erp-external-v1-postman.json', 'application/json; charset=utf-8'],
        'typescript' => ['erp-external-v1-client.ts', 'text/plain; charset=utf-8'],
    ];

    foreach ($expected as $format => [$filename, $contentType]) {
        $response = get('/api/api-keys/integrator-pack/' . $format);

        $response->assertOk()
            ->assertHeader('Content-Type', $contentType)
            ->assertHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($response->headers->get('Cache-Control'))
            ->toContain('private')
            ->toContain('no-store')
            ->and($response->getContent())->not->toBeEmpty();
    }
});

it('mengekspor OpenAPI 3.1 dari jalur generator yang sama dengan openapi.json', function () {
    Setting::set('company_name', 'PT Contoh Netral');
    integratorPackAdmin();

    $pack = json_decode(
        get('/api/api-keys/integrator-pack/openapi')->assertOk()->getContent(),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $spec = getJson('/api/api-keys/openapi.json')->assertOk()->json();

    expect($pack['openapi'] ?? null)->toMatch('/^3\.1\.\d+$/')
        ->and($pack['info']['title'] ?? null)->toBe('PT Contoh Netral')
        ->and($pack['paths'])->toEqual($spec['paths'])
        ->and($pack['components']['securitySchemes'] ?? [])->toEqual($spec['components']['securitySchemes']);
});

it('mengekspor Postman Collection v2.1.0 dengan auth bearer, variabel placeholder, dan folder per tag', function () {
    Setting::set('company_name', 'PT Contoh Netral');
    integratorPackAdmin();

    $body = get('/api/api-keys/integrator-pack/postman')->assertOk()->getContent();
    $collection = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    expect($collection['info']['schema'] ?? null)->toBe('https://schema.getpostman.com/json/collection/v2.1.0/collection.json')
        ->and($collection['info']['name'] ?? null)->toContain('PT Contoh Netral')
        ->and($collection['auth']['type'] ?? null)->toBe('bearer')
        ->and($collection['auth']['bearer'][0]['value'] ?? null)->toBe('{{apiKey}}')
        ->and($collection['variable'])->toContain(['key' => 'baseUrl', 'value' => 'https://erp.example.com', 'type' => 'string'])
        ->and($collection['variable'])->toContain(['key' => 'apiKey', 'value' => 'erp_live_replace_me', 'type' => 'string'])
        ->and($collection['item'])->not->toBeEmpty();

    $folders = collect($collection['item']);
    expect($folders->pluck('name')->all())->toContain('ExternalApi')->toContain('ExternalOperationsApi');

    $requests = $folders->flatMap(fn (array $folder) => $folder['item'])->values();
    expect($requests)->not->toBeEmpty();

    foreach ($requests as $request) {
        expect($request['request']['url']['raw'] ?? '')->toStartWith('{{baseUrl}}/api/external/v1/')
            ->and($request['request']['url']['path'] ?? [])->toContain('api')->toContain('external')->toContain('v1');
    }

    $detailRequest = $requests->first(
        fn (array $request): bool => ($request['request']['url']['raw'] ?? '') === '{{baseUrl}}/api/external/v1/products/:code',
    );
    expect($detailRequest)->not->toBeNull()
        ->and($detailRequest['request']['url']['variable'][0]['key'] ?? null)->toBe('code');

    $listRequest = $requests->first(
        fn (array $request): bool => str_contains((string) ($request['request']['url']['raw'] ?? ''), '/api/external/v1/products?'),
    );
    expect($listRequest)->not->toBeNull()
        ->and(collect($listRequest['request']['url']['query'] ?? [])->pluck('key')->all())->toContain('search', 'per_page');

    expect(strtolower($body))->not->toContain('localhost')
        ->and(strtolower($body))->not->toContain('127.0.0.1');
});

it('mengekspor SDK TypeScript bertipe dengan fetch standar dan dukungan idempotency key', function () {
    integratorPackAdmin();

    $body = get('/api/api-keys/integrator-pack/typescript')->assertOk()->getContent();

    expect($body)->toContain('export class ErpExternalClient')
        ->toContain('export interface ErpExternalClientOptions')
        ->toContain('baseUrl: string;')
        ->toContain('apiKey: string;')
        ->toContain('fetchImpl?: typeof fetch;')
        ->toContain('Authorization: `Bearer ${apiKey}`')
        ->toContain('X-Idempotency-Key')
        ->toContain('async products(')
        ->toContain('async product(')
        ->toContain('async salesOrders(')
        ->toContain('async customerInvoices(')
        ->toContain('async stockOnHand(')
        ->toContain('async subscriptions(')
        ->toContain('async productionOrders(')
        ->toContain('async projects(')
        ->toContain('export interface ExternalApiProductsResponse')
        ->toContain('export interface ExternalApiProductsQuery')
        ->toContain('Promise<ExternalApiProductsResponse>');
});

it('menyanitasi company_name berbahaya pada JSDoc dan identifier TypeScript', function () {
    Setting::set('company_name', "Evil */ alert(1); //\n\";");
    integratorPackAdmin();

    $body = get('/api/api-keys/integrator-pack/typescript')->assertOk()->getContent();

    expect($body)->toContain('Evil *\\/ alert(1);')
        ->not->toContain('Evil */ alert(1)')
        ->not->toContain("alert(1); //\n")
        ->and(substr_count($body, '/**'))->toBe(substr_count($body, '*/'));

    $firstClose = strpos($body, '*/');
    expect($firstClose)->not->toBeFalse()
        ->and(strpos($body, 'Evil *\\/ alert(1);'))->toBeLessThan($firstClose);

    $spec = [
        'openapi' => '3.1.0',
        'info' => ['title' => "Evil */ alert(1); //\n\";", 'version' => '1.0.0'],
        'servers' => [['url' => 'https://internal.example.local/api/external/v1']],
        'paths' => [
            '/evil/{bad-name}' => [
                'get' => [
                    'operationId' => 'evil */ alert(1); //',
                    'tags' => ['Evil */ tag'],
                    'parameters' => [
                        ['name' => 'bad-name', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        [
                            'name' => 'evil"; alert(1); //',
                            'in' => 'query',
                            'schema' => ['type' => 'string', 'enum' => ['"; alert(1); //', '</script>']],
                        ],
                    ],
                    'responses' => [
                        '200' => [
                            'description' => 'ok',
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'bad-key' => ['type' => 'string'],
                                            'class' => ['type' => 'string'],
                                        ],
                                        'required' => ['bad-key'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    $ts = app(ExternalApiPackExporter::class)->export('typescript', $spec)['body'];

    expect($ts)->not->toContain('Evil */ alert(1)')
        ->not->toContain('bad-key')
        ->not->toContain('</script>')
        ->toContain('bad_key')
        ->and(substr_count($ts, '/**'))->toBe(substr_count($ts, '*/'));

    preg_match_all('/export interface ([A-Za-z_][A-Za-z0-9_]*)/', $ts, $matches);

    foreach ($matches[1] as $identifier) {
        expect($identifier)->toMatch('/\A[A-Za-z_][A-Za-z0-9_]*\z/');
    }
});

it('menolak format paket yang tidak ada di allowlist dengan 422', function () {
    integratorPackAdmin();

    getJson('/api/api-keys/integrator-pack/xml')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');

    getJson('/api/api-keys/integrator-pack/..%2Fetc')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');

    getJson('/api/api-keys/integrator-pack/../etc')
        ->assertStatus(422)
        ->assertJsonValidationErrors('format');
});

it('menolak pengguna tanpa permission api_key dan tanpa sesi', function () {
    getJson('/api/api-keys/integrator-pack/openapi')->assertUnauthorized();

    Sanctum::actingAs(CreatesBranchScopedUser::make(null, []), ['*']);

    getJson('/api/api-keys/integrator-pack/openapi')->assertForbidden();
});

it('mengekspor semua berkas melalui command erp:export-api-pack', function () {
    Setting::set('company_name', 'PT Contoh Netral');
    $output = storage_path('framework/testing/api-integrator-pack-' . bin2hex(random_bytes(4)));

    try {
        $exit = Artisan::call('erp:export-api-pack', [
            '--format' => 'all',
            '--output' => $output,
        ]);

        expect($exit)->toBe(0)
            ->and(File::exists($output . '/erp-external-v1-openapi.json'))->toBeTrue()
            ->and(File::exists($output . '/erp-external-v1-postman.json'))->toBeTrue()
            ->and(File::exists($output . '/erp-external-v1-client.ts'))->toBeTrue();

        $openApi = json_decode(File::get($output . '/erp-external-v1-openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $postman = json_decode(File::get($output . '/erp-external-v1-postman.json'), true, 512, JSON_THROW_ON_ERROR);
        $typescript = File::get($output . '/erp-external-v1-client.ts');

        expect($openApi['openapi'] ?? null)->toMatch('/^3\.1\.\d+$/')
            ->and($openApi['info']['title'] ?? null)->toBe('PT Contoh Netral')
            ->and($postman['info']['schema'] ?? null)->toBe('https://schema.getpostman.com/json/collection/v2.1.0/collection.json')
            ->and($typescript)->toContain('export class ErpExternalClient');
    } finally {
        File::deleteDirectory($output);
    }
});
