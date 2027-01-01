# External API v1 Integrator Pack

Integration guide for third-party systems that read and write ERP data through
`/api/external/v1/*`. The machine-readable contract is
[`docs/openapi-external-v1.yaml`](./openapi-external-v1.yaml) (OpenAPI 3.1.0).

All examples use neutral placeholders: base URL `https://erp.example.com` and API
key `erp_live_replace_me`.

## Authentication

Create a scoped API key in the admin UI (`/admin/api-keys`, permission `api_key`).
The plaintext key is shown once and stored only as a SHA-256 hash.

```http
Authorization: Bearer erp_live_<8 hex>_<64 hex>
```

The same key can be sent in the `X-API-Key` header:

```http
X-API-Key: erp_live_<8 hex>_<64 hex>
```

Key controls:

- **Company scope**: every request is limited to the key's company. Sending
  `X-Company-Id`, `company_id`, or query parameters never widens the scope.
- **Optional branch scope**: a branch-bound key only sees and writes records of
  that branch (plus shared catalogue products with no branch).
- **IP allowlist**: optional `allowed_ips` IPv4/IPv6/CIDR entries. Requests from
  other addresses receive `403 api_key.ip_not_allowed`.
- **Expiry and revocation**: expired or revoked keys receive `401`
  (`api_key.expired`, `api_key.revoked`). Rotate keys to invalidate the old
  secret immediately.
- **Rate limit**: per-key `rate_limit_per_minute` (default 60, maximum 600).

## Scopes

Scopes are explicit; wildcard `*` is rejected. Existing keys stay read-only unless
a write scope is granted.

| Scope | Access |
| --- | --- |
| `products:read` | `GET /products`, `GET /products/{code}` |
| `sales_orders:read` | `GET /sales-orders`, `GET /sales-orders/{ulid}` |
| `customer_invoices:read` | `GET /customer-invoices`, `GET /customer-invoices/{invoiceNumber}` |
| `stock:read` | `GET /stock-on-hand` |
| `subscriptions:read` | `GET /subscriptions`, `GET /subscriptions/{ulid}` |
| `manufacturing:read` | `GET /production-orders`, `GET /production-orders/{ulid}` |
| `projects:read` | `GET /projects`, `GET /projects/{ulid}` |
| `products:write` | `POST /products`, `PATCH /products/{code}` (opt-in) |
| `sales_orders:write` | `POST /sales-orders` (opt-in, draft only) |

A missing scope returns `403 api_key.insufficient_scope`. Read and write scopes
are independent: `products:write` alone does not grant `products:read`.

## Response envelope and field allowlist

List endpoints return `{ "data": [...], "meta": { ... } }`; detail and write
endpoints return `{ "data": { ... } }`. Responses only include allowlisted
non-PII fields configured per API key (`allowed_fields`); internal ids, contacts,
tax identifiers, notes, and bank data are never returned.

## Rate limits

Every authenticated response includes:

```http
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 59
```

When the limit is exceeded the API answers `429` with `Retry-After` seconds and
`error_code: api_key.rate_limited`. Wait at least `Retry-After` before retrying.

## Idempotency contract

Write endpoints reuse the `idempotency_keys` store and enforce idempotency per
`(api_key, company, method, path)` plus the `Idempotency-Key` value. The same key
string from a different API key, company, method, or path is isolated.

| Rule | Behaviour |
| --- | --- |
| `POST /products`, `POST /sales-orders` without `Idempotency-Key` | `422 idempotency.key_required` |
| Empty, control-character, or longer than 128 characters | `422 idempotency.key_invalid` |
| First successful request (2xx) | Response is stored; header `Idempotent-Replayed: false` |
| Replay with same key and same canonical payload | Stored status code and body returned; `Idempotent-Replayed: true`; no duplicate record |
| Replay with same key and different payload | `409 idempotency.key_reused` |
| Same key while first request is still processing | `409 idempotency.in_progress` with `Retry-After` |
| Non-2xx response (validation/forbidden/not found) | Claim is released so the client may retry with the same key |

`PATCH /products/{code}` accepts `Idempotency-Key` optionally: without the header
it behaves as a normal update; with the header the replay/conflict rules above
apply.

The payload hash is computed from the JSON body with object keys sorted
recursively, so field order does not change the hash. Reusing a key with a
different body, including a changed `company_id`, returns `409`.

## Retry strategy

Use exponential backoff with jitter for transient failures, and reuse the same
`Idempotency-Key` for every retry of the same logical operation:

1. Retry on network errors, `429`, `500`, `502`, `503`, and `504`.
2. Start at ~500 ms; double the delay up to 30 seconds; add random jitter
   (e.g. 0-250 ms) to avoid synchronized retries.
3. For `429`, respect `Retry-After` if it is longer than the calculated delay.
4. Do not automatically retry other `4xx` responses. A `409 idempotency.in_progress`
   may be retried after `Retry-After` with the same key.
5. After a successful replay (`Idempotent-Replayed: true`), treat the stored
   response as the result of the original request.

## Security and anti-oracle notes

