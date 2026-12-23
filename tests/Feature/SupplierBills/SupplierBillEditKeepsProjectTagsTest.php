<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('supplier-bills');

/*
 * Regresi #2016: form edit tagihan membuang `project_id`/`project_task_id`, padahal item dibuat ulang saat disimpan.
 * Akibatnya draf kehilangan tag proyek, dan tagihan terposting yang bertag ditolak 422.
 *
 * Form dan dialog baris diuji di tests/frontend-unit/supplier-bill-form.test.mjs. Berkas ini menjaga sisi API:
 * bentuk detail yang dibaca form, dan payload form yang diterima PUT.
 */

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->account = Account::factory()->inActiveCoa()->create();
    $this->project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $this->task = ProjectTask::factory()->create(['project_id' => $this->project->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'supplier_bill', 'supplier_bill.create', 'supplier_bill.edit',
    ]));
});

/**
 * Draf dengan tiga baris: proyek + tugas, proyek saja, dan tanpa tag.
 */
function projectTagDraftBill(): SupplierBill
{
    $test = test();
    $line = fn (string $description, array $tags = []): array => [
        'account_id' => $test->account->id,
        'description' => $description,
        'quantity' => 4,
        'unit_price' => 100000,
        ...$tags,
    ];

    $id = postJson('/api/supplier-bills', [
        'supplier_id' => Supplier::factory()->create(['branch_id' => $test->branch->id])->id,
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'bill_date' => '2026-03-15',
        'due_date' => '2026-04-14',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [
            $line('Kabel jaringan Cat6', ['project_id' => $test->project->id, 'project_task_id' => $test->task->id]),
            $line('Sewa perancah', ['project_id' => $test->project->id]),
            $line('Alat tulis kantor'),
        ],
    ])->assertCreated()->json('data.id');

    return SupplierBill::query()->findOrFail($id);
}

/**
 * Payload yang dikirim form edit: id dari detail sebagai string (kosong bila tidak ada).
 *
 * @return array<string, mixed>
 */
function projectTagFormPayload(SupplierBill $bill): array
{
    $data = getJson("/api/supplier-bills/{$bill->ulid}")->assertOk()->json('data');

    return [
        ...Arr::only($data, ['bill_number', 'bill_date', 'due_date', 'currency', 'status']),
        'supplier_id' => (string) $data['supplier']['id'],
        'branch_id' => (string) $data['branch']['id'],
        'fiscal_year_id' => (string) $data['fiscal_year']['id'],
        'notes' => (string) $data['notes'],
        'items' => array_map(fn (array $item): array => [
            'product_id' => (string) $item['product_id'],
            'account_id' => (string) $item['account_id'],
            'description' => $item['description'],
            'quantity' => (float) $item['quantity'],
            'unit_price' => (float) $item['unit_price'],
            'discount_percent' => (float) $item['discount_percent'],
            'tax_percent' => (float) $item['tax_percent'],
            'purchase_order_item_id' => (string) $item['purchase_order_item_id'],
            'goods_receipt_item_id' => (string) $item['goods_receipt_item_id'],
            'project_id' => (string) $item['project_id'],
            'project_task_id' => (string) $item['project_task_id'],
            'notes' => (string) $item['notes'],
        ], $data['items']),
    ];
}

/**
 * Tag tersimpan per baris: [proyek, tugas].
 *
 * @return array<int, array{0: int|null, 1: int|null}>
 */
function projectTagsStored(SupplierBill $bill): array
{
    return $bill->items()->orderBy('id')->get()
        ->map(fn (SupplierBillItem $line): array => [$line->project_id, $line->project_task_id])
        ->all();
}

test('menyimpan draf lewat form mempertahankan tag proyek setiap baris', function () {
    $bill = projectTagDraftBill();

    $payload = projectTagFormPayload($bill);
    $payload['items'][0]['quantity'] = 3;

    putJson("/api/supplier-bills/{$bill->ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.items.0.project_id', $this->project->id)
        ->assertJsonPath('data.items.0.project_task_id', $this->task->id);

    expect(projectTagsStored($bill))->toBe([
        [$this->project->id, $this->task->id],
        [$this->project->id, null],
        [null, null],
    ])->and((string) $bill->refresh()->grand_total)->toBe('1100000.00');
});

test('menyimpan ulang tagihan terposting yang bertag proyek diterima', function () {
    $bill = projectTagDraftBill();
    $bill->forceFill([
        'status' => 'confirmed',
        'confirmed_at' => now(),
        'journal_entry_id' => JournalEntry::factory()->create()->id,
    ])->save();
    $stored = projectTagsStored($bill);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        ...projectTagFormPayload($bill),
        'notes' => 'Kirim ke bagian keuangan',
    ])->assertOk();

    expect($bill->refresh()->notes)->toBe('Kirim ke bagian keuangan')
        ->and(projectTagsStored($bill))->toBe($stored);
});

test('mengedit draf dengan proyek yang tidak boleh dipakai ditolak dan tag lama tetap', function (Closure $project) {
    $bill = projectTagDraftBill();
    $stored = projectTagsStored($bill);

    $payload = projectTagFormPayload($bill);
    $payload['items'][0]['project_id'] = (string) $project->call($this)->id;
    $payload['items'][0]['project_task_id'] = '';

    putJson("/api/supplier-bills/{$bill->ulid}", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items.0.project_id' => __('project_cost.project_invalid')]);

    expect(projectTagsStored($bill))->toBe($stored);
})->with([
    'perusahaan lain' => [fn (): Project => Project::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => Company::factory()->create()->id])->id,
    ])],
    'cabang lain' => [fn (): Project => Project::factory()->create([
        'branch_id' => Branch::factory()->create()->id,
    ])],
    'sudah selesai' => [fn (): Project => Project::factory()->create([
        'branch_id' => $this->branch->id,
        'status' => 'completed',
    ])],
]);
