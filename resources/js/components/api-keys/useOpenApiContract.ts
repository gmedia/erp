'use client';

import axios from '@/lib/axios';
import type { OpenApiDocument } from '@/types/openapi';
import {
    parseOpenApiContract,
    type OpenApiContract,
} from '@/utils/openapi-contract';
import { useQuery, type UseQueryResult } from '@tanstack/react-query';

/** Spesifikasi OpenAPI 3.1 API eksternal v1 (T7B1-PR1, #1579); izin `api_key`. */
const OPENAPI_SPEC_ENDPOINT = '/api/api-keys/openapi.json';

/** Terpisah dari `['api-keys']` agar mutasi kunci API tidak ikut me-refetch spesifikasi. */
const OPENAPI_QUERY_KEY = ['openapi-contract', 'external-v1'];

function isOpenApiDocument(value: unknown): value is OpenApiDocument {
    if (typeof value !== 'object' || value === null) return false;

    const candidate = value as { openapi?: unknown; paths?: unknown };

    return (
        typeof candidate.openapi === 'string' &&
        typeof candidate.paths === 'object' &&
        candidate.paths !== null
    );
}

/**
 * Memuat dan mengurai kontrak OpenAPI 3.1 API eksternal. Dipanggil dari panel yang
 * baru ter-mount saat tab dibuka, sehingga spesifikasi tidak diambil sebelum diperlukan.
 */
export function useOpenApiContract(): UseQueryResult<OpenApiContract, Error> {
    return useQuery<OpenApiDocument, Error, OpenApiContract>({
        queryKey: OPENAPI_QUERY_KEY,
        retry: false,
        staleTime: 60_000,
        queryFn: async () => {
            const response = await axios.get<unknown>(OPENAPI_SPEC_ENDPOINT);

            if (!isOpenApiDocument(response.data)) {
                throw new TypeError('Invalid OpenAPI document.');
            }

            return response.data;
        },
        select: parseOpenApiContract,
    });
}
