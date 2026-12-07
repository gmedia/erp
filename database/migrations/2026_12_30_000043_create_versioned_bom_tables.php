<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * BOM multi-level berversi (Phase 4, T4B-PR2, #1080).
 *
 * Skema aktual `bill_of_materials` (setelah align_products_core_to_v2): finished_product_id, raw_material_id,
 * quantity, waste_percentage, unit_id, notes, UNIQUE(finished_product_id, raw_material_id).
 *
 * Langkah (semua idempoten, aman dijalankan ulang):
 * 1. Buat `bom_headers` dan `bom_versions`.
 * 2. Tambah `bom_version_id` (nullable dulu), `sequence`, `company_id` pada `bill_of_materials`.
 * 3. InnoDB FK-Drop Guard: FK `finished_product_id` bertumpu pada UNIQUE lama. Index mandiri pada
 *    `finished_product_id` dibuat LEBIH DULU, baru UNIQUE lama dilepas (tanpa itu MariaDB melempar error 1553).
 * 4. Backfill: setiap produk jadi pada baris lama menjadi satu header + versi 1 (`active`).
 * 5. `bom_version_id` menjadi NOT NULL (NULL duplikat lolos UNIQUE SQL), lalu UNIQUE baru
 *    (bom_version_id, finished_product_id, raw_material_id).
 */
return new class extends Migration
{
    private const LINES = 'bill_of_materials';

    private const OLD_UNIQUE = 'bill_of_materials_finished_product_id_raw_material_id_unique';

    private const FINISHED_INDEX = 'bill_of_materials_finished_product_id_index';

    private const NEW_UNIQUE = 'bom_version_finished_raw_unique';

    public function up(): void
    {
        $this->createHeaders();
        $this->createVersions();
        $this->extendLines();
        $this->guardFinishedProductIndex();
        $this->backfillLegacyLines();
        $this->finalizeLines();
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            if (Schema::hasColumn(self::LINES, 'bom_version_id')) {
                $this->pruneToSingleVersionPerProduct();
            }

            // Index mandiri finished_product_id (dibuat di up()) tetap ada selama UNIQUE diganti, jadi FK
            // produk jadi tidak pernah kehilangan index penopangnya (error 1553).
            $this->dropForeignIfExists(self::LINES, 'bom_version_id');
            $this->dropForeignIfExists(self::LINES, 'company_id');

            if (Schema::hasIndex(self::LINES, self::NEW_UNIQUE)) {
                Schema::table(self::LINES, function (Blueprint $table): void {
                    $table->dropUnique(self::NEW_UNIQUE);
                });
            }

            if (! Schema::hasIndex(self::LINES, self::OLD_UNIQUE)) {
                Schema::table(self::LINES, function (Blueprint $table): void {
                    $table->unique(['finished_product_id', 'raw_material_id'], self::OLD_UNIQUE);
                });
            }

            if (Schema::hasIndex(self::LINES, self::FINISHED_INDEX)) {
                Schema::table(self::LINES, function (Blueprint $table): void {
                    $table->dropIndex(self::FINISHED_INDEX);
                });
            }

            $this->dropLineColumns();

            Schema::dropIfExists('bom_versions');
            Schema::dropIfExists('bom_headers');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function createHeaders(): void
    {
        if (Schema::hasTable('bom_headers')) {
            return;
        }

        Schema::create('bom_headers', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('finished_product_id')->constrained('products')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index('finished_product_id');
        });
    }

    private function createVersions(): void
    {
        if (Schema::hasTable('bom_versions')) {
            return;
        }

        Schema::create('bom_versions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('bom_header_id')->constrained('bom_headers')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->enum('status', ['draft', 'active', 'archived'])->default('draft');
            $table->decimal('standard_batch_size', 15, 4)->default('1.0000');
            $table->decimal('standard_overhead_cost', 15, 2)->default('0.00');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->text('notes')->nullable();
            $table->string('attachment_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['bom_header_id', 'version_number']);
            $table->index(['bom_header_id', 'status']);
        });
    }

    private function extendLines(): void
    {
        if (! Schema::hasColumn(self::LINES, 'bom_version_id')) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->foreignId('bom_version_id')->nullable()->after('id')
                    ->constrained('bom_versions')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn(self::LINES, 'sequence')) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->unsignedInteger('sequence')->default(0)->after('waste_percentage');
            });
        }

        if (! Schema::hasColumn(self::LINES, 'company_id')) {
            // Kolom dulu tanpa FK (diisi backfill dari perusahaan yang benar-benar ada), tanpa default buta 1.
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->unsignedBigInteger('company_id')->nullable()->after('bom_version_id');
                $table->index('company_id');
            });
        }
    }

    private function guardFinishedProductIndex(): void
    {
        if (! Schema::hasIndex(self::LINES, self::FINISHED_INDEX)) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->index('finished_product_id', self::FINISHED_INDEX);
            });
        }

        if (Schema::hasIndex(self::LINES, self::OLD_UNIQUE)) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }
    }

    private function backfillLegacyLines(): void
    {
        $companyId = $this->resolveCompanyId();
        $now = now();

        // company_id baris lama: perusahaan yang benar-benar ada (atau NULL), bukan default buta 1.
        DB::table(self::LINES)->whereNull('bom_version_id')->update(['company_id' => $companyId]);

        $productIds = DB::table(self::LINES)->whereNull('bom_version_id')->distinct()->orderBy('finished_product_id')
            ->pluck('finished_product_id');

        foreach ($productIds as $productId) {
            $product = DB::table('products')->where('id', $productId)->first(['id', 'code', 'name']);
            $code = $this->headerCode($product);

            $header = DB::table('bom_headers')->where('company_id', $companyId)->where('code', $code)->first(['id']);
            $headerId = $header !== null ? (int) $header->id : (int) DB::table('bom_headers')->insertGetId([
                'ulid' => strtolower((string) Str::ulid()),
                'company_id' => $companyId,
                'branch_id' => null,
                'finished_product_id' => $productId,
                'code' => $code,
                'name' => Str::limit('BOM ' . (string) $product->name, 255, ''),
                'description' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $version = DB::table('bom_versions')->where('bom_header_id', $headerId)->where('version_number', 1)->first(['id']);
            $versionId = $version !== null ? (int) $version->id : (int) DB::table('bom_versions')->insertGetId([
                'ulid' => strtolower((string) Str::ulid()),
                'bom_header_id' => $headerId,
                'version_number' => 1,
                'status' => 'active',
                'standard_batch_size' => '1.0000',
                'standard_overhead_cost' => '0.00',
                'notes' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table(self::LINES)
                ->whereNull('bom_version_id')
                ->where('finished_product_id', $productId)
                ->update(['bom_version_id' => $versionId]);
        }
    }

    private function finalizeLines(): void
    {
        $versionColumn = collect(Schema::getColumns(self::LINES))->firstWhere('name', 'bom_version_id');

        if ($versionColumn !== null && ($versionColumn['nullable'] ?? true)) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->unsignedBigInteger('bom_version_id')->nullable(false)->change();
            });
        }

        if (! Schema::hasIndex(self::LINES, self::NEW_UNIQUE)) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->unique(['bom_version_id', 'finished_product_id', 'raw_material_id'], self::NEW_UNIQUE);
            });
        }

        if (! $this->hasForeignKey(self::LINES, 'company_id')) {
            Schema::table(self::LINES, function (Blueprint $table): void {
                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            });
        }
    }

    /**
     * Rollback ke skema lama: satu versi per produk jadi (versi aktif, atau versi tertinggi) agar
     * UNIQUE(finished_product_id, raw_material_id) dapat dipulihkan tanpa duplikat.
     */
    private function pruneToSingleVersionPerProduct(): void
    {
        $keepVersionIds = [];
        $seenProducts = [];

        $headers = DB::table('bom_headers')->orderBy('id')->get(['id', 'finished_product_id']);

        foreach ($headers as $header) {
            if (isset($seenProducts[$header->finished_product_id])) {
                continue;
            }

            $versions = DB::table('bom_versions')->where('bom_header_id', $header->id)->get(['id', 'status', 'version_number']);

            $chosen = $versions->firstWhere('status', 'active') ?? $versions->sortByDesc('version_number')->first();

            if ($chosen !== null) {
                $keepVersionIds[] = (int) $chosen->id;
                $seenProducts[$header->finished_product_id] = true;
            }
        }

        DB::table(self::LINES)->whereNotIn('bom_version_id', $keepVersionIds)->delete();
    }

    private function dropLineColumns(): void
    {
        $columns = ['bom_version_id', 'sequence', 'company_id'];

        // Index sisa (mis. index penopang FK) harus lepas dulu agar dropColumn aman di SQLite dan MariaDB.
        foreach (Schema::getIndexes(self::LINES) as $index) {
            if (($index['primary'] ?? false) || array_intersect($columns, $index['columns']) === []) {
                continue;
            }

            Schema::table(self::LINES, function (Blueprint $table) use ($index): void {
                $table->dropIndex($index['name']);
            });
        }

        foreach ($columns as $column) {
            if (Schema::hasColumn(self::LINES, $column)) {
                Schema::table(self::LINES, function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function dropForeignIfExists(string $table, string $column): void
    {
        if ($this->hasForeignKey($table, $column)) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropForeign([$column]);
            });
        }
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === [$column]) {
                return true;
            }
        }

        return false;
    }

    private function resolveCompanyId(): ?int
    {
        $id = DB::table('companies')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function headerCode(object $product): string
    {
        $code = 'BOM-' . (string) $product->code;

        return strlen($code) <= 40 ? $code : sprintf('BOM-%06d', (int) $product->id);
    }
};
