<?php

namespace App\Http\Controllers\Pos\V1;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MobileAppRelease;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\BrandingStorage;
use App\Theme\ThemePresets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bootstrap white-label dinamis, profil terminal, dan pengaturan baca-saja aplikasi kasir native
 * (T6C-POS-PR5, #1252). Konteks perusahaan/cabang/gudang selalu dari PosTerminal pada token (anti-IDOR).
 */
class PosBootstrapController extends Controller
{
    private const MAX_CASHIERS = 200;

    public static function terminal(Request $request): PosTerminal
    {
        /** @var PosTerminal $terminal */
        $terminal = $request->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);

        return $terminal;
    }

    private static function logoUrl(?string $companyLogoPath = null): ?string
    {
        try {
            $path = $companyLogoPath !== null && $companyLogoPath !== '' ? $companyLogoPath : Setting::get('company_logo_path');

            return is_string($path) && $path !== '' ? BrandingStorage::url($path) : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function themePreset(): string
    {
        try {
            return ThemePresets::current();
        } catch (Throwable $e) {
            report($e);

            return ThemePresets::DEFAULT;
        }
    }

    /**
     * @return array{id: int, name: string, email: string}
     */
    private static function cashierPayload(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    private static function deviceAlreadyBound(): ApiErrorException
    {
        return ApiErrorException::translated(409, 'pos.device_already_bound', 'pos.device_already_bound');
    }

    public function bootstrap(): JsonResponse
    {
        return response()->json([
            'company_name' => Setting::get('company_name') ?: config('app.name'),
            'company_logo_url' => self::logoUrl(),
            'theme_preset' => self::themePreset(),
            'api_version' => 'v1',
            'pkce_required' => true,
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $terminal = self::terminal($request);
        $company = Company::query()->find($terminal->company_id);
        $branch = Branch::query()->find($terminal->branch_id);
        $warehouse = Warehouse::query()->find($terminal->warehouse_id);
        $user = $request->user();

        $companyName = $company instanceof Company ? $company->name : null;
        $shift = PosShift::query()
            ->where('pos_terminal_id', $terminal->id)
            ->whereIn('status', [PosShift::STATUS_OPEN, PosShift::STATUS_CLOSING_REVIEW])
            ->latest('opened_at')
            ->latest('id')
            ->first();

        return response()->json(['data' => [
            'cashier' => $user instanceof User ? self::cashierPayload($user) : null,
            'company' => [
                'id' => $terminal->company_id,
                'ulid' => $company?->ulid,
                'name' => $companyName ?? (Setting::get('company_name') ?: config('app.name')),
                'logo_url' => self::logoUrl($company?->logo_path),
            ],
            'branch' => ['id' => $terminal->branch_id, 'name' => $branch?->name],
            'warehouse' => ['id' => $terminal->warehouse_id, 'code' => $warehouse?->code, 'name' => $warehouse?->name],
            'terminal' => [
                'id' => $terminal->id,
                'ulid' => $terminal->ulid,
                'code' => $terminal->code,
                'name' => $terminal->name,
                'default_bin_id' => $terminal->default_bin_id,
                'require_payment_proof' => (bool) $terminal->require_payment_proof,
                'rounding_step' => (int) $terminal->rounding_step,
                'receipt_header' => $terminal->receipt_header,
                'receipt_footer' => $terminal->receipt_footer,
            ],
            'active_shift' => $shift === null ? null : [
                'ulid' => $shift->ulid,
                'shift_number' => $shift->shift_number,
                'status' => $shift->status,
                'cashier_user_id' => $shift->cashier_user_id,
                'opened_at' => $shift->opened_at->toIso8601String(),
                'opening_cash_amount' => (string) $shift->opening_cash_amount,
            ],
        ]]);
    }

    public function cashiers(Request $request): JsonResponse
    {
        $terminal = self::terminal($request);
        $companyId = (int) $terminal->company_id;
        $branchId = (int) $terminal->branch_id;
        $today = now()->toDateString();

        // Satu query terbatas: operator `pos.operate` dengan employment aktif (is_current) yang belum
        // diterminasi dan terikat ketat ke perusahaan + cabang terminal. Tidak ada fallback perusahaan
        // default dan tidak memakai `employment_status` (nilainya `regular`/`intern`, bukan `active`).
        $users = User::query()
            ->whereHas('employee.permissions', fn (Builder $query) => $query->where('name', 'pos.operate'))
            ->whereHas('employee.currentEmployment', function (Builder $query) use ($companyId, $branchId, $today): void {
                $query
                    ->where('is_current', true)
                    ->where(fn (Builder $active) => $active->whereNull('termination_date')->orWhere('termination_date', '>', $today))
                    ->where(fn (Builder $company) => $company
                        ->where('company_id', $companyId)
                        ->orWhere(fn (Builder $fallback) => $fallback
                            ->whereNull('company_id')
                            ->whereHas('branch', fn (Builder $branch) => $branch->where('company_id', $companyId))))
                    ->where(fn (Builder $branch) => $branch
                        ->where('branch_id', $branchId)
                        ->orWhereHas('employee.permissions', fn (Builder $permission) => $permission->where('name', 'view_all_branches')));
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_CASHIERS)
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => self::cashierPayload($user))
            ->values();

        return response()->json(['data' => $users]);
    }

    public function deviceInfo(Request $request): JsonResponse
    {
        $terminal = self::terminal($request);
        $data = $request->validate([
            'device_identity_hash' => ['bail', 'required', 'string', 'min:16', 'max:128'],
            'app_version' => ['bail', 'nullable', 'string', 'max:40'],
        ]);
        $hash = $data['device_identity_hash'];

        try {
            DB::transaction(function () use ($terminal, $hash): void {
                $locked = PosTerminal::query()->whereKey($terminal->id)->lockForUpdate()->firstOrFail();

                if ($locked->device_identity_hash !== null && ! hash_equals($locked->device_identity_hash, $hash)) {
                    throw self::deviceAlreadyBound();
                }

                $usedByOther = PosTerminal::query()
                    ->where('company_id', $locked->company_id)
                    ->where('device_identity_hash', $hash)
                    ->whereKeyNot($locked->id)
                    ->exists();

                if ($usedByOther) {
                    throw self::deviceAlreadyBound();
                }

                $locked->forceFill(['device_identity_hash' => $hash])->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw self::deviceAlreadyBound();
        }

        return response()->json(['data' => [
            'terminal_ulid' => $terminal->ulid,
            'device_bound' => true,
            'app_version' => $data['app_version'] ?? null,
        ]]);
    }

    public function appVersion(Request $request): JsonResponse
    {
        $request->validate(['platform' => ['nullable', 'string', 'in:android,ios,windows,linux,macos']]);
        $release = MobileAppRelease::active();

        return response()->json(['data' => $release === null ? null : [
            'ulid' => $release->ulid,
            'version_name' => $release->version_name,
            'version_code' => $release->version_code,
            'min_supported_version_code' => $release->min_supported_version_code,
            'notes' => $release->notes,
            'sha256' => $release->sha256,
            'file_size' => $release->file_size,
        ]]);
    }

    public function paymentProofSetting(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'require_payment_proof' => (bool) self::terminal($request)->require_payment_proof,
        ]]);
    }

    public function receiptSetting(Request $request): JsonResponse
    {
        $terminal = self::terminal($request);

        return response()->json(['data' => [
            'receipt_header' => $terminal->receipt_header,
            'receipt_footer' => $terminal->receipt_footer,
            'rounding_step' => (int) $terminal->rounding_step,
        ]]);
    }

    public function receiptComponents(Request $request): JsonResponse
    {
        $terminal = self::terminal($request);
        $companyLogoPath = Company::query()->whereKey($terminal->company_id)->value('logo_path');

        return response()->json(['data' => [
            'company_name' => true,
            'company_logo' => self::logoUrl(is_string($companyLogoPath) ? $companyLogoPath : null) !== null,
            'branch_name' => true,
            'header' => $terminal->receipt_header !== null && $terminal->receipt_header !== '',
            'footer' => $terminal->receipt_footer !== null && $terminal->receipt_footer !== '',
            'tax_breakdown' => true,
            'payment_proof_notice' => (bool) $terminal->require_payment_proof,
        ]]);
    }
}
