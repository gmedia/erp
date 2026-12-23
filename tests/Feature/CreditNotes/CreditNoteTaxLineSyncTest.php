<?php

use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('credit-notes');

/*
 * Regresi #1997: PUT dengan `items` membuat ulang baris nota kredit. Baris pajak harus ikut menunjuk baris yang baru;
 * bila tidak, retur dibukukan termasuk PPN lalu PPN ditambahkan lagi (piutang dikredit Rp488.000 untuk nota kredit
 * Rp444.000).
 *
 * #2005: nota kredit dari retur penjualan mengikuti returnya. Hanya catatan dan teks baris yang bisa diubah.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 09:00:00');

    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $account = fn (string $code, string $type, string $normalBalance): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
    ]);

    $account('11200', 'asset', 'debit');
    $this->revenue = $account('41000', 'revenue', 'credit');
    $this->branch = Branch::factory()->create();
    $this->customer = Customer::factory()->active()->create(['branch_id' => $this->branch->id]);
    $this->taxGroup = TaxGroup::factory()->create(['is_active' => true]);
    $this->vatRule = TaxRule::factory()->create([
        'tax_group_id' => $this->taxGroup->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'account_id' => $account('21300', 'liability', 'credit')->id,
        'effective_from' => '2025-01-01',
    ]);

    // Faktur asal: 10 unit x Rp100.000 + PPN 11%, sudah terkirim dan belum dibayar.
    $this->invoice = CustomerInvoice::factory()->create([
        'customer_id' => $this->customer->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'invoice_date' => '2026-03-10',
        'currency' => 'IDR',
        'status' => 'sent',
        'subtotal' => 1000000,
        'discount_amount' => 0,
        'tax_amount' => 110000,
        'grand_total' => 1110000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 1110000,
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, ['credit_note', 'credit_note.edit']));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Nota kredit 4 unit x harga satuan + PPN 11% seperti hasil konfirmasi retur penjualan (ConfirmSalesReturnAction):
 * `line_total` baris masih bersih, PPN ada di `tax_document_lines`.
 */
function creditTaxSyncNote(
    CustomerInvoice $invoice,
    Account $revenue,
    TaxGroup $taxGroup,
    string $status = 'confirmed',
    int $unitPrice = 100000,
): CreditNote {
    $creditNote = CreditNote::factory()->create([
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'branch_id' => $invoice->branch_id,
        'fiscal_year_id' => $invoice->fiscal_year_id,
        'credit_note_date' => '2026-03-14',
        'reason' => 'return',
        'status' => $status,
        'exchange_rate' => $invoice->exchange_rate ?? 1,
        'subtotal' => 4 * $unitPrice,
        'tax_amount' => 0,
        'grand_total' => 4 * $unitPrice,
        'confirmed_by' => null,
        'confirmed_at' => null,
    ]);
    $creditNote->items()->create([
        'product_id' => Product::factory()->finishedGood()->create(['branch_id' => $invoice->branch_id])->id,
        'account_id' => $revenue->id,
        'description' => 'Retur kabel jaringan',
        'quantity' => 4,
        'unit_price' => $unitPrice,
        'tax_percent' => 11,
        'line_total' => 4 * $unitPrice,
    ]);
    app(SyncDocumentTaxLinesAction::class)->execute($creditNote, $taxGroup->id);

    return $creditNote->refresh();
}

/**
 * Nota kredit dari retur penjualan: 4 unit x harga satuan + PPN 11%, ditambah satu baris tanpa pajak senilai setengah
 * harga satuan. Dengan harga Rp100.000 totalnya Rp450.000 + PPN Rp44.000 = Rp494.000.
 */
function creditTaxSyncReturnNote(
    CustomerInvoice $invoice,
    Account $revenue,
    TaxGroup $taxGroup,
    int $unitPrice = 100000,
): CreditNote {
    $creditNote = creditTaxSyncNote($invoice, $revenue, $taxGroup, unitPrice: $unitPrice);
    $creditNote->items()->create([
        'account_id' => $revenue->id,
        'description' => 'Retur konektor',
        'quantity' => 1,
        'unit_price' => $unitPrice / 2,
        'tax_percent' => 0,
        'line_total' => $unitPrice / 2,
    ]);
    app(SyncDocumentTaxLinesAction::class)->execute($creditNote, $taxGroup->id);

    $salesReturn = SalesReturn::factory()->confirmed()->create([
        'branch_id' => $invoice->branch_id,
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'fiscal_year_id' => $invoice->fiscal_year_id,
        'credit_note_id' => $creditNote->id,
    ]);
    $creditNote->update([
        'credit_note_number' => 'CN-2026-000041',
        'sales_return_id' => $salesReturn->id,
        'subtotal' => $unitPrice * 4.5,
    ]);

    return $creditNote->refresh();
}

