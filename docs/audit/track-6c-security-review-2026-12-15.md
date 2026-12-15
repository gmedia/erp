# Track 6C Security and Quality Review — CRM Omnichannel, Field Sales GPS, Marketplace

| Field | Value |
|---|---|
| Issue | [#1485](https://github.com/gmedia/erp/issues/1485) |
| Scope | Merged Track 6C code: CRM omnichannel (PRs #1464, #1465, #1466, #1468), Field Sales GPS (PRs #1467, #1469, #1473, #1475), Marketplace (PRs #1472, #1474, #1478, #1479) |
| Base commit | `8a320d3f43b014ec7f595529f36d392b1ca55ef7` (`origin/main`) |
| Date | 2026-12-15 |
| Branch | `docs/issue-1485-track-6c-audit` |
| Method | Manual source review of models, services, adapters, actions, controllers, requests, resources, routes, config, migrations, frontend dialogs/hooks, and feature tests; `composer audit --format=json`; `npm audit --json`; SonarCloud Web API reference |

## Summary Verdict

**Verdict: NOT CLEAN — security hardening required before relying on Track 6C for untrusted tenants or privileged CRM agents.**

The main risks are: an arbitrary local-file attachment path in omnichannel email replies (Critical); fail-open webhook verification for WhatsApp and Email channels plus a WhatsApp signature bypass via query parameters (High); a per-channel WhatsApp `base_url` override that can exfiltrate the stored access token (High); and an unscoped Field Sales `sales_user_id` that enables cross-tenant attribution, user-name disclosure, and active-visit denial of service (High). Cross-tenant scoping on protected CRUD routes, credentials write-only/encryption, webhook rejection paths, rate limiting, and eager loading are otherwise generally solid and covered by tests.

### Finding Counts

| Severity | Count |
|---|---:|
| Critical | 1 |
| High | 4 |
| Medium | 2 |
| Low | 6 |
| Info | 1 |
| **Total** | **14** |

## Critical / High Findings

### C-01 — Critical — Arbitrary local file read/exfiltration via omnichannel email attachments

- **Area:** CRM omnichannel (outbound email reply)
- **Location:** `app/Http/Requests/Crm/SendOmnichannelMessageRequest.php:19-20`, `app/Http/Controllers/Crm/OmnichannelConversationController.php:133-140`, `app/Actions/Omnichannel/SendOmnichannelMessageAction.php:42,57`, `app/Services/Omnichannel/Adapters/EmailChannelAdapter.php:154-160`, `app/Mail/OmnichannelOutboundMail.php:56-65`
- **Finding:** `SendOmnichannelMessageRequest` accepts arbitrary `attachments` arrays (`attachments.* => array`). For Email channels, those arrays are passed to `OmnichannelOutboundMail`, which takes `$attachment['path']` or `$attachment['file']` and calls `Attachment::fromPath($path)` whenever `is_file($path)` is true. Any authenticated user with `omnichannel_inbox.create` can therefore attach arbitrary readable server files (application configuration/secret files, private storage files, etc.) to an outbound email sent to a conversation contact. This also bypasses the chunk-upload rule (#9). The existing test `tests/Feature/Crm/OmnichannelOutboundMailTest.php:37-64` confirms that an arbitrary existing local path is accepted.
- **Recommendation:** Reject client-supplied `path`/`file` keys; whitelist attachment shape per adapter; require chunk-upload tokens validated with `UploadTokenRule` (purpose `field_sales_visit_photo`-style dedicated purpose) and promote only from an allowlisted private disk via `PromoteChunkedUploadAction`; resolve files only inside the allowed disk/prefix; add a regression test posting a local server path and expecting 422.
- **Status:** Open

### H-01 — High — WhatsApp webhook fail-open and signature bypass via `hub.mode`/`hub.verify_token`

- **Area:** CRM omnichannel (webhook authentication)
- **Location:** `app/Services/Omnichannel/Adapters/WhatsAppCloudAdapter.php:44-81`, `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`, `resources/js/components/omnichannel/ChannelFormDialog.tsx:29-48,100-105`
- **Finding:** `WhatsAppCloudAdapter::verifyWebhook()` returns `true` at line 81 when `app_secret` is not configured and no query token is present. The UI form does not collect `app_secret` at all (it only submits `verify_token` in `credentials`), and the API accepts empty/partial credentials/config, so WhatsApp channels created through the UI accept unauthenticated `POST` webhooks. In addition, the `hub.mode === 'subscribe'` branch at lines 47-58 returns `true` for a matching `hub.verify_token` before checking `X-Hub-Signature-256`, even when `app_secret` is configured; the token-only fallback at lines 74-79 also authenticates without HMAC. Existing test `tests/Feature/Crm/OmnichannelAdaptersTest.php:287-305` codifies `verifyWebhook(plain POST) === true`.
- **Impact:** Anyone who knows the channel ULID (exposed by channel API/UI) can inject inbound messages and create conversations/leads; an attacker with the verify token can bypass the signature check on POST.
- **Recommendation:** For `POST`, require a configured `app_secret` and a valid `X-Hub-Signature-256` HMAC; fail closed (`return false`) when the secret is missing. Restrict `hub.mode`/`hub.challenge` handling to `GET` only. Add an `app_secret` field to the channel UI/validation and tests for missing secret, POST with `hub.mode` query, and invalid signature.
- **Status:** Open

### H-02 — High — Email webhook accepts unauthenticated requests when no secret/token is configured

- **Area:** CRM omnichannel (webhook authentication)
- **Location:** `app/Services/Omnichannel/Adapters/EmailChannelAdapter.php:36-66`, `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`, `resources/js/components/omnichannel/ChannelFormDialog.tsx:41,67,110`
- **Finding:** `EmailChannelAdapter::verifyWebhook()` returns `true` at line 65 when neither `webhook_secret` nor `verify_token` is configured. Channel create/update allows empty `credentials`/`config`, and the UI leaves `webhook_secret` optional (empty string is not sent). Such an Email channel accepts unauthenticated `POST` webhooks, enabling message/lead injection and unread-count manipulation. Existing test `tests/Feature/Crm/OmnichannelAdaptersTest.php:622-630` asserts that an open channel returns `true`. When only `verify_token` is configured, the token is accepted from query string/header for POST (lines 54-62), which is weaker than body HMAC.
- **Recommendation:** Fail closed when neither secret nor token is configured; require `webhook_secret` (minimum length/entropy) or `verify_token` for active channels in validation/activation; prefer HMAC over query token for POST; add tests.
- **Status:** Open

### H-03 — High — Per-channel WhatsApp `base_url` override can exfiltrate the stored access token (SSRF)

- **Area:** CRM omnichannel (credential handling / outbound HTTP)
- **Location:** `app/Services/Omnichannel/Adapters/WhatsAppCloudAdapter.php:155-163,173-178,232-244`, `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`, `app/Http/Controllers/Crm/OmnichannelChannelController.php:118-142`
- **Finding:** `WhatsAppCloudAdapter` reads `base_url` from the channel `credentials`/`config` array (both writable through channel create/update). `sendMessage()` and `testConnection()` build the target URL from that value and send `Authorization: Bearer <access_token>`. A user with `omnichannel_inbox.edit` can update `config.base_url` to an attacker-controlled host and invoke `POST /api/omnichannel/channels/{ulid}/test-connection` to exfiltrate the stored access token; the same URL is used for outbound messages (also an SSRF primitive). Existing anti-exfiltration patterns elsewhere (`app/Services/Assistant/AssistantConnectionTester.php:143-149`, `app/Services/PaymentGateway/Drivers/XenditPaymentGatewayDriver.php:235-254`) are not applied here.
- **Recommendation:** Disallow per-channel `base_url` overrides (use only the configured official base URL), or validate against an allowlist of scheme/host/port and reject userinfo; never send a stored token to a host different from the configured trusted host; add tests.
- **Status:** Open

### H-04 — High — Field Sales `sales_user_id` is not scoped to company/branch (cross-tenant attribution, name leak, active-visit DoS)

- **Area:** Field Sales GPS (check-in authorization / tenancy)
- **Location:** `app/Http/Requests/FieldSales/StoreFieldSalesVisitRequest.php:25`, `app/Http/Controllers/FieldSales/FieldSalesVisitController.php:88`, `app/Actions/FieldSales/CheckInFieldSalesVisitAction.php:41-47,97-100`, `app/Http/Resources/FieldSales/FieldSalesVisitResource.php:39-40`
- **Finding:** `sales_user_id` is validated only with `exists:users,id`; `CheckInFieldSalesVisitAction` checks only that the user exists, then creates a visit in the branch/company from the request payload. The active-visit uniqueness check (`where('sales_user_id', $salesUserId)->where('status', 'checked_in')`) is global. A user with `field_sales_visit.create` in company A can check in a visit attributed to a user in company B; the response exposes the foreign user's name via `salesUser`, and the victim in company B is then blocked from checking in by an active visit they cannot see or close (cross-tenant DoS). Same-company other-branch targeting is also possible.
- **Recommendation:** Validate that the target sales user belongs to the same company and branch as the target visit (and is the actor unless an explicit manage permission is present); scope active-visit checks by company/branch or target employment; avoid returning foreign user names; add cross-tenant and cross-branch tests.
- **Status:** Open

## Full Findings Table

| Area | Severity | Location (file:line) | Finding | Recommendation | Status |
|---|---|---|---|---|---|
| C-01 CRM omnichannel — outbound email attachments | Critical | `app/Http/Requests/Crm/SendOmnichannelMessageRequest.php:19-20`; `app/Http/Controllers/Crm/OmnichannelConversationController.php:133-140`; `app/Actions/Omnichannel/SendOmnichannelMessageAction.php:42,57`; `app/Services/Omnichannel/Adapters/EmailChannelAdapter.php:154-160`; `app/Mail/OmnichannelOutboundMail.php:56-65` | Client-supplied attachment arrays can specify local `path`/`file`; `OmnichannelOutboundMail` attaches any existing server file (`is_file`), allowing local file read/exfiltration via outbound email and bypassing chunk-upload validation. | Reject raw paths; accept only validated chunk-upload tokens on an allowlisted private disk; whitelist attachment shape; add regression test. | Open |
| H-01 CRM omnichannel — WhatsApp webhook auth | High | `app/Services/Omnichannel/Adapters/WhatsAppCloudAdapter.php:44-81`; `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`; `resources/js/components/omnichannel/ChannelFormDialog.tsx:29-48,100-105` | Fail-open when `app_secret` missing (returns true at line 81); UI never collects `app_secret`; `hub.mode`+`verify_token` query branch returns true before signature check even when `app_secret` is set; token fallback also bypasses HMAC. | Require `app_secret` and HMAC for POST; restrict hub.mode/challenge to GET; fail closed; add `app_secret` UI/validation; tests. | Open |
| H-02 CRM omnichannel — Email webhook auth | High | `app/Services/Omnichannel/Adapters/EmailChannelAdapter.php:36-66`; `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`; `resources/js/components/omnichannel/ChannelFormDialog.tsx:41,67,110` | Returns true when neither `webhook_secret` nor `verify_token` is configured; create/update/UI permit empty secret, so unauthenticated POST webhooks are accepted; token query accepted for POST. | Fail closed; require secret/token for active channels; prefer HMAC for POST; tests. | Open |
| H-03 CRM omnichannel — WhatsApp `base_url` | High | `app/Services/Omnichannel/Adapters/WhatsAppCloudAdapter.php:155-163,173-178,232-244`; `app/Http/Requests/Crm/SaveOmnichannelChannelRequest.php:38-39`; `app/Http/Controllers/Crm/OmnichannelChannelController.php:118-142` | Writable per-channel `base_url` controls destination of `Http::withToken($accessToken)` requests in `sendMessage`/`testConnection`; edit user can exfiltrate stored token / SSRF. | Disallow override or strict host allowlist; validate https/no userinfo; never send token to changed host; tests. | Open |
| H-04 Field Sales GPS — `sales_user_id` scope | High | `app/Http/Requests/FieldSales/StoreFieldSalesVisitRequest.php:25`; `app/Http/Controllers/FieldSales/FieldSalesVisitController.php:88`; `app/Actions/FieldSales/CheckInFieldSalesVisitAction.php:41-47,97-100`; `app/Http/Resources/FieldSales/FieldSalesVisitResource.php:39-40` | Target user only checked by global `exists`; global active-visit check; user in company A can create visit for user in company B, leak their name, and block their check-in globally. | Scope target user to branch/company; scope active-visit check; restrict assignment; tests. | Open |
| M-01 CRM omnichannel — PII in metadata | Medium | `app/Services/Omnichannel/Adapters/EmailChannelAdapter.php:104-110`; `app/Services/Omnichannel/InboundMessageService.php:126-139`; `app/Http/Resources/Crm/OmnichannelMessageResource.php:35` | Only `body` is pseudonymized into `metadata.pseudonymized_body`; raw email metadata (`to`, `cc`, `subject`, `message_id`) is stored and returned in API metadata. | Pseudonymize/redact metadata recursively or restrict keys before storage/API; keep operational PII separate; tests. | Open |
| M-02 Field Sales GPS — visit modification authorization | Medium | `app/Actions/FieldSales/Concerns/AssertsFieldSalesVisitAccess.php:14-16,46-52`; `app/Actions/FieldSales/CancelFieldSalesVisitAction.php:38`; `app/Actions/FieldSales/UpdateFieldSalesVisitAction.php:30`; `app/Actions/FieldSales/AttachFieldSalesVisitPhotoAction.php:53` | Trait documents owner/`view_all_branches` restriction, but cancel/update/photo pass `requireOwnership=false`, letting any same-branch user with edit permission modify/cancel others' visits or add photos (`FieldSalesVisitSecurityTest.php:376-387`). | Enforce ownership or a dedicated manage permission for these actions; update tests. | Open |
| L-01 CRM omnichannel — assignee scope | Low | `app/Http/Requests/Crm/UpdateOmnichannelConversationRequest.php:22`; `app/Http/Controllers/Crm/OmnichannelConversationController.php:100-109` | `assigned_user_id` accepts any existing user, not restricted to conversation company/branch; user-existence oracle and cross-tenant assignment metadata. | Validate assignee belongs to conversation company/branch and eligible agent scope; tests. | Open |
| L-02 CRM omnichannel — config sanitizer | Low | `app/Http/Resources/Crm/OmnichannelChannelResource.php:77-85` | Sanitizer hides secret/token/password/credential keys but not `key`/`_key` (marketplace resource hides them at `MarketplaceConnectionResource.php:80-92`); arbitrary config keys like `api_key` can be returned. | Align sanitizer with marketplace; consider config key allowlist. | Open |
| L-03 Multi-module — legacy null company link checks | Low | `app/Http/Controllers/Crm/OmnichannelConversationController.php:200-207`; `app/Http/Requests/Marketplace/SaveMarketplaceProductMappingRequest.php:86-92`; `app/Services/Marketplace/MarketplaceOrderSyncService.php:434-438` | Company equality checks skip when either side has `company_id = null`, while `CompanyQueryScope` treats null as default company; legacy rows could link cross-company entities. | Normalize null company to default company in link checks; tests for legacy rows. | Open |
| L-04 Field Sales GPS — list N+1 | Low | `app/Http/Resources/FieldSales/FieldSalesVisitResource.php:95-100`; `app/Http/Resources/FieldSales/FieldSalesVisitPhotoResource.php:26-28`; `app/Models/Employee.php:110-113`; `app/Http/Controllers/FieldSales/FieldSalesVisitController.php:48-64` | Resource calls `Employee::hasPermission()` per visit; each call executes `permissions()->where(...)->exists()`; paginated list triggers one permission query per row (plus employee load). | Compute permission once per request or eager-load permissions; add query-count test. | Open |
| L-05 Marketplace — `branch_id` input | Low | `app/Http/Controllers/Marketplace/MarketplaceConnectionController.php:87-90`; `app/Http/Requests/Marketplace/SaveMarketplaceConnectionRequest.php:58-60` | `integer` rule accepts numeric strings, but store only honors `is_int`; company-wide user sending `"branch_id": "2"` silently gets null branch. | Normalize/cast like other controllers (e.g., `StrictPositiveInt`); test string numeric. | Open |
| L-06 Field Sales GPS — retention enforcement | Low | `app/Actions/FieldSales/CheckInFieldSalesVisitAction.php:71-77,123`; `config/field_sales.php:9`; `docs/user-guide-field-sales.md:124-127` | `retention_until` is recorded, but no scheduled command/job in the repo references it or prunes expired visits/photos; retention is metadata-only unless an external/manual process exists. | Add scheduled prune/anonymize command (DB + private disk photos) or document external enforcement; tests. | Open |
| I-01 Marketplace — webhook adapter delegation | Info | `app/Http/Controllers/Marketplace/MarketplaceWebhookController.php:43-57`; `config/marketplace.php:17` | Webhook verification is entirely delegated to an optional adapter; no built-in adapter is registered, and the controller does not require a non-empty `webhook_secret` before calling the adapter. Safe only if every installed adapter fails closed. | Document fail-closed adapter contract; optionally require secret for webhook acceptance or provide shared HMAC helper; contract test. | Open |

## Dependency Audit Summary

Commands run on the audit base (`origin/main` = `8a320d3f`):

- `./vendor/bin/sail composer audit --format=json` → exit code 1 (advisories found)
- `./vendor/bin/sail npm audit --json` → exit code 1 (vulnerabilities found)

### Composer (PHP)

**Totals:** 159 advisories across 26 packages — **2 critical, 52 high, 87 medium, 18 low**. No abandoned packages reported.

Critical advisories:

| Package | Installed | Severity | CVE / Advisory | Affected | Minimum fixed |
|---|---|---|---|---|---|
| `laravel/framework` | `v12.62.0` | Critical | CVE-2026-114509 / `PKSA-b41t-wbzk-9q51` — Token-based API guard Auth Bypass | `<12.68.0` (also `<10.50.4`, `<11.56.1`, `<13.27.0`) | `>=12.68.0`; **`>=12.77.0`** clears all current framework advisories |
| `spomky-labs/pki-framework` | `1.4.2` | Critical | `PKSA-1syt-87gb-gmwr` — Name constraints are never enforced during certification path validation | `<1.6.2` | `>=1.6.4` |

Package-level summary (C/H/M/L counts; critical/high identifiers; minimum fixed version for the installed major; some fixes require a coordinated patch release):

| Package | Installed | C/H/M/L | Notable advisories (CVE / advisory ID) | Minimum fixed (installed major) |
|---|---|---|---|---|
| `guzzlehttp/guzzle` | `7.12.3` | 0/1/7/3 | CVE-2026-69246 | 7.17.4 |
| `guzzlehttp/psr7` | `2.12.3` | 0/0/1/0 | — | 2.13.4 |
| `laminas/laminas-diactoros` | `3.8.0` | 0/0/1/0 | — | 3.9.1 |
| `laravel/boost` | `v2.4.10` | 0/0/1/0 | — | 2.5.5 |
| `laravel/framework` | `v12.62.0` | 1/2/28/4 | CVE-2026-114509 (critical), CVE-2026-142610, CVE-2026-142612 | 12.77.0 |
| `laravel/mcp` | `v0.8.1` | 0/0/2/1 | — | 1.2.1 |
| `laravel/octane` | `v2.17.5` | 0/1/3/0 | `PKSA-9t7s-66fc-69pq` | 2.27.0 |
| `laravel/pint` | `v1.29.3` | 0/0/1/0 | — | 1.30.7 |
| `league/commonmark` | `2.8.2` | 0/9/5/1 | CVE-2026-86428, CVE-2026-71488, plus 7 high (`PKSA-*`) | 2.10.9 |
| `league/flysystem` | `3.35.1` | 0/0/0/1 | CVE-2026-102601 | 3.35.3 |
| `maatwebsite/excel` | `3.1.69` | 0/1/0/0 | CVE-2026-84374 | 3.1.70 |
| `nesbot/carbon` | `3.13.0` | 0/0/2/0 | — | 3.15.2 |
| `phpoffice/phpspreadsheet` | `1.30.5` | 0/6/1/0 | CVE-2026-108359, CVE-2026-108358, CVE-2026-59931, CVE-2026-59932, CVE-2026-59933, CVE-2026-40863 | 1.30.7 |
| `phpseclib/phpseclib` | `4.0.3` | 0/2/1/0 | `PKSA-pk8b-hbrx-nn4d`, `PKSA-5x6q-bzm1-kg3t` | 4.0.4 |
| `spomky-labs/cbor-php` | `3.2.3` | 0/2/2/0 | `PKSA-jy43-r7wq-rrvj`, `PKSA-cqwb-x2mv-br99` | 3.3.5 |
| `spomky-labs/pki-framework` | `1.4.2` | 1/19/14/4 | `PKSA-1syt-87gb-gmwr` (critical), 19 high (`PKSA-*`) | 1.6.4 |
| `symfony/filesystem` | `v8.1.0` | 0/1/0/0 | CVE-2026-135803 | 8.1.11 |
| `symfony/http-foundation` | `v7.4.13` | 0/1/4/1 | CVE-2026-108082 | 7.4.23 |
| `symfony/http-kernel` | `v7.4.13` | 0/1/0/1 | CVE-2026-133743 | 7.4.24 |
| `symfony/mailer` | `v7.4.12` | 0/0/2/0 | CVE-2026-133751, CVE-2026-133755 | 7.4.24 |
| `symfony/mime` | `v7.4.13` | 0/0/1/0 | CVE-2026-45070 | 7.4.22 |
| `symfony/routing` | `v7.4.13` | 0/0/3/0 | CVE-2026-133746, CVE-2026-133754, CVE-2026-118516 | 7.4.24 |
| `symfony/serializer` | `v8.1.0` | 0/3/2/0 | CVE-2026-133761, CVE-2026-121623, CVE-2026-118515 | 8.1.12 |
| `symfony/yaml` | `v8.1.0` | 0/2/0/0 | CVE-2026-123792, CVE-2026-109413 | 8.1.11 |
| `web-auth/cose-lib` | `4.5.2` | 0/0/3/0 | — | 4.7.2 |
| `web-auth/webauthn-lib` | `5.3.5` | 0/1/3/2 | `PKSA-ktqk-pv7f-ynkv` | 5.3.13 |

**Priority:** Upgrade `laravel/framework` (critical auth bypass), `spomky-labs/pki-framework` (critical path-validation issue), and the Symfony/Guzzle/Markdown/Spreadsheet families in a coordinated dependency update; re-run `composer audit` after updating.

### npm (JavaScript/TypeScript)

**Totals:** 41 vulnerabilities — **2 critical, 17 high, 22 moderate, 0 low/info**. npm advisory data reports GHSA identifiers; CVEs are included where the advisory data supplied them.

| Package | Severity | Direct | Installed | Vulnerable range | CVE | Advisory (GHSA) | Fixed version |
|---|---|---|---|---|---|---|---|
| `@capacitor/assets` | moderate | yes | 4.0.0 | `*` | — | `node-html-parser` | none available |
| `@tailwindcss/typography` | moderate | yes | 0.5.20 | `<=0.0.0-insiders.fda8ce5 \|\| >=0.5.5` | — | `postcss-selector-parser` | audit suggests `0.5.4` (semver-major) |
| `axios` | high | yes | 1.18.1 | `1.0.0 - 1.19.0` | — | 12 GHSA advisories (`GHSA-vh66-26gq-q6x8` etc.) | 1.20.0 |
| `blade-formatter` | moderate | yes | 1.44.4 | `1.44.0 - 1.44.4` | — | `js-beautify` | upgrade via `npm audit fix` |
| `brace-expansion` | high | no | 2.1.1 | `<=1.1.20 \|\| 2.0.0 - 2.1.6 \|\| 3.0.0 - 5.0.11` | CVE-2026-14257 | `GHSA-3jxr-9vmj-r5cp` etc. | 2.1.7 |
| `browserslist` | high | no | 4.28.4 | `<=4.28.6` | — | `GHSA-c83g-rgw3-j3cx`, `GHSA-73wf-gq98-2v4g` | 4.28.7 |
| `concurrently` | high | yes | 9.2.3 | `9.2.1 - 9.2.3 \|\| 10.0.0 - 10.0.3` | — | `shell-quote` | upgrade via `npm audit fix` |
| `cross-spawn` | critical | no | 7.0.6 | `7.0.0 - 7.1.0` | — | `GHSA-ghv9-86vm-4v8m`, `GHSA-m6qr-m48x-3xhh`, `GHSA-w3gc-668g-rf8f` | 7.1.1 |
| `exceljs` | high | yes | 4.4.0 | `>=0.3.1` | — | `archiver`; `unzipper` | audit suggests `1.7.0` (semver-major) |
| `fast-uri` | high | no | 3.1.2 | `3.0.0 - 3.1.8` | — | 11 GHSA advisories | 3.1.9 |
| `follow-redirects` | high | no | 1.16.0 | `1.16.0 - 1.16.1` | — | 3 GHSA advisories | 1.16.2 |
| `js-yaml` | high | no | 4.2.0 | `4.0.0 - 4.3.1` | CVE-2026-59870 | 3 GHSA advisories | 4.3.2 |
| `nanoid` | high | no | 3.3.15 | `<=3.3.17` | — | 2 GHSA advisories | 3.3.18 |
| `postcss` | high | no | 8.5.15 | `<=8.5.22` | — | `GHSA-fxqj-rqcc-2cmp`, `GHSA-r28c-9q8g-f849` | 8.5.23 |
| `react-router` | high | no | 7.18.0 | `6.0.0 - 7.18.4` | CVE-2026-53669, CVE-2026-40181 | 7 GHSA advisories | 7.18.5 |
| `react-router-dom` | high | yes | 7.18.0 | `7.12.0-pre.0 - 7.18.1` | — | `react-router` | upgrade via `npm audit fix` |
| `shell-quote` | critical | no | 1.8.4 | `<=1.10.0` | — | `GHSA-pqg4-j6r4-53mv` (critical), `GHSA-395f-4hp3-45gv` | 1.11.0 |
| `source-map-js` | high | no | 1.2.1 | `1.0.0 - 1.2.1` | — | `GHSA-68fv-2mgg-jv7q` | 1.2.2 |
| `tar` | high | no | 7.5.23 | `<=8.0.1` | — | 23 GHSA advisories | 8.0.2 |
| `typescript-eslint` | moderate | yes | 8.62.0 | `<=8.72.2` | — | `@typescript-eslint/*` | upgrade via `npm audit fix` |
| `unzipper` | high | no | 0.10.14 | `<=0.12.4` | — | `GHSA-2756-j7rr-9464` | 0.12.5 |
| `vite` | high | yes | 7.3.6 | `7.0.0 - 7.3.6` | — | 5 GHSA advisories | 7.3.7 |
| `zod` | high | yes | 4.4.3 | `<4.6.6` | — | `GHSA-mrhx-c7xc-m3w5` | 4.6.6 |

**Priority:** Update direct dependencies (`axios`, `vite`, `zod`, `react-router-dom`, `concurrently`) and transitive critical packages (`cross-spawn`, `shell-quote` via `concurrently`) with `npm audit fix`; review the `exceljs`/`unzipper` and `@tailwindcss/typography` findings separately because the audit only offers semver-major downgrades. Re-run `npm audit` after updating.

## Areas Verified Clean (with evidence)

- **Webhook rejection paths have no side effects on invalid signature:** `OmnichannelWebhookController.php:55-60` returns 401 before parsing/ingesting; `MarketplaceWebhookController.php:49-57` returns 401 before parsing/ingesting. Covered by `tests/Feature/Crm/OmnichannelWebhookApiTest.php:147-160` and `tests/Feature/Marketplace/MarketplaceSecurityTest.php:404-447` (asserts zero orders/mappings/logs and no `last_synced_at` change).
- **Webhook route middleware exclusions are safe:** `routes/api.php:60-75` places both webhook groups before the `auth:sanctum` protected group, removes only `throttle:api` and `ResolveCompanyContext` (controllers do not call `activeCompanyId`), and applies dedicated throttle middleware. Rate limiters are 120/min per IP+ULID (`app/Providers/AppServiceProvider.php:328-356`); `MarketplaceRateLimiterTest.php` verifies the marketplace limiter. `bootstrap/app.php:46-53` shows the API middleware stack being excluded correctly.
- **Timing-safe secret comparison:** WhatsApp uses `hash_equals` (`WhatsAppCloudAdapter.php:57,71,78`); Email uses `hash_equals` (`EmailChannelAdapter.php:51,62`); marketplace HMAC verification is delegated to the adapter and the test adapter uses `hash_equals` (`tests/Feature/Marketplace/MarketplaceSecurityTest.php:189-197`). The fail-open paths above are exceptions, not timing issues.
- **Cross-tenant scoping on protected CRUD endpoints:** All Track 6C controllers use `ResolvesCompanyScope`, whose controller middleware checks route-bound model `company_id` before validation (`app/Http/Controllers/Concerns/ResolvesCompanyScope.php:28-56`), plus branch scope helpers (`ResolvesBranchScope.php`, `EnforcesBranchRecordScope.php`). Evidence: `OmnichannelInboxApiTest.php:189-296` (branch/company channel + conversation isolation), `FieldSalesVisitSecurityTest.php:177-336` (company/branch visit and photo isolation), `MarketplaceSecurityTest.php:226-498` (connections, mappings, logs, sync triggers, webhooks). Routes use ULID route keys via `HasPublicUlid`; tests verify numeric IDs are rejected when fallback is disabled (e.g., `FieldSalesVisitApiTest.php:430-449`, `MarketplaceSecurityTest.php:1006-1020`).
- **Credentials write-only and encrypted at rest:** `OmnichannelChannel` hides `credentials` and casts it to `encrypted:array` (`app/Models/OmnichannelChannel.php:73-86`); `MarketplaceConnection` hides `credentials`/`webhook_secret` and casts them to `encrypted:array`/`encrypted` (`app/Models/MarketplaceConnection.php:88-104`). API resources expose only `has_credentials`/`has_webhook_secret` and sanitized config (`OmnichannelChannelResource.php:29-43`, `MarketplaceConnectionResource.php:30-48`). `MarketplaceSecurityTest.php:500-641` verifies raw DB ciphertext and absence of secrets in create/show/list/update/log responses; no credential logging was found in Track 6C services/controllers (`grep` for `Log::`, `logger(`, `report(` only found `report($exception)` in `MarketplaceWebhookController.php:65`; exception classes avoid secrets: `MarketplaceSyncException.php:14`, `OmnichannelAdapterException.php:12`).
- **PII pseudonymization before LLM payload storage:** `PiiPseudonymizer` implements email/phone/NIK/NPWP/name patterns with scoped HMAC tokens (`app/Services/Omnichannel/PiiPseudonymizer.php:56-148,231-262`). The only Track 6C caller is `InboundMessageService`, which computes `metadata.pseudonymized_body` before creating the message (`InboundMessageService.php:118-139`); no LLM/external assistant call consumes Track 6C messages in this repo (grep for `PiiPseudonymizer`/`pseudonymized_body`/`OmnichannelMessage` callers). Tests: `OmnichannelInboundIngestTest.php:193-213`, `OmnichannelPiiPseudonymizerTest.php`. Raw metadata PII remains a finding (M-01).
- **N+1 prevention on list endpoints:** Conversations eager-load `RELATIONS` and `withCount('messages')` (`OmnichannelConversationController.php:67-88`); channels eager-load company/branch (`OmnichannelChannelController.php:48-49`); visits eager-load `FieldSalesVisit::RESOURCE_RELATIONS` (`FieldSalesVisitController.php:48-49`, model lines 78-85); connections eager-load company/branch and `withCount(['productMappings','syncLogs'])` (`MarketplaceConnectionController.php:52-55`); mappings eager-load `product` (`MarketplaceProductMappingController.php:50-53`); sync logs have no relations in the resource (`MarketplaceSyncLogResource.php:25-35`). Remaining per-row permission query is finding L-04.
- **Field Sales photo upload uses chunk-upload flow and private disk:** `AttachFieldSalesVisitPhotoRequest.php:25` applies `UploadTokenRule('field_sales_visit_photo')`, which checks owner, purpose, completed status, unused and expiry (`app/Support/Uploads/UploadTokenRule.php:24-66`); promotion happens in the business transaction (`AttachFieldSalesVisitPhotoAction.php:49-73`, `PromoteChunkedUploadAction.php:45-93`); purpose is configured with `export_private` disk and allowed image types/size (`config/uploads.php:195-201`). Tests: `FieldSalesVisitPhotoApiTest.php`, `FieldSalesVisitSecurityTest.php:338-421`.
- **Authorization and mass-assignment hygiene on protected routes:** Route files wrap endpoints in parent + action permissions (`routes/api/omnichannel.php:8-27`, `routes/api/field-sales.php:9-19`, `routes/api/marketplace.php:10-43`). Controllers use explicit validated fields/actions; model fillable lists do not include foreign tenant fields in update payloads; requests use strict integer rules/ULID path parameters. Remaining authorization/validation findings are listed above (C-01, H-04, M-02, L-01, L-03, L-05).
- **No raw XSS sinks found in Track 6C UI:** Reviewed `resources/js/components/omnichannel`, `field-sales`, `marketplace`, and related pages; no `dangerouslySetInnerHTML`/`innerHTML` usage; outbound email body is escaped with `e()` (`OmnichannelOutboundMail.php:44-47`); UI URLs use ULIDs (`useOmnichannel.ts`, `useMarketplace.ts`, connection list links).

## SonarCloud Reference Metrics

Reference snapshot from SonarCloud Web API (`qualitygates/project_status?projectKey=gmedia_erp`, 30-day new-code period ending 2026-11-11) — **status: OK**:

| Metric | Value |
|---|---:|
| `new_coverage` | 94.9% |
| `new_duplicated_lines_density` | 0.4% |
| `new_reliability_rating` | 1 |
| `new_security_rating` | 1 |
| `new_maintainability_rating` | 1 |
| `new_security_hotspots_reviewed` | 100% |

These automated metrics do not replace the manual findings above; the critical/high issues are authorization and design-level gaps not detected by the coverage/duplication gate.

## Method & Limitations

- Audit performed read-only on the merged base commit; no application code was modified (docs-only change).
- Inspected the Track 6C files under `app/Models/{Omnichannel,FieldSales,Marketplace}*`, `app/Services/{Omnichannel,Marketplace}/**`, `app/Actions/{Omnichannel,FieldSales,Marketplace}/**`, `app/Http/Controllers/{Crm,FieldSales,Marketplace}/**`, requests/resources, `routes/api/{omnichannel,omnichannel-webhooks,field-sales,marketplace,marketplace-webhooks}.php`, `config/{omnichannel,marketplace,field_sales,uploads}.php`, migrations, and related Pest/E2E tests.
- Dependency data comes from the actual `composer audit --format=json` and `npm audit --json` output generated via Sail; fixed versions are the minimum versions outside the reported affected ranges for the installed major (coordinate compatible patch upgrades and re-run audits).
- Findings are based on static review and test inspection; no exploit requests were executed against a running environment and no production secrets were read or printed.
