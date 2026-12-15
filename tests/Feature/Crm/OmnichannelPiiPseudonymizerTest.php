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

    it('menggunakan scope default dari constructor string dan alias redaksi', function () {
        $pseudonymizer = new PiiPseudonymizer('conv-default');
        $explicit = new PiiPseudonymizer([], 'conv-default');
        $text = 'Email budi@example.com';

        $masked = $pseudonymizer->pseudonymize($text);

        expect($masked)->toBe($explicit->pseudonymize($text, 'conv-default'))
            ->and($pseudonymizer->redact($text))->toBe($masked)
            ->and($pseudonymizer->mask($text))->toBe($masked)
            ->and($pseudonymizer->sanitize($text))->toBe($masked)
            ->and($pseudonymizer->maskArray(['body' => $text]))->toBe(['body' => $masked]);
    });

    it('menangani teks kosong, nama pendek, dan restore tanpa token', function () {
        $pseudonymizer = new PiiPseudonymizer;

        expect($pseudonymizer->pseudonymize(''))->toBe('')
            ->and($pseudonymizer->containsPii(''))->toBeFalse()
            ->and($pseudonymizer->restore('Teks tanpa token'))->toBe('Teks tanpa token');

        $masked = $pseudonymizer->pseudonymize('A dan Budi hadir.', 'conv-short', ['A', '  ', 'Budi']);

        expect($masked)->not->toContain('Budi')
            ->and($masked)->toContain('A dan')
            ->and($masked)->toMatch('/\[NAME_[a-f0-9]{10}\]/');

        $withToken = $pseudonymizer->pseudonymize('budi@example.com', 'conv-short');
        expect($pseudonymizer->restore($withToken . ' [EMAIL_aaaaaaaaaa]'))
            ->toBe('budi@example.com [EMAIL_aaaaaaaaaa]');
    });

    it('mengenali seluruh pola PII termasuk NPWP 15 digit, telepon rumah, dan label nama', function () {
        $pseudonymizer = new PiiPseudonymizer;

        $npwp15 = $pseudonymizer->pseudonymize('NPWP 123456789012345', 'conv-pattern');
        $parenthesized = $pseudonymizer->pseudonymize('Telepon (021) 555-1234', 'conv-pattern');
        $landline = $pseudonymizer->pseudonymize('Telepon 021-555-1234', 'conv-pattern');
        $international = $pseudonymizer->pseudonymize('Nomor +1 415 555 2671', 'conv-pattern');
        $labeledId = $pseudonymizer->pseudonymize('Nama saya Budi Santoso', 'conv-pattern');
        $labeledEn = $pseudonymizer->pseudonymize('my name is Siti Rahayu', 'conv-pattern');
        $multiNames = $pseudonymizer->pseudonymize(
            'Budi Santoso dan Budi hadir',
            'conv-pattern',
            ['Budi', 'Budi Santoso'],
        );

        expect($npwp15)->not->toContain('123456789012345')
            ->and($npwp15)->toMatch('/\[NPWP_[a-f0-9]{10}\]/')
            ->and($parenthesized)->not->toContain('(021) 555-1234')
            ->and($parenthesized)->toMatch('/\[PHONE_[a-f0-9]{10}\]/')
            ->and($landline)->not->toContain('021-555-1234')
            ->and($landline)->toMatch('/\[PHONE_[a-f0-9]{10}\]/')
            ->and($international)->not->toContain('+1 415 555 2671')
            ->and($international)->toMatch('/\[PHONE_[a-f0-9]{10}\]/')
            ->and($labeledId)->not->toContain('Budi Santoso')
            ->and($labeledId)->toContain('Nama saya')
            ->and($labeledId)->toMatch('/\[NAME_[a-f0-9]{10}\]/')
            ->and($labeledEn)->not->toContain('Siti Rahayu')
            ->and($labeledEn)->toContain('my name is')
            ->and($labeledEn)->toMatch('/\[NAME_[a-f0-9]{10}\]/')
            ->and($multiNames)->not->toContain('Budi')
            ->and($multiNames)->toMatch('/\[NAME_[a-f0-9]{10}\]/');
    });
});
