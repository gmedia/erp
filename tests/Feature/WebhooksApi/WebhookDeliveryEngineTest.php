<?php

use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SalesOrder;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\BoundedWebhookResponseStream;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookPayloadSerializer;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Traits\WebhookTestSupport;

uses(RefreshDatabase::class)->group('webhooks-api');

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 10:00:00');
    WebhookTestSupport::fakeDns(['hooks.example.com' => ['93.184.216.34']]);
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $endpointAttributes
 * @param  array<string, mixed>  $deliveryAttributes
 * @return array{0: WebhookEndpoint, 1: WebhookDelivery}
 */
function whPending(array $endpointAttributes = [], array $deliveryAttributes = []): array
{
    $endpoint = WebhookEndpoint::factory()->create($endpointAttributes + ['signing_secret' => 'whsec_utama']);
    $delivery = WebhookDelivery::factory()->create($deliveryAttributes + [
        'webhook_endpoint_id' => $endpoint->id,
        'event' => 'sales_order.confirmed',
        'payload' => ['event' => 'sales_order.confirmed', 'data' => ['order_number' => 'SO-2026-0042', 'grand_total' => '1500000.00']],
    ]);

    return [$endpoint, $delivery];
}

function whRun(WebhookDelivery $delivery): void
{
    // Job dijalankan sinkron dengan container; dispatch ulang (retry) ditangkap Queue::fake pada tes terkait.
    $delivery->refresh();
    $expectedRetryAt = $delivery->status === WebhookDelivery::STATUS_FAILED ? $delivery->next_retry_at?->getTimestamp() : null;

    (new DispatchWebhookDeliveryJob($delivery->id, $expectedRetryAt))->handle(
        app(WebhookUrlValidator::class),
        app(WebhookPayloadSerializer::class),
        app(WebhookSigner::class),
    );
}

describe('pengiriman sukses', function () {
    it('mengirim POST bertanda tangan, menandai delivered, dan menyetel ulang kegagalan beruntun', function () {
        Http::fake(['https://hooks.example.com/*' => Http::response('{"ok":true}', 200)]);
        [$endpoint, $delivery] = whPending(['consecutive_failures' => 7]);

        whRun($delivery);

        $delivery->refresh();
        $endpoint->refresh();

        expect($delivery->status)->toBe('delivered')
            ->and($delivery->attempts)->toBe(1)
            ->and($delivery->http_status)->toBe(200)
            ->and($delivery->response_body)->toBe('{"ok":true}')
            ->and($delivery->delivered_at->toDateTimeString())->toBe('2026-12-07 10:00:00')
            ->and($delivery->next_retry_at)->toBeNull()
            ->and($endpoint->consecutive_failures)->toBe(0)
            ->and($endpoint->last_delivered_at->toDateTimeString())->toBe('2026-12-07 10:00:00');

        Http::assertSent(function (Request $request) use ($delivery) {
            $body = json_decode($request->body(), true);

            return $request->method() === 'POST'
                && $request->url() === 'https://hooks.example.com/erp/' . basename(parse_url($request->url(), PHP_URL_PATH))
                && $request->header('X-ERP-Event')[0] === 'sales_order.confirmed'
                && $request->header('X-ERP-Delivery-Id')[0] === $delivery->ulid
                && $request->header('X-ERP-Timestamp')[0] === (string) Carbon::now()->getTimestamp()
                && $body['delivery_id'] === $delivery->ulid
                && $body['event'] === 'sales_order.confirmed'
                && $body['company_id'] === $delivery->company_id
                && $body['data'] === ['order_number' => 'SO-2026-0042', 'grand_total' => '1500000.00'];
        });
    });

    it('memotong response_body hingga <= 2048 karakter', function () {
        Http::fake(['*' => Http::response(str_repeat('é', 5000), 200)]);
        [, $delivery] = whPending();

        whRun($delivery);

        expect(strlen($delivery->refresh()->response_body))->toBeLessThanOrEqual(2048);
    });

    it('tidak mengirim ulang pengiriman yang sudah delivered / dead_letter', function () {
        Http::fake();
        [, $delivered] = whPending([], ['status' => 'delivered']);
        [, $dead] = whPending([], ['status' => 'dead_letter']);

        whRun($delivered);
        whRun($dead);

        Http::assertNothingSent();
    });
});

