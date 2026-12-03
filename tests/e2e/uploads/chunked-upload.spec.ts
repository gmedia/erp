import { expect, test } from '@playwright/test';
import { login } from '../helpers';

/**
 * Kontrak chunk upload (#813) dari sisi klien nyata: login di browser, ambil
 * token Bearer dari localStorage, lalu init -> chunk -> complete lewat API.
 * Tidak memakai halaman produk (belum ada komponen unggah yang dipasang di
 * halaman); setiap test membuat berkasnya sendiri dan tidak bergantung urutan.
 */

async function readBearerToken(
    page: import('@playwright/test').Page,
): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'token Bearer harus ada setelah login').toBeTruthy();

    return token as string;
}

test.describe('chunk upload generik (#813)', () => {
    test('alur init -> chunk -> complete menghasilkan token siap pakai', async ({
        page,
    }) => {
        await login(page);
        const token = await readBearerToken(page);
        const headers = {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        };

        const content = 'Catatan unggahan uji chunk upload e2e.';
        const bytes = Buffer.from(content, 'utf-8');

        const init = await page.request.post('/api/uploads', {
            headers,
            data: {
                purpose: 'test',
                file_name: 'catatan-e2e.txt',
                file_size: bytes.length,
            },
        });
        expect(init.status()).toBe(201);
        const created = (await init.json()).data as {
            upload_id: string;
            total_chunks: number;
        };
        expect(created.total_chunks).toBe(1);

        const chunk = await page.request.put(
            `/api/uploads/${created.upload_id}/chunks/0`,
            {
                headers,
                multipart: {
                    chunk: {
                        name: 'catatan-e2e.txt',
                        mimeType: 'text/plain',
                        buffer: bytes,
                    },
                },
            },
        );
        expect(chunk.status()).toBe(200);

        const complete = await page.request.post(
            `/api/uploads/${created.upload_id}/complete`,
            { headers },
        );
        expect(complete.status()).toBe(200);
        const completed = (await complete.json()).data as {
            status: string;
            mime_type: string;
        };
        expect(completed.mime_type).toBe('text/plain');
    });

    test('purpose tidak dikenal ditolak saat inisialisasi', async ({
        page,
    }) => {
        await login(page);
        const token = await readBearerToken(page);

        const response = await page.request.post('/api/uploads', {
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
            },
            data: {
                purpose: 'tidak-terdaftar',
                file_name: 'a.txt',
                file_size: 5,
            },
        });

        expect(response.status()).toBe(422);
        const body = (await response.json()) as {
            errors: Record<string, string[]>;
        };
        expect(body.errors).toHaveProperty('purpose');
    });

    test('ukuran berkas melebihi maksimum purpose ditolak', async ({
        page,
    }) => {
        await login(page);
        const token = await readBearerToken(page);

        const response = await page.request.post('/api/uploads', {
            headers: {
                Authorization: `Bearer ${token}`,
                Accept: 'application/json',
            },
            data: {
                purpose: 'test',
                file_name: 'besar.txt',
                file_size: 1024 * 1024 * 1024,
            },
        });

        expect(response.status()).toBe(422);
    });
});
