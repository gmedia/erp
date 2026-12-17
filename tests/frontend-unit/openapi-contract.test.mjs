// Unit test pembaca kontrak OpenAPI 3.1 untuk penjelajah API eksternal (T7B1-PR2, #1601).
//
// Berkas TypeScript dibundel dengan esbuild lalu diuji dengan `node:test`
// bawaan Node (pola sama dengan assistant-draft-prefill.test.mjs).
//
// Jalankan: npm run test:frontend-unit

import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'openapi-contract-'));

let contract;

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: { 'openapi-contract': 'resources/js/utils/openapi-contract.ts' },
        outdir: outDir,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        tsconfig: join(root, 'tsconfig.json'),
        logLevel: 'silent',
    });

    contract = await import(
        pathToFileURL(join(outDir, 'openapi-contract.js')).href
    );
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

const PRODUCT_ROW = {
    type: 'object',
    properties: {
        code: { type: 'string' },
        name: { type: 'string' },
        category_name: { type: ['string', 'null'] },
        is_active: { type: 'boolean' },
    },
    required: ['code', 'name', 'category_name', 'is_active'],
};

const META = {
    type: 'object',
    properties: {
        current_page: { type: 'integer' },
        per_page: { type: 'integer' },
        total: { type: 'integer' },
        last_page: { type: 'integer' },
    },
};

/** Bentuk dokumen mengikuti keluaran Scramble untuk `/api/external/v1`. */
function specFixture() {
    return {
        openapi: '3.1.2',
        info: { title: 'PT Contoh Netral', version: '0.0.1' },
        servers: [{ url: 'https://erp.perusahaan.contoh/api/external/v1' }],
        paths: {
            '/products': {
                get: {
                    operationId: 'externalApi.products',
                    parameters: [
                        {
                            name: 'search',
                            in: 'query',
                            schema: { type: ['string', 'null'] },
                        },
                        {
                            name: 'per_page',
                            in: 'query',
                            description: 'Maksimal 100 baris.',
                            schema: { type: ['integer', 'null'] },
                        },
                    ],
                    responses: {
                        200: {
                            description: 'Daftar produk yang dapat dilihat API key.',
                            content: {
                                'application/json': {
                                    schema: {
                                        type: 'object',
                                        properties: {
                                            data: { type: 'array', items: PRODUCT_ROW },
                                            meta: META,
                                        },
                                    },
                                },
                            },
                        },
                        422: { $ref: '#/components/responses/ValidationException' },
                    },
                },
            },
            '/products/{code}': {
                get: {
                    operationId: 'externalApi.product',
                    parameters: [
                        {
                            name: 'code',
                            in: 'path',
                            required: true,
                            schema: { type: 'string' },
                        },
                    ],
                    responses: {
                        200: {
                            description: 'Detail produk berdasarkan kode.',
                            content: {
                                'application/json': {
                                    schema: {
                                        type: 'object',
                                        properties: { data: PRODUCT_ROW },
                                    },
                                },
                            },
                        },
                    },
                },
            },
            '/stock-on-hand': {
                get: {
                    summary: 'Saldo terakhir per (gudang, produk)',
                    parameters: [{ $ref: '#/components/parameters/PerPage' }],
                    responses: {
                        200: { $ref: '#/components/responses/StockList' },
                    },
                },
            },
        },
        components: {
            parameters: {
                PerPage: {
                    name: 'per_page',
                    in: 'query',
                    schema: { type: 'integer' },
                },
            },
            responses: {
                StockList: {
                    description: 'Saldo stok terakhir per gudang dan produk.',
                    content: {
                        'application/json': {
                            schema: {
                                type: 'object',
                                properties: {
                                    data: {
                                        type: 'array',
                                        items: {
                                            type: 'object',
                                            properties: {
                                                product_code: { type: 'string' },
                                                balance_after: {
                                                    anyOf: [
                                                        { type: 'string' },
                                                        { type: 'null' },
                                                    ],
                                                },
                                            },
                                        },
                                    },
                                    meta: META,
                                },
                            },
                        },
                    },
                },
                ValidationException: { description: 'Validation error' },
            },
        },
    };
}