describe('SSRF, DNS rebinding, pin IP & redirect', function () {
    it('opsi klien: CURLOPT_RESOLVE = host:443:ip, allow_redirects=false, timeout <= 10 detik', function () {
        config(['webhooks.timeout_seconds' => 30]); // dikunci ke <= 10 di job
        $captured = [];
        Http::fake(function (Request $request, array $options) use (&$captured) {
            $captured = $options;

            return Http::response('', 200);
        });
        [, $delivery] = whPending();

        whRun($delivery);

        expect($captured['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hooks.example.com:443:93.184.216.34'])
            ->and($captured['allow_redirects'] ?? null)->toBeFalse()
            ->and($captured['timeout'] ?? 99)->toBeLessThanOrEqual(10)
            ->and($delivery->refresh()->status)->toBe('delivered');
    });

    it('IPv6 tervalidasi di-pin dalam kurung siku', function () {
        WebhookTestSupport::fakeDns(['hooks.example.com' => ['2606:2800:220:1:248:1893:25c8:1946']]);
        $captured = [];
        Http::fake(function (Request $request, array $options) use (&$captured) {
            $captured = $options;

            return Http::response('', 200);
        });
        [, $delivery] = whPending();

        whRun($delivery);

        expect($captured['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hooks.example.com:443:[2606:2800:220:1:248:1893:25c8:1946]']);
    });

    it('host literal IP publik tidak memasang CURLOPT_RESOLVE tetapi tetap mengunci protokol & tanpa redirect', function (string $url) {
        $captured = [];
        Http::fake(function (Request $request, array $options) use (&$captured) {
            $captured = $options;

            return Http::response('', 200);
        });
        [$endpoint, $delivery] = whPending();
        $endpoint->forceFill(['url' => $url])->saveQuietly();

        whRun($delivery);

        expect($captured['curl'] ?? [])->not->toHaveKey(CURLOPT_RESOLVE)
            ->and($captured['curl'][CURLOPT_PROTOCOLS] ?? null)->toBe(CURLPROTO_HTTPS)
            ->and($captured['curl'][CURLOPT_MAXREDIRS] ?? null)->toBe(0)
            ->and($delivery->refresh()->status)->toBe('delivered');
    })->with([
        'https://[2606:2800:220:1:248:1893:25c8:1946]/hook',
        'https://93.184.216.34/hook',
    ]);

    it('opsi klien: protokol dikunci ke HTTPS, maxredirs 0, connect timeout <= 5, sink berbatas (bukan stream) tanpa dekode', function () {
        $captured = [];
        Http::fake(function (Request $request, array $options) use (&$captured) {
            $captured = $options;

            return Http::response('', 200);
        });
        [, $delivery] = whPending();

        whRun($delivery);

        expect($captured['curl'][CURLOPT_PROTOCOLS] ?? null)->toBe(CURLPROTO_HTTPS)
            ->and($captured['curl'][CURLOPT_MAXREDIRS] ?? null)->toBe(0)
            ->and($captured['connect_timeout'] ?? 99)->toBeLessThanOrEqual(5)
            ->and($captured)->not->toHaveKey('stream')
            ->and($captured['sink'] ?? null)->toBeInstanceOf(BoundedWebhookResponseStream::class)
            ->and($captured['decode_content'] ?? null)->toBeFalse();
    });

    it('DNS rebinding: URL lolos saat dibuat, saat kirim resolve ke IP internal -> tidak ada HTTP, gagal tercatat', function () {
        $dns = WebhookTestSupport::fakeDns(['hooks.example.com' => ['93.184.216.34']]);
        Http::fake();
        Queue::fake();
        [, $delivery] = whPending();

        $dns->hosts['hooks.example.com'] = ['169.254.169.254'];
        whRun($delivery);

        Http::assertNothingSent();
        $delivery->refresh();
        expect($delivery->status)->toBe('failed')
            ->and($delivery->attempts)->toBe(1)
            ->and($delivery->error_message)->toBe('webhook.url_ip_not_allowed')
            ->and($delivery->http_status)->toBeNull();
    });

    it('menolak IPv4-mapped IPv6 hasil DNS saat kirim', function (string $ip) {
        WebhookTestSupport::fakeDns(['hooks.example.com' => [$ip]]);
        Http::fake();
        Queue::fake();
        [, $delivery] = whPending();

        whRun($delivery);

        Http::assertNothingSent();
        expect($delivery->refresh()->error_message)->toBe('webhook.url_ip_not_allowed');
    })->with(['::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:169.254.169.254', '::ffff:a9fe:a9fe']);

    it('URL endpoint tersimpan yang melanggar port/skema ditolak ulang saat kirim (defense in depth)', function (string $url, string $code) {
        Http::fake();
        Queue::fake();
        [$endpoint, $delivery] = whPending();
        $endpoint->forceFill(['url' => $url])->saveQuietly();

        whRun($delivery);

        Http::assertNothingSent();
        expect($delivery->refresh()->error_message)->toBe($code);
    })->with([
        ['https://hooks.example.com:8080/x', 'webhook.url_port_not_allowed'],
        ['http://hooks.example.com/x', 'webhook.url_scheme_not_allowed'],
        ['https://127.0.0.1/x', 'webhook.url_ip_not_allowed'],
    ]);

    it('respons redirect 30x diperlakukan sebagai kegagalan dan tidak diikuti', function () {
        Http::fake([
            'https://hooks.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        ]);
        Queue::fake();
        [, $delivery] = whPending();

        whRun($delivery);

        Http::assertSentCount(1);
        $delivery->refresh();
        expect($delivery->status)->toBe('failed')
            ->and($delivery->http_status)->toBe(302)
            ->and($delivery->error_message)->toBe('http_302');
    });
});

describe('crypto fail-closed & body respons terbatas', function () {
    it('signing_secret rusak (ciphertext tak terbaca) menggagalkan pengiriman tanpa HTTP dan tanpa kunci kosong', function () {
        Http::fake();
        Queue::fake();
        [$endpoint, $delivery] = whPending();
        DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['signing_secret' => 'rusak']);

        whRun($delivery);

        Http::assertNothingSent();
        $delivery->refresh();
        expect($delivery->status)->toBe('failed')
            ->and($delivery->error_message)->toContain('webhook_signing_secret_unavailable')
            ->and($delivery->http_status)->toBeNull();
    });

    it('signer melempar RuntimeException untuk secret aktif yang tak tersedia', function () {
        [$endpoint] = whPending();
        DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['signing_secret' => 'rusak']);

        expect(fn () => app(WebhookSigner::class)->signatureHeader($endpoint->refresh(), 1, '{}'))
            ->toThrow(RuntimeException::class, 'webhook_signing_secret_unavailable');
    });

    it('signer menolak secret kosong atau hanya spasi', function (string $secret) {
        expect(fn () => app(WebhookSigner::class)->sign($secret, 1, '{}'))
            ->toThrow(RuntimeException::class, 'webhook_signing_secret_unavailable');
    })->with(['kosong' => [''], 'spasi' => ['   ']]);

    it('signatureHeader menolak signing_secret hanya spasi', function () {
        [$endpoint] = whPending();
        $endpoint->signing_secret = '   ';

        expect(fn () => app(WebhookSigner::class)->signatureHeader($endpoint, 1, '{}'))
            ->toThrow(RuntimeException::class, 'webhook_signing_secret_unavailable');
    });

    it('body respons sangat besar hanya dibaca sebatas batas dan tersimpan terpotong aman', function () {
        $big = str_repeat('é', 3_000_000);
        Http::fake(['*' => Http::response($big, 200)]);
        [, $delivery] = whPending();

        whRun($delivery);

        $stored = $delivery->refresh()->response_body;
        expect($delivery->status)->toBe('delivered')
            ->and(strlen($stored))->toBeLessThanOrEqual(WebhookDelivery::RESPONSE_BODY_LIMIT)
            ->and(mb_check_encoding($stored, 'UTF-8'))->toBeTrue()
            ->and($stored)->toStartWith('éé');
    });
});

