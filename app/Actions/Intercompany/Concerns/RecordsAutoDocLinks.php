<?php

namespace App\Actions\Intercompany\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SupplierBill;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Perkakas bersama mirror dokumen antar perusahaan (#2310): idempotensi tautan audit,
 * pemetaan ringkasan dokumen sumber/tujuan, dan resolusi cabang target.
 */
trait RecordsAutoDocLinks
{
    protected function assertNotMirrored(string $sourceType, int $sourceId, string $targetType): void
    {
        $existing = IntercompanyAutoDocLink::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('target_type', $targetType)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            throw $this->alreadyMirroredException($existing);
        }
    }

    /**
     * Dokumen sumber dengan status yang tidak boleh di-mirror ditolak 422.
     *
     * @param  list<string>  $blockedStatuses
     */
    protected function assertSourceStatusMirrorable(?string $status, array $blockedStatuses): void
    {
        if ($status !== null && in_array($status, $blockedStatuses, true)) {
            throw ApiErrorException::translated(
                422,
                'intercompany_auto_doc.source_status_invalid',
                'intercompany_auto_doc.source_status_invalid',
                ['status' => $status],
            );
        }
    }

    /**
     * Rujukan produk/satuan pada baris sumber wajib terlihat oleh perusahaan target: milik
     * perusahaan target atau baris global (`company_id` null). Pelanggaran ditolak 422.
     *
     * @param  iterable<int, Model>  $items
     */
    protected function assertItemsVisibleToCompany(iterable $items, int $companyId): void
    {
        foreach ($items as $item) {
            $productId = $item->getAttribute('product_id');

            if ($productId !== null) {
                $productCompanyId = Product::query()->whereKey((int) $productId)->value('company_id');

                if ($productCompanyId !== null && (int) $productCompanyId !== $companyId) {
                    throw ValidationException::withMessages([
                        'items' => [__('intercompany_auto_doc.product_not_visible')],
                    ]);
                }
            }

            $unitId = $item->getAttribute('unit_id');

            if ($unitId === null) {
                continue;
            }

            $unitCompanyId = Unit::query()->whereKey((int) $unitId)->value('company_id');

            if ($unitCompanyId !== null && (int) $unitCompanyId !== $companyId) {
                throw ValidationException::withMessages([
                    'items' => [__('intercompany_auto_doc.unit_not_visible')],
                ]);
            }
        }
    }

    protected function recordLink(
        IntercompanyAutoDocRule $rule,
        string $sourceType,
        int $sourceId,
        int $sourceCompanyId,
        string $targetType,
        int $targetId,
        int $targetCompanyId,
        ?int $userId,
    ): IntercompanyAutoDocLink {
        return IntercompanyAutoDocLink::query()->create([
            'rule_id' => $rule->id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_company_id' => $sourceCompanyId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_company_id' => $targetCompanyId,
            'generated_by' => $userId,
            'generated_at' => now(),
        ]);
    }

    protected function alreadyMirroredException(IntercompanyAutoDocLink $link): ApiErrorException
    {
        return ApiErrorException::translated(
            409,
            'intercompany_auto_doc.already_mirrored',
            'intercompany_auto_doc.already_mirrored',
        )->withMeta(['link' => $this->linkPayload($link)]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function linkPayload(IntercompanyAutoDocLink $link): array
    {
        $source = $this->documentSummary($link->source_type, $link->source_id);
        $target = $this->documentSummary($link->target_type, $link->target_id);
        $ruleUlid = IntercompanyAutoDocRule::query()->whereKey($link->rule_id)->value('ulid');

        return [
            'link_ulid' => $link->ulid,
            'rule_ulid' => is_string($ruleUlid) ? $ruleUlid : null,
            'source_type' => $link->source_type,
            'source_id' => $link->source_id,
            'source_ulid' => $source['ulid'] ?? null,
            'source_number' => $source['number'] ?? null,
            'target_type' => $link->target_type,
            'target_id' => $link->target_id,
            'target_ulid' => $target['ulid'] ?? null,
            'target_number' => $target['number'] ?? null,
            'target_status' => $target['status'] ?? null,
            'generated_at' => $link->generated_at->toIso8601String(),
        ];
    }

    /**
     * @return array{ulid: string|null, number: string|null, status: string|null}|null
     */
    protected function documentSummary(string $type, int $id): ?array
    {
        return match ($type) {
            IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER => $this->summaryOf(
                PurchaseOrder::query()->whereKey($id)->first(['id', 'ulid', 'po_number', 'status']),
                'po_number',
            ),
            IntercompanyAutoDocLink::SOURCE_CUSTOMER_INVOICE => $this->summaryOf(
                CustomerInvoice::query()->whereKey($id)->first(['id', 'ulid', 'invoice_number', 'status']),
                'invoice_number',
            ),
            IntercompanyAutoDocLink::TARGET_SALES_ORDER => $this->summaryOf(
                SalesOrder::query()->whereKey($id)->first(['id', 'ulid', 'order_number', 'status']),
                'order_number',
            ),
            IntercompanyAutoDocLink::TARGET_SUPPLIER_BILL => $this->summaryOf(
                SupplierBill::query()->whereKey($id)->first(['id', 'ulid', 'bill_number', 'status']),
                'bill_number',
            ),
            default => null,
        };
    }

    protected function resolveTargetBranchId(?int $branchId, int $companyId, string $errorCode): int
    {
        if ($branchId !== null) {
            return $branchId;
        }

        $fallback = Branch::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->value('id');

        if ($fallback === null) {
            throw ApiErrorException::translated(422, $errorCode, $errorCode);
        }

        return (int) $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    protected function mirrorResponse(
        IntercompanyAutoDocLink $link,
        string $sourceType,
        string $sourceUlid,
        ?string $sourceNumber,
        Model $target,
        string $targetNumberColumn,
    ): array {
        $targetNumber = $target->getAttribute($targetNumberColumn);
        $targetStatus = $target->getAttribute('status');
        $ruleUlid = IntercompanyAutoDocRule::query()->whereKey($link->rule_id)->value('ulid');

        return [
            'link_ulid' => $link->ulid,
            'rule_ulid' => is_string($ruleUlid) ? $ruleUlid : null,
            'source_type' => $sourceType,
            'source_ulid' => $sourceUlid,
            'source_number' => $sourceNumber,
            'target_type' => $link->target_type,
            'target_id' => $target->getKey(),
            'target_ulid' => $target->getAttribute('ulid'),
            'target_number' => is_string($targetNumber) ? $targetNumber : null,
            'target_status' => is_string($targetStatus) ? $targetStatus : null,
            'generated_at' => $link->generated_at->toIso8601String(),
        ];
    }

    protected function money(mixed $value): string
    {
        $text = is_string($value) || is_int($value) || is_float($value) ? (string) $value : '0';

        return bcadd($text === '' ? '0' : $text, '0', 2);
    }

    /**
     * @return array{ulid: string|null, number: string|null, status: string|null}|null
     */
    private function summaryOf(?Model $model, string $numberColumn): ?array
    {
        if ($model === null) {
            return null;
        }

        $number = $model->getAttribute($numberColumn);
        $status = $model->getAttribute('status');

        return [
            'ulid' => is_string($model->getAttribute('ulid')) ? $model->getAttribute('ulid') : null,
            'number' => is_string($number) ? $number : null,
            'status' => is_string($status) ? $status : null,
        ];
    }
}
