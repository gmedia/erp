<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CoretaxExportTemplateFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Template ekspor Coretax berversi (blueprint T1A §2 #3-4, §5.4).
 *
 * Seluruh pemetaan (root element, item element, field, kolom CSV, delimiter, kode transaksi)
 * ada di `mapping_config`. Gerbang U6 dibaca dari `consultant_approved_at`.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $code
 * @property string $name
 * @property string $export_type
 * @property string $schema_version
 * @property string|null $xml_namespace
 * @property array<string, mixed> $mapping_config
 * @property bool $is_active
 * @property Carbon|null $consultant_approved_at
 * @property string|null $consultant_approved_by_name
 * @property string|null $consultant_license_ref
 * @property string|null $u6_verification_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Collection<int, CoretaxExportBatch> $batches
 *
 * @method static \Database\Factories\CoretaxExportTemplateFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CoretaxExportTemplate extends Model
{
    /** @use HasFactory<CoretaxExportTemplateFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const TYPE_VAT_OUTPUT_XML = 'vat_output_xml';

    public const TYPE_VAT_INPUT_CSV = 'vat_input_csv';

    public const TYPE_NOTA_RETUR_XML = 'nota_retur_xml';

    /**
     * Faktur Pajak Digunggung ritel (T6C-POS-PR10, #1262): agregasi pesanan POS konsumen akhir,
     * bukan faktur individual. Nilai tetap mengikuti pola sufiks `_xml`/`_csv` milik eksportir.
     */
    public const TYPE_VAT_DIGUNGGUNG_XML = 'vat_digunggung_xml';

    public const TYPE_VAT_DIGUNGGUNG_CSV = 'vat_digunggung_csv';

    public const TYPE_WITHHOLDING_BUPOT_XML = 'withholding_bupot_xml';

    public const TYPE_WITHHOLDING_BUPOT_CSV = 'withholding_bupot_csv';

    public const TYPE_BUPOT21_MONTHLY_XML = 'bupot_21_bulanan_xml';

    public const TYPE_BUPOT21_MONTHLY_CSV = 'bupot_21_bulanan_csv';

    public const TYPE_BUPOT21_A1_XML = 'bupot_21_a1_xml';

    /**
     * Jenis ekspor PPh 21 karyawan: sumber datanya payroll_items (data sensitif UU PDP).
     *
     * @var list<string>
     */
    public const BUPOT21_TYPES = [
        self::TYPE_BUPOT21_MONTHLY_XML,
        self::TYPE_BUPOT21_MONTHLY_CSV,
        self::TYPE_BUPOT21_A1_XML,
    ];

    /**
     * Jenis ekspor PPN Digunggung ritel POS. Batch digunggung dibangkitkan oleh
     * `CoretaxDigunggungDataset` (agregasi `pos_orders`), bukan oleh daftar `TaxInvoice` individual.
     * Tetap termasuk `EXPORT_TYPES` agar `POST /api/coretax-exports` menerima jenis ini; resolver
     * dataset memilih pembangkit yang tepat berdasarkan `export_type`.
     *
     * @var list<string>
     */
    public const DIGUNGGUNG_TYPES = [
        self::TYPE_VAT_DIGUNGGUNG_XML,
        self::TYPE_VAT_DIGUNGGUNG_CSV,
    ];

    /**
     * @var list<string>
     */
    public const EXPORT_TYPES = [
        self::TYPE_VAT_OUTPUT_XML,
        self::TYPE_VAT_INPUT_CSV,
        self::TYPE_NOTA_RETUR_XML,
        ...self::DIGUNGGUNG_TYPES,
        self::TYPE_WITHHOLDING_BUPOT_XML,
        self::TYPE_WITHHOLDING_BUPOT_CSV,
        ...self::BUPOT21_TYPES,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'export_type',
        'schema_version',
        'xml_namespace',
        'mapping_config',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'mapping_config' => 'array',
        'is_active' => 'boolean',
        'consultant_approved_at' => 'datetime',
    ];

    /**
     * Gerbang U6: template hanya sah untuk produksi bila sudah disetujui konsultan.
     */
    public function isConsultantApproved(): bool
    {
        return $this->consultant_approved_at !== null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(CoretaxExportBatch::class, 'coretax_export_template_id');
    }
}
