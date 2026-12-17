<?php

namespace Database\Seeders;

use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Branch;
use App\Models\Company;
use App\Models\SalesOrder;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\Bpa\BpaActionExecutor;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data awal Visual BPA Rules (T8B-BPA3, #1644).
 *
 * Mengisi empat aturan produksi pada perusahaan default (tiga aktif, satu nonaktif)
 * beserta riwayat eksekusi pada status `executed`, `skipped_conditions`, dan
 * `skipped_hop_guard`. Hanya menulis tabel `bpa_rules` dan `bpa_rule_executions`;
 * tidak membuat faktur, pesanan, atau jurnal baru.
 *
 * Idempoten lewat kunci alami `(company_id, name)` untuk aturan dan
 * `(bpa_rule_id, event_idempotency_key)` untuk eksekusi.
 */
class DemoBpaRulesSeeder extends Seeder
{
    /**
     * @var list<array{name: string, description: string, event_name: string, conditions_json: array<string, mixed>, actions_json: list<array<string, string>>, priority: int, is_active: bool, branch: string|null}>
     */
    private const RULES = [
        [
            'name' => 'Notifikasi Faktur Pemasok Bernilai Besar',
            'description' => 'Memberi tahu tim keuangan saat faktur pemasok terkonfirmasi melebihi Rp50.000.000.',
            'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            'conditions_json' => [
                'all' => [
                    ['field' => 'grand_total', 'operator' => 'gt', 'value' => 50000000],
                ],
            ],
            'actions_json' => [
                [
                    'type' => BpaActionExecutor::TYPE_IN_APP,
                    'title' => 'Faktur pemasok di atas Rp50 juta',
                    'message' => 'Periksa faktur pemasok bernilai besar sebelum jatuh tempo pembayaran.',
                ],
                [
                    'type' => BpaActionExecutor::TYPE_NOTE,
                    'note' => 'Konfirmasi jadwal pembayaran faktur pemasok bernilai besar kepada tim utang usaha.',
                ],
            ],
            'priority' => 10,
            'is_active' => true,
            'branch' => null,
        ],
        [
            'name' => 'Eskalasi Persediaan di Bawah Titik Pesan Ulang',
            'description' => 'Mengirim notifikasi ke tim gudang ketika stok tersedia turun di bawah ambang pengisian ulang.',
            'event_name' => WebhookEvents::STOCK_BELOW_REORDER,
            'conditions_json' => [
                'all' => [
                    ['field' => 'available_qty', 'operator' => 'lt', 'value' => 5],
                ],
            ],
            'actions_json' => [
                [
                    'type' => BpaActionExecutor::TYPE_IN_APP,
                    'title' => 'Persediaan menipis',
                    'message' => 'Segera terbitkan pesanan pembelian untuk produk dengan stok tersedia di bawah ambang.',
                ],
            ],
            'priority' => 20,
            'is_active' => true,
            'branch' => 'head_office',
        ],
        [
            'name' => 'Peringatan Varians 3-Way Match',
            'description' => 'Mencatat tindak lanjut dan notifikasi untuk selisih 3-way match antara faktur pemasok, pesanan pembelian, dan penerimaan barang.',
            'event_name' => WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION,
            'conditions_json' => [
                'any' => [
                    ['field' => 'variance_amount', 'operator' => 'gt', 'value' => 1000000],
                    ['field' => 'variance_quantity', 'operator' => 'gt', 'value' => 0],
                ],
            ],
            'actions_json' => [
                [
                    'type' => BpaActionExecutor::TYPE_IN_APP,
                    'title' => 'Selisih 3-way match',
                    'message' => 'Faktur pemasok memiliki varians yang memerlukan peninjauan tim pengadaan.',
                ],
                [
                    'type' => BpaActionExecutor::TYPE_NOTE,
                    'note' => 'Tindak lanjuti selisih 3-way match antara faktur pemasok, pesanan pembelian, dan penerimaan barang.',
                ],
            ],
            'priority' => 15,
            'is_active' => true,
            'branch' => null,
        ],
        [
            'name' => 'Tindak Lanjut Pesanan Penjualan Terkonfirmasi',
            'description' => 'Menyiapkan tindak lanjut pesanan penjualan terkonfirmasi bernilai besar; dinonaktifkan sementara selama periode tutup buku pengiriman.',
            'event_name' => WebhookEvents::SALES_ORDER_CONFIRMED,
            'conditions_json' => [
                'all' => [
                    ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'],
                    ['field' => 'grand_total', 'operator' => 'gte', 'value' => 25000000],
                ],
            ],
            'actions_json' => [
                [
                    'type' => BpaActionExecutor::TYPE_EMAIL,
                    'subject' => 'Pesanan penjualan terkonfirmasi',
                    'message' => 'Pesanan penjualan bernilai besar telah terkonfirmasi dan siap dijadwalkan pengirimannya.',
                ],
                [
                    'type' => BpaActionExecutor::TYPE_NOTE,
                    'note' => 'Jadwalkan konfirmasi jadwal pengiriman dengan pelanggan untuk pesanan penjualan bernilai besar.',
                ],
            ],
            'priority' => 30,
            'is_active' => false,
            'branch' => null,
        ],
    ];

    /**
     * @var list<array{rule: string, event_name: string, event_idempotency_key: string, subject_type: class-string|null, subject_ulid: string|null, status: string, actions_summary_json: mixed, error_message: string|null, hours_ago: int}>
     */
    private const EXECUTIONS = [
        [
            'rule' => 'Notifikasi Faktur Pemasok Bernilai Besar',
            'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            'event_idempotency_key' => 'supplier_bill.confirmed:01JQZ8R2K4M6N8P0Q2R4S6T8V0',
            'subject_type' => SupplierBill::class,
            'subject_ulid' => '01JQZ8R2K4M6N8P0Q2R4S6T8W1',
            'status' => BpaRuleExecution::STATUS_EXECUTED,
            'actions_summary_json' => [
                ['type' => BpaActionExecutor::TYPE_IN_APP, 'status' => 'executed', 'recipients' => 3, 'created' => 3],
                ['type' => BpaActionExecutor::TYPE_NOTE, 'status' => 'logged', 'tag' => 'bpa.follow_up_note'],
            ],
            'error_message' => null,
            'hours_ago' => 6,
        ],
        [
            'rule' => 'Notifikasi Faktur Pemasok Bernilai Besar',
            'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            'event_idempotency_key' => 'supplier_bill.confirmed:01JQZ8R2K4M6N8P0Q2R4S6T8V2',
            'subject_type' => SupplierBill::class,
            'subject_ulid' => '01JQZ8R2K4M6N8P0Q2R4S6T8W2',
            'status' => BpaRuleExecution::STATUS_SKIPPED_CONDITIONS,
            'actions_summary_json' => null,
            'error_message' => null,
            'hours_ago' => 30,
        ],
        [
            'rule' => 'Eskalasi Persediaan di Bawah Titik Pesan Ulang',
            'event_name' => WebhookEvents::STOCK_BELOW_REORDER,
            'event_idempotency_key' => 'stock.below_reorder:01JQZ8R2K4M6N8P0Q2R4S6T8V3',
            'subject_type' => null,
            'subject_ulid' => null,
            'status' => BpaRuleExecution::STATUS_EXECUTED,
            'actions_summary_json' => [
                ['type' => BpaActionExecutor::TYPE_IN_APP, 'status' => 'executed', 'recipients' => 2, 'created' => 2],
            ],
            'error_message' => null,
            'hours_ago' => 18,
        ],
        [
            'rule' => 'Peringatan Varians 3-Way Match',
            'event_name' => WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION,
            'event_idempotency_key' => 'supplier_bill.match_exception:01JQZ8R2K4M6N8P0Q2R4S6T8V4',
            'subject_type' => SupplierBill::class,
            'subject_ulid' => '01JQZ8R2K4M6N8P0Q2R4S6T8W4',
            'status' => BpaRuleExecution::STATUS_SKIPPED_HOP_GUARD,
            'actions_summary_json' => ['hop_depth' => 1],
            'error_message' => null,
            'hours_ago' => 3,
        ],
        [
            'rule' => 'Peringatan Varians 3-Way Match',
            'event_name' => WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION,
            'event_idempotency_key' => 'supplier_bill.match_exception:01JQZ8R2K4M6N8P0Q2R4S6T8V5',
            'subject_type' => SupplierBill::class,
            'subject_ulid' => '01JQZ8R2K4M6N8P0Q2R4S6T8W5',
            'status' => BpaRuleExecution::STATUS_EXECUTED,
            'actions_summary_json' => [
                ['type' => BpaActionExecutor::TYPE_IN_APP, 'status' => 'executed', 'recipients' => 4, 'created' => 4],
                ['type' => BpaActionExecutor::TYPE_NOTE, 'status' => 'logged', 'tag' => 'bpa.follow_up_note'],
            ],
            'error_message' => null,
            'hours_ago' => 12,
        ],
        [
            'rule' => 'Tindak Lanjut Pesanan Penjualan Terkonfirmasi',
            'event_name' => WebhookEvents::SALES_ORDER_CONFIRMED,
            'event_idempotency_key' => 'sales_order.confirmed:01JQZ8R2K4M6N8P0Q2R4S6T8V6',
            'subject_type' => SalesOrder::class,
            'subject_ulid' => '01JQZ8R2K4M6N8P0Q2R4S6T8W6',
            'status' => BpaRuleExecution::STATUS_SKIPPED_CONDITIONS,
            'actions_summary_json' => null,
            'error_message' => null,
            'hours_ago' => 48,
        ],
    ];

    public function run(): void
    {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();

        if ($company === null) {
            return;
        }

        $headOfficeRaw = Branch::query()
            ->where('company_id', $company->id)
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->value('id');
        $headOfficeId = $headOfficeRaw === null ? null : (int) $headOfficeRaw;
        $userRaw = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');
        $userId = $userRaw === null ? null : (int) $userRaw;

        DB::transaction(function () use ($company, $headOfficeId, $userId): void {
            $rules = [];

            foreach (self::RULES as $definition) {
                $branchId = $definition['branch'] === 'head_office' ? $headOfficeId : null;
                $rules[$definition['name']] = BpaRule::query()->updateOrCreate(
                    ['company_id' => $company->id, 'name' => $definition['name']],
                    [
                        'branch_id' => $branchId,
                        'description' => $definition['description'],
                        'event_name' => $definition['event_name'],
                        'conditions_json' => $definition['conditions_json'],
                        'actions_json' => $definition['actions_json'],
                        'priority' => $definition['priority'],
                        'is_active' => $definition['is_active'],
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ],
                );
            }

            foreach (self::EXECUTIONS as $row) {
                $rule = $rules[$row['rule']] ?? null;

                if ($rule === null) {
                    continue;
                }

                $executedAt = Carbon::now()->subHours($row['hours_ago']);
                $execution = BpaRuleExecution::query()->updateOrCreate(
                    [
                        'bpa_rule_id' => $rule->id,
                        'event_idempotency_key' => $row['event_idempotency_key'],
                    ],
                    [
                        'company_id' => $company->id,
                        'event_name' => $row['event_name'],
                        'subject_type' => $row['subject_type'],
                        'subject_ulid' => $row['subject_ulid'],
                        'status' => $row['status'],
                        'actions_summary_json' => $row['actions_summary_json'],
                        'error_message' => $row['error_message'],
                        'executed_at' => $executedAt,
                    ],
                );

                if ($execution->wasRecentlyCreated) {
                    $execution->forceFill([
                        'created_at' => $executedAt,
                        'updated_at' => $executedAt,
                    ])->saveQuietly();
                }
            }
        });
    }
}