- **Strict tenant scoping**: every query and write is forced to the API key's
  company (and branch when bound). Request bodies cannot widen it.
- **Foreign references**: referencing a category, unit, customer, product, or
  branch owned by another company returns `403 company.scope_forbidden`.
  A branch-bound key writing to another branch returns
  `403 external_api.branch_forbidden`.
- **Path lookups**: `PATCH /products/{code}` for a product outside the key's
  company (or outside its branch) returns `404` without revealing whether the
  code exists elsewhere.
- **Missing references**: a customer or product code/ULID that does not exist
  returns `404 external_api.reference_not_found`.
- **No PII**: responses are filtered through the resource allowlist; never log
  API keys or full response bodies containing business data.
- **Draft-only sales orders**: `POST /sales-orders` creates status `draft` only.
  It never confirms the order, posts journals, or moves stock. Confirmation and
  fulfilment remain back-office actions.

## Endpoint examples

### Create a product

```bash
curl -X POST "https://erp.example.com/api/external/v1/products" \
  -H "Authorization: Bearer erp_live_replace_me" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 01J2X3Y4Z5A6B7C8D9E0F1G2H3" \
  -d '{
    "code": "SKU-0001",
    "name": "Example Widget",
    "description": "Created through the external API.",
    "type": "finished_good",
    "category_code": "CAT-0001",
    "unit_code": "PCS",
    "cost": "10000.00",
    "selling_price": "12500.00",
    "billing_model": "one_time",
    "status": "active"
  }'
```

Response (`201 Created`):

```json
{
  "data": {
    "code": "SKU-0001",
    "name": "Example Widget",
    "type": "finished_good",
    "category_name": "Example Category",
    "unit_name": "Pieces",
    "selling_price": "12500.00",
    "cost": "10000.00",
    "is_active": true,
    "updated_at": "2027-01-15T08:00:00+00:00"
  }
}
```

### Update safe product fields

```bash
curl -X PATCH "https://erp.example.com/api/external/v1/products/SKU-0001" \
  -H "Authorization: Bearer erp_live_replace_me" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 01J2X3Y4Z5A6B7C8D9E0F1G2H4" \
  -d '{
    "name": "Updated Widget",
    "description": "Updated description.",
    "selling_price": "15000.00",
    "is_active": false
  }'
```

Only `name`, `description`, `selling_price`, `status`/`is_active`, and
`company_id` (same company only) are accepted; identity and accounting fields
such as `code`, `cost`, `category`, `unit`, and `branch_id` are rejected.

### Create a draft sales order

```bash
curl -X POST "https://erp.example.com/api/external/v1/sales-orders" \
  -H "Authorization: Bearer erp_live_replace_me" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 01J2X3Y4Z5A6B7C8D9E0F1G2H5" \
  -d '{
    "branch_id": 1,
    "customer_code": "CUST-0001",
    "order_date": "2027-01-15",
    "expected_delivery_date": "2027-01-22",
    "items": [
      {
        "product_code": "SKU-0001",
        "quantity": "2.50",
        "unit_price": "100000.00",
        "discount_percent": "10.00"
      },
      {
        "product_code": "SKU-0002",
        "quantity": "3",
        "unit_price": "33333.33"
      }
    ]
  }'
```

Response (`201 Created`) includes `ulid`, `order_number`, `status: "draft"`,
`subtotal`, `tax_amount`, and `total_amount`. Amounts are computed with BCMath
using decimal strings (no floating point). A branch-bound API key may omit
`branch_id`; supplying a different branch returns `403 external_api.branch_forbidden`.

## Webhook verification overview

Outgoing webhooks are signed so receivers can verify authenticity. Each delivery
includes:

| Header | Content |
| --- | --- |
| `X-ERP-Event` | Event name |
| `X-ERP-Delivery-Id` | Delivery ULID; use it as an idempotency key on the receiver |
| `X-ERP-Timestamp` | Unix timestamp of the delivery |
| `X-ERP-Signature` | `t=<timestamp>,v1=<hex signature>` |

The signature is HMAC-SHA256 over `"{timestamp}.{raw JSON body}"` using the
endpoint signing secret. Compare with a constant-time function against the raw
body (before JSON parsing), reject timestamps older than 5 minutes, and accept
either `v1` value while a secret rotation grace window is active. Respond with a
2xx status quickly and process asynchronously. See the API key and webhook guide
in the admin UI for rotation and retry details.

## Error codes

Common error codes are documented in [`docs/api-error-codes.md`](./api-error-codes.md):

- `api_key.invalid` (401), `api_key.revoked` (401), `api_key.expired` (401),
  `api_key.company_inactive` (401)
- `api_key.ip_not_allowed` (403), `api_key.insufficient_scope` (403)
- `company.scope_forbidden` (403), `external_api.branch_forbidden` (403)
- `external_api.reference_not_found` (404)
- `idempotency.key_required` (422), `idempotency.key_invalid` (422)
- `idempotency.key_reused` (409), `idempotency.in_progress` (409)
- `api_key.rate_limited` (429)
