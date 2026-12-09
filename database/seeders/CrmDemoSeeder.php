<?php

namespace Database\Seeders;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\Branch;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineStateLog;
use App\Models\PipelineTransition;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data demo CRM di SEMUA tahap: prospek (new, contacted, qualified, disqualified, converted),
 * peluang (tahap kualifikasi hingga negosiasi, menang, kalah), dan aktivitas (planned, completed,
 * cancelled) yang menempel pada prospek maupun peluang (#1162).
 *
 * - Idempoten: prospek dikunci pada (perusahaan, kontak), peluang pada judul, aktivitas pada
 *   (subjek, judul). Nomor dokumen hanya diterbitkan saat baris baru dibuat. Tanggal relatif
 *   terhadap hari ini; tanggal tutup peluang terbuka tidak melewati akhir tahun berjalan.
 * - Nilai uang berupa string desimal (tanpa float). Peluang terbuka memakai probabilitas bawaan tahap.
 * - Riwayat pipeline `crm_opportunity_lifecycle` dibangun lewat jalur transisi yang sah sehingga
 *   kolom `stage` dan status pipeline selalu konsisten.
 * - Tanpa brand/tenant: cabang, pelanggan, dan pemilik diambil dari data master yang sudah ada.
 *
 * Dijalankan SETELAH cabang, karyawan, pelanggan, dan `CrmPipelineSeeder`. Dilewati bila belum ada cabang.
 */
class CrmDemoSeeder extends Seeder
{
    private const LEAD_DOCUMENT_TYPE = 'crm_lead';

    private const LEAD_PREFIX = 'LEAD';

    private const OPPORTUNITY_DOCUMENT_TYPE = 'crm_opportunity';

    private const OPPORTUNITY_PREFIX = 'OPP';

    /** Jalur tahap non-final yang sah (sesuai CrmOpportunity::TRANSITIONS). */
    private const STAGE_PATH = [
        CrmOpportunity::STAGE_QUALIFICATION,
        CrmOpportunity::STAGE_NEEDS_ANALYSIS,
        CrmOpportunity::STAGE_PROPOSAL,
        CrmOpportunity::STAGE_NEGOTIATION,
    ];

    /**
     * Prospek: [kunci, perusahaan, kontak, email, telepon, sumber, status, nilai estimasi, alamat, catatan, umur (hari)].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: string, 8: string, 9: string, 10: int}>
     */
    private const LEADS = [
        ['L01', 'PT Mitra Boga Nusantara', 'Budi Santoso', 'budi.santoso@mitraboga.example.com', '0812-3456-7801', CrmLead::SOURCE_WEBSITE, CrmLead::STATUS_NEW, '45000000.00', 'Jl. Raya Bekasi Km 21 No. 18, Cakung, Jakarta Timur', 'Mengisi formulir minat di situs web, belum dihubungi.', 3],
        ['L02', 'CV Karya Mandiri Teknik', 'Siti Rahmawati', 'siti.rahmawati@karyamandiri.example.com', '0813-2211-4402', CrmLead::SOURCE_REFERRAL, CrmLead::STATUS_NEW, '28000000.00', 'Jl. Soekarno-Hatta No. 112, Bandung', 'Direkomendasikan pelanggan lama, menunggu penugasan sales.', 5],
        ['L03', 'PT Cipta Logistik Prima', 'Agus Hermawan', 'agus.hermawan@ciptalogistik.example.com', '0857-6600-1903', CrmLead::SOURCE_EXHIBITION, CrmLead::STATUS_NEW, '120000000.00', 'Kawasan Industri Jababeka Blok C-7, Cikarang', 'Kartu nama diterima saat pameran logistik, belum ditindaklanjuti.', 8],
        ['L04', 'PT Surya Tekstil Indonesia', 'Dewi Lestari', 'dewi.lestari@suryatekstil.example.com', '0821-9087-3304', CrmLead::SOURCE_COLD_CALL, CrmLead::STATUS_CONTACTED, '75000000.00', 'Jl. Majalaya Raya No. 45, Kabupaten Bandung', 'Sudah dihubungi lewat telepon, meminta materi produk.', 14],
        ['L05', 'PT Bumi Agro Lestari', 'Hendra Wijaya', 'hendra.wijaya@bumiagro.example.com', '0878-4412-7705', CrmLead::SOURCE_WEBSITE, CrmLead::STATUS_CONTACTED, '62500000.00', 'Jl. Pemuda No. 77, Semarang', 'Sudah dikirimi profil perusahaan, menunggu tanggapan.', 18],
        ['L06', 'CV Berkah Printing', 'Rina Marlina', 'rina.marlina@berkahprinting.example.com', '0819-5533-2206', CrmLead::SOURCE_REFERRAL, CrmLead::STATUS_QUALIFIED, '38000000.00', 'Jl. Kenanga No. 9, Depok', 'Anggaran dan kebutuhan sudah jelas, siap dibuat peluang.', 24],
        ['L07', 'PT Samudra Pelayaran Nusa', 'Yusuf Pratama', 'yusuf.pratama@samudrapelayaran.example.com', '0812-7788-9907', CrmLead::SOURCE_EXHIBITION, CrmLead::STATUS_QUALIFIED, '210000000.00', 'Jl. Yos Sudarso No. 3, Tanjung Priok, Jakarta Utara', 'Pengambil keputusan sudah ditemui saat pameran maritim.', 30],
        ['L08', 'PT Graha Properti Utama', 'Maya Anggraini', 'maya.anggraini@grahaproperti.example.com', '0856-1200-3308', CrmLead::SOURCE_REFERRAL, CrmLead::STATUS_QUALIFIED, '95000000.00', 'Jl. Dr. Soetomo No. 61, Surabaya', 'Membutuhkan sistem untuk tiga kantor pemasaran.', 36],
        ['L09', 'Koperasi Tani Makmur', 'Slamet Riyadi', 'slamet.riyadi@tanimakmur.example.com', '0815-3344-5509', CrmLead::SOURCE_COLD_CALL, CrmLead::STATUS_DISQUALIFIED, '15000000.00', 'Jl. Raya Subang Km 4, Subang', 'Dinilai tidak sesuai: anggaran di bawah batas layanan minimum.', 42],
        ['L10', 'PT Armada Transportasi Jaya', 'Eko Prasetyo', 'eko.prasetyo@armadatransjaya.example.com', '0811-8899-1010', CrmLead::SOURCE_OTHER, CrmLead::STATUS_DISQUALIFIED, '54000000.00', 'Jl. Gatot Subroto No. 88, Medan', 'Sudah memakai sistem lain dengan kontrak dua tahun.', 48],
        ['L11', 'PT Digital Solusi Kreasi', 'Nur Aini', 'nur.aini@digitalsolusi.example.com', '0822-4455-6611', CrmLead::SOURCE_WEBSITE, CrmLead::STATUS_CONVERTED, '180000000.00', 'Jl. Kemang Raya No. 25, Jakarta Selatan', 'Dikonversi menjadi pelanggan dan peluang yang sudah dimenangkan.', 90],
        ['L12', 'PT Medika Sehat Sentosa', 'Bambang Hartono', 'bambang.hartono@medikasehat.example.com', '0838-9900-2212', CrmLead::SOURCE_REFERRAL, CrmLead::STATUS_CONVERTED, '135000000.00', 'Jl. Diponegoro No. 150, Yogyakarta', 'Dikonversi menjadi pelanggan, peluang masih berjalan.', 60],
    ];

    /**
     * Peluang: [judul, tahap, tahap asal bila kalah, kunci prospek, indeks pelanggan, nilai, hari (jatuh tempo ke depan
     * untuk peluang terbuka; hari sejak ditutup untuk menang/kalah), alasan kalah, catatan, umur (hari)].
     *
     * @var list<array{0: string, 1: string, 2: ?string, 3: ?string, 4: ?int, 5: string, 6: int, 7: ?string, 8: string, 9: int}>
     */
    private const OPPORTUNITIES = [
        ['Pengadaan Perangkat Cetak Digital Berkah Printing', CrmOpportunity::STAGE_QUALIFICATION, null, 'L06', null, '38000000.00', 25, null, 'Memverifikasi anggaran dan jadwal pengadaan.', 10],
        ['Sistem Manajemen Armada Samudra Pelayaran', CrmOpportunity::STAGE_QUALIFICATION, null, 'L07', null, '210000000.00', 40, null, 'Menunggu konfirmasi pengambil keputusan.', 12],
        ['Implementasi ERP Kantor Pemasaran Graha Properti', CrmOpportunity::STAGE_NEEDS_ANALYSIS, null, 'L08', null, '95000000.00', 35, null, 'Workshop kebutuhan dijadwalkan bersama tim keuangan pelanggan.', 20],
        ['Perpanjangan Layanan Dukungan Tahunan Pelanggan Lama', CrmOpportunity::STAGE_NEEDS_ANALYSIS, null, null, 0, '60000000.00', 20, null, 'Pelanggan meminta tambahan modul persediaan.', 28],
        ['Penambahan Lisensi Pengguna Divisi Penjualan', CrmOpportunity::STAGE_PROPOSAL, null, null, 1, '84000000.00', 18, null, 'Proposal dan rincian harga sudah dikirim.', 33],
        ['Ekspansi Modul Rumah Sakit Medika Sehat', CrmOpportunity::STAGE_PROPOSAL, null, 'L12', 2, '135000000.00', 28, null, 'Proposal fase kedua dibahas dengan direksi.', 45],
        ['Integrasi Pergudangan dan Distribusi Cabang Baru', CrmOpportunity::STAGE_NEGOTIATION, null, null, 2, '175000000.00', 12, null, 'Negosiasi termin pembayaran dan jadwal implementasi.', 52],
        ['Paket Layanan Cloud dan Pelatihan Pengguna', CrmOpportunity::STAGE_NEGOTIATION, null, null, 0, '92000000.00', 9, null, 'Tinggal menyepakati diskon volume.', 58],
        ['Implementasi ERP Digital Solusi Kreasi', CrmOpportunity::STAGE_WON, null, 'L11', 1, '180000000.00', 35, null, 'Kontrak ditandatangani, implementasi dimulai.', 85],
        ['Modul Penggajian dan Absensi Karyawan', CrmOpportunity::STAGE_WON, null, null, 0, '66000000.00', 70, null, 'Disepakati setelah demonstrasi langsung di kantor pelanggan.', 120],
        ['Peremajaan Sistem Akuntansi Pabrik', CrmOpportunity::STAGE_LOST, CrmOpportunity::STAGE_PROPOSAL, null, 2, '150000000.00', 45, 'Pelanggan memilih pesaing dengan harga lebih rendah.', 'Kalah pada tahap proposal karena selisih harga.', 100],
        ['Aplikasi Penjualan Lapangan Tim Distribusi', CrmOpportunity::STAGE_LOST, CrmOpportunity::STAGE_QUALIFICATION, null, 1, '48000000.00', 80, 'Proyek ditunda karena anggaran dibekukan.', 'Ditutup pada tahap kualifikasi.', 130],
    ];

    /**
     * Aktivitas per status subjek: [tipe, status, judul, deskripsi, hari (positif = ke depan, negatif = lampau)].
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: string, 4: int}>>
     */
    private const ACTIVITIES = [
        CrmLead::STATUS_NEW => [
            [CrmActivity::TYPE_CALL, CrmActivity::STATUS_PLANNED, 'Telepon perkenalan layanan', 'Menghubungi kontak untuk menggali kebutuhan awal.', 2],
        ],
        CrmLead::STATUS_CONTACTED => [
            [CrmActivity::TYPE_CALL, CrmActivity::STATUS_COMPLETED, 'Telepon perkenalan layanan', 'Kontak tertarik dan meminta materi produk.', -9],
            [CrmActivity::TYPE_EMAIL, CrmActivity::STATUS_PLANNED, 'Kirim profil perusahaan dan daftar harga', 'Mengirim materi lewat email dan menanyakan jadwal pertemuan.', 3],
        ],
        CrmLead::STATUS_QUALIFIED => [
            [CrmActivity::TYPE_MEETING, CrmActivity::STATUS_COMPLETED, 'Pertemuan penjajakan kebutuhan', 'Membahas ruang lingkup, anggaran, dan jadwal pengadaan.', -12],
            [CrmActivity::TYPE_TASK, CrmActivity::STATUS_PLANNED, 'Siapkan draf proposal', 'Menyusun draf proposal berdasarkan hasil pertemuan.', 4],
        ],
        CrmLead::STATUS_DISQUALIFIED => [
            [CrmActivity::TYPE_CALL, CrmActivity::STATUS_COMPLETED, 'Telepon konfirmasi kelayakan', 'Mengonfirmasi anggaran dan kontrak yang sedang berjalan.', -20],
            [CrmActivity::TYPE_TASK, CrmActivity::STATUS_CANCELLED, 'Jadwalkan demonstrasi produk', 'Dibatalkan karena prospek dinyatakan tidak sesuai.', -18],
        ],
        CrmLead::STATUS_CONVERTED => [
            [CrmActivity::TYPE_MEETING, CrmActivity::STATUS_COMPLETED, 'Pertemuan penandatanganan awal', 'Menyepakati ruang lingkup awal dan penunjukan penanggung jawab.', -40],
            [CrmActivity::TYPE_EMAIL, CrmActivity::STATUS_COMPLETED, 'Kirim ringkasan hasil pertemuan', 'Mengirim notulen dan langkah berikutnya kepada pelanggan.', -39],
        ],
        CrmOpportunity::STATUS_OPEN => [
            [CrmActivity::TYPE_MEETING, CrmActivity::STATUS_COMPLETED, 'Presentasi solusi kepada tim pelanggan', 'Mendemonstrasikan modul yang relevan dengan kebutuhan pelanggan.', -7],
            [CrmActivity::TYPE_CALL, CrmActivity::STATUS_PLANNED, 'Telepon tindak lanjut proposal', 'Menanyakan tanggapan atas proposal dan rincian harga.', 3],
        ],
        CrmOpportunity::STATUS_WON => [
            [CrmActivity::TYPE_MEETING, CrmActivity::STATUS_COMPLETED, 'Pertemuan negosiasi akhir', 'Menyepakati harga, termin pembayaran, dan jadwal implementasi.', -50],
            [CrmActivity::TYPE_TASK, CrmActivity::STATUS_COMPLETED, 'Siapkan dokumen kontrak', 'Kontrak ditinjau bagian hukum dan ditandatangani kedua pihak.', -45],
        ],
        CrmOpportunity::STATUS_LOST => [
            [CrmActivity::TYPE_CALL, CrmActivity::STATUS_COMPLETED, 'Telepon konfirmasi keputusan pelanggan', 'Pelanggan menyampaikan keputusan akhir pengadaan.', -30],
            [CrmActivity::TYPE_TASK, CrmActivity::STATUS_CANCELLED, 'Kirim penawaran revisi', 'Dibatalkan karena peluang sudah ditutup.', -29],
        ],
    ];

    public function run(): void
    {
        $branch = Branch::query()->whereNotNull('company_id')->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $owners = $this->ownerIds();
        $customers = $this->branchCustomers($branch);
        $creatorId = $this->creatorId();

        $leads = $this->seedLeads($branch, $owners, $creatorId);
        $opportunities = $this->seedOpportunities($branch, $owners, $creatorId, $leads, $customers);
        $this->convertLeads($leads, $opportunities, $customers);
        $this->seedActivities($branch, $owners, $creatorId, $leads, $opportunities);
    }

    /**
     * Pelanggan demo untuk cabang CRM: wajib satu cabang (aturan `crm.customer_branch_mismatch`),
     * mengutamakan yang aktif; bila tidak ada, semua pelanggan cabang tersebut.
     *
     * @return Collection<int, Customer>
     */
    private function branchCustomers(Branch $branch): Collection
    {
        $inBranch = Customer::query()->where('branch_id', $branch->id)->orderBy('id');
        $active = (clone $inBranch)->where('status', 'active')->limit(3)->get();

        return ($active->isNotEmpty() ? $active : $inBranch->limit(3)->get())->values();
    }

    private function creatorId(): ?int
    {
        $id = User::query()->where('email', config('app.admin'))->value('id') ?? User::query()->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Pemilik prospek/peluang: pengguna milik karyawan demo, urut id, agar beban terbagi.
     *
     * @return list<int>
     */
    private function ownerIds(): array
    {
        $ids = User::query()
            ->whereIn('id', Employee::query()->whereNotNull('user_id')->pluck('user_id'))
            ->orderBy('id')
            ->limit(4)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($ids === []) {
            $first = User::query()->orderBy('id')->value('id');

            return $first === null ? [] : [(int) $first];
        }

        return array_values($ids);
    }

    /**
     * @param  list<int>  $owners
     */
    private function ownerAt(array $owners, int $index): ?int
    {
        return $owners === [] ? null : $owners[$index % count($owners)];
    }

    /**
     * @param  list<int>  $owners
     * @return array<string, CrmLead>
     */
    private function seedLeads(Branch $branch, array $owners, ?int $creatorId): array
    {
        $leads = [];

        foreach (self::LEADS as $index => [$key, $company, $contact, $email, $phone, $source, $status, $value, $address, $notes, $age]) {
            $created = Carbon::now()->subDays($age)->setTime(9, 30);
            $keys = ['company_name' => $company, 'contact_name' => $contact];

            $lead = CrmLead::query()->updateOrCreate($keys, [
                'lead_number' => CrmLead::query()->where($keys)->value('lead_number')
                    ?? $this->nextNumber(self::LEAD_DOCUMENT_TYPE, self::LEAD_PREFIX, $branch, $created, CrmLead::class, 'lead_number'),
                'branch_id' => $branch->id,
                'company_id' => $branch->company_id,
                'owner_id' => $this->ownerAt($owners, $index),
                'source' => $source,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'estimated_value' => $value,
                'currency' => 'IDR',
                'status' => $status,
                'notes' => $notes,
                'created_by' => $creatorId,
            ]);

            $this->backdate($lead, $created);
            $leads[$key] = $lead;
        }

        return $leads;
    }

    /**
     * @param  list<int>  $owners
     * @param  array<string, CrmLead>  $leads
     * @param  Collection<int, Customer>  $customers
     * @return list<CrmOpportunity>
     */
    private function seedOpportunities(Branch $branch, array $owners, ?int $creatorId, array $leads, Collection $customers): array
    {
        $pipeline = Pipeline::query()->where('code', CrmOpportunity::PIPELINE_CODE)->first();
        $opportunities = [];

        foreach (self::OPPORTUNITIES as $index => [$title, $stage, $lostFrom, $leadKey, $customerIndex, $amount, $days, $lostReason, $notes, $age]) {
            $created = Carbon::now()->subDays($age)->setTime(10, 0);
            $closed = in_array($stage, [CrmOpportunity::STAGE_WON, CrmOpportunity::STAGE_LOST], true);
            $keys = ['title' => $title];

            $opportunity = CrmOpportunity::query()->updateOrCreate($keys, [
                'opportunity_number' => CrmOpportunity::query()->where($keys)->value('opportunity_number')
                    ?? $this->nextNumber(self::OPPORTUNITY_DOCUMENT_TYPE, self::OPPORTUNITY_PREFIX, $branch, $created, CrmOpportunity::class, 'opportunity_number'),
                'branch_id' => $branch->id,
                'company_id' => $branch->company_id,
                'crm_lead_id' => $leadKey === null ? null : $leads[$leadKey]->id,
                'customer_id' => $customerIndex === null || $customers->isEmpty() ? null : $customers->get($customerIndex % $customers->count())?->id,
                'owner_id' => $this->ownerAt($owners, $index),
                'stage' => $stage,
                'probability' => CrmOpportunity::STAGE_PROBABILITIES[$stage],
                'expected_amount' => $amount,
                'currency' => 'IDR',
                'expected_close_date' => $closed ? Carbon::now()->subDays($days)->toDateString() : $this->openCloseDate($days),
                'closed_at' => $closed ? Carbon::now()->subDays($days)->setTime(15, 0) : null,
                'lost_reason' => $lostReason,
                'status' => $this->statusFor($stage),
                'notes' => $notes,
                'created_by' => $creatorId,
            ]);

            $this->backdate($opportunity, $created);

            if ($pipeline !== null) {
                $this->seedPipelineTrail($pipeline, $opportunity, $this->stagePath($stage, $lostFrom), $created);
            }

            $opportunities[] = $opportunity;
        }

        return $opportunities;
    }

    private function statusFor(string $stage): string
    {
        return match ($stage) {
            CrmOpportunity::STAGE_WON => CrmOpportunity::STATUS_WON,
            CrmOpportunity::STAGE_LOST => CrmOpportunity::STATUS_LOST,
            default => CrmOpportunity::STATUS_OPEN,
        };
    }

    /** Tanggal tutup peluang terbuka: tidak melewati akhir tahun berjalan agar tetap dapat ditindaklanjuti. */
    private function openCloseDate(int $days): string
    {
        $target = Carbon::now()->addDays($days);
        $yearEnd = Carbon::now()->endOfYear();

        return ($target->greaterThan($yearEnd) ? $yearEnd : $target)->toDateString();
    }

    /**
     * Jalur tahap dari kualifikasi sampai tahap saat ini, termasuk tahap final.
     *
     * @return list<string>
     */
    private function stagePath(string $stage, ?string $lostFrom): array
    {
        if ($stage === CrmOpportunity::STAGE_WON) {
            return [...self::STAGE_PATH, CrmOpportunity::STAGE_WON];
        }

        $last = $stage === CrmOpportunity::STAGE_LOST ? (string) $lostFrom : $stage;
        $position = (int) array_search($last, self::STAGE_PATH, true);
        $path = array_slice(self::STAGE_PATH, 0, $position + 1);

        return $stage === CrmOpportunity::STAGE_LOST ? [...$path, CrmOpportunity::STAGE_LOST] : $path;
    }

    /**
     * Status pipeline + log transisi untuk setiap tahap pada jalur. Dibuat sekali; seed ulang hanya
     * menyelaraskan state saat ini.
     *
     * @param  list<string>  $path
     */
    private function seedPipelineTrail(Pipeline $pipeline, CrmOpportunity $opportunity, array $path, Carbon $created): void
    {
        $states = PipelineState::query()->where('pipeline_id', $pipeline->id)->get()->keyBy('code');
        $current = $states->get(end($path));

        if ($current === null) {
            return;
        }

        $entityState = PipelineEntityState::query()->updateOrCreate(
            ['pipeline_id' => $pipeline->id, 'entity_type' => $opportunity->getMorphClass(), 'entity_id' => $opportunity->id],
            [
                'branch_id' => $opportunity->branch_id,
                'current_state_id' => $current->id,
                'last_transitioned_by' => $opportunity->created_by,
                'last_transitioned_at' => $opportunity->closed_at ?? Carbon::now()->subDays(2),
            ],
        );

        if ($entityState->logs()->exists()) {
            return;
        }

        $this->seedLogs($pipeline, $entityState, $opportunity, $states, $path, $created);
    }

    /**
     * @param  Collection<string, PipelineState>  $states
     * @param  list<string>  $path
     */
    private function seedLogs(Pipeline $pipeline, PipelineEntityState $entityState, CrmOpportunity $opportunity, Collection $states, array $path, Carbon $created): void
    {
        $previous = null;

        foreach ($path as $step => $code) {
            $to = $states->get($code);
            $from = $previous === null ? null : $states->get($previous);

            if ($to !== null) {
                $log = PipelineStateLog::query()->create([
                    'pipeline_entity_state_id' => $entityState->id,
                    'entity_type' => $opportunity->getMorphClass(),
                    'entity_id' => $opportunity->id,
                    'from_state_id' => $from?->id,
                    'to_state_id' => $to->id,
                    'transition_id' => $from === null ? null : $this->transitionId($pipeline, $from, $to),
                    'performed_by' => $opportunity->created_by,
                    'comment' => $from === null ? 'Peluang dibuat' : ($code === CrmOpportunity::STAGE_LOST ? $opportunity->lost_reason : null),
                ]);

                $this->backdateLog($log, $created->copy()->addDays($step));
            }

            $previous = $code;
        }
    }

    /** Log hanya memiliki created_at; diset eksplisit agar mendahului penutupan peluang. */
    private function backdateLog(PipelineStateLog $log, Carbon $at): void
    {
        $log->newQuery()->whereKey($log->getKey())->toBase()->update(['created_at' => $at]);
        $log->setAttribute('created_at', $at);
        $log->syncOriginal();
    }

    private function transitionId(Pipeline $pipeline, PipelineState $from, PipelineState $to): ?int
    {
        $id = PipelineTransition::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('from_state_id', $from->id)
            ->where('to_state_id', $to->id)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Prospek berstatus converted ditautkan ke peluang dan pelanggan hasil konversinya.
     *
     * @param  array<string, CrmLead>  $leads
     * @param  list<CrmOpportunity>  $opportunities
     * @param  Collection<int, Customer>  $customers
     */
    private function convertLeads(array $leads, array $opportunities, Collection $customers): void
    {
        foreach ($opportunities as $opportunity) {
            $lead = $leads[$this->leadKeyOf($opportunity)] ?? null;

            if ($lead === null || $lead->status !== CrmLead::STATUS_CONVERTED) {
                continue;
            }

            $lead->forceFill([
                'converted_customer_id' => $opportunity->customer_id ?? $customers->first()?->id,
                'converted_opportunity_id' => $opportunity->id,
                'converted_at' => $opportunity->created_at,
            ])->save();
        }
    }

    private function leadKeyOf(CrmOpportunity $opportunity): string
    {
        foreach (self::OPPORTUNITIES as $row) {
            if ($row[0] === $opportunity->title) {
                return (string) $row[3];
            }
        }

        return '';
    }

    /**
     * @param  list<int>  $owners
     * @param  array<string, CrmLead>  $leads
     * @param  list<CrmOpportunity>  $opportunities
     */
    private function seedActivities(Branch $branch, array $owners, ?int $creatorId, array $leads, array $opportunities): void
    {
        $index = 0;

        foreach ([...array_values($leads), ...$opportunities] as $subject) {
            foreach (self::ACTIVITIES[$subject->status] ?? [] as $template) {
                $this->seedActivity($branch, $subject, $template, $this->ownerAt($owners, $index), $creatorId);
            }

            $index++;
        }
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4: int}  $template
     */
    private function seedActivity(Branch $branch, Model $subject, array $template, ?int $assignee, ?int $creatorId): void
    {
        [$type, $status, $title, $description, $days] = $template;
        $scheduled = Carbon::now()->addDays($days)->setTime(13, 0);
        $yearEnd = Carbon::now()->endOfYear();

        if ($scheduled->greaterThan($yearEnd)) {
            $scheduled = $yearEnd->copy()->setTime(13, 0);
        }

        $isCompleted = $status === CrmActivity::STATUS_COMPLETED;

        CrmActivity::query()->updateOrCreate(
            ['subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(), 'title' => $title],
            [
                'branch_id' => $branch->id,
                'company_id' => $branch->company_id,
                'activity_type' => $type,
                'description' => $description,
                'scheduled_at' => $scheduled,
                'completed_at' => $isCompleted ? $scheduled->copy()->addHour() : null,
                'status' => $status,
                'assigned_to' => $assignee,
                'created_by' => $creatorId,
            ],
        );
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function nextNumber(string $documentType, string $prefix, Branch $branch, Carbon $date, string $model, string $column): string
    {
        return app(GenerateDefaultDocumentNumberAction::class)->execute(
            documentType: $documentType,
            prefix: $prefix,
            branchId: (int) $branch->id,
            date: $date,
            companyId: $branch->company_id,
            existingModel: $model,
            numberColumn: $column,
        );
    }

    /** Tanggal dibuat dibuat tersebar di masa lalu agar daftar tidak menumpuk pada hari seed. */
    private function backdate(Model $model, Carbon $created): void
    {
        $model->newQuery()->whereKey($model->getKey())->toBase()->update(['created_at' => $created, 'updated_at' => $created]);
        $model->setAttribute('created_at', $created);
        $model->setAttribute('updated_at', $created);
        $model->syncOriginal();
    }
}
