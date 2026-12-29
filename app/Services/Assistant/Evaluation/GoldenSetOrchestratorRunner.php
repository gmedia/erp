<?php

namespace App\Services\Assistant\Evaluation;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\AssistantRuntimeConfig;
use App\Services\Assistant\AssistantTurnStreamBuffer;
use App\Services\Assistant\Guard\AssistantTurnLock;
use App\Services\Assistant\Guard\AssistantUsageTracker;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use App\Services\Assistant\Llm\AssistantUrlGuard;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\LlmClientException;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runner evaluasi nyata untuk `assistant:eval --provider=configured` (#941).
 *
 * Setiap kasus dijalankan lewat AssistantOrchestrator yang sebenarnya (LlmClient +
 * ToolRegistry aktif). Seluruh efek samping DB (termasuk data `seed` kasus) dibungkus
 * transaksi yang selalu di-rollback, dan buffer/lock cache dibersihkan di finally, sehingga evaluasi
 * tidak meninggalkan satu baris data pun.
 */
class GoldenSetOrchestratorRunner
{
    public function __construct(
        private readonly AssistantRuntimeConfig $config,
        private readonly AssistantTurnLock $lock,
        private readonly AssistantTurnStreamBuffer $buffer,
        private readonly RefusalDetector $refusals,
    ) {}

    /**
     * Kesiapan provider configured: base_url dan model terisi, dan host lolos guard O5
     * (ASSISTANT_ALLOW_CLOUD). Tidak pernah membaca atau mengembalikan api_key.
     */
    public function isReady(): bool
    {
        if ($this->config->baseUrl() === '' || $this->config->model() === '') {
            return false;
        }

        try {
            app(AssistantUrlGuard::class)->assertAllowed($this->config->baseUrl(), $this->config->allowCloud());
        } catch (LlmClientException) {
            return false;
        }

        return true;
    }

    /**
     * Jalankan satu kasus dan ekstrak hasil aktualnya.
     */
    public function run(GoldenSetCase $case): GoldenSetOutcome
    {
        DB::beginTransaction();

        $ulid = null;

        try {
            $user = $this->sandboxUser($case);

            if ($case->seed !== []) {
                app(GoldenSetFixtureSeeder::class)->apply($case->seed, $case->userProfile, $user);
            }

            $conversation = AssistantConversation::query()->create([
                'ulid' => (string) Str::ulid(),
                'user_id' => $user->id,
                'title' => 'eval ' . $case->id,
                'locale' => $case->locale,
                'last_message_at' => now(),
            ]);

            $userMessage = AssistantMessage::query()->create([
                'ulid' => (string) Str::ulid(),
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'role' => AssistantMessage::ROLE_USER,
                'content' => $case->question,
                'status' => AssistantMessage::STATUS_DONE,
            ]);

            $assistantMessage = AssistantMessage::query()->create([
                'ulid' => (string) Str::ulid(),
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'role' => AssistantMessage::ROLE_ASSISTANT,
                'content' => null,
                'status' => AssistantMessage::STATUS_RUNNING,
            ]);

            $ulid = (string) $assistantMessage->ulid;

            // Registry asli tetap dipakai (izin, skema, eksekusi nyata); pembungkus hanya mencatat argumen mentah.
            $recorder = new RecordingToolRegistry(app(ToolRegistry::class));
            $orchestrator = $this->makeOrchestrator($recorder);

            $finished = $orchestrator->run($assistantMessage, $user);

            return new GoldenSetOutcome(
                toolCalls: $recorder->recordedCalls(),
                answer: (string) $finished->content,
                refused: $this->isRefusal($finished),
                toolCallStatuses: $recorder->recordedCallStatuses(),
            );
        } catch (Throwable) {
            // Kegagalan tak terduga dinilai sebagai tidak menjawab: tidak ada tool, tidak ada fakta.
            return new GoldenSetOutcome(toolCalls: [], answer: '', refused: false);
        } finally {
            DB::rollBack();

            if ($ulid !== null) {
                $this->buffer->forget($ulid);
                $this->lock->clearCancelled($ulid);
            }
        }
    }

    /**
     * Siapkan pengguna uji sesuai user_profile kasus. Seluruh baris dibuat di dalam
     * transaksi yang di-rollback oleh run().
     */
    public function sandboxUser(GoldenSetCase $case): User
    {
        $profile = $case->userProfile;
        $user = User::factory()->create();

        if (($profile['has_employment'] ?? false) !== true) {
            return $user->refresh();
        }

        $employee = Employee::factory()->create(['user_id' => $user->id]);

        $branchId = $profile['branch_id'] ?? null;

        if (is_int($branchId) && $branchId > 0) {
            $branch = Branch::query()->find($branchId) ?? Branch::factory()->create(['id' => $branchId]);

            Employment::factory()->create([
                'employee_id' => $employee->id,
                'branch_id' => $branch->id,
                'is_current' => true,
                'employment_status' => 'active',
            ]);
        }

        // view_all_branches di YAML adalah flag boolean; resolver cabang (BranchScopeResolver)
        // hanya mengenali izin bernama view_all_branches, jadi flag itu diterjemahkan ke izin.
        $permissions = collect($profile['permissions'] ?? []);

        if (($profile['view_all_branches'] ?? false) === true) {
            $permissions = $permissions->push('view_all_branches');
        }

        $ids = $permissions
            ->map(fn (string $name): int => Permission::query()->firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['_', '.', '-'], ' ', $name))],
            )->id)
            ->all();

        if ($ids !== []) {
            $employee->permissions()->sync($ids);
        }

        return $user->refresh();
    }

    /**
     * Orkestrator nyata dengan LlmClient dari container dan ToolRegistry pembungkus.
     */
    private function makeOrchestrator(ToolRegistry $tools): AssistantOrchestrator
    {
        return new AssistantOrchestrator(
            llm: app(LlmClient::class),
            tools: $tools,
            lock: $this->lock,
            usage: app(AssistantUsageTracker::class),
            buffer: $this->buffer,
            knowledge: app(KnowledgeSearch::class),
        );
    }

    /**
     * Penolakan jujur: giliran yang tidak selesai (gagal/dibatalkan) dianggap tidak menjawab,
     * dan jawaban `done` dianggap penolakan bila teksnya memuat frasa penolakan yang jelas.
     */
    private function isRefusal(AssistantMessage $message): bool
    {
        if ($message->status !== AssistantMessage::STATUS_DONE) {
            return true;
        }

        return $this->refusals->looksLikeRefusal((string) $message->content);
    }
}