describe('BoundedWebhookResponseStream', function () {
    it('body 10 KB tidak abort, hanya menyimpan <= RESPONSE_BODY_LIMIT + 4 byte', function () {
        $sink = new BoundedWebhookResponseStream;
        $chunk = str_repeat('a', 1000);
        $written = 0;

        for ($i = 0; $i < 10; $i++) {
            $written += $sink->write($chunk);
        }

        expect($written)->toBe(10_000)
            ->and(strlen((string) $sink))->toBe(WebhookDelivery::RESPONSE_BODY_LIMIT + 4)
            ->and($sink->getSize())->toBe(2052);
    });

    it('melewati 1 MiB write() mengembalikan 0 (abort) tanpa menambah memori', function () {
        $sink = new BoundedWebhookResponseStream;
        $chunk = str_repeat('b', 65_536);
        $aborted = false;

        for ($i = 0; $i < 20; $i++) {
            if ($sink->write($chunk) === 0) {
                $aborted = true;
                break;
            }
        }

        expect($aborted)->toBeTrue()
            ->and(strlen((string) $sink))->toBe(2052);
    });

    it('mendukung read/rewind/eof/getContents dengan bersih', function () {
        $sink = new BoundedWebhookResponseStream;
        $sink->write('halo dunia');

        expect($sink->isReadable())->toBeTrue()
            ->and($sink->isWritable())->toBeTrue()
            ->and($sink->isSeekable())->toBeTrue()
            ->and($sink->read(4))->toBe('halo')
            ->and($sink->tell())->toBe(4)
            ->and($sink->eof())->toBeFalse()
            ->and($sink->getContents())->toBe(' dunia')
            ->and($sink->eof())->toBeTrue();

        $sink->rewind();
        expect($sink->getContents())->toBe('halo dunia');
    });

    it('respons 200 dengan body 10 KB tetap delivered dan tersimpan terpotong', function () {
        Http::fake(['*' => Http::response(str_repeat('x', 10_240), 200)]);
        [, $delivery] = whPending();

        whRun($delivery);

        expect($delivery->refresh()->status)->toBe('delivered')
            ->and(strlen($delivery->response_body))->toBe(WebhookDelivery::RESPONSE_BODY_LIMIT);
    });
});

