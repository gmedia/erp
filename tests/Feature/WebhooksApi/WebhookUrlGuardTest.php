<?php

use App\Exceptions\ApiErrorException;
use App\Services\Webhooks\WebhookUrlValidator;
use Tests\Traits\WebhookTestSupport;

uses()->group('webhooks-api');

function whGuard(array $dns = []): WebhookUrlValidator
{
    WebhookTestSupport::fakeDns($dns + ['hooks.example.com' => ['93.184.216.34']]);

    return app(WebhookUrlValidator::class);
}

function whGuardError(WebhookUrlValidator $validator, string $url): ?string
{
    try {
        $validator->validate($url);
    } catch (ApiErrorException $exception) {
        return $exception->errorCode;
    }

    return null;
}

describe('skema, kredensial & port', function () {
    it('menerima https:443 ke IP publik dan mengembalikan IP ter-pin', function () {
        $target = whGuard()->validate('https://hooks.example.com/erp/inbound');

        expect($target->host)->toBe('hooks.example.com')
            ->and($target->port)->toBe(443)
            ->and($target->resolvedIp)->toBe('93.184.216.34')
            ->and($target->curlResolveEntry())->toBe('hooks.example.com:443:93.184.216.34');

        expect(whGuardError(whGuard(), 'https://hooks.example.com:443/x'))->toBeNull();
    });

    it('menulis IPv6 ter-pin dalam kurung siku untuk CURLOPT_RESOLVE', function () {
        $target = whGuard(['v6.example.com' => ['2606:2800:220:1:248:1893:25c8:1946']])->validate('https://v6.example.com/hook');

        expect($target->curlResolveEntry())->toBe('v6.example.com:443:[2606:2800:220:1:248:1893:25c8:1946]');
    });

    it('menolak http kecuali allow_insecure_http aktif (dan hanya di port 80)', function () {
        config(['webhooks.allow_insecure_http' => false]);
        expect(whGuardError(whGuard(), 'http://hooks.example.com/x'))->toBe('webhook.url_scheme_not_allowed');

        config(['webhooks.allow_insecure_http' => true]);
        expect(whGuardError(whGuard(), 'http://hooks.example.com/x'))->toBeNull()
            ->and(whGuardError(whGuard(), 'http://hooks.example.com:80/x'))->toBeNull()
            ->and(whGuardError(whGuard(), 'http://hooks.example.com:443/x'))->toBe('webhook.url_port_not_allowed')
            ->and(whGuardError(whGuard(), 'https://hooks.example.com:80/x'))->toBe('webhook.url_port_not_allowed');
    });

    it('menolak skema non-http(s)', function (string $url) {
        expect(whGuardError(whGuard(), $url))->toBe('webhook.url_scheme_not_allowed');
    })->with([
        'file:///etc/passwd',
        'gopher://hooks.example.com/_x',
        'ftp://hooks.example.com/x',
        'ldap://hooks.example.com/x',
        'dict://hooks.example.com:11211/x',
    ]);

    it('menolak kredensial di URL', function (string $url) {
        expect(whGuardError(whGuard(), $url))->toBe('webhook.url_credentials_not_allowed');
    })->with([
        'https://user:pass@hooks.example.com/x',
        'https://user@hooks.example.com/x',
        'https://:pass@hooks.example.com/x',
    ]);

    it('menolak semua port selain 443', function (int $port) {
        expect(whGuardError(whGuard(), "https://hooks.example.com:{$port}/x"))->toBe('webhook.url_port_not_allowed');
    })->with([22, 80, 3306, 6379, 8080, 8443, 9000, 5432, 25]);

    it('menolak URL rusak, spasi/kontrol, dan notasi IP non-baku', function (string $url) {
        expect(whGuardError(whGuard(), $url))->toBe('webhook.url_invalid');
    })->with([
        'bukan url',
        'https://',
        'https://hooks.example.com/a b',
        "https://hooks.example.com/\r\nHost: evil",
        'https://2130706433/x',
        'https://0x7f.0.0.1/x',
        'https://017700000001/x',
        'https://127.1/x',
        'https://exa_mple.com/x',
    ]);

    it('menolak host yang tidak ter-resolve', function () {
        expect(whGuardError(whGuard(), 'https://tidak-ada.example.com/x'))->toBe('webhook.url_host_unresolvable');
    });
});

describe('matriks IP terlarang (literal)', function () {
    it('menolak IPv4/IPv6 internal & cadangan', function (string $ip) {
        $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        expect(whGuardError(whGuard(), "https://{$host}/x"))->toBe('webhook.url_ip_not_allowed');
    })->with([
        '0.0.0.0', '0.1.2.3', '::',
        '127.0.0.1', '127.255.255.254', '::1',
        '10.0.0.1', '172.16.0.1', '172.31.255.255', '192.168.1.1',
        '169.254.169.254', '169.254.0.1', 'fe80::1', 'fe80::a9fe:a9fe',
        '100.64.0.1', '100.127.255.254',
        'fc00::1', 'fd12:3456::1',
        '224.0.0.1', '239.255.255.255', 'ff02::1',
        '240.0.0.1', '255.255.255.255',
        '192.0.0.1', '198.18.0.1', '198.19.255.255',
        '192.0.2.10', '198.51.100.10', '203.0.113.10', '2001:db8::1',
    ]);

    it('membuka IPv4-mapped IPv6 (dotted & heks) lalu menolak IPv4 internalnya', function (string $ip) {
        expect(whGuardError(whGuard(), "https://[{$ip}]/x"))->toBe('webhook.url_ip_not_allowed');
    })->with([
        '::ffff:127.0.0.1',
        '::ffff:7f00:1',
        '::ffff:169.254.169.254',
        '::ffff:a9fe:a9fe',
        '::ffff:10.0.0.1',
        '::ffff:a00:1',
        '::ffff:192.168.1.1',
        '::ffff:c0a8:101',
        '::ffff:0.0.0.0',
        '0:0:0:0:0:ffff:7f00:1',
        '64:ff9b::7f00:1',
        '2002:7f00:1::',
    ]);

    it('menerima IPv4/IPv6 publik, termasuk IPv4-mapped ke alamat publik', function (string $ip) {
        $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        expect(whGuardError(whGuard(), "https://{$host}/x"))->toBeNull();
    })->with([
        '93.184.216.34', '8.8.8.8', '1.1.1.1', '172.15.255.255', '172.32.0.1', '100.63.255.255', '100.128.0.1',
        '2606:2800:220:1:248:1893:25c8:1946', '::ffff:8.8.8.8', '::ffff:5db8:d822',
    ]);
});

