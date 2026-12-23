<?php

namespace Database\Seeders;

use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\PipelineTransitionAction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Pipeline status permintaan dan pesanan pembelian, tanpa dokumen contoh. Dipakai pemasangan baru
 * (`erp:bootstrap-company`, #1949) dan data demo.
 *
 * Idempoten: hanya menambah baris yang belum ada, sehingga penyesuaian perusahaan tidak tertimpa.
 * Pengajuan memakai alur persetujuan berkode `approval_flow`.
 *
 * @phpstan-type SeededPipeline array{
 *     pipeline: Pipeline,
 *     states: array<string, PipelineState>,
 *     transitions: array<string, PipelineTransition>
 * }
 */
class PurchasingPipelineSeeder extends Seeder
{
    /**
     * `states`: kode => [nama, jenis, warna, ikon].
     * `transitions`: [dari, ke, kode, nama, izin, opsi]. Status dokumen selalu mengikuti state tujuan.
     */
    private const PIPELINES = [
        'pr' => [
            'code' => 'pr_lifecycle',
            'name' => 'Siklus Hidup Permintaan Pembelian',
            'entity_type' => PurchaseRequest::class,
            'description' => 'Lifecycle pipeline for purchase request document',
            'approval_flow' => 'purchase_request_default',
            'states' => [
                'draft' => ['Draft', 'initial', '#6B7280', 'FileEdit'],
                'pending_approval' => ['Pending Approval', 'intermediate', '#F59E0B', 'Clock'],
                'approved' => ['Approved', 'intermediate', '#10B981', 'CircleCheck'],
                'rejected' => ['Rejected', 'intermediate', '#EF4444', 'CircleX'],
                'partially_ordered' => ['Partially Ordered', 'intermediate', '#3B82F6', 'Boxes'],
                'fully_ordered' => ['Fully Ordered', 'final', '#22C55E', 'CheckCheck'],
                'cancelled' => ['Cancelled', 'final', '#9CA3AF', 'Ban'],
            ],
            'transitions' => [
                ['draft', 'pending_approval', 'submit', 'Submit', 'purchase_request.edit', ['requires_approval' => true]],
                ['pending_approval', 'approved', 'approve', 'Approve', 'purchase_request.edit', []],
                ['pending_approval', 'rejected', 'reject', 'Reject', 'purchase_request.edit', ['requires_comment' => true]],
                ['rejected', 'draft', 'revise', 'Revise', 'purchase_request.edit', []],
                ['approved', 'partially_ordered', 'partially_ordered', 'Partially Ordered', 'purchase_order.create', []],
                ['approved', 'fully_ordered', 'fully_ordered_direct', 'Fully Ordered', 'purchase_order.create', []],
                ['partially_ordered', 'fully_ordered', 'fully_ordered', 'Complete Ordered', 'purchase_order.create', []],
                ['draft', 'cancelled', 'cancel', 'Cancel', 'purchase_request.edit', ['requires_confirmation' => true]],
            ],
        ],
        'po' => [
            'code' => 'po_lifecycle',
            'name' => 'Siklus Hidup Pesanan Pembelian',
            'entity_type' => PurchaseOrder::class,
            'description' => 'Lifecycle pipeline for purchase order document',
            'approval_flow' => 'purchase_order_default',
            'states' => [
                'draft' => ['Draft', 'initial', '#6B7280', 'FileEdit'],
                'pending_approval' => ['Pending Approval', 'intermediate', '#F59E0B', 'Clock'],
                'confirmed' => ['Confirmed', 'intermediate', '#10B981', 'CircleCheck'],
                'rejected' => ['Rejected', 'intermediate', '#EF4444', 'CircleX'],
                'partially_received' => ['Partially Received', 'intermediate', '#3B82F6', 'Package'],
                'fully_received' => ['Fully Received', 'intermediate', '#22C55E', 'PackageCheck'],
                'cancelled' => ['Cancelled', 'final', '#9CA3AF', 'Ban'],
                'closed' => ['Closed', 'final', '#111827', 'Archive'],
            ],
            'transitions' => [
                ['draft', 'pending_approval', 'submit', 'Submit', 'purchase_order.edit', ['requires_approval' => true]],
                ['draft', 'confirmed', 'confirm_direct', 'Confirm', 'purchase_order.edit', []],
                ['pending_approval', 'confirmed', 'approve', 'Approve', 'purchase_order.edit', []],
                ['pending_approval', 'rejected', 'reject', 'Reject', 'purchase_order.edit', ['requires_comment' => true]],
                ['rejected', 'draft', 'revise', 'Revise', 'purchase_order.edit', []],
                ['confirmed', 'partially_received', 'partial_receipt', 'Partial Receipt', 'goods_receipt.edit', []],
                ['confirmed', 'fully_received', 'full_receipt_direct', 'Full Receipt', 'goods_receipt.edit', []],
                ['partially_received', 'fully_received', 'full_receipt', 'Complete Receipt', 'goods_receipt.edit', []],
                ['confirmed', 'cancelled', 'cancel', 'Cancel', 'purchase_order.edit', ['requires_confirmation' => true]],
                ['fully_received', 'closed', 'close', 'Close', 'purchase_order.edit', []],
            ],
        ],
    ];

    public function run(): void
    {
        $this->seedPipelines(User::query()->orderBy('id')->value('id'));
    }

    /**
     * @return array{pr: SeededPipeline, po: SeededPipeline}
     */
    public function seedPipelines(?int $createdBy): array
    {
        return [
            'pr' => $this->seedPipeline(self::PIPELINES['pr'], $createdBy),
            'po' => $this->seedPipeline(self::PIPELINES['po'], $createdBy),
        ];
    }

    /**
     * @param  value-of<self::PIPELINES>  $definition
     * @return SeededPipeline
     */
    private function seedPipeline(array $definition, ?int $createdBy): array
    {
        $pipeline = Pipeline::query()->firstOrCreate(
            ['code' => $definition['code']],
            [
                'name' => $definition['name'],
                'entity_type' => $definition['entity_type'],
                'description' => $definition['description'],
                'version' => 1,
                'is_active' => true,
                'conditions' => null,
                'created_by' => $createdBy,
            ],
        );

        $states = [];

        foreach ($definition['states'] as $code => [$name, $type, $color, $icon]) {
            $states[$code] = PipelineState::query()->firstOrCreate(
                ['pipeline_id' => $pipeline->id, 'code' => $code],
                [
                    'name' => $name,
                    'type' => $type,
                    'color' => $color,
                    'icon' => $icon,
                    'description' => $name,
                    'sort_order' => count($states) * 10,
                ],
            );
        }

        $transitions = [];

        foreach ($definition['transitions'] as [$from, $to, $code, $name, $permission, $flags]) {
            $transition = PipelineTransition::query()->firstOrCreate(
                [
                    'pipeline_id' => $pipeline->id,
                    'from_state_id' => $states[$from]->id,
                    'to_state_id' => $states[$to]->id,
                ],
                [
                    'name' => $name,
                    'code' => $code,
                    'description' => $name,
                    'required_permission' => $permission,
                    'guard_conditions' => null,
                    'requires_confirmation' => $flags['requires_confirmation'] ?? false,
                    'requires_comment' => $flags['requires_comment'] ?? false,
                    'requires_approval' => $flags['requires_approval'] ?? false,
                    'sort_order' => (count($transitions) + 1) * 10,
                    'is_active' => true,
                ],
            );

            if ($to === 'pending_approval') {
                $this->seedAction($transition, 5, 'trigger_approval', ['flow_code' => $definition['approval_flow']]);
            }

            $this->seedAction($transition, 10, 'update_field', ['field' => 'status', 'value' => $to]);

            $transitions["{$from}->{$to}"] = $transition;
        }

        return ['pipeline' => $pipeline, 'states' => $states, 'transitions' => $transitions];
    }

    /**
     * @param  array<string, string>  $config
     */
    private function seedAction(PipelineTransition $transition, int $order, string $type, array $config): void
    {
        PipelineTransitionAction::query()->firstOrCreate(
            ['pipeline_transition_id' => $transition->id, 'execution_order' => $order],
            [
                'action_type' => $type,
                'config' => $config,
                'is_async' => false,
                'on_failure' => 'abort',
                'is_active' => true,
            ],
        );
    }
}
