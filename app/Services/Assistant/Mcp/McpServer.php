<?php

namespace App\Services\Assistant\Mcp;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\ApiKey;
use App\Models\Employment;
use App\Models\User;
use App\Services\Assistant\PersonPseudonymizer;
use App\Services\Assistant\Tools\AbstractDraftActionTool;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\ToolInvocationResult;
use App\Services\Assistant\Tools\ToolNotFoundException;
use App\Services\Assistant\Tools\ToolRegistry;
use App\Support\Access\BranchScopeResolver;
use App\Support\ApiKeys\ApiKeyScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Server MCP HTTP JSON-RPC 2.0 read-only (stateless, Octane-safe, #2295).
 *
 * Seluruh eksekusi tool melewati {@see ToolRegistry} dengan konteks pengguna
 * terlingkup milik API key, perusahaan aktif dari `api_keys.company_id`,
 * pembatasan cabang dari `api_keys.branch_id` (bila ada), allowlist ketat
 * non-draft, pseudonimisasi PII, pemotongan payload aman, dan log audit teredaksi.
 */
final class McpServer
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    /**
     * Status employment yang menandakan hubungan kerja sudah berakhir.
     *
     * @var list<string>
     */
    private const TERMINATED_EMPLOYMENT_STATUSES = [
        'terminated',
        'resigned',
        'inactive',
        'dismissed',
        'retired',
    ];

    /**
     * Kunci payload tool yang berisi nama orang (selaras AssistantOrchestrator).
     *
     * @var list<string>
     */
    private const PERSON_NAME_KEYS = [
        'partner_name',
        'customer_name',
        'supplier_name',
        'requester_name',
        'driver_name',
        'employee_name',
    ];

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly CompanyScopeResolver $companies,
        private readonly BranchScopeResolver $branches,
    ) {}

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private static function collectPersonNames(array $data): array
    {
        $names = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $names = [...$names, ...self::collectPersonNames($value)];
            } elseif (is_string($value) && in_array($key, self::PERSON_NAME_KEYS, true)) {
                $names[] = $value;
            }
        }

        return $names;
    }

    public function handleHttpRequest(Request $request, ApiKey $apiKey): Response
    {
        $startedAt = hrtime(true);
        $requiredScope = (string) config('mcp.required_scope', ApiKeyScopes::MCP_READ);

        if (! $apiKey->hasScope($requiredScope)) {
            throw ApiErrorException::translated(403, 'api_key.insufficient_scope', 'api_key.insufficient_scope');
        }

        $scopedUser = $this->resolveScopedUser($apiKey);
        $raw = (string) $request->getContent();

        if (trim($raw) === '') {
            $this->audit($apiKey, 'unknown', null, [], 'invalid_request', null, $startedAt);

            return $this->jsonRpcError(null, self::INVALID_REQUEST, 'Invalid Request', 200);
        }

        $decoded = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->audit($apiKey, 'unknown', null, [], 'parse_error', null, $startedAt);

            return $this->jsonRpcError(null, self::PARSE_ERROR, 'Parse error', 400);
        }

        if (! is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            $this->audit($apiKey, 'unknown', null, [], 'invalid_request', null, $startedAt);

            return $this->jsonRpcError(null, self::INVALID_REQUEST, 'Invalid Request', 200);
        }

        $hasId = array_key_exists('id', $decoded);
        $rawId = $decoded['id'] ?? null;

        if ($hasId && ! $this->isValidId($rawId)) {
            $this->audit($apiKey, 'unknown', null, [], 'invalid_request', null, $startedAt);

            return $this->jsonRpcError(null, self::INVALID_REQUEST, 'Invalid Request: invalid id type.', 200);
        }

        /** @var string|int|null $id */
        $id = $hasId ? $rawId : null;

        if (($decoded['jsonrpc'] ?? null) !== '2.0' || ! is_string($decoded['method'] ?? null) || trim($decoded['method']) === '') {
            $this->audit($apiKey, 'unknown', null, [], 'invalid_request', null, $startedAt);

            return $this->jsonRpcError($id, self::INVALID_REQUEST, 'Invalid Request', 200);
        }

        $method = trim($decoded['method']);
        $hasParams = array_key_exists('params', $decoded) && $decoded['params'] !== null;
        $rawParams = $decoded['params'] ?? [];

        if ($hasParams && (! is_array($rawParams) || ($rawParams !== [] && array_is_list($rawParams)))) {
            $this->audit($apiKey, $method, null, [], 'invalid_params', null, $startedAt);

            return $this->jsonRpcError($id, self::INVALID_PARAMS, 'Invalid params: expected object.', 200);
        }

        /** @var array<string, mixed> $params */
        $params = is_array($rawParams) ? $rawParams : [];

        return $this->dispatch($apiKey, $scopedUser, $method, $params, $hasId, $id, $startedAt);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function dispatch(
        ApiKey $apiKey,
        User $scopedUser,
        string $method,
        array $params,
        bool $hasId,
        string|int|null $id,
        int $startedAt,
    ): Response {
        if ($method === 'notifications/initialized') {
            $this->audit($apiKey, $method, null, [], 'ok', null, $startedAt);

            return $hasId
                ? $this->jsonRpcResult($id, new stdClass)
                : response()->noContent(202);
        }

        if (! $hasId && str_starts_with($method, 'notifications/')) {
            $this->audit($apiKey, $method, null, [], 'ok', null, $startedAt);

            return response()->noContent(202);
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($apiKey, $params, $id, $startedAt),
            'ping' => $this->handlePing($apiKey, $id, $startedAt),
            'tools/list' => $this->handleToolsList($apiKey, $scopedUser, $id, $startedAt),
            'tools/call' => $this->handleToolsCall($apiKey, $scopedUser, $params, $id, $startedAt),
            default => $this->handleUnknownMethod($apiKey, $method, $id, $startedAt),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleInitialize(ApiKey $apiKey, array $params, string|int|null $id, int $startedAt): JsonResponse
    {
        $configuredVersion = (string) config('mcp.protocol_version', '2025-03-26');
        /** @var list<string> $supported */
        $supported = config('mcp.supported_protocol_versions', [$configuredVersion]);
        $requested = $params['protocolVersion'] ?? null;
        $negotiated = is_string($requested) && in_array($requested, $supported, true)
            ? $requested
            : $configuredVersion;

        $this->audit($apiKey, 'initialize', null, [], 'ok', null, $startedAt);

        return $this->jsonRpcResult($id, [
            'protocolVersion' => $negotiated,
            'capabilities' => [
                'tools' => [
                    'listChanged' => false,
                ],
            ],
            'serverInfo' => [
                'name' => (string) config('mcp.server_name', 'erp-mcp'),
                'version' => (string) config('mcp.server_version', '1.0.0'),
            ],
        ]);
    }

    private function handlePing(ApiKey $apiKey, string|int|null $id, int $startedAt): JsonResponse
    {
        $this->audit($apiKey, 'ping', null, [], 'ok', null, $startedAt);

        return $this->jsonRpcResult($id, new stdClass);
    }

    private function handleToolsList(ApiKey $apiKey, User $scopedUser, string|int|null $id, int $startedAt): JsonResponse
    {
        $tools = [];

        foreach ($this->tools->all() as $tool) {
            if (! $this->isToolAllowedForKey($tool, $apiKey)) {
                continue;
            }

            if (! $tool->authorize($scopedUser)) {
                continue;
            }

            $tools[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'inputSchema' => $this->normalizeInputSchema($tool->inputSchema()),
            ];
        }

        $this->audit($apiKey, 'tools/list', null, [], 'ok', count($tools), $startedAt);

        return $this->jsonRpcResult($id, [
            'tools' => $tools,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleToolsCall(
        ApiKey $apiKey,
        User $scopedUser,
        array $params,
        string|int|null $id,
        int $startedAt,
    ): JsonResponse {
        $toolName = $params['name'] ?? null;

        if (! is_string($toolName) || trim($toolName) === '') {
            $this->audit($apiKey, 'tools/call', null, [], 'invalid_params', null, $startedAt);

            return $this->jsonRpcError($id, self::INVALID_PARAMS, 'Invalid params: tool name is required.', 200);
        }

        $toolName = trim($toolName);
        $rawArgs = $params['arguments'] ?? [];

        if (! is_array($rawArgs) || ($rawArgs !== [] && array_is_list($rawArgs))) {
            $this->audit($apiKey, 'tools/call', $toolName, [], 'invalid_params', null, $startedAt);

            return $this->jsonRpcError($id, self::INVALID_PARAMS, 'Invalid params: arguments must be an object.', 200);
        }

        /** @var array<string, mixed> $arguments */
        $arguments = $rawArgs;
        $tool = $this->tools->get($toolName);

        if ($tool === null || ! $this->isReadOnlyAllowed($tool)) {
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'not_allowed', null, $startedAt);

            return $this->jsonRpcError(
                $id,
                self::INVALID_PARAMS,
                "Tool '{$toolName}' is unknown or not permitted on this read-only MCP server.",
                200,
            );
        }

        // Perusahaan aktif selalu berasal dari API key, tidak pernah dari argumen pemanggil.
        if (array_key_exists('company_id', $arguments)) {
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'invalid_params', null, $startedAt);

            return $this->jsonRpcError(
                $id,
                self::INVALID_PARAMS,
                'Invalid params: company_id cannot be overridden; active company is bound to the API key.',
                200,
            );
        }

        if ($apiKey->branch_id !== null) {
            if (! $this->isToolAllowedForKey($tool, $apiKey)) {
                $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'denied', null, $startedAt);

                return $this->toolErrorResult($id, 'denied');
            }

            if (array_key_exists('branch_id', $arguments) && $arguments['branch_id'] !== null) {
                if (! is_int($arguments['branch_id']) || $arguments['branch_id'] !== (int) $apiKey->branch_id) {
                    $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'denied', null, $startedAt);

                    return $this->toolErrorResult($id, 'denied');
                }
            } elseif (array_key_exists('branch_id', $tool->inputSchema()['properties'] ?? [])) {
                $arguments['branch_id'] = (int) $apiKey->branch_id;
            }
        }

        try {
            $outcome = $this->tools->invoke($toolName, $scopedUser, $arguments);
        } catch (ToolNotFoundException) {
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'not_allowed', null, $startedAt);

            return $this->jsonRpcError(
                $id,
                self::INVALID_PARAMS,
                "Tool '{$toolName}' is unknown or not permitted on this read-only MCP server.",
                200,
            );
        } catch (ApiErrorException) {
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'denied', null, $startedAt);

            return $this->toolErrorResult($id, 'denied');
        } catch (ValidationException) {
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'invalid_arguments', null, $startedAt);

            return $this->toolErrorResult($id, 'invalid_arguments');
        } catch (Throwable $exception) {
            report($exception);
            $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'error', null, $startedAt);

            return $this->toolErrorResult($id, 'error');
        }

        $sanitized = $this->sanitizePayload($outcome->data, $scopedUser);
        $encoded = $this->encodeBoundedResult($sanitized, $outcome->rowCount);

        $this->audit($apiKey, 'tools/call', $toolName, $arguments, 'ok', $outcome->rowCount, $startedAt);

        return $this->jsonRpcResult($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $encoded,
                ],
            ],
            'isError' => false,
        ]);
    }

    private function handleUnknownMethod(ApiKey $apiKey, string $method, string|int|null $id, int $startedAt): JsonResponse
    {
        $this->audit($apiKey, $method, null, [], 'method_not_found', null, $startedAt);

        return $this->jsonRpcError($id, self::METHOD_NOT_FOUND, "Method '{$method}' not found.", 200);
    }

    /**
     * Bangun pengguna terlingkup di memori yang mewarisi izin RBAC pemilik API key,
     * namun mengunci perusahaan aktif (dan cabang, bila ada) ke cakupan API key.
     *
     * @throws ApiErrorException 403 bila pemilik hilang, nonaktif, atau di luar cakupan perusahaan/cabang kunci
     */
    private function resolveScopedUser(ApiKey $apiKey): User
    {
        $owner = $apiKey->created_by !== null
            ? User::query()->with(['employee.currentEmployment'])->find($apiKey->created_by)
            : null;

        if (! $owner instanceof User) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }

        $ownerEmployee = $owner->employee;

        if ($ownerEmployee !== null) {
            $current = $ownerEmployee->currentEmployment;
            $hasTerminatedHistory = $current === null && $ownerEmployee->employments()->exists();

            if ($hasTerminatedHistory || ($current !== null && (! $current->is_current || $this->isTerminatedEmployment($current)))) {
                throw ApiErrorException::translated(
                    403,
                    'permission.denied',
                    'You do not have permission to perform this action.',
                );
            }
        }

        $companyId = (int) $apiKey->company_id;
        $ownerCompanyId = $this->companies->userCompanyId($owner);
        $canAccessCompany = $this->companies->userCanViewAllCompanies($owner)
            || ($ownerCompanyId !== null && $ownerCompanyId === $companyId)
            || ($ownerCompanyId === null && $this->companies->defaultCompanyId() === $companyId);

        if (! $canAccessCompany) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        if ($apiKey->branch_id !== null) {
            $keyBranchId = (int) $apiKey->branch_id;
            $this->branches->constrainToCompany($keyBranchId, $companyId);

            if (! $this->branches->userCanViewAllBranches($owner)) {
                $ownerBranchId = $this->branches->resolveUserBranchId($owner);

                if ($ownerBranchId !== null && $ownerBranchId !== $keyBranchId) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }

        $scopedUser = clone $owner;

        if ($ownerEmployee !== null) {
            $ownerEmployment = $ownerEmployee->currentEmployment;
            $scopedEmployee = clone $ownerEmployee;
            $scopedEmployment = $ownerEmployment !== null ? clone $ownerEmployment : new Employment;
            $scopedEmployment->setAttribute('company_id', $companyId);
            $scopedEmployment->setAttribute(
                'branch_id',
                $apiKey->branch_id !== null ? (int) $apiKey->branch_id : $ownerEmployment?->branch_id,
            );
            $scopedEmployment->setAttribute('is_current', true);
            $scopedEmployment->setAttribute('employment_status', 'active');
            $scopedEmployment->setRelation('branch', null);

            $scopedEmployee->setRelation('currentEmployment', $scopedEmployment);
            $scopedUser->setRelation('employee', $scopedEmployee);
        }

        return $scopedUser;
    }

    private function isTerminatedEmployment(Employment $employment): bool
    {
        if ($employment->termination_date !== null && ! $employment->termination_date->isFuture()) {
            return true;
        }

        return in_array(strtolower((string) ($employment->employment_status ?? '')), self::TERMINATED_EMPLOYMENT_STATUSES, true);
    }

    private function isReadOnlyAllowed(AssistantTool $tool): bool
    {
        $name = $tool->name();

        if (str_starts_with($name, 'draft_') || $tool instanceof AbstractDraftActionTool) {
            return false;
        }

        /** @var mixed $configured */
        $configured = config('mcp.allowed_tools', []);

        return is_array($configured) && in_array($name, $configured, true);
    }

    private function isToolAllowedForKey(AssistantTool $tool, ApiKey $apiKey): bool
    {
        if (! $this->isReadOnlyAllowed($tool)) {
            return false;
        }

        // Kunci yang dikunci ke satu cabang tidak boleh memanggil konsolidasi lintas-perusahaan.
        if ($apiKey->branch_id !== null && $tool->name() === 'consolidation_summary') {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function normalizeInputSchema(array $schema): array
    {
        if (array_key_exists('properties', $schema) && $schema['properties'] === []) {
            $schema['properties'] = new stdClass;
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $data, User $scopedUser): array
    {
        $pseudonymizer = new PersonPseudonymizer(
            enabled: (bool) config('mcp.pseudonymize_people', true),
        );

        if (! $pseudonymizer->isEnabled()) {
            return $data;
        }

        $personNames = array_values(array_unique([
            (string) $scopedUser->name,
            ...self::collectPersonNames($data),
        ]));

        /** @var array<string, mixed> $masked */
        $masked = $pseudonymizer->maskArray($data, $personNames);

        return $masked;
    }

    /**
     * Encode payload menjadi JSON yang selalu valid dan tidak melampaui batas byte.
     *
     * @param  array<string, mixed>  $data
     */
    private function encodeBoundedResult(array $data, int $rowCount): string
    {
        $maxBytes = max(1024, (int) config('mcp.max_result_bytes', 65536));
        $envelope = [
            'ok' => true,
            'row_count' => $rowCount,
            'data' => $data,
        ];

        $json = $this->encodeJson($envelope);

        if (strlen($json) <= $maxBytes) {
            return $json;
        }

        // Potong daftar baris teratas lebih dulu agar bentuk data tetap utuh dan JSON tetap valid.
        $trimmedData = $data;
        foreach ($trimmedData as $key => $value) {
            if (! is_array($value) || ! array_is_list($value) || $value === []) {
                continue;
            }

            $list = $value;
            while (count($list) > 0) {
                $nextCount = count($list) > 1 ? intdiv(count($list), 2) : 0;
                $list = array_slice($list, 0, $nextCount);
                $trimmedData[$key] = $list;

                $candidate = $this->encodeJson([
                    'ok' => true,
                    'truncated' => true,
                    'row_count' => count($list),
                    'original_row_count' => $rowCount,
                    'data' => $trimmedData,
                ]);

                if (strlen($candidate) <= $maxBytes) {
                    return $candidate;
                }
            }
        }

        $previewBudget = max(64, $maxBytes - 160);
        $preview = mb_strcut($json, 0, $previewBudget, 'UTF-8');

        while ($preview !== '') {
            $fallback = $this->encodeJson([
                'ok' => true,
                'truncated' => true,
                'row_count' => $rowCount,
                'preview' => $preview,
            ]);

            if (strlen($fallback) <= $maxBytes) {
                return $fallback;
            }

            $preview = mb_strcut($preview, 0, max(0, (int) floor(strlen($preview) * 0.75)), 'UTF-8');
        }

        return $this->encodeJson([
            'ok' => true,
            'truncated' => true,
            'row_count' => $rowCount,
        ]);
    }

    private function encodeJson(mixed $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function toolErrorResult(string|int|null $id, string $errorCode): JsonResponse
    {
        return $this->jsonRpcResult($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $this->encodeJson([
                        'ok' => false,
                        'error' => $errorCode,
                    ]),
                ],
            ],
            'isError' => true,
        ]);
    }

    private function jsonRpcResult(string|int|null $id, mixed $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], 200);
    }

    private function jsonRpcError(string|int|null $id, int $code, string $message, int $httpStatus): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $httpStatus);
    }

    private function isValidId(mixed $id): bool
    {
        return $id === null || is_string($id) || is_int($id);
    }

    /**
     * Catat log audit teredaksi tanpa secret kunci API, PII mentah, maupun stack trace.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function audit(
        ApiKey $apiKey,
        string $method,
        ?string $toolName,
        array $arguments,
        string $status,
        ?int $rowCount,
        int $startedAt,
    ): void {
        try {
            Log::info('mcp.rpc', [
                'api_key_id' => $apiKey->id,
                'api_key_prefix' => $apiKey->key_prefix,
                'company_id' => (int) $apiKey->company_id,
                'branch_id' => $apiKey->branch_id !== null ? (int) $apiKey->branch_id : null,
                'method' => Str::limit($method, 64, ''),
                'tool' => $toolName !== null ? Str::limit($toolName, 100, '') : null,
                'arguments' => $arguments !== [] ? ToolInvocationResult::redactArgumentsForLog($arguments) : [],
                'status' => $status,
                'row_count' => $rowCount,
                'duration_ms' => max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000)),
            ]);
        } catch (Throwable) {
            // Pencatatan audit tidak boleh menggagalkan permintaan yang sah.
        }
    }
}
