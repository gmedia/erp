<?php

namespace Database\Seeders;

use App\Models\CrmOpportunity;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Pipeline siklus hidup peluang CRM (T2C-PR1, #994).
 *
 * Idempoten: setiap baris dicari dengan kunci `code` lalu dibuat bila belum ada.
 * Tidak mengubah baris yang sudah ada, sehingga penyesuaian manual pengguna aman.
 */
class CrmPipelineSeeder extends Seeder
{
    /**
     * Izin yang dibutuhkan untuk menjalankan transisi tahap peluang. Pengguna sales cukup
     * memiliki crm_opportunity.edit; tanpa ini EntityStateController menolak dengan 403
     * bila pengguna tidak memiliki izin global `pipeline`.
     */
    public const TRANSITION_PERMISSION = 'crm_opportunity.edit';

    public function run(): void
    {
        $adminUserId = User::query()->orderBy('id')->value('id');

        $pipeline = Pipeline::firstOrCreate(
            ['code' => CrmOpportunity::PIPELINE_CODE],
            [
                'name' => 'Siklus Hidup Peluang CRM',
                'code' => CrmOpportunity::PIPELINE_CODE,
                'entity_type' => CrmOpportunity::class,
                'description' => 'Mengelola tahap peluang penjualan — dari kualifikasi, analisis kebutuhan, proposal, negosiasi, hingga menang atau kalah.',
                'version' => 1,
                'is_active' => true,
                'conditions' => null,
                'created_by' => $adminUserId,
            ]
        );

        $statesData = [
            ['code' => CrmOpportunity::STAGE_QUALIFICATION, 'name' => 'Kualifikasi', 'type' => 'initial', 'color' => '#6B7280', 'icon' => 'Search', 'description' => 'Peluang baru, sedang diverifikasi minat dan anggarannya.', 'sort_order' => 0],
            ['code' => CrmOpportunity::STAGE_NEEDS_ANALYSIS, 'name' => 'Analisis Kebutuhan', 'type' => 'intermediate', 'color' => '#3B82F6', 'icon' => 'ClipboardList', 'description' => 'Kebutuhan pelanggan sedang digali bersama tim teknis.', 'sort_order' => 10],
            ['code' => CrmOpportunity::STAGE_PROPOSAL, 'name' => 'Proposal', 'type' => 'intermediate', 'color' => '#8B5CF6', 'icon' => 'FileText', 'description' => 'Proposal atau penawaran sudah dikirim ke pelanggan.', 'sort_order' => 20],
            ['code' => CrmOpportunity::STAGE_NEGOTIATION, 'name' => 'Negosiasi', 'type' => 'intermediate', 'color' => '#F59E0B', 'icon' => 'Handshake', 'description' => 'Harga, termin, dan ruang lingkup sedang dinegosiasikan.', 'sort_order' => 30],
            ['code' => CrmOpportunity::STAGE_WON, 'name' => 'Menang', 'type' => 'final', 'color' => '#059669', 'icon' => 'CircleCheckBig', 'description' => 'Peluang berhasil dimenangkan.', 'sort_order' => 40],
            ['code' => CrmOpportunity::STAGE_LOST, 'name' => 'Kalah', 'type' => 'final', 'color' => '#DC2626', 'icon' => 'XCircle', 'description' => 'Peluang tidak berhasil dan ditutup.', 'sort_order' => 50],
        ];

        $states = [];
        foreach ($statesData as $stateData) {
            $states[$stateData['code']] = PipelineState::firstOrCreate(
                ['pipeline_id' => $pipeline->id, 'code' => $stateData['code']],
                array_merge($stateData, ['pipeline_id' => $pipeline->id, 'metadata' => null])
            );
        }

        $transitions = [
            ['from' => CrmOpportunity::STAGE_QUALIFICATION, 'to' => CrmOpportunity::STAGE_NEEDS_ANALYSIS, 'name' => 'Lanjut ke Analisis Kebutuhan', 'code' => 'qualify_to_needs_analysis', 'sort_order' => 0],
            ['from' => CrmOpportunity::STAGE_NEEDS_ANALYSIS, 'to' => CrmOpportunity::STAGE_PROPOSAL, 'name' => 'Kirim Proposal', 'code' => 'needs_analysis_to_proposal', 'sort_order' => 10],
            ['from' => CrmOpportunity::STAGE_PROPOSAL, 'to' => CrmOpportunity::STAGE_NEGOTIATION, 'name' => 'Mulai Negosiasi', 'code' => 'proposal_to_negotiation', 'sort_order' => 20],
            ['from' => CrmOpportunity::STAGE_NEGOTIATION, 'to' => CrmOpportunity::STAGE_WON, 'name' => 'Tandai Menang', 'code' => 'negotiation_to_won', 'sort_order' => 30],
            ['from' => CrmOpportunity::STAGE_QUALIFICATION, 'to' => CrmOpportunity::STAGE_LOST, 'name' => 'Tandai Kalah', 'code' => 'qualification_to_lost', 'sort_order' => 40, 'requires_comment' => true],
            ['from' => CrmOpportunity::STAGE_NEEDS_ANALYSIS, 'to' => CrmOpportunity::STAGE_LOST, 'name' => 'Tandai Kalah', 'code' => 'needs_analysis_to_lost', 'sort_order' => 50, 'requires_comment' => true],
            ['from' => CrmOpportunity::STAGE_PROPOSAL, 'to' => CrmOpportunity::STAGE_LOST, 'name' => 'Tandai Kalah', 'code' => 'proposal_to_lost', 'sort_order' => 60, 'requires_comment' => true],
            ['from' => CrmOpportunity::STAGE_NEGOTIATION, 'to' => CrmOpportunity::STAGE_LOST, 'name' => 'Tandai Kalah', 'code' => 'negotiation_to_lost', 'sort_order' => 70, 'requires_comment' => true],
        ];

        foreach ($transitions as $t) {
            // Kunci sesuai unique index pipeline_transitions_unique (pipeline, from, to).
            PipelineTransition::query()->firstOrCreate(
                [
                    'pipeline_id' => $pipeline->id,
                    'from_state_id' => $states[$t['from']]->id,
                    'to_state_id' => $states[$t['to']]->id,
                ],
                [
                    'name' => $t['name'],
                    'code' => $t['code'],
                    'sort_order' => $t['sort_order'],
                    'requires_confirmation' => false,
                    'requires_comment' => $t['requires_comment'] ?? false,
                    'requires_approval' => false,
                    'required_permission' => self::TRANSITION_PERMISSION,
                    'is_active' => true,
                ]
            );
        }
    }
}