/**
 * Seluruh isi nota kredit yang tersimpan, untuk memastikan penolakan tidak mengubah apa pun.
 *
 * @return array<string, mixed>
 */
function creditTaxSyncSnapshot(CreditNote $creditNote): array
{
    return $creditNote->fresh(['items', 'taxDocumentLines'])->toArray();
}

/**
 * Payload yang dikirim form edit nota kredit: seluruh header dan seluruh baris hasil GET detail.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function creditTaxSyncFormPayload(CreditNote $creditNote, array $overrides = []): array
{
    $data = getJson("/api/credit-notes/{$creditNote->ulid}")->assertOk()->json('data');

    return [
        ...Arr::only($data, ['credit_note_date', 'reason', 'status', 'notes']),
        'customer_id' => $data['customer']['id'],
        'customer_invoice_id' => $data['customer_invoice']['id'],
        'branch_id' => $data['branch']['id'],
        'fiscal_year_id' => $data['fiscal_year']['id'],
        'items' => array_map(fn (array $item): array => Arr::only($item, [
            'product_id', 'account_id', 'description', 'quantity', 'unit_price', 'tax_percent', 'notes',
        ]), $data['items']),
        ...$overrides,
    ];
}

/**
 * Keadaan setelah nota kredit disunting di versi lama: baris dibuat ulang, baris pajak tertinggal.
 */
function creditTaxSyncOrphanTaxLines(CreditNote $creditNote): void
{
    $line = $creditNote->items()->sole();
    $recreated = $line->replicate()->fill(['line_total' => 444000]);
    $line->delete();
    $recreated->save();

    expect($creditNote->taxDocumentLines()->sole()->taxable_item_id)->not->toBe($recreated->id);
}

/**
 * Saldo jurnal nota kredit per kode akun (debit dikurangi kredit).
 *
 * @return array<int|string, string>
 */
function creditTaxSyncJournalBalances(CreditNote $creditNote): array
{
    expect($creditNote->journalEntry)->not->toBeNull();

    return $creditNote->journalEntry->lines()->with('account')->get()
        ->groupBy(fn (JournalEntryLine $line): string => $line->account->code)
        ->map(fn (Collection $lines): string => $lines->reduce(
            fn (string $total, JournalEntryLine $line): string => bcadd(
                $total,
                bcsub((string) $line->debit, (string) $line->credit, 2),
                2,
            ),
            '0',
        ))
        ->all();
}

/**
 * Setiap baris kena pajak punya tepat satu baris PPN, dan tidak ada baris pajak yang menunjuk baris yang sudah dihapus.
 */
function expectCreditTaxSyncLinked(CreditNote $creditNote): void
{
    $taxableItemIds = $creditNote->items()->where('tax_percent', '>', 0)->orderBy('id')->pluck('id')->all();

    expect($creditNote->taxDocumentLines()->orderBy('taxable_item_id')->pluck('taxable_item_id')->all())
        ->toBe($taxableItemIds);
}

test('menerapkan nota kredit kena pajak dari form edit mengkredit piutang Rp444.000, bukan Rp488.000', function (string $status) {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup, $status);
    expectCreditTaxSyncLinked($creditNote);

    putJson("/api/credit-notes/{$creditNote->ulid}", creditTaxSyncFormPayload($creditNote, ['status' => 'applied']))
        ->assertOk()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.grand_total', '444000.00');

    $creditNote->refresh();
    $this->invoice->refresh();
    $taxLine = $creditNote->taxDocumentLines()->sole();

    expect(creditTaxSyncJournalBalances($creditNote))->toEqual([
        '11200' => '-444000.00',
        '41000' => '400000.00',
        '21300' => '44000.00',
    ])
        ->and($taxLine->taxable_item_id)->toBe($creditNote->items()->sole()->id)
        ->and($taxLine->base_amount)->toBe('400000.00')
        ->and($taxLine->tax_amount)->toBe('44000.00')
        ->and((string) $creditNote->subtotal)->toBe('400000.00')
        ->and((string) $creditNote->tax_amount)->toBe('44000.00')
        ->and((string) $creditNote->grand_total)->toBe('444000.00')
        ->and((string) $this->invoice->credit_note_amount)->toBe('444000.00')
        ->and((string) $this->invoice->amount_due)->toBe('666000.00');
})->with(['draft', 'confirmed']);

