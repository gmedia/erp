# MCP Server (Read-Only HTTP JSON-RPC 2.0)

Endpoint Model Context Protocol (MCP) opsional berbasis HTTP JSON-RPC 2.0 (`POST /api/mcp`) yang memungkinkan klien AI eksternal membaca data ERP secara aman sesuai izin RBAC dan cakupan perusahaan/cabang kunci API.

---

## 1. Mengaktifkan Server MCP (Opt-In)

Secara bawaan, `MCP_ENABLED` bernilai `false` (`config/mcp.php`). Selama nonaktif, seluruh permintaan ke `POST /api/mcp` dijawab **HTTP `404 Not Found`** tanpa menjalankan autentikasi atau membocorkan keberadaan endpoint.

Tambahkan variabel berikut pada konfigurasi lingkungan untuk mengaktifkannya:

```env
MCP_ENABLED=true
# Opsional: batas maksimum ukuran payload JSON hasil tool (byte, default 65536, min 1024)
MCP_MAX_RESULT_BYTES=65536
# Opsional: samarkan nama orang (P1, P2, ...) di hasil tool (default true)
MCP_PSEUDONYMIZE_PEOPLE=true
```

---

## 2. Membuat Scoped API Key (`mcp:read`)

1. Masuk sebagai operator yang memiliki izin `api_key.create` ke **Admin → Kunci API** (`/admin/api-keys`) atau panggil `POST /api/api-keys`.
2. Pilih **Perusahaan** (dan **Cabang** opsional bila kunci ingin dikunci ke satu cabang).
3. Centang scope **`mcp:read`**.
4. Konfigurasikan pembatasan tambahan yang disarankan:
   - **Allowed IP / CIDR** untuk membatasi sumber klien MCP.
   - **Rate limit** per menit (diterapkan per kunci di middleware `api.key:mcp:read`).
   - **Tanggal kedaluwarsa** bila integrasi bersifat sementara.
5. Simpan token `erp_live_...` yang ditampilkan satu kali dan kirim lewat header `Authorization: Bearer erp_live_...` atau `X-API-Key: erp_live_...`.

---

## 3. Batasan Keamanan & Jaminan Read-Only

- **Read-only ketat:** Hanya 22 tool baca dari katalog F1 (`config('mcp.allowed_tools')`) yang diizinkan. Seluruh tool tulis/draft (`draft_*`) dan tool tak dikenal ditolak mutlak oleh server (`-32602`).
- **Otorisasi RBAC pemilik kunci:** Daftar tool di `tools/list` dan eksekusi di `tools/call` selalu melewati `ToolRegistry` dengan izin karyawan pemilik kunci (`api_keys.created_by`). Pemilik yang dihapus atau berstatus employment nonaktif ditolak (`403`).
- **Isolasi perusahaan & cabang:**
  - Perusahaan aktif selalu diambil dari `api_keys.company_id`; argumen `company_id` ditolak (`-32602`).
  - Bila `api_keys.branch_id` diisi, seluruh tool cabang dikunci ke cabang tersebut dan permintaan ke cabang lain atau tool konsolidasi lintas perusahaan ditolak (`isError: true`).
  - Semua query model/database melewati `CompanyQueryScope` dan `BranchScopeResolver` mode strict.
- **Sanitasi PII & batas payload:** Nama orang pada kunci payload standar (`partner_name`, `customer_name`, `supplier_name`, `requester_name`, `driver_name`, `employee_name`, serta nama pemilik kunci) disamarkan lewat `PersonPseudonymizer` saat `MCP_PSEUDONYMIZE_PEOPLE=true`. Hasil JSON yang melebihi `MCP_MAX_RESULT_BYTES` dipotong secara aman agar tetap menjadi JSON yang valid.
- **Audit teredaksi:** Permintaan dicatat di `api_key_usage_logs` dan log terstruktur `mcp.rpc` hanya dengan `api_key_id`, `api_key_prefix`, `company_id`, `branch_id`, `method`, `tool`, argumen teredaksi (`ToolInvocationResult::redactArgumentsForLog()`), status, jumlah baris, dan durasi — tanpa plaintext kunci, hash kunci, PII mentah, atau stack trace.
- **OpenAPI `/api/external/v1` tidak terpengaruh:** Route berada di `POST /api/mcp` sehingga kontrak OpenAPI `/api/external/v1` tetap bersih.

---

## 4. Metode JSON-RPC 2.0 yang Didukung

### `initialize`

```bash
curl -sS -X POST https://erp.example.com/api/mcp \
  -H "Authorization: Bearer erp_live_01234567_..." \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc": "2.0",
    "id": 1,
    "method": "initialize",
    "params": {
      "protocolVersion": "2025-03-26",
      "capabilities": {},
      "clientInfo": { "name": "example-client", "version": "1.0.0" }
    }
  }'
```

Respons:

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "result": {
    "protocolVersion": "2025-03-26",
    "capabilities": {
      "tools": {
        "listChanged": false
      }
    },
    "serverInfo": {
      "name": "erp-mcp",
      "version": "1.0.0"
    }
  }
}
```

### `notifications/initialized` & `ping`

- `notifications/initialized` (tanpa `id`) mengembalikan **HTTP `202 Accepted`** dengan body kosong.
- `ping` mengembalikan `{"jsonrpc":"2.0","id":2,"result":{}}`.

### `tools/list`

```bash
curl -sS -X POST https://erp.example.com/api/mcp \
  -H "Authorization: Bearer erp_live_01234567_..." \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
```

Mengembalikan daftar tool baca yang boleh dipakai oleh pemilik API key (`name`, `description`, `inputSchema`).

### `tools/call`

```bash
curl -sS -X POST https://erp.example.com/api/mcp \
  -H "Authorization: Bearer erp_live_01234567_..." \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc": "2.0",
    "id": 4,
    "method": "tools/call",
    "params": {
      "name": "stock_on_hand",
      "arguments": {
        "limit": 10
      }
    }
  }'
```

Respons sukses:

```json
{
  "jsonrpc": "2.0",
  "id": 4,
  "result": {
    "content": [
      {
        "type": "text",
        "text": "{\"ok\":true,\"row_count\":2,\"data\":{\"rows\":[...],\"summary\":{\"total_items\":2,\"total_quantity\":\"15.0000\"}}}"
      }
    ],
    "isError": false
  }
}
```
