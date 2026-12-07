<?php

namespace App\Actions\Subscriptions;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Models\CustomerSubscription;
use App\Models\DocumentSequence;
use Illuminate\Support\Carbon;

/**
 * Nomor langganan `SUB-YYYY-NNNN` (T4A-PR2a, #1079): counter tahunan atomik lewat `DocumentSequence`.
 *
 * Definisi default (global, reset yearly, padding 4) dibuat on-demand; definisi khusus cabang yang
 * dikonfigurasi admin tetap diutamakan oleh GenerateDocumentNumberAction. Counter disinkronkan dengan
 * nomor `SUB-YYYY-*` tertinggi yang sudah ada agar tidak menerbitkan nomor ganda (1062).
 */
class GenerateSubscriptionNumberAction
{
    public const DOCUMENT_TYPE = 'customer_subscription';

    public const PREFIX = 'SUB';

    private const FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const PADDING = 4;

    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly EnsureDefaultDocumentSequenceAction $defaults,
        private readonly SyncYearlyDocumentCounterAction $syncCounter,
    ) {}

    public function execute(?int $branchId, Carbon $date, ?int $companyId = null): string
    {
        $resolvedCompanyId = $this->defaults->execute(
            documentType: self::DOCUMENT_TYPE,
            companyId: $companyId ?? DocumentSequence::DEFAULT_COMPANY_ID,
            prefix: self::PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            branchId: $branchId,
        );

        $this->syncCounter->execute(
            companyId: $resolvedCompanyId,
            documentType: self::DOCUMENT_TYPE,
            prefix: self::PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            date: $date,
            modelClass: CustomerSubscription::class,
            numberColumn: 'subscription_number',
        );

        return $this->numbers->execute(
            documentType: self::DOCUMENT_TYPE,
            branchId: $branchId,
            date: $date,
            companyId: $resolvedCompanyId,
        );
    }
}
