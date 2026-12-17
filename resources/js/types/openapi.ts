/**
 * Tipe subset OpenAPI 3.1 yang dipakai penjelajah kontrak API eksternal (#1601).
 * Cukup untuk membaca paths, parameter, dan skema respons 200 yang dibangkitkan Scramble.
 */
export interface OpenApiSchema {
    $ref?: string;
    type?: string | string[];
    format?: string;
    nullable?: boolean;
    description?: string;
    enum?: unknown[];
    items?: OpenApiSchema;
    properties?: Record<string, OpenApiSchema>;
    required?: string[];
    anyOf?: OpenApiSchema[];
    oneOf?: OpenApiSchema[];
    allOf?: OpenApiSchema[];
}

export interface OpenApiParameter {
    $ref?: string;
    name?: string;
    in?: string;
    description?: string;
    required?: boolean;
    schema?: OpenApiSchema;
}

export interface OpenApiResponse {
    $ref?: string;
    description?: string;
    content?: Record<string, { schema?: OpenApiSchema }>;
}

export interface OpenApiOperation {
    operationId?: string;
    summary?: string;
    description?: string;
    tags?: string[];
    parameters?: OpenApiParameter[];
    responses?: Record<string, OpenApiResponse>;
}

export interface OpenApiPathItem {
    parameters?: OpenApiParameter[];
}

export interface OpenApiDocument {
    openapi?: string;
    info?: {
        title?: string;
        version?: string;
        description?: string;
    };
    servers?: Array<{ url?: string; description?: string }>;
    paths?: Record<string, unknown>;
    components?: {
        schemas?: Record<string, OpenApiSchema>;
        parameters?: Record<string, OpenApiParameter>;
        responses?: Record<string, OpenApiResponse>;
    };
}
