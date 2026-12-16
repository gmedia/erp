<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo CRM Omnichannel (T6C-CRM-PR1..4, #1464; issue #1520).
 *
 * - Idempoten: kanal dikunci pada (perusahaan, nama), percakapan pada (kanal, contact_handle),
 *   dan pesan pada (percakapan, external_message_id). Menjalankan ulang seeder tidak menambah baris.
 * - Perusahaan dan cabang diturunkan dari karyawan jangkar (`EMP-000001`), bukan di-hardcode.
 *   Tidak ada nama brand, domain, atau tenant (Rule 0). Email memakai domain `example.com`.
 * - Kredensial kanal hanya berisi nilai placeholder yang disimpan terenkripsi oleh cast model,
 *   bukan kredensial penyedia nyata. `credentials` tidak pernah ikut serialisasi API.
 * - Nilai operasional realistis: kanal WhatsApp dan Email (aktif serta nonaktif), percakapan
 *   pada seluruh status (`open`, `pending`, `closed`), dan pesan masuk/keluar dengan waktu
 *   serta isi percakapan berbahasa Indonesia. Percakapan ditautkan ke prospek, peluang, atau
 *   pelanggan CRM yang sudah ada pada cabang yang sama.
 *
 * Dijalankan SETELAH master, pengguna demo, pelanggan, dan `CrmDemoSeeder`.
 */
class DemoOmnichannelSeeder extends Seeder
{
    /** Karyawan acuan untuk menemukan perusahaan demo aktif. */
    private const COMPANY_ANCHOR_CODE = 'EMP-000001';

    /**
     * Kanal omnichannel demo. `branch_name` null berarti memakai cabang kedua (bila ada).
     *
     * @var list<array{
     *     name: string,
     *     channel_type: string,
     *     branch_name: string|null,
     *     credentials: array<string, string>,
     *     config: array<string, string>,
     *     is_active: bool
     * }>
     */
    private const CHANNELS = [
        [
            'name' => 'WhatsApp Resmi Penjualan',
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'branch_name' => DemoMasterData::BRANCH_HEAD_OFFICE,
            'credentials' => [
                'phone_number_id' => '102938475610293',
                'access_token' => 'ubah-access-token-whatsapp-2027',
                'app_secret' => 'ubah-app-secret-whatsapp-2027',
            ],
            'config' => [
                'provider' => 'cloud_api',
                'api_version' => 'v20.0',
                'display_phone_number' => '+62 21 5550 1188',
            ],
            'is_active' => true,
        ],
        [
            'name' => 'Email Layanan Pelanggan',
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
            'branch_name' => DemoMasterData::BRANCH_HEAD_OFFICE,
            'credentials' => [
                'smtp_host' => 'smtp.example.com',
                'smtp_username' => 'layanan@example.com',
                'smtp_password' => 'ubah-smtp-password-layanan-2027',
                'webhook_secret' => 'whsec_7d3e9a1c5b8f2046',
            ],
            'config' => [
                'provider' => 'smtp',
                'from_address' => 'layanan@example.com',
                'from_name' => 'Layanan Pelanggan',
                'default_subject' => 'Balasan Layanan Pelanggan',
            ],
            'is_active' => true,
        ],
        [
            'name' => 'Email Arsip Pemasaran',
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
            'branch_name' => null,
            'credentials' => [
                'smtp_host' => 'smtp.example.com',
                'smtp_username' => 'pemasaran@example.com',
                'smtp_password' => 'ubah-smtp-password-pemasaran-2027',
                'webhook_secret' => 'whsec_1f6a8c2d9e4b7053',
            ],
            'config' => [
                'provider' => 'smtp',
                'from_address' => 'pemasaran@example.com',
                'from_name' => 'Pemasaran',
                'default_subject' => 'Balasan Pemasaran',
            ],
            'is_active' => false,
        ],
    ];

    /**
     * Percakapan demo pada seluruh status yang didukung model (`open`, `pending`, `closed`).
     *
     * @var list<array{
     *     channel_name: string,
     *     contact_name: string,
     *     contact_handle: string,
     *     status: string,
     *     unread_count: int,
     *     assignee_index: int,
     *     lead_index: int|null,
     *     opportunity_index: int|null,
     *     customer_index: int|null,
     *     messages: list<array{
     *         direction: string,
     *         sender_name: string,
     *         sender_handle: string|null,
     *         body: string,
     *         external_message_id: string,
     *         metadata: array<string, string>|null,
     *         sent_at: string
     *     }>
     * }>
     */
    private const CONVERSATIONS = [
        [
            'channel_name' => 'WhatsApp Resmi Penjualan',
            'contact_name' => 'Budi Santoso',
            'contact_handle' => '6281234567890',
            'status' => OmnichannelConversation::STATUS_OPEN,
            'unread_count' => 1,
            'assignee_index' => 0,
            'lead_index' => 0,
            'opportunity_index' => 0,
            'customer_index' => null,
            'messages' => [
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Budi Santoso',
                    'sender_handle' => '6281234567890',
                    'body' => 'Selamat pagi, apakah kursi kerja ergonomis masih tersedia? Kami membutuhkan 12 unit untuk kantor cabang baru.',
                    'external_message_id' => 'wamid.8f3a2c1d9e7b4a60',
                    'metadata' => ['provider' => 'cloud_api', 'message_type' => 'text'],
                    'sent_at' => '2026-12-15 09:12:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                    'sender_name' => 'Rina Kartika',
                    'sender_handle' => null,
                    'body' => 'Selamat pagi, stok tersedia. Saya kirimkan penawaran harga dan estimasi pengiriman hari ini.',
                    'external_message_id' => 'wamid.2b7c9d4e6f1a8c35',
                    'metadata' => ['provider' => 'cloud_api', 'status' => 'sent'],
                    'sent_at' => '2026-12-15 09:20:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Budi Santoso',
                    'sender_handle' => '6281234567890',
                    'body' => 'Terima kasih, mohon cantumkan ongkos kirim ke lokasi cabang kami di Bandung.',
                    'external_message_id' => 'wamid.5d1e8f2a7c9b3e41',
                    'metadata' => ['provider' => 'cloud_api', 'message_type' => 'text'],
                    'sent_at' => '2026-12-15 10:42:00',
                ],
            ],
        ],
        [
            'channel_name' => 'WhatsApp Resmi Penjualan',
            'contact_name' => 'Siti Rahayu',
            'contact_handle' => '6281298765432',
            'status' => OmnichannelConversation::STATUS_PENDING,
            'unread_count' => 0,
            'assignee_index' => 1,
            'lead_index' => null,
            'opportunity_index' => null,
            'customer_index' => 0,
            'messages' => [
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Siti Rahayu',
                    'sender_handle' => '6281298765432',
                    'body' => 'Halo, saya ingin menanyakan status pengiriman pesanan nomor SO-2026-000123.',
                    'external_message_id' => 'wamid.7a2c4e6f8b1d3a55',
                    'metadata' => ['provider' => 'cloud_api', 'message_type' => 'text'],
                    'sent_at' => '2026-12-14 14:05:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                    'sender_name' => 'Admin User',
                    'sender_handle' => null,
                    'body' => 'Pesanan sedang diproses di gudang dan dijadwalkan berangkat besok pagi. Nomor resi akan kami kirim setelah serah terima.',
                    'external_message_id' => 'wamid.9c4d1f7e2a8b6d40',
                    'metadata' => ['provider' => 'cloud_api', 'status' => 'sent'],
                    'sent_at' => '2026-12-14 14:18:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Siti Rahayu',
                    'sender_handle' => '6281298765432',
                    'body' => 'Baik, terima kasih atas informasinya. Saya tunggu nomor resinya.',
                    'external_message_id' => 'wamid.1e5b8c3f9a7d2e66',
                    'metadata' => ['provider' => 'cloud_api', 'message_type' => 'text'],
                    'sent_at' => '2026-12-14 15:02:00',
                ],
            ],
        ],
        [
            'channel_name' => 'Email Layanan Pelanggan',
            'contact_name' => 'Dewi Lestari',
            'contact_handle' => 'dewi.lestari@example.com',
            'status' => OmnichannelConversation::STATUS_CLOSED,
            'unread_count' => 0,
            'assignee_index' => 2,
            'lead_index' => null,
            'opportunity_index' => 1,
            'customer_index' => 1,
            'messages' => [
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Dewi Lestari',
                    'sender_handle' => 'dewi.lestari@example.com',
                    'body' => 'Selamat pagi, kami membutuhkan penawaran resmi untuk perpanjangan layanan dukungan tahunan.',
                    'external_message_id' => '<MSG-20261213-0001@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'subject' => 'Permintaan penawaran perpanjangan layanan',
                        'message_id' => 'MSG-20261213-0001@example.com',
                    ],
                    'sent_at' => '2026-12-13 08:30:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                    'sender_name' => 'Hendra Wijaya',
                    'sender_handle' => null,
                    'body' => 'Selamat pagi, terlampir penawaran resmi untuk perpanjangan layanan dukungan tahunan. Silakan ditinjau dan kami siap membantu jika ada pertanyaan.',
                    'external_message_id' => '<MSG-20261213-0002@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'status' => 'sent',
                        'subject' => 'Balasan: Permintaan penawaran perpanjangan layanan',
                    ],
                    'sent_at' => '2026-12-13 10:15:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Dewi Lestari',
                    'sender_handle' => 'dewi.lestari@example.com',
                    'body' => 'Terima kasih, penawaran sudah kami terima dan sedang kami tinjau bersama tim keuangan.',
                    'external_message_id' => '<MSG-20261213-0003@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'subject' => 'Re: Balasan: Permintaan penawaran perpanjangan layanan',
                        'message_id' => 'MSG-20261213-0003@example.com',
                    ],
                    'sent_at' => '2026-12-13 11:02:00',
                ],
            ],
        ],
        [
            'channel_name' => 'Email Layanan Pelanggan',
            'contact_name' => 'Agus Setiawan',
            'contact_handle' => 'agus.setiawan@example.com',
            'status' => OmnichannelConversation::STATUS_OPEN,
            'unread_count' => 1,
            'assignee_index' => 3,
            'lead_index' => 1,
            'opportunity_index' => null,
            'customer_index' => null,
            'messages' => [
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Agus Setiawan',
                    'sender_handle' => 'agus.setiawan@example.com',
                    'body' => 'Halo, kami ingin menjadwalkan demonstrasi produk untuk tim operasional minggu depan.',
                    'external_message_id' => '<MSG-20261215-0001@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'subject' => 'Permintaan jadwal demonstrasi produk',
                        'message_id' => 'MSG-20261215-0001@example.com',
                    ],
                    'sent_at' => '2026-12-15 13:20:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
                    'sender_name' => 'Dewi Anggraini',
                    'sender_handle' => null,
                    'body' => 'Halo, demonstrasi dapat kami jadwalkan Selasa atau Rabu minggu depan pukul 10.00. Mohon informasikan tanggal yang paling sesuai.',
                    'external_message_id' => '<MSG-20261215-0002@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'status' => 'sent',
                        'subject' => 'Balasan: Permintaan jadwal demonstrasi produk',
                    ],
                    'sent_at' => '2026-12-15 14:05:00',
                ],
                [
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => 'Agus Setiawan',
                    'sender_handle' => 'agus.setiawan@example.com',
                    'body' => 'Selasa pukul 10.00 sesuai, mohon kirimkan tautan rapatnya.',
                    'external_message_id' => '<MSG-20261215-0003@example.com>',
                    'metadata' => [
                        'provider' => 'email',
                        'subject' => 'Re: Balasan: Permintaan jadwal demonstrasi produk',
                        'message_id' => 'MSG-20261215-0003@example.com',
                    ],
                    'sent_at' => '2026-12-15 14:35:00',
                ],
            ],
        ],
    ];

    public function run(): void
    {
        $company = $this->resolveCompany();

        if ($company === null) {
            return;
        }

        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->get();

        if ($branches->isEmpty()) {
            return;
        }

        $fallbackBranch = $branches->first();
        $channels = $this->seedChannels($company, $branches, $fallbackBranch);
        $usersByBranch = $this->usersByBranch($company);
        $allUserIds = collect($usersByBranch)->flatten()->unique()->values()->all();

        foreach (self::CONVERSATIONS as $definition) {
            $channel = $channels[$definition['channel_name']] ?? null;

            if ($channel === null) {
                continue;
            }

            $branchId = $channel->branch_id !== null
                ? (int) $channel->branch_id
                : (int) $fallbackBranch->id;

            $conversation = OmnichannelConversation::query()->updateOrCreate(
                [
                    'omnichannel_channel_id' => $channel->id,
                    'contact_handle' => $definition['contact_handle'],
                ],
                [
                    'company_id' => $company->id,
                    'branch_id' => $branchId,
                    'contact_name' => $definition['contact_name'],
                    'crm_lead_id' => $this->linkedId(
                        CrmLead::query()
                            ->where('company_id', $company->id)
                            ->where('branch_id', $branchId)
                            ->orderBy('id')
                            ->get(),
                        $definition['lead_index'],
                    ),
                    'crm_opportunity_id' => $this->linkedId(
                        CrmOpportunity::query()
                            ->where('company_id', $company->id)
                            ->where('branch_id', $branchId)
                            ->orderBy('id')
                            ->get(),
                        $definition['opportunity_index'],
                    ),
                    'customer_id' => $this->linkedId(
                        Customer::query()
                            ->where('company_id', $company->id)
                            ->where('branch_id', $branchId)
                            ->orderBy('id')
                            ->get(),
                        $definition['customer_index'],
                    ),
                    'assigned_user_id' => $this->assigneeId(
                        $usersByBranch,
                        $allUserIds,
                        $branchId,
                        $definition['assignee_index'],
                    ),
                    'status' => $definition['status'],
                    'unread_count' => $definition['unread_count'],
                    'last_message_at' => $this->latestSentAt($definition['messages']),
                ],
            );

            foreach ($definition['messages'] as $message) {
                OmnichannelMessage::query()->updateOrCreate(
                    [
                        'omnichannel_conversation_id' => $conversation->id,
                        'external_message_id' => $message['external_message_id'],
                    ],
                    [
                        'direction' => $message['direction'],
                        'sender_name' => $message['sender_name'],
                        'sender_handle' => $message['sender_handle'],
                        'body' => $message['body'],
                        'attachments' => null,
                        'metadata' => $message['metadata'],
                        'pii_redacted' => false,
                        'sent_at' => Carbon::parse($message['sent_at']),
                    ],
                );
            }
        }
    }

    private function resolveCompany(): ?Company
    {
        $employee = Employee::query()
            ->where('employee_id', self::COMPANY_ANCHOR_CODE)
            ->with('currentEmployment')
            ->first();

        return $employee?->currentEmployment?->company_id
            ? Company::query()->find($employee->currentEmployment->company_id)
            : Company::query()->orderBy('id')->first();
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array<string, OmnichannelChannel>
     */
    private function seedChannels(Company $company, Collection $branches, Branch $fallbackBranch): array
    {
        $channels = [];

        foreach (self::CHANNELS as $definition) {
            $branch = $definition['branch_name'] === null
                ? ($branches->get(1) ?? $fallbackBranch)
                : ($branches->firstWhere('name', $definition['branch_name']) ?? $fallbackBranch);

            $channels[$definition['name']] = OmnichannelChannel::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'name' => $definition['name'],
                ],
                [
                    'branch_id' => $branch->id,
                    'channel_type' => $definition['channel_type'],
                    'credentials' => $definition['credentials'],
                    'config' => $definition['config'],
                    'is_active' => $definition['is_active'],
                ],
            );
        }

        return $channels;
    }

    /**
     * Pengguna demo per cabang berdasarkan karyawan aktif pada perusahaan ini.
     *
     * @return array<int, list<int>>
     */
    private function usersByBranch(Company $company): array
    {
        $map = [];

        $employees = Employee::query()
            ->whereNotNull('user_id')
            ->whereHas('currentEmployment', fn ($query) => $query->where('company_id', $company->id))
            ->with('currentEmployment')
            ->orderBy('employee_id')
            ->get();

        foreach ($employees as $employee) {
            $branchId = $employee->currentEmployment?->branch_id;

            if ($branchId === null) {
                continue;
            }

            $map[(int) $branchId][] = (int) $employee->user_id;
        }

        return $map;
    }

    /**
     * @param  array<int, list<int>>  $usersByBranch
     * @param  list<int>  $fallbackUserIds
     */
    private function assigneeId(array $usersByBranch, array $fallbackUserIds, int $branchId, int $index): ?int
    {
        $ids = $usersByBranch[$branchId] ?? $fallbackUserIds;

        if ($ids === []) {
            return null;
        }

        return $ids[$index % count($ids)];
    }

    /**
     * @template TModel of CrmLead|CrmOpportunity|Customer
     *
     * @param  Collection<int, TModel>  $records
     */
    private function linkedId(Collection $records, ?int $index): ?int
    {
        if ($index === null || $records->isEmpty()) {
            return null;
        }

        $record = $records->get($index % $records->count());

        return $record === null ? null : (int) $record->getKey();
    }

    /**
     * @param  list<array{sent_at: string}>  $messages
     */
    private function latestSentAt(array $messages): ?Carbon
    {
        $latest = null;

        foreach ($messages as $message) {
            $sentAt = Carbon::parse($message['sent_at']);

            if ($latest === null || $sentAt->greaterThan($latest)) {
                $latest = $sentAt;
            }
        }

        return $latest;
    }
}
