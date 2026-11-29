<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, mixed>
 */
function issue669RemainingLocaleJson(string $file): array
{
    return json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);
}

function issue669RemainingLookup(array $locale, string $dottedKey): ?string
{
    $node = $locale;

    foreach (explode('.', $dottedKey) as $segment) {
        if (! is_array($node) || ! array_key_exists($segment, $node)) {
            return null;
        }

        $node = $node[$segment];
    }

    return is_string($node) ? $node : null;
}

test('trial balance detailed column keys exist in both locales', function () {
    $en = issue669RemainingLocaleJson('en.json')['column'];
    $id = issue669RemainingLocaleJson('id.json')['column'];

    $keys = [
        'account_code', 'account_name', 'type', 'opening_balance', 'debit',
        'credit', 'closing_balance', 'debit_balance', 'credit_balance',
    ];

    foreach ($keys as $key) {
        expect($en)->toHaveKey($key)
            ->and($id)->toHaveKey($key)
            ->and(trim($id[$key]))->not->toBe('', "id.column.{$key} is empty");
    }
});

test('trial balance detailed english headers keep their original labels', function () {
    $en = issue669RemainingLocaleJson('en.json')['column'];

    expect($en['account_code'])->toBe('Account Code')
        ->and($en['account_name'])->toBe('Account Name')
        ->and($en['type'])->toBe('Type')
        ->and($en['opening_balance'])->toBe('Opening Balance')
        ->and($en['debit'])->toBe('Debit')
        ->and($en['credit'])->toBe('Credit')
        ->and($en['closing_balance'])->toBe('Closing Balance')
        ->and($en['debit_balance'])->toBe('Debit Balance')
        ->and($en['credit_balance'])->toBe('Credit Balance');
});

test('trial balance detailed indonesian headers are translated', function () {
    $id = issue669RemainingLocaleJson('id.json')['column'];

    expect($id['account_code'])->toBe('Kode Akun')
        ->and($id['account_name'])->toBe('Nama Akun')
        ->and($id['type'])->toBe('Jenis')
        ->and($id['opening_balance'])->toBe('Saldo Awal')
        ->and($id['closing_balance'])->toBe('Saldo Akhir')
        ->and($id['debit_balance'])->toBe('Saldo Debit')
        ->and($id['credit_balance'])->toBe('Saldo Kredit');
});

test('account type filter labels are translated for the detailed trial balance', function () {
    $en = issue669RemainingLocaleJson('en.json')['filter'];
    $id = issue669RemainingLocaleJson('id.json')['filter'];

    expect($id['account_type_asset'])->toBe('Aset')
        ->and($id['account_type_liability'])->toBe('Liabilitas')
        ->and($id['account_type_equity'])->toBe('Ekuitas')
        ->and($id['account_type_revenue'])->toBe('Pendapatan')
        ->and($id['account_type_expense'])->toBe('Beban');

    foreach (['asset', 'liability', 'equity', 'revenue', 'expense'] as $type) {
        expect($en)->toHaveKey("account_type_{$type}")
            ->and($id)->toHaveKey("account_type_{$type}");
    }
});

test('status badge labels for customer statement and products are translated', function () {
    $en = issue669RemainingLocaleJson('en.json')['status'];
    $id = issue669RemainingLocaleJson('id.json')['status'];

    expect($en['partially_paid'])->toBe('Partially Paid')
        ->and($en['overdue'])->toBe('Overdue')
        ->and($en['active'])->toBe('Active')
        ->and($id['partially_paid'])->toBe('Dibayar Sebagian')
        ->and($id['overdue'])->toBe('Jatuh Tempo')
        ->and($id['active'])->toBe('Aktif');
});

test('report configuration list column keys exist in both locales', function () {
    $en = issue669RemainingLocaleJson('en.json')['column'];
    $id = issue669RemainingLocaleJson('id.json')['column'];

    expect($en)->toHaveKey('report_type')
        ->and($en)->toHaveKey('sections')
        ->and($id)->toHaveKey('report_type')
        ->and($id)->toHaveKey('sections')
        ->and($en['report_type'])->toBe('Report Type')
        ->and($en['sections'])->toBe('Sections')
        ->and($id['report_type'])->toBe('Jenis Laporan')
        ->and($id['sections'])->toBe('Bagian');
});

test('report configuration section type options are translated', function () {
    $en = issue669RemainingLocaleJson('en.json')['form_fields']['report_configurations'];
    $id = issue669RemainingLocaleJson('id.json')['form_fields']['report_configurations'];

    expect($en['section_type_header'])->toBe('Header')
        ->and($en['section_type_subtotal'])->toBe('Subtotal')
        ->and($id['section_type_header'])->toBe('Judul')
        ->and($id['section_type_subtotal'])->toBe('Subtotal');
});
