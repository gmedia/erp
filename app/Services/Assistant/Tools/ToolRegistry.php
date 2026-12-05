<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Registri tool Asisten. Satu-satunya jalur eksekusi tool: mengecek izin,
 * skema argumen, lalu memanggil tool. Penolakan tool tak dikenal memakai
 * exception terketik agar caller bisa memetakannya ke 404.
 */
class ToolRegistry
{
    public const SCOPE_MODES = ['none', 'branch', 'owner'];

    /** @var array<string, AssistantTool> */
    private array $tools = [];

    /**
     * @throws InvalidArgumentException bila tool tidak valid atau nama duplikat
     */
    public function register(AssistantTool $tool): void
    {
        $name = $tool->name();

        if (isset($this->tools[$name])) {
            throw new InvalidArgumentException("Assistant tool [{$name}] sudah terdaftar.");
        }

        if ($tool->permissionsAny() === [] && ! $tool->requiresAuthOnly()) {
            throw new InvalidArgumentException("Assistant tool [{$name}] wajib mendeklarasikan permissionsAny() atau requiresAuthOnly().");
        }

        if (! in_array($tool->scopeMode(), self::SCOPE_MODES, true)) {
            throw new InvalidArgumentException("Assistant tool [{$name}] memakai scopeMode tidak dikenal: {$tool->scopeMode()}.");
        }

        if (($tool->inputSchema()['additionalProperties'] ?? null) !== false) {
            throw new InvalidArgumentException("Assistant tool [{$name}] wajib menyetel 'additionalProperties' => false pada inputSchema().");
        }

        $this->tools[$name] = $tool;
    }

    /** @return array<string, AssistantTool> */
    public function all(): array
    {
        return $this->tools;
    }

    public function get(string $name): ?AssistantTool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * Definisi tool format OpenAI function calling, hanya untuk tool yang boleh dipakai user.
     *
     * @return list<array{type: string, function: array{name: string, description: string, parameters: array<string, mixed>}}>
     */
    public function toolsForUser(User $user): array
    {
        $definitions = [];

        foreach ($this->tools as $tool) {
            if (! $tool->authorize($user)) {
                continue;
            }

            $definitions[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'parameters' => $tool->inputSchema(),
                ],
            ];
        }

        return $definitions;
    }

    /**
     * @param  array<string, mixed>  $args
     *
     * @throws ToolNotFoundException bila tool tidak terdaftar
     * @throws ApiErrorException 403 bila user tidak berhak
     * @throws ValidationException 422 bila argumen tidak sesuai skema
     */
    public function invoke(string $name, User $user, array $args): ToolInvocationResult
    {
        $tool = $this->get($name);

        if ($tool === null) {
            throw new ToolNotFoundException("Assistant tool [{$name}] tidak terdaftar.");
        }

        if (! $tool->authorize($user)) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }

        $this->validateArguments($tool, $args);

        return $tool->invoke($user, $args);
    }

    /**
     * Validasi ringan terhadap JSON Schema: tolak properti di luar schema,
     * wajib 'required', dan cek tipe dasar (string, integer, number, boolean, array).
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException
     */
    private function validateArguments(AssistantTool $tool, array $args): void
    {
        $schema = $tool->inputSchema();
        $properties = $schema['properties'] ?? [];
        $errors = [];

        foreach (array_keys($args) as $key) {
            if (! array_key_exists($key, $properties)) {
                $errors[$key] = ["Argumen '{$key}' tidak dikenal oleh tool {$tool->name()}."];
            }
        }

        foreach ($schema['required'] ?? [] as $key) {
            if (! array_key_exists($key, $args)) {
                $errors[$key] = ["Argumen '{$key}' wajib diisi."];
            }
        }

        foreach ($args as $key => $value) {
            if (! isset($properties[$key]) || $value === null) {
                continue;
            }

            $type = $properties[$key]['type'] ?? null;

            if ($type !== null && ! $this->matchesType($value, (string) $type)) {
                $errors[$key] = ["Argumen '{$key}' harus bertipe {$type}."];

                continue;
            }

            if (isset($properties[$key]['enum']) && ! in_array($value, $properties[$key]['enum'], true)) {
                $errors[$key] = ["Nilai '{$key}' tidak termasuk pilihan yang diizinkan."];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value),
            default => true,
        };
    }
}