test('nota kredit yang disunting dulu lalu diterapkan memakai pajak dari baris terbaru', function () {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote);
    $payload['items'][0]['quantity'] = 2;
    $payload['items'][] = [
        'account_id' => $this->revenue->id,
        'description' => 'Ongkos kirim',
        'quantity' => 1,
        'unit_price' => 50000,
        'tax_percent' => 0,
    ];

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)->assertOk();
    expectCreditTaxSyncLinked($creditNote);

    putJson("/api/credit-notes/{$creditNote->ulid}", ['status' => 'applied'])->assertOk();
    $creditNote->refresh();

    expect(creditTaxSyncJournalBalances($creditNote))->toEqual([
        '11200' => '-272000.00',
        '41000' => '250000.00',
        '21300' => '22000.00',
    ])
        ->and((string) $creditNote->subtotal)->toBe('250000.00')
        ->and((string) $creditNote->tax_amount)->toBe('22000.00')
        ->and((string) $creditNote->grand_total)->toBe('272000.00')
        ->and((string) $this->invoice->refresh()->amount_due)->toBe('838000.00');
});

test('menghapus PPN dari semua baris menghapus baris pajak dan piutang dikredit Rp400.000', function () {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote, ['status' => 'applied']);
    $payload['items'][0]['tax_percent'] = 0;

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)->assertOk();
    $creditNote->refresh();

    expect($creditNote->taxDocumentLines()->count())->toBe(0)
        ->and(creditTaxSyncJournalBalances($creditNote))->toEqual(['11200' => '-400000.00', '41000' => '400000.00'])
        ->and((string) $creditNote->grand_total)->toBe('400000.00')
        ->and((string) $this->invoice->refresh()->amount_due)->toBe('710000.00');
});

test('PPN nota kredit retur tidak bisa dihapus dari form dan tetap dibukukan ke akun PPN', function () {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote);

    putJson("/api/credit-notes/{$creditNote->ulid}", array_replace_recursive($payload, ['items' => [['tax_percent' => 0]]]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'credit_note.return_values_locked');

    putJson("/api/credit-notes/{$creditNote->ulid}", [...$payload, 'status' => 'applied'])->assertOk();
    $creditNote->refresh();
    expectCreditTaxSyncLinked($creditNote);

    expect(creditTaxSyncJournalBalances($creditNote))->toEqual([
        '11200' => '-494000.00',
        '41000' => '450000.00',
        '21300' => '44000.00',
    ]);
});

test('menerapkan tanpa mengirim baris mengurangi sisa tagihan faktur sebesar total termasuk PPN', function (bool $orphaned, string $method, string $suffix, array $payload) {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);

    if ($orphaned) {
        creditTaxSyncOrphanTaxLines($creditNote);
    }

    $send = $method === 'PUT' ? putJson(...) : postJson(...);
    $send("/api/credit-notes/{$creditNote->ulid}{$suffix}", $payload)
        ->assertOk()
        ->assertJsonPath('data.status', 'applied');

    $creditNote->refresh();
    $this->invoice->refresh();
    expectCreditTaxSyncLinked($creditNote);

    expect(creditTaxSyncJournalBalances($creditNote))->toEqual([
        '11200' => '-444000.00',
        '41000' => '400000.00',
        '21300' => '44000.00',
    ])
        ->and((string) $this->invoice->credit_note_amount)->toBe('444000.00')
        ->and((string) $this->invoice->amount_due)->toBe('666000.00');
})->with([
    'baris pajak utuh' => [false],
    'baris pajak yatim dari versi lama' => [true],
])->with([
    'PUT status saja' => ['PUT', '', ['status' => 'applied']],
    'POST apply' => ['POST', '/apply', []],
]);

