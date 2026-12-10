<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\PortalAccountRequest;
use App\Http\Resources\Portal\PortalAccountResource;
use App\Models\Company;
use App\Models\PortalAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Admin back-office akun portal pelanggan/vendor (T5B-PR1, #1292).
 *
 * Semua endpoint berada di `/api/*` internal (token portal/POS ditolak middleware induk) dan
 * memakai izin `portal_accounts*`. Cakupan perusahaan aktif dari {@see ResolvesCompanyScope};
 * record ULID perusahaan lain dijawab uniform 404 sebelum validasi (anti-oracle). Deaktivasi atau
 * reset password langsung mencabut seluruh token akun tersebut.
 */
class PortalAccountController extends Controller
{
    use ResolvesCompanyScope;

    private const SORTABLE = ['name', 'email', 'created_at', 'last_login_at'];

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'portal_type' => ['nullable', 'string', 'in:' . implode(',', PortalAccount::TYPES)],
            'is_active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', 'in:' . implode(',', self::SORTABLE)],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $sort = is_string($data['sort'] ?? null) ? $data['sort'] : 'created_at';
        $direction = ($data['direction'] ?? null) === 'asc' ? 'asc' : 'desc';

        $accounts = PortalAccount::query()
            ->where('company_id', $companyId)
            ->with(['customer:id,ulid,name', 'supplier:id,ulid,name'])
            ->when(is_string($data['search'] ?? null) && $data['search'] !== '', function (Builder $query) use ($data): void {
                $search = addcslashes((string) $data['search'], '%_\\');
                $query->where(fn (Builder $inner) => $inner
                    ->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%'));
            })
            ->when(
                is_string($data['portal_type'] ?? null),
                fn (Builder $query) => $query->where('portal_type', $data['portal_type']),
            )
            ->when(
                array_key_exists('is_active', $data) && $data['is_active'] !== null,
                fn (Builder $query) => $query->where(
                    'is_active',
                    filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN),
                ),
            )
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        // Banner UI back-office: status gerbang portal perusahaan aktif (bukan data akun).
        $company = Company::query()->whereKey($companyId)->first(['id', 'name', 'portal_enabled']);

        return PortalAccountResource::collection($accounts)
            ->additional([
                'meta' => [
                    'company' => $company === null ? null : [
                        'id' => $company->id,
                        'name' => $company->name,
                        'portal_enabled' => (bool) $company->portal_enabled,
                    ],
                ],
            ])
            ->response();
    }

    public function store(PortalAccountRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $account = PortalAccount::query()->create([
            'company_id' => $this->activeCompanyId($request),
            'portal_type' => $validated['portal_type'],
            'customer_id' => $validated['customer_id'] ?? null,
            'supplier_id' => $validated['supplier_id'] ?? null,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'is_active' => array_key_exists('is_active', $validated)
                ? filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN)
                : false,
            'created_by_user_id' => Auth::id(),
        ]);

        return (new PortalAccountResource(
            $account->load(['company:id,name', 'customer:id,ulid,name', 'supplier:id,ulid,name']),
        ))->response()->setStatusCode(201);
    }

    public function show(PortalAccount $portalAccount): JsonResponse
    {
        return (new PortalAccountResource(
            $portalAccount->load(['company:id,name', 'customer:id,ulid,name', 'supplier:id,ulid,name']),
        ))->response();
    }

    public function update(PortalAccountRequest $request, PortalAccount $portalAccount): JsonResponse
    {
        $validated = $request->validated();
        $attributes = array_intersect_key($validated, array_flip(['name', 'email']));

        if (array_key_exists('is_active', $validated)) {
            $attributes['is_active'] = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        $newPassword = $validated['password'] ?? null;

        if (is_string($newPassword) && $newPassword !== '') {
            $attributes['password'] = $newPassword;
        }

        DB::transaction(function () use ($portalAccount, $attributes, $newPassword): void {
            $portalAccount->update($attributes);

            // Deaktivasi dan reset password mencabut seluruh token akun seketika (anti sesi zombie).
            if (($attributes['is_active'] ?? true) === false || is_string($newPassword)) {
                $portalAccount->tokens()->delete();
            }
        });

        return (new PortalAccountResource(
            $portalAccount->refresh()->load(['company:id,name', 'customer:id,ulid,name', 'supplier:id,ulid,name']),
        ))->response();
    }

    public function destroy(PortalAccount $portalAccount): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->destroyModel($portalAccount));
    }

    /**
     * Kontrak admin: record perusahaan lain = 404 seragam (bukan 403) agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }
}
