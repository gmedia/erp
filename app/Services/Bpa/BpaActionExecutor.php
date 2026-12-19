<?php

declare(strict_types=1);

namespace App\Services\Bpa;

use App\Exceptions\ApiErrorException;
use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Notifications\GenericAppNotification;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookPayloadSerializer;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Access\BranchScopeResolver;
use App\Support\DomainEvents\ErpDomainEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Koordinator aksi aman BPA (T8B-BPA2, #1641).
 *
 * Empat aksi tertutup (tanpa URL/email eksternal bebas):
 * - `send_in_app_notification` ke <= 25 user aktif non-terminated di perusahaan event yang
 *   punya visibilitas cabang atas cabang event (via {@see BranchScopeResolver}).
 * - `send_email_notification` mengantre {@see GenericAppNotification} ke penerima terotorisasi yang sama.
 * - `dispatch_webhook` ke {@see WebhookEndpoint} aktif milik perusahaan event (by ULID) lewat
 *   {@see WebhookDispatcher} sehingga guard SSRF {@see WebhookUrlValidator} tetap berlaku.
 * - `create_follow_up_note` menambah jejak activity log terstruktur tanpa menyentuh kolom GL.
 */
final class BpaActionExecutor
{
    public const TYPE_IN_APP = 'send_in_app_notification';

    public const TYPE_EMAIL = 'send_email_notification';

    public const TYPE_WEBHOOK = 'dispatch_webhook';

    public const TYPE_NOTE = 'create_follow_up_note';

    public const ACTION_TYPES = [
        self::TYPE_IN_APP,
        self::TYPE_EMAIL,
        self::TYPE_WEBHOOK,
        self::TYPE_NOTE,
    ];

    public const MAX_ACTIONS = 10;

    public const MAX_RECIPIENTS = 25;

    /**
     * Status employment yang dianggap sudah berhenti (selain termination_date terisi).
     *
     * @var list<string>
     */
    private const TERMINATED_STATUSES = ['terminated', 'resigned', 'inactive', 'retired', 'dismissed'];

    /**
     * Kunci parameter yang diizinkan per tipe aksi (flat atau di dalam `config`).
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_PARAMS = [
        self::TYPE_IN_APP => ['title', 'message'],
        self::TYPE_EMAIL => ['subject', 'title', 'message'],
        self::TYPE_WEBHOOK => ['webhook_endpoint_ulid'],
        self::TYPE_NOTE => ['note', 'message'],
    ];

    public function __construct(
        private readonly WebhookDispatcher $webhookDispatcher,
        private readonly BranchScopeResolver $branchScopeResolver,
        private readonly ?WebhookPayloadSerializer $serializer = null,
    ) {}

    /**
     * Validasi konfigurasi aksi secara ketat; lempar 422 `bpa.invalid_action_config` bila tidak sah.
     */
    public function validateActions(array $actions): bool
    {
        if ($actions === [] || ! array_is_list($actions) || count($actions) > self::MAX_ACTIONS) {
            $this->invalidAction();
        }

        foreach ($actions as $action) {
            if (! is_array($action)) {
                $this->invalidAction();
            }

            $this->validateAction($action);
        }

        return true;
    }

    /**
     * Jalankan seluruh aksi aturan; mengembalikan ringkasan untuk `actions_summary_json`.
     *
     * @return list<array<string, mixed>>
     */
    public function execute(BpaRule $rule, ErpDomainEvent $event, ?BpaRuleExecution $execution = null): array
    {
        $actions = $rule->actions_json ?? [];

        $summary = [];

        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }

            try {
                $normalized = $this->normalizeAction($action);
                $type = $normalized['type'] ?? null;

                if (! is_string($type)) {
                    $summary[] = ['type' => 'unknown', 'status' => 'skipped_invalid'];

                    continue;
                }

                $summary[] = match ($type) {
                    self::TYPE_IN_APP => $this->sendInAppNotification($rule, $event, $execution, $normalized),
                    self::TYPE_EMAIL => $this->sendEmailNotification($rule, $event, $normalized),
                    self::TYPE_WEBHOOK => $this->dispatchWebhook($rule, $event, $normalized),
                    self::TYPE_NOTE => $this->createFollowUpNote($rule, $event, $execution, $normalized),
                    default => ['type' => $type, 'status' => 'skipped_unsupported'],
                };
            } catch (Throwable $exception) {
                $summary[] = [
                    'type' => is_string($action['type'] ?? null) ? $action['type'] : 'unknown',
                    'status' => 'failed',
                    'error' => Str::limit($exception->getMessage(), 200),
                ];
            }
        }

        return $summary;
    }

    private function validateAction(array $action): void
    {
        $normalized = $this->normalizeAction($action);
        $type = $normalized['type'] ?? null;

        if (! is_string($type) || ! in_array($type, self::ACTION_TYPES, true)) {
            $this->invalidAction();
        }

        $params = $normalized;
        unset($params['type']);

        foreach (array_keys($params) as $key) {
            if (! in_array($key, self::ALLOWED_PARAMS[$type], true)) {
                $this->invalidAction();
            }
        }

        match ($type) {
            self::TYPE_IN_APP => $this->validateOptionalStrings($params, ['title' => 160, 'message' => 500]),
            self::TYPE_EMAIL => $this->validateOptionalStrings($params, ['subject' => 200, 'title' => 160, 'message' => 1000]),
            self::TYPE_WEBHOOK => $this->validateWebhookAction($params),
            self::TYPE_NOTE => $this->validateNoteAction($params),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, int>  $limits
     */
    private function validateOptionalStrings(array $params, array $limits): void
    {
        foreach ($limits as $key => $maxLength) {
            if (! array_key_exists($key, $params)) {
                continue;
            }

            $value = $params[$key];

            if (! is_string($value) || mb_strlen($value) > $maxLength) {
                $this->invalidAction();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function validateWebhookAction(array $params): void
    {
        $ulid = $params['webhook_endpoint_ulid'] ?? null;

        if (! is_string($ulid) || ! Str::isUlid($ulid)) {
            $this->invalidAction();
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function validateNoteAction(array $params): void
    {
        $this->validateOptionalStrings($params, ['note' => 500, 'message' => 500]);

        $note = $params['note'] ?? $params['message'] ?? null;

        if (! is_string($note) || trim($note) === '') {
            $this->invalidAction();
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function normalizeAction(array $action): array
    {
        $type = $action['type'] ?? null;

        if (array_key_exists('config', $action)) {
            $config = $action['config'];

            if (! is_array($config) || ($config !== [] && array_is_list($config))) {
                $this->invalidAction();
            }

            foreach (array_keys($action) as $key) {
                if (! in_array($key, ['type', 'config'], true)) {
                    $this->invalidAction();
                }
            }

            $config['type'] = $type;

            return $config;
        }

        return $action;
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(ErpDomainEvent $event): Collection
    {
        $recipients = new Collection;

        $query = User::query()
            ->whereHas('employee.currentEmployment', function (Builder $employment) use ($event): void {
                $employment->where('company_id', $event->companyId)
                    ->where('is_current', true)
                    ->where(function (Builder $inner): void {
                        $inner->whereNull('termination_date')
                            ->orWhereDate('termination_date', '>', now()->toDateString());
                    })
                    ->where(function (Builder $inner): void {
                        $inner->whereNull('employment_status')
                            ->orWhereNotIn('employment_status', self::TERMINATED_STATUSES);
                    });
            })
            ->with(['employee.currentEmployment']);

        foreach ($query->lazyById(100) as $user) {
            if (! $this->hasBranchVisibility($user, $event)) {
                continue;
            }

            $recipients->push($user);

            if ($recipients->count() >= self::MAX_RECIPIENTS) {
                break;
            }
        }

        return $recipients;
    }

    private function hasBranchVisibility(User $user, ErpDomainEvent $event): bool
    {
        $allowedBranchIds = $this->branchScopeResolver->allowedBranchIds($user, $event->companyId);

        if ($event->branchId !== null) {
            return in_array($event->branchId, $allowedBranchIds, true);
        }

        return $allowedBranchIds !== [] || $this->branchScopeResolver->userCanViewAllBranches($user);
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function sendInAppNotification(BpaRule $rule, ErpDomainEvent $event, ?BpaRuleExecution $execution, array $action): array
    {
        $recipients = $this->recipients($event);
        $title = $this->stringParam($action, 'title') ?? $rule->name;
        $message = $this->stringParam($action, 'message')
            ?? sprintf('BPA rule "%s" matched %s.', $rule->name, $event->eventName);
        $created = 0;

        foreach ($recipients as $recipient) {
            $notification = DatabaseNotification::query()->firstOrCreate(
                ['dedupe_key' => $this->dedupeKey($rule, $event, $recipient, 'in_app')],
                [
                    'id' => (string) Str::uuid(),
                    'type' => GenericAppNotification::class,
                    'notifiable_type' => $recipient->getMorphClass(),
                    'notifiable_id' => $recipient->id,
                    'data' => [
                        'event_key' => 'bpa.rule.triggered',
                        'title' => $title,
                        'body' => $message,
                        'target_url' => '/bpa-rules/' . $rule->ulid,
                        'bpa_rule_ulid' => $rule->ulid,
                        'bpa_rule_execution_ulid' => $execution?->ulid,
                    ],
                ],
            );

            if ($notification->wasRecentlyCreated) {
                $created++;
            }
        }

        return [
            'type' => self::TYPE_IN_APP,
            'status' => 'executed',
            'recipients' => $recipients->count(),
            'created' => $created,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function sendEmailNotification(BpaRule $rule, ErpDomainEvent $event, array $action): array
    {
        $recipients = $this->recipients($event)
            ->filter(fn (User $user): bool => $user->email !== '')
            ->take(self::MAX_RECIPIENTS)
            ->values();

        $subject = $this->stringParam($action, 'subject')
            ?? $this->stringParam($action, 'title')
            ?? $rule->name;
        $message = $this->stringParam($action, 'message')
            ?? sprintf('BPA rule "%s" matched %s.', $rule->name, $event->eventName);
        $companyName = (string) (Setting::get('company_name') ?? config('app.name', 'ERP'));

        foreach ($recipients as $recipient) {
            Mail::to($recipient->email)->queue(new GenericAppNotification(
                eventKey: 'bpa.rule.triggered',
                payload: ['title' => $subject, 'body' => $message],
                targetUrl: '/bpa-rules/' . $rule->ulid,
                recipientEmail: (string) $recipient->email,
                companyName: $companyName,
            ));
        }

        return [
            'type' => self::TYPE_EMAIL,
            'status' => 'queued',
            'recipients' => $recipients->count(),
            'queued' => $recipients->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function dispatchWebhook(BpaRule $rule, ErpDomainEvent $event, array $action): array
    {
        $ulid = $this->stringParam($action, 'webhook_endpoint_ulid');

        if ($ulid === null) {
            return ['type' => self::TYPE_WEBHOOK, 'status' => 'skipped_invalid'];
        }

        $endpoint = WebhookEndpoint::query()
            ->where('company_id', $event->companyId)
            ->where('ulid', strtolower($ulid))
            ->where('is_active', true)
            ->first();

        if ($endpoint === null) {
            return ['type' => self::TYPE_WEBHOOK, 'status' => 'skipped_endpoint_unavailable'];
        }

        if (! $this->endpointMatchesBranch($endpoint, $event->branchId)) {
            return ['type' => self::TYPE_WEBHOOK, 'status' => 'skipped_branch_mismatch'];
        }

        if (! $endpoint->subscribesTo($event->eventName)) {
            return ['type' => self::TYPE_WEBHOOK, 'status' => 'skipped_event_not_subscribed'];
        }

        $data = $this->serializer()->data($event->eventName, $event->payload);

        $delivery = $this->webhookDispatcher->queue(
            $endpoint,
            $event->eventName,
            $data,
            sprintf('bpa:%d:%s', $rule->id, $event->idempotencyKey),
        );

        return [
            'type' => self::TYPE_WEBHOOK,
            'status' => 'queued',
            'delivery_ulid' => $delivery->ulid,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function createFollowUpNote(BpaRule $rule, ErpDomainEvent $event, ?BpaRuleExecution $execution, array $action): array
    {
        $note = $this->stringParam($action, 'note')
            ?? $this->stringParam($action, 'message')
            ?? 'BPA rule triggered.';

        activity('bpa')
            ->performedOn($rule)
            ->withProperties([
                'event' => 'bpa.follow_up_note',
                'bpa_rule_ulid' => $rule->ulid,
                'bpa_rule_execution_ulid' => $execution?->ulid,
                'event_name' => $event->eventName,
                'event_idempotency_key' => $event->idempotencyKey,
                'subject_type' => $event->subjectType,
                'subject_ulid' => $event->subjectUlid,
                'note' => $note,
            ])
            ->log('bpa.follow_up_note');

        return [
            'type' => self::TYPE_NOTE,
            'status' => 'logged',
            'tag' => 'bpa.follow_up_note',
        ];
    }

    private function endpointMatchesBranch(WebhookEndpoint $endpoint, ?int $branchId): bool
    {
        if ($branchId === null) {
            return $endpoint->branch_id === null;
        }

        return $endpoint->branch_id === null || $endpoint->branch_id === $branchId;
    }

    private function dedupeKey(BpaRule $rule, ErpDomainEvent $event, User $recipient, string $channel): string
    {
        return sprintf(
            'bpa:%d:%s:%d:%s',
            $rule->id,
            hash('sha256', $event->idempotencyKey),
            $recipient->id,
            $channel,
        );
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function stringParam(array $action, string $key): ?string
    {
        $value = $action[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function serializer(): WebhookPayloadSerializer
    {
        return $this->serializer ?? app(WebhookPayloadSerializer::class);
    }

    private function invalidAction(): never
    {
        throw ApiErrorException::translated(422, 'bpa.invalid_action_config', 'bpa.invalid_action_config');
    }
}