describe('tanda tangan HMAC dual selama grace', function () {
    it('menandatangani "timestamp.body" dengan HMAC-SHA256 secret aktif saja tanpa previous', function () {
        [$endpoint] = whPending(['signing_secret' => 'whsec_utama']);
        $signer = app(WebhookSigner::class);
        $body = '{"event":"webhook.ping"}';

        $header = $signer->signatureHeader($endpoint, 1765101600, $body);

        expect($header)->toBe('t=1765101600,v1=' . hash_hmac('sha256', '1765101600.' . $body, 'whsec_utama'));
    });

    it('menambahkan v1 kedua (secret lama) selama grace dan hanya satu setelah kedaluwarsa', function () {
        [$endpoint] = whPending([
            'signing_secret' => 'whsec_baru',
            'previous_secret' => 'whsec_lama',
            'previous_secret_expires_at' => now()->addHours(2),
        ]);
        $signer = app(WebhookSigner::class);
        $body = '{"a":1}';
        $primary = hash_hmac('sha256', '100.' . $body, 'whsec_baru');
        $previous = hash_hmac('sha256', '100.' . $body, 'whsec_lama');

        expect($signer->signatureHeader($endpoint, 100, $body))->toBe("t=100,v1={$primary},v1={$previous}");

        Carbon::setTestNow(now()->addHours(3));

        expect($signer->signatureHeader($endpoint->refresh(), 100, $body))->toBe("t=100,v1={$primary}");
    });

    it('header terkirim memuat dua tanda tangan yang dapat diverifikasi penerima selama grace', function () {
        Http::fake(['*' => Http::response('', 200)]);
        [, $delivery] = whPending([
            'signing_secret' => 'whsec_baru',
            'previous_secret' => 'whsec_lama',
            'previous_secret_expires_at' => now()->addHour(),
        ]);

        whRun($delivery);

        Http::assertSent(function (Request $request) {
            $header = $request->header('X-ERP-Signature')[0];
            preg_match('/\At=(\d+),v1=([0-9a-f]{64}),v1=([0-9a-f]{64})\z/', $header, $m);
            $signed = $m[1] . '.' . $request->body();

            return $m !== []
                && hash_equals(hash_hmac('sha256', $signed, 'whsec_baru'), $m[2])
                && hash_equals(hash_hmac('sha256', $signed, 'whsec_lama'), $m[3]);
        });
    });

    it('secret lama yang tak terbaca (ciphertext rusak) tidak ikut menandatangani', function () {
        [$endpoint] = whPending(['previous_secret' => 'whsec_lama', 'previous_secret_expires_at' => now()->addHour()]);
        DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['previous_secret' => 'rusak']);

        $header = app(WebhookSigner::class)->signatureHeader($endpoint->refresh(), 1, '{}');

        expect(substr_count($header, 'v1='))->toBe(1);
    });
});

