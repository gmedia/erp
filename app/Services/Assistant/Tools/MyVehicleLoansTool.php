<?php

namespace App\Services\Assistant\Tools;

use App\Actions\VehicleLoans\ListMyVehicleLoansAction;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\VehicleUnit;

/**
 * F1: daftar peminjaman kendaraan milik user yang sedang bertanya ke Asisten.
 *
 * Tujuan peminjaman dibungkus sebagai untrusted_text dan dipotong. Identitas
 * pribadi (SIM, telepon, email) tidak pernah diproyeksikan.
 */
final class MyVehicleLoansTool extends AbstractAssistantTool
{
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 50;

    /** @var list<string> */
    private const STATUSES = ['draft', 'approved', 'pickup_done', 'returned', 'cancelled'];

    public function __construct(private readonly ListMyVehicleLoansAction $action) {}

    public function name(): string
    {
        return 'my_vehicle_loans';
    }

    public function description(): string
    {
        return 'List vehicle loan requests submitted by the signed-in user, with loan code, status, '
            . 'vehicle, schedule and branch. Purpose text is truncated.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'status' => [
                    'type' => 'string',
                    'enum' => self::STATUSES,
                    'description' => 'Optional loan status filter.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'description' => 'Maximum rows to return (1-50). Defaults to 10.',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['vehicle_loan'];
    }

    public function scopeMode(): string
    {
        return 'owner';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $limit = $this->resolveLimit($args, self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $status = isset($args['status']) ? (string) $args['status'] : null;

        $loans = $this->action->execute($user, $limit, $status)->getCollection();

        $rows = $loans->map(fn (VehicleLoan $loan): array => $this->project($loan))->all();

        return new ToolInvocationResult(
            data: ['loans' => $rows],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * @return array{loan_code: string, status: string, vehicle_name: string|null, plate_number: string|null, start_at: string|null, end_at: string|null, branch_name: string|null, purpose: string}
     */
    private function project(VehicleLoan $loan): array
    {
        $unit = $loan->getRelationValue('vehicleUnit');
        $asset = $unit instanceof VehicleUnit ? $unit->getRelationValue('asset') : null;
        $branch = $loan->getRelationValue('branch');

        return [
            'loan_code' => (string) $loan->code,
            'status' => (string) $loan->status,
            'vehicle_name' => $asset instanceof Asset ? $asset->getAttribute('name') : null,
            'plate_number' => $unit instanceof VehicleUnit ? $unit->plate_number : null,
            'start_at' => $loan->start_at !== null ? $loan->start_at->toIso8601String() : null,
            'end_at' => $loan->end_at !== null ? $loan->end_at->toIso8601String() : null,
            'branch_name' => $branch instanceof Branch ? $branch->getAttribute('name') : null,
            'purpose' => ToolInvocationResult::truncateUntrustedText($loan->purpose),
        ];
    }
}