describe('parseOpenApiContract', () => {
    it('membaca judul, versi OpenAPI, server, dan semua endpoint', () => {
        const parsed = contract.parseOpenApiContract(specFixture());

        assert.equal(parsed.title, 'PT Contoh Netral');
        assert.equal(parsed.version, '3.1.2');
        assert.equal(
            parsed.serverUrl,
            'https://erp.perusahaan.contoh/api/external/v1',
        );
        assert.deepEqual(
            parsed.endpoints.map((endpoint) => endpoint.key),
            ['get:/products', 'get:/products/{code}', 'get:/stock-on-hand'],
        );
    });

    it('menambahkan prefiks server ke path lengkap tanpa menggandakannya', () => {
        const parsed = contract.parseOpenApiContract(specFixture());

        assert.deepEqual(
            parsed.endpoints.map((endpoint) => endpoint.fullPath),
            [
                '/api/external/v1/products',
                '/api/external/v1/products/{code}',
                '/api/external/v1/stock-on-hand',
            ],
        );

        const absolute = specFixture();
        absolute.paths = {
            '/api/external/v1/products': absolute.paths['/products'],
        };

        assert.equal(
            contract.parseOpenApiContract(absolute).endpoints[0].fullPath,
            '/api/external/v1/products',
        );
    });

    it('memetakan parameter query dan path dengan tipe, lokasi, deskripsi, dan wajib', () => {
        const [list, detail] = contract.parseOpenApiContract(specFixture()).endpoints;

        assert.deepEqual(list.parameters, [
            {
                name: 'search',
                in: 'query',
                type: 'string | null',
                description: '',
                required: false,
            },
            {
                name: 'per_page',
                in: 'query',
                type: 'integer | null',
                description: 'Maksimal 100 baris.',
                required: false,
            },
        ]);
        assert.deepEqual(detail.parameters, [
            {
                name: 'code',
                in: 'path',
                type: 'string',
                description: '',
                required: true,
            },
        ]);
    });

    it('memetakan properti respons 200 beserta tipe dan nullable', () => {
        const [list, detail] = contract.parseOpenApiContract(specFixture()).endpoints;

        const expected = [
            { name: 'code', type: 'string', nullable: false },
            { name: 'name', type: 'string', nullable: false },
            { name: 'category_name', type: 'string', nullable: true },
            { name: 'is_active', type: 'boolean', nullable: false },
        ];

        assert.deepEqual(list.fields, expected);
        assert.deepEqual(detail.fields, expected);
    });

    it('membedakan respons daftar (data[] + meta) dari respons detail', () => {
        const [list, detail] = contract.parseOpenApiContract(specFixture()).endpoints;

        assert.equal(list.isList, true);
        assert.deepEqual(list.metaFields, [
            'current_page',
            'per_page',
            'total',
            'last_page',
        ]);
        assert.equal(detail.isList, false);
        assert.deepEqual(detail.metaFields, []);
    });

    it('mengikuti $ref untuk parameter dan respons serta membaca anyOf nullable', () => {
        const stock = contract.parseOpenApiContract(specFixture()).endpoints[2];

        assert.deepEqual(stock.parameters, [
            {
                name: 'per_page',
                in: 'query',
                type: 'integer',
                description: '',
                required: false,
            },
        ]);
        assert.deepEqual(stock.fields, [
            { name: 'product_code', type: 'string', nullable: false },
            { name: 'balance_after', type: 'string', nullable: true },
        ]);
    });

    it('memakai ringkasan atau deskripsi respons 200 sebagai deskripsi endpoint', () => {
        const [list, , stock] = contract.parseOpenApiContract(specFixture()).endpoints;

        assert.equal(list.summary, '');
        assert.equal(list.description, 'Daftar produk yang dapat dilihat API key.');
        assert.equal(stock.summary, 'Saldo terakhir per (gudang, produk)');
        assert.equal(stock.description, 'Saldo terakhir per (gudang, produk)');
    });

    it('menggabungkan parameter level-path dan membiarkan level-operasi menimpanya', () => {
        const spec = specFixture();
        spec.paths['/products'].parameters = [
            { name: 'per_page', in: 'query', schema: { type: 'string' } },
            { name: 'X-Trace', in: 'header', schema: { type: 'string' } },
        ];

        const [list] = contract.parseOpenApiContract(spec).endpoints;

        assert.deepEqual(
            list.parameters.map((parameter) => [parameter.in, parameter.name, parameter.type]),
            [
                ['query', 'per_page', 'integer | null'],
                ['header', 'X-Trace', 'string'],
                ['query', 'search', 'string | null'],
            ],
        );
    });

    it('menoleransi dokumen tanpa paths, server, atau info', () => {
        const parsed = contract.parseOpenApiContract({ openapi: '3.1.0' });

        assert.deepEqual(parsed.endpoints, []);
        assert.equal(parsed.title, '');
        assert.equal(parsed.serverUrl, '');
        assert.equal(parsed.version, '3.1.0');
    });
});

