import type {
    OpenApiDocument,
    OpenApiOperation,
    OpenApiParameter,
    OpenApiPathItem,
    OpenApiResponse,
    OpenApiSchema,
} from '@/types/openapi';

const HTTP_METHODS = [
    'get',
    'post',
    'put',
    'patch',
    'delete',
    'head',
    'options',
    'trace',
] as const;

export interface OpenApiContractParameter {
    name: string;
    in: string;
    type: string;
    description: string;
    required: boolean;
}

export interface OpenApiContractField {
    name: string;
    type: string;
    nullable: boolean;
}

export interface OpenApiContractEndpoint {
    key: string;
    method: string;
    /** Path dalam spesifikasi, mis. `/products/{code}`. */
    path: string;
    /** Path lengkap termasuk prefiks server, mis. `/api/external/v1/products/{code}`. */
    fullPath: string;
    summary: string;
    description: string;
    parameters: OpenApiContractParameter[];
    /** Properti baris respons 200 (allowlist field aman). */
    fields: OpenApiContractField[];
    /** Respons 200 berupa daftar berhalaman (`data[]` + `meta`). */
    isList: boolean;
    metaFields: string[];
}

export interface OpenApiContract {
    title: string;
    /** Nilai `openapi` dokumen, mis. `3.1.2`. */
    version: string;
    serverUrl: string;
    endpoints: OpenApiContractEndpoint[];
    raw: OpenApiDocument;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function resolveRef<T extends object>(
    node: T | undefined,
    document: OpenApiDocument,
): T | undefined {
    const ref = (node as { $ref?: unknown } | undefined)?.$ref;
    if (typeof ref !== 'string' || !ref.startsWith('#/')) return node;

    let current: unknown = document;

    for (const rawSegment of ref.slice(2).split('/')) {
        const segment = decodeURIComponent(rawSegment)
            .replaceAll('~1', '/')
            .replaceAll('~0', '~');
        if (!isRecord(current)) return node;
        current = current[segment];
    }

    return isRecord(current) ? (current as T) : node;
}

function trimTrailingSlashes(value: string): string {
    let end = value.length;
    while (end > 0 && value[end - 1] === '/') end -= 1;

    return value.slice(0, end);
}

function deriveBasePath(serverUrl: string): string {
    if (serverUrl === '') return '';

    try {
        return trimTrailingSlashes(
            new URL(serverUrl, 'http://localhost').pathname,
        );
    } catch {
        return '';
    }
}

function joinPaths(basePath: string, path: string): string {
    const suffix = path.startsWith('/') ? path : `/${path}`;

    if (
        basePath !== '' &&
        (suffix === basePath || suffix.startsWith(`${basePath}/`))
    ) {
        return suffix;
    }

    return `${basePath}${suffix}`;
}

function isNullSchema(schema: OpenApiSchema | undefined): boolean {
    if (!schema) return false;
    if (schema.type === 'null') return true;

    return (
        Array.isArray(schema.type) &&
        schema.type.length === 1 &&
        schema.type[0] === 'null'
    );
}

function unionType(members: OpenApiSchema[]): {
    type: string;
    nullable: boolean;
} {
    const nonNull = members.filter((member) => !isNullSchema(member));
    const first = describeSchema(nonNull[0]);

    return {
        type: nonNull.length > 0 ? first.type : 'null',
        nullable: nonNull.length !== members.length || first.nullable,
    };
}

function describeSchema(schema: OpenApiSchema | undefined): {
    type: string;
    nullable: boolean;
} {
    if (!schema) return { type: 'unknown', nullable: false };

    const members = schema.anyOf ?? schema.oneOf;
    if (members && members.length > 0) return unionType(members);

    const declaredNullable = schema.nullable === true;

    if (Array.isArray(schema.type)) {
        const types = schema.type.filter((item) => item !== 'null');

        return {
            type: types.length > 0 ? types.join(' | ') : 'unknown',
            nullable: declaredNullable || types.length !== schema.type.length,
        };
    }

    if (schema.type === 'array') {
        return {
            type: schema.items
                ? `array<${describeSchema(schema.items).type}>`
                : 'array',
            nullable: declaredNullable,
        };
    }

    if (typeof schema.type === 'string') {
        return { type: schema.type, nullable: declaredNullable };
    }

    if (schema.allOf && schema.allOf.length > 0) {
        return describeSchema(schema.allOf[0]);
    }

    if (schema.properties) {
        return { type: 'object', nullable: declaredNullable };
    }

    if (typeof schema.$ref === 'string') {
        return {
            type: schema.$ref.split('/').pop() ?? 'object',
            nullable: declaredNullable,
        };
    }

    return { type: 'unknown', nullable: declaredNullable };
}

function describeSchemaText(schema: OpenApiSchema | undefined): string {
    const { type, nullable } = describeSchema(schema);

    return nullable && type !== 'null' ? `${type} | null` : type;
}

function success200(
    document: OpenApiDocument,
    operation: OpenApiOperation,
): OpenApiResponse | undefined {
    return resolveRef<OpenApiResponse>(operation.responses?.['200'], document);
}

function responseSchema(
    document: OpenApiDocument,
    operation: OpenApiOperation,
): OpenApiSchema | undefined {
    const content = success200(document, operation)?.content;
    if (!content) return undefined;

    const media = content['application/json'] ?? Object.values(content)[0];

    return resolveRef<OpenApiSchema>(media?.schema, document);
}

function extractParameters(
    document: OpenApiDocument,
    pathItem: OpenApiPathItem,
    operation: OpenApiOperation,
): OpenApiContractParameter[] {
    const merged = new Map<string, OpenApiContractParameter>();

    // Parameter level-path dulu, lalu level-operasi menimpa yang sama (lokasi + nama).
    for (const raw of [
        ...(pathItem.parameters ?? []),
        ...(operation.parameters ?? []),
    ]) {
        const parameter = resolveRef<OpenApiParameter>(raw, document);
        if (!parameter?.name) continue;

        const location = parameter.in ?? 'query';

        merged.set(`${location}:${parameter.name}`, {
            name: parameter.name,
            in: location,
            type: describeSchemaText(
                resolveRef<OpenApiSchema>(parameter.schema, document),
            ),
            description: parameter.description ?? '',
            required: parameter.required === true,
        });
    }

    return [...merged.values()];
}

interface ResponseShape {
    fields: OpenApiContractField[];
    isList: boolean;
    metaFields: string[];
}

function extractResponseShape(
    document: OpenApiDocument,
    operation: OpenApiOperation,
): ResponseShape {
    const schema = responseSchema(document, operation);
    if (!schema) return { fields: [], isList: false, metaFields: [] };

    const data = resolveRef<OpenApiSchema>(schema.properties?.data, document);
    const isList = data?.type === 'array' || data?.items !== undefined;
    const meta = resolveRef<OpenApiSchema>(schema.properties?.meta, document);
    const rowSchema = isList
        ? resolveRef<OpenApiSchema>(data?.items, document)
        : (data ?? schema);

    const fields = Object.entries(rowSchema?.properties ?? {}).map(
        ([name, property]) => {
            const { type, nullable } = describeSchema(
                resolveRef<OpenApiSchema>(property, document),
            );

            return { name, type, nullable };
        },
    );

    return {
        fields,
        isList,
        metaFields: Object.keys(meta?.properties ?? {}),
    };
}

/** Ubah dokumen OpenAPI menjadi daftar endpoint yang siap ditampilkan UI. */
export function parseOpenApiContract(
    document: OpenApiDocument,
): OpenApiContract {
    const serverUrl = trimTrailingSlashes(document.servers?.[0]?.url ?? '');
    const basePath = deriveBasePath(serverUrl);
    const endpoints: OpenApiContractEndpoint[] = [];

    for (const [path, rawItem] of Object.entries(document.paths ?? {})) {
        if (!isRecord(rawItem)) continue;

        for (const method of HTTP_METHODS) {
            const rawOperation = rawItem[method];
            if (!isRecord(rawOperation)) continue;

            const operation = rawOperation as OpenApiOperation;

            endpoints.push({
                key: `${method}:${path}`,
                method,
                path,
                fullPath: joinPaths(basePath, path),
                summary: operation.summary ?? '',
                description:
                    operation.description ??
                    operation.summary ??
                    success200(document, operation)?.description ??
                    '',
                parameters: extractParameters(
                    document,
                    rawItem as OpenApiPathItem,
                    operation,
                ),
                ...extractResponseShape(document, operation),
            });
        }
    }

    return {
        title: document.info?.title?.trim() ?? '',
        version: document.openapi?.trim() ?? '',
        serverUrl,
        endpoints,
        raw: document,
    };
}

/** Saring endpoint berdasarkan path, ringkasan/deskripsi, nama parameter, atau nama field respons. */
export function filterOpenApiEndpoints(
    endpoints: OpenApiContractEndpoint[],
    query: string,
): OpenApiContractEndpoint[] {
    const term = query.trim().toLowerCase();
    if (term === '') return endpoints;

    return endpoints.filter((endpoint) =>
        [
            endpoint.method,
            endpoint.path,
            endpoint.fullPath,
            endpoint.summary,
            endpoint.description,
            ...endpoint.parameters.map((parameter) => parameter.name),
            ...endpoint.fields.map((field) => field.name),
        ]
            .join(' ')
            .toLowerCase()
            .includes(term),
    );
}

/** Jadikan URL server absolut; URL relatif dihitung terhadap origin halaman. */
export function resolveAbsoluteUrl(url: string, origin: string): string {
    try {
        return trimTrailingSlashes(new URL(url, origin).toString());
    } catch {
        return trimTrailingSlashes(url);
    }
}

/**
 * Contoh `curl` terautentikasi. Kunci selalu berupa placeholder; kunci asli tidak
 * pernah dimuat di UI (hanya tampil sekali saat dibuat atau dirotasi).
 */
export function buildCurlAuthExample(
    baseUrl: string,
    endpointPath: string,
    apiKeyPlaceholder = '<api_key>',
): string {
    const path = endpointPath.startsWith('/')
        ? endpointPath
        : `/${endpointPath}`;

    return [
        `curl -H "Authorization: Bearer ${apiKeyPlaceholder}" \\`,
        '     -H "Accept: application/json" \\',
        `     "${trimTrailingSlashes(baseUrl)}${path}"`,
    ].join('\n');
}