test('total baris dan header mengikuti aturan pajak, bukan tarif nominal di form', function (array $rule, array $expected) {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);
    $this->vatRule->update($rule);
    $payload = creditTaxSyncFormPayload($creditNote, ['status' => 'applied']);
    $payload['items'][0]['tax_percent'] = $rule['rate_percent'];

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)->assertOk();
    $creditNote->refresh();

    expect((string) $creditNote->items()->sole()->line_total)->toBe($expected['total'])
        ->and((string) $creditNote->subtotal)->toBe($expected['subtotal'])
        ->and((string) $creditNote->tax_amount)->toBe($expected['tax'])
        ->and((string) $creditNote->grand_total)->toBe($expected['total'])
        ->and((string) $creditNote->base_grand_total)->toBe($expected['total'])
        ->and(creditTaxSyncJournalBalances($creditNote))->toEqual([
            '11200' => bcmul($expected['total'], '-1', 2),
            '41000' => $expected['subtotal'],
            '21300' => $expected['tax'],
        ]);
})->with([
    'DPP nilai lain 11/12 x 12%' => [
        ['rate_percent' => 12, 'dpp_multiplier' => 0.91666667],
        ['subtotal' => '400000.00', 'tax' => '44000.00', 'total' => '444000.00'],
    ],
    'harga termasuk PPN 11%' => [
        ['rate_percent' => 11, 'is_inclusive' => true],
        ['subtotal' => '360360.36', 'tax' => '39639.64', 'total' => '400000.00'],
    ],
]);

test('nota kredit atas faktur valas dijurnal dengan kurs komersialnya', function () {
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $this->invoice->update(['currency' => 'USD', 'exchange_rate' => '15500.000000']);
    $creditNote = creditTaxSyncNote($this->invoice->refresh(), $this->revenue, $this->taxGroup, unitPrice: 100);
    $creditNote->taxDocumentLines()->update(['tax_exchange_rate' => '15800.000000']);
    $payload = creditTaxSyncFormPayload($creditNote, ['status' => 'applied']);
    $payload['items'][0]['quantity'] = 2;

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)->assertOk();
    $creditNote->refresh();
    $taxLine = $creditNote->taxDocumentLines()->sole();

    expect((string) $creditNote->grand_total)->toBe('222.00')
        ->and((string) $creditNote->base_grand_total)->toBe('3441000.00')
        ->and($taxLine->tax_amount)->toBe('22.00')
        ->and($taxLine->tax_exchange_rate)->toBe('15800.000000')
        ->and($taxLine->tax_amount_idr)->toBe('347600.00')
        ->and(creditTaxSyncJournalBalances($creditNote))->toEqual([
            '11200' => '-3441000.00',
            '41000' => '3100000.00',
            '21300' => '341000.00',
        ]);
});

test('menyimpan ulang nota kredit yang sudah diterapkan tidak mengganti baris, pajak, maupun nilainya', function () {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);
    postJson("/api/credit-notes/{$creditNote->ulid}/apply")->assertOk();
    $creditNote->refresh();
    $itemId = $creditNote->items()->sole()->id;
    $taxLines = $creditNote->taxDocumentLines()->get()->toArray();
    $journalId = $creditNote->journal_entry_id;

    // Aturan pajak yang berubah belakangan tidak boleh menyentuh nota kredit yang sudah dijurnal.
    $this->vatRule->update(['rate_percent' => 12]);
    $payload = creditTaxSyncFormPayload($creditNote, ['notes' => 'Barang diterima gudang pusat']);
    $payload['items'][0]['description'] = 'Retur kabel jaringan Cat6';
    $payload['items'][0]['notes'] = 'Kemasan rusak';

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.items.0.description', 'Retur kabel jaringan Cat6')
        ->assertJsonPath('data.items.0.notes', 'Kemasan rusak');

    $creditNote->refresh();
    $this->invoice->refresh();

    expect($creditNote->items()->sole()->id)->toBe($itemId)
        ->and($creditNote->taxDocumentLines()->get()->toArray())->toBe($taxLines)
        ->and($creditNote->notes)->toBe('Barang diterima gudang pusat')
        ->and((string) $creditNote->grand_total)->toBe('444000.00')
        ->and($creditNote->journal_entry_id)->toBe($journalId)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and((string) $this->invoice->credit_note_amount)->toBe('444000.00')
        ->and((string) $this->invoice->amount_due)->toBe('666000.00');
});

