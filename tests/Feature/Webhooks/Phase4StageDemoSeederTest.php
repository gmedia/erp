<?php

use App\Actions\JournalEntries\PostJournalAction;
use App\Models\ApiKey;
use App\Models\AssetStocktake;
use App\Models\BomVersion;
use App\Models\Company;
use App\Models\ConsolidationRun;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\MrpRun;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\SubscriptionRevenueSchedule;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MultiEntityDemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('phase4-stage-demo-seeder');

// Seed dibagi antar test di berkas ini; reset state migrasi agar berkas berikutnya memigrasi ulang.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/** Seeder yang disentuh #1163; dipakai untuk pemeriksaan sumber (Rule 0 dan tanpa cast float). */
const PHASE4_SEEDER_FILES = [
    'WebhooksApiDemoSeeder',
    'SubscriptionDemoSeeder',
    'ManufacturingDemoSeeder',
    'ProjectDemoSeeder',
    'AssetSampleDataSeeder',
    'GlExtendedSampleDataSeeder',
    'MultiEntityDemoSeeder',
];

/**
 * Tabel tahap yang diisi #1163. `subscription_billing_records` sengaja tidak termasuk: tabel itu juga ditulis
 * ProductSampleDataSeeder (di luar lingkup) yang baru membuat barisnya pada seed ulang pertama.
 *
 * @return array<string, int>
 */
function phase4StageCounts(): array
{
    $tables = [
        'api_keys', 'webhook_endpoints', 'webhook_deliveries', 'subscription_revenue_schedules', 'bom_versions',
        'mrp_runs', 'mrp_run_lines', 'projects', 'project_milestones', 'project_revenue_recognitions',
        'asset_stocktakes', 'asset_stocktake_items', 'journal_entries', 'journal_entry_lines', 'customer_invoices',
        'companies',
    ];

    return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
}

/**
 * @param  class-string<Model>  $model
 * @return list<string>
 */
function phase4Statuses(string $model, string $column = 'status'): array
{
    // Diurutkan di PHP: ORDER BY pada kolom enum MariaDB mengikuti indeks enum, bukan alfabet.
    return $model::query()->pluck($column)->map(fn ($value): string => (string) $value)->unique()->sort()->values()->all();
}

/**
 * @return list<class-string<Model>>
 */
function phase4UlidModels(): array
{
    return [
        ApiKey::class, WebhookEndpoint::class, WebhookDelivery::class, SubscriptionRevenueSchedule::class,
        BomVersion::class, MrpRun::class, Project::class, ProjectMilestone::class, ProjectRevenueRecognition::class,
        AssetStocktake::class,
    ];
}

