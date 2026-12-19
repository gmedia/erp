<?php

namespace App\Services\ApiKeys;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use InvalidArgumentException;

/**
 * Ekspor paket integrator API eksternal v1 (V31-PR5, #1775).
 *
 * Menghasilkan OpenAPI 3.1, Postman Collection v2.1.0, dan SDK TypeScript tanpa dependensi
 * dari satu dokumen OpenAPI yang sama. Service ini stateless (aman-Octane) dan hanya menerima
 * format allowlist; seluruh identifier dan string TypeScript disanitasi karena judul OpenAPI
 * memuat `Setting::get('company_name')` yang dapat diubah admin.
 */
final class ExternalApiPackExporter
{
    public const FORMATS = ['openapi', 'postman', 'typescript'];

    private const POSTMAN_SCHEMA_URL = 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json';

    private const DEFAULT_BASE_URL = 'https://erp.example.com';

    private const DEFAULT_API_KEY = 'erp_live_replace_me';

    private const DEFAULT_API_PATH = '/api/external/v1';

    private const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head'];

    /**
     * @var list<string>
     */
    private const RESERVED_CLASS_MEMBERS = [
        'constructor',
        'request',
        'buildHeaders',
        'buildQueryString',
        'baseUrl',
        'apiKey',
        'fetchImpl',
    ];

    /**
     * @var list<string>
     */
    private const TS_RESERVED_WORDS = [
        'any', 'as', 'async', 'await', 'bigint', 'boolean', 'break', 'case', 'catch', 'class',
        'const', 'continue', 'constructor', 'debugger', 'declare', 'default', 'delete', 'do',
        'else', 'enum', 'export', 'extends', 'false', 'finally', 'for', 'from', 'function', 'get',
        'if', 'implements', 'import', 'in', 'instanceof', 'interface', 'let', 'module', 'never',
        'new', 'null', 'number', 'object', 'of', 'package', 'private', 'protected', 'public',
        'require', 'return', 'set', 'static', 'string', 'super', 'switch', 'symbol', 'this',
        'throw', 'true', 'try', 'type', 'typeof', 'undefined', 'unknown', 'var', 'void', 'while',
        'with', 'yield',
    ];

    /**
     * Jalur tunggal pembentukan spesifikasi OpenAPI 3.1 API eksternal v1.
     *
     * Dipakai oleh endpoint `openapi.json`, endpoint paket integrator, dan command ekspor agar
     * ketiga format selalu berasal dari dokumen yang identik.
     *
     * @return array<string, mixed>
     */
    public static function generateOpenApiSpec(Generator $generator): array
    {
        $config = Scramble::configure();

        return $generator->generate($config)->spec($config->openApiVersion());
    }

