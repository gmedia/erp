<?php

use App\Services\Assistant\Knowledge\GuideParser;
use App\Services\Assistant\Knowledge\KnowledgeHit;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

uses()->group('assistant');

/**
 * Korpus sementara terisolasi: tiap tes membuat folder unik dan membersihkannya sendiri.
 *
 * @param  array<string, string>  $files  nama berkas => isi
 */
function assistantTempCorpus(array $files): string
{
    $dir = sys_get_temp_dir() . '/assistant-kb-' . bin2hex(random_bytes(6));
    File::makeDirectory($dir, 0755, true);

    foreach ($files as $name => $body) {
        File::put($dir . '/' . $name, $body);
    }

    return $dir;
}

beforeEach(function () {
    Cache::flush();
});

it('mem-parse korpus panduan nyata menjadi chunk dengan slug dan anchor yang konsisten', function () {
    $chunks = app(GuideParser::class)->parseCorpus();

    expect($chunks)->not->toBeEmpty();

    $chunk = collect($chunks)->first(
        fn ($c) => $c->slug === 'accounts-payable' && $c->anchor === 'tagihan-pemasok',
    );

    expect($chunk)->not->toBeNull()
        ->and($chunk->heading)->toBe('1. Tagihan Pemasok')
        ->and($chunk->source)->toBe('user-guide-accounts-payable.md')
        ->and($chunk->locale)->toBe('id');

    foreach ($chunks as $item) {
        expect($item->anchor === null || preg_match('/^[a-z0-9\-]+$/', $item->anchor) === 1)->toBeTrue();
        expect($item->hash)->toMatch('/^[a-f0-9]{64}$/');
    }
});

it('membangun indeks dari korpus nyata dan melaporkan jumlah file serta chunk', function () {
    $parser = app(GuideParser::class);
    $result = app(KnowledgeSearch::class)->rebuildIndex();

    expect($result['file_count'])->toBe(count($parser->guideFiles()))
        ->and($result['chunk_count'])->toBeGreaterThan($result['file_count'])
        ->and($result['hash'])->toBe($parser->corpusHash());
});

it('menemukan panduan yang relevan untuk singkatan PO, AR, dan AP', function (string $query, string $slug) {
    $hits = app(KnowledgeSearch::class)->search($query, 5);

    expect(collect($hits)->pluck('slug'))->toContain($slug);
})->with([
    ['PO', 'purchase-orders'],
    ['AR', 'accounts-receivable'],
    ['AP', 'accounts-payable'],
]);

it('menemukan panduan peminjaman kendaraan lewat sinonim pinjam mobil', function () {
    $hits = app(KnowledgeSearch::class)->search('pinjam mobil', 5);

    expect($hits)->not->toBeEmpty()
        ->and($hits[0]->slug)->toBe('vehicle-loans');
});

it('menempatkan kecocokan di heading di atas kecocokan yang hanya ada di isi', function () {
    $dir = assistantTempCorpus([
        'user-guide-alpha.md' => "# Panduan Alpha\n\n## Ringkasan\n\nTeks umum tanpa kata kunci istimewa di sini.\n",
        'user-guide-beta.md' => "# Panduan Beta\n\n## Pengaturan Lain\n\nLaporan kas laporan kas laporan kas berulang di isi.\n",
        'user-guide-gamma.md' => "# Panduan Gamma\n\n## Laporan Kas\n\nIsi biasa saja.\n",
    ]);

    try {
        $hits = app(KnowledgeSearch::class)->search('laporan kas', 3, $dir);

        expect($hits[0]->slug)->toBe('gamma')
            ->and($hits[0]->heading)->toBe('Laporan Kas')
            ->and($hits[0]->score)->toBeGreaterThan($hits[1]->score);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('menghasilkan URL relatif aman dan snippet maksimal 200 karakter', function () {
    $hits = app(KnowledgeSearch::class)->search('persetujuan approval faktur tagihan', 5);

    expect($hits)->not->toBeEmpty();

    foreach ($hits as $hit) {
        expect($hit)->toBeInstanceOf(KnowledgeHit::class)
            ->and($hit->url)->toMatch('/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/')
            ->and($hit->url)->toStartWith('/user-guide?slug=')
            ->and(mb_strlen($hit->snippet))->toBeLessThanOrEqual(200);
    }
});

it('mempertahankan tanda hubung di path URL dan kode saat markup markdown dibersihkan dari snippet', function () {
    $dir = assistantTempCorpus([
        'user-guide-vl.md' => "# Peminjaman\n\n## Pengajuan Pinjaman\n\n"
            . "Buka **/vehicle-loans/request** lalu catat kode `VL-2026-0001` pada formulir.\n\n"
            . "- item satu\n- item dua\n\n---\n\nSelesai.\n",
    ]);

    try {
        $hits = app(KnowledgeSearch::class)->search('pengajuan pinjaman', 5, $dir);
        $hit = collect($hits)->firstWhere('heading', 'Pengajuan Pinjaman');

        expect($hit)->not->toBeNull()
            ->and($hit->snippet)->toContain('/vehicle-loans/request')
            ->and($hit->snippet)->toContain('VL-2026-0001')
            ->and($hit->snippet)->toContain('item satu')
            ->and($hit->snippet)->not->toContain('**')
            ->and($hit->snippet)->not->toContain('`')
            ->and($hit->snippet)->not->toContain('- ')
            ->and($hit->snippet)->not->toContain('---');
    } finally {
        File::deleteDirectory($dir);
    }
});

it('mengembalikan hasil kosong untuk kueri tanpa token bermakna', function () {
    expect(app(KnowledgeSearch::class)->search('yang dan di', 5))->toBe([]);
});

it('memakai cache saat hash tidak berubah dan membangun ulang saat isi berkas berubah', function () {
    $dir = assistantTempCorpus([
        'user-guide-demo.md' => "# Demo\n\n## Bagian Satu\n\nKata awal sebelum perubahan.\n",
    ]);

    try {
        $search = app(KnowledgeSearch::class);

        $first = $search->rebuildIndex($dir);

        expect(Cache::has(KnowledgeSearch::CACHE_PREFIX . $first['hash']))->toBeTrue()
            ->and($search->search('awal', 5, $dir))->toHaveCount(1);

        File::put($dir . '/user-guide-demo.md', "# Demo\n\n## Bagian Satu\n\nKata baru setelah perubahan.\n");

        $second = $search->rebuildIndex($dir);

        expect($second['hash'])->not->toBe($first['hash'])
            ->and(Cache::has(KnowledgeSearch::CACHE_PREFIX . $second['hash']))->toBeTrue()
            ->and($search->search('perubahan', 5, $dir))->toHaveCount(1)
            ->and($search->search('awal', 5, $dir))->toBe([]);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('menjalankan assistant:index-guides dengan sukses dan idempoten', function () {
    expect(Artisan::call('assistant:index-guides'))->toBe(0);
    expect(Artisan::call('assistant:index-guides'))->toBe(0);

    $hash = app(GuideParser::class)->corpusHash();

    expect(Cache::has(KnowledgeSearch::CACHE_PREFIX . $hash))->toBeTrue();
});
