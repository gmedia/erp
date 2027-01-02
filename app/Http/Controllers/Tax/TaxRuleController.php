<?php

namespace App\Http\Controllers\Tax;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tax\Concerns\AppliesTaxMasterIndexFilters;
use App\Http\Requests\Tax\ApproveTaxRuleU6Request;
use App\Http\Requests\Tax\StoreTaxRuleRequest;
use App\Http\Requests\Tax\UpdateTaxRuleRequest;
use App\Http\Resources\Tax\TaxRuleResource;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Master aturan pajak bertanggal efektif + gerbang persetujuan U6 (blueprint T1A §2.4 & §3.2 B).
 *
 * Keamanan U6:
 * - store/update TIDAK pernah menerima kolom consultant_* (dibatasi di request + fillable tidak dipakai di sini).
 * - Persetujuan hanya lewat approveU6().
 * - Mengubah parameter kalkulasi/GL/tanggal efektif mereset persetujuan U6.
 *
 * Semua perusahaan boleh membaca; hanya perusahaan pemilik yang boleh mengubah, menghapus, menyetujui, atau memakainya di
 * dokumen baru.
 */
class TaxRuleController extends Controller
{
    use AppliesTaxMasterIndexFilters;
    use ResolvesCompanyScope;

    /**
     * Relasi yang dibutuhkan TaxRuleResource (label AsyncSelect di form edit).
     *
     * @var list<string>
     */
    private const RESOURCE_RELATIONS = ['taxGroup', 'account'];

    /**
     * Parameter yang mengubah hasil perhitungan/jurnal; perubahannya mewajibkan persetujuan U6 ulang.
     *
     * @var list<string>
     */
    private const U6_SENSITIVE_FIELDS = [
        'tax_group_id',
        'tax_type',
        'tax_object_code',
        'rate_percent',
        'dpp_basis_type',
        'dpp_multiplier',
        'calculation_formula',
        'is_inclusive',
        'is_withholding',
        'is_creditable',
        'account_id',
        'effective_from',
        'effective_to',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = $this->applyTaxMasterActiveFilter(
            $this->applyTaxMasterSearchFilter(
                TaxRule::query()->with(self::RESOURCE_RELATIONS)->orderBy('code'),
                $request,
            ),
            $request,
        );
        $this->applyTaxMasterOwnedFilter($query, $request);

        if ($request->filled('is_withholding') && is_scalar($request->query('is_withholding'))) {
            $query->where('is_withholding', $request->boolean('is_withholding'));
        }

        if ($request->filled('exclude_tax_type') && is_string($request->query('exclude_tax_type'))) {
            $query->where('tax_type', '!=', $request->query('exclude_tax_type'));
        }

        if ($request->filled('is_u6_approved') && is_scalar($request->query('is_u6_approved'))) {
            $query->when(
                $request->boolean('is_u6_approved'),
                fn ($inner) => $inner->whereNotNull('consultant_approved_at'),
                fn ($inner) => $inner->whereNull('consultant_approved_at'),
            );
        }

        return TaxRuleResource::collection($query->paginate($this->taxMasterPerPage($request)))->response();
    }

    public function store(StoreTaxRuleRequest $request): JsonResponse
    {
        $payload = $this->withoutU6Fields($request->validated());
        $this->stampActiveCompany($request, $payload);

        $rule = TaxRule::query()->create($payload);
        $rule->refresh()->load(self::RESOURCE_RELATIONS);

        return (new TaxRuleResource($rule))
            ->response()
            ->setStatusCode(201);
    }

    public function show(TaxRule $taxRule): JsonResponse
    {
        return (new TaxRuleResource($taxRule->load(self::RESOURCE_RELATIONS)))->response();
    }

    public function update(UpdateTaxRuleRequest $request, TaxRule $taxRule): JsonResponse
    {
        $payload = $this->withoutU6Fields($request->validated());
        $taxRule->fill($payload);

        if ($this->affectsU6Gate($taxRule)) {
            $taxRule->forceFill([
                'consultant_approved_at' => null,
                'consultant_approved_by_name' => null,
                'consultant_license_ref' => null,
                'u6_verification_notes' => null,
            ]);
        }

        $taxRule->save();

        return (new TaxRuleResource($taxRule->refresh()->load(self::RESOURCE_RELATIONS)))->response();
    }

    public function destroy(TaxRule $taxRule): JsonResponse
    {
        return $this->destroyModel($taxRule);
    }

    /**
     * Catat persetujuan U6: jejak konsultan + waktu. Cache diinvalidasi karena status aturan berubah.
     */
    public function approveU6(ApproveTaxRuleU6Request $request, TaxRule $taxRule): JsonResponse
    {
        $validated = $request->validated();

        $taxRule->forceFill([
            'consultant_approved_at' => now(),
            'consultant_approved_by_name' => $validated['consultant_approved_by_name'],
            'consultant_license_ref' => $validated['consultant_license_ref'],
            'u6_verification_notes' => $validated['u6_verification_notes'] ?? null,
        ])->save();

        return (new TaxRuleResource($taxRule->refresh()->load(self::RESOURCE_RELATIONS)))->response();
    }

    protected function foreignRecordsAreReadable(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'tax_group_id' => TaxGroup::class,
        ];
    }

    /**
     * Buang kolom gerbang U6 dari payload apa pun agar tidak pernah masuk mass-assignment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutU6Fields(array $payload): array
    {
        return Arr::except($payload, [
            'consultant_approved_at',
            'consultant_approved_by_name',
            'consultant_license_ref',
            'u6_verification_notes',
        ]);
    }

    /**
     * True bila salah satu field sensitif benar-benar berubah (bukan sekadar dikirim ulang dengan nilai sama).
     */
    private function affectsU6Gate(TaxRule $taxRule): bool
    {
        return collect(self::U6_SENSITIVE_FIELDS)->contains(
            fn (string $field): bool => $taxRule->isDirty($field),
        );
    }
}
