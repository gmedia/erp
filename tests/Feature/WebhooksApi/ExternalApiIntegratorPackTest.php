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

/**
 * @return array<string, mixed>
 */
function integratorPackSyntheticSpec(): array
{
    $deepSchema = ['type' => 'string'];
    for ($i = 0; $i < 14; $i++) {
        $deepSchema = ['type' => 'array', 'items' => $deepSchema];
    }

    $kitchenSinkSchema = [
        'type' => 'object',
        'properties' => [
            'string_value' => ['type' => 'string'],
            'integer_value' => ['type' => 'integer'],
            'number_value' => ['type' => 'number'],
            'boolean_value' => ['type' => 'boolean'],
            'date_value' => ['type' => 'string', 'format' => 'date'],
            'date_time_value' => ['type' => 'string', 'format' => 'date-time'],
            'email_value' => ['type' => 'string', 'format' => 'email'],
            'uri_value' => ['type' => 'string', 'format' => 'uri'],
            'url_value' => ['type' => 'string', 'format' => 'url'],
            'uuid_value' => ['type' => 'string', 'format' => 'uuid'],
            'binary_value' => ['type' => 'string', 'format' => 'binary'],
            'example_value' => ['type' => 'string', 'example' => 'explicit-example'],
            'default_value' => ['type' => 'string', 'default' => 'default-value'],
            'mixed_enum' => ['enum' => ['active', 1, 1.5, true, false, null]],
            'nullable_string' => ['type' => ['string', 'null']],
            'weird_type' => ['type' => ['string', 123, 'null']],
            'null_only' => ['type' => ['null']],
            'null_type' => ['type' => 'null'],
            'one_of' => [
                'oneOf' => [['type' => 'string'], ['type' => 'integer']],
                'nullable' => true,
            ],
            'any_of' => [
                'anyOf' => [['type' => 'boolean'], ['type' => 'string']],
                'type' => ['string', 'null'],
            ],
            'all_of' => [
                'allOf' => [
                    ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
                    ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]],
                ],
            ],
            'all_of_scalar' => [
                'allOf' => ['junk', ['type' => 'string', 'example' => 'scalar-example']],
            ],
            'any_of_example' => [
                'anyOf' => ['junk', ['type' => 'string', 'example' => 'picked-example']],
            ],
            'money' => ['$ref' => '#/components/schemas/Money'],
            'external_ref' => ['$ref' => 'https://example.com/external.json'],
            'missing_ref' => ['$ref' => '#/components/schemas/Missing'],
            'escaped_ref' => ['$ref' => '#/components/schemas/A~1B~0C'],
            'double_slash_ref' => ['$ref' => '#/components//schemas/Money'],
            'node' => ['$ref' => '#/components/schemas/Node'],
            'object_additional' => [
                'type' => 'object',
                'additionalProperties' => ['type' => 'string'],
            ],
            'object_plain' => ['type' => 'object'],
            'object_implicit' => [
                'properties' => ['nested' => ['type' => 'string']],
            ],
            'array_items' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'array_no_items' => ['type' => 'array'],
            'array_implicit' => [
                'items' => ['type' => 'integer'],
            ],
            'empty_enum' => ['enum' => []],
            'opaque' => ['description' => 'no type information'],
            'numeric_properties' => [
                'type' => 'object',
                'properties' => [
                    0 => ['type' => 'string'],
                    'broken' => 'not-a-schema',
                    'ok' => ['type' => 'string'],
                ],
            ],
            'no_required_object' => [
                'type' => 'object',
                'properties' => ['value' => ['type' => 'string']],
            ],
            'blank_property_object' => [
                'type' => 'object',
                'properties' => ['   ' => ['type' => 'string']],
            ],
            'collision_properties' => [
                'type' => 'object',
                'properties' => [
                    'bad-key' => ['type' => 'string'],
                    'bad_key' => ['type' => 'string'],
                ],
            ],
            'deep' => $deepSchema,
        ],
    ];

    $queryParameters = [
        ['$ref' => '#/components/parameters/SearchParam'],
        [
            'name' => 'filter',
            'in' => 'query',
            'schema' => ['type' => 'string'],
            'description' => 'Optional filter value.',
        ],
        [
            'name' => 'legacy_filter',
            'in' => 'query',
        ],
        [
            'name' => 'flag',
            'in' => 'query',
            'example' => true,
            'schema' => ['type' => 'boolean'],
        ],
        [
            'name' => 'nullable_example',
            'in' => 'query',
            'example' => null,
            'schema' => ['type' => 'string'],
        ],
        [
            'name' => 'complex_example',
            'in' => 'query',
            'example' => ['nested' => 'value'],
            'schema' => ['type' => 'string'],
        ],
        [
            'name' => 'from_examples',
            'in' => 'query',
            'examples' => [
                'one' => ['value' => 'from-examples'],
            ],
            'schema' => ['type' => 'string'],
        ],
        [
            'name' => 'schema_array',
            'in' => 'query',
            'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        [
            'name' => 'schema_bool',
            'in' => 'query',
            'schema' => ['type' => 'boolean'],
        ],
        [
            'name' => 'null_schema',
            'in' => 'query',
            'schema' => ['type' => ['null']],
        ],
        [
            'name' => 'schema_ref',
            'in' => 'query',
            'schema' => ['$ref' => '#/components/schemas/Money'],
        ],
        [
            'name' => 'X-Trace-Id',
            'in' => 'header',
            'schema' => ['type' => 'string'],
        ],
    ];

    $okResponse = ['description' => 'OK'];
    $dupPath = [
        'get' => [
            'operationId' => 'dup',
            'tags' => ['Widgets'],
            'responses' => [
                '200' => [
                    'description' => 'OK',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['id' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    return [
        'openapi' => '3.1.0',
        'info' => [
            'title' => 'Synthetic Integrator API',
            'version' => '1.0.0',
            'description' => 'Synthetic specification used to verify exporter behavior.',
        ],
        'servers' => [['url' => 'https://erp.example.com/api/external/v1']],
        'components' => [
            'schemas' => [
                'Money' => [
                    'type' => 'object',
                    'properties' => [
                        'amount' => ['type' => 'integer'],
                        'currency' => ['type' => 'string'],
                    ],
                    'required' => ['amount'],
                ],
                'Node' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'child' => ['$ref' => '#/components/schemas/Node'],
                    ],
                ],
                'A/B~C' => [
                    'type' => 'string',
                    'description' => 'Escaped pointer target',
                ],
                'KitchenSink' => $kitchenSinkSchema,
            ],
            'requestBodies' => [
                'KitchenSinkBody' => [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/KitchenSink'],
                        ],
                    ],
                ],
            ],
            'parameters' => [
                'SearchParam' => [
                    'name' => 'search',
                    'in' => 'query',
                    'required' => true,
                    'description' => 'Full-text search term.',
                    'schema' => ['type' => 'string'],
                ],
            ],
            'responses' => [
                'KitchenSinkResponse' => [
                    'description' => 'Kitchen sink response.',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => ['ok' => ['type' => 'boolean']],
                                'required' => ['ok'],
                            ],
                        ],
                    ],
                ],
            ],
            'pathItems' => [
                'RefPath' => [
                    'get' => [
                        'operationId' => 'refPath',
                        'tags' => ['Widgets'],
                        'responses' => ['200' => $okResponse],
                    ],
                ],
            ],
        ],
        'paths' => [
            '/kitchen-sink' => [
                'get' => [
                    'operationId' => 'listKitchenSink',
                    'tags' => ['Widgets'],
                    'summary' => 'List kitchen sink',
                    'description' => 'Detailed kitchen sink description.',
                    'parameters' => $queryParameters,
                    'responses' => [
                        '200' => [
                            'description' => 'OK',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/KitchenSink'],
                                ],
                            ],
                        ],
                    ],
                ],
                'post' => [
                    'operationId' => 'createKitchenSink',
                    'tags' => ['Widgets'],
                    'summary' => 'Create kitchen sink',
                    'requestBody' => ['$ref' => '#/components/requestBodies/KitchenSinkBody'],
                    'responses' => [
                        '201' => [
                            'description' => 'Created',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            '/kitchen-sink/{id}' => [
                'put' => [
                    'tags' => ['   ', 'Widgets'],
                    'parameters' => [
                        [
                            'name' => 'id',
                            'in' => 'path',
                            'required' => true,
                            'description' => 'Widget identifier.',
                            'schema' => ['type' => 'string'],
                        ],
                    ],
                    'requestBody' => [
                        'content' => [
                            'multipart/form-data' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'file' => ['type' => 'string', 'format' => 'binary'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'responses' => [
                        '204' => ['description' => 'No content'],
                    ],
                ],
                'patch' => [
                    'operationId' => 'request',
                    'tags' => ['Widgets'],
                    'summary' => 'Patch kitchen sink',
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/x-www-form-urlencoded' => [
                                'schema' => ['$ref' => '#/components/schemas/Node'],
                            ],
                        ],
                    ],
                    'responses' => [
                        '200' => ['$ref' => '#/components/responses/KitchenSinkResponse'],
                    ],
                ],
                'delete' => [
                    'operationId' => '---',
                    'responses' => [
                        '200' => [
                            'description' => 'OK',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            '/items/{product-id}/{product_id}/{ }/{123}/{class}/{ghost}' => [
                'get' => [
                    'operationId' => 'itemPlaceholders',
                    'tags' => ['Widgets'],
                    'summary' => 'Item placeholders',
                    'parameters' => [
                        [
                            'name' => 'product-id',
                            'in' => 'path',
                            'required' => true,
                            'description' => 'Primary product identifier.',
                            'schema' => ['type' => 'string'],
                        ],
                        [
                            'name' => 'product_id',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string'],
                        ],
                        [
                            'name' => 'class',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string'],
                        ],
                    ],
                    'responses' => ['200' => $okResponse],
                ],
            ],
            '/repeat/{item_id}/nested/{item_id}' => [
                'get' => [
                    'operationId' => 'repeatParam',
                    'tags' => ['Widgets'],
                    'summary' => 'Repeat parameter',
                    'parameters' => [
                        [
                            'name' => 'item_id',
                            'in' => 'path',
                            'required' => true,
                            'schema' => ['type' => 'string'],
                        ],
                    ],
                    'responses' => ['200' => $okResponse],
                ],
            ],
            '/double//slash' => [
                'get' => [
                    'operationId' => 'doubleSlash',
                    'tags' => ['Widgets'],
                    'summary' => 'Double slash path',
                    'responses' => ['200' => $okResponse],
                ],
            ],
            '/no-responses' => [
                'get' => [
                    'operationId' => 'noResponses',
                    'tags' => ['Widgets'],
                ],
            ],
            '/not-found-only' => [
                'get' => [
                    'operationId' => 'notFoundOnly',
                    'tags' => ['Widgets'],
                    'responses' => [
                        '404' => ['description' => 'Not found'],
                    ],
                ],
            ],
            '/broken-params' => [
                'get' => [
                    'operationId' => 'brokenParams',
                    'tags' => ['Widgets'],
                    'parameters' => [
                        'not-an-array',
                        [
                            'name' => 'q',
                            'in' => 'query',
                            'schema' => ['type' => 'string'],
                        ],
                    ],
                    'responses' => ['200' => $okResponse],
                ],
            ],
            '/missing-response-ref' => [
                'get' => [
                    'operationId' => 'missingResponseRef',
                    'tags' => ['Widgets'],
                    'responses' => [
                        '200' => [
                            'description' => 'OK',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/Missing'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            '/raw-binary' => [
                'get' => [
                    'operationId' => 'rawBinary',
                    'tags' => ['Widgets'],
                    'requestBody' => [
                        'content' => [
                            'application/octet-stream' => 'raw-binary',
                        ],
                    ],
                    'responses' => [
                        '200' => [
                            'description' => 'OK',
                            'content' => [
                                'application/json' => [
                                    'example' => 'no-schema',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            '/dup-one' => $dupPath,
            '/dup-two' => $dupPath,
            '/ref-path' => ['$ref' => '#/components/pathItems/RefPath'],
            '/broken-path' => 'not-an-array',
        ],
    ];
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

it('menolak format command tidak valid dan mengekspor format tunggal ke direktori relatif', function () {
    Setting::set('company_name', 'PT Contoh Netral');

    $exit = Artisan::call('erp:export-api-pack', ['--format' => 'xml']);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Unsupported format [xml]. Allowed: all, openapi, postman, typescript.');

    $baseRelative = 'storage/framework/testing/api-pack-relative-' . bin2hex(random_bytes(4));
    $targets = [
        'openapi' => 'erp-external-v1-openapi.json',
        'postman' => 'erp-external-v1-postman.json',
        'typescript' => 'erp-external-v1-client.ts',
    ];

    try {
        foreach ($targets as $format => $filename) {
            $relative = $baseRelative . '-' . $format;
            $directory = base_path($relative);
            $exit = Artisan::call('erp:export-api-pack', [
                '--format' => strtoupper($format),
                '--output' => $relative,
            ]);

            expect($exit)->toBe(0)
                ->and(File::exists($directory . '/' . $filename))->toBeTrue()
                ->and(count(File::files($directory)))->toBe(1);

            File::deleteDirectory($directory);
        }
    } finally {
        foreach (array_keys($targets) as $format) {
            File::deleteDirectory(base_path($baseRelative . '-' . $format));
        }
    }
});

it('memakai direktori default saat output kosong dan gagal saat berkas tidak dapat ditulis', function () {
    Setting::set('company_name', 'PT Contoh Netral');
    $defaultDirectory = base_path('storage/app/api-integrator-pack');
    $defaultExisted = File::isDirectory($defaultDirectory);

    try {
        $exit = Artisan::call('erp:export-api-pack', [
            '--format' => 'openapi',
            '--output' => '   ',
        ]);

        expect($exit)->toBe(0)
            ->and(File::exists($defaultDirectory . '/erp-external-v1-openapi.json'))->toBeTrue();
    } finally {
        if (! $defaultExisted) {
            File::deleteDirectory($defaultDirectory);
        } else {
            File::delete($defaultDirectory . '/erp-external-v1-openapi.json');
        }
    }

    $outputDirectory = storage_path('framework/testing/api-pack-unwritable-' . bin2hex(random_bytes(4)));
    File::partialMock()->shouldReceive('put')->once()->andReturnFalse();

    try {
        $exit = Artisan::call('erp:export-api-pack', [
            '--format' => 'openapi',
            '--output' => $outputDirectory,
        ]);

        expect($exit)->toBe(1)
            ->and(Artisan::output())->toContain('Failed to write ');
    } finally {
        if (is_dir($outputDirectory)) {
            rmdir($outputDirectory);
        }
    }
});

it('mengekspor Postman dari spesifikasi sintetis dengan folder tag, parameter, body, dan sanitasi', function () {
    $exporter = app(ExternalApiPackExporter::class);
    $result = $exporter->export('postman', integratorPackSyntheticSpec());
    $collection = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);

    expect($result['filename'])->toBe('erp-external-v1-postman.json')
        ->and($result['content_type'])->toBe('application/json; charset=utf-8')
        ->and($collection['info']['name'] ?? null)->toBe('Synthetic Integrator API External API v1')
        ->and($collection['auth']['type'] ?? null)->toBe('bearer')
        ->and($collection['variable'])->toContain(['key' => 'baseUrl', 'value' => 'https://erp.example.com', 'type' => 'string'])
        ->and($collection['variable'])->toContain(['key' => 'apiKey', 'value' => 'erp_live_replace_me', 'type' => 'string']);

    $folders = collect($collection['item'])->keyBy('name');
    expect($folders->keys()->all())->toContain('Widgets', 'General')
        ->and($folders['General']['item'][0]['name'] ?? null)->toBe('---');

    $requests = $folders->flatMap(fn (array $folder) => $folder['item'])->values();
    $byName = $requests->keyBy('name');

    $list = $byName['List kitchen sink'] ?? null;
    expect($list)->not->toBeNull()
        ->and($list['request']['description'] ?? null)->toBe("List kitchen sink\n\nDetailed kitchen sink description.");

    $query = collect($list['request']['url']['query'] ?? [])->keyBy('key');
    expect($query['search']['value'] ?? null)->toBe('string')
        ->and($query['search']['description'] ?? null)->toBe('Full-text search term.')
        ->and($query['filter']['description'] ?? null)->toBe('Optional filter value.')
        ->and($query['legacy_filter']['value'] ?? null)->toBe('')
        ->and($query['flag']['value'] ?? null)->toBe('true')
        ->and($query['nullable_example']['value'] ?? null)->toBe('')
        ->and($query['complex_example']['value'] ?? null)->toBe('{"nested":"value"}')
        ->and($query['from_examples']['value'] ?? null)->toBe('from-examples')
        ->and($query['schema_array']['value'] ?? null)->toBe('["string"]')
        ->and($query['schema_bool']['value'] ?? null)->toBe('true')
        ->and($query['null_schema']['value'] ?? null)->toBe('')
        ->and($query['schema_ref']['value'] ?? null)->toBe('{"amount":0,"currency":"string"}')
        ->and($query->has('X-Trace-Id'))->toBeFalse();

    $create = $byName['Create kitchen sink'] ?? null;
    expect($create)->not->toBeNull()
        ->and($create['request']['method'])->toBe('POST')
        ->and($create['request']['header'])->toContain(['key' => 'Content-Type', 'value' => 'application/json']);

    $createBody = json_decode($create['request']['body']['raw'] ?? '', true, 512, JSON_THROW_ON_ERROR);
    expect($createBody['example_value'] ?? null)->toBe('explicit-example')
        ->and($createBody['default_value'] ?? null)->toBe('default-value')
        ->and($createBody['mixed_enum'] ?? null)->toBe('active')
        ->and($createBody['date_value'] ?? null)->toBe('2026-01-01')
        ->and($createBody['date_time_value'] ?? null)->toBe('2026-01-01T00:00:00Z')
        ->and($createBody['email_value'] ?? null)->toBe('user@example.com')
        ->and($createBody['uri_value'] ?? null)->toBe('https://example.com')
        ->and($createBody['url_value'] ?? null)->toBe('https://example.com')
        ->and($createBody['uuid_value'] ?? null)->toBe('00000000-0000-4000-8000-000000000000')
        ->and($createBody['binary_value'] ?? null)->toBe('string')
        ->and($createBody['boolean_value'] ?? null)->toBeTrue()
        ->and($createBody['integer_value'] ?? null)->toBe(0)
        ->and($createBody['number_value'] ?? null)->toBe(0)
        ->and($createBody['array_items'] ?? null)->toBe(['string'])
        ->and($createBody['array_no_items'] ?? null)->toBe([null])
        ->and($createBody['array_implicit'] ?? null)->toBe([0])
        ->and($createBody['object_additional'] ?? null)->toBe(['key' => 'string'])
        ->and($createBody['object_plain'] ?? null)->toBe([])
        ->and($createBody['object_implicit'] ?? null)->toBe(['nested' => 'string'])
        ->and($createBody['all_of'] ?? null)->toBe(['a' => 'string', 'b' => 0])
        ->and($createBody['all_of_scalar'] ?? null)->toBe('scalar-example')
        ->and($createBody['any_of_example'] ?? null)->toBe('picked-example')
        ->and($createBody['money'] ?? null)->toBe(['amount' => 0, 'currency' => 'string'])
        ->and($createBody['escaped_ref'] ?? null)->toBe('string')
        ->and($createBody['double_slash_ref'] ?? null)->toBe(['amount' => 0, 'currency' => 'string'])
        ->and($createBody['node'] ?? null)->toBe(['id' => 'string', 'child' => null])
        ->and($createBody['numeric_properties'] ?? null)->toBe(['ok' => 'string'])
        ->and($createBody['no_required_object'] ?? null)->toBe(['value' => 'string'])
        ->and($createBody['blank_property_object'] ?? null)->toBe(['   ' => 'string'])
        ->and($createBody['collision_properties'] ?? null)->toBe(['bad-key' => 'string', 'bad_key' => 'string'])
        ->and($createBody['one_of'] ?? null)->toBe('string')
        ->and($createBody['any_of'] ?? null)->toBeTrue()
        ->and($createBody['deep'] ?? null)->toBeArray()
        ->and($createBody['opaque'] ?? null)->toBe('string')
        ->and($createBody['empty_enum'] ?? null)->toBe('string');

    foreach (['external_ref', 'missing_ref', 'null_only', 'null_type'] as $nullableKey) {
        expect(array_key_exists($nullableKey, $createBody))->toBeTrue()
            ->and($createBody[$nullableKey])->toBeNull();
    }

    $put = $byName['PUT /kitchen-sink/{id}'] ?? null;
    expect($put)->not->toBeNull()
        ->and($put['request']['method'])->toBe('PUT')
        ->and($put['request']['url']['variable'][0]['description'] ?? null)->toBe('Widget identifier.')
        ->and(json_decode($put['request']['body']['raw'] ?? '', true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['file' => 'string']);

    $patch = $byName['Patch kitchen sink'] ?? null;
    expect($patch)->not->toBeNull()
        ->and($patch['request']['method'])->toBe('PATCH')
        ->and(json_decode($patch['request']['body']['raw'] ?? '', true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['id' => 'string', 'child' => ['id' => 'string', 'child' => null]]);

    $placeholders = $byName['Item placeholders'] ?? null;
    expect($placeholders)->not->toBeNull()
        ->and(collect($placeholders['request']['url']['variable'])->pluck('key')->all())
        ->toBe(['product_id', 'product_id_2', 'param', '_123', 'class', 'ghost'])
        ->and($placeholders['request']['url']['variable'][0]['description'] ?? null)->toBe('Primary product identifier.');

    $repeat = $byName['Repeat parameter'] ?? null;
    expect($repeat)->not->toBeNull()
        ->and(collect($repeat['request']['url']['variable'])->pluck('key')->all())
        ->toBe(['item_id', 'item_id_2']);

    $doubleSlash = $byName['Double slash path'] ?? null;
    expect($doubleSlash['request']['url']['raw'] ?? null)
        ->toBe('{{baseUrl}}/api/external/v1/double/slash');

    expect($byName->has('refPath'))->toBeTrue();
});

it('mengekspor SDK TypeScript dari spesifikasi sintetis dengan tipe kompleks dan identifier aman', function () {
    $exporter = app(ExternalApiPackExporter::class);
    $result = $exporter->export('typescript', integratorPackSyntheticSpec());

    expect($result['filename'])->toBe('erp-external-v1-client.ts')
        ->and($result['content_type'])->toBe('text/plain; charset=utf-8');

    $ts = $result['body'];

    expect($ts)->toContain('export class ErpExternalClient')
        ->toContain('async listKitchenSink(')
        ->toContain('query: ListKitchenSinkQuery')
        ->toContain('async createKitchenSink(')
        ->toContain('body: CreateKitchenSinkRequest')
        ->toContain('async putKitchenSinkId(')
        ->toContain('body?: PutKitchenSinkIdRequest')
        ->toContain('async request_2(')
        ->toContain('async operation(')
        ->toContain('async dup(')
        ->toContain('async dup_2(')
        ->toContain('export interface DupResponse {')
        ->toContain('export interface DupResponse2 {')
        ->toContain('export type CreateKitchenSinkResponse = Array<string>;')
        ->toContain('export type OperationResponse = string;')
        ->toContain('export type MissingResponseRefResponse = unknown;')
        ->toContain('export type PutKitchenSinkIdResponse = unknown;')
        ->toContain('product_id: string, product_id_2: string, param: string, _123: string, class_: string, ghost: string')
        ->toContain('bad_key_2?: string;')
        ->toContain('string | number | null')
        ->toContain('boolean | string | null')
        ->toContain('{ a?: string; } & { b?: number; }')
        ->toContain('Array<unknown>')
        ->toContain('Record<string, string>')
        ->toContain('Record<string, unknown>')
        ->toContain('child?: unknown;')
        ->toContain('escaped_ref?: string;')
        ->toContain('double_slash_ref?: { amount: number; currency?: string; };');

    preg_match_all('/export (?:interface|type) ([A-Za-z_][A-Za-z0-9_]*)/', $ts, $matches);
    expect($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $identifier) {
        expect($identifier)->toMatch('/\A[A-Za-z_][A-Za-z0-9_]*\z/');
    }
});

it('memakai fallback judul, deskripsi, server, base path, dan menolak format tak dikenal', function () {
    $exporter = app(ExternalApiPackExporter::class);

    config(['scramble.api_path' => '']);

    $minimal = $exporter->export('postman', ['openapi' => '3.1.0']);
    $collection = json_decode($minimal['body'], true, 512, JSON_THROW_ON_ERROR);

    expect($collection['info']['name'] ?? null)->toContain((string) config('app.name', 'ERP'))
        ->and($collection['info']['description'] ?? null)->toContain('Import this collection into Postman')
        ->and($collection['item'])->toBe([]);

    $minimalTs = $exporter->export('typescript', ['openapi' => '3.1.0'])['body'];
    expect($minimalTs)->toContain('export class ErpExternalClient')
        ->toContain('export interface ErpExternalClientOptions');

    $specWithBrokenServers = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'Fallback API', 'version' => '1.0.0', 'description' => ''],
        'servers' => [
            'invalid-server',
            ['url' => ''],
            ['url' => 'https://example.com/'],
            ['url' => 'https://example.com/custom/v1'],
        ],
        'paths' => [
            '/ping' => [
                'get' => [
                    'operationId' => 'ping',
                    'responses' => ['200' => ['description' => 'OK']],
                ],
            ],
        ],
    ];
    $postman = json_decode($exporter->export('postman', $specWithBrokenServers)['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($postman['item'][0]['item'][0]['request']['url']['raw'] ?? null)
        ->toBe('{{baseUrl}}/custom/v1/ping');

    $specWithoutServers = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'Configured API', 'version' => '1.0.0'],
        'paths' => [
            '/ping' => [
                'get' => [
                    'operationId' => 'ping',
                    'responses' => ['200' => ['description' => 'OK']],
                ],
            ],
        ],
    ];

    config(['scramble.api_path' => '/api/custom']);
    $configured = json_decode($exporter->export('postman', $specWithoutServers)['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($configured['item'][0]['item'][0]['request']['url']['raw'] ?? null)
        ->toBe('{{baseUrl}}/api/custom/ping');

    config(['scramble.api_path' => '']);
    $default = json_decode($exporter->export('postman', $specWithoutServers)['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($default['item'][0]['item'][0]['request']['url']['raw'] ?? null)
        ->toBe('{{baseUrl}}/api/external/v1/ping');

    expect(fn () => $exporter->export('xml', $specWithoutServers))
        ->toThrow(InvalidArgumentException::class, 'Unsupported API integrator pack format [xml].');
});