test('baris kena pajak ditolak 422 bila grup pajaknya tidak punya aturan yang berlaku', function () {
    $creditNote = creditTaxSyncNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote, ['status' => 'applied']);
    $this->vatRule->update(['effective_to' => '2026-02-28']);

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('credit_notes.tax_rule_not_effective', ['date' => '2026-03-14'])]);

    $creditNote->refresh();
    expectCreditTaxSyncLinked($creditNote);

    expect($creditNote->status)->toBe('confirmed')
        ->and($creditNote->journal_entry_id)->toBeNull()
        ->and((string) $creditNote->grand_total)->toBe('444000.00')
        ->and((string) $this->invoice->refresh()->amount_due)->toBe('1110000.00');
});

test('nota kredit retur menolak perubahan nilai, baris, dan header tanpa menyimpan apa pun', function (Closure $change) {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote, ['notes' => 'Catatan yang tidak boleh ikut tersimpan']);
    $before = creditTaxSyncSnapshot($creditNote);

    putJson("/api/credit-notes/{$creditNote->ulid}", $change($payload))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'credit_note.return_values_locked')
        ->assertJsonPath('message', __('credit_notes.return_values_locked'));

    expect(creditTaxSyncSnapshot($creditNote))->toBe($before);
})->with([
    'kuantitas' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [['quantity' => 3]]])],
    'harga satuan' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [['unit_price' => 90000]]])],
    'persen pajak' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [1 => ['tax_percent' => 11]]])],
    'produk' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [['product_id' => null]]])],
    'baris ditambah' => [fn (array $payload): array => [...$payload, 'items' => [...$payload['items'], $payload['items'][1]]]],
    'baris dihapus' => [fn (array $payload): array => [...$payload, 'items' => [$payload['items'][0]]]],
    'subtotal' => [fn (array $payload): array => [...$payload, 'subtotal' => 1]],
    'nilai pajak' => [fn (array $payload): array => [...$payload, 'tax_amount' => 0]],
    'grand total' => [fn (array $payload): array => ['grand_total' => 1]],
    'tautan faktur' => [fn (array $payload): array => [...$payload, 'customer_invoice_id' => null]],
    'tanggal' => [fn (array $payload): array => [...$payload, 'credit_note_date' => '2026-03-15']],
    'alasan' => [fn (array $payload): array => [...$payload, 'reason' => 'discount']],
    'diterapkan sambil mengubah nilai' => [
        fn (array $payload): array => array_replace_recursive($payload, ['status' => 'applied', 'items' => [['quantity' => 1]]]),
    ],
]);

test('perubahan nilai dan baris yang sama tetap diterima untuk nota kredit manual', function (Closure $change, string $grandTotal) {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $creditNote->update(['sales_return_id' => null]);

    putJson("/api/credit-notes/{$creditNote->ulid}", $change(creditTaxSyncFormPayload($creditNote)))
        ->assertOk()
        ->assertJsonPath('data.sales_return_id', null)
        ->assertJsonPath('data.grand_total', $grandTotal);
})->with([
    'kuantitas' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [['quantity' => 3]]]), '383000.00'],
    'harga satuan' => [fn (array $payload): array => array_replace_recursive($payload, ['items' => [['unit_price' => 90000]]]), '449600.00'],
    'baris dihapus' => [fn (array $payload): array => [...$payload, 'items' => [$payload['items'][0]]], '444000.00'],
]);