describe('retry, dead letter & circuit breaker', function () {
    it('gagal non-2xx: status failed, attempts+1, next_retry_at sesuai backoff, retry tertunda diantre', function () {
        Http::fake(fn () => Http::response('server error', 500));
        Queue::fake();
        $expected = [60, 300, 900, 3600, 14400];
        [, $delivery] = whPending();

        foreach (range(1, 4) as $attempt) {
            whRun($delivery->refresh());
            $delivery->refresh();

            expect($delivery->status)->toBe('failed')
                ->and($delivery->attempts)->toBe($attempt)
                ->and($delivery->http_status)->toBe(500)
                ->and($delivery->response_body)->toBe('server error')
                ->and($delivery->next_retry_at->toDateTimeString())
                ->toBe(now()->addSeconds($expected[$attempt - 1])->toDateTimeString());
        }

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, 4);
        Queue::assertPushed(DispatchWebhookDeliveryJob::class, fn (DispatchWebhookDeliveryJob $job) => $job->delay !== null);
    });

    it('percobaan ke-5 yang gagal -> dead_letter tanpa jadwal ulang', function () {
        Http::fake(['*' => Http::response('', 503)]);
        Queue::fake();
        [, $delivery] = whPending([], ['status' => 'failed', 'attempts' => 4, 'next_retry_at' => now()->addMinute()]);

        whRun($delivery);

        $delivery->refresh();
        expect($delivery->status)->toBe('dead_letter')
            ->and($delivery->attempts)->toBe(5)
            ->and($delivery->next_retry_at)->toBeNull();
        Queue::assertNothingPushed();
    });

    it('timeout/koneksi gagal dihitung sebagai kegagalan', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
        Queue::fake();
        [, $delivery] = whPending();

        whRun($delivery);

        $delivery->refresh();
        expect($delivery->status)->toBe('failed')
            ->and($delivery->http_status)->toBeNull()
            ->and($delivery->error_message)->toContain('connection_error');
    });

    it('stale delayed retry setelah replay() menjadi no-op (tidak ada HTTP dan state tidak berubah)', function () {
        Http::fake(fn () => Http::response('', 500));
        Queue::fake();
        [$endpoint, $delivery] = whPending();

        whRun($delivery);
        $delivery->refresh();
        $scheduledAt = $delivery->next_retry_at->getTimestamp();
        Http::assertSentCount(1);

        // Operator me-replay: baris di-reset dan dijadwalkan ulang; job tertunda lama menjadi basi.
        $delivery->update(['status' => 'pending', 'attempts' => 0, 'next_retry_at' => null]);

        $stale = new DispatchWebhookDeliveryJob($delivery->id, $scheduledAt);
        $stale->handle(app(WebhookUrlValidator::class), app(WebhookPayloadSerializer::class), app(WebhookSigner::class));

        Http::assertSentCount(1);
        $delivery->refresh();
        expect($delivery->status)->toBe('pending')->and($delivery->attempts)->toBe(0);

        // Job tertunda yang MASIH cocok dengan jadwal tetap berjalan normal.
        $delivery->update(['status' => 'failed', 'attempts' => 1, 'next_retry_at' => Carbon::createFromTimestamp($scheduledAt)]);
        (new DispatchWebhookDeliveryJob($delivery->id, $scheduledAt))->handle(
            app(WebhookUrlValidator::class),
            app(WebhookPayloadSerializer::class),
            app(WebhookSigner::class),
        );

        Http::assertSentCount(2);
        expect($delivery->refresh()->attempts)->toBe(2);
        expect($endpoint->refresh()->is_active)->toBeTrue();
    });

    it('redelivery job awal (expectedRetryAt null) pada delivery berstatus failed adalah no-op', function () {
        Http::fake();
        [, $delivery] = whPending([], ['status' => 'failed', 'attempts' => 1, 'next_retry_at' => now()->addMinute()]);

        (new DispatchWebhookDeliveryJob($delivery->id))->handle(
            app(WebhookUrlValidator::class),
            app(WebhookPayloadSerializer::class),
            app(WebhookSigner::class),
        );

        Http::assertNothingSent();
        expect($delivery->refresh()->status)->toBe('failed')->and($delivery->attempts)->toBe(1);
    });

    it('kegagalan pada endpoint yang sudah dinonaktifkan circuit breaker tidak menjadwalkan retry tertunda', function () {
        Queue::fake();
        [$endpoint, $delivery] = whPending(['consecutive_failures' => 5]);

        // Worker lain men-trip breaker setelah klaim kita tetapi sebelum kegagalan dicatat.
        Http::fake(function () use ($endpoint) {
            WebhookEndpoint::query()->whereKey($endpoint->id)->update(['is_active' => false, 'disabled_at' => now()]);

            return Http::response('', 500);
        });

        whRun($delivery);

        $delivery->refresh();
        expect($delivery->status)->toBe('failed')
            ->and($delivery->error_message)->toBe('http_500')
            ->and($delivery->next_retry_at)->toBeNull();
        Queue::assertNothingPushed();
    });

    it('job retry tertunda membawa expectedRetryAt yang sama dengan next_retry_at', function () {
        Http::fake(['*' => Http::response('', 500)]);
        Queue::fake();
        [, $delivery] = whPending();

        whRun($delivery);

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, fn (DispatchWebhookDeliveryJob $job) => $job->expectedRetryAt === $delivery->refresh()->next_retry_at->getTimestamp());
    });

    it('replay setelah dead_letter lalu sukses mengembalikan ke delivered', function () {
        Queue::fake();
        Http::fake(['*' => Http::sequence()->push('', 500)->push('ok', 200)]);
        [$endpoint, $delivery] = whPending([], ['status' => 'dead_letter', 'attempts' => 5]);
        WebhookTestSupport::actAsAdmin();

        Pest\Laravel\postJson("/api/webhooks/{$endpoint->ulid}/deliveries/{$delivery->ulid}/replay")->assertStatus(202);
        expect($delivery->refresh()->status)->toBe('pending')->and($delivery->attempts)->toBe(0);

        whRun($delivery);
        expect($delivery->refresh()->status)->toBe('failed')->and($delivery->attempts)->toBe(1);

        whRun($delivery);
        expect($delivery->refresh()->status)->toBe('delivered')->and($delivery->attempts)->toBe(2);
    });

    it('circuit breaker menonaktifkan endpoint saat kegagalan beruntun mencapai 20', function () {
        Http::fake(fn () => Http::response('', 500));
        Queue::fake();
        [$endpoint, $delivery] = whPending(['consecutive_failures' => 18]);

        whRun($delivery);
        expect($endpoint->refresh()->consecutive_failures)->toBe(19)
            ->and($endpoint->is_active)->toBeTrue()
            ->and($endpoint->disabled_at)->toBeNull();

        whRun($delivery->refresh());
        $endpoint->refresh();
        expect($endpoint->consecutive_failures)->toBe(20)
            ->and($endpoint->is_active)->toBeFalse()
            ->and($endpoint->disabled_at->toDateTimeString())->toBe('2026-12-07 10:00:00')
            ->and($endpoint->disabled_reason)->toBe('circuit_breaker_threshold_reached');
    });

    it('kegagalan yang memicu circuit breaker tidak menjadwalkan retry tertunda dan menjaga error asli', function () {
        Http::fake(['*' => Http::response('boom', 500)]);
        Queue::fake();
        [$endpoint, $delivery] = whPending(['consecutive_failures' => 19]);

        whRun($delivery);

        $delivery->refresh();
        expect($endpoint->refresh()->is_active)->toBeFalse()
            ->and($delivery->status)->toBe('failed')
            ->and($delivery->attempts)->toBe(1)
            ->and($delivery->error_message)->toBe('http_500')
            ->and($delivery->http_status)->toBe(500)
            ->and($delivery->next_retry_at)->toBeNull();
        Queue::assertNothingPushed();
    });

    it('endpoint nonaktif: pengiriman tidak dikirim & ditandai failed (dapat di-replay setelah diaktifkan)', function () {
        Http::fake();
        [, $delivery] = whPending(['is_active' => false]);

        whRun($delivery);

        Http::assertNothingSent();
        expect($delivery->refresh()->status)->toBe('failed')->and($delivery->error_message)->toBe('endpoint_inactive');
    });

    it('sukses di tengah rangkaian gagal menyetel ulang penghitung circuit breaker', function () {
        Http::fake(['*' => Http::sequence()->push('', 500)->push('', 200)]);
        Queue::fake();
        [$endpoint, $delivery] = whPending(['consecutive_failures' => 10]);

        whRun($delivery);
        expect($endpoint->refresh()->consecutive_failures)->toBe(11);

        whRun($delivery->refresh());
        expect($endpoint->refresh()->consecutive_failures)->toBe(0);
    });
});