describe('filterOpenApiEndpoints', () => {
    const endpoints = () => contract.parseOpenApiContract(specFixture()).endpoints;

    it('mengembalikan semua endpoint untuk kata kunci kosong', () => {
        assert.equal(contract.filterOpenApiEndpoints(endpoints(), '').length, 3);
        assert.equal(contract.filterOpenApiEndpoints(endpoints(), '   ').length, 3);
    });

    it('menyaring berdasarkan path tanpa membedakan huruf besar kecil', () => {
        const result = contract.filterOpenApiEndpoints(endpoints(), 'STOCK-on');

        assert.deepEqual(
            result.map((endpoint) => endpoint.path),
            ['/stock-on-hand'],
        );
    });

    it('menyaring berdasarkan ringkasan atau deskripsi', () => {
        const result = contract.filterOpenApiEndpoints(endpoints(), 'saldo terakhir');

        assert.deepEqual(
            result.map((endpoint) => endpoint.path),
            ['/stock-on-hand'],
        );
    });

    it('menyaring berdasarkan nama field respons dan nama parameter', () => {
        assert.deepEqual(
            contract
                .filterOpenApiEndpoints(endpoints(), 'category_name')
                .map((endpoint) => endpoint.path),
            ['/products', '/products/{code}'],
        );
        assert.deepEqual(
            contract
                .filterOpenApiEndpoints(endpoints(), 'balance_after')
                .map((endpoint) => endpoint.path),
            ['/stock-on-hand'],
        );
        assert.deepEqual(
            contract
                .filterOpenApiEndpoints(endpoints(), 'search')
                .map((endpoint) => endpoint.path),
            ['/products'],
        );
    });

    it('mengembalikan daftar kosong bila tidak ada yang cocok', () => {
        assert.deepEqual(
            contract.filterOpenApiEndpoints(endpoints(), 'tidak-ada-endpoint-ini'),
            [],
        );
    });
});

describe('buildCurlAuthExample dan resolveAbsoluteUrl', () => {
    it('membuat contoh curl dengan header Bearer berisi placeholder kunci', () => {
        const example = contract.buildCurlAuthExample(
            'https://erp.perusahaan.contoh/api/external/v1/',
            '/products',
        );

        assert.equal(
            example,
            [
                'curl -H "Authorization: Bearer <api_key>" \\',
                '     -H "Accept: application/json" \\',
                '     "https://erp.perusahaan.contoh/api/external/v1/products"',
            ].join('\n'),
        );
        assert.ok(!example.includes('erp_live_'));
    });

    it('menormalkan path tanpa slash awal', () => {
        assert.ok(
            contract
                .buildCurlAuthExample('https://erp.perusahaan.contoh', 'stock-on-hand')
                .endsWith('"https://erp.perusahaan.contoh/stock-on-hand"'),
        );
    });

    it('mengubah URL relatif menjadi absolut terhadap origin dan mempertahankan URL absolut', () => {
        assert.equal(
            contract.resolveAbsoluteUrl('/api/external/v1', 'https://erp.perusahaan.contoh'),
            'https://erp.perusahaan.contoh/api/external/v1',
        );
        assert.equal(
            contract.resolveAbsoluteUrl(
                'https://integrasi.perusahaan.contoh/api/external/v1/',
                'https://erp.perusahaan.contoh',
            ),
            'https://integrasi.perusahaan.contoh/api/external/v1',
        );
    });
});
