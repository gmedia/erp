const CRC_TABLE = Array.from({ length: 256 }, (_, n) => {
    let c = n;
    for (let k = 0; k < 8; k++) {
        c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    }
    return c >>> 0;
});

function crc32(data: Buffer): number {
    let crc = 0xffffffff;
    for (const byte of data) {
        crc = CRC_TABLE[(crc ^ byte) & 0xff] ^ (crc >>> 8);
    }
    return (crc ^ 0xffffffff) >>> 0;
}

export function buildMinimalApk(): Buffer {
    const entries = [
        {
            name: 'AndroidManifest.xml',
            data: Buffer.from('<manifest package="com.example.app" />'),
        },
        { name: 'classes.dex', data: Buffer.from('dex\n035\0') },
        { name: 'META-INF/CERT.RSA', data: Buffer.from('test-signature') },
    ];

    const locals: Buffer[] = [];
    const centrals: Buffer[] = [];
    let offset = 0;

    for (const { name, data } of entries) {
        const nameBuf = Buffer.from(name);
        const crc = crc32(data);

        const local = Buffer.alloc(30);
        local.writeUInt32LE(0x04034b50, 0);
        local.writeUInt16LE(20, 4);
        local.writeUInt32LE(crc, 14);
        local.writeUInt32LE(data.length, 18);
        local.writeUInt32LE(data.length, 22);
        local.writeUInt16LE(nameBuf.length, 26);
        locals.push(local, nameBuf, data);

        const central = Buffer.alloc(46);
        central.writeUInt32LE(0x02014b50, 0);
        central.writeUInt16LE(20, 4);
        central.writeUInt16LE(20, 6);
        central.writeUInt32LE(crc, 16);
        central.writeUInt32LE(data.length, 20);
        central.writeUInt32LE(data.length, 24);
        central.writeUInt16LE(nameBuf.length, 28);
        central.writeUInt32LE(offset, 42);
        centrals.push(central, nameBuf);

        offset += local.length + nameBuf.length + data.length;
    }

    const centralDirectory = Buffer.concat(centrals);
    const eocd = Buffer.alloc(22);
    eocd.writeUInt32LE(0x06054b50, 0);
    eocd.writeUInt16LE(entries.length, 8);
    eocd.writeUInt16LE(entries.length, 10);
    eocd.writeUInt32LE(centralDirectory.length, 12);
    eocd.writeUInt32LE(offset, 16);

    return Buffer.concat([...locals, centralDirectory, eocd]);
}

const CHUNK_SIZE = 1024 * 1024;

export async function uploadApkChunked(
    apiUrl: string,
    token: string,
    apk: Buffer,
    fileName = 'e2e-android.apk',
): Promise<string> {
    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };

    const init = await fetch(`${apiUrl}/api/uploads`, {
        method: 'POST',
        headers: { ...headers, 'Content-Type': 'application/json' },
        body: JSON.stringify({
            purpose: 'mobile_app_release_apk',
            file_name: fileName,
            file_size: apk.length,
        }),
    });

    if (init.status !== 201) {
        throw new Error(
            `init unggah APK gagal (${init.status}): ${await init.text()}`,
        );
    }

    const { data } = (await init.json()) as {
        data: { upload_id: string; total_chunks: number };
    };
    const { upload_id: uploadId, total_chunks: totalChunks } = data;

    if (!uploadId) {
        throw new Error('init unggah APK tidak mengembalikan upload_id');
    }

    for (let index = 0; index < totalChunks; index++) {
        const slice = apk.subarray(
            index * CHUNK_SIZE,
            (index + 1) * CHUNK_SIZE,
        );
        const form = new FormData();
        form.set(
            'chunk',
            new Blob([slice], { type: 'application/octet-stream' }),
            `${index}.part`,
        );

        const chunk = await fetch(
            `${apiUrl}/api/uploads/${uploadId}/chunks/${index}`,
            { method: 'PUT', headers, body: form },
        );

        if (!chunk.ok) {
            throw new Error(
                `potongan ${index} gagal (${chunk.status}): ${await chunk.text()}`,
            );
        }
    }

    const complete = await fetch(`${apiUrl}/api/uploads/${uploadId}/complete`, {
        method: 'POST',
        headers,
    });

    if (!complete.ok) {
        throw new Error(
            `complete unggah APK gagal (${complete.status}): ${await complete.text()}`,
        );
    }

    return uploadId;
}
