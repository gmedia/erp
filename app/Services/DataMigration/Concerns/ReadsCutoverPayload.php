<?php

namespace App\Services\DataMigration\Concerns;

use App\Models\Branch;
use App\Models\MigrationStagingRow;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pembaca payload staging cutover yang dipakai bersama oleh mesin dry-run (T7A-PR3, #1589) dan
 * mesin commit (T7A-PR4, #1600), sehingga angka yang disimulasikan sama persis dengan yang diposting.
 *
 * Semua method murni (tanpa efek samping); `loadBranches()` hanya membaca cabang perusahaan.
 */
trait ReadsCutoverPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function rowPayload(MigrationStagingRow $row): array
    {
        $payload = is_array($row->payload) ? $row->payload : [];
        $normalized = is_array($row->normalized_payload) ? $row->normalized_payload : [];

        return array_replace($payload, $normalized);
    }

    protected function stringValue(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    protected function decimalOrZero(mixed $raw): array
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [true, '0.00'];
        }

        $decimal = $this->parseDecimal($raw);

        if ($decimal === null || bccomp($decimal, '0', 2) < 0) {
            return [false, '0.00'];
        }

        return [true, $this->money($decimal)];
    }

    protected function parseDecimal(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        if (is_float($raw)) {
            return is_finite($raw) ? sprintf('%.10F', $raw) : null;
        }

        if (! is_string($raw)) {
            return null;
        }

        $value = trim($raw);

        if ($value === '') {
            return null;
        }

        $negative = false;

        if ($value[0] === '+' || $value[0] === '-') {
            $negative = $value[0] === '-';
            $value = trim(substr($value, 1));
        }

        if ($value === '' || preg_match('/^[=@\t\r\n]/', $value) === 1) {
            return null;
        }

        $value = preg_replace('/^(?:rp\.?|idr|usd|us\$|\$|€|£)\s*/i', '', $value) ?? $value;
        $value = str_replace(["\xC2\xA0", ' '], '', $value);

        if ($value === '') {
            return null;
        }

        $lastComma = strrpos($value, ',');
        $lastDot = strrpos($value, '.');
        $hasComma = $lastComma !== false;
        $hasDot = $lastDot !== false;

        if ($hasComma && $hasDot) {
            $decimalSeparator = $lastComma > $lastDot ? ',' : '.';
            $thousandsSeparator = $decimalSeparator === ',' ? '.' : ',';
            $value = str_replace($thousandsSeparator, '', $value);

            if ($decimalSeparator === ',') {
                $value = str_replace(',', '.', $value);
            }
        } elseif ($hasComma || $hasDot) {
            $separator = $hasComma ? ',' : '.';
            $parts = explode($separator, $value);

            if (count($parts) > 2) {
                $value = str_replace($separator, '', $value);
            } else {
                [$before, $after] = $parts;

                if ($before === '' || $after === '') {
                    return null;
                }

                $isThousands = strlen($after) === 3
                    && $before !== '0'
                    && strlen(ltrim($before, '0')) <= 3;
                $value = $isThousands ? $before . $after : $before . '.' . $after;
            }
        }

        if (preg_match('/^\d+(?:\.\d+)?$/', $value) !== 1) {
            return null;
        }

        $value = ltrim($value, '0');

        if ($value === '') {
            $value = '0';
        }

        if (str_starts_with($value, '.')) {
            $value = '0' . $value;
        }

        $value = preg_replace('/^0+(?=\d)/', '', $value) ?? $value;
        $isZero = bccomp($value, '0', 10) === 0;

        return ($negative && ! $isZero ? '-' : '') . $value;
    }

    protected function money(string $value): string
    {
        $formatted = bcadd(BcMath::round($value, 2), '0', 2);

        return bccomp($formatted, '0', 2) === 0 ? '0.00' : $formatted;
    }

    protected function normalizeDate(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveOpenDocumentAmount(array $payload): ?string
    {
        $total = $this->parseDecimal($payload['total_amount'] ?? null);

        if ($total === null || bccomp($total, '0', 2) < 0) {
            return null;
        }

        $outstandingRaw = $payload['outstanding_amount'] ?? null;

        if ($outstandingRaw !== null && ! (is_string($outstandingRaw) && trim($outstandingRaw) === '')) {
            $outstanding = $this->parseDecimal($outstandingRaw);

            if ($outstanding === null || bccomp($outstanding, '0', 2) < 0) {
                return null;
            }

            return $this->money($outstanding);
        }

        $paidRaw = $payload['paid_amount'] ?? null;

        if ($paidRaw !== null && ! (is_string($paidRaw) && trim($paidRaw) === '')) {
            $paid = $this->parseDecimal($paidRaw);

            if ($paid === null || bccomp($paid, '0', 2) < 0) {
                return null;
            }

            $remaining = $this->money(bcsub($total, $paid, 2));

            return bccomp($remaining, '0.00', 2) < 0 ? null : $remaining;
        }

        return $this->money($total);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveExchangeRate(array $payload): ?string
    {
        $raw = $payload['exchange_rate'] ?? null;

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return '1.000000';
        }

        $rate = $this->parseDecimal($raw);

        if ($rate === null || bccomp($rate, '0', 6) <= 0) {
            return null;
        }

        return $rate;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, Branch>  $branches
     * @return array{ok: bool, branch?: Branch, code?: string, error?: string}
     */
    protected function resolveBranch(array $payload, array $branches): array
    {
        $rawBranchId = $payload['branch_id'] ?? null;
        $rawBranchCode = $payload['branch_code'] ?? null;
        $branchCode = is_scalar($rawBranchCode) && ! is_bool($rawBranchCode)
            ? trim((string) $rawBranchCode)
            : '';

        if (is_scalar($rawBranchId) && ! is_bool($rawBranchId) && trim((string) $rawBranchId) !== '') {
            $branchIdRaw = trim((string) $rawBranchId);

            if (ctype_digit($branchIdRaw)) {
                $branchId = (int) $branchIdRaw;

                if (isset($branches[$branchId])) {
                    return [
                        'ok' => true,
                        'branch' => $branches[$branchId],
                        'code' => $branchCode !== '' ? $branchCode : (string) $branchId,
                    ];
                }
            }

            return ['ok' => false, 'error' => 'invalid_branch'];
        }

        if ($branchCode === '') {
            return ['ok' => false, 'error' => 'branch_required'];
        }

        if (ctype_digit($branchCode) && isset($branches[(int) $branchCode])) {
            return [
                'ok' => true,
                'branch' => $branches[(int) $branchCode],
                'code' => $branchCode,
            ];
        }

        $needle = mb_strtolower($branchCode, 'UTF-8');

        foreach ($branches as $branch) {
            $name = mb_strtolower(trim((string) $branch->name), 'UTF-8');
            $ulid = mb_strtolower((string) $branch->ulid, 'UTF-8');

            if ($name === $needle || $ulid === $needle) {
                return [
                    'ok' => true,
                    'branch' => $branch,
                    'code' => $branchCode,
                ];
            }
        }

        return ['ok' => false, 'error' => 'invalid_branch'];
    }

    protected function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * @return array<int, Branch>
     */
    protected function loadBranches(int $companyId): array
    {
        $query = Branch::query()->orderBy('id');
        CompanyQueryScope::apply($query, $companyId);

        $branches = [];

        foreach ($query->get() as $branch) {
            $branches[(int) $branch->id] = $branch;
        }

        return $branches;
    }
}
