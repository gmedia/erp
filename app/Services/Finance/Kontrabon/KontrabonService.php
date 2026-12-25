<?php

namespace App\Services\Finance\Kontrabon;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\Kontrabon;
use App\Models\KontrabonItem;
use App\Models\SupplierBill;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mesin subledger Kontrabon / Tukar Faktur (T7B1-PR3, #1582).
 *
 * Aturan domain: TIDAK ADA posting jurnal GL. Pengakuan hanya menggeser `due_date`
 * dokumen terkait ke `agreed_due_date` (menyimpan `original_due_date` sekali) dan
 * memasang `active_kontrabon_id`; pembatalan mengembalikan `due_date` selama dokumen
 * belum diselesaikan setelah pengakuan dan belum dipindah ke kontrabon berikutnya.
 */
class KontrabonService
{
    /**
     * @var list<string>
     */
    private const RECEIVABLE_ELIGIBLE_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /**
     * @var list<string>
     */
    private const PAYABLE_ELIGIBLE_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $companyId, int $branchId, ?int $actorId = null): Kontrabon
    {
        return DB::transaction(function () use ($data, $companyId, $branchId, $actorId): Kontrabon {
            $type = (string) ($data['type'] ?? '');
            $this->assertType($type);

            $customerId = $type === Kontrabon::TYPE_RECEIVABLE ? $this->nullableInt($data['customer_id'] ?? null) : null;
            $supplierId = $type === Kontrabon::TYPE_PAYABLE ? $this->nullableInt($data['supplier_id'] ?? null) : null;
            $this->assertParty($type, $customerId, $supplierId);

            $items = $this->normalizeItems($data, $type);
            $ids = $this->assertItemsMatchType($items, $type);
            $documents = $this->loadDocuments($type, $ids, lockForUpdate: false);
            $this->assertDocumentsEligible($documents, $companyId, $branchId, $type, $customerId, $supplierId, null);

            $kontrabon = Kontrabon::query()->create([
                'kontrabon_number' => $this->generateNumber($companyId, $branchId, $type),
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'type' => $type,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'status' => Kontrabon::STATUS_DRAFT,
                'agreed_due_date' => $this->nullableDate($data['agreed_due_date'] ?? null),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actorId,
            ]);

            $this->replaceItems($kontrabon, $items);

            return $this->loadForResponse($kontrabon->fresh());
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Kontrabon $kontrabon, array $data): Kontrabon
    {
        return DB::transaction(function () use ($kontrabon, $data): Kontrabon {
            $locked = Kontrabon::query()->whereKey($kontrabon->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== Kontrabon::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'kontrabon.not_draft', 'kontrabon.not_draft');
            }

            $type = array_key_exists('type', $data) ? (string) $data['type'] : $locked->type;
            $this->assertType($type);

            $customerId = $type === Kontrabon::TYPE_RECEIVABLE
                ? $this->nullableInt(array_key_exists('customer_id', $data) ? $data['customer_id'] : $locked->customer_id)
                : null;
            $supplierId = $type === Kontrabon::TYPE_PAYABLE
                ? $this->nullableInt(array_key_exists('supplier_id', $data) ? $data['supplier_id'] : $locked->supplier_id)
                : null;
            $this->assertParty($type, $customerId, $supplierId);

            $branchId = array_key_exists('branch_id', $data) && $data['branch_id'] !== null
                ? (int) $data['branch_id']
                : (int) $locked->branch_id;
            $companyId = (int) $locked->company_id;
            $this->assertBranchInCompany($branchId, $companyId);

            $hasItems = array_key_exists('items', $data)
                || array_key_exists('customer_invoice_ids', $data)
                || array_key_exists('supplier_bill_ids', $data);

            if ($hasItems) {
                $items = $this->normalizeItems($data, $type);
                $ids = $this->assertItemsMatchType($items, $type);
            } else {
                $items = $locked->items()
                    ->get(['customer_invoice_id', 'supplier_bill_id'])
                    ->map(fn (KontrabonItem $item): array => [
                        'customer_invoice_id' => $item->customer_invoice_id,
                        'supplier_bill_id' => $item->supplier_bill_id,
                    ])
                    ->all();
                $ids = $this->assertItemsMatchType($items, $type);
            }

            $documents = $this->loadDocuments($type, $ids, lockForUpdate: false);
            $this->assertDocumentsEligible($documents, $companyId, $branchId, $type, $customerId, $supplierId, (int) $locked->id);

            $updates = [
                'branch_id' => $branchId,
                'type' => $type,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'agreed_due_date' => array_key_exists('agreed_due_date', $data)
                    ? $this->nullableDate($data['agreed_due_date'])
                    : $locked->agreed_due_date,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ];

            if (array_key_exists('status', $data) && in_array($data['status'], [Kontrabon::STATUS_DRAFT, Kontrabon::STATUS_SUBMITTED], true)) {
                $updates['status'] = $data['status'];

                if ($data['status'] === Kontrabon::STATUS_SUBMITTED && $locked->submitted_at === null) {
                    $updates['submitted_at'] = now();
                }
            }

            $locked->update($updates);

            if ($hasItems) {
                $this->replaceItems($locked, $items);
            }

            return $this->loadForResponse($locked->fresh());
        });
    }

    public function delete(Kontrabon $kontrabon): void
    {
        DB::transaction(function () use ($kontrabon): void {
            $locked = Kontrabon::query()->whereKey($kontrabon->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== Kontrabon::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'kontrabon.not_draft', 'kontrabon.not_draft');
            }

            $locked->items()->delete();
            $locked->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function acknowledge(Kontrabon $kontrabon, array $data, ?int $actorId = null): Kontrabon
    {
        return DB::transaction(function () use ($kontrabon, $data, $actorId): Kontrabon {
            $locked = Kontrabon::query()->whereKey($kontrabon->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [Kontrabon::STATUS_DRAFT, Kontrabon::STATUS_SUBMITTED], true)) {
                throw ApiErrorException::translated(422, 'kontrabon.invalid_status', 'kontrabon.invalid_status');
            }

            $items = $locked->items()
                ->get()
                ->map(fn (KontrabonItem $item): array => [
                    'customer_invoice_id' => $item->customer_invoice_id,
                    'supplier_bill_id' => $item->supplier_bill_id,
                ])
                ->all();
            $ids = $this->assertItemsMatchType($items, $locked->type);

            $documents = $this->loadDocuments($locked->type, $ids, lockForUpdate: true);
            $this->assertDocumentsEligible(
                $documents,
                (int) $locked->company_id,
                (int) $locked->branch_id,
                $locked->type,
                $this->nullableInt($locked->customer_id),
                $this->nullableInt($locked->supplier_id),
                (int) $locked->id,
            );

            $receiptDate = Carbon::parse((string) ($data['receipt_date'] ?? ''))->toDateString();
            $agreedDueDate = Carbon::parse((string) ($data['agreed_due_date'] ?? ''))->toDateString();

            foreach ($documents as $document) {
                $updates = [
                    'due_date' => $agreedDueDate,
                    'active_kontrabon_id' => $locked->id,
                ];

                if ($document->original_due_date === null) {
                    $updates['original_due_date'] = Carbon::parse((string) $document->getAttribute('due_date'))->toDateString();
                }

                $document->forceFill($updates)->save();
            }

            $locked->update([
                'status' => Kontrabon::STATUS_ACKNOWLEDGED,
                'receipt_date' => $receiptDate,
                'agreed_due_date' => $agreedDueDate,
                'recipient_name' => $data['recipient_name'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'acknowledged_at' => now(),
                'acknowledged_by' => $actorId,
            ]);

            return $this->loadForResponse($locked->fresh());
        });
    }

    public function cancel(Kontrabon $kontrabon, ?int $actorId = null): Kontrabon
    {
        return DB::transaction(function () use ($kontrabon, $actorId): Kontrabon {
            $locked = Kontrabon::query()->whereKey($kontrabon->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === Kontrabon::STATUS_COMPLETED) {
                throw ApiErrorException::translated(422, 'kontrabon.document_settled', 'kontrabon.document_settled');
            }

            if ($locked->status === Kontrabon::STATUS_CANCELLED
                || ! in_array($locked->status, [Kontrabon::STATUS_DRAFT, Kontrabon::STATUS_SUBMITTED, Kontrabon::STATUS_ACKNOWLEDGED], true)) {
                throw ApiErrorException::translated(422, 'kontrabon.not_cancellable', 'kontrabon.not_cancellable');
            }

            if ($locked->status === Kontrabon::STATUS_ACKNOWLEDGED) {
                $items = $locked->items()
                    ->get()
                    ->map(fn (KontrabonItem $item): array => [
                        'customer_invoice_id' => $item->customer_invoice_id,
                        'supplier_bill_id' => $item->supplier_bill_id,
                    ])
                    ->all();
                $ids = $this->assertItemsMatchType($items, $locked->type);
                $documents = $this->loadDocuments($locked->type, $ids, lockForUpdate: true);

                foreach ($documents as $document) {
                    if ($this->isSettledAfterAcknowledgement($document, $locked)) {
                        throw ApiErrorException::translated(422, 'kontrabon.document_settled', 'kontrabon.document_settled');
                    }
                }

                foreach ($documents as $document) {
                    if ((int) $document->getAttribute('active_kontrabon_id') !== (int) $locked->id) {
                        continue;
                    }

                    $updates = ['active_kontrabon_id' => null];
                    $originalDueDate = $document->getAttribute('original_due_date');

                    if ($originalDueDate !== null) {
                        $updates['due_date'] = Carbon::parse((string) $originalDueDate)->toDateString();
                    }

                    $document->forceFill($updates)->save();
                }
            }

            $locked->update([
                'status' => Kontrabon::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actorId,
            ]);

            return $this->loadForResponse($locked->fresh());
        });
    }

    public function complete(Kontrabon $kontrabon): Kontrabon
    {
        return DB::transaction(function () use ($kontrabon): Kontrabon {
            $locked = Kontrabon::query()->whereKey($kontrabon->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === Kontrabon::STATUS_COMPLETED) {
                return $this->loadForResponse($locked);
            }

            if ($locked->status !== Kontrabon::STATUS_ACKNOWLEDGED) {
                throw ApiErrorException::translated(422, 'kontrabon.invalid_status', 'kontrabon.invalid_status');
            }

            $this->completeIfSettled($locked);
            $locked->refresh();

            if ($locked->status !== Kontrabon::STATUS_COMPLETED) {
                throw ApiErrorException::translated(
                    422,
                    'kontrabon.documents_outstanding',
                    'kontrabon.documents_outstanding',
                );
            }

            return $this->loadForResponse($locked);
        });
    }

    public function completeIfSettledById(int $kontrabonId): void
    {
        $kontrabon = Kontrabon::query()->find($kontrabonId);

        if ($kontrabon !== null) {
            $this->completeIfSettled($kontrabon);
        }
    }

    public function completeForDocument(CustomerInvoice|SupplierBill $document): void
    {
        $activeKontrabonId = $document instanceof CustomerInvoice
            ? CustomerInvoice::query()->whereKey($document->getKey())->value('active_kontrabon_id')
            : SupplierBill::query()->whereKey($document->getKey())->value('active_kontrabon_id');

        if ($activeKontrabonId !== null) {
            $this->completeIfSettledById((int) $activeKontrabonId);
        }
    }

    public function completeIfSettled(Kontrabon $kontrabon): void
    {
        if ($kontrabon->status !== Kontrabon::STATUS_ACKNOWLEDGED) {
            return;
        }

        $items = $kontrabon->items()->get();

        if ($items->isEmpty()) {
            return;
        }

        $ids = $items
            ->map(fn (KontrabonItem $item): int => (int) ($kontrabon->type === Kontrabon::TYPE_RECEIVABLE
                ? $item->customer_invoice_id
                : $item->supplier_bill_id))
            ->values()
            ->all();

        $documents = $this->loadDocuments($kontrabon->type, $ids, lockForUpdate: false);

        $allSettled = $documents->every(fn (CustomerInvoice|SupplierBill $document): bool => $this->isFullySettled($document));

        if ($allSettled) {
            $kontrabon->update([
                'status' => Kontrabon::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $data, string $type): array
    {
        if (isset($data['items']) && is_array($data['items'])) {
            return array_values(array_map(function (mixed $item) use ($type): array {
                if (is_array($item)) {
                    return $item;
                }

                return $type === Kontrabon::TYPE_RECEIVABLE
                    ? ['customer_invoice_id' => $item]
                    : ['supplier_bill_id' => $item];
            }, $data['items']));
        }

        $flatIds = null;

        if ($type === Kontrabon::TYPE_RECEIVABLE) {
            $flatIds = $data['customer_invoice_ids'] ?? $data['invoice_ids'] ?? null;
        } else {
            $flatIds = $data['supplier_bill_ids'] ?? $data['bill_ids'] ?? null;
        }

        if (! is_array($flatIds)) {
            return [];
        }

        return array_values(array_map(
            fn (mixed $id): array => $type === Kontrabon::TYPE_RECEIVABLE
                ? ['customer_invoice_id' => $id]
                : ['supplier_bill_id' => $id],
            $flatIds,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<int>
     */
    private function assertItemsMatchType(array $items, string $type): array
    {
        if ($items === []) {
            throw ApiErrorException::translated(422, 'kontrabon.no_documents', 'kontrabon.no_documents');
        }

        $ids = [];

        foreach ($items as $item) {
            $invoiceId = $this->nullableInt($item['customer_invoice_id'] ?? null);
            $billId = $this->nullableInt($item['supplier_bill_id'] ?? null);

            if (($invoiceId === null) === ($billId === null)) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            if ($type === Kontrabon::TYPE_RECEIVABLE && $invoiceId === null) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            if ($type === Kontrabon::TYPE_PAYABLE && $billId === null) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            $ids[] = (int) ($type === Kontrabon::TYPE_RECEIVABLE ? $invoiceId : $billId);
        }

        if (count($ids) !== count(array_unique($ids))) {
            throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $ids
     * @return EloquentCollection<int, CustomerInvoice|SupplierBill>
     */
    private function loadDocuments(string $type, array $ids, bool $lockForUpdate): EloquentCollection
    {
        if ($ids === []) {
            throw ApiErrorException::translated(422, 'kontrabon.no_documents', 'kontrabon.no_documents');
        }

        $query = $type === Kontrabon::TYPE_RECEIVABLE
            ? CustomerInvoice::query()->whereIn('id', $ids)
            : SupplierBill::query()->whereIn('id', $ids);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        /** @var EloquentCollection<int, CustomerInvoice|SupplierBill> $documents */
        $documents = $query->get()->keyBy('id');

        if ($documents->count() !== count($ids)) {
            throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
        }

        return $documents;
    }

    /**
     * @param  EloquentCollection<int, CustomerInvoice|SupplierBill>  $documents
     */
    private function assertDocumentsEligible(
        EloquentCollection $documents,
        int $companyId,
        int $branchId,
        string $type,
        ?int $customerId,
        ?int $supplierId,
        ?int $kontrabonId,
    ): void {
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();
        $eligibleStatuses = $type === Kontrabon::TYPE_RECEIVABLE
            ? self::RECEIVABLE_ELIGIBLE_STATUSES
            : self::PAYABLE_ELIGIBLE_STATUSES;

        foreach ($documents as $document) {
            $documentCompanyId = $document->company_id !== null ? (int) $document->company_id : $defaultCompanyId;

            if ($documentCompanyId !== $companyId || (int) $document->branch_id !== $branchId) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            if ($type === Kontrabon::TYPE_RECEIVABLE) {
                if (! $document instanceof CustomerInvoice || (int) $document->customer_id !== $customerId) {
                    throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
                }
            } elseif (! $document instanceof SupplierBill || (int) $document->supplier_id !== $supplierId) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            if (! in_array($document->status, $eligibleStatuses, true) || bccomp((string) $document->amount_due, '0', 2) <= 0) {
                throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
            }

            if ($document->active_kontrabon_id !== null && (int) $document->active_kontrabon_id !== $kontrabonId) {
                throw ApiErrorException::translated(422, 'kontrabon.document_locked', 'kontrabon.document_locked');
            }
        }
    }

    private function isFullySettled(CustomerInvoice|SupplierBill $document): bool
    {
        if ($document->status === 'paid') {
            return true;
        }

        return bccomp((string) $document->amount_due, '0', 2) <= 0;
    }

    private function isSettledAfterAcknowledgement(CustomerInvoice|SupplierBill $document, Kontrabon $kontrabon): bool
    {
        if ($this->isFullySettled($document)) {
            return true;
        }

        $acknowledgedAt = $kontrabon->acknowledged_at;

        if ($acknowledgedAt === null) {
            return false;
        }

        if ($document instanceof CustomerInvoice) {
            return ArReceiptAllocation::query()
                ->where('customer_invoice_id', $document->id)
                ->where('created_at', '>', $acknowledgedAt)
                ->exists()
                || $document->downPaymentAllocations()->active()->where('created_at', '>', $acknowledgedAt)->exists();
        }

        return ApPaymentAllocation::query()
            ->where('supplier_bill_id', $document->id)
            ->where('created_at', '>', $acknowledgedAt)
            ->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function replaceItems(Kontrabon $kontrabon, array $items): void
    {
        $kontrabon->items()->delete();

        foreach ($items as $item) {
            KontrabonItem::query()->create([
                'kontrabon_id' => $kontrabon->id,
                'customer_invoice_id' => $this->nullableInt($item['customer_invoice_id'] ?? null),
                'supplier_bill_id' => $this->nullableInt($item['supplier_bill_id'] ?? null),
            ]);
        }
    }

    private function generateNumber(int $companyId, int $branchId, string $type): string
    {
        $prefix = $type === Kontrabon::TYPE_RECEIVABLE ? 'KTR-AR' : 'KTR-AP';
        $base = sprintf('%s-%s-%d-', $prefix, now()->format('Ym'), $branchId);

        $last = Kontrabon::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('kontrabon_number', 'like', $base . '%')
            ->orderByDesc('kontrabon_number')
            ->value('kontrabon_number');

        $sequence = 1;

        if (is_string($last) && preg_match('/-(\d+)$/', $last, $matches) === 1) {
            $sequence = (int) $matches[1] + 1;
        }

        return $base . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, Kontrabon::TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => __('kontrabon.type_invalid'),
            ]);
        }
    }

    private function assertParty(string $type, ?int $customerId, ?int $supplierId): void
    {
        if ($type === Kontrabon::TYPE_RECEIVABLE && $customerId === null) {
            throw ValidationException::withMessages([
                'customer_id' => __('kontrabon.customer_required'),
            ]);
        }

        if ($type === Kontrabon::TYPE_PAYABLE && $supplierId === null) {
            throw ValidationException::withMessages([
                'supplier_id' => __('kontrabon.supplier_required'),
            ]);
        }
    }

    private function assertBranchInCompany(int $branchId, int $companyId): void
    {
        $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');

        if ($branchCompanyId !== null && (int) $branchCompanyId !== $companyId) {
            throw ApiErrorException::translated(422, 'kontrabon.document_ineligible', 'kontrabon.document_ineligible');
        }
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? (int) $value : null;
    }

    private function nullableDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? Carbon::parse((string) $value)->toDateString() : null;
    }

    private function loadForResponse(Kontrabon $kontrabon): Kontrabon
    {
        return $kontrabon->loadCount('items')->load(Kontrabon::RESOURCE_RELATIONS);
    }
}