describe('antrean, afterCommit & dispatcher', function () {
    it('job memakai antrean dari config dan afterCommit', function () {
        config(['webhooks.queue' => 'webhooks-prioritas']);

        $job = new DispatchWebhookDeliveryJob(1);

        expect($job->queue)->toBe('webhooks-prioritas')
            ->and($job->afterCommit)->toBeTrue();
    });

    it('dispatcher hanya mengantre untuk endpoint aktif perusahaan yang berlangganan, idempoten per kunci', function () {
        Queue::fake();
        $company = WebhookTestSupport::defaultCompany();
        $subscribed = WebhookEndpoint::factory()->create(['events' => ['sales_order.confirmed']]);
        WebhookEndpoint::factory()->create(['events' => ['customer_invoice.paid']]);
        WebhookEndpoint::factory()->create(['events' => ['sales_order.confirmed'], 'is_active' => false]);
        WebhookEndpoint::factory()->create(['events' => ['sales_order.confirmed'], 'company_id' => Company::factory()->create()->id]);

        $dispatcher = app(WebhookDispatcher::class);
        $subject = ['order_number' => 'SO-2026-0042', 'status' => 'confirmed'];

        $first = $dispatcher->dispatchEvent('sales_order.confirmed', $company->id, null, $subject, 'sales_order.confirmed:42');
        $again = $dispatcher->dispatchEvent('sales_order.confirmed', $company->id, null, $subject, 'sales_order.confirmed:42');

        expect($first)->toHaveCount(1)
            ->and($first[0]->webhook_endpoint_id)->toBe($subscribed->id)
            ->and($again[0]->id)->toBe($first[0]->id)
            ->and(WebhookDelivery::query()->count())->toBe(1);

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, 1);
        Http::assertNothingSent();
    });
});

