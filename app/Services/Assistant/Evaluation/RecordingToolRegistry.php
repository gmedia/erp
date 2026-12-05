<?php

namespace App\Services\Assistant\Evaluation;

use App\Models\User;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\ToolInvocationResult;
use App\Services\Assistant\Tools\ToolRegistry;

/**
 * Pembungkus ToolRegistry untuk evaluasi (#941). Meneruskan setiap pemanggilan ke
 * registry asli (izin, skema, dan eksekusi tetap nyata), lalu mencatat argumen
 * MENTAH per pemanggilan. Catatan ini hanya hidup di memori satu kasus; log DB
 * tetap memakai argumen teredaksi seperti biasa.
 */
final class RecordingToolRegistry extends ToolRegistry
{
    /** @var list<array{name: string, arguments: array<string, mixed>}> */
    private array $calls = [];

    public function __construct(private readonly ToolRegistry $inner) {}

    /** @return array<string, AssistantTool> */
    public function all(): array
    {
        return $this->inner->all();
    }

    public function get(string $name): ?AssistantTool
    {
        return $this->inner->get($name);
    }

    public function toolsForUser(User $user): array
    {
        return $this->inner->toolsForUser($user);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function invoke(string $name, User $user, array $args): ToolInvocationResult
    {
        $this->calls[] = ['name' => $name, 'arguments' => $args];

        return $this->inner->invoke($name, $user, $args);
    }

    /**
     * @return list<array{name: string, arguments: array<string, mixed>}>
     */
    public function recordedCalls(): array
    {
        return $this->calls;
    }
}
