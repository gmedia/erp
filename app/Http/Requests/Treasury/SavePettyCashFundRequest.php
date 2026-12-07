<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Accounting\PostableAccountRule;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Validasi bersama store & update dana kas kecil (T3B-PR1, #1036).
 *
 * `branch_id` dan `code` hanya diterima saat store. Saldo (`current_balance`) tidak pernah
 * bisa diubah lewat API: hanya posting dan pembatalan transaksi yang mengubahnya.
 */
class SavePettyCashFundRequest extends AuthorizedFormRequest
{
    /**
     * Nominal: maksimal 13 digit bulat + 2 desimal (sesuai DECIMAL(15,2)); menolak notasi ilmiah.
     */
    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';

        return [
            'code' => $isCreate ? 'required|string|max:32' : 'missing',
            'name' => $required . '|string|max:120',
            'branch_id' => $isCreate ? 'required|integer|exists:branches,id' : 'prohibited',
            'gl_account_id' => $required . '|integer|exists:accounts,id',
            'custodian_employee_id' => 'nullable|integer|exists:employees,id',
            'currency' => 'sometimes|string|size:3',
            'imprest_limit' => [...($isCreate ? ['required'] : ['sometimes', 'required']), 'numeric', 'min:0.01', self::MONEY_REGEX, 'max:9999999999999.99'],
            'is_active' => 'sometimes|boolean',
        ];
    }

    /**
     * Membangun aturan dari request HTTP yang sedang berjalan, agar isMethod() dan input() nyata.
     */
    public static function forRequest(Request $request): self
    {
        $instance = self::createFrom($request);
        $instance->setContainer(app())->setRedirector(app('redirect'));

        return $instance;
    }

    /**
     * Kode unik per cabang (B8) dan akun GL postable (B6).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCreate = $this->isMethod('POST');
        $rules = self::rulesFor($isCreate);

        if ($isCreate) {
            $branchId = (int) $this->input('branch_id');

            // Validasi cakupan cabang dulu (B8): kode hanya bentrok dalam cabang yang sama.
            $rules['code'] = ['required', 'string', 'max:32', Rule::unique('petty_cash_funds', 'code')->where('branch_id', $branchId)];
        }

        $rules['gl_account_id'] = $isCreate
            ? ['required', 'integer', PostableAccountRule::make()]
            : ['sometimes', 'required', 'integer', PostableAccountRule::make()];

        return $rules;
    }
}