    /**
     * @param  array<string, mixed>  $openApiSpec
     * @return array{filename: string, content_type: string, body: string}
     */
    public function export(string $format, array $openApiSpec): array
    {
        return match ($format) {
            'openapi' => [
                'filename' => 'erp-external-v1-openapi.json',
                'content_type' => 'application/json; charset=utf-8',
                'body' => $this->encodeJson($openApiSpec, true) . "\n",
            ],
            'postman' => [
                'filename' => 'erp-external-v1-postman.json',
                'content_type' => 'application/json; charset=utf-8',
                'body' => $this->encodeJson($this->buildPostmanCollection($openApiSpec), true) . "\n",
            ],
            'typescript' => [
                'filename' => 'erp-external-v1-client.ts',
                'content_type' => 'text/plain; charset=utf-8',
                'body' => $this->buildTypeScriptClient($openApiSpec),
            ],
            default => throw new InvalidArgumentException("Unsupported API integrator pack format [{$format}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildPostmanCollection(array $spec): array
    {
        $basePath = $this->apiBasePath($spec);

        /** @var array<string, array{name: string, item: list<array<string, mixed>>}> $folders */
        $folders = [];

        foreach ($this->operations($spec) as $entry) {
            $operation = $entry['operation'];
            $tag = $this->operationTag($operation);

            if (! isset($folders[$tag])) {
                $folders[$tag] = ['name' => $tag, 'item' => []];
            }

            $folders[$tag]['item'][] = $this->postmanItem(
                $entry['path'],
                $entry['method'],
                $operation,
                $spec,
                $basePath,
            );
        }

        $title = $this->specTitle($spec);
        $description = $this->specDescription($spec);

        return [
            'info' => [
                'name' => $title . ' External API v1',
                'description' => $description !== ''
                    ? $description
                    : 'Import this collection into Postman, set the baseUrl and apiKey variables, and explore the External API v1 endpoints.',
                'schema' => self::POSTMAN_SCHEMA_URL,
            ],
            'item' => array_values($folders),
            'auth' => [
                'type' => 'bearer',
                'bearer' => [
                    ['key' => 'token', 'value' => '{{apiKey}}', 'type' => 'string'],
                ],
            ],
            'variable' => [
                ['key' => 'baseUrl', 'value' => self::DEFAULT_BASE_URL, 'type' => 'string'],
                ['key' => 'apiKey', 'value' => self::DEFAULT_API_KEY, 'type' => 'string'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function postmanItem(string $path, string $method, array $operation, array $spec, string $basePath): array
    {
        $parameters = $this->operationParameters($operation, $spec);
        $pathParametersByName = [];
        $queryParameters = [];

        foreach ($parameters as $parameter) {
            $in = $parameter['in'] ?? null;
            $name = $this->stringValue($parameter['name'] ?? null);

            if ($in === 'path' && $name !== '') {
                $pathParametersByName[$name] = $parameter;
            } elseif ($in === 'query' && $name !== '') {
                $queryParameters[] = $parameter;
            }
        }

        $fullPath = $this->joinPaths($basePath, $path);
        $segments = [];
        $pathVariables = [];
        $usedPathVariables = [];

        foreach (explode('/', trim($fullPath, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }

            if (preg_match('/\A\{([^{}]+)\}\z/', $segment, $matches) === 1) {
                $originalName = $matches[1];
                $variableName = $this->uniqueIdentifier(
                    $this->postmanVariableName($originalName),
                    $usedPathVariables,
                );
                $parameter = $pathParametersByName[$originalName] ?? null;
                $description = $parameter !== null ? $this->stringValue($parameter['description'] ?? null) : '';

                $variable = [
                    'key' => $variableName,
                    'value' => $parameter !== null ? $this->postmanParameterValue($parameter, $spec) : 'string',
                ];

                if ($description !== '') {
                    $variable['description'] = $description;
                }

                $pathVariables[] = $variable;
                $segments[] = ':' . $variableName;

                continue;
            }

            $segments[] = $segment;
        }

        $queryEntries = [];

        foreach ($queryParameters as $parameter) {
            $name = $this->stringValue($parameter['name'] ?? null);
            $entry = [
                'key' => $name,
                'value' => $this->postmanParameterValue($parameter, $spec),
            ];
            $description = $this->stringValue($parameter['description'] ?? null);

            if ($description !== '') {
                $entry['description'] = $description;
            }

            $queryEntries[] = $entry;
        }

        $rawUrl = '{{baseUrl}}/' . implode('/', $segments);

        if ($queryEntries !== []) {
            $parts = [];
            foreach ($queryEntries as $entry) {
                $parts[] = rawurlencode($entry['key']) . '=' . rawurlencode($entry['value']);
            }
            $rawUrl .= '?' . implode('&', $parts);
        }

        $url = [
            'raw' => $rawUrl,
            'host' => ['{{baseUrl}}'],
            'path' => $segments,
        ];

        if ($queryEntries !== []) {
            $url['query'] = $queryEntries;
        }

        if ($pathVariables !== []) {
            $url['variable'] = $pathVariables;
        }

        $headers = [
            ['key' => 'Accept', 'value' => 'application/json'],
        ];

        $body = null;
        $requestBody = $operation['requestBody'] ?? null;

        if (is_array($requestBody)) {
            $requestBody = $this->resolveRef($requestBody, $spec);
            $schema = $this->mediaSchema($requestBody['content'] ?? null, $spec);

            if ($schema !== null) {
                $headers[] = ['key' => 'Content-Type', 'value' => 'application/json'];
                $body = [
                    'mode' => 'raw',
                    'raw' => $this->encodeJson($this->schemaExample($schema, $spec), true),
                    'options' => ['raw' => ['language' => 'json']],
                ];
            }
        }

        $description = $this->operationDescription($operation);
        $request = [
            'method' => $method,
            'header' => $headers,
            'url' => $url,
        ];

        if ($description !== '') {
            $request['description'] = $description;
        }

        if (is_array($body)) {
            $request['body'] = $body;
        }

        return [
            'name' => $this->operationName($operation, $method, $path),
            'request' => $request,
            'response' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function buildTypeScriptClient(array $spec): string
    {
        $title = $this->specTitle($spec);
        $basePath = $this->apiBasePath($spec);
        $usedMethodNames = [];
        $usedTypeNames = [];
        $declarations = [];
        $methods = [];

        foreach ($this->operations($spec) as $entry) {
            $path = $entry['path'];
            $httpMethod = $entry['method'];
            $operation = $entry['operation'];

            $names = $this->operationTsNames($operation, $httpMethod, $path, $usedMethodNames);
            $prefix = $names['prefix'];
            $methodName = $names['method'];
            $parameters = $this->operationParameters($operation, $spec);

            $pathParametersByName = [];
            $queryParameters = [];

            foreach ($parameters as $parameter) {
                $in = $parameter['in'] ?? null;
                $name = $this->stringValue($parameter['name'] ?? null);

                if ($in === 'path' && $name !== '') {
                    $pathParametersByName[$name] = $parameter;
                } elseif ($in === 'query' && $name !== '') {
                    $queryParameters[] = $parameter;
                }
            }

            $pathArgs = [];
            $pathArgsByName = [];
            $usedArgNames = [
                'options' => true,
                'query' => true,
                'body' => true,
                'path' => true,
                'queryString' => true,
            ];

            if (preg_match_all('/\{([^{}]+)\}/', $path, $matches) > 0) {
                foreach ($matches[1] as $placeholder) {
                    if (isset($pathArgsByName[$placeholder])) {
                        continue;
                    }

                    $parameter = $pathParametersByName[$placeholder] ?? null;
                    $schema = $parameter !== null && is_array($parameter['schema'] ?? null)
                        ? $parameter['schema']
                        : ['type' => 'string'];
                    $identifier = $this->uniqueIdentifier(
                        $this->tsIdentifier($placeholder, 'param'),
                        $usedArgNames,
                    );

                    $pathArgsByName[$placeholder] = $identifier;
                    $pathArgs[] = [
                        'identifier' => $identifier,
                        'type' => $this->tsSchemaType($schema, $spec),
                    ];
                }
            }

            $queryTypeName = null;
            $queryFields = [];
            $hasRequiredQuery = false;

            if ($queryParameters !== []) {
                $usedPropertyNames = [];
                $queryLines = [];

                foreach ($queryParameters as $parameter) {
                    $name = $this->stringValue($parameter['name'] ?? null);
                    $schema = is_array($parameter['schema'] ?? null)
                        ? $parameter['schema']
                        : ['type' => 'string'];
                    $property = $this->uniqueIdentifier(
                        $this->tsIdentifier($name, 'param', false),
                        $usedPropertyNames,
                    );
                    $required = ($parameter['required'] ?? false) === true;
                    $hasRequiredQuery = $hasRequiredQuery || $required;

                    $queryLines[] = $property . ($required ? '' : '?') . ': ' . $this->tsSchemaType($schema, $spec) . ';';
                    $queryFields[] = ['name' => $name, 'property' => $property];
                }

                $queryTypeName = $this->uniqueTypeName($prefix . 'Query', $usedTypeNames);
                $declarations[] = $this->tsInterface($queryTypeName, $queryLines);
            }

            $requestBodyTypeName = null;
            $requestBodyRequired = false;
            $requestBody = $operation['requestBody'] ?? null;

            if (is_array($requestBody)) {
                $resolvedBody = $this->resolveRef($requestBody, $spec);
                $requestBodyRequired = ($resolvedBody['required'] ?? false) === true;
                $schema = $this->mediaSchema($resolvedBody['content'] ?? null, $spec);

                if ($schema !== null) {
                    $requestBodyTypeName = $this->uniqueTypeName($prefix . 'Request', $usedTypeNames);
                    $declarations[] = $this->tsNamedTypeDeclaration($requestBodyTypeName, $schema, $spec);
                }
            }

            $responseTypeName = $this->uniqueTypeName($prefix . 'Response', $usedTypeNames);
            $responseSchema = $this->successResponseSchema($operation, $spec);

            if ($responseSchema !== null) {
                $declarations[] = $this->tsNamedTypeDeclaration($responseTypeName, $responseSchema, $spec);
            } else {
                $declarations[] = 'export type ' . $responseTypeName . ' = unknown;';
            }

            $requiredParams = [];
            $optionalParams = [];

            foreach ($pathArgs as $arg) {
                $requiredParams[] = $arg['identifier'] . ': ' . $arg['type'];
            }

            if ($requestBodyTypeName !== null) {
                $bodyParam = 'body' . ($requestBodyRequired ? '' : '?') . ': ' . $requestBodyTypeName;

                if ($requestBodyRequired) {
                    $requiredParams[] = $bodyParam;
                } else {
                    $optionalParams[] = $bodyParam;
                }
            }

            if ($queryTypeName !== null) {
                if ($hasRequiredQuery) {
                    $requiredParams[] = 'query: ' . $queryTypeName;
                } else {
                    $optionalParams[] = 'query: ' . $queryTypeName . ' = {}';
                }
            }

            $optionalParams[] = 'options: ErpExternalRequestOptions = {}';
            $signature = implode(', ', [...$requiredParams, ...$optionalParams]);
            $pathExpression = $this->tsPathExpression($basePath, $path, $pathArgsByName);

            $docLines = [];
            $summary = $this->stringValue($operation['summary'] ?? null);
            $operationDescription = $this->stringValue($operation['description'] ?? null);

            if ($summary !== '') {
                $docLines[] = $summary;
            }

            if ($operationDescription !== '' && $operationDescription !== $summary) {
                $docLines[] = $operationDescription;
            }

            $docLines[] = '@see ' . $httpMethod . ' ' . $path;

            $method = $this->tsDocComment($docLines, '  ');
            $method .= '  async ' . $methodName . '(' . $signature . '): Promise<' . $responseTypeName . "> {\n";
            $method .= '    const path = ' . $pathExpression . ";\n";

            if ($queryTypeName !== null) {
                $method .= "    const queryString = this.buildQueryString({\n";

                foreach ($queryFields as $field) {
                    $method .= '      ' . $this->tsString($field['name']) . ': query.' . $field['property'] . ",\n";
                }

                $method .= "    });\n";
            }

            $callPath = $queryTypeName !== null ? 'path + queryString' : 'path';
            $callBody = $requestBodyTypeName !== null ? 'body' : 'undefined';
            $method .= '    return this.request<' . $responseTypeName . '>('
                . $this->tsString($httpMethod) . ', ' . $callPath . ', ' . $callBody . ', options);' . "\n";
            $method .= '  }';

            $methods[] = $method;
        }

        $header = rtrim($this->tsDocComment([
            'Generated TypeScript client for ' . ($title !== '' ? $title : 'ERP') . ' External API v1.',
            'Generated from the OpenAPI 3.1 contract. Do not edit manually.',
        ]), "\n");

        $baseTypes = <<<'TS'
export interface ErpExternalClientOptions {
  baseUrl: string;
  apiKey: string;
  fetchImpl?: typeof fetch;
}

export interface ErpExternalRequestOptions {
  // Optional idempotency key sent as X-Idempotency-Key.
  idempotencyKey?: string;
  // Optional additional request headers.
  headers?: Record<string, string>;
  // Optional abort signal.
  signal?: AbortSignal;
}
TS;

        $clientPrelude = <<<'TS'
export class ErpExternalClient {
  private readonly baseUrl: string;
  private readonly apiKey: string;
  private readonly fetchImpl: typeof fetch;

  constructor(options: ErpExternalClientOptions) {
    if (!options || typeof options.baseUrl !== "string" || options.baseUrl.trim() === "") {
      throw new Error("ErpExternalClient requires a non-empty baseUrl.");
    }
    if (typeof options.apiKey !== "string" || options.apiKey.trim() === "") {
      throw new Error("ErpExternalClient requires a non-empty apiKey.");
    }
    this.baseUrl = options.baseUrl.replace(/\/+$/, "");
    this.apiKey = options.apiKey;
    this.fetchImpl = options.fetchImpl ?? fetch;
  }
TS;

        $clientEpilogue = <<<'TS'
  private buildHeaders(options: ErpExternalRequestOptions): Record<string, string> {
    const apiKey = this.apiKey;
    const headers: Record<string, string> = {
      Accept: "application/json",
      ...(options.headers ?? {}),
      Authorization: `Bearer ${apiKey}`,
    };
    if (options.idempotencyKey) {
      headers["X-Idempotency-Key"] = options.idempotencyKey;
    }
    return headers;
  }

  private buildQueryString(params: Record<string, unknown>): string {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
      if (value === undefined || value === null) {
        continue;
      }
      if (Array.isArray(value)) {
        for (const item of value) {
          if (item !== undefined && item !== null) {
            search.append(key, String(item));
          }
        }
      } else {
        search.append(key, String(value));
      }
    }
    const queryString = search.toString();
    return queryString ? "?" + queryString : "";
  }

  private async request<T>(
    method: string,
    path: string,
    body: unknown,
    options: ErpExternalRequestOptions = {},
  ): Promise<T> {
    const headers = this.buildHeaders(options);
    const init: RequestInit = {
      method,
      headers,
      signal: options.signal,
    };
    if (body !== undefined) {
      headers["Content-Type"] = "application/json";
      init.body = JSON.stringify(body);
    }
    const response = await this.fetchImpl(`${this.baseUrl}${path}`, init);
    const text = await response.text();
    let payload: unknown = undefined;
    if (text !== "") {
      try {
        payload = JSON.parse(text) as unknown;
      } catch {
        payload = text;
      }
    }
    if (!response.ok) {
      const message =
        typeof payload === "object" &&
        payload !== null &&
        "message" in payload &&
        typeof (payload as { message?: unknown }).message === "string"
          ? (payload as { message: string }).message
          : `Request failed with status ${response.status}`;
      throw new Error(message);
    }
    return payload as T;
  }
}
TS;

        $clientParts = [$clientPrelude];

        if ($methods !== []) {
            $clientParts[] = implode("\n\n", $methods);
        }

        $clientParts[] = $clientEpilogue;
        $sections = [$header, $baseTypes, ...$declarations, implode("\n\n", $clientParts)];

        return implode("\n\n", $sections) . "\n";
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     */
    private function tsNamedTypeDeclaration(string $name, array $schema, array $spec): string
    {
        $resolved = $this->resolveRef($schema, $spec);
        $lines = $this->tsObjectPropertyLines($resolved, $spec);

        if ($lines !== null) {
            return $this->tsInterface($name, $lines);
        }

        return 'export type ' . $name . ' = ' . $this->tsSchemaType($resolved, $spec) . ';';
    }

    /**
     * @param  list<string>  $propertyLines
     */
    private function tsInterface(string $name, array $propertyLines): string
    {
        $out = 'export interface ' . $name . " {\n";

        foreach ($propertyLines as $line) {
            $out .= '  ' . $line . "\n";
        }

        return $out . '}';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $seenRefs
     */
    private function tsSchemaType(array $schema, array $spec, int $depth = 0, array $seenRefs = []): string
    {
        if ($depth > 12) {
            return 'unknown';
        }

        $ref = $schema['$ref'] ?? null;

        if (is_string($ref)) {
            if (isset($seenRefs[$ref])) {
                return 'unknown';
            }

            $resolved = str_starts_with($ref, '#/')
                ? $this->resolveJsonPointer($spec, substr($ref, 2))
                : null;

            if (! is_array($resolved)) {
                return 'unknown';
            }

            $seenRefs[$ref] = true;

            /** @var array<string, mixed> $resolved */
            return $this->tsSchemaType($resolved, $spec, $depth + 1, $seenRefs);
        }

        foreach (['oneOf', 'anyOf'] as $combinator) {
            $children = $schema[$combinator] ?? null;

            if (is_array($children)) {
                $types = [];

                foreach ($children as $child) {
                    if (is_array($child)) {
                        /** @var array<string, mixed> $child */
                        $types[] = $this->tsSchemaType($child, $spec, $depth + 1, $seenRefs);
                    }
                }

                if ($types !== []) {
                    return $this->maybeAddNull(implode(' | ', array_values(array_unique($types))), $schema);
                }
            }
        }

        $allOf = $schema['allOf'] ?? null;

        if (is_array($allOf)) {
            $types = [];

            foreach ($allOf as $child) {
                if (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    $types[] = $this->tsSchemaType($child, $spec, $depth + 1, $seenRefs);
                }
            }

            if ($types !== []) {
                return $this->maybeAddNull(implode(' & ', array_values(array_unique($types))), $schema);
            }
        }

        $enum = $schema['enum'] ?? null;

        if (is_array($enum) && $enum !== []) {
            $literals = [];

            foreach ($enum as $value) {
                if (is_string($value)) {
                    $literals[] = $this->tsString($value);
                } elseif (is_int($value) || is_float($value)) {
                    $literals[] = (string) $value;
                } elseif (is_bool($value)) {
                    $literals[] = $value ? 'true' : 'false';
                } elseif ($value === null) {
                    $literals[] = 'null';
                }
            }

            if ($literals !== []) {
                return $this->maybeAddNull(implode(' | ', array_values(array_unique($literals))), $schema);
            }
        }

        $type = $schema['type'] ?? null;
        $typeNames = [];
        $nullable = ($schema['nullable'] ?? false) === true;

        if (is_string($type)) {
            if ($type === 'null') {
                $nullable = true;
            } else {
                $typeNames[] = $type;
            }
        } elseif (is_array($type)) {
            foreach ($type as $candidate) {
                if (! is_string($candidate)) {
                    continue;
                }

                if ($candidate === 'null') {
                    $nullable = true;
                } else {
                    $typeNames[] = $candidate;
                }
            }
        }

        if ($typeNames === []) {
            if (is_array($schema['properties'] ?? null)) {
                $typeNames[] = 'object';
            } elseif (array_key_exists('items', $schema)) {
                $typeNames[] = 'array';
            }
        }

        $parts = [];

        foreach ($typeNames as $typeName) {
            $parts[] = $this->tsTypeForSingleType($typeName, $schema, $spec, $depth, $seenRefs);
        }

        if ($nullable) {
            $parts[] = 'null';
        }

        $parts = array_values(array_unique($parts));

        return $parts !== [] ? implode(' | ', $parts) : 'unknown';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $seenRefs
     */
    private function tsTypeForSingleType(
        string $typeName,
        array $schema,
        array $spec,
        int $depth,
        array $seenRefs,
    ): string {
        return match ($typeName) {
            'string' => 'string',
            'integer', 'number' => 'number',
            'boolean' => 'boolean',
            'null' => 'null',
            'array' => $this->tsArrayType($schema, $spec, $depth, $seenRefs),
            'object' => $this->tsObjectType($schema, $spec, $depth, $seenRefs),
            default => 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $seenRefs
     */
    private function tsArrayType(array $schema, array $spec, int $depth, array $seenRefs): string
    {
        $items = $schema['items'] ?? null;
        $itemType = is_array($items)
            ? $this->tsSchemaType($items, $spec, $depth + 1, $seenRefs)
            : 'unknown';

        return 'Array<' . $itemType . '>';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $seenRefs
     */
    private function tsObjectType(array $schema, array $spec, int $depth, array $seenRefs): string
    {
        $lines = $this->tsObjectPropertyLines($schema, $spec, $depth, $seenRefs);

        if ($lines !== null) {
            return '{ ' . implode(' ', $lines) . ' }';
        }

        $additional = $schema['additionalProperties'] ?? null;

        if (is_array($additional)) {
            return 'Record<string, ' . $this->tsSchemaType($additional, $spec, $depth + 1, $seenRefs) . '>';
        }

        return 'Record<string, unknown>';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     * @param  array<string, true>  $seenRefs
     * @return list<string>|null
     */
    private function tsObjectPropertyLines(
        array $schema,
        array $spec,
        int $depth = 0,
        array $seenRefs = [],
    ): ?array {
        $schema = $this->resolveRef($schema, $spec);
        $properties = $schema['properties'] ?? null;

        if (! is_array($properties) || $properties === []) {
            return null;
        }

        $required = $this->requiredPropertyNames($schema);
        $usedPropertyNames = [];
        $lines = [];

        foreach ($properties as $name => $propertySchema) {
            if (! is_string($name) || ! is_array($propertySchema)) {
                continue;
            }

            /** @var array<string, mixed> $propertySchema */
            $identifier = $this->uniqueIdentifier(
                $this->tsIdentifier($name, 'field', false),
                $usedPropertyNames,
            );
            $optional = ! in_array($name, $required, true);
            $type = $this->tsSchemaType($propertySchema, $spec, $depth + 1, $seenRefs);

            $lines[] = $identifier . ($optional ? '?' : '') . ': ' . $type . ';';
        }

        return $lines !== [] ? $lines : null;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function maybeAddNull(string $type, array $schema): string
    {
        $nullable = ($schema['nullable'] ?? false) === true;
        $schemaType = $schema['type'] ?? null;

        if (is_array($schemaType) && in_array('null', $schemaType, true)) {
            $nullable = true;
        }

        if ($nullable && $type !== 'null' && ! str_contains($type, 'null')) {
            return $type . ' | null';
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function requiredPropertyNames(array $schema): array
    {
        $required = $schema['required'] ?? null;

        if (! is_array($required)) {
            return [];
        }

        $names = [];

        foreach ($required as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>|null
     */
    private function successResponseSchema(array $operation, array $spec): ?array
    {
        $responses = $operation['responses'] ?? null;

        if (! is_array($responses)) {
            return null;
        }

        $candidate = null;

        if (isset($responses['200']) && is_array($responses['200'])) {
            $candidate = $responses['200'];
        } else {
            foreach ($responses as $status => $response) {
                if (is_array($response) && preg_match('/\A2[0-9]{2}\z/', (string) $status) === 1) {
                    $candidate = $response;
                    break;
                }
            }
        }

        if ($candidate === null) {
            return null;
        }

        /** @var array<string, mixed> $candidate */
        $candidate = $this->resolveRef($candidate, $spec);

        return $this->mediaSchema($candidate['content'] ?? null, $spec);
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<string, mixed>  $spec
     * @return list<array<string, mixed>>
     */
    private function operationParameters(array $operation, array $spec): array
    {
        $parameters = $operation['parameters'] ?? null;

        if (! is_array($parameters)) {
            return [];
        }

        $resolved = [];

        foreach ($parameters as $parameter) {
            if (! is_array($parameter)) {
                continue;
            }

            /** @var array<string, mixed> $parameter */
            $resolved[] = $this->resolveRef($parameter, $spec);
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<array{path: string, method: string, operation: array<string, mixed>}>
     */
    private function operations(array $spec): array
    {
        $paths = $spec['paths'] ?? null;

        if (! is_array($paths)) {
            return [];
        }

        $operations = [];

        foreach ($paths as $path => $pathItem) {
            if (! is_string($path) || ! is_array($pathItem)) {
                continue;
            }

            /** @var array<string, mixed> $pathItem */
            $pathItem = $this->resolveRef($pathItem, $spec);

            foreach (self::HTTP_METHODS as $method) {
                $operation = $pathItem[$method] ?? null;

                if (! is_array($operation)) {
                    continue;
                }

                /** @var array<string, mixed> $operation */
                $operations[] = [
                    'path' => $path,
                    'method' => strtoupper($method),
                    'operation' => $operation,
                ];
            }
        }

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private function operationTag(array $operation): string
    {
        $tags = $operation['tags'] ?? null;

        if (is_array($tags)) {
            foreach ($tags as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    return trim($tag);
                }
            }
        }

        return 'General';
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private function operationName(array $operation, string $method, string $path): string
    {
        foreach (['summary', 'operationId'] as $key) {
            $value = $operation[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return strtoupper($method) . ' ' . $path;
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private function operationDescription(array $operation): string
    {
        $summary = $this->stringValue($operation['summary'] ?? null);
        $description = $this->stringValue($operation['description'] ?? null);

        if ($summary !== '' && $description !== '' && $summary !== $description) {
            return $summary . "\n\n" . $description;
        }

        return $description !== '' ? $description : $summary;
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<string, true>  $usedMethodNames
     * @return array{method: string, prefix: string}
     */
    private function operationTsNames(array $operation, string $method, string $path, array &$usedMethodNames): array
    {
        $operationId = $operation['operationId'] ?? null;
        $hasOperationId = is_string($operationId) && trim($operationId) !== '';

        if ($hasOperationId) {
            $parts = $this->nameParts(trim($operationId));
            $lastPart = $parts[count($parts) - 1] ?? 'operation';

            if (strtoupper($lastPart) === $lastPart) {
                $lastPart = strtolower($lastPart);
            }

            $methodBase = lcfirst($lastPart);
        } else {
            $pathParts = $this->nameParts(trim($path, '/'));
            $parts = [strtolower($method), ...$pathParts];
            $methodBase = $this->camelCase($parts);
        }

        if ($parts === []) {
            $parts = ['operation'];
        }

        $prefix = $this->tsIdentifier($this->pascalCase($parts), 'Operation');
        $candidate = $this->tsIdentifier($methodBase !== '' ? $methodBase : 'operation', 'operation');

        if (in_array($candidate, self::RESERVED_CLASS_MEMBERS, true)) {
            $candidate = $this->tsIdentifier($this->camelCase($parts), 'operation');
        }

        return [
            'method' => $this->uniqueMethodName($candidate, $usedMethodNames),
            'prefix' => $prefix,
        ];
    }

    /**
     * @return list<string>
     */
    private function nameParts(string $value): array
    {
        $parts = preg_split('/[^A-Za-z0-9]+/', $value);

        if ($parts === false) {
            return [];
        }

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  list<string>  $parts
     */
    private function pascalCase(array $parts): string
    {
        $result = '';

        foreach ($parts as $part) {
            $result .= ucfirst($part);
        }

        return $result !== '' ? $result : 'Operation';
    }

    /**
     * @param  list<string>  $parts
     */
    private function camelCase(array $parts): string
    {
        if ($parts === []) {
            return 'operation';
        }

        $result = strtolower($parts[0]);

        foreach (array_slice($parts, 1) as $part) {
            $result .= ucfirst($part);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $pathArgsByName
     */
    private function tsPathExpression(string $basePath, string $path, array $pathArgsByName): string
    {
        $fullPath = $this->joinPaths($basePath, $path);
        $parts = preg_split('/\{([^{}]+)\}/', $fullPath, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $this->tsString($fullPath);
        }

        $segments = [];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                if ($part !== '') {
                    $segments[] = $this->tsString($part);
                }

                continue;
            }

            $identifier = is_string($pathArgsByName[$part] ?? null)
                ? (string) $pathArgsByName[$part]
                : $this->tsIdentifier($part, 'param');

            $segments[] = 'encodeURIComponent(String(' . $identifier . '))';
        }

        if ($segments === []) {
            return $this->tsString('');
        }

        return implode(' + ', $segments);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function mediaSchema(mixed $content, array $spec): ?array
    {
        if (! is_array($content)) {
            return null;
        }

        $media = $content['application/json'] ?? null;

        if (! is_array($media)) {
            foreach ($content as $candidate) {
                if (is_array($candidate)) {
                    $media = $candidate;
                    break;
                }
            }
        }

        if (! is_array($media)) {
            return null;
        }

        $schema = $media['schema'] ?? null;

        if (! is_array($schema)) {
            return null;
        }

        /** @var array<string, mixed> $schema */
        return $this->resolveRef($schema, $spec);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec
     */
    private function schemaExample(
        array $schema,
        array $spec,
        int $depth = 0,
        array $seenRefs = [],
    ): mixed {
        if ($depth > 12) {
            return null;
        }

        $ref = $schema['$ref'] ?? null;

        if (is_string($ref)) {
            if (isset($seenRefs[$ref])) {
                return null;
            }

            $resolved = str_starts_with($ref, '#/')
                ? $this->resolveJsonPointer($spec, substr($ref, 2))
                : null;

            if (! is_array($resolved)) {
                return null;
            }

            $seenRefs[$ref] = true;

            /** @var array<string, mixed> $resolved */
            return $this->schemaExample($resolved, $spec, $depth + 1, $seenRefs);
        }

        if (array_key_exists('example', $schema)) {
            return $schema['example'];
        }

        if (array_key_exists('default', $schema)) {
            return $schema['default'];
        }

        $enum = $schema['enum'] ?? null;

        if (is_array($enum) && $enum !== []) {
            return $enum[array_key_first($enum)];
        }

        $allOf = $schema['allOf'] ?? null;

        if (is_array($allOf)) {
            $merged = [];

            foreach ($allOf as $child) {
                if (! is_array($child)) {
                    continue;
                }

                /** @var array<string, mixed> $child */
                $example = $this->schemaExample($child, $spec, $depth + 1, $seenRefs);

                if (is_array($example)) {
                    foreach ($example as $key => $value) {
                        $merged[$key] = $value;
                    }
                } elseif ($example !== null) {
                    return $example;
                }
            }

            if ($merged !== []) {
                return $merged;
            }
        }

        foreach (['oneOf', 'anyOf'] as $combinator) {
            $children = $schema[$combinator] ?? null;

            if (is_array($children)) {
                foreach ($children as $child) {
                    if (! is_array($child)) {
                        continue;
                    }

                    /** @var array<string, mixed> $child */
                    $example = $this->schemaExample($child, $spec, $depth + 1, $seenRefs);

                    if ($example !== null) {
                        return $example;
                    }
                }
            }
        }

        $type = $this->schemaType($schema);

        if ($type === 'object') {
            $example = [];
            $properties = $schema['properties'] ?? null;

            if (is_array($properties)) {
                foreach ($properties as $name => $propertySchema) {
                    if (! is_string($name) || ! is_array($propertySchema)) {
                        continue;
                    }

                    /** @var array<string, mixed> $propertySchema */
                    $example[$name] = $this->schemaExample($propertySchema, $spec, $depth + 1, $seenRefs);
                }
            }

            $additional = $schema['additionalProperties'] ?? null;

            if ($example === [] && is_array($additional)) {
                /** @var array<string, mixed> $additional */
                $example['key'] = $this->schemaExample($additional, $spec, $depth + 1, $seenRefs);
            }

            return $example;
        }

        if ($type === 'array') {
            $items = $schema['items'] ?? null;

            return [
                is_array($items)
                    ? $this->schemaExample($items, $spec, $depth + 1, $seenRefs)
                    : null,
            ];
        }

        if ($type === 'boolean') {
            return true;
        }

        if ($type === 'integer' || $type === 'number') {
            return 0;
        }

        if ($type === 'null') {
            return null;
        }

        $format = $schema['format'] ?? null;

        if (is_string($format)) {
            return match ($format) {
                'date' => '2026-01-01',
                'date-time' => '2026-01-01T00:00:00Z',
                'email' => 'user@example.com',
                'uri', 'url' => 'https://example.com',
                'uuid' => '00000000-0000-4000-8000-000000000000',
                default => 'string',
            };
        }

        return 'string';
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function schemaType(array $schema): ?string
    {
        $type = $schema['type'] ?? null;

        if (is_string($type)) {
            return $type;
        }

        if (is_array($type)) {
            foreach ($type as $candidate) {
                if (is_string($candidate) && $candidate !== 'null') {
                    return $candidate;
                }
            }

            foreach ($type as $candidate) {
                if ($candidate === 'null') {
                    return 'null';
                }
            }
        }

        if (is_array($schema['properties'] ?? null)) {
            return 'object';
        }

        if (array_key_exists('items', $schema)) {
            return 'array';
        }

        if (array_key_exists('enum', $schema)) {
            return 'string';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $parameter
     * @param  array<string, mixed>  $spec
     */
    private function postmanParameterValue(array $parameter, array $spec): string
    {
        $parameter = $this->resolveRef($parameter, $spec);
        $example = $this->parameterExample($parameter, $spec);

        if (is_bool($example)) {
            return $example ? 'true' : 'false';
        }

        if ($example === null) {
            return '';
        }

        if (is_scalar($example)) {
            return (string) $example;
        }

        return $this->encodeJson($example);
    }

    /**
     * @param  array<string, mixed>  $parameter
     * @param  array<string, mixed>  $spec
     */
    private function parameterExample(array $parameter, array $spec): mixed
    {
        if (array_key_exists('example', $parameter)) {
            return $parameter['example'];
        }

        $examples = $parameter['examples'] ?? null;

        if (is_array($examples)) {
            foreach ($examples as $example) {
                if (is_array($example) && array_key_exists('value', $example)) {
                    return $example['value'];
                }
            }
        }

        $schema = $parameter['schema'] ?? null;

        if (is_array($schema)) {
            /** @var array<string, mixed> $schema */
            return $this->schemaExample($schema, $spec);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function specTitle(array $spec): string
    {
        $info = $spec['info'] ?? null;

        if (is_array($info)) {
            $title = $info['title'] ?? null;

            if (is_string($title) && trim($title) !== '') {
                return trim($title);
            }
        }

        return (string) config('app.name', 'ERP');
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function specDescription(array $spec): string
    {
        $info = $spec['info'] ?? null;

        if (is_array($info)) {
            return $this->stringValue($info['description'] ?? null);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function apiBasePath(array $spec): string
    {
        $servers = $spec['servers'] ?? null;

        if (is_array($servers)) {
            foreach ($servers as $server) {
                if (! is_array($server)) {
                    continue;
                }

                $url = $server['url'] ?? null;

                if (! is_string($url) || trim($url) === '') {
                    continue;
                }

                $path = parse_url(trim($url), PHP_URL_PATH);

                if (is_string($path) && $path !== '' && $path !== '/') {
                    return '/' . trim($path, '/');
                }
            }
        }

        $configured = config('scramble.api_path');

        if (is_string($configured) && trim($configured) !== '') {
            return '/' . trim($configured, '/');
        }

        return self::DEFAULT_API_PATH;
    }

    private function joinPaths(string $basePath, string $path): string
    {
        $base = '/' . trim($basePath, '/');
        $relative = '/' . ltrim($path, '/');

        return $base === '/' ? $relative : rtrim($base, '/') . $relative;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function resolveRef(array $node, array $spec): array
    {
        $seen = [];

        while (true) {
            $ref = $node['$ref'] ?? null;

            if (! is_string($ref) || ! str_starts_with($ref, '#/') || isset($seen[$ref])) {
                return $node;
            }

            $seen[$ref] = true;
            $resolved = $this->resolveJsonPointer($spec, substr($ref, 2));

            if (! is_array($resolved)) {
                return $node;
            }

            /** @var array<string, mixed> $resolved */
            $node = $resolved;
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function resolveJsonPointer(array $document, string $pointer): mixed
    {
        $current = $document;

        foreach (explode('/', $pointer) as $segment) {
            if ($segment === '') {
                continue;
            }

            $key = str_replace(['~1', '~0'], ['/', '~'], $segment);

            if (! is_array($current) || ! array_key_exists($key, $current)) {
                return null;
            }

            $current = $current[$key];
        }

        return $current;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueIdentifier(string $candidate, array &$used): string
    {
        $root = $candidate;
        $suffix = 2;

        while (isset($used[$candidate])) {
            $candidate = $root . '_' . $suffix;
            $suffix++;
        }

        $used[$candidate] = true;

        return $candidate;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueTypeName(string $base, array &$used): string
    {
        $candidate = $this->tsIdentifier($base, 'OperationType');
        $root = $candidate;
        $suffix = 2;

        while (isset($used[$candidate])) {
            $candidate = $root . $suffix;
            $suffix++;
        }

        $used[$candidate] = true;

        return $candidate;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueMethodName(string $candidate, array &$used): string
    {
        $candidate = $this->tsIdentifier($candidate, 'operation');
        $root = $candidate;
        $suffix = 2;

        while (isset($used[$candidate]) || in_array($candidate, self::RESERVED_CLASS_MEMBERS, true)) {
            $candidate = $root . '_' . $suffix;
            $suffix++;
        }

        $used[$candidate] = true;

        return $candidate;
    }

    private function tsIdentifier(string $raw, string $fallback = 'value', bool $avoidReserved = true): string
    {
        $candidate = preg_replace('/[^A-Za-z0-9_]+/', '_', trim($raw)) ?? '';

        if ($candidate === '') {
            $candidate = $fallback;
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            $candidate = '_' . $candidate;
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            $candidate = $fallback;
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            $candidate = 'value';
        }

        if ($avoidReserved && in_array(strtolower($candidate), self::TS_RESERVED_WORDS, true)) {
            $candidate .= '_';
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            return 'value';
        }

        return $candidate;
    }

    private function postmanVariableName(string $name): string
    {
        $candidate = preg_replace('/[^A-Za-z0-9_]+/', '_', trim($name)) ?? '';

        if ($candidate === '') {
            $candidate = 'param';
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            $candidate = '_' . $candidate;
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $candidate) !== 1) {
            $candidate = 'param';
        }

        return $candidate;
    }

    /**
     * @param  list<string>  $lines
     */
    private function tsDocComment(array $lines, string $indent = ''): string
    {
        $out = $indent . "/**\n";

        foreach ($lines as $line) {
            $sanitized = $this->sanitizeJsDoc($line);
            $out .= $indent . ' *' . ($sanitized !== '' ? ' ' . $sanitized : '') . "\n";
        }

        return $out . $indent . " */\n";
    }

    private function sanitizeJsDoc(string $value): string
    {
        $value = str_replace(["\r", "\n", "\u{2028}", "\u{2029}"], ' ', $value);

        return str_replace('*/', '*\\/', $value);
    }

    private function tsString(string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
    }

    private function encodeJson(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($value, $flags);
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
