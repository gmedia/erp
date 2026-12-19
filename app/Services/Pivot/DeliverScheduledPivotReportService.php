<?php

namespace App\Services\Pivot;

use App\Actions\Pivot\BuildPivotReportAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Exports\Concerns\TextSafeValueBinder;
use App\Exports\PivotReportExport;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Models\Branch;
use App\Models\Employment;
use App\Models\PivotReportDefinition;
use App\Models\PivotReportDelivery;
use App\Models\PivotReportSchedule;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\GenericAppNotification;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use App\Support\ExportStorage;
use App\Support\Pivot\PivotDatasetRegistry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Mesin Scheduled Pivot BI (T8B-BI1, #1648): CRUD jadwal, eksekusi terjadwal, dan unduhan hasil.
 *
 * Kelas ini juga menjadi adapter HTTP untuk rute `/api/pivot-schedules*` dan
 * `/api/pivot-deliveries/{pivotReportDelivery}/download`; seluruh gerbang otorisasi
 * (employment aktif, izin pivot_report + pivot_report.run, visibilitas definisi, dan
 * irisan scope cabang owner ∩ recipient ∩ schedule_branch) dipakai bersama oleh jalur
 * simpan maupun runtime sehingga tidak ada jalur yang melemahkan yang lain.
 */
class DeliverScheduledPivotReportService
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    private const TERMINATED_EMPLOYMENT_STATUSES = [
        'terminated',
        'resigned',
        'inactive',
        'dismissed',
        'retired',
    ];

    public function __construct(
        private readonly BuildPivotReportAction $builder,
        private readonly BranchScopeResolver $branchScope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        $items = PivotReportSchedule::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn ($query) => $query->where(
                fn ($inner) => $inner->where('branch_id', $branchId)->orWhereNull('branch_id'),
            ))
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $validated = $this->validateSchedulePayload($request, $companyId, null);

        $attributes = $this->scheduleAttributes($validated, $companyId, $request->user(), null);
        $attributes['next_run_at'] = $attributes['is_active']
            ? $this->computeNextRunAtFor($attributes)
            : null;

        $schedule = PivotReportSchedule::query()->create($attributes);

        return response()->json(['data' => $schedule], 201);
    }

    public function update(Request $request, PivotReportSchedule $pivotReportSchedule): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $this->authorizeScheduleAccess($request, $pivotReportSchedule, true);
        $validated = $this->validateSchedulePayload($request, $companyId, $pivotReportSchedule);

        $attributes = $this->scheduleAttributes(
            $validated,
            $companyId,
            $request->user(),
            $pivotReportSchedule,
        );
        $attributes['next_run_at'] = $attributes['is_active']
            ? $this->computeNextRunAtFor($attributes)
            : null;

        $pivotReportSchedule->fill($attributes);
        $pivotReportSchedule->save();

        return response()->json(['data' => $pivotReportSchedule->refresh()]);
    }

    public function destroy(Request $request, PivotReportSchedule $pivotReportSchedule): JsonResponse
    {
        $this->authorizeScheduleAccess($request, $pivotReportSchedule, true);
        $pivotReportSchedule->delete();

        return response()->json(null, 204);
    }

    public function deliveries(Request $request, PivotReportSchedule $pivotReportSchedule): JsonResponse
    {
        $this->authorizeScheduleAccess($request, $pivotReportSchedule, false);
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $items = $pivotReportSchedule->deliveries()
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function runNow(Request $request, PivotReportSchedule $pivotReportSchedule): JsonResponse
    {
        $this->authorizeScheduleAccess($request, $pivotReportSchedule, true);
        $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
        $deliveries = $this->deliverSchedule($pivotReportSchedule, $now);

        $pivotReportSchedule->forceFill(['last_run_at' => $now])->save();

        return response()->json(['data' => $deliveries]);
    }

    public function download(Request $request, PivotReportDelivery $pivotReportDelivery): StreamedResponse
    {
        $user = $request->user();

        if ($user === null || (int) $pivotReportDelivery->recipient_user_id !== (int) $user->id) {
            abort(404);
        }

        if (
            $pivotReportDelivery->status !== PivotReportDelivery::STATUS_DELIVERED
            || $pivotReportDelivery->storage_path === null
            || $pivotReportDelivery->storage_path === ''
        ) {
            abort(404);
        }

        if (
            $this->activeEmploymentInCompany($user, (int) $pivotReportDelivery->company_id) === null
            || ! $this->userHasPivotPermission($user, 'pivot_report')
        ) {
            abort(403);
        }

        $diskName = $pivotReportDelivery->storage_disk !== null && $pivotReportDelivery->storage_disk !== ''
            ? $pivotReportDelivery->storage_disk
            : ExportStorage::privateDiskName();
        $disk = Storage::disk($diskName);
        $path = $pivotReportDelivery->storage_path;

        if (! $disk->exists($path)) {
            abort(404);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $extension = $extension !== '' ? $extension : PivotReportSchedule::FORMAT_CSV;
        $contentType = $extension === PivotReportSchedule::FORMAT_XLSX
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv';

        return response()->streamDownload(
            function () use ($disk, $path): void {
                $stream = $disk->readStream($path);

                if (! is_resource($stream)) {
                    return;
                }

                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            'pivot-report-' . $pivotReportDelivery->ulid . '.' . $extension,
            [
                'Content-Type' => $contentType,
                'X-Content-Type-Options' => 'nosniff',
            ],
            'attachment',
        );
    }

    /**
     * Kirim seluruh jadwal aktif yang sudah jatuh tempo.
     *
     * @return array{schedules: int, delivered: int, skipped: int, failed: int}
     */
    public function dispatchDue(?CarbonInterface $now = null): array
    {
        $now = $this->appTimezone($now);
        $schedules = PivotReportSchedule::query()
            ->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('id')
            ->get();

        $summary = [
            'schedules' => $schedules->count(),
            'delivered' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        foreach ($schedules as $schedule) {
            foreach ($this->deliverSchedule($schedule, $now) as $delivery) {
                match ($delivery->status) {
                    PivotReportDelivery::STATUS_DELIVERED => $summary['delivered']++,
                    PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED => $summary['skipped']++,
                    default => $summary['failed']++,
                };
            }

            $schedule->forceFill([
                'last_run_at' => $now,
                'next_run_at' => $this->computeNextRunAt($schedule, $now),
            ])->save();
        }

        return $summary;
    }

    /**
     * Eksekusi satu jadwal untuk seluruh penerima, dengan gerbang RBAC yang sama dengan saat simpan.
     *
     * @return list<PivotReportDelivery>
     */
    public function deliverSchedule(PivotReportSchedule $schedule, ?CarbonInterface $now = null): array
    {
        $now = $this->appTimezone($now);
        $schedule->loadMissing('definition');
        $definition = $schedule->definition;
        $companyId = (int) $schedule->company_id;
        $owner = User::query()->find($schedule->owner_user_id);

        $ownerFailure = $this->ownerAuthorizationFailure($schedule, $definition, $owner);
        $ownerBranches = [];

        if ($ownerFailure === null) {
            $ownerBranches = $this->branchScope->strictAllowedBranchIds($owner, $companyId);

            if ($ownerBranches === []) {
                $ownerFailure = 'owner_unauthorized';
            }
        }

        $deliveries = [];
        $recipientIds = array_values(array_unique(array_map('intval', (array) ($schedule->recipient_user_ids ?? []))));

        foreach ($recipientIds as $recipientId) {
            $recipient = User::query()->find($recipientId);

            if ($recipient === null) {
                continue;
            }

            if ($ownerFailure !== null) {
                $deliveries[] = $this->recordDelivery(
                    $schedule,
                    $recipientId,
                    PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED,
                    [],
                    null,
                    null,
                    0,
                    $ownerFailure,
                    null,
                );

                continue;
            }

            $authorization = $this->authorizeRecipient($schedule, $definition, $ownerBranches, $recipient);

            if (! $authorization['ok']) {
                $deliveries[] = $this->recordDelivery(
                    $schedule,
                    $recipientId,
                    PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED,
                    [],
                    null,
                    null,
                    0,
                    $authorization['reason'],
                    null,
                );

                continue;
            }

            $deliveries[] = $this->deliverToRecipient(
                $schedule,
                $definition,
                $recipient,
                $authorization['branches'],
                $now,
            );
        }

        return $deliveries;
    }

    /**
     * Resolve date_window relatif dalam zona Asia/Jakarta (WIB), selalu <= 366 hari.
     *
     * @return array{0: string, 1: string} [date_from, date_to] format Y-m-d
     */
    public function resolveDateWindow(string $window, ?CarbonInterface $now = null): array
    {
        $local = $now !== null
            ? CarbonImmutable::instance($now)->setTimezone('Asia/Jakarta')
            : CarbonImmutable::now('Asia/Jakarta');
        $today = $local->startOfDay();

        [$from, $to] = match ($window) {
            PivotReportSchedule::WINDOW_YESTERDAY => [$today->subDay(), $today->subDay()],
            PivotReportSchedule::WINDOW_LAST_7_DAYS => [$today->subDays(6), $today],
            PivotReportSchedule::WINDOW_LAST_30_DAYS => [$today->subDays(29), $today],
            PivotReportSchedule::WINDOW_MONTH_TO_DATE => [$today->startOfMonth(), $today],
            PivotReportSchedule::WINDOW_PREVIOUS_MONTH => [
                $today->startOfMonth()->subMonthNoOverflow(),
                $today->startOfMonth()->subDay(),
            ],
            PivotReportSchedule::WINDOW_QUARTER_TO_DATE => [
                $today->setDate($today->year, intdiv($today->month - 1, 3) * 3 + 1, 1),
                $today,
            ],
            default => throw ValidationException::withMessages([
                'date_window' => [__('pivot_bi.schedule_invalid_date_window')],
            ]),
        };

        if ($from->gt($to) || $from->diffInDays($to) > PivotDatasetRegistry::MAX_DATE_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'date_window' => [__('pivot_bi.date_range_exceeded')],
            ]);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    public function computeNextRunAt(PivotReportSchedule $schedule, ?CarbonInterface $now = null): CarbonImmutable
    {
        return $this->computeNextRunAtFor([
            'frequency' => $schedule->frequency,
            'run_hour_wib' => $schedule->run_hour_wib,
            'day_of_week' => $schedule->day_of_week,
            'day_of_month' => $schedule->day_of_month,
        ], $now);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSchedulePayload(
        Request $request,
        int $companyId,
        ?PivotReportSchedule $existing,
    ): array {
        $input = $existing !== null
            ? array_merge($this->schedulePayload($existing), $request->all())
            : $request->all();

        $input['run_hour_wib'] = $input['run_hour_wib'] ?? 7;
        $input['is_active'] = $input['is_active'] ?? true;

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:160'],
            'pivot_report_definition_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'frequency' => ['required', 'string', Rule::in(PivotReportSchedule::FREQUENCIES)],
            'run_hour_wib' => ['required', 'integer', 'between:0,23'],
            'day_of_week' => [
                'nullable',
                'integer',
                'between:1,7',
                Rule::requiredIf(($input['frequency'] ?? null) === PivotReportSchedule::FREQUENCY_WEEKLY),
            ],
            'day_of_month' => [
                'nullable',
                'integer',
                'between:1,28',
                Rule::requiredIf(($input['frequency'] ?? null) === PivotReportSchedule::FREQUENCY_MONTHLY),
            ],
            'date_window' => ['required', 'string', Rule::in(PivotReportSchedule::DATE_WINDOWS)],
            'export_format' => ['required', 'string', Rule::in(PivotReportSchedule::EXPORT_FORMATS)],
            'delivery_channels' => ['required', 'array', 'min:1'],
            'delivery_channels.*' => ['string', 'distinct', Rule::in(PivotReportSchedule::DELIVERY_CHANNELS)],
            'recipient_user_ids' => ['required', 'array', 'min:1', 'max:25'],
            'recipient_user_ids.*' => ['integer', 'distinct'],
            'is_active' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $data */
        $data = $validator->validated();
        $data['branch_id'] = $data['branch_id'] ?? null;
        $data['day_of_week'] = $data['day_of_week'] ?? null;
        $data['day_of_month'] = $data['day_of_month'] ?? null;
        $definition = PivotReportDefinition::query()
            ->whereKey((int) $data['pivot_report_definition_id'])
            ->where('company_id', $companyId)
            ->first();

        if ($definition === null) {
            throw ValidationException::withMessages([
                'pivot_report_definition_id' => [__('pivot_bi.schedule_definition_not_found')],
            ]);
        }

        $this->assertBranchInCompany($data['branch_id'] ?? null, $companyId);

        $requester = $request->user();

        if (
            ! $requester instanceof User
            || $this->activeEmploymentInCompany($requester, $companyId) === null
            || ! $this->userHasPivotPermissions($requester)
            || ! $this->definitionVisibleTo($definition, $requester)
        ) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        $requesterBranches = $this->branchScope->strictAllowedBranchIds($requester, $companyId);

        if ($requesterBranches === []) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        $scheduleBranchId = $data['branch_id'] !== null ? (int) $data['branch_id'] : null;

        if ($scheduleBranchId !== null && ! in_array($scheduleBranchId, $requesterBranches, true)) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $recipientIds = array_values(array_unique(array_map('intval', (array) $data['recipient_user_ids'])));
        $recipients = User::query()->whereIn('id', $recipientIds)->get()->keyBy('id');
        $errors = [];

        foreach ($recipientIds as $recipientId) {
            $recipient = $recipients->get($recipientId);

            if (
                $recipient === null
                || $this->activeEmploymentInCompany($recipient, $companyId) === null
                || ! $this->userHasPivotPermissions($recipient)
                || ! $this->definitionVisibleTo($definition, $recipient)
            ) {
                $errors['recipient_user_ids'][] = __('pivot_bi.schedule_recipient_unauthorized');

                continue;
            }

            $recipientBranches = $this->branchScope->strictAllowedBranchIds($recipient, $companyId);

            if ($this->intersectBranches($requesterBranches, $recipientBranches, $scheduleBranchId) === []) {
                $errors['recipient_user_ids'][] = __('pivot_bi.schedule_branch_scope_empty');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $data['recipient_user_ids'] = $recipientIds;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function scheduleAttributes(
        array $data,
        int $companyId,
        ?User $requester,
        ?PivotReportSchedule $existing,
    ): array {
        $frequency = (string) $data['frequency'];

        return [
            'company_id' => $companyId,
            'pivot_report_definition_id' => (int) $data['pivot_report_definition_id'],
            'owner_user_id' => $existing !== null ? (int) $existing->owner_user_id : (int) $requester?->id,
            'branch_id' => $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
            'name' => (string) $data['name'],
            'frequency' => $frequency,
            'run_hour_wib' => (int) $data['run_hour_wib'],
            'day_of_week' => $frequency === PivotReportSchedule::FREQUENCY_WEEKLY ? (int) $data['day_of_week'] : null,
            'day_of_month' => $frequency === PivotReportSchedule::FREQUENCY_MONTHLY ? (int) $data['day_of_month'] : null,
            'date_window' => (string) $data['date_window'],
            'export_format' => (string) $data['export_format'],
            'delivery_channels' => array_values(array_unique(array_map('strval', (array) $data['delivery_channels']))),
            'recipient_user_ids' => array_values(array_unique(array_map('intval', (array) $data['recipient_user_ids']))),
            'is_active' => (bool) $data['is_active'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schedulePayload(PivotReportSchedule $schedule): array
    {
        return [
            'name' => $schedule->name,
            'pivot_report_definition_id' => $schedule->pivot_report_definition_id,
            'branch_id' => $schedule->branch_id,
            'frequency' => $schedule->frequency,
            'run_hour_wib' => $schedule->run_hour_wib,
            'day_of_week' => $schedule->day_of_week,
            'day_of_month' => $schedule->day_of_month,
            'date_window' => $schedule->date_window,
            'export_format' => $schedule->export_format,
            'delivery_channels' => $schedule->delivery_channels,
            'recipient_user_ids' => $schedule->recipient_user_ids,
            'is_active' => $schedule->is_active,
        ];
    }

    private function assertBranchInCompany(mixed $branchId, int $companyId): void
    {
        if ($branchId === null) {
            return;
        }

        $branch = Branch::query()->whereKey((int) $branchId)->first();
        $branchCompanyId = $branch !== null
            ? ($branch->company_id ?? app(CompanyScopeResolver::class)->defaultCompanyId())
            : null;

        if ($branch === null || $branchCompanyId === null || (int) $branchCompanyId !== $companyId) {
            throw ValidationException::withMessages([
                'branch_id' => [__('pivot_bi.schedule_branch_not_found')],
            ]);
        }
    }

    private function authorizeScheduleAccess(
        Request $request,
        PivotReportSchedule $schedule,
        bool $requireOwnerOrViewAll,
    ): User {
        $requester = $request->user();

        if (! $requester instanceof User) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        $companyId = (int) $schedule->company_id;

        if ($this->activeEmploymentInCompany($requester, $companyId) === null) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        if ((int) $schedule->owner_user_id === (int) $requester->id) {
            return $requester;
        }

        if ($this->branchScope->userCanViewAllBranches($requester)) {
            return $requester;
        }

        if ($requireOwnerOrViewAll) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        $allowedBranches = $this->branchScope->strictAllowedBranchIds($requester, $companyId);
        $scheduleBranchId = $schedule->branch_id !== null ? (int) $schedule->branch_id : null;

        if ($scheduleBranchId !== null && in_array($scheduleBranchId, $allowedBranches, true)) {
            return $requester;
        }

        throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
    }

    private function ownerAuthorizationFailure(
        PivotReportSchedule $schedule,
        PivotReportDefinition $definition,
        ?User $owner,
    ): ?string {
        $companyId = (int) $schedule->company_id;

        if ((int) $definition->company_id !== $companyId) {
            return 'definition_missing';
        }

        if (
            $owner === null
            || $this->activeEmploymentInCompany($owner, $companyId) === null
            || ! $this->userHasPivotPermissions($owner)
            || ! $this->definitionVisibleTo($definition, $owner)
        ) {
            return 'owner_unauthorized';
        }

        return null;
    }

    /**
     * @param  list<int>  $ownerBranches
     * @return array{ok: bool, reason: ?string, branches: list<int>}
     */
    private function authorizeRecipient(
        PivotReportSchedule $schedule,
        PivotReportDefinition $definition,
        array $ownerBranches,
        User $recipient,
    ): array {
        $companyId = (int) $schedule->company_id;

        if (
            $this->activeEmploymentInCompany($recipient, $companyId) === null
            || ! $this->userHasPivotPermissions($recipient)
        ) {
            return ['ok' => false, 'reason' => 'recipient_unauthorized', 'branches' => []];
        }

        if (! $this->definitionVisibleTo($definition, $recipient)) {
            return ['ok' => false, 'reason' => 'definition_forbidden', 'branches' => []];
        }

        $recipientBranches = $this->branchScope->strictAllowedBranchIds($recipient, $companyId);
        $scheduleBranchId = $schedule->branch_id !== null ? (int) $schedule->branch_id : null;
        $effective = $this->intersectBranches($ownerBranches, $recipientBranches, $scheduleBranchId);

        if ($effective === []) {
            return ['ok' => false, 'reason' => 'branch_scope_empty', 'branches' => []];
        }

        return ['ok' => true, 'reason' => null, 'branches' => $effective];
    }

    /**
     * @param  list<int>  $effectiveBranches
     */
    private function deliverToRecipient(
        PivotReportSchedule $schedule,
        PivotReportDefinition $definition,
        User $recipient,
        array $effectiveBranches,
        CarbonImmutable $now,
    ): PivotReportDelivery {
        $companyId = (int) $schedule->company_id;

        try {
            [$dateFrom, $dateTo] = $this->resolveDateWindow((string) $schedule->date_window, $now);
            $config = array_merge((array) $definition->config, [
                'dataset' => $definition->dataset,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]);
            $result = $this->builder->execute($config, $companyId, $effectiveBranches);
            $path = $this->storeExport($schedule, $definition, $config, $result);
            $delivery = $this->recordDelivery(
                $schedule,
                (int) $recipient->id,
                PivotReportDelivery::STATUS_DELIVERED,
                $effectiveBranches,
                ExportStorage::privateDiskName(),
                $path,
                count($result['rows']),
                null,
                $now,
            );
            $this->notifyRecipient($schedule, $delivery, $recipient, $definition);

            return $delivery;
        } catch (ApiErrorException $exception) {
            return $this->recordDelivery(
                $schedule,
                (int) $recipient->id,
                PivotReportDelivery::STATUS_FAILED,
                $effectiveBranches,
                null,
                null,
                0,
                $exception->errorCode,
                null,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->recordDelivery(
                $schedule,
                (int) $recipient->id,
                PivotReportDelivery::STATUS_FAILED,
                $effectiveBranches,
                null,
                null,
                0,
                'export_failed',
                null,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}  $result
     */
    private function storeExport(
        PivotReportSchedule $schedule,
        PivotReportDefinition $definition,
        array $config,
        array $result,
    ): string {
        $datasetDefinition = PivotDatasetRegistry::definition((string) $definition->dataset);
        $metricKeys = array_values(array_map('strval', (array) ($config['metrics'] ?? [])));
        $metricLabels = array_map(
            static fn (string $key): string => $datasetDefinition['metrics'][$key]['label'],
            $metricKeys,
        );
        $rowKeys = array_values(array_map('strval', (array) ($config['rows'] ?? [])));
        $rowsHeading = implode(' / ', array_map(
            static fn (string $key): string => $datasetDefinition['dimensions'][$key]['label'],
            $rowKeys,
        )) ?: 'Total';

        $format = $schedule->export_format === PivotReportSchedule::FORMAT_XLSX
            ? PivotReportSchedule::FORMAT_XLSX
            : PivotReportSchedule::FORMAT_CSV;
        $writerType = $format === PivotReportSchedule::FORMAT_XLSX ? ExcelFormat::XLSX : ExcelFormat::CSV;
        $diskName = ExportStorage::privateDiskName();
        $path = sprintf(
            'pivot-schedules/%d/%s/%s.%s',
            $schedule->company_id,
            $schedule->ulid,
            strtolower((string) Str::ulid()),
            $format,
        );

        // Netralisasi formula wajib untuk CSV maupun XLSX (bukan hanya CSV seperti ekspor publik).
        TextSafeValueBinder::neutralizeFormulaPrefixes(true);

        try {
            Excel::store(
                new PivotReportExport(
                    $this->neutralizeExportLabels($result),
                    $metricKeys,
                    $metricLabels,
                    $rowsHeading,
                ),
                $path,
                $diskName,
                $writerType,
            );
        } catch (Throwable $exception) {
            Storage::disk($diskName)->delete($path);

            throw $exception;
        } finally {
            TextSafeValueBinder::neutralizeFormulaPrefixes(false);
            Cell::setValueBinder(app(config('excel.value_binder.default', DefaultValueBinder::class)));
        }

        return $path;
    }

    /**
     * Netralkan label dimensi sebelum masuk PivotReportExport, termasuk string angka negatif
     * yang oleh TextSafeValueBinder akan diperlakukan sebagai angka (mis. "-100").
     *
     * @param  array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}  $result
     * @return array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}
     */
    private function neutralizeExportLabels(array $result): array
    {
        $result['rows'] = array_map(fn (array $row): array => [
            'key' => (string) $row['key'],
            'label' => $this->neutralizeCellText((string) $row['label']),
        ], $result['rows']);
        $result['columns'] = array_map(fn (array $column): array => [
            'key' => (string) $column['key'],
            'label' => $this->neutralizeCellText((string) $column['label']),
        ], $result['columns']);

        return $result;
    }

    private function neutralizeCellText(string $text): string
    {
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * @param  list<int>  $effectiveBranches
     */
    private function recordDelivery(
        PivotReportSchedule $schedule,
        int $recipientUserId,
        string $status,
        array $effectiveBranches,
        ?string $storageDisk,
        ?string $storagePath,
        int $rowCount,
        ?string $reasonCode,
        ?CarbonImmutable $deliveredAt,
    ): PivotReportDelivery {
        return PivotReportDelivery::query()->create([
            'company_id' => $schedule->company_id,
            'pivot_report_schedule_id' => $schedule->id,
            'recipient_user_id' => $recipientUserId,
            'status' => $status,
            'effective_branch_ids_json' => $effectiveBranches,
            'storage_disk' => $storageDisk,
            'storage_path' => $storagePath,
            'row_count' => $rowCount,
            'reason_code' => $reasonCode,
            'delivered_at' => $deliveredAt,
        ]);
    }

    private function notifyRecipient(
        PivotReportSchedule $schedule,
        PivotReportDelivery $delivery,
        User $recipient,
        PivotReportDefinition $definition,
    ): void {
        $channels = array_values(array_unique(array_map('strval', (array) ($schedule->delivery_channels ?? []))));

        if ($channels === []) {
            return;
        }

        $targetUrl = '/api/pivot-deliveries/' . $delivery->ulid . '/download';
        $title = __('pivot_bi.schedule_delivery_title', ['name' => $schedule->name]);
        $body = __('pivot_bi.schedule_delivery_body', [
            'name' => $schedule->name,
            'dataset' => $definition->dataset,
        ]);

        if (in_array(PivotReportSchedule::CHANNEL_IN_APP, $channels, true)) {
            DatabaseNotification::create([
                'id' => (string) Str::uuid(),
                'type' => GenericAppNotification::class,
                'notifiable_type' => $recipient->getMorphClass(),
                'notifiable_id' => $recipient->id,
                'data' => [
                    'event_key' => 'pivot_report.schedule_delivered',
                    'title' => $title,
                    'body' => $body,
                    'target_url' => $targetUrl,
                    'delivery_ulid' => $delivery->ulid,
                ],
                'dedupe_key' => 'pivot_report.schedule_delivered:' . $delivery->ulid . ':database',
            ]);
        }

        if (
            in_array(PivotReportSchedule::CHANNEL_EMAIL, $channels, true)
            && $recipient->email !== ''
        ) {
            Mail::send(new GenericAppNotification(
                'pivot_report.schedule_delivered',
                ['title' => $title, 'body' => $body],
                $targetUrl,
                $recipient->email,
                (string) (Setting::get('company_name') ?? config('app.name', 'ERP')),
            ));
        }
    }

    /**
     * @param  list<int>  $ownerBranches
     * @param  list<int>  $recipientBranches
     * @return list<int>
     */
    private function intersectBranches(array $ownerBranches, array $recipientBranches, ?int $scheduleBranchId): array
    {
        $ids = array_map('intval', array_intersect($ownerBranches, $recipientBranches));

        if ($scheduleBranchId !== null) {
            $ids = array_values(array_filter($ids, static fn (int $id): bool => $id === $scheduleBranchId));
        }

        sort($ids, SORT_NUMERIC);

        return array_values(array_unique($ids));
    }

    private function definitionVisibleTo(PivotReportDefinition $definition, User $user): bool
    {
        return $definition->is_shared
            || ($definition->created_by !== null && (int) $definition->created_by === (int) $user->id);
    }

    private function activeEmploymentInCompany(User $user, int $companyId): ?Employment
    {
        $employee = $user->employee;

        if ($employee === null) {
            return null;
        }

        $employment = $employee->currentEmployment;

        if ($employment === null || ! $employment->is_current) {
            return null;
        }

        if ($employment->termination_date !== null && ! $employment->termination_date->isFuture()) {
            return null;
        }

        $status = strtolower((string) ($employment->employment_status ?? ''));

        if (in_array($status, self::TERMINATED_EMPLOYMENT_STATUSES, true)) {
            return null;
        }

        $employmentCompanyId = $employment->company_id ?? $employment->branch?->company_id;

        if ($employmentCompanyId === null || (int) $employmentCompanyId !== $companyId) {
            return null;
        }

        return $employment;
    }

    private function userHasPivotPermission(User $user, string $permission): bool
    {
        return $user->employee?->hasPermission($permission) ?? false;
    }

    private function userHasPivotPermissions(User $user): bool
    {
        return $this->userHasPivotPermission($user, 'pivot_report')
            && $this->userHasPivotPermission($user, 'pivot_report.run');
    }

    private function appTimezone(?CarbonInterface $now = null): CarbonImmutable
    {
        $timezone = (string) config('app.timezone', 'UTC');

        return ($now !== null ? CarbonImmutable::instance($now) : CarbonImmutable::now($timezone))
            ->setTimezone($timezone);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function computeNextRunAtFor(array $fields, ?CarbonInterface $now = null): CarbonImmutable
    {
        $local = $now !== null
            ? CarbonImmutable::instance($now)->setTimezone('Asia/Jakarta')
            : CarbonImmutable::now('Asia/Jakarta');
        $hour = max(0, min(23, (int) ($fields['run_hour_wib'] ?? 7)));
        $frequency = (string) ($fields['frequency'] ?? PivotReportSchedule::FREQUENCY_DAILY);

        if ($frequency === PivotReportSchedule::FREQUENCY_WEEKLY) {
            $targetDow = max(1, min(7, (int) ($fields['day_of_week'] ?? 1)));
            $candidate = $local->startOfDay()->setTime($hour, 0, 0);
            $candidate = $candidate->addDays(($targetDow - $candidate->dayOfWeekIso + 7) % 7);

            if ($candidate->lte($local)) {
                $candidate = $candidate->addWeek();
            }
        } elseif ($frequency === PivotReportSchedule::FREQUENCY_MONTHLY) {
            $day = max(1, min(28, (int) ($fields['day_of_month'] ?? 1)));
            $candidate = $local->startOfMonth()->setDate($local->year, $local->month, $day)->setTime($hour, 0, 0);

            if ($candidate->lte($local)) {
                $nextMonth = $local->startOfMonth()->addMonthNoOverflow();
                $candidate = $nextMonth->setDate($nextMonth->year, $nextMonth->month, $day)->setTime($hour, 0, 0);
            }
        } else {
            $candidate = $local->setTime($hour, 0, 0);

            if ($candidate->lte($local)) {
                $candidate = $candidate->addDay();
            }
        }

        return $candidate->setTimezone((string) config('app.timezone', 'UTC'));
    }
}