describe('isolasi cabang pada dispatcher', function () {
    it('event cabang A: ke endpoint company-wide + cabang A, tidak ke cabang B; event company-wide: hanya endpoint company-wide', function () {
        Queue::fake();
        $company = WebhookTestSupport::defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $global = WebhookEndpoint::factory()->create(['branch_id' => null, 'events' => ['sales_order.confirmed']]);
        $forA = WebhookEndpoint::factory()->create(['branch_id' => $branchA->id, 'events' => ['sales_order.confirmed']]);
        $forB = WebhookEndpoint::factory()->create(['branch_id' => $branchB->id, 'events' => ['sales_order.confirmed']]);

        $dispatcher = app(WebhookDispatcher::class);
        $subject = ['order_number' => 'SO-2026-0042', 'status' => 'confirmed'];

        $branchDeliveries = $dispatcher->dispatchEvent('sales_order.confirmed', $company->id, $branchA->id, $subject, 'so:42:a');
        $companyDeliveries = $dispatcher->dispatchEvent('sales_order.confirmed', $company->id, null, $subject, 'so:42:company');

        expect(collect($branchDeliveries)->pluck('webhook_endpoint_id')->sort()->values()->all())
            ->toBe(collect([$global->id, $forA->id])->sort()->values()->all())
            ->and(collect($companyDeliveries)->pluck('webhook_endpoint_id')->all())->toBe([$global->id])
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $forB->id)->count())->toBe(0);
    });
});

