<?php

namespace App\Http\Requests\Manufacturing;

use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi BOM berversi (T4B-PR2, #1080), dipakai POST (buat header + v1) dan PUT (header + versi draft).
 *
 * Payload datar: field header (`finished_product_id`, `code`, `name`, ...), field versi (`standard_batch_size`, `standard_overhead_cost`,
 * `effective_*`, `notes`, `attachment_upload_id`), dan `lines`. Angka wajib string/angka desimal polos
 * (notasi ilmiah `1e5` ditolak regex) dengan batas sesuai kolom. Setiap aturan `exists:`/`unique` diawali `bail`
 * agar input array tidak pernah menjadi HTTP 500. Dipanggil dari controller SETELAH pemeriksaan cakupan cabang
 * (anti-oracle), bukan sebagai FormRequest injeksi.
 */
class SaveBomRequest
{
    private const QUANTITY_REGEX = 'regex:/\A\d{1,11}(\.\d{1,4})?\z/';

    private const BATCH_SIZE_REGEX = 'regex:/\A\d{1,11}(\.\d{1,4})?\z/';

    private const OVERHEAD_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    private const WASTE_REGEX = 'regex:/\A\d{1,3}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed> data tervalidasi
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, ?BomHeader $current = null, ?BomVersion $currentVersion = null, ?int $scopedBranchId = null): array
    {
        $validator = ValidatorFacade::make($request->all(), self::rulesFor($current, self::companyIdFor($request, $current, $scopedBranchId)));

        $validator->after(function (Validator $validator) use ($currentVersion): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            // array_key_exists: `null` eksplisit berarti mengosongkan tanggal, bukan memakai nilai lama.
            $from = array_key_exists('effective_from', $data) ? $data['effective_from'] : $currentVersion?->effective_from?->toDateString();
            $to = array_key_exists('effective_to', $data) ? $data['effective_to'] : $currentVersion?->effective_to?->toDateString();

            if (is_string($from) && is_string($to) && $to < $from) {
                $validator->errors()->add('effective_to', __('validation.manufacturing.bom_effective_range'));
            }
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(?BomHeader $current = null, ?int $companyId = null): array
    {
        $create = $current === null;
        $presence = $create ? 'required' : 'sometimes';

        return [
            'finished_product_id' => $create
                ? ['bail', 'required', 'integer', Rule::exists('products', 'id')->whereIn('type', ['finished_good', 'work_in_progress']), Rule::unique('bom_headers', 'finished_product_id')]
                : ['prohibited'],
            'code' => ['bail', $presence, 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]*\z/', Rule::unique('bom_headers', 'code')->where(fn ($query) => $query->where('company_id', $companyId))->ignore($current?->id)],
            'name' => ['bail', $presence, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'branch_id' => ['bail', 'nullable', 'integer', 'exists:branches,id'],
            'is_active' => ['sometimes', 'boolean'],
            'version_ulid' => $create ? ['prohibited'] : ['bail', 'sometimes', 'string', 'size:26'],
            'standard_batch_size' => ['bail', 'sometimes', 'required', self::BATCH_SIZE_REGEX, 'numeric', 'gt:0'],
            'standard_overhead_cost' => ['bail', 'sometimes', 'required', self::OVERHEAD_REGEX, 'numeric', 'min:0'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'attachment_upload_id' => ['bail', 'nullable', 'string', 'size:26', new UploadTokenRule('bom_attachment')],
            'lines' => ['bail', $presence, 'array', 'min:1', 'max:200'],
            'lines.*' => ['bail', 'array'],
            'lines.*.raw_material_id' => ['bail', 'required', 'integer', Rule::exists('products', 'id')->whereNot('type', 'service'), 'distinct'],
            'lines.*.quantity' => ['bail', 'required', self::QUANTITY_REGEX, 'numeric', 'gt:0'],
            'lines.*.waste_percentage' => ['bail', 'sometimes', 'required', self::WASTE_REGEX, 'numeric', 'between:0,100'],
            'lines.*.unit_id' => ['bail', 'nullable', 'integer', 'exists:units,id'],
            'lines.*.sequence' => ['bail', 'sometimes', 'required', 'integer', 'min:0', 'max:65535'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Perusahaan efektif BOM (selaras dengan `SaveBomAction` dan unique DB `company_id + code`): pada PUT yang tidak
     * memindahkan cabang (atau pengguna berbatas cabang) perusahaan header saat ini; selain itu dari cabang payload,
     * dan `branch_id: null` jatuh ke cabang cakupan pengguna (bukan Perusahaan 1).
     */
    private static function companyIdFor(Request $request, ?BomHeader $current, ?int $scopedBranchId): ?int
    {
        $payloadBranch = $request->input('branch_id');
        $parsedBranch = is_scalar($payloadBranch) && ! is_bool($payloadBranch) && is_numeric($payloadBranch) ? (int) $payloadBranch : null;

        if ($current !== null && ($scopedBranchId !== null || ! $request->exists('branch_id') || $parsedBranch === $current->branch_id)) {
            return $current->company_id;
        }

        return BomHeader::resolveCompanyId($scopedBranchId ?? $parsedBranch);
    }
}
