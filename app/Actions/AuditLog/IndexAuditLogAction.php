<?php

namespace App\Actions\AuditLog;

use App\Actions\Concerns\InteractsWithAuditTrailIndex;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuditLogs\IndexAuditLogRequest;
use App\Models\ApiKey;
use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BpaRule;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\CreditNote;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\DeliveryOrder;
use App\Models\EmployeeHrProfile;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PeriodClosing;
use App\Models\PortalAccount;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WithholdingTaxSlip;
use App\Support\Company\DocumentCompanyQueryScope;
use App\Support\Company\UserCompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Spatie\Activitylog\Models\Activity;

class IndexAuditLogAction
{
    use InteractsWithAuditTrailIndex;

    /**
     * Data ber-audit yang punya perusahaan: riwayatnya mengikuti perusahaan data itu, siapa pun yang mengubahnya.
     * Data bersama (akun, tahun fiskal, pengaturan, perusahaan, konsolidasi) tidak didaftarkan, jadi riwayatnya mengikuti
     * pelakunya. Model baru yang memakai LogsFinancialActivity dijaga AuditLogCompanyScopeTest.
     *
     * @var list<class-string<Model>>
     */
    public const COMPANY_SUBJECT_TYPES = [
        ApiKey::class,
        ApPayment::class,
        ArReceipt::class,
        BomHeader::class,
        BomVersion::class,
        BpaRule::class,
        CoretaxExportBatch::class,
        CoretaxExportTemplate::class,
        CreditNote::class,
        CustomerDownPayment::class,
        CustomerDownPaymentAllocation::class,
        CustomerInvoice::class,
        CustomerSubscription::class,
        DeliveryOrder::class,
        EmployeeHrProfile::class,
        IntercompanyTransaction::class,
        JournalEntry::class,
        JournalEntryLine::class,
        PayrollItem::class,
        PayrollRun::class,
        PeriodClosing::class,
        ProductionOrder::class,
        ProductLot::class,
        Project::class,
        ProjectMember::class,
        ProjectMilestone::class,
        ProjectRevenueRecognition::class,
        ProjectTask::class,
        ProjectTimesheet::class,
        SalesOrder::class,
        SalesQuotation::class,
        SalesReturn::class,
        SubscriptionBillingRecord::class,
        SubscriptionPlan::class,
        SupplierBill::class,
        TaxGroup::class,
        TaxInvoice::class,
        TaxRule::class,
        User::class,
        WebhookEndpoint::class,
        WithholdingTaxSlip::class,
    ];

    public function execute(IndexAuditLogRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $query = Activity::query()->with('causer');
        $this->applyCreatedAtDateRange($request, $query);

        if ($request->filled('log_name')) {
            $query->where('log_name', $request->log_name);
        }

        if ($request->filled('event')) {
            $query->where('event', $request->event);
        }

        if ($request->filled('subject_type')) {
            // Nama singkat (mis. "JournalEntry") dicocokkan sebagai substring;
            // FQCN penuh dicocokkan persis karena backslash adalah escape LIKE MySQL.
            $subjectType = $request->subject_type;

            if (str_contains($subjectType, '\\')) {
                $query->where('subject_type', $subjectType);
            } else {
                $query->where('subject_type', 'like', '%' . $subjectType);
            }
        }

        if ($request->filled('causer_id')) {
            $query->where('causer_id', $request->causer_id);
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';

            $query->where(function (Builder $q) use ($search) {
                $q->where('description', 'like', $search)
                    ->orWhere('subject_id', 'like', $search);
            });
        }

        $this->applyUserSortableOrdering(
            $request,
            $query,
            'activity_log',
            'causer_id',
            'activity_log.causer_id',
        );

        return $companyId === null
            ? $this->exportOrPaginate($request, $query)
            : $this->exportOrPaginateCompany($request, $query, $companyId);
    }

    /**
     * Baris dengan `company_id` hanya milik perusahaan itu, termasuk setelah datanya dihapus. Baris NULL (dicatat sebelum
     * #2017 dan pemiliknya tidak bisa dibuktikan, atau tipe di LogCompanyActivityAction::UNRECORDED_SUBJECT_TYPES) memakai
     * aturan lama: perusahaan datanya sekarang, lalu perusahaan pelakunya. NULL tidak pernah berarti "semua perusahaan".
     *
     * Keduanya dibaca terpisah karena masing-masing sudah urut di indeks (company_id, created_at). Bila digabung dengan OR,
     * MariaDB membaca dan mengurutkan semua baris perusahaan untuk satu halaman.
     *
     * @param  Builder<Activity>  $query  sudah difilter dan diurutkan, belum dibatasi perusahaan
     */
    private function exportOrPaginateCompany(IndexAuditLogRequest $request, Builder $query, int $companyId): LengthAwarePaginator|Collection
    {
        $recorded = (clone $query)->where('activity_log.company_id', $companyId);
        $unrecorded = (clone $query)->whereNull('activity_log.company_id');
        DocumentCompanyQueryScope::apply($unrecorded, $companyId, 'subject', $this->limitToCauserCompany(...), self::COMPANY_SUBJECT_TYPES);

        if ($request->boolean('export')) {
            return $this->limitToRows($query, $recorded, $unrecorded)->get();
        }

        $total = $recorded->toBase()->getCountForPagination() + $unrecorded->toBase()->getCountForPagination();
        $perPage = (int) $request->get('per_page') ?: 15;
        $page = Paginator::resolveCurrentPage();
        // Baris di halaman ini tidak mungkin lebih jauh dari urutan ini di masing-masing bagian.
        $lastRow = min($page * $perPage, $total);

        return $this->limitToRows($query, $recorded->limit($lastRow), $unrecorded->limit($lastRow))
            ->paginate($perPage, ['*'], 'page', $page, $total)
            ->withQueryString();
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  Builder<Activity>  $recorded
     * @param  Builder<Activity>  $unrecorded
     * @return Builder<Activity>
     */
    private function limitToRows(Builder $query, Builder $recorded, Builder $unrecorded): Builder
    {
        $rows = $recorded->select('activity_log.id')->unionAll($unrecorded->select('activity_log.id'));

        return $query->select('activity_log.*')->joinSub($rows, 'company_rows', 'company_rows.id', '=', 'activity_log.id');
    }

    /**
     * Untuk baris yang datanya sudah tidak ada atau tidak punya perusahaan. Pelakunya user, atau akun portal
     * pelanggan/vendor. Baris tanpa pelaku, termasuk yang akunnya sudah dihapus, milik perusahaan default.
     *
     * @param  Builder<Activity>  $query
     */
    private function limitToCauserCompany(Builder $query, int $companyId): void
    {
        // Tipe wajib ikut dicocokkan: id akun portal bisa sama dengan id user perusahaan lain.
        $query->where(fn (Builder $user) => $user
            ->where('activity_log.causer_type', User::class)
            ->whereIn('activity_log.causer_id', UserCompanyQueryScope::userIds($companyId)));

        $query->orWhere(fn (Builder $portal) => $portal
            ->where('activity_log.causer_type', PortalAccount::class)
            ->whereIn('activity_log.causer_id', PortalAccount::query()->select('id')->where('company_id', $companyId)));

        if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
            $query->orWhereNull('activity_log.causer_type')
                ->orWhereNotIn('activity_log.causer_type', [User::class, PortalAccount::class])
                ->orWhereDoesntHaveMorph('causer', [User::class, PortalAccount::class]);
        }
    }
}
