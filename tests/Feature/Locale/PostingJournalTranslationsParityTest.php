<?php

use Illuminate\Support\Facades\File;

uses()->group('locale');

/**
 * @return array<string, mixed>
 */
function postingJournalTranslations(string $file): array
{
    $decoded = json_decode(File::get(lang_path($file)), true, 512, JSON_THROW_ON_ERROR);

    return $decoded['postingJournals'] ?? [];
}

/**
 * @param  array<string, mixed>  $translations
 * @return array<int, string>
 */
function postingJournalTranslationKeys(array $translations, string $prefix = ''): array
{
    $keys = [];

    foreach ($translations as $key => $value) {
        $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";

        if (is_array($value)) {
            $keys = array_merge($keys, postingJournalTranslationKeys($value, $path));

            continue;
        }

        $keys[] = $path;
    }

    return $keys;
}

test('posting journal translation keys exist in both english and indonesian locales', function () {
    $en = postingJournalTranslations('en.json');
    $id = postingJournalTranslations('id.json');

    expect($en)->not->toBeEmpty();
    expect(postingJournalTranslationKeys($en))->toEqualCanonicalizing(
        postingJournalTranslationKeys($id),
    );
});

test('english posting journal translations keep the original labels', function () {
    $en = postingJournalTranslations('en.json');

    expect($en['clear'])->toBe('Clear')
        ->and($en['postSelected'])->toBe('Post Selected ({count})')
        ->and($en['posting'])->toBe('Posting...')
        ->and($en['loading'])->toBe('Loading journals...')
        ->and($en['linesCount'])->toBe('{count} line(s)')
        ->and($en['selectionActive'])->toBe('Selection active')
        ->and($en['selectionDescription'])->toBe('{count} draft journal(s) selected in this page.')
        ->and($en['emptyTitle'])->toBe('No draft journals found')
        ->and($en['summary'])->toBe([
            'draftJournals' => 'Draft journals',
            'showing' => 'Showing',
            'pageTotals' => 'Page totals',
            'selected' => 'Selected',
            'selectedTotals' => 'Selected totals',
        ]);
});

test('indonesian posting journal translations use the agreed labels', function () {
    $id = postingJournalTranslations('id.json');

    expect($id['clear'])->toBe('Bersihkan')
        ->and($id['postSelected'])->toBe('Posting Terpilih ({count})')
        ->and($id['posting'])->toBe('Memposting...')
        ->and($id['loading'])->toBe('Memuat jurnal...')
        ->and($id['linesCount'])->toBe('{count} baris')
        ->and($id['selectionActive'])->toBe('Pilihan aktif')
        ->and($id['selectionDescription'])->toBe('{count} draf jurnal dipilih di halaman ini.')
        ->and($id['emptyTitle'])->toBe('Tidak ada draf jurnal')
        ->and($id['summary'])->toBe([
            'draftJournals' => 'Draf jurnal',
            'showing' => 'Menampilkan',
            'pageTotals' => 'Total halaman',
            'selected' => 'Dipilih',
            'selectedTotals' => 'Total dipilih',
        ]);
});

test('posting journal count placeholders match across locales', function () {
    foreach (['en.json', 'id.json'] as $file) {
        $translations = postingJournalTranslations($file);

        expect($translations['postSelected'])->toContain('{count}')
            ->and($translations['linesCount'])->toContain('{count}')
            ->and($translations['selectionDescription'])->toContain('{count}');
    }
});