describe('payload non-PII', function () {
    it('serializer hanya meloloskan field daftar putih dan membuang PII', function () {
        $serializer = app(WebhookPayloadSerializer::class);
        $order = new SalesOrder([
            'order_number' => 'SO-2026-0042',
            'status' => 'confirmed',
            'grand_total' => '1500000.00',
            'customer_id' => 7,
            'notes' => 'Kirim ke Jl. Merdeka 1, hubungi 08123456789',
            'payment_terms' => 'NIK 3174000000000001',
        ]);

        $data = $serializer->data('sales_order.confirmed', $order);

        expect($data)->toBe(['order_number' => 'SO-2026-0042', 'status' => 'confirmed', 'grand_total' => '1500000.00', 'customer_id' => 7])
            ->and(json_encode($data))->not->toContain('Merdeka')->not->toContain('08123456789')->not->toContain('3174');
    });

    it('tidak ada field PII pada daftar putih untuk event apa pun', function () {
        $forbidden = '/nik|npwp|phone|telepon|email|address|alamat|bank|account|rekening|salary|gaji|medical|medis|password|secret|token|notes|name$/i';

        foreach (WebhookPayloadSerializer::ALLOWED_FIELDS as $event => $fields) {
            foreach ($fields as $field) {
                expect(preg_match($forbidden, $field))->toBe(0, "{$event}.{$field} terlihat seperti PII");
            }
        }

        expect(array_keys(WebhookPayloadSerializer::ALLOWED_FIELDS))
            ->toEqualCanonicalizing([...WebhookEvents::ALLOWED, ...WebhookEvents::DOMAIN_EVENTS]);
    });

    it('envelope memuat event, delivery_id, timestamp, company_id, data dan badan JSON kanonik', function () {
        $serializer = app(WebhookPayloadSerializer::class);

        $envelope = $serializer->envelope('webhook.ping', '01hzzzzzzzzzzzzzzzzzzzzzzz', 3, ['message' => 'ping'], 1765101600);

        expect(array_keys($envelope))->toBe(['event', 'delivery_id', 'timestamp', 'company_id', 'data'])
            ->and($serializer->body($envelope))->toBe('{"event":"webhook.ping","delivery_id":"01hzzzzzzzzzzzzzzzzzzzzzzz","timestamp":1765101600,"company_id":3,"data":{"message":"ping"}}');
    });

    it('body terkirim tidak memuat kolom di luar daftar putih walau payload tersimpan berisi PII', function () {
        Http::fake(['*' => Http::response('', 200)]);
        [, $delivery] = whPending([], [
            'payload' => ['event' => 'sales_order.confirmed', 'data' => [
                'order_number' => 'SO-1',
                'customer_email' => 'budi@example.com',
                'nik' => '3174000000000001',
                'phone' => '08123456789',
                'shipping_address' => 'Jl. Merdeka 1',
            ]],
        ]);

        whRun($delivery);

        Http::assertSent(function (Request $request) {
            $body = $request->body();

            return array_keys(json_decode($body, true)['data']) === ['order_number']
                && ! str_contains($body, 'budi@example.com')
                && ! str_contains($body, '3174')
                && ! str_contains($body, 'Merdeka');
        });
    });
});
