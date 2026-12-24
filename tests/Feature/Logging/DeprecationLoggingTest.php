<?php

use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Listeners\CreateConfigurationSandbox;
use Laravel\Octane\Listeners\GiveNewApplicationInstanceToLogManager;
use Laravel\Sanctum\Sanctum;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('logging');

/**
 * @return list<string>
 */
function capturedDeprecations(): array
{
    /** @var TestHandler $handler */
    $handler = Log::channel('deprecations')->getHandlers()[0];

    return array_map(fn (LogRecord $record): string => $record->message, $handler->getRecords());
}

beforeEach(function () {
    $this->originalServer = $_SERVER;

    // Laravel mengabaikan deprecation saat unit test kecuali flag ini aktif.
    $_SERVER['LOG_DEPRECATIONS_WHILE_TESTING'] = 'true';
});

afterEach(function () {
    $_SERVER = $this->originalServer;
});

test('a deprecation inside an Octane request sandbox never falls back to the emergency logger', function () {
    $emergencyLog = tempnam(sys_get_temp_dir(), 'emergency-log-');
    config(['logging.channels.emergency.path' => $emergencyLog]);

    // Octane meng-clone config per request; LogManager membaca clone itu, bukan config aplikasi dasar.
    $app = app();
    $app->make('log');
    $event = new RequestReceived($app, clone $app, Request::create('/'));
    (new CreateConfigurationSandbox)->handle($event);
    (new GiveNewApplicationInstanceToLogManager)->handle($event);

    try {
        trigger_deprecation('vendor/package', '1.0', 'Sandboxed deprecation.');

        expect(file_get_contents($emergencyLog))->toBe('');
    } finally {
        $app->make('log')->setApplication($app);
        unlink($emergencyLog);
    }
});

test('the deprecations channel forwards to LOG_DEPRECATIONS_CHANNEL', function (string $env, string $channel) {
    $_SERVER['LOG_DEPRECATIONS_CHANNEL'] = $env;

    $config = require config_path('logging.php');

    expect($config['channels']['deprecations']['channels'])->toBe([$channel])
        ->and($config['channels'])->toHaveKey($channel);
})->with([
    'discarded by default' => ['null', 'null'],
    'written to a real channel' => ['stderr', 'stderr'],
]);

test('master list endpoints log no deprecations', function (string $permission, string $model, string $url) {
    Sanctum::actingAs(createTestUserWithPermissions([$permission]), ['*']);
    $model::factory()->create();

    config(['logging.channels.deprecations' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
    Log::forgetChannel('deprecations');

    getJson($url)->assertOk();
    getJson("{$url}?search=a&status=active&sort_by=name&sort_direction=asc&per_page=100&page=1")->assertOk();

    expect(capturedDeprecations())->toBe([]);

    // Kontrol: pastikan deprecation memang tertangkap, sehingga hasil kosong di atas bermakna.
    trigger_deprecation('vendor/package', '1.0', 'Control deprecation.');
    expect(capturedDeprecations())->toHaveCount(1);
})->with([
    'customers' => ['customer', Customer::class, '/api/customers'],
    'products' => ['product', Product::class, '/api/products'],
]);