describe('seed bawaan (DatabaseSeeder)', function () {
    it('tetap satu perusahaan dan tidak memanggil MultiEntityDemoSeeder', function () {
        expect(Company::query()->count())->toBe(1)
            ->and(IntercompanyTransaction::query()->count())->toBe(0)
            ->and(ConsolidationRun::query()->count())->toBe(0)
            ->and(File::get(base_path('database/seeders/DatabaseSeeder.php')))->not->toContain('MultiEntityDemoSeeder');
    });

    it('mengisi API key aktif, kedaluwarsa, dan dicabut tanpa plaintext rahasia', function () {
        $keys = ApiKey::query()->get();

        expect($keys->count())->toBeGreaterThanOrEqual(3)
            ->and($keys->contains(fn (ApiKey $key): bool => $key->revoked_at === null && ! $key->isExpired()))->toBeTrue()
            ->and($keys->contains(fn (ApiKey $key): bool => $key->isExpired() && $key->revoked_at === null))->toBeTrue()
            ->and($keys->contains(fn (ApiKey $key): bool => $key->isRevoked()))->toBeTrue();

        foreach ($keys as $key) {
            $raw = DB::table('api_keys')->where('id', $key->id)->first();

            expect($key->key_prefix)->toMatch('/\Aerp_live_[0-9a-f]{8}\z/')
                ->and($raw->key_hash)->toMatch('/\A[0-9a-f]{64}\z/')
                ->and($raw->last4)->toBe(substr($raw->key_hash, -4))
                // Hanya prefix, hash SHA-256, dan 4 karakter terakhir hash; tidak ada plaintext lengkap di kolom mana pun.
                ->and(json_encode($raw))->not->toMatch('/erp_live_[0-9a-f]{8}_[0-9a-f]{64}/')
                ->and($key->allowed_fields)->not->toBeEmpty();
        }
    });

    it('mengisi endpoint webhook aktif dan nonaktif dengan URL netral dan pengiriman di semua status', function () {
        $endpoints = WebhookEndpoint::query()->get();

        expect($endpoints->pluck('is_active')->unique()->sort()->values()->all())->toBe([false, true])
            ->and(phase4Statuses(WebhookDelivery::class))->toBe(['dead_letter', 'delivered', 'failed', 'pending']);

        foreach ($endpoints as $endpoint) {
            $raw = (string) DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('signing_secret');

            expect($endpoint->url)->toStartWith('https://integrasi.perusahaan.contoh/webhook/')
                ->and($raw)->not->toContain('whsec_')
                ->and($endpoint->signing_secret)->toMatch('/\Awhsec_[0-9a-f]{64}\z/');
        }

        // Endpoint aktif hanya melanggani ping agar alur bisnis lain tidak memicu HTTP keluar ke domain demo.
        foreach ($endpoints->where('is_active', true) as $endpoint) {
            expect($endpoint->events)->toBe(['webhook.ping']);
        }

        $replayable = WebhookDelivery::query()->get()->filter(fn (WebhookDelivery $delivery): bool => $delivery->isReplayable());

        expect($replayable->pluck('status')->unique()->sort()->values()->all())->toBe(['dead_letter', 'failed']);
    });

    it('mengisi jadwal pendapatan langganan di semua status dengan jumlah tagihan persis', function () {
        expect(phase4Statuses(SubscriptionRevenueSchedule::class))->toBe(['cancelled', 'pending', 'recognized']);

        $schedules = SubscriptionRevenueSchedule::query()->get()->groupBy('subscription_billing_record_id');

        foreach ($schedules as $recordId => $group) {
            $record = DB::table('subscription_billing_records')->where('id', $recordId)->first();
            $total = $group->reduce(fn (string $carry, SubscriptionRevenueSchedule $row): string => bcadd($carry, (string) $row->amount, 2), '0.00');

            expect(bccomp($total, (string) $record->amount, 2))->toBe(0);
        }

        // Tanpa faktur/jurnal: pengakuan tidak mengubah GL demo.
        expect(SubscriptionRevenueSchedule::query()->whereNotNull('journal_entry_id')->count())->toBe(0);
    });

    it('mengisi BOM draf, aktif, diarsipkan dan MRP Run completed serta recommendations_generated', function () {
        expect(phase4Statuses(BomVersion::class))->toBe(['active', 'archived', 'draft'])
            ->and(phase4Statuses(MrpRun::class))->toBe(['completed', 'recommendations_generated'])
            // Tepat satu versi aktif per header agar perintah produksi dan MRP tidak ambigu.
            ->and(BomVersion::query()->where('status', 'active')->select('bom_header_id')->groupBy('bom_header_id')->havingRaw('COUNT(*) > 1')->count())->toBe(0);
    });

    it('mengisi proyek, termin, dan pengakuan pendapatan di semua tahap', function () {
        expect(phase4Statuses(Project::class))->toBe(['active', 'cancelled', 'completed', 'draft', 'on_hold'])
            ->and(phase4Statuses(ProjectMilestone::class))->toContain('billed')
            ->and(phase4Statuses(ProjectRevenueRecognition::class))->toBe(['draft', 'posted', 'reversed']);

        $billed = ProjectMilestone::query()->where('status', 'billed')->get();

        foreach ($billed as $milestone) {
            $invoice = DB::table('customer_invoices')->where('id', $milestone->customer_invoice_id)->first();

            expect($invoice)->not->toBeNull()
                ->and($invoice->status)->toBe('draft')
                ->and(bccomp((string) $invoice->amount_due, '0', 2))->toBe(0);
        }

        // Hanya pengakuan `posted` yang punya jurnal; draf dan dibalik tidak menyentuh GL.
        expect(ProjectRevenueRecognition::query()->whereIn('status', ['draft', 'reversed'])->whereNotNull('journal_entry_id')->count())->toBe(0)
            ->and(ProjectRevenueRecognition::query()->where('status', 'posted')->whereNull('journal_entry_id')->count())->toBe(0);
    });

    it('mengisi inventarisasi aset draft, in_progress, dan completed', function () {
        expect(phase4Statuses(AssetStocktake::class))->toBe(['completed', 'draft', 'in_progress']);
    });

    it('menambah tepat satu jurnal manual draf yang seimbang di tahun fiskal terbuka berjalan', function () {
        $fiscalYear = DemoCalendar::currentFiscalYear();
        $drafts = JournalEntry::query()->where('status', 'draft')->with('lines')->get();

        expect($fiscalYear)->not->toBeNull()
            ->and($fiscalYear->isOpen())->toBeTrue()
            ->and($drafts)->toHaveCount(1);

        $draft = $drafts->first();
        $debit = $draft->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
        $credit = $draft->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

        expect($draft->fiscal_year_id)->toBe($fiscalYear->id)
            ->and($draft->entry_date->between($fiscalYear->start_date, $fiscalYear->end_date))->toBeTrue()
            ->and($draft->posted_by)->toBeNull()
            ->and($draft->posted_at)->toBeNull()
            ->and($draft->journal_type)->toBe('general')
            ->and(bccomp($debit, $credit, 2))->toBe(0)
            ->and(bccomp($debit, '0', 2))->toBe(1)
            ->and($draft->lines)->toHaveCount(2);
    });

    it('jurnal manual draf dapat diposting tanpa error validasi', function () {
        $draft = JournalEntry::query()->where('status', 'draft')->firstOrFail();

        Sanctum::actingAs(User::query()->where('email', config('app.admin'))->firstOrFail());

        $result = app(PostJournalAction::class)->execute([$draft->id], $draft->company_id);

        expect($result['failures'])->toBe([])
            ->and($result['success'])->toBe(1)
            ->and($draft->refresh()->status)->toBe('posted');
    });

    it('memberi ULID 26 karakter yang valid pada semua model publik yang di-seed', function () {
        foreach (phase4UlidModels() as $model) {
            $ulids = $model::query()->pluck('ulid');

            expect($ulids)->not->toBeEmpty("{$model} harus terisi")
                ->and($ulids->every(fn ($ulid): bool => is_string($ulid) && strlen($ulid) === 26 && Str::isUlid($ulid)))->toBeTrue("{$model} memuat ULID tidak valid");
        }
    });

    it('idempoten: seed ulang tidak menambah baris tabel tahap', function () {
        $before = phase4StageCounts();
        $ulids = ApiKey::query()->orderBy('id')->pluck('ulid')->all();
        $secrets = DB::table('webhook_endpoints')->orderBy('id')->pluck('signing_secret')->all();

        $this->seed(DatabaseSeeder::class);

        expect(phase4StageCounts())->toBe($before)
            ->and(ApiKey::query()->orderBy('id')->pluck('ulid')->all())->toBe($ulids)
            // Signing secret tidak dirotasi oleh seed ulang.
            ->and(DB::table('webhook_endpoints')->orderBy('id')->pluck('signing_secret')->all())->toBe($secrets)
            ->and(Company::query()->count())->toBe(1);
    });

    it('data terlihat pengguna tanpa penanda demo atau brand (Rule 0 dan Rule 6)', function () {
        $visible = collect()
            ->merge(ApiKey::query()->pluck('name'))
            ->merge(WebhookEndpoint::query()->pluck('name'))
            ->merge(WebhookDelivery::query()->pluck('error_message'))
            ->merge(WebhookDelivery::query()->pluck('idempotency_key'))
            ->merge(BomVersion::query()->pluck('notes'))
            ->merge(MrpRun::query()->pluck('notes'))
            ->merge(Project::query()->pluck('name'))
            ->merge(ProjectMilestone::query()->pluck('name'))
            ->merge(ProjectRevenueRecognition::query()->pluck('notes'))
            ->merge(AssetStocktake::query()->pluck('reference'))
            ->merge(JournalEntry::query()->where('status', 'draft')->pluck('description'))
            ->merge(JournalEntry::query()->where('status', 'draft')->pluck('reference'))
            ->merge(DB::table('journal_entry_lines')->whereIn('journal_entry_id', JournalEntry::query()->where('status', 'draft')->pluck('id'))->pluck('memo'))
            ->merge(DB::table('customer_invoices')->where('status', 'draft')->pluck('notes'))
            ->filter()
            ->implode(' | ');

        expect($visible)->not->toBeEmpty()
            ->and($visible)->not->toMatch('/sample|sampel|dummy|\btest\b|contoh|lorem|gmedia/i');

        // Host URL placeholder `.contoh` diwajibkan #1163 (TLD cadangan); dipastikan satu-satunya kemunculannya di data endpoint.
        foreach (WebhookEndpoint::query()->pluck('url') as $url) {
            expect(Str::replace('integrasi.perusahaan.contoh', '', $url))->not->toMatch('/sample|sampel|dummy|\btest\b|contoh|lorem|gmedia/i');
        }
    });

    it('sumber seeder bebas brand hardcode dan cast float untuk nominal (BCMath murni)', function () {
        $floatCast = '/\(\s*float\s*\)/';

        foreach (PHASE4_SEEDER_FILES as $name) {
            $source = File::get(base_path("database/seeders/{$name}.php"));

            expect($source)->not->toMatch('/gmedia/i', "{$name} memuat brand")
                ->and($source)->not->toMatch($floatCast, "{$name} memakai cast float");
        }

        expect(File::get(__FILE__))->not->toMatch($floatCast);
    });
});