describe('hasil DNS (A + AAAA) & DNS rebinding', function () {
    it('menolak bila SALAH SATU rekaman A/AAAA terlarang', function (array $ips) {
        $guard = whGuard(['mixed.example.com' => $ips]);

        expect(whGuardError($guard, 'https://mixed.example.com/x'))->toBe('webhook.url_ip_not_allowed');
    })->with([
        'A publik + A loopback' => [['93.184.216.34', '127.0.0.1']],
        'A publik + AAAA loopback' => [['93.184.216.34', '::1']],
        'A publik + AAAA mapped metadata' => [['93.184.216.34', '::ffff:169.254.169.254']],
        'A publik + AAAA ULA' => [['93.184.216.34', 'fd00::1']],
        'hanya RFC1918' => [['10.0.0.5']],
        'hanya CGNAT' => [['100.64.0.9']],
    ]);

    it('menolak DNS rebinding: host lolos saat dibuat tetapi kemudian resolve ke IP internal', function () {
        $dns = WebhookTestSupport::fakeDns(['rebind.example.com' => ['93.184.216.34']]);
        $guard = app(WebhookUrlValidator::class);

        // Saat create/update endpoint: IP publik -> lolos.
        expect(whGuardError($guard, 'https://rebind.example.com/x'))->toBeNull();

        // Sebelum pengiriman: penyerang mengganti DNS ke IP internal -> ditolak.
        $dns->hosts['rebind.example.com'] = ['169.254.169.254'];
        expect(whGuardError($guard, 'https://rebind.example.com/x'))->toBe('webhook.url_ip_not_allowed');

        $dns->hosts['rebind.example.com'] = ['::ffff:7f00:1'];
        expect(whGuardError($guard, 'https://rebind.example.com/x'))->toBe('webhook.url_ip_not_allowed')
            ->and($dns->calls)->toBe(3);
    });

    it('menormalkan huruf besar pada host sebelum resolve', function () {
        $target = whGuard()->validate('https://HOOKS.Example.COM/x');

        expect($target->host)->toBe('hooks.example.com');
    });

    it('menolak host dengan titik penutup (FQDN absolut) agar entri CURLOPT_RESOLVE tidak bisa dilewati', function (string $url) {
        $guard = whGuard(['rebind.example.com' => ['93.184.216.34']]);

        expect(whGuardError($guard, $url))->toBe('webhook.url_invalid');
    })->with([
        'https://rebind.example.com./hook',
        'https://HOOKS.Example.COM./x',
        'https://rebind.example.com../hook',
        'https://93.184.216.34./x',
    ]);

    it('literal IP tidak menghasilkan entri CURLOPT_RESOLVE (IPv4 maupun IPv6 publik)', function (string $host, string $ip) {
        $target = whGuard()->validate("https://{$host}/hook");

        expect($target->host)->toBe($ip)
            ->and($target->resolvedIp)->toBe($ip)
            ->and($target->curlResolveEntry())->toBeNull();
    })->with([
        'IPv6 publik' => ['[2606:2800:220:1:248:1893:25c8:1946]', '2606:2800:220:1:248:1893:25c8:1946'],
        'IPv4 publik' => ['93.184.216.34', '93.184.216.34'],
    ]);

    it('hanya mengupas kurung bila isinya literal IPv6 valid', function (string $url) {
        expect(whGuardError(whGuard(), $url))->toBe('webhook.url_invalid');
    })->with([
        'https://[hooks.example.com]/x',
        'https://[93.184.216.34]/x',
        'https://[]/x',
        'https://[not-an-ip]/x',
    ]);

    it('menolak authority `@` kosong', function (string $url) {
        expect(whGuardError(whGuard(), $url))->toBe('webhook.url_credentials_not_allowed');
    })->with([
        'https://@hooks.example.com/x',
        'https://@@hooks.example.com/x',
    ]);

    it('menolak rentang IPv6/IPv4 tambahan (SIIT, NAT64 local-use, Teredo, benchmarking, ORCHID, 6to4 relay)', function (string $ip) {
        $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        expect(whGuardError(whGuard(), "https://{$host}/x"))->toBe('webhook.url_ip_not_allowed');
    })->with([
        '::ffff:0:0:1', '::ffff:0:808:808',
        '64:ff9b:1::1', '64:ff9b:1:ffff::1',
        '2001::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2',
        '2001:2::1', '2001:2:0:ffff::1',
        '2001:10::1', '2001:1f::1', '2001:20::1', '2001:2f::1',
        '192.88.99.1', '192.88.99.254',
    ]);
});
