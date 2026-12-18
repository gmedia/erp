<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('telemetry-status');

beforeEach(function (): void {
    config([
        'opentelemetry.enabled' => false,
        'opentelemetry.service_name' => 'erp-test',
        'opentelemetry.endpoint' => '',
        'opentelemetry.headers' => '',
        'opentelemetry.allow_cloud' => false,
        'opentelemetry.allow_private_network' => true,
        'opentelemetry.sample_rate' => 1.0,
        'opentelemetry.max_spans_per_batch' => 128,
        'opentelemetry.connect_timeout_seconds' => 0.5,
        'opentelemetry.timeout_seconds' => 1.5,
    ]);
});

test('unauthenticated request is rejected with 401', function () {
    $this->getJson('/api/telemetry-status')->assertUnauthorized();
});

test('user without system_health permission is forbidden with 403', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']), ['*']);

    $this->getJson('/api/telemetry-status')->assertForbidden();
});

test('default disabled configuration returns redacted zero-overhead status', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/telemetry-status')->assertOk();

    $response->assertJson([
        'enabled' => false,
        'service_name' => 'erp-test',
        'exporter_protocol' => 'otlp_http_json',
        'endpoint_configured' => false,
        'endpoint_host' => null,
        'allow_private_network' => true,
        'max_spans_per_batch' => 128,
        'configured_header_names' => [],
        'octane_safe' => true,
        'redaction_rules' => [
            'url_query_string',
            'sql_bindings',
            'sensitive_headers',
        ],
    ]);

    expect((float) $response->json('sample_rate'))->toBe(1.0)
        ->and((float) $response->json('connect_timeout_seconds'))->toBe(0.5)
        ->and((float) $response->json('timeout_seconds'))->toBe(1.5);
});

test('enabled configuration exposes sanitized endpoint and header names without secrets', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.service_name' => 'erp-production',
        'opentelemetry.endpoint' => 'https://user:pass@otel.perusahaan.contoh:4318/v1/traces?token=abc',
        'opentelemetry.headers' => 'Authorization=Bearer secret-token-123,X-Api-Key=super-secret',
        'opentelemetry.allow_private_network' => true,
        'opentelemetry.sample_rate' => 0.25,
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/telemetry-status')->assertOk();

    expect($response->json('enabled'))->toBeTrue()
        ->and($response->json('service_name'))->toBe('erp-production')
        ->and($response->json('exporter_protocol'))->toBe('otlp_http_json')
        ->and($response->json('endpoint_configured'))->toBeTrue()
        ->and($response->json('endpoint_host'))->toBe('https://otel.perusahaan.contoh:4318/v1/traces')
        ->and($response->json('allow_private_network'))->toBeTrue()
        ->and((float) $response->json('sample_rate'))->toBe(0.25)
        ->and($response->json('max_spans_per_batch'))->toBe(128)
        ->and($response->json('configured_header_names'))->toBe(['Authorization', 'X-Api-Key'])
        ->and($response->json('octane_safe'))->toBeTrue()
        ->and($response->json('redaction_rules'))->toBe([
            'url_query_string',
            'sql_bindings',
            'sensitive_headers',
        ]);

    $encoded = json_encode($response->json(), JSON_THROW_ON_ERROR);
    $body = (string) $response->getContent();

    expect($encoded)
        ->not->toContain('secret-token-123')
        ->not->toContain('super-secret')
        ->not->toContain('user:pass')
        ->not->toContain('token=abc')
        ->and($body)
        ->not->toContain('secret-token-123')
        ->not->toContain('super-secret')
        ->not->toContain('user:pass')
        ->not->toContain('token=abc');
});