describe('MultiEntityDemoSeeder opt-in', function () {
    it('melengkapi semua tahap transaksi antar perusahaan dan run konsolidasi', function () {
        $before = Company::query()->count();

        $this->seed(MultiEntityDemoSeeder::class);

        expect(Company::query()->count())->toBe($before + 3)
            ->and(phase4Statuses(IntercompanyTransaction::class))->toBe(['approved', 'cancelled', 'draft', 'pending_approval', 'posted', 'reversed'])
            ->and(phase4Statuses(ConsolidationRun::class))->toBe(['completed', 'draft', 'locked']);

        $reversed = IntercompanyTransaction::query()->where('status', 'reversed')->firstOrFail();
        $approved = IntercompanyTransaction::query()->where('status', 'approved')->firstOrFail();
        $cancelled = IntercompanyTransaction::query()->where('status', 'cancelled')->firstOrFail();

        expect($reversed->source_reversal_journal_entry_id)->not->toBeNull()
            ->and($reversed->target_reversal_journal_entry_id)->not->toBeNull()
            ->and($reversed->reversal_reason)->not->toBeEmpty()
            // Approved siap diposting: belum ada jurnal; cancelled tidak punya jurnal sama sekali.
            ->and($approved->source_journal_entry_id)->toBeNull()
            ->and($approved->approved_by)->not->toBeNull()
            ->and($cancelled->source_journal_entry_id)->toBeNull();

        $locked = ConsolidationRun::query()->where('status', 'locked')->firstOrFail();

        expect($locked->locked_by)->not->toBeNull()
            ->and($locked->locked_at)->not->toBeNull()
            ->and(ConsolidationRun::query()->where('status', 'draft')->firstOrFail()->locked_at)->toBeNull()
            // Run Juni tetap yang terbaru dan satu-satunya dengan eliminasi manual.
            ->and(ConsolidationRun::query()->orderByDesc('as_of_date')->firstOrFail()->status)->toBe('completed');

        // Urutan default UI (ConsolidationController::index: created_at DESC, id DESC) membuka run Juni.
        $default = ConsolidationRun::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();

        expect($default->as_of_date->toDateString())->toBe('2026-06-30')
            ->and($default->status)->toBe('completed');

        foreach ([IntercompanyTransaction::class, ConsolidationRun::class] as $model) {
            expect($model::query()->pluck('ulid')->every(fn ($ulid): bool => Str::isUlid($ulid)))->toBeTrue();
        }
    });

    it('idempoten: dua kali berturut-turut tidak menambah baris apa pun', function () {
        $this->seed(MultiEntityDemoSeeder::class);

        $tables = ['companies', 'branches', 'exchange_rates', 'journal_entries', 'journal_entry_lines', 'intercompany_transactions', 'consolidation_runs', 'consolidation_eliminations', 'document_sequences'];
        $snapshot = fn (): array => collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
        $first = $snapshot();
        $statuses = IntercompanyTransaction::query()->orderBy('id')->pluck('status', 'transaction_number')->all();
        $runs = ConsolidationRun::query()->orderBy('id')->pluck('status', 'run_number')->all();

        $this->seed(MultiEntityDemoSeeder::class);

        expect($snapshot())->toBe($first)
            ->and($first['intercompany_transactions'])->toBe(9)
            ->and($first['consolidation_runs'])->toBe(3)
            ->and(IntercompanyTransaction::query()->orderBy('id')->pluck('status', 'transaction_number')->all())->toBe($statuses)
            ->and(ConsolidationRun::query()->orderBy('id')->pluck('status', 'run_number')->all())->toBe($runs);
    });

    it('semua jurnal antar perusahaan seimbang per entitas termasuk jurnal pembalik', function () {
        $this->seed(MultiEntityDemoSeeder::class);

        $journalIds = IntercompanyTransaction::query()->get()->flatMap(fn (IntercompanyTransaction $transaction): array => array_filter([
            $transaction->source_journal_entry_id, $transaction->target_journal_entry_id,
            $transaction->source_reversal_journal_entry_id, $transaction->target_reversal_journal_entry_id,
        ]));

        expect($journalIds)->not->toBeEmpty();

        foreach ($journalIds as $journalId) {
            $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $journalId)->get();
            $debit = $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
            $credit = $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

            expect(bccomp($debit, $credit, 2))->toBe(0);
        }
    });

    it('data demo multi-entitas tanpa penanda demo atau brand', function () {
        $this->seed(MultiEntityDemoSeeder::class);

        $visible = collect()
            ->merge(IntercompanyTransaction::query()->pluck('description'))
            ->merge(IntercompanyTransaction::query()->pluck('reference'))
            ->merge(IntercompanyTransaction::query()->pluck('reversal_reason'))
            ->merge(ConsolidationRun::query()->pluck('notes'))
            ->filter()
            ->implode(' | ');

        expect($visible)->not->toMatch('/sample|sampel|dummy|\btest\b|contoh|lorem|gmedia/i');
    });
});
