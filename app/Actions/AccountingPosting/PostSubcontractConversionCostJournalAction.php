<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\SubcontractOrder;

/**
 * Jurnal biaya konversi penerimaan barang jadi subkontrak (T6B-PR6, #1344):
 *
 *   DR Persediaan barang jadi (11300) = biaya konversi penerimaan
 *   CR Work in Process (11320)        = biaya konversi penerimaan
 *
 * Seluruh nilai BCMath skala 2; total debit selalu sama dengan total kredit. Biaya nol tidak
 * menghasilkan jurnal (null). Akun WIP memakai setting `manufacturing_wip_account_id` dengan
 * fallback kode 11320 yang sudah ada di COA manufaktur — tidak menebak akun dan tidak memposting
 * ke akun kelompok.
 */
class PostSubcontractConversionCostJournalAction
{
    public const FINISHED_GOODS_ACCOUNT_CODE = PostProductionWipJournalAction::INVENTORY_ACCOUNT_CODE;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(GoodsReceipt $goodsReceipt, SubcontractOrder $order): ?JournalEntry
    {
        $conversionCost = bcadd((string) $goodsReceipt->subcontract_conversion_cost, '0', 2);

        if (bccomp($conversionCost, '0', 2) <= 0) {
            return null;
        }

        $entryDate = $goodsReceipt->receipt_date->toDateString();
        $coaVersion = $this->resolveControlAccount->resolveVersion($entryDate);
        $finishedGoods = $this->resolveControlAccount->execute(self::FINISHED_GOODS_ACCOUNT_CODE, $entryDate);
        $wip = $this->resolveControlAccount->resolveSettingAccount(
            PostProductionWipJournalAction::WIP_SETTING_KEY,
            PostProductionWipJournalAction::WIP_FALLBACK_CODE,
            $coaVersion->id,
        );

        $memo = "Subcontract receipt {$goodsReceipt->gr_number}";
        $zero = '0.00';

        return $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $goodsReceipt->gr_number,
            'description' => "Subcontract conversion {$order->order_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => GoodsReceipt::class,
            'source_id' => $goodsReceipt->id,
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'lines' => [
                ['account_id' => $finishedGoods->id, 'debit' => $conversionCost, 'credit' => $zero, 'memo' => $memo],
                ['account_id' => $wip->id, 'debit' => $zero, 'credit' => $conversionCost, 'memo' => $memo],
            ],
        ]);
    }
}
