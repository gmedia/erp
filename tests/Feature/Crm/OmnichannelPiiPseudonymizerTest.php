<?php

use App\Services\Omnichannel\PiiPseudonymizer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('crm');

describe('PiiPseudonymizer', function () {
    it('menyembunyikan email dan dapat memulihkannya di instance yang sama', function () {
        $pseudonymizer = new PiiPseudonymizer;
        $original = 'Hubungi saya di budi.santoso@example.com ya.';
        $masked = $pseudonymizer->pseudonymize($original, 'conv-1');

        expect($masked)->not->toContain('budi.santoso@example.com')
            ->and($masked)->toMatch('/\[EMAIL_[a-f0-9]{10}\]/')
            ->and($pseudonymizer->restore($masked))->toBe($original);
    });

    it('menyembunyikan telepon Indonesia dan internasional', function () {
        $pseudonymizer = new PiiPseudonymizer;

        $local = $pseudonymizer->pseudonymize('Nomor saya 0812-3456-7890.', 'conv-phone');
        $intl = $pseudonymizer->pseudonymize('Bisa hubungi +62 812 3456 7890.', 'conv-phone');

        expect($local)->not->toContain('0812-3456-7890')
            ->and($local)->toMatch('/\[PHONE_[a-f0-9]{10}\]/')
            ->and($intl)->not->toContain('+62 812 3456 7890')
            ->and($intl)->toMatch('/\[PHONE_[a-f0-9]{10}\]/');
    });

    it('menyembunyikan NIK 16 digit dan NPWP', function () {
        $pseudonymizer = new PiiPseudonymizer;

        $nik = $pseudonymizer->pseudonymize('NIK 3174 0123 4567 8901', 'conv-id');
        $npwp = $pseudonymizer->pseudonymize('NPWP 12.345.678.9-012.000', 'conv-id');

        expect($nik)->not->toContain('3174 0123 4567 8901')
            ->and($nik)->toMatch('/\[NIK_[a-f0-9]{10}\]/')
            ->and($npwp)->not->toContain('12.345.678.9-012.000')
            ->and($npwp)->toMatch('/\[NPWP_[a-f0-9]{10}\]/');
    });

    it('menghasilkan token deterministik per scope', function () {
        $text = 'Email: budi@example.com';

        $first = (new PiiPseudonymizer)->pseudonymize($text, 'conv-a');
        $second = (new PiiPseudonymizer)->pseudonymize($text, 'conv-a');
        $otherScope = (new PiiPseudonymizer)->pseudonymize($text, 'conv-b');

        expect($first)->toBe($second)
            ->and($first)->not->toBe($otherScope);
    });

    it('menyembunyikan nama berlabel dan nama eksplisit', function () {
        $pseudonymizer = new PiiPseudonymizer;

        $labeled = $pseudonymizer->pseudonymize('Nama: Budi Santoso, mohon info harga.', 'conv-name');
        $explicit = $pseudonymizer->pseudonymize('Pak Hendra Wijaya menelepon.', 'conv-name', ['Hendra Wijaya']);

        expect($labeled)->not->toContain('Budi Santoso')
            ->and($labeled)->toContain('Nama:')
            ->and($labeled)->toMatch('/\[NAME_[a-f0-9]{10}\]/')
            ->and($explicit)->not->toContain('Hendra Wijaya')
            ->and($explicit)->toMatch('/\[NAME_[a-f0-9]{10}\]/');
    });

    it('mendeteksi PII dan memproses payload array secara rekursif', function () {
        $pseudonymizer = new PiiPseudonymizer;

        expect($pseudonymizer->containsPii('Tidak ada data pribadi di sini.'))->toBeFalse()
            ->and($pseudonymizer->containsPii('Email saya budi@example.com'))->toBeTrue();

        $masked = $pseudonymizer->pseudonymizeArray([
            'body' => 'Telepon 081234567890',
            'nested' => ['email' => 'siti@example.com', 'count' => 2],
        ], 'conv-array');

        expect($masked['body'])->not->toContain('081234567890')
            ->and($masked['nested']['email'])->not->toContain('siti@example.com')
            ->and($masked['nested']['count'])->toBe(2);
    });
});