test('catatan dan teks baris nota kredit retur bisa diubah dari form tanpa menghitung ulang nilainya', function () {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $before = creditTaxSyncSnapshot($creditNote);

    // Aturan pajak yang berubah setelah retur dikonfirmasi tidak boleh menggeser nilai nota kreditnya.
    $this->vatRule->update(['rate_percent' => 12]);
    $payload = creditTaxSyncFormPayload($creditNote, ['notes' => 'Barang diterima gudang pusat']);
    $payload['items'][0]['description'] = 'Retur kabel jaringan Cat6';
    $payload['items'][0]['notes'] = 'Kemasan rusak';

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.sales_return_id', $creditNote->sales_return_id)
        ->assertJsonPath('data.notes', 'Barang diterima gudang pusat')
        ->assertJsonPath('data.items.0.description', 'Retur kabel jaringan Cat6')
        ->assertJsonPath('data.items.0.notes', 'Kemasan rusak');

    $after = creditTaxSyncSnapshot($creditNote);

    expect(Arr::pluck($after['items'], 'id'))->toBe(Arr::pluck($before['items'], 'id'))
        ->and(Arr::pluck($after['items'], 'line_total'))->toBe(Arr::pluck($before['items'], 'line_total'))
        ->and($after['tax_document_lines'])->toBe($before['tax_document_lines'])
        ->and(Arr::only($after, ['subtotal', 'tax_amount', 'grand_total', 'status']))
        ->toBe(Arr::only($before, ['subtotal', 'tax_amount', 'grand_total', 'status']));
});

test('nota kredit retur tetap bisa diterapkan', function (string $method, string $suffix, array $payload) {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);

    $send = $method === 'PUT' ? putJson(...) : postJson(...);
    $send("/api/credit-notes/{$creditNote->ulid}{$suffix}", $payload)
        ->assertOk()
        ->assertJsonPath('data.status', 'applied');

    expect(creditTaxSyncJournalBalances($creditNote->refresh()))->toEqual([
        '11200' => '-494000.00',
        '41000' => '450000.00',
        '21300' => '44000.00',
    ])
        ->and((string) $this->invoice->refresh()->amount_due)->toBe('616000.00');
})->with([
    'PUT status dan catatan' => ['PUT', '', ['status' => 'applied', 'notes' => 'Diterapkan ke faktur asal']],
    'POST apply' => ['POST', '/apply', []],
]);

test('nota kredit retur tetap bisa dibatalkan', function () {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);

    putJson("/api/credit-notes/{$creditNote->ulid}", ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

test('retur yang belum difakturkan: faktur bisa ditautkan belakangan supaya nota kreditnya bisa diterapkan', function () {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $creditNote->update(['customer_invoice_id' => null]);

    putJson("/api/credit-notes/{$creditNote->ulid}", ['customer_invoice_id' => $this->invoice->id, 'status' => 'applied'])
        ->assertOk()
        ->assertJsonPath('data.customer_invoice.id', $this->invoice->id)
        ->assertJsonPath('data.status', 'applied');

    expect((string) $this->invoice->refresh()->amount_due)->toBe('616000.00');
});

test('nota kredit retur atas faktur valas mendapat kurs komersial saat disimpan dari form', function () {
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    ExchangeRate::factory()->create([
        'company_id' => $this->branch->company_id,
        'from_currency' => 'USD',
        'rate' => '15500.000000',
        'effective_from' => '2026-03-01',
    ]);
    $this->invoice->update(['currency' => 'USD', 'exchange_rate' => '15500.000000']);
    $creditNote = creditTaxSyncReturnNote($this->invoice->refresh(), $this->revenue, $this->taxGroup, unitPrice: 100);
    // Konfirmasi retur tidak mengisi kurs: kolomnya memakai nilai bawaan 1.
    $creditNote->update(['exchange_rate' => '1.000000', 'base_grand_total' => null]);

    putJson("/api/credit-notes/{$creditNote->ulid}", creditTaxSyncFormPayload($creditNote, ['status' => 'applied']))->assertOk();
    $creditNote->refresh();

    expect((string) $creditNote->exchange_rate)->toBe('15500.000000')
        ->and((string) $creditNote->grand_total)->toBe('494.00')
        ->and((string) $creditNote->base_grand_total)->toBe('7657000.00')
        ->and(creditTaxSyncJournalBalances($creditNote))->toEqual([
            '11200' => '-7657000.00',
            '41000' => '6975000.00',
            '21300' => '682000.00',
        ]);
});

test('nota kredit retur cabang lain dijawab 404, bukan pesan kunci', function () {
    $creditNote = creditTaxSyncReturnNote($this->invoice, $this->revenue, $this->taxGroup);
    $payload = creditTaxSyncFormPayload($creditNote);
    $payload['items'][0]['quantity'] = 1;
    $creditNote->update(['branch_id' => Branch::factory()->create()->id]);

    putJson("/api/credit-notes/{$creditNote->ulid}", $payload)->assertNotFound();
});
