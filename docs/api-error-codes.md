# Kode Error API (`error_code`)

Respons error domain menyertakan `error_code` yang stabil di samping `message`.

```json
{ "message": "Only draft budgets can be deleted.", "error_code": "budget.not_draft" }
```

- Format: `modul.alasan`, huruf kecil, snake_case (mis. `budget.not_draft`).
- `message` tetap berisi teks terlokalisasi (`X-Locale`); klien yang hanya membaca `message` tetap berfungsi.
- Kode ditambahkan secara aditif. Pesan sukses (`message` tanpa error) tidak memakai `error_code`.
- Status code tidak berubah dari sebelumnya.
- Sumber kode: `App\Exceptions\ApiErrorException` (dipanggil di controller).

## Daftar error_code (gelombang 1)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `budget.not_draft` | 422 | `DELETE /api/budgets/{budget}`, `POST /api/budgets/{budget}/approve` | Only draft budgets can be deleted / approved. |
| `budget.not_approved` | 422 | `POST /api/budgets/{budget}/lock` | Only approved budgets can be locked. |
| `budget.revision_requires_active_budget` | 422 | `POST /api/budgets/{budget}/revisions` | Only approved or locked budgets can be revised. |
| `budget.revision_line_invalid` | 422 | `POST /api/budgets/{budget}/revisions` | Each revision line must reference a line of this budget. |
| `budget.revision_not_draft` | 422 | `POST /api/budgets/{budget}/revisions/{revision}/approve`, `POST /api/budgets/{budget}/revisions/{revision}/reject`, `DELETE /api/budgets/{budget}/revisions/{revision}` | Only draft revisions can be approved, rejected, or deleted. |
| `budget.revision_stale` | 409 | `POST /api/budgets/{budget}/revisions/{revision}/approve` | This revision is stale because the budget changed after the revision was created. |
| `budget.alert_already_acknowledged` | 422 | `POST /api/budget-alerts/{alert}/acknowledge` | Only open budget alerts can be acknowledged. |
| `account.has_child_accounts` | 422 | `DELETE /api/accounts/{account}` | Cannot delete account with child accounts. |
| `account.has_journal_entries` | 422 | `DELETE /api/accounts/{account}` | Cannot delete account with journal entries. |
| `journal_entry.posted_cannot_be_deleted` | 403 | `DELETE /api/journal-entries/{journal_entry}` | Posted journal entries cannot be deleted. |
| `journal_entry.not_posted` | 422 | `POST /api/journal-entries/{journal_entry}/reverse` | Only posted journal entries can be reversed. |
| `journal_entry.already_reversed` | 422 | `POST /api/journal-entries/{journal_entry}/reverse` | This journal entry has already been reversed by :number. |
| `journal_entry.reversal_not_reversible` | 422 | `POST /api/journal-entries/{journal_entry}/reverse` | A reversal journal entry cannot be reversed. |
| `journal_entry.not_manual` | 422 | `POST /api/journal-entries/{journal_entry}/reverse` | Only manual journal entries can be reversed here; reverse this journal from its source document. |
| `journal_entry.cross_company_branch_mismatch` | 422 | `POST /api/journal-entries`, `PUT /api/journal-entries/{journal_entry}` | A journal entry cannot mix branches from different companies; use the intercompany flow. |
| `company.scope_forbidden` | 403 | Semua endpoint ber-scope perusahaan (header `X-Company-Id` / query `company_id`); `/api/companies` tanpa `view_all_companies` (perusahaan lain, tambah, hapus, ganti default/induk) | You do not have access to the requested company. |
| `entity_approval_history.entity_type_not_supported` | 400 | `GET /api/entity-states/{entityType}/{entityId}/approvals` | Entity type is not supported. |
| `user_guide.not_found` | 404 | `GET /api/user-guide/{slug}` | Guide not found. |
| `notification.not_found` | 404 | `POST /api/notifications/{notification}/read` | Notification not found. |
| `my_approval.not_authorized_for_step` | 403 | `POST /api/my-approvals/{approvalRequest}/approve`, `.../reject` | You are not authorized for this approval step. |
| `vehicle_loan.not_draft` | 422 | `PUT /api/vehicle-loans/{vehicle_loan}` | Only draft vehicle loans can be updated. |
| `vehicle_loan.not_cancellable` | 422 | `DELETE /api/vehicle-loans/{vehicle_loan}` | Only draft or rejected vehicle loans can be cancelled. |
| `vehicle_loan.approval_request_not_found` | 404 | `POST /api/vehicle-loans/{vehicle_loan}/review-assignment` | Approval request not found. |
| `vehicle_loan.only_requester_can_perform_action` | 403 | aksi pemohon pada loan/pickup (`VehicleLoanController`) | Only the requester can perform this action. |
| `vehicle_loan.access_denied` | 403 | `/api/vehicle-loans/{vehicle_loan}` (pemohon/cabang di luar cakupan) | You do not have access to this vehicle loan. |
| `entity_state.no_active_pipeline` | 404 | `GET /api/entity-states/{entityType}/{entityId}` | No active pipeline for this entity. |
| `entity_state.state_not_found` | 404 | `POST /api/entity-states/{entityType}/{entityId}/transition` | Entity state not found. |
| `entity_state.transition_forbidden` | 403 | `POST /api/entity-states/{entityType}/{entityId}/transition` | Transition not allowed for your role. |
| `entity_state.entity_not_found` | 404 | entity state endpoints | Entity not found. |
| `hr.payroll_run_duplicate` | 422 | `POST /api/payroll-runs` | A payroll run already exists for this branch, period, and run type. |
| `hr.payroll_run_invalid_status` | 422 | `PUT`/`DELETE /api/payroll-runs/{payroll_run}`, `POST .../calculate`, `.../submit`, `.../cancel`, `.../post`, `.../pay`, `.../reverse` | This action is not allowed for the current payroll run status. |
| `hr.payroll_profile_missing` | 422 | `POST /api/payroll-runs/{payroll_run}/calculate` | Employee :employee has no HR profile, so payroll cannot be calculated. |
| `hr.payroll_run_no_approval_flow` | 422 | `POST /api/payroll-runs/{payroll_run}/submit` | No active approval flow is configured for payroll runs. |
| `hr.payroll_run_not_payable` | 422 | `GET /api/payroll-runs/{payroll_run}/bank-transfer-csv` | Only approved, posted, or paid payroll runs can be exported. |
| `hr.payroll_gl_account_not_configured` | 422 | `POST /api/payroll-runs/{payroll_run}/post`, `.../pay` | Payroll GL account setting :setting is not configured, inactive, or has no match in the active chart of accounts. |
| `hr.payroll_no_payable_amount` | 422 | `POST /api/payroll-runs/{payroll_run}/pay` | This payroll run has no positive net pay to disburse. |
| `hr.payroll_bank_account_invalid` | 422 | `POST /api/payroll-runs/{payroll_run}/pay` | The selected bank account must be an active, postable cash or bank account. |
| `hr.payroll_reversal_date_before_original` | 422 | `POST /api/payroll-runs/{payroll_run}/reverse` | The reversal date cannot be earlier than the date of the original journal entry. |
| `hr.overtime_rate_overlap` | 422 | `POST /api/overtime-rate-configs`, `PUT /api/overtime-rate-configs/{overtime_rate_config}` | The overtime rate tier overlaps with an existing rate for the same day type and date range. |
| `hr.overtime_rate_not_configured` | 422 | `POST /api/overtime-requests`, `POST /api/ess/overtime-requests` | No active overtime rate is configured for this date and day type. |
| `hr.overtime_invalid_duration` | 422 | `POST /api/overtime-requests`, `POST /api/ess/overtime-requests` | Overtime duration must be greater than 0 and at most 12 hours per day. |
| `hr.overtime_invalid_status_transition` | 422 | `POST /api/overtime-requests/{overtime_request}/submit`, `.../approve`, `.../reject`, `.../cancel`, `PUT`/`DELETE /api/overtime-requests/{overtime_request}` | This action is not allowed for the current overtime request status. |
| `hr.overtime_locked_by_payroll` | 422 | `PUT`/`DELETE /api/overtime-requests/{overtime_request}`, `POST .../submit`, `.../approve`, `.../reject`, `.../cancel` (termasuk ESS `cancel`) | This overtime request is locked by payroll and cannot be changed. |
| `hr.overtime_self_approval_forbidden` | 403 | `POST /api/overtime-requests/{overtime_request}/approve`, `.../reject` | You cannot approve or reject your own overtime request. |
| `hr.overtime_no_branch_assignment` | 422 | `POST /api/ess/overtime-requests` | Your employee record has no active branch assignment. Ask HR to set one before submitting overtime. |
| `fx.base_currency_cannot_deactivate` | 422 | `PUT /api/currencies/{currency}` | The base currency cannot be deactivated. |
| `fx.global_rate_forbidden` | 403 | `POST /api/exchange-rates`, `PUT/DELETE /api/exchange-rates/{exchange_rate}` (user ber-cabang) | Only users without a branch restriction can manage global exchange rates. |
| `fx.same_currency` | 422 | `POST/PUT /api/exchange-rates` (kunci pesan validasi pada `to_currency`) | The source and target currency must be different. |
| `fx.effective_to_before_from` | 422 | `POST/PUT /api/exchange-rates` (kunci pesan validasi pada `effective_to`) | The effective end date must be on or after the effective start date. |
| `report.pdf_too_large` | 422 | `POST /api/reports/{trial-balance,balance-sheet,income-statement,profit-loss-by-department,cash-flow,comparative}/export/pdf` | This report is too large for a PDF. Use Export to download it as an Excel file. |
| `company.cannot_delete_default` | 422 | `DELETE /api/companies/{company}` | The default company cannot be deleted. |
| `company.has_branches` | 422 | `DELETE /api/companies/{company}` | This company still has branches and cannot be deleted. |
| `company.has_portal_accounts` | 422 | `DELETE /api/companies/{company}` | This company still has portal accounts and cannot be deleted. |
| `customer.has_portal_accounts` | 422 | `DELETE /api/customers/{customer}` | This customer still has a portal account and cannot be deleted. |
| `supplier.has_portal_accounts` | 422 | `DELETE /api/suppliers/{supplier}` | This supplier still has a portal account and cannot be deleted. |
| `company.has_subsidiaries` | 422 | `DELETE /api/companies/{company}` | This company still has subsidiaries and cannot be deleted. |
| `company.has_employments` | 422 | `DELETE /api/companies/{company}` | The company still has employment records and cannot be deleted. |
| `company.has_shift_patterns` | 422 | `DELETE /api/companies/{company}` | The company still has shift patterns and cannot be deleted. |
| `company.has_shift_rotations` | 422 | `DELETE /api/companies/{company}` | The company still has shift rotations and cannot be deleted. |
| `company.has_shift_swap_requests` | 422 | `DELETE /api/companies/{company}` | The company still has shift swap requests and cannot be deleted. |
| `company.has_overtime_rules` | 422 | `DELETE /api/companies/{company}` | The company still has overtime rules and cannot be deleted. |
| `company.has_consolidation` | 422 | `DELETE /api/companies/{company}` | The company is used in consolidation runs and cannot be deleted. |
| `company.has_portal_accounts` | 422 | `DELETE /api/companies/{company}` | This company still has portal accounts and cannot be deleted. |
| `company.has_pjap_config` | 422 | `DELETE /api/companies/{company}` | This company still has a PJAP configuration and cannot be deleted. |
| `company.has_pjap_submissions` | 422 | `DELETE /api/companies/{company}` | This company still has PJAP submission history and cannot be deleted. |
| `company.has_warehouse_locations` | 422 | `DELETE /api/companies/{company}` | This company still has warehouse zones, racks, or bins and cannot be deleted. |
| `company.logo_upload_failed` | 422 | `POST/PUT /api/companies` | Failed to store the company logo. Please upload it again. |
| `company.signature_upload_failed` | 422 | `POST/PUT /api/companies` | Failed to store the signature image. Please upload it again. |
| `api_key.invalid` | 401 | `/api/external/v1/*`, `POST /api/mcp` | The API key is missing or invalid. |
| `api_key.revoked` | 401 | `/api/external/v1/*`, `POST /api/mcp` | This API key has been revoked. |
| `api_key.expired` | 401 | `/api/external/v1/*`, `POST /api/mcp` | This API key has expired. |
| `api_key.company_inactive` | 401 | `/api/external/v1/*`, `POST /api/mcp` | The company for this API key is not active. |
| `api_key.ip_not_allowed` | 403 | `/api/external/v1/*`, `POST /api/mcp` (di luar `allowed_ips` CIDR) | Requests from this IP address are not allowed for this API key. |
| `api_key.insufficient_scope` | 403 | `/api/external/v1/*`, `POST /api/mcp` | This API key does not have the scope required for this endpoint. |
| `api_key.rate_limited` | 429 | `/api/external/v1/*`, `POST /api/mcp` (limiter per-key; header `Retry-After`) | Rate limit exceeded for this API key. Retry later. |
| `api_key.method_not_allowed` | 405 | `/api/external/v1/*` (GET/HEAD) dan `POST /api/mcp` (POST saja); header `Allow` | This API key can only be used with read-only methods (GET, HEAD). |
| `api_key.already_revoked` | 422 | `POST /api/api-keys/{apiKey}/revoke`, `.../rotate` | This API key has already been revoked. |
| `external_api.branch_forbidden` | 403 | `POST/PATCH /api/external/v1/products*`, `POST /api/external/v1/sales-orders` (API key terikat cabang lain) | This API key is not allowed to access the requested branch. |
| `external_api.reference_not_found` | 404 | `POST /api/external/v1/sales-orders` (pelanggan/produk tidak ditemukan) | The referenced customer or product was not found. |
| `external_api.ambiguous_customer_code` | 422 | `POST /api/external/v1/sales-orders` (kode pelanggan ganda dalam satu perusahaan) | The customer code matches more than one customer in this company. Use customer_ulid instead. |
| `webhook.url_invalid` | 422 | `POST/PUT /api/webhooks` | The webhook URL is not valid. |
| `webhook.url_scheme_not_allowed` | 422 | `POST/PUT /api/webhooks`; pengiriman | The webhook URL must use https. |
| `webhook.url_credentials_not_allowed` | 422 | `POST/PUT /api/webhooks` | The webhook URL must not contain a username or password. |
| `webhook.url_port_not_allowed` | 422 | `POST/PUT /api/webhooks`; pengiriman | The webhook URL port is not allowed. Only the default port of the scheme is accepted. |
| `webhook.url_host_unresolvable` | 422 | `POST/PUT /api/webhooks`; pengiriman | The webhook URL host could not be resolved. |
| `webhook.url_ip_not_allowed` | 422 | `POST/PUT /api/webhooks`; pengiriman (guard SSRF/DNS-rebinding) | The webhook URL resolves to a private, loopback, link-local or otherwise reserved address. |
| `webhook.endpoint_inactive` | 422 | `POST /api/webhooks/{webhookEndpoint}/test-ping`, `.../deliveries/{delivery}/replay` | This webhook endpoint is inactive. |
| `webhook.delivery_not_replayable` | 422 | `POST /api/webhooks/{webhookEndpoint}/deliveries/{delivery}/replay` | Only failed or dead-letter deliveries can be replayed. |
| `payment_gateway.settlement_exceeds_clearing` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` | The bank payout exceeds the unsettled payment gateway clearing balance of the selected payments. |
| `payment_gateway.settlement_item_not_eligible` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` | This bank statement line cannot be matched to a gateway settlement (the reconciliation is closed, or the line is not an unmatched incoming credit). |
| `payment_gateway.settlement_intents_invalid` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` | One or more selected payments are not paid, not from this gateway configuration, or were already settled. |
| `payment_gateway.settlement_fee_variance_too_large` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` | The batch fee difference is unusually large. Check the selected payments or confirm the large fee variance explicitly. |
| `payment_gateway.settlement_account_unresolved` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` | The bank, clearing, or fee account has no active leaf counterpart in the COA effective on the statement date. |
| `payment_gateway.driver_not_registered` | 422 | Semua aksi payment gateway (driver tidak terdaftar pada registri) | The payment gateway driver :driver is not registered. |
| `payment_gateway.config_not_found` | 404 | Pembuatan payment intent (konfigurasi milik perusahaan lain) | The payment gateway configuration was not found. |
| `payment_gateway.config_inactive` | 422 | Pembuatan payment intent | The payment gateway configuration is not active. |
| `payment_gateway.idempotency_key_conflict` | 422 | Pembuatan payment intent (identitas permintaan berbeda, atau intent lama berstatus failed/expired/cancelled/kedaluwarsa) | This idempotency key is already used for a different request or its payment instruction is no longer active. Use a new idempotency key. |
| `payment_gateway.subscription_mismatch` | 422 | Pembuatan payment intent (`customer_subscription_id` bukan milik perusahaan/pelanggan faktur) | The subscription does not belong to this invoice's company and customer. |
| `payment_gateway.channel_not_supported` | 422 | Pembuatan payment intent (kategori non-kanonis atau kanal tidak terdaftar/nonaktif pada `supported_channels`) | This payment channel is not supported or not active for the selected payment gateway configuration. |
| `payment_gateway.invoice_not_payable` | 422 | Pembuatan payment intent | This invoice has no outstanding balance or can no longer be paid. |
| `payment_gateway.currency_not_supported_by_channel` | 422 | Pembuatan payment intent kanal VA/QRIS/e-wallet | This payment channel only supports IDR invoices. |
| `payment_gateway.provider_request_failed` | 502 | Pembuatan payment intent (kegagalan jaringan/HTTP penyedia) | The payment provider could not process the request. Please try again later. |
| `payment_gateway.intent_not_cancellable` | 422 | `POST /api/payment-intents/{paymentIntent}/cancel` (status sudah bukan `created`/`awaiting_payment`) | This payment instruction can no longer be cancelled. |
| `payment_gateway.intent_not_in_review` | 422 | `POST /api/payment-intents/{paymentIntent}/replay` (status bukan `late_period_review`) | Only payments awaiting period review can be replayed. |
| `payment_gateway.period_still_closed` | 422 | `POST /api/payment-intents/{paymentIntent}/replay` (periode/COA belum siap) | The posting period or chart of accounts is still not ready. Open the fiscal period or complete the account mapping, then replay again. |
| `payment_gateway.config_in_use` | 422 | `DELETE /api/payment-gateway-configs/{paymentGatewayConfig}` (sudah punya payment intent atau riwayat webhook) | This configuration already has payment instructions or webhook history and cannot be deleted. Deactivate it instead. |
| `banking.h2h_self_approval_forbidden` | 403 | `POST /api/ap-disbursement-batches/{apDisbursementBatch}/approve` (pembuat batch = penyetuju) | The preparer cannot approve their own H2H disbursement batch. |
| `banking.h2h_batch_not_draft` | 422 | `POST /api/ap-disbursement-batches/{apDisbursementBatch}/approve` (status bukan `draft`) | Only draft H2H disbursement batches can be approved. |
| `banking.h2h_batch_not_approved` | 422 | `POST /api/ap-disbursement-batches/{apDisbursementBatch}/export` (status bukan `approved`) | Only approved H2H disbursement batches can be exported. |
| `banking.h2h_batch_not_exported` | 422 | `GET /api/ap-disbursement-batches/{apDisbursementBatch}/download` (status bukan `exported`) | The H2H disbursement batch has not been exported yet. |
| `banking.h2h_batch_not_cancellable` | 422 | `POST /api/ap-disbursement-batches/{apDisbursementBatch}/cancel` (status `exported`/`cancelled`) | Only draft or approved H2H disbursement batches can be cancelled. |
| `banking.h2h_file_missing` | 422 | `GET /api/ap-disbursement-batches/{apDisbursementBatch}/download` (berkas tidak ada di disk privat) | The generated bank instruction file is missing from private storage. |
| `banking.h2h_driver_not_registered` | 422 | Aksi batch pembayaran H2H (driver tidak terdaftar pada registri) | The bank disbursement export driver :driver is not registered. |
| `banking.h2h_payment_in_active_batch` | 422 | `PUT /api/ap-payments/{apPayment}` (pembatalan; payment masih di batch H2H aktif) | This AP payment is still part of an active H2H disbursement batch. Cancel the batch before cancelling the payment. |
| `banking.account_in_use` | 422 | `DELETE /api/accounts/{account}` (dirujuk batch pembayaran H2H) | This account is referenced by an H2H disbursement batch and cannot be deleted. |
| `banking.company_in_use` | 422 | `DELETE /api/companies/{company}` (masih punya batch pembayaran H2H) | This company still has H2H disbursement batches and cannot be deleted. |
| `accounting.gl_setting_not_configured` | 422 | `ResolveControlAccountAction::resolveSettingAccount()` (posting konsolidasi/antar perusahaan) | The GL account for :setting is not configured, inactive, or not available in the applicable COA. |
| `fx.rate_overlap` | 422 | `POST/PUT /api/exchange-rates` (kunci pesan validasi pada `effective_from`) | An exchange rate for this currency pair and rate type already covers part of this period. |
| `fx.rate_not_found` | 422 | `GET /api/exchange-rates/resolve`; resolusi kurs internal (`ResolveExchangeRateAction`, dipakai transaksi valas) | No exchange rate for :from to :to on :date. Resolution fails closed and never falls back to an older rate. |
| `fx.rate_invalid` | 422 | `GET /api/exchange-rates/resolve`; resolusi kurs internal (`ResolveExchangeRateAction`) | The exchange rate for :from to :to on :date is zero or negative. Resolution fails closed and never falls back to an older rate. |
| `fx.gl_account_not_configured` | 422 | Posting jurnal valas (AR Receipt, AP Payment) saat selisih kurs terealisasi terjadi | The default GL account for :setting is not configured or is inactive. Posting fails closed; configure `fx_realized_gain_account_id` / `fx_realized_loss_account_id` first. |
| `fx.revaluation_date_invalid` | 422 | `POST /api/fx-revaluations/preview`, `POST /api/fx-revaluations` | The date must be a valid calendar date in YYYY-MM-DD format. |
| `fx.revaluation_no_lines` | 422 | `POST /api/fx-revaluations`, `POST /api/fx-revaluations/{fxRevaluation}/post` | There are no open foreign-currency items with an unrealized exchange difference for this revaluation. |
| `fx.revaluation_duplicate_open` | 422 | `POST /api/fx-revaluations` | An active revaluation already exists for this branch and date. Reverse or delete it first. |
| `fx.revaluation_invalid_status` | 422 | `POST .../post`, `POST .../reverse`, `DELETE /api/fx-revaluations/{fxRevaluation}` | This action is not allowed for the revaluation's current status. |
| `fx.revaluation_reverse_date_invalid` | 422 | `POST .../reverse` | The reverse date must be after the revaluation date. |
| `fx.revaluation_amount_overflow` | 422 | `POST /api/fx-revaluations/preview`, `POST /api/fx-revaluations` | The unrealized exchange difference exceeds the supported amount limit. |
| `fx.global_revaluation_forbidden` | 403 | `POST /api/fx-revaluations/preview`, `POST /api/fx-revaluations` | Only users with the view-all-branches permission can create a company-wide revaluation. |
| `fx.allocation_currency_mismatch` | 422 | `POST/PUT` AR Receipt dan AP Payment (alokasi) | Each allocated document must use the same currency as the receipt or payment. |
| `cash_flow_forecast.branch_id_invalid` | 422 | `GET /api/reports/cash-flow-forecast`, `POST /api/reports/cash-flow-forecast/export` | The branch must be a positive integer. |
| `permission.denied` | 403 | rute `permission:...,true` (`CheckPermission`) dan `entity-state-permission` | You do not have permission to perform this action. |
| `assistant.no_employee` | 403 | `POST /api/assistant/*` (asisten AI, user tanpa data karyawan) | User has no associated employee record. |
| `assistant.no_active_employment` | 403 | `POST /api/assistant/*` (asisten AI, user tanpa penempatan aktif) | User has no active employment. |
| `assistant.branch_forbidden` | 403 | `POST /api/assistant/*` (asisten AI, cabang di luar cakupan akses) | You do not have access to the requested branch. |
| `coretax_export.template_type_mismatch` | 422 | `POST /api/coretax-exports` | The export type does not match the selected template. |
| `coretax_export.batch_not_completed` | 422 | `GET /api/coretax-exports/{coretax_export_batch}/download` | The export batch has not finished processing. |
| `coretax_export.file_missing` | 422 | `GET /api/coretax-exports/{coretax_export_batch}/download` | The export file was not found in storage. |
| `coretax_export.template_inactive` | 422 | `POST /api/coretax-exports` | The Coretax export template is inactive. |
| `coretax_export.template_u6_required` | 422 | `POST /api/coretax-exports` | The export template has not been approved by the external tax consultant (U6) for production. |
| `coretax_export.no_eligible_records` | 422 | `POST /api/coretax-exports` | No documents are eligible for this period. |
| `coretax_export.tax_rule_u6_required` | 422 | `POST /api/coretax-exports` | A tax rule on a document in this batch has not been approved by the external tax consultant (U6). |
| `coretax_export.xml_schema_invalid` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | The generated XML failed Coretax schema validation: :summary |
| `coretax_export.vat_output_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | Output tax invoices lack data required by the official DJP template (branch NPWP, buyer NPWP/NIK, or goods lines). |
| `coretax_export.retur_pm_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | Purchase return notes cannot be written to the official DJP Retur PM v1.1 template (branch NPWP, 17-digit original invoice number, seller NPWP, return date, PPnBM, goods that do not match the supplier bill, or DPP/PPN that differs from the returned goods). |
| `coretax_export.digunggung_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | POS retail sales cannot be written to the official DJP Digunggung template (branch NPWP, sales without a tax rule, tax rules with a 0% rate or that are not output PPN, or a period where returns offset every sale). |
| `coretax_export.bppu_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | Withholding slips lack data required by the official DJP BPPU template (branch NPWP, recipient NPWP/NIK, tax object code, supplier bill, or a slip date within the tax period). |
| `coretax_export.bpmp_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | Payroll data cannot be written to the official DJP BPMP template (branch NPWP, employee NIK/NPWP, position, intern status, December period, or PPh 21 that differs from the TER rate). |
| `coretax_export.bpa1_incomplete` | 422 | `POST /api/coretax-exports` (async `GenerateCoretaxExportBatchJob`) | Payroll data cannot be written to the official DJP BPA1 (1721-A1) template (branch NPWP, employee NIK/NPWP, position, PTKP status, intern status, missing payroll months, or annual PPh 21 that differs from the Article 17 rate). |
| `coretax_export.xml_validation_only` | 422 | `POST /api/coretax-exports/{coretax_export_batch}/validate` | Schema validation is only available for XML export batches. |
| `coretax_export.artifact_not_ready` | 422 | `POST /api/coretax-exports/{coretax_export_batch}/validate` | The export artifact has not been generated yet. |
| `tax.pjap_disabled` | 422 | `POST /api/coretax-exports/batches/{coretax_export_batch}/submit-pjap` | PJAP submission is not enabled for this company. |
| `tax.u6_review_required` | 422 | `POST /api/coretax-exports/batches/{coretax_export_batch}/submit-pjap` | The export batch has not passed the mandatory U6 tax-consultant review/approval gate. |
| `tax.pjap_driver_not_registered` | 422 | `POST /api/coretax-exports/batches/{coretax_export_batch}/submit-pjap` | The PJAP submission driver is not registered. |
| `credit_note.return_values_locked` | 422 | `PUT /api/credit-notes/{creditNote}` | This credit note follows its sales return, so its items, amounts, and header details are locked. Only notes, line descriptions, and status can be changed. To correct a quantity or price, cancel the sales return and create a new one. |
| `purchase_nota_retur.return_not_confirmed` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | Confirm the supplier return before creating its return note. |
| `purchase_nota_retur.already_exists` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | This supplier return already has an active return note. Cancel it first to create a new one. |
| `purchase_nota_retur.original_not_eligible` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | Choose an issued input tax invoice of a confirmed bill from the same supplier. |
| `purchase_nota_retur.luxury_tax_unsupported` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | Return notes for invoices with PPnBM are not supported. Create the return directly in Coretax. |
| `purchase_nota_retur.goods_mismatch` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | The returned goods do not match this tax invoice. Every returned item must be on the supplier bill, and the quantity cannot exceed the billed quantity. |
| `purchase_nota_retur.original_amount_mismatch` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | The PPN on the original tax invoice is lower than the PPN on the supplier bill. Check both amounts, and whether the bill prices already include PPN. |
| `purchase_nota_retur.exceeds_original` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | The total of all return notes would exceed the original tax invoice. |
| `purchase_nota_retur.input_vat_not_posted` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | The journal of bill :bill has no input VAT to reverse. Check the bill and its journal first. |
| `purchase_nota_retur.return_journal_unsupported` | 422 | `POST /api/supplier-returns/{supplierReturn}/nota-retur` | Supplier return :number comes from an older goods receipt whose journal does not use the goods received (GR/IR) account, so the VAT journal cannot be created automatically. Contact your accounting team. |
| `purchase_nota_retur.values_locked` | 422 | `PUT /api/tax-invoices/{tax_invoice}` | The date and amounts of a purchase return note cannot be changed because its journal is already posted. Cancel it and create a new one. |
| `supplier_return.has_active_nota_retur` | 422 | `PUT /api/supplier-returns/{supplierReturn}` | This supplier return has an active return note (:number). Cancel the note first in Tax Invoices. |
| `sales_return.not_draft` | 422 | `PUT /api/sales-returns/{sales_return}`, `POST /api/sales-returns/{sales_return}/confirm` | Only draft sales returns can be edited or confirmed. |
| `sales_return.delivery_not_dispatched` | 422 | `POST /api/delivery-orders/{delivery_order}/sales-returns` | The delivery order must be dispatched before a sales return can be created. |
| `sales_return.over_return` | 422 | `POST /api/delivery-orders/{delivery_order}/sales-returns`, `PUT /api/sales-returns/{sales_return}`, `POST /api/sales-returns/{sales_return}/confirm` | The returned quantity exceeds the quantity delivered minus quantities already returned. |
| `sales_return.quantity_invalid` | 422 | `POST /api/delivery-orders/{delivery_order}/sales-returns` | The returned quantity must be greater than 0. |
| `sales_return.revenue_account_missing` | 422 | `POST /api/sales-returns/{sales_return}/confirm` | The returned line has no revenue account to reverse. |
| `sales_return.not_cancellable` | 422 | `POST /api/sales-returns/{sales_return}/cancel` | Only draft or confirmed sales returns can be cancelled. |
| `sales_return.credit_note_applied` | 422 | `POST /api/sales-returns/{sales_return}/cancel` | The credit note has already been applied and the sales return cannot be cancelled. |
| `sales_return.tax_invoice_locked` | 422 | `POST /api/sales-returns/{sales_return}/cancel` | The related tax invoice has been exported or reported and the sales return cannot be cancelled. |
| `sales_return.item_not_in_delivery_order` | 422 | `POST /api/sales-returns/{sales_return}/confirm` | The returned item does not belong to this delivery order. |
| `sales_return.cancel_forbidden` | 403 | `POST /api/sales-returns/{sales_return}/cancel` | You do not have permission to cancel a sales return with this status. |
| `sales_quotation.approval_required` | 403 | `POST /api/sales-quotations/{sales_quotation}/transition` | A draft quotation must be approved before it can be sent. |
| `wms.lot_allocation_required` | 422 | posting GR/DO/retur/transfer/adjustment untuk produk `tracking_mode` lot atau serial (`StockPostingService`) | Lot or serial allocation is required for this tracked product. |
| `wms.lot_insufficient` | 422 | posting pengeluaran/pembalik untuk produk lot (`StockPostingService`) | Insufficient lot quantity available for this movement. |
| `wms.lot_expired` | 422 | posting pengeluaran lot kedaluwarsa tanpa `overrideExpired` (`StockPostingService`) | The selected lot has expired. |
| `wms.lot_quarantined` | 422 | posting pengeluaran dari lot berstatus karantina (`StockPostingService`) | The selected lot is in quarantine and cannot be used. |
| `wms.serial_insufficient` | 422 | posting pengeluaran serial atau pembalik serial (`StockPostingService`) | Not enough serial numbers in stock for this movement. |
| `wms.serial_already_in_stock` | 422 | posting masuk serial yang masih `in_stock` (`StockPostingService`) | This serial number is already in stock. |
| `wms.serial_quantity_must_be_integer` | 422 | posting produk berserial dengan kuantitas pecahan (`StockPostingService`) | The quantity of serialized products must be a whole number. |
| `wms.override_expired_forbidden` | 403 | posting pengeluaran dengan `overrideExpired` tanpa izin `product_lot.override_expired` (`AllocateStockLotsService`) | You do not have permission to use expired lots. |
| `wms.bin_scope_mismatch` | 422 | `POST/PUT /api/goods-receipts`, `POST/PUT /api/delivery-orders` (`BinAllocationService`) | The selected bin does not belong to the document warehouse and company. |
| `wms.bin_putaway_forbidden` | 422 | `POST/PUT /api/goods-receipts`, konfirmasi GR ber-bin (`BinAllocationService`) | The selected bin is inactive or not allowed for putaway. |
| `wms.bin_pick_forbidden` | 422 | `POST/PUT /api/delivery-orders`, dispatch DO ber-bin (`BinAllocationService`) | The selected bin is inactive or not allowed for picking. |
| `wms.bin_insufficient` | 422 | dispatch DO ber-bin dan pembatalan GR ber-bin (`StockPostingService`) | The selected bin does not have enough stock for this outbound quantity. |
| `wms.bin_has_stock_documents` | 422 | `DELETE /api/warehouse-bins/{warehouseBin}` | This bin is still referenced by goods receipt or delivery order items and cannot be deleted. |
| `wms.pick_wave_no_pickable_bin` | 422 | `POST /api/warehouse-pick-waves` | No active pickable bin exists in this warehouse. |
| `wms.pick_wave_empty` | 422 | `POST /api/warehouse-pick-waves` | The wave has no pickable quantity to plan. |
| `wms.pick_wave_insufficient_stock` | 422 | `POST /api/warehouse-pick-waves` | Available stock in this warehouse is insufficient to plan the wave. |
| `wms.pick_wave_delivery_order_ineligible` | 422 | `POST /api/warehouse-pick-waves` | Only draft delivery orders can be added to a pick wave. |
| `wms.pick_task_already_assigned` | 422 | `POST /api/warehouse-pick-waves` | A delivery order line is already assigned to an active pick wave. |
| `wms.pick_wave_scope_mismatch` | 422 | `POST /api/warehouse-pick-waves` | The selected field does not belong to the same company and warehouse as the wave. |
| `wms.pick_wave_not_draft` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/release` | Only draft pick waves can be released. |
| `wms.pick_wave_not_released` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick` | Pick tasks can only be confirmed on released or in-progress waves. |
| `wms.pick_wave_not_cancellable` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/cancel` | Only active pick waves can be cancelled. |
| `wms.pick_task_not_pending` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick` | Only pending pick tasks can be confirmed. |
| `wms.pick_qty_exceeds_requested` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick` | The picked quantity cannot exceed the requested quantity. |
| `wms.pick_scan_bin_mismatch` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick` | The scanned bin code does not match the task source bin. |
| `wms.pick_scan_product_mismatch` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick` | The scanned product or lot code does not match the task. |
| `wms.pick_wave_staging_bin_required` | 422 | `POST /api/warehouse-pick-waves` | Batch picking requires a staging bin on the wave. |
| `wms.pick_wave_staging_bin_inactive` | 422 | `POST /api/warehouse-pick-waves` | The selected staging bin is inactive. |
| `wms.sortation_already_confirmed` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/confirm-sortation` | The sortation allocation has already been confirmed. |
| `wms.sortation_qty_exceeds_allocated` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/confirm-sortation` | The sorted quantity cannot exceed the allocated quantity. |
| `wms.sortation_task_not_picked` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/confirm-sortation` | Sortation can only be confirmed for fully picked tasks. |
| `wms.sortation_qty_exceeds_picked` | 422 | `POST /api/warehouse-pick-waves/{warehousePickWave}/confirm-sortation` | The total sorted quantity cannot exceed the task picked quantity. |
| `wms.pick_wave_in_use` | 422 | `DELETE /api/warehouse-locations/bins/{warehouseBin}`, `DELETE /api/warehouses/{warehouse}`, `DELETE /api/companies/{company}`, `DELETE /api/products/{product}`, `DELETE /api/delivery-orders/{delivery_order}`, `PUT /api/delivery-orders/{delivery_order}` | This record is still referenced by an active warehouse pick wave or task. |
| `crm.lead_already_converted` | 422 | `PUT /api/crm-leads/{lead}`, `DELETE /api/crm-leads/{lead}`, `POST /api/crm-leads/{lead}/convert` | This lead has already been converted. |
| `crm.lead_unqualified` | 422 | `POST /api/crm-leads/{lead}/convert` | Unqualified leads cannot be converted. |
| `crm.lead_email_required` | 422 | `POST /api/crm-leads/{lead}/convert` | The lead needs an email address to create a customer. |
| `crm.customer_not_found` | 422 | `POST /api/crm-leads/{lead}/convert`, `POST /api/crm-opportunities`, `PUT /api/crm-opportunities/{opportunity}`, `POST /api/crm-opportunities/{opportunity}/convert-to-quotation` | Customer not found. For branch-scoped callers, a customer in another branch returns the same response. |
| `crm.customer_branch_mismatch` | 422 | `POST /api/crm-leads/{lead}/convert`, `POST /api/crm-opportunities`, `PUT /api/crm-opportunities/{opportunity}`, `POST /api/crm-opportunities/{opportunity}/convert-to-quotation` | The selected customer belongs to a different branch than the lead or opportunity. Returned only to unscoped callers. |
| `crm.customer_email_taken` | 422 | `POST /api/crm-leads/{lead}/convert` | A customer with this email already exists. Select the existing customer instead. |
| `crm.customer_category_missing` | 422 | `POST /api/crm-leads/{lead}/convert` | No customer category is available. Create one before converting the lead. |
| `crm.activity_cancelled` | 422 | `POST /api/crm-activities/{activity}/complete` | A cancelled activity cannot be completed. |
| `crm.opportunity_closed` | 422 | `PUT /api/crm-opportunities/{opportunity}`, `POST /api/crm-opportunities/{opportunity}/transition`, `POST /api/crm-opportunities/{opportunity}/convert-to-quotation` | This opportunity is already closed (won or lost) and can no longer be changed. |
| `crm.opportunity_invalid_transition` | 422 | `POST /api/crm-opportunities/{opportunity}/transition` | The requested stage change is not allowed from the current stage. |
| `crm.opportunity_lost_reason_required` | 422 | `POST /api/crm-opportunities/{opportunity}/transition` | A reason is required when marking an opportunity as lost. |
| `crm.opportunity_already_quoted` | 422 | `POST /api/crm-opportunities/{opportunity}/convert-to-quotation` | This opportunity already has a linked sales quotation. |
| `crm.opportunity_customer_required` | 422 | `POST /api/crm-opportunities/{opportunity}/convert-to-quotation` | A customer is required to create a sales quotation from this opportunity. |
| `crm.opportunity_cannot_delete` | 422 | `DELETE /api/crm-opportunities/{opportunity}` | This opportunity cannot be deleted because it is closed or already linked to a sales quotation. |
| `crm.lead_not_found` | 422 | `POST /api/crm-opportunities`, `PUT /api/crm-opportunities/{opportunity}` | Lead not found. For branch-scoped callers, a lead in another branch returns the same response. |
| `crm.lead_branch_mismatch` | 422 | `POST /api/crm-opportunities`, `PUT /api/crm-opportunities/{opportunity}` | The selected lead belongs to a different branch than the opportunity. Returned only to unscoped callers. |
| `wms.reorder_point_inactive` | 422 | `POST /api/warehouse-reorder-points/generate-purchase-request` | One or more reorder points are inactive and cannot be used to create a purchase request. |
| `wms.reorder_mixed_branches` | 422 | `POST /api/warehouse-reorder-points/generate-purchase-request` | All reorder points must belong to the same branch to create a single purchase request. |
| `wms.reorder_product_unit_missing` | 422 | `POST /api/warehouse-reorder-points/generate-purchase-request` | One or more products have no unit of measure and cannot be purchased. |
| `wms.warehouse_branch_missing` | 422 | `POST /api/warehouse-reorder-points`, `PUT /api/warehouse-reorder-points/{warehouseReorderPoint}`, `POST /api/product-lots` | The selected warehouse is not assigned to a branch. |
| `wms.location_hierarchy_mismatch` | 422 | `POST/PUT /api/warehouse-zones`, `/api/warehouse-racks`, `/api/warehouse-bins` (FK lintas perusahaan/gudang/zona) | The selected :field does not belong to the same company, warehouse, and zone. |
| `wms.location_in_use` | 422 | `DELETE /api/warehouse-zones|racks|bins/{record}` dan `PUT` re-parent lokasi non-kosong | The location is still referenced by racks, bins, or stock movements. |
| `wms.warehouse_in_use` | 422 | `DELETE /api/warehouses/{warehouse}` (masih punya zona/rak/bin) | This warehouse still has zones, racks, or bins and cannot be deleted. |
| `wms.warehouse_has_goods_receipts` | 422 | `DELETE /api/warehouses/{warehouse}` (dipakai penerimaan barang) | This warehouse is used by goods receipts and cannot be deleted. |
| `wms.product_not_lot_tracked` | 422 | `POST /api/product-lots` | This product is not tracked by lot. Set its tracking mode to lot or serial first. |
| `bpjs.rate_config_missing` | 422 | `POST /api/payroll-rules/preview-tax` | No active BPJS rate configuration for :program on :date. |
| `bpjs.jkk_risk_group_invalid` | 422 | `POST /api/payroll-rules/preview-tax` | A valid JKK risk group (jkk_very_low to jkk_very_high) is required. |
| `bpjs.invalid_amount` | 422 | `POST /api/payroll-rules/preview-tax` | The :field amount must be a non-negative decimal number. |
| `pph21.ptkp_config_missing` | 422 | `POST /api/payroll-rules/preview-tax` | No active PTKP configuration for :ptkp_code on :date. |
| `pph21.ter_bracket_missing` | 422 | `POST /api/payroll-rules/preview-tax` | No active TER bracket covers this gross income on the given date. |
| `pph21.progressive_bracket_missing` | 422 | `POST /api/payroll-rules/preview-tax` | No active progressive (Pasal 17) brackets on the given date. |
| `pph21.gross_up_not_converged` | 422 | `POST /api/payroll-rules/preview-tax` | Tax allowance (gross-up) did not converge within the allowed steps. |
| `pph21.months_worked_invalid` | 422 | `POST /api/payroll-rules/preview-tax` | Months worked must be between 1 and 12. |
| `pph21.method_invalid` | 422 | `POST /api/payroll-rules/preview-tax` | Calculation method must be gross or gross_up. |
| `pph21.invalid_amount` | 422 | `POST /api/payroll-rules/preview-tax` | The :field amount must be a non-negative decimal number. |
| `payroll.effective_to_before_from` | 422 | `POST/PUT /api/pph21-ter-brackets`, `/api/bpjs-rate-configs`, `/api/pph21-ptkp-configs`, `/api/pph21-progressive-brackets`, `/api/employee-salary-components` | Effective end date cannot be earlier than the effective start date. |
| `payroll.effective_range_overlap` | 422 | `POST/PUT /api/pph21-ter-brackets`, `/api/bpjs-rate-configs`, `/api/pph21-ptkp-configs`, `/api/pph21-progressive-brackets`, `/api/employee-salary-components` | The effective date range overlaps an existing rate or configuration with the same key. |
| `payroll.gross_range_invalid` | 422 | `POST/PUT /api/pph21-ter-brackets`, `/api/pph21-progressive-brackets` | Gross upper bound must be greater than the lower bound. |
| `wms.lot_number_duplicate` | 422 | `POST /api/product-lots` | A lot with this number already exists for the selected product and warehouse. |
| `wms.lot_expiry_before_manufacture` | 422 | `POST /api/product-lots`, `PUT /api/product-lots/{productLot}` | The expiry date must be on or after the manufacture date. |
| `wms.lot_depleted_immutable` | 422 | `PUT /api/product-lots/{productLot}` | A depleted lot cannot change its status. |
| `wms.barcode_not_found` | 404 | `GET /api/wms/barcode-lookup` | No serial, lot, or product matches the code :code. |
| `wms.landed_cost_not_draft` | 422 | `PUT /api/landed-costs/{landedCost}`, `DELETE /api/landed-costs/{landedCost}`, `POST /api/landed-costs/{landedCost}/post` | Only draft landed costs can be changed or posted. |
| `wms.landed_cost_not_posted` | 422 | `POST /api/landed-costs/{landedCost}/cancel` | Only posted landed costs can be cancelled. |
| `wms.landed_cost_gr_not_confirmed` | 422 | `POST /api/landed-costs/{landedCost}/post` | The linked goods receipt must be confirmed before posting landed cost. |
| `wms.landed_cost_empty_lines` | 422 | `POST /api/landed-costs/{landedCost}/post` | Landed cost needs at least one cost line with a value greater than zero. |
| `wms.landed_cost_no_gr_items` | 422 | `POST /api/landed-costs/{landedCost}/post` | The linked goods receipt has no accepted items to allocate cost to. |
| `wms.landed_cost_gr_not_found` | 422 | `POST /api/landed-costs` | The selected goods receipt was not found. |
| `wms.landed_cost_field_immutable` | 422 | `PUT /api/landed-costs/{landedCost}` | This field cannot be changed after the landed cost is created. |
| `wms.landed_cost_fx_idr_must_be_one` | 422 | `POST /api/landed-costs`, `PUT /api/landed-costs/{landedCost}` | The exchange rate for IDR must be exactly 1. |
| `wms.landed_cost_fx_rate_invalid` | 422 | `POST /api/landed-costs`, `PUT /api/landed-costs/{landedCost}` | The exchange rate must be greater than zero. |
| `hr.attendance_clock_out_before_in` | 422 | `POST /api/attendance-records`, `PUT /api/attendance-records/{attendance_record}`, `POST /api/attendance-records/bulk`, `POST /api/ess/attendance/clock-out` | Clock-out time cannot be earlier than clock-in time. |
| `hr.attendance_locked_by_payroll` | 422 | `PUT/DELETE /api/attendance-records/{attendance_record}`, `POST /api/attendance-records/bulk` (baris terkunci), `POST /api/ess/attendance/clock-out` | This attendance record is locked by payroll and cannot be changed. |
| `hr.attendance_already_clocked_in` | 422 | `POST /api/ess/attendance/clock-in` | You have already clocked in today. |
| `hr.attendance_locked_by_payroll` (ESS) | 422 | `POST /api/ess/attendance/clock-in` | This attendance record is locked by payroll and cannot be changed. (Dicek sebelum mutasi.) |
| `hr.attendance_duplicate_date` | 422 | `POST /api/attendance-records`, `PUT /api/attendance-records/{attendance_record}` | An attendance record already exists for this employee on this date. |
| `hr.work_shift_in_use` | 422 | `DELETE /api/work-shifts/{work_shift}` | This work shift is already used by attendance records and cannot be deleted. |
| `hr.work_shift_end_equals_start` | 422 | `POST /api/work-shifts`, `PUT /api/work-shifts/{work_shift}` | End time must differ from start time. |
| `hr.work_shift_overnight_mismatch` | 422 | `POST /api/work-shifts`, `PUT /api/work-shifts/{work_shift}` | is_overnight does not match the start and end times. |
| `hr.attendance_already_clocked_out` | 422 | `POST /api/ess/attendance/clock-out` | You have already clocked out today. |
| `hr.attendance_not_clocked_in` | 422 | `POST /api/ess/attendance/clock-out` | You have not clocked in today. |
| `hr.ess_employee_not_linked` | 422 | `GET/POST /api/ess/attendance/*` | Your user account is not linked to an active employee assignment with a branch. |
| `hr.public_holiday_duplicate` | 422 | `POST /api/public-holidays`, `PUT /api/public-holidays/{public_holiday}` | A holiday already exists on this date for this branch scope. |
| `hr.leave_type_in_use` | 422 | `DELETE /api/leave-types/{leave_type}` | This leave type is still used by balances or leave requests and cannot be deleted. |
| `hr.leave_balance_duplicate` | 422 | `POST /api/employee-leave-balances`, `PUT /api/employee-leave-balances/{employee_leave_balance}` | A balance for this employee, leave type, and year already exists. |
| `hr.leave_balance_overconsumed` | 422 | `POST /api/employee-leave-balances`, `PUT /api/employee-leave-balances/{employee_leave_balance}` | Used plus pending days cannot exceed entitled plus carried-over days. |
| `hr.leave_balance_in_use` | 422 | `DELETE /api/employee-leave-balances/{employee_leave_balance}` | This balance still has used or pending days and cannot be deleted. |
| `hr.leave_employee_branch_missing` | 422 | `POST /api/leave-requests`, `POST /api/ess/leave-requests` | The employee has no active branch assignment, so a leave request cannot be created. |
| `hr.leave_half_day_single_date` | 422 | `POST /api/leave-requests`, `PUT /api/leave-requests/{leave_request}`, `POST /api/ess/leave-requests` | A half-day leave must use the same start and end date. |
| `hr.leave_invalid_date_range` | 422 | `POST /api/leave-requests`, `PUT /api/leave-requests/{leave_request}`, `POST /api/ess/leave-requests` | The end date must be on or after the start date. |
| `hr.leave_cross_year_not_allowed` | 422 | `POST /api/leave-requests`, `PUT /api/leave-requests/{leave_request}`, `POST /api/ess/leave-requests` | A leave request cannot span two calendar years. Split it into one request per year. |
| `hr.leave_not_draft` | 422 | `PUT /api/leave-requests/{leave_request}`, `DELETE /api/leave-requests/{leave_request}`, `POST /api/leave-requests/{leave_request}/submit` | Only draft leave requests can be changed or deleted. |
| `hr.leave_not_pending` | 422 | `POST /api/leave-requests/{leave_request}/approve`, `POST /api/leave-requests/{leave_request}/reject` | Only leave requests awaiting approval can be approved or rejected. |
| `hr.leave_not_cancellable` | 422 | `POST /api/leave-requests/{leave_request}/cancel`, `POST /api/ess/leave-requests/{leave_request}/cancel` | This leave request can no longer be cancelled. |
| `hr.leave_attachment_required` | 422 | `POST /api/leave-requests/{leave_request}/submit`, `POST /api/ess/leave-requests/{leave_request}/submit` | This leave type requires a supporting attachment. |
| `hr.leave_date_overlap` | 422 | `POST /api/leave-requests/{leave_request}/submit`, `POST /api/ess/leave-requests/{leave_request}/submit` | The leave dates overlap with another pending or approved leave request. |
| `hr.leave_insufficient_balance` | 422 | `POST /api/leave-requests/{leave_request}/submit`, `POST /api/ess/leave-requests/{leave_request}/submit` | The leave balance is insufficient for the requested days. |
| `hr.leave_locked_by_payroll` | 422 | `PUT`/`DELETE /api/leave-requests/{leave_request}`, `POST /api/leave-requests/{leave_request}/{submit,approve,reject,cancel}` | This leave request is locked because it has been processed by payroll. |
| `hr.leave_approval_flow_active` | 422 | `POST /api/leave-requests/{leave_request}/approve`, `POST /api/leave-requests/{leave_request}/reject` | This leave request is still in an approval flow. Complete the flow instead. |
| `hr.leave_self_approval_forbidden` | 403 | `POST /api/leave-requests/{leave_request}/approve`, `POST /api/leave-requests/{leave_request}/reject` | You cannot approve or reject your own leave request. |
| `hr.pii_reveal_forbidden` | 403 | `GET /api/employees/{employee}/hr-profile?reveal=1` | You do not have permission to view sensitive HR data. |
| `hr.payload_invalid` | 422 | `PUT /api/employees/{employee}/hr-profile` | The HR profile payload contains an unsupported value. |
| `treasury.not_draft` | 422 | `PUT/DELETE /api/petty-cash-transactions/{pettyCashTransaction}`, `POST .../post` | Only draft petty cash transactions can be posted. |
| `treasury.not_posted` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/cancel` | Only posted petty cash transactions can be cancelled. |
| `treasury.self_approval_forbidden` | 403 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | You cannot approve or post a petty cash transaction you created yourself. |
| `treasury.insufficient_balance` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | The petty cash balance is not enough for this disbursement. |
| `treasury.exceeds_imprest_limit` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | This replenishment would exceed the petty cash imprest limit. |
| `treasury.receipt_required` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | A receipt is required for this expense category before posting. |
| `treasury.expense_account_missing` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | The expense category has no default expense account. |
| `treasury.counterpart_account_required` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/post` | A counterpart account is required for this transaction type. |
| `treasury.cancel_negative_balance` | 422 | `POST /api/petty-cash-transactions/{pettyCashTransaction}/cancel` | Cancelling this transaction would make the petty cash balance negative. |
| `treasury.fund_inactive` | 422 | `POST /api/petty-cash-transactions`, `POST .../post` | The petty cash fund is inactive. |
| `treasury.fund_has_transactions` | 422 | `DELETE /api/petty-cash-funds/{pettyCashFund}` | The petty cash fund already has transactions and cannot be deleted. |
| `treasury.imprest_below_balance` | 422 | `PUT /api/petty-cash-funds/{pettyCashFund}` | The imprest limit cannot be lower than the current petty cash balance. |
| `treasury.counterpart_equals_fund_account` | 422 | `POST/PUT /api/petty-cash-transactions` | The counterpart account cannot be the same as the petty cash fund's GL account. |
| `treasury.employee_branch_missing` | 422 | `POST /api/cash-advances`, `POST /api/expense-claims`, `POST /api/ess/*` | The employee has no current employment with a branch, so the document cannot be created. |
| `treasury.cash_advance_not_approved` | 422 | `POST /api/cash-advances/{cashAdvance}/disburse` | Only approved cash advances can be disbursed. |
| `treasury.cash_advance_not_disbursed` | 422 | `POST /api/cash-advances/{cashAdvance}/return-excess` | Only disbursed cash advances with a payment account can return excess cash. |
| `treasury.cash_advance_not_settlable` | 422 | `POST /api/expense-claims`, `POST /api/ess/expense-claims` | The cash advance must be disbursed or partially settled to be used in an expense claim. |
| `treasury.cash_advance_has_usage` | 422 | `POST /api/cash-advances/{cashAdvance}/cancel` | The cash advance already has settlements or returns and cannot be cancelled. |
| `treasury.cash_advance_employee_mismatch` | 422 | `POST /api/expense-claims`, `POST /api/ess/expense-claims` | The cash advance belongs to a different employee. |
| `treasury.cash_advance_branch_mismatch` | 422 | `POST /api/expense-claims` | The cash advance belongs to a different branch. |
| `treasury.return_exceeds_remaining` | 422 | `POST /api/cash-advances/{cashAdvance}/return-excess` | The return amount is greater than the remaining cash advance balance. |
| `treasury.not_cancellable` | 422 | `POST /api/expense-claims/{expenseClaim}/cancel`, `POST /api/cash-advances/{cashAdvance}/cancel` | This document can no longer be cancelled. |
| `treasury.approval_flow_missing` | 422 | `POST /api/cash-advances/{cashAdvance}/submit`, `POST /api/expense-claims/{expenseClaim}/submit` | No active approval flow is configured for this document type. |
| `treasury.amount_exceeds_category_limit` | 422 | `POST /api/expense-claims`, `POST /api/ess/expense-claims` | The line amount exceeds the maximum amount allowed for this expense category. |
| `treasury.currency_mismatch` | 422 | `POST /api/expense-claims`, `POST /api/ess/expense-claims` | The currency must match the linked cash advance. |
| `treasury.claim_not_approved` | 422 | `POST /api/expense-claims/{expenseClaim}/post` | Only approved expense claims can be posted. |
| `treasury.claim_not_posted` | 422 | `POST /api/expense-claims/{expenseClaim}/pay` | Only posted expense claims can be paid. |
| `treasury.ess_employee_not_found` | 404 | `GET/POST /api/ess/*` | No employee profile is linked to this account. |
| `treasury.not_found` | 404 | `POST /api/ess/cash-advances/{cashAdvance}/*`, `POST /api/ess/expense-claims/{expenseClaim}/*` | The requested document was not found. |
| `projects.has_tasks` | 422 | `DELETE /api/projects/{project}` | The project already has WBS tasks and cannot be deleted. |
| `projects.has_billed_milestones` | 422 | `DELETE /api/projects/{project}` | The project has billed milestones and cannot be deleted. |
| `projects.has_timesheet_entries` | 422 | `DELETE /api/projects/{project}` | The project has project timesheet entries and cannot be deleted. |
| `project_cost.project_invalid` | 422 | `POST/PUT /api/journal-entries`, `POST /api/expense-claims`, `POST /api/ess/expense-claims`, `POST/PUT /api/supplier-bills` | The selected project is not available (missing, other company/branch, cancelled, or completed). |
| `projects.has_cost_references` | 422 | `DELETE /api/projects/{project}` | The project is referenced by journal, expense claim, supplier bill, or timesheet records and cannot be deleted. |
| `projects.task_has_cost_references` | 422 | `DELETE /api/projects/{project}/tasks/{task}` | The task is referenced by journal, expense claim, supplier bill, or timesheet records and cannot be deleted. |
| `projects.task_cycle` | 422 | `PUT /api/projects/{project}/tasks/{task}` | A task cannot be its own parent or a descendant's child (circular WBS hierarchy). |
| `projects.task_has_children` | 422 | `DELETE /api/projects/{project}/tasks/{task}` | The task has sub-tasks and cannot be deleted. |
| `projects.milestone_billed` | 422 | `PUT/DELETE /api/projects/{project}/milestones/{milestone}` | A billed milestone can no longer be changed or deleted. |
| `projects.nothing_to_bill` | 422 | `POST /api/projects/{project}/bill` | There are no billable items for this project. |
| `projects.customer_required` | 422 | `POST /api/projects/{project}/bill` | The project has no customer, so it cannot be billed. |
| `projects.not_billable` | 422 | `POST /api/projects/{project}/bill` | This project cannot be billed (cancelled or internal). |
| `projects.fiscal_year_missing` | 422 | `POST /api/projects/{project}/bill`, `POST /api/projects/{project}/revenue-recognitions` | No open fiscal year covers the selected date. |
| `business_health_check.fiscal_year_missing` | 422 | `POST /api/business-health-checks` | No fiscal year covers the selected period. |
| `projects.currency_not_supported` | 422 | `POST /api/projects/{project}/bill`, `POST /api/projects/{project}/revenue-recognitions` | Only projects in the base currency (IDR) can be billed or recognized. |
| `projects.tax_group_unsupported` | 422 | `POST /api/projects/{project}/bill` | The selected tax group cannot be applied to a project invoice (withholding or inconsistent tax lines). |
| `project_timesheet.overlaps_approved_leave` | 422 | `POST`/`PUT /api/project-timesheets` (jam dicatat pada tanggal cuti disetujui) | Hours cannot be logged on :date: the employee has approved leave on that date. |
| `project_timesheet.not_editable` | 422 | `PUT /api/project-timesheets/{project_timesheet}` | Only draft or rejected timesheets can be changed. |
| `project_timesheet.no_entries` | 422 | `POST /api/project-timesheets/{project_timesheet}/submit` | The timesheet has no entries to submit. |
| `project_timesheet.not_draft` | 422 | `DELETE /api/project-timesheets/{project_timesheet}` | Only draft timesheets can be deleted. |
| `project_timesheet.not_submitted` | 422 | `POST /api/project-timesheets/{project_timesheet}/approve`, `.../reject` | Only submitted timesheets can be approved or rejected. |
| `project_timesheet.approval_flow_active` | 422 | `POST /api/project-timesheets/{project_timesheet}/approve`, `.../reject` (alur persetujuan aktif) | An approval flow is running for this timesheet; decide it through the approval inbox. |
| `project_labor.not_approved` | 422 | `POST /api/project-timesheets/{projectTimesheet}/absorb-labor` | Only approved timesheets can be absorbed into project cost. |
| `project_labor.invalid_accounts` | 422 | `POST /api/project-timesheets/{projectTimesheet}/absorb-labor` | The project direct cost account must be an expense account different from the labor absorption account. |
| `project_labor.already_absorbed` | 422 | `POST /api/project-timesheets/{projectTimesheet}/absorb-labor` | Labor cost for this timesheet has already been absorbed into project cost. |
| `project_labor.nothing_to_absorb` | 422 | `POST /api/project-timesheets/{projectTimesheet}/absorb-labor` | This timesheet has no labor cost to absorb. |
| `project_profitability.invalid_filter` | 422 | `GET /api/reports/project-profitability`, `GET /api/projects/{project}/profitability` | The profitability filter is invalid. |
| `project_revenue.not_recognizable` | 422 | `POST /api/projects/{project}/revenue-recognitions` | Revenue cannot be recognized for a cancelled or internal project. |
| `project_revenue.invalid_estimate` | 422 | `POST /api/projects/{project}/revenue-recognitions` | The estimated total cost must be greater than zero. |
| `project_revenue.period_already_recognized` | 422 | `POST /api/projects/{project}/revenue-recognitions` | Revenue for this period (or a later one) has already been recognized. |
| `project_revenue.nothing_to_recognize` | 422 | `POST /api/projects/{project}/revenue-recognitions` | There is no additional revenue to recognize for this period. |
| `project_revenue.draft_invoice_pending` | 422 | `POST /api/projects/{project}/revenue-recognitions` | Revenue cannot be recognized while the project has draft invoices that are not yet posted. |
| `manufacturing.bom_cycle_detected` | 422 | `POST /api/boms`, `PUT /api/boms/{bom}`, `POST /api/boms/{bom}/versions/{version}/activate`, `POST /api/boms/{bom}/versions/{version}/clone`, `GET /api/boms/{bom}/explode` | A BOM cannot contain itself directly or indirectly (circular reference). |
| `manufacturing.bom_depth_exceeded` | 422 | `POST /api/boms`, `PUT /api/boms/{bom}`, `POST /api/boms/{bom}/versions/{version}/activate`, `POST /api/boms/{bom}/versions/{version}/clone`, `GET /api/boms/{bom}/explode` | The BOM structure is deeper than the 10 level limit. |
| `manufacturing.bom_no_active_version` | 422 | `GET /api/boms/{bom}/explode` | This BOM has no active version to explode. |
| `manufacturing.bom_invalid_yield` | 422 | `GET /api/boms/{bom}/explode` | The BOM version yield quantity must be greater than zero. |
| `manufacturing.bom_product_already_has_bom` | 422 | `POST /api/boms` | This finished product already has a BOM. Add a new version instead. |
| `manufacturing.bom_code_duplicate` | 422 | `POST /api/boms`, `PUT /api/boms/{bom}` | A BOM with this code already exists. (field `code`) |
| `manufacturing.bom_no_draft_version` | 422 | `PUT /api/boms/{bom}` | There is no draft version to edit. Clone a version first. |
| `manufacturing.bom_version_locked` | 422 | `PUT /api/boms/{bom}` | Only draft BOM versions can be edited. |
| `manufacturing.bom_version_empty` | 422 | `POST /api/boms/{bom}/versions/{version}/activate` | A BOM version without components cannot be activated. |
| `manufacturing.bom_active_locked` | 422 | `DELETE /api/boms/{bom}` | A BOM with an active version cannot be deleted. Deactivate or archive it first. |
| `manufacturing.bom_in_use` | 422 | `DELETE /api/boms/{bom}` | This BOM is used by production orders and cannot be deleted. |
| `manufacturing.bom_version_not_found` | 404 | `PUT /api/boms/{bom}`, `POST /api/boms/{bom}/versions/{version}/{activate,archive,clone}`, `GET /api/boms/{bom}/explode` | The BOM version was not found. |
| `manufacturing.production_order_no_bom` | 422 | `POST /api/production-orders` | No active BOM version is available for this product. Choose a BOM version or supply the material items manually. |
| `manufacturing.production_order_no_items` | 422 | `POST /api/production-orders/{productionOrder}/submit`, `POST /api/production-orders/{productionOrder}/release` | A production order without material items cannot be submitted or released. |
| `manufacturing.production_order_not_draft` | 422 | `PUT/DELETE /api/production-orders/{productionOrder}`, `POST /api/production-orders/{productionOrder}/{submit,release}` | Only draft production orders can be changed, submitted, or released. |
| `manufacturing.production_order_submitted_locked` | 422 | `PUT/DELETE /api/production-orders/{productionOrder}`, `POST /api/production-orders/{productionOrder}/submit` | A submitted production order can no longer be edited or deleted. |
| `manufacturing.production_order_pending_approval` | 422 | `POST /api/production-orders/{productionOrder}/release` | This production order is waiting for approval and cannot be released directly. |
| `manufacturing.production_order_approval_required` | 422 | `POST /api/production-orders/{productionOrder}/release` | An approval flow is configured for production orders. Release happens through the approval. |
| `manufacturing.production_order_not_cancellable` | 422 | `POST /api/production-orders/{productionOrder}/cancel` | Only draft or released production orders can be cancelled. |
| `manufacturing.production_order_not_released` | 422 | `POST /api/production-orders/{productionOrder}/issue` | Only released production orders can issue materials. |
| `manufacturing.production_order_not_in_progress` | 422 | `POST /api/production-orders/{productionOrder}/complete` | Only in-progress production orders can be completed. |
| `manufacturing.production_order_not_reversible` | 422 | `POST /api/production-orders/{productionOrder}/reverse` | Only in-progress or completed production orders can be reversed. |
| `manufacturing.production_order_date_before_start` | 422 | `POST /api/production-orders/{productionOrder}/{complete,reverse}` | The date must not be before the actual start or end date of the production order. |
| `manufacturing.production_order_invalid_output` | 422 | `POST /api/production-orders/{productionOrder}/complete` | Completed quantity must be greater than zero, and scrap and overhead must not be negative. |
| `manufacturing.production_order_no_target_warehouse` | 422 | `POST /api/production-orders/{productionOrder}/complete` | Set a target warehouse on the production order before completing it. |
| `manufacturing.production_order_no_source_warehouse` | 422 | `POST /api/production-orders/{productionOrder}/issue` | A material line has no warehouse and the production order has no source warehouse. |
| `manufacturing.production_order_nothing_to_consume` | 422 | `POST /api/production-orders/{productionOrder}/issue` | There is no material quantity to issue for this production order. |
| `manufacturing.production_order_cost_overflow` | 422 | `POST /api/production-orders/{productionOrder}/{issue,complete}` | Cost value is too large to be posted for this production order. |
| `manufacturing.production_order_warehouse_mismatch` | 422 | `POST /api/production-orders/{productionOrder}/{issue,complete}` | Warehouse must belong to the branch and company of the production order. |
| `approval.self_approval_forbidden` | 403 | `POST /api/my-approvals/{approvalRequest}/approve` | You cannot approve a document you submitted or that is restricted for your account. |
| `approval_delegation_api.delegator_forbidden` | 403 | `POST /api/approval-delegations`, `PUT /api/approval-delegations/{approval_delegation}` | You may only manage approval delegations where you are the delegator. |
| `subscription.not_editable` | 422 | `PUT /api/subscriptions/{subscription}` | Only draft subscriptions can be edited. |
| `subscription.not_deletable` | 422 | `DELETE /api/subscriptions/{subscription}` | Only draft subscriptions can be deleted. |
| `subscription.has_billing_records` | 422 | `DELETE /api/subscriptions/{subscription}` | This subscription already has billing records and cannot be deleted. |
| `subscription.invalid_transition` | 422 | `POST /api/subscriptions/{subscription}/activate`, `.../pause`, `.../resume`, `.../cancel`, `.../change-plan`, `.../preview-proration` | This action is not allowed for the current subscription status. |
| `subscription.same_plan` | 422 | `POST /api/subscriptions/{subscription}/change-plan`, `.../preview-proration` | The new plan must be different from the current plan. |
| `subscription.effective_date_out_of_cycle` | 422 | `POST /api/subscriptions/{subscription}/change-plan`, `.../preview-proration` | The effective date must fall within the current billing cycle. |
| `subscription.currency_mismatch` | 422 | `POST /api/subscriptions/{subscription}/change-plan`, `.../preview-proration` | The new plan must use the same currency as the current plan. |
| `subscription.interval_mismatch` | 422 | `POST /api/subscriptions/{subscription}/change-plan`, `.../preview-proration` | The new plan must use the same billing interval as the current plan. |
| `subscription_billing.not_billable` | 422 | `POST /api/subscription-billing-records/{billingRecord}/retry` | Only active or trial subscriptions can be billed. |
| `subscription_billing.nothing_to_bill` | 422 | `POST /api/subscription-billing-records/{billingRecord}/retry` | This subscription has no remaining period to bill. |
| `subscription_billing.not_retryable` | 422 | `POST /api/subscription-billing-records/{billingRecord}/retry` | This billing record cannot be retried. |
| `subscription_billing.fiscal_year_missing` | 422 | `POST /api/subscription-billing-runs/execute`, `POST /api/subscription-billing-records/{billingRecord}/retry`, `POST /api/subscription-revenue-schedules/recognize` | No open fiscal year covers :date. |
| `subscription_billing.tax_inclusive_unsupported` | 422 | `POST /api/subscription-billing-runs/execute`, `POST /api/subscription-billing-records/{billingRecord}/retry` | Tax-inclusive VAT rules are not supported for subscription plans. |
| `subscription.branch_required` | 422 | `POST /api/subscription-billing-runs/execute`, `POST /api/subscription-billing-records/{billingRecord}/retry` (langganan tanpa cabang) | The branch is required. |
| `concurrency.conflict` | 409 | `POST /api/subscription-billing-runs/execute`, `POST /api/subscription-billing-records/{billingRecord}/retry` (penagihan periode yang sama sedang diproses) | The data is being processed by another user. Reload the page and try again. |
| `manufacturing.mrp_branch_required` | 422 | `POST /api/mrp-runs/{mrpRun}/generate` | The warehouse of this MRP line has no branch, so a draft document cannot be created. Assign a branch to the warehouse first. |
| `manufacturing.work_center_not_found` | 422 | `POST /api/bom-routings`, `PUT /api/bom-routings/{bomRouting}` | The selected work center was not found in this company. (field `operations.*.work_center_id`) |
| `manufacturing.work_center_inactive` | 422 | `POST /api/bom-routings`, `PUT /api/bom-routings/{bomRouting}` | The selected work center is inactive and cannot be used in a routing. |
| `manufacturing.work_center_in_use` | 422 | `DELETE /api/work-centers/{workCenter}` | This work center is used by BOM routing operations and cannot be deleted. |
| `manufacturing.bill_of_material_not_found` | 422 | `POST /api/bom-routings` | The selected BOM line was not found in this company. (field `bill_of_material_id`) |
| `manufacturing.bom_routing_in_use` | 422 | `PUT /api/boms/{bom}`, `DELETE /api/boms/{bom}` | This BOM is used by a routing and cannot be changed or deleted. |
| `manufacturing.bom_version_must_be_active` | 422 | `POST /api/bom-routings`, `PUT /api/bom-routings/{bomRouting}` | Only an active BOM version can have a routing. (field `bill_of_material_id`) |
| `manufacturing.scope_mismatch` | 422 | `POST /api/bom-routings`, `PUT /api/bom-routings/{bomRouting}` | The selected record belongs to a different branch. (field `bill_of_material_id`) |
| `company.has_work_centers` | 422 | `DELETE /api/companies/{company}` | This company still has work centers and cannot be deleted. |
| `company.has_bom_routings` | 422 | `DELETE /api/companies/{company}` | This company still has BOM routings and cannot be deleted. |
| `company.has_depreciation_runs` | 422 | `DELETE /api/companies/{company}` | This company still has asset depreciation runs and cannot be deleted. |
| `company.has_budgets` | 422 | `DELETE /api/companies/{company}` | This company still has budgets and cannot be deleted. |
| `company.has_master_data` | 422 | `DELETE /api/companies/{company}` | This company still has products, assets, customers, suppliers, or tax groups and cannot be deleted. |
| `asset_movements.asset_deleted` | 422 | `DELETE /api/asset-movements/{asset_movement}` (asetnya sudah dihapus) | The asset of this movement has been deleted, so its history cannot be deleted. |
| `branch.has_work_centers` | 422 | `DELETE /api/branches/{branch}` | This branch still has work centers and cannot be deleted. |
| `branch.has_shift_patterns` | 422 | `DELETE /api/branches/{branch}` | This branch still has shift patterns and cannot be deleted. |
| `branch.has_shift_swap_requests` | 422 | `DELETE /api/branches/{branch}` | This branch still has shift swap requests and cannot be deleted. |
| `intercompany.same_company_not_allowed` | 422 | `POST /api/intercompany-transactions`, `PUT /api/intercompany-transactions/{intercompany_transaction}` | Source and target company must be different. Use inter-branch clearing for transfers within one company. |
| `intercompany.company_inactive` | 422 | `POST`/`PUT /api/intercompany-transactions` | Both the source and target company must exist and be active. |
| `intercompany.currency_inactive` | 422 | `POST`/`PUT /api/intercompany-transactions` | The selected currency is not active. |
| `intercompany.branch_company_mismatch` | 422 | `POST`/`PUT /api/intercompany-transactions` | The selected branch does not belong to the chosen company. |
| `intercompany.counterpart_account_required` | 422 | `POST`/`PUT /api/intercompany-transactions` | Loan and transfer transactions require a counterpart account for both companies. |
| `intercompany.counterpart_account_invalid` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/post` | The counterpart account must be an active postable account in the applicable chart of accounts. |
| `intercompany.not_draft` | 422 | `PUT`/`DELETE /api/intercompany-transactions/{intercompany_transaction}`, `POST .../submit` | Only draft intercompany transactions can be edited, submitted, or deleted. |
| `intercompany.not_pending_approval` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/approve` | Only intercompany transactions pending approval can be approved. |
| `intercompany.not_approved` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/post` | Only approved intercompany transactions can be posted. |
| `intercompany.not_posted` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/reverse` | Only posted intercompany transactions can be reversed. |
| `intercompany.not_cancellable` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/cancel` | Only draft, pending, or approved intercompany transactions can be cancelled. |
| `intercompany.approval_flow_active` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/approve` | This transaction is still in an approval flow. Complete the flow instead. |
| `intercompany.counterpart_account_is_control` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/post` | The counterpart account must not be an intercompany control account (receivable/payable). |
| `intercompany.converted_amount_invalid` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/post` | The converted amount must be greater than zero. Check the exchange rate. |
| `intercompany.reversal_date_before_transaction` | 422 | `POST /api/intercompany-transactions/{intercompany_transaction}/reverse` | The reversal date cannot be earlier than the transaction date. |
| `intercompany.in_use` | 422 | `DELETE /api/companies/{company}`, `DELETE /api/branches/{branch}`, `DELETE /api/accounts/{account}` | This record is referenced by intercompany transactions and cannot be deleted. |
| `intercompany.elimination_rule_duplicate` | 422 | `POST /api/intercompany-elimination-rules`, `PUT /api/intercompany-elimination-rules/{intercompany_elimination_rule}` | An elimination rule with the same source account, target account, and rule type already exists. |
| `consolidation.exchange_rate_missing` | 422 | `POST /api/consolidation-runs` | No commercial exchange rate is available on or before the as-of date; add a rate or supply an explicit override. |
| `consolidation.functional_currency_missing` | 422 | `POST /api/consolidation-runs` | A company in the group has no functional (base) currency configured. |
| `consolidation.parent_company_inactive` | 422 | `POST /api/consolidation-runs` | The parent company must be active. |
| `consolidation.reporting_currency_inactive` | 422 | `POST /api/consolidation-runs` | The reporting currency must be active. |
| `consolidation.as_of_date_outside_fiscal_year` | 422 | `POST /api/consolidation-runs` | The as-of date must fall within the selected fiscal year. |
| `consolidation.run_already_exists` | 422 | `POST /api/consolidation-runs` | A run for this parent company, fiscal year, as-of date, and reporting currency already exists. |
| `consolidation.elimination_not_manual` | 422 | `DELETE /api/consolidation-runs/{consolidation_run}/eliminations/{elimination}` | Automatic eliminations cannot be deleted. |
| `consolidation.run_locked` | 422 | `POST .../recompute`, `POST`/`DELETE .../eliminations`, `POST .../lock` on `/api/consolidation-runs/{consolidation_run}` | This consolidation run is locked and can no longer be changed. |
| `business_health_check.fiscal_year_missing` | 422 | `POST /api/business-health-checks` | No fiscal year covers the selected period. Create the fiscal year before running a business health check. |
| `pos.token_scope_restricted` | 403 | Seluruh `/api/*` umum bila dipanggil dengan token aplikasi kasir (`pos:operate` / `pos_terminal_id`), kecuali `/api/pos/v1/*` dan `/api/uploads*` ber-purpose `pos_payment_proof` | This token is restricted to the POS cashier app and cannot access this resource. |
| `pos.terminal_inactive` | 403 | `/api/pos/v1/*`, `POST /api/pos/v1/auth/authorize` | This POS terminal is inactive. |
| `pos.terminal_access_denied` | 403 | `/api/pos/v1/*`, `POST /api/pos/v1/auth/authorize`, `POST /api/pos/v1/auth/exchange` | You do not have access to operate this POS terminal. |
| `pos.pkce_invalid` | 401 | `POST /api/pos/v1/auth/authorize`, `POST /api/pos/v1/auth/exchange` | The POS sign-in session is invalid, expired, or already used. |
| `pos.unsynced_logout_requires_supervisor` | 403 | `POST /api/pos/v1/auth/logout` | Unsynced transactions are pending. A different supervisor must authorize this sign-out. |
| `pos.device_already_bound` | 409 | `POST /api/pos/v1/device-info` | This terminal is already bound to a different device, or this device is already bound to another terminal. |
| `pos.shift_not_open` | 409 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/cash-movements` | There is no open cashier shift on this POS terminal. Open a shift first. |
| `pos.order_not_open_bill` | 409 | `PATCH /api/pos/v1/orders/{posOrder}`, `POST /api/pos/v1/orders/{posOrder}/payments` | Only open bills without recorded payments can be changed. |
| `pos.payment_proof_required` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | This POS terminal requires a payment proof for non-cash payments. Upload it or defer the upload. |
| `pos.payment_gateway_not_configured` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | This POS terminal has no active payment gateway configuration. |
| `pos.qris_dynamic_initiate_single` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | Dynamic QRIS must be initiated through `initiate_only` with exactly one `qris_dynamic` payment. |
| `pos.customer_required_for_qris` | 422 | `POST /api/pos/v1/orders/{posOrder}/payments` | A customer is required to create a dynamic QRIS payment instruction. |
| `pos.payment_exceeds_remaining` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | A non-cash payment exceeds the remaining amount due. |
| `pos.insufficient_online_stock` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | Online stock at this POS warehouse is insufficient to complete the order. |
| `pos.no_open_posting_period` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments`, `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | No open fiscal period is available for the POS order posting date. |
| `pos.shift_not_open` | 409 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | There is no open cashier shift on this POS terminal. Open a shift first. |
| `pos.resource_not_found` | 404 | `GET\|PATCH /api/pos/v1/orders/{posOrder}`, `GET /api/pos/v1/orders/{posOrder}/receipt`, `GET /api/pos/v1/orders/{posOrder}/payment-status`, `POST /api/pos/v1/payments/{posPayment}/proof` | The POS order or payment was not found for this company and branch. |
| `pos.stock_variance_already_resolved` | 409 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | This stock variance has already been reconciled. |
| `pos.variance_replenishment_stock_insufficient` | 422 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | Physical stock, lots, or serials at the POS warehouse are still insufficient to reconcile this variance. |
| `pos.stock_variance_counter_account_invalid` | 422 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | The counter account is invalid, not postable, or the same as the POS inventory shortage clearing account. |
| `pos.stock_variance_order_not_reconcilable` | 409 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | A voided or cancelled POS order cannot be reconciled. |
| `pos.order_not_voidable` | 409 | `POST /api/pos/v1/orders/{posOrder}/cancel` | Only open bills or completed orders can be cancelled or voided. Completed orders with a tax invoice, CoreTax export, or a closed posting period must be refunded via Nota Retur instead. |
| `pos.order_not_refundable` | 409 | `POST /api/pos/v1/orders/{posOrder}/refunds` | Only completed orders can be refunded. |
| `pos.order_already_refunded` | 409 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | This order already has a refund or has been fully refunded. |
| `pos.refund_exceeds_order` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund quantity or amount exceeds the original order. |
| `pos.refund_item_not_found` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund item does not belong to this order. |
| `pos.refund_mode_invalid` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund mode must be cash or product_return. |
| `pos.idempotency_key_conflict` | 409 | `POST /api/pos/v1/orders/{posOrder}/refunds` | This idempotency key was already used for another POS order. |
| `pos.void_refund_self_approval_forbidden` | 403 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | You cannot approve a void or refund for your own transaction. A different supervisor is required. |
| `pos.void_refund_supervisor_unauthorized` | 403 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | The supervisor credentials are invalid or the supervisor lacks void/refund approval access for this terminal. |
| `pos.shift_already_open` | 409 | `POST /api/pos/v1/shifts` | This POS terminal still has an open shift. Close it before opening a new shift. |
| `pos.shift_already_closed` | 409 | `PATCH /api/pos/v1/shifts/{posShift}` | This POS shift is already closed. Replay the original closing request to retry idempotently. |
| `pos.idempotency_key_conflict` | 409 | `POST /api/pos/v1/shifts`, `POST /api/pos/v1/cash-movements` | This idempotency key is already used by a different POS shift or cash movement. |
| `pos.amount_invalid` | 422 | `POST /api/pos/v1/shifts`, `POST /api/pos/v1/cash-movements`, `PATCH /api/pos/v1/shifts/{posShift}` | The amount must be a plain decimal greater than zero with at most 16 integer digits and 2 decimal places. |
| `pos.account_mapping_missing` | 422 | `POST /api/pos/v1/shifts`, `POST /api/pos/v1/cash-movements`, `PATCH /api/pos/v1/shifts/{posShift}` | A POS cash account has no active leaf counterpart in the COA effective on the posting date. |
| `pos.posting_period_unavailable` | 422 | `POST /api/pos/v1/shifts`, `POST /api/pos/v1/cash-movements`, `PATCH /api/pos/v1/shifts/{posShift}` | No open fiscal period with an active COA is available for the POS posting date. |
| `pos.variance_self_approval_forbidden` | 403 | `PATCH /api/pos/v1/shifts/{posShift}` | A cashier cannot approve their own cash variance; a different authorized supervisor is required. |
| `pos.variance_supervisor_unauthorized` | 403 | `PATCH /api/pos/v1/shifts/{posShift}` | The supervisor credentials, permission, or branch access are not valid for this cash variance approval. |
| `pos.variance_supervisor_throttled` | 429 | `PATCH /api/pos/v1/shifts/{posShift}` | Too many supervisor approval attempts for this cash variance. Try again later. |
| `pos.counter_account_equals_drawer` | 422 | `POST /api/pos/v1/shifts`, `POST /api/pos/v1/cash-movements`, `PATCH /api/pos/v1/shifts/{posShift}` | The counter account must differ from the POS cash drawer account. |
| `pos.shift_not_open` | 409 | `POST /api/pos/v1/cash-movements` | The POS shift is not open, so cash movements cannot be recorded. |
| `pos.shift_not_open` | 409 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | There is no open cashier shift on this POS terminal. Open a shift first. |
| `pos.order_not_open_bill` | 409 | `PATCH /api/pos/v1/orders/{posOrder}`, `POST /api/pos/v1/orders/{posOrder}/payments` | Only open bills without recorded payments can be changed. |
| `pos.payment_proof_required` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | This POS terminal requires a payment proof for non-cash payments. Upload it or defer the upload. |
| `pos.payment_gateway_not_configured` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | This POS terminal has no active payment gateway configuration. |
| `pos.qris_dynamic_initiate_single` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | Dynamic QRIS must be initiated through `initiate_only` with exactly one `qris_dynamic` payment. |
| `pos.customer_required_for_qris` | 422 | `POST /api/pos/v1/orders/{posOrder}/payments` | A customer is required to create a dynamic QRIS payment instruction. |
| `pos.payment_exceeds_remaining` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | A non-cash payment exceeds the remaining amount due. |
| `pos.insufficient_online_stock` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments` | Online stock at this POS warehouse is insufficient to complete the order. |
| `pos.no_open_posting_period` | 422 | `POST /api/pos/v1/orders`, `POST /api/pos/v1/orders/{posOrder}/payments`, `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | No open fiscal period is available for the POS order posting date. |
| `pos.resource_not_found` | 404 | `GET\|PATCH /api/pos/v1/orders/{posOrder}`, `GET /api/pos/v1/orders/{posOrder}/receipt`, `GET /api/pos/v1/orders/{posOrder}/payment-status`, `POST /api/pos/v1/payments/{posPayment}/proof` | The POS order or payment was not found for this company and branch. |
| `pos.order_not_voidable` | 409 | `POST /api/pos/v1/orders/{posOrder}/cancel` | Only open bills or completed orders can be cancelled or voided. Completed orders with a tax invoice, CoreTax export, or a closed posting period must be refunded via Nota Retur instead. |
| `pos.order_not_refundable` | 409 | `POST /api/pos/v1/orders/{posOrder}/refunds` | Only completed orders can be refunded. |
| `pos.order_already_refunded` | 409 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | This order already has a refund or has been fully refunded. |
| `pos.refund_exceeds_order` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund quantity or amount exceeds the original order. |
| `pos.refund_item_not_found` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund item does not belong to this order. |
| `pos.refund_mode_invalid` | 422 | `POST /api/pos/v1/orders/{posOrder}/refunds` | The refund mode must be cash or product_return. |
| `pos.idempotency_key_conflict` | 409 | `POST /api/pos/v1/orders/{posOrder}/refunds` | This idempotency key was already used for another POS order. |
| `pos.void_refund_self_approval_forbidden` | 403 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | You cannot approve a void or refund for your own transaction. A different supervisor is required. |
| `pos.void_refund_supervisor_unauthorized` | 403 | `POST /api/pos/v1/orders/{posOrder}/cancel`, `POST /api/pos/v1/orders/{posOrder}/refunds` | The supervisor credentials are invalid or the supervisor lacks void/refund approval access for this terminal. |
| `pos.stock_variance_already_resolved` | 409 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | This stock variance has already been reconciled. |
| `pos.variance_replenishment_stock_insufficient` | 422 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | Physical stock, lots, or serials at the POS warehouse are still insufficient to reconcile this variance. |
| `pos.stock_variance_counter_account_invalid` | 422 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | The counter account is invalid, not postable, or the same as the POS inventory shortage clearing account. |
| `pos.stock_variance_order_not_reconcilable` | 409 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | A voided or cancelled POS order cannot be reconciled. |
| `pos.terminal_in_use` | 422 | `DELETE /api/pos/terminals/{posTerminal}` | This POS terminal already has shifts or orders and cannot be deleted. Deactivate it instead. |
| `pos.shift_not_closing_review` | 409 | `POST /api/pos/shifts/{posShift}/approve-variance` | Only a POS shift awaiting variance review can be approved. |
| `pos.terminal_has_active_shift` | 422 | `PUT /api/pos/terminals/{posTerminal}` | This POS terminal still has an open or closing-review shift. Close the shift before changing its branch, warehouse, or cash drawer account. |
| `pos.warehouse_branch_mismatch` | 422 | `POST /api/pos/terminals`, `PUT /api/pos/terminals/{posTerminal}` | The selected warehouse does not belong to the terminal branch. |
| `portal.disabled` | 403 | `POST /api/portal/v1/auth/login`, seluruh `/api/portal/v1/*` | Portal access is disabled for this installation. |
| `portal.resource_not_found` | 404 | Seluruh endpoint resource `/api/portal/v1/customer/*` dan `/api/portal/v1/vendor/*` | The requested portal record was not found. |
| `portal.payment_gateway_unavailable` | 422 | `POST /api/portal/v1/customer/invoices/{invoiceUlid}/pay` | Online payment is not available for this company. |
| `portal.tax_invoice_not_available` | 422 | `GET /api/portal/v1/customer/invoices/{invoiceUlid}/tax-invoice` | A tax invoice is not yet available for this invoice. |
| `portal.invalid_credentials` | 401 | `POST /api/portal/v1/auth/login` | Invalid portal credentials. |
| `portal.account_inactive` | 403 | `POST /api/portal/v1/auth/login`, seluruh `/api/portal/v1/*` | This portal account is inactive. |
| `portal.external_account_required` | 403 | seluruh `/api/portal/v1/*` | This endpoint requires an external portal account. |
| `portal.type_mismatch` | 403 | seluruh `/api/portal/v1/*` | The portal token does not match the required portal type. |
| `portal.token_scope_restricted` | 403 | Seluruh `/api/*` internal dan `/api/pos/v1/*` bila dipanggil dengan token portal | This token is restricted to the external portal and cannot access this resource. |
| `portal.resource_not_found` | 404 | `GET /api/portal/v1/customer/*` | The requested portal record was not found. |
| `portal.tax_invoice_not_available` | 404 | `GET /api/portal/v1/customer/invoices/{invoiceUlid}/tax-invoice` | A tax invoice is not yet available for this invoice. |
| `portal.payment_gateway_unavailable` | 422 | `POST /api/portal/v1/customer/invoices/{invoiceUlid}/pay` | Online payment is not available for this company. |
| `pos.stock_variance_order_not_reconcilable` | 409 | `POST /api/pos/stock-variances/{posStockVariance}/reconcile` | A voided or cancelled POS order cannot be reconciled. |
| `wms.putaway_rule_not_found` | 422 | `POST /api/warehouses/{warehouse}/putaway-recommendations` | No active putaway rule matches this product in the selected warehouse. |
| `wms.putaway_no_capacity` | 422 | `POST /api/warehouses/{warehouse}/putaway-recommendations` | No putaway bin currently satisfies the capacity and storage constraints for this quantity. |
| `wms.putaway_lot_mismatch` | 422 | `POST /api/warehouses/{warehouse}/putaway-recommendations` | The selected lot does not belong to the selected product and warehouse. |
| `wms.putaway_rule_scope_mismatch` | 422 | `POST /api/warehouse-putaway-rules`, `PUT /api/warehouse-putaway-rules/{warehousePutawayRule}` | The selected zone, product, or category does not belong to the same company, warehouse, and product category. |
| `wms.warehouse_has_putaway_rules` | 422 | `DELETE /api/warehouses/{warehouse}` | This warehouse still has directed putaway rules and cannot be deleted. |
| `company.has_putaway_rules` | 422 | `DELETE /api/companies/{company}` | This company still has directed putaway rules and cannot be deleted. |
| `wms.product_has_putaway_rules` | 422 | `DELETE /api/products/{product}` | This product still has directed putaway rules and cannot be deleted. |
| `wms.product_category_has_putaway_rules` | 422 | `DELETE /api/product-categories/{productCategory}` | This product category still has directed putaway rules and cannot be deleted. |
| `customer.has_portal_accounts` | 422 | `DELETE /api/customers/{customer}` | This customer still has a portal account and cannot be deleted. |
| `supplier.has_portal_accounts` | 422 | `DELETE /api/suppliers/{supplier}` | This supplier still has a portal account and cannot be deleted. |

| `qc.scope_mismatch` | 422 | `POST/PUT /api/qc-inspection-plans`, `POST/PUT /api/qc-inspections` | The selected branch, product, category, lot, or inspection plan does not belong to the active company or your branch. |
| `qc.source_mismatch` | 422 | `POST/PUT /api/qc-inspections` | The source document does not belong to the same company and branch as this inspection. |
| `qc.quantity_invariant_violated` | 422 | `POST /api/qc-inspections/{qcInspection}/record`, `POST/PUT /api/qc-inspections` | The sum of passed and failed quantities cannot exceed the inspected quantity. |
| `qc.invalid_status_transition` | 422 | `POST /api/qc-inspections/{qcInspection}/record` | This inspection status transition is not allowed. |
| `qc.plan_code_duplicate` | 422 | `POST/PUT /api/qc-inspection-plans` | This QC inspection plan code is already used in this company. |
| `qc.inspection_number_duplicate` | 422 | `POST/PUT /api/qc-inspections` | This inspection number is already used in this company. |
| `qc.plan_in_use` | 422 | `DELETE /api/qc-inspection-plans/{qcInspectionPlan}` | This QC inspection plan is still referenced by inspection records and cannot be deleted. |
| `qc.product_in_use` | 422 | `DELETE /api/products/{product}` | This product is still referenced by QC inspection records and cannot be deleted. |
| `qc.product_category_in_use` | 422 | `DELETE /api/product-categories/{productCategory}` | This product category is still referenced by QC inspection plans and cannot be deleted. |
| `qc.branch_in_use` | 422 | `DELETE /api/branches/{branch}` | This branch is still referenced by QC inspection records and cannot be deleted. |
| `qc.company_in_use` | 422 | `DELETE /api/companies/{company}` | This company is still referenced by QC inspection records and cannot be deleted. |

| `qc.invalid_lot_transition` | 422 | `POST /api/product-lots/{productLot}/quarantine`, `/release`, `/reject` | Lot status cannot change from :from to :to. |
| `qc.inspection_in_use` | 422 | `DELETE /api/qc-inspections/{qcInspection}` | This inspection is still referenced by lot dispositions and cannot be deleted. |
| `wms.lot_rejected` | 422 | `AllocateStockLotsService` (stock picking FEFO/FIFO) | The selected lot has been rejected and cannot be used. |

## Subkontrak manufaktur (T6B-PR5, #1343)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `manufacturing.subcontract_order_not_editable` | 422 | `PUT /api/subcontract-orders/{subcontractOrder}` | Only draft subcontract orders can be edited. |
| `manufacturing.subcontract_order_not_releasable` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/release` | Only draft subcontract orders can be issued. |
| `manufacturing.subcontract_order_not_issuable` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/issue` | Only issued or in-progress subcontract orders can have components issued. |
| `manufacturing.subcontract_order_not_receivable` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/receive` | Only in-progress subcontract orders can receive finished goods. |
| `manufacturing.subcontract_order_not_cancellable` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/cancel` | Only draft or issued subcontract orders can be cancelled. |
| `manufacturing.subcontract_order_no_items` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/release` | A subcontract order without items cannot be issued to the supplier. |
| `manufacturing.subcontract_order_invalid_status_transition` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/{release,issue,cancel}` | The requested subcontract order status transition is not allowed. |
| `manufacturing.subcontract_order_has_items` | 422 | `DELETE /api/subcontract-orders/{subcontractOrder}` | This subcontract order still has items and cannot be deleted. |
| `manufacturing.subcontract_order_has_goods_receipts` | 422 | `DELETE /api/subcontract-orders/{subcontractOrder}` | This subcontract order already has goods receipts and cannot be deleted. |
| `manufacturing.subcontract_order_has_component_issues` | 422 | `DELETE /api/subcontract-orders/{subcontractOrder}` | This subcontract order still has component issues and cannot be deleted. |
| `manufacturing.subcontract_receipt_quantity_exceeded` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/receive` | Received and scrap quantities exceed the remaining quantity at the subcontractor. |
| `manufacturing.subcontract_receipt_item_invalid` | 422 | `POST /api/subcontract-orders/{subcontractOrder}/receive` | One or more receipt items are invalid or outside your company and branch scope. |
| `manufacturing.product_in_use` | 422 | `DELETE /api/products/{product}` | This product is used by subcontract documents and cannot be deleted. |
| `company.has_subcontract_orders` | 422 | `DELETE /api/companies/{company}` | This company still has subcontract orders and cannot be deleted. |
| `branch.has_subcontract_orders` | 422 | `DELETE /api/branches/{branch}` | This branch still has subcontract orders and cannot be deleted. |
| `supplier.has_subcontract_orders` | 422 | `DELETE /api/suppliers/{supplier}` | This supplier still has subcontract orders and cannot be deleted. |

## Guard in-use impor mutasi bank (T5B-PR8, #1300)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `bank_reconciliation.has_statement_imports` | 422 | `DELETE /api/bank-reconciliations/{bank_reconciliation}` | This bank reconciliation has statement imports and cannot be deleted. |
| `bank_reconciliation.account_locked` | 422 | `PUT /api/bank-reconciliations/{bank_reconciliation}` | The bank account cannot be changed after statement imports exist. |
| `company.has_bank_statement_imports` | 422 | `DELETE /api/companies/{company}` | This company still has bank statement imports and cannot be deleted. |
| `company.has_bank_reconciliation_rules` | 422 | `DELETE /api/companies/{company}` | This company still has bank reconciliation rules and cannot be deleted. |
| `account.has_bank_statement_imports` | 422 | `DELETE /api/accounts/{account}` | This account still has bank statement imports and cannot be deleted. |
| `bank_reconciliation.account_in_use_by_rule` | 422 | `DELETE /api/accounts/{account}` | This account is still used by a bank reconciliation rule and cannot be deleted. |
| `bank_reconciliation.already_final` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match` | Bank reconciliation is already :status. |
| `bank_reconciliation.company_mismatch` | 422 | `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match` | The journal entry line belongs to a different company than the bank reconciliation. |

Catatan: endpoint mengikuti `routes/api/*.php` (parameter route dalam `{}`); pesan en mengikuti `lang/en.json`.

## Idempotensi mutasi & konflik versi (T5C2-PR1, #1368)

Hanya aktif bila klien mengirim header `Idempotency-Key` (ULID) dan route memakai middleware `idempotent`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `idempotency.invalid_key` | 422 | Route ber-middleware `idempotent` | The Idempotency-Key header must be a valid ULID. |
| `idempotency.payload_mismatch` | 422 | Route ber-middleware `idempotent` | This Idempotency-Key was already used with a different request payload. |
| `idempotency.in_progress` | 409 | Route ber-middleware `idempotent`; endpoint tulis `/api/external/v1/*` | A request with this Idempotency-Key is still being processed. Try again shortly. |
| `idempotency.key_invalid` | 422 | Endpoint tulis `/api/external/v1/*` (header kosong / > 128 karakter / karakter kontrol) | The Idempotency-Key header must be between 1 and 128 characters and contain no control characters. |
| `idempotency.key_required` | 422 | `POST /api/external/v1/products`, `POST /api/external/v1/sales-orders` (header hilang) | The Idempotency-Key header is required for this request. |
| `idempotency.key_reused` | 409 | Endpoint tulis `/api/external/v1/*` (kunci sama, payload berbeda) | This Idempotency-Key was already used with a different request payload. |
| `stale_record.conflict` | 409 | Route update yang menerima `expected_updated_at` (helper `StaleRecordGuard`) | This record was changed by someone else since you loaded it. Reload it and review your changes. |

Catatan: `idempotency.*` dipakai middleware `EnsureIdempotentMutation` (route `idempotent`) dan `EnsureExternalApiIdempotency` (endpoint tulis API eksternal v1, Issue #2306); `stale_record.conflict` dipakai helper `App\Support\Concurrency\StaleRecordGuard` (contoh integrasi di PR ini). Mutasi Field Sales Visit (`POST/PATCH /api/field-sales/visits`, `POST /api/field-sales/visits/{visit}/photos`) juga memakai middleware `idempotent` (T5C2-PR2b, #1381).

## Penilaian kinerja & KPI (T6D-PR3, #1393)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `employee.in_use` | 422 | `DELETE /api/employees/{employee}` | This employee has performance appraisal history and cannot be deleted. |
| `performance.cycle_duplicate` | 422 | `POST /api/appraisal-cycles`, `PUT /api/appraisal-cycles/{appraisal_cycle}` | A cycle with this name and period start already exists. |
| `performance.cycle_in_use` | 422 | `DELETE /api/appraisal-cycles/{appraisal_cycle}` | This appraisal cycle still has employee appraisals and cannot be deleted. |
| `performance.cycle_closed` | 422 | `PUT /api/appraisal-cycles/{appraisal_cycle}`, `POST /api/employee-appraisals`, `PUT /api/employee-appraisals/{employee_appraisal}`, `POST /api/employee-appraisals/{employee_appraisal}/submit`, `POST /api/employee-appraisals/{employee_appraisal}/calibrate`, `POST /api/employee-appraisals/{employee_appraisal}/finalize` | This appraisal cycle is closed and can no longer be changed. |
| `performance.cycle_not_draft` | 422 | `POST /api/appraisal-cycles/{appraisal_cycle}/activate` | Only draft appraisal cycles can be activated. |
| `performance.cycle_not_active` | 422 | `POST /api/appraisal-cycles/{appraisal_cycle}/close`, `POST /api/employee-appraisals/{employee_appraisal}/finalize` | The appraisal cycle must be active for this action. |
| `performance.weight_sum_invalid` | 422 | `POST /api/appraisal-cycles/{appraisal_cycle}/activate` | The total weight of active KPI indicators must equal exactly 100 before the cycle can be activated. |
| `performance.max_score_invalid` | 422 | `POST /api/employee-appraisals/{employee_appraisal}/submit` | The maximum score of a KPI indicator must be greater than zero. |
| `performance.indicator_duplicate` | 422 | `POST /api/kpi-indicators`, `PUT /api/kpi-indicators/{kpi_indicator}` | A KPI indicator with this code already exists. |
| `performance.indicator_in_use` | 422 | `DELETE /api/kpi-indicators/{kpi_indicator}` | This KPI indicator has already been scored and cannot be deleted. |
| `performance.appraisal_duplicate` | 422 | `POST /api/employee-appraisals` | An appraisal for this employee already exists in this cycle. |
| `performance.appraisal_not_draft` | 422 | `PUT /api/employee-appraisals/{employee_appraisal}`, `DELETE /api/employee-appraisals/{employee_appraisal}` | Only draft appraisals can be changed or deleted. |
| `performance.appraisal_finalized` | 422 | `PUT /api/employee-appraisals/{employee_appraisal}`, `POST /api/employee-appraisals/{employee_appraisal}/calibrate`, `POST /api/employee-appraisals/{employee_appraisal}/submit` | A finalized appraisal is terminal and cannot be changed. |
| `performance.invalid_transition` | 422 | `POST /api/employee-appraisals/{employee_appraisal}/submit`, `POST /api/employee-appraisals/{employee_appraisal}/calibrate`, `POST /api/employee-appraisals/{employee_appraisal}/finalize` | This status transition is not allowed for the current appraisal status. |
| `performance.calibration_forbidden` | 403 | `POST /api/employee-appraisals/{employee_appraisal}/calibrate` | Only the assigned reviewer or an HR user with appraisal edit permission can calibrate this appraisal. |
| `performance.self_calibration_forbidden` | 403 | `POST /api/employee-appraisals/{employee_appraisal}/calibrate` | You cannot calibrate your own appraisal. |

## Recruitment HRM (T6D-PR1, #1391)

| error_code | HTTP | Endpoint | Message (en) |
|---|---|---|---|
| `recruitment.vacancy_in_use` | 422 | `DELETE /api/job-vacancies/{job_vacancy}` | This vacancy still has applicants and cannot be deleted. |
| `recruitment.applicant_in_use` | 422 | `DELETE /api/job-applicants/{job_applicant}` | This applicant still has job offers or a converted employee and cannot be deleted. |
| `recruitment.applicant_stage_terminal` | 422 | `POST /api/job-applicants/{job_applicant}/transition`, `PUT /api/job-applicants/{job_applicant}` | This applicant is already in a final stage (hired, rejected, or withdrawn) and can no longer change. |
| `recruitment.applicant_stage_invalid` | 422 | `POST /api/job-applicants/{job_applicant}/transition` | The applicant cannot move from :from to :to. |
| `recruitment.applicant_not_convertible` | 422 | `POST /api/job-applicants/{job_applicant}/convert` | Only applicants who have not been rejected or withdrawn can be converted to employees. |
| `recruitment.applicant_email_taken` | 422 | `POST /api/job-applicants/{job_applicant}/convert` | An employee with this email already exists. |
| `recruitment.applicant_employee_code_taken` | 422 | `POST /api/job-applicants/{job_applicant}/convert` | An employee code for this applicant already exists. Resolve the conflicting employee record first. |
| `recruitment.department_in_use` | 422 | `DELETE /api/departments/{department}` | This department is still used by job vacancies and cannot be deleted. |
| `recruitment.position_in_use` | 422 | `DELETE /api/positions/{position}` | This position is still used by job vacancies or job offers and cannot be deleted. |
| `recruitment.branch_in_use` | 422 | `DELETE /api/branches/{branch}` | This branch is still used by job vacancies or applicants and cannot be deleted. |
| `recruitment.company_in_use` | 422 | `DELETE /api/companies/{company}` | This company is still used by recruitment records and cannot be deleted. |
| `recruitment.vacancy_status_invalid` | 422 | `POST /api/job-vacancies/{job_vacancy}/transition` | The vacancy cannot move from :from to :to. |
| `recruitment.reference_invalid` | 422 | `POST/PUT /api/job-vacancies`, `POST/PUT /api/job-applicants`, `POST/PUT /api/job-offers` | The selected reference is not valid for this company. |
| `recruitment.field_prohibited` | 422 | `POST/PUT /api/job-vacancies` | This field cannot be set directly. |
| `biometric.employee_not_found` | 422 | `POST /api/biometric/attendance` | The employee code is not recognized for this device's company. |
| `biometric.employee_no_branch` | 422 | `POST /api/biometric/attendance` | This employee has no branch assigned, so attendance cannot be recorded. Assign a branch first. |
| `biometric.attendance_locked_by_payroll` | 422 | `POST /api/biometric/attendance` | This attendance day is locked by a payroll run and cannot be changed by a device punch. |
| `biometric.payload_too_large` | 422 | `POST /api/biometric/attendance` | The device payload exceeds the 4 KB limit and was rejected. |
| `biometric.employee_in_use` | 422 | `DELETE /api/employees/{employee}` | This employee has biometric punch logs and cannot be deleted. Deactivate the employee instead. |
| `biometric.device_unauthenticated` | 401 | `POST /api/biometric/attendance` | The device token is missing, invalid, or the device is inactive. |
| `biometric.serial_number_taken` | 422 | `POST /api/biometric-devices`, `PUT /api/biometric-devices/{biometric_device}` | A device with this serial number already exists for this company. |
| `biometric.device_in_use` | 422 | `DELETE /api/biometric-devices/{biometric_device}` | This device still has attendance logs and cannot be deleted. Deactivate it instead. |

## Penjadwalan shift kompleks (T6D-PR5, #1395)

Kunci pesan ada di `lang/{en,id}/shift_scheduling.json`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `shift_scheduling.pattern_in_use` | 422 | `DELETE /api/shift-patterns/{shift_pattern}` | This shift pattern is already assigned to employees and cannot be deleted. |
| `shift_scheduling.pattern_shift_invalid` | 422 | `POST /api/shift-rotations/generate` | One or more work shifts in the pattern are missing or inactive. |
| `shift_scheduling.pattern_day_duplicate` | 422 | `POST /api/shift-patterns`, `PUT /api/shift-patterns/{shift_pattern}` | Each cycle day may appear only once in the pattern. |
| `shift_scheduling.pattern_day_out_of_cycle` | 422 | `POST /api/shift-patterns`, `PUT /api/shift-patterns/{shift_pattern}` | Pattern day is greater than the cycle length. |
| `shift_scheduling.pattern_incomplete_cycle` | 422 | `POST /api/shift-patterns`, `PUT /api/shift-patterns/{shift_pattern}` | The pattern must define exactly one entry for every day of the cycle. |
| `shift_scheduling.pattern_off_day_has_shift` | 422 | `POST /api/shift-patterns`, `PUT /api/shift-patterns/{shift_pattern}` | An off day cannot have a work shift. |
| `shift_scheduling.pattern_work_day_needs_shift` | 422 | `POST /api/shift-patterns`, `PUT /api/shift-patterns/{shift_pattern}` | A work day must reference a work shift. |
| `shift_scheduling.employee_out_of_scope` | 422 | `POST /api/shift-rotations/generate` | One or more employees are not part of this company. |
| `shift_scheduling.swap_same_employee` | 422 | `POST /api/shift-swap-requests` | The requester and target employee must be different. |
| `shift_scheduling.swap_not_pending` | 422 | `POST /api/shift-swap-requests/{shift_swap_request}/approve`, `.../reject`, `DELETE /api/shift-swap-requests/{shift_swap_request}` | This shift swap request has already been decided. |
| `shift_scheduling.swap_self_approval_forbidden` | 403 | `POST /api/shift-swap-requests/{shift_swap_request}/approve`, `.../reject` | You cannot approve or reject your own shift swap request. |
| `shift_scheduling.swap_locked_by_payroll` | 422 | `POST /api/shift-swap-requests/{shift_swap_request}/approve` | The attendance for this swap date is locked by payroll. |
| `shift_scheduling.overtime_rule_duplicate` | 422 | `POST /api/overtime-rules`, `PUT /api/overtime-rules/{overtime_rule}` | An overtime rule already exists for this shift in this company. |
| `shift_scheduling.swap_duplicate_pending` | 422 | `POST /api/shift-swap-requests` | This employee already has a pending shift swap request for this date. |
| `shift_scheduling.swap_attendance_missing` | 422 | `POST /api/shift-swap-requests/{shift_swap_request}/approve` | Attendance for one of the employees on this date is missing, so the swap cannot be applied. |
| `shift_scheduling.employee_in_use` | 422 | `DELETE /api/employees/{employee}` | This employee has shift rotations or swap requests and cannot be deleted. |
| `pivot_report.invalid_definition` | 422 | `POST /api/pivot-reports/run`, `POST /api/pivot-report-definitions`, `PUT /api/pivot-report-definitions/{pivot_report_definition}` | The pivot definition uses a dataset, dimension, metric, or filter that is not allowed. |
| `pivot_report.date_range_exceeded` | 422 | `POST /api/pivot-reports/run` | The date range must be valid and no longer than 366 days. |
| `pivot_report.too_many_cells` | 422 | `POST /api/pivot-reports/run` | The pivot result has too many cells. Reduce the row or column dimensions. |
| `pivot_analytics.invalid_query` | 422 | `GET /api/analytics/pivot`, `GET /api/analytics/pivot/export` | The pivot analytics query uses a dataset, dimension, or metric that is not allowed. |
| `pivot_analytics.date_range_exceeded` | 422 | `GET /api/analytics/pivot`, `GET /api/analytics/pivot/export` | The date range must be valid and no longer than 366 days. |

Catatan: rotasi/pola/pengajuan milik perusahaan lain disembunyikan 404 (`hidesForeignCompanyRecords`); tidak ada 403 lintas perusahaan pada rute ber-ULID.

## Visual BPA Rules (T8B-BPA1, #1636)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `bpa.quota_exceeded` | 422 | `POST /api/bpa-rules`, `PUT /api/bpa-rules/{bpa_rule}` | The BPA rule quota for this company has been exceeded. |
| `bpa.invalid_condition_ast` | 422 | `POST /api/bpa-rules`, `PUT /api/bpa-rules/{bpa_rule}` | The BPA rule condition is invalid. |
| `bpa.invalid_action_config` | 422 | `POST /api/bpa-rules`, `PUT /api/bpa-rules/{bpa_rule}` | The BPA rule action configuration is invalid. |
| `bpa.unknown_event` | 422 | `POST /api/bpa-rules`, `PUT /api/bpa-rules/{bpa_rule}` | The BPA rule event is not supported. |

Kunci pesan ada di `lang/{en,id}/bpa_rules.json`.

## Omnichannel (T6C-CRM-PR3, #1454)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `omnichannel.send_failed` | 502 | `POST /api/omnichannel/conversations/{conversation}/messages` | Failed to send the omnichannel message. |

## Field kustom (T6A-PR2, #1414)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `custom_field.in_use` | 422 | `DELETE /api/custom-field-definitions/{custom_field}` | This custom field still has values and cannot be deleted. Remove the values first. |
| `custom_field.entity_unsupported` | 422 | `GET/PUT /api/custom-field-values/{entity}/{entityId}` | This entity does not support custom fields. |
| `custom_field.import_too_many_rows` | 422 | `POST /api/custom-field-definitions/import`, `POST /api/custom-field-values/import` | The file exceeds the import row limit. Split it into several files. |
| `custom_fields.circular_dependency` | 422 | `POST /api/custom-field-definitions`, `PUT /api/custom-field-definitions/{custom_field}`, `POST /api/custom-field-definitions/import` | Circular field dependency detected. |
| `custom_fields.invalid_formula` | 422 | `POST /api/custom-field-definitions`, `PUT /api/custom-field-definitions/{custom_field}` | The calculated field formula is invalid. |
| `custom_fields.disallowed_lookup_attribute` | 422 | `POST /api/custom-field-definitions`, `PUT /api/custom-field-definitions/{custom_field}` | The lookup attribute is not allowed for this entity. |
| `custom_fields.read_only_derived_field` | 422 | `PUT /api/custom-field-values/{entity}/{entityId}` | Derived custom fields cannot be written directly. |

## Field Sales Visit (T6C-FS-PR2, #1457)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `field_sales.visit_already_active` | 422 | `POST /api/field-sales/visits` | This sales user already has an active checked-in visit. |
| `field_sales.visit_not_checked_in` | 422 | `PATCH /api/field-sales/visits/{visit}` | Only a checked-in visit can be checked out. |
| `field_sales.visit_not_cancellable` | 422 | `PATCH /api/field-sales/visits/{visit}` | This visit can no longer be cancelled. |
| `field_sales.visit_not_owner` | 403 | `PATCH /api/field-sales/visits/{visit}` (check-out) | You do not own this visit. |
| `field_sales.visit_cancelled` | 422 | `POST /api/field-sales/visits/{visit}/photos` | A cancelled visit cannot accept photos. |
| `field_sales.consent_required` | 422 | `POST /api/field-sales/visits` | Location consent is required to check in. |
| `field_sales.invalid_coordinates` | 422 | `POST /api/field-sales/visits`, `PATCH /api/field-sales/visits/{visit}`, `POST /api/field-sales/visits/{visit}/photos` | The GPS coordinates or accuracy are invalid. |
| `field_sales.customer_not_found` | 422 | `POST /api/field-sales/visits` | Customer not found. |
| `field_sales.customer_branch_mismatch` | 422 | `POST /api/field-sales/visits` | The customer must belong to the same branch and company. |
| `field_sales.lead_not_found` | 422 | `POST /api/field-sales/visits` | CRM lead not found. |
| `field_sales.lead_branch_mismatch` | 422 | `POST /api/field-sales/visits` | The CRM lead must belong to the same branch and company. |
| `field_sales.cancel_reason_required` | 422 | `PATCH /api/field-sales/visits/{visit}` | A cancellation reason or note is required. |
| `field_sales.sales_user_required` | 422 | `POST /api/field-sales/visits` | A valid sales user is required for check-in. |
| `field_sales.branch_required` | 422 | `POST /api/field-sales/visits` | A branch is required for check-in. |

Kunci pesan ada di `lang/{en,id}/field_sales.json`.

## Marketplace (T6C-MKT-PR3, #1462)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `marketplace.sync_failed` | 422 | `POST /api/marketplace/connections/{connection}/sync-stock`, `.../sync-prices`, `.../sync-orders` | Marketplace sync failed: :reason |

Kunci pesan ada di `lang/{en,id}/marketplace.json`.

## Kontrabon (T7B1-PR3, #1582)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `kontrabon.not_draft` | 422 | `PUT`/`PATCH`/`DELETE /api/kontrabons/{kontrabon}` | Only draft kontrabons can be changed or deleted. |
| `kontrabon.invalid_status` | 422 | `POST /api/kontrabons/{kontrabon}/acknowledge` | This action is not allowed for the current kontrabon status. |
| `kontrabon.not_cancellable` | 422 | `POST /api/kontrabons/{kontrabon}/cancel` | This kontrabon can no longer be cancelled. |
| `kontrabon.no_documents` | 422 | `POST /api/kontrabons`, `PUT /api/kontrabons/{kontrabon}`, `POST .../acknowledge` | A kontrabon must contain at least one document. |
| `kontrabon.document_ineligible` | 422 | `POST /api/kontrabons`, `PUT /api/kontrabons/{kontrabon}`, `POST .../acknowledge` | One or more documents are not eligible for this kontrabon (must be posted, unpaid, and share the same company, branch, and party). |
| `kontrabon.document_locked` | 422 | `POST /api/kontrabons`, `PUT /api/kontrabons/{kontrabon}`, `POST .../acknowledge` | One or more documents are already locked by another active kontrabon. |
| `kontrabon.document_settled` | 422 | `POST /api/kontrabons/{kontrabon}/cancel` | This kontrabon cannot be cancelled because a linked document has already been settled. |
| `kontrabon.documents_outstanding` | 422 | `POST /api/kontrabons/{kontrabon}/complete` | This kontrabon cannot be completed until every linked invoice or bill is fully settled. |
| `kontrabon.branch_required` | 422 | `POST /api/kontrabons` | A branch is required for the kontrabon. |

Kunci pesan ada di `lang/{en,id}/kontrabon.json`.

## Giro Mundur / Post-Dated Check (T7B1-PR4, #1585)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `post_dated_check.branch_required` | 422 | `POST /api/post-dated-checks` | A branch is required for the post-dated check. |
| `post_dated_check.invalid_dates` | 422 | `POST /api/post-dated-checks` | The maturity date must be on or after the issue date. |
| `post_dated_check.document_ineligible` | 422 | `POST /api/post-dated-checks` | One or more documents are not eligible for this post-dated check (must be open, unpaid, and share the same company, currency, and party; allocations must not exceed the amount due and must total the check amount). |
| `post_dated_check.invalid_status` | 422 | `POST /api/post-dated-checks/{postDatedCheck}/deposit`, `.../clear`, `.../bounce` | This action is not allowed for the current post-dated check status. |
| `post_dated_check.bank_account_required` | 422 | `POST /api/post-dated-checks/{postDatedCheck}/deposit`, `.../clear` | A bank account is required for this post-dated check action. |
| `post_dated_check.bank_account_invalid` | 422 | `POST /api/post-dated-checks/{postDatedCheck}/deposit`, `.../clear` | The selected bank account is not an active leaf account in the applicable chart of accounts. |
| `post_dated_check.journal_missing` | 422 | `POST /api/post-dated-checks/{postDatedCheck}/bounce` | The original posting journal for this post-dated check was not found. |

Kunci pesan ada di `lang/{en,id}/post_dated_checks.json`.

## SNAP BI Bank Connector (T7B2-PR2, #1621)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `snap_bi.invalid_private_key` | 422 | `POST /api/snap-bi/connections`, `PUT /api/snap-bi/connections/{connection}` | The SNAP BI RSA private key must be a valid RSA key with at least 2048 bits. |
| `snap_bi.invalid_timestamp` | 422 | SNAP BI client / inbound webhook | The SNAP BI timestamp must be ISO-8601 with an explicit timezone and within 300 seconds of server time. |
| `snap_bi.invalid_external_id` | 422 | SNAP BI client / inbound webhook | The SNAP BI external ID must contain 1 to 36 digits. |
| `snap_bi.connection_inactive` | 422 | `POST /api/snap-bi/connections/{connection}/balance-inquiry`, `.../pull-statement` | The SNAP BI connection is inactive. |
| `snap_bi.account_mismatch` | 422 | `POST /api/snap-bi/connections/{connection}/pull-statement` | The bank reconciliation does not belong to this SNAP BI connection. |
| `snap_bi.reconciliation_closed` | 422 | `POST /api/snap-bi/connections/{connection}/pull-statement` | The bank reconciliation is already closed and cannot be updated. |
| `snap_bi.connection_in_use` | 422 | `DELETE /api/snap-bi/connections/{connection}` | The SNAP BI connection still has webhook events and cannot be deleted. |
| `snap_bi.upstream_error` | 502 | SNAP BI client | SNAP BI request failed with HTTP :status. |
| `snap_bi.invalid_response` | 502 | SNAP BI client | SNAP BI returned an invalid response. |
| `snap_bi.transport_error` | 502 | SNAP BI client | SNAP BI request could not be completed. |

Kunci pesan ada di `lang/{en,id}/snap_bi.json`.

## Offline RF WMS scan (T7C-PR2, #1587)

Kunci pesan ada di `lang/{en,id}/wms_offline.json`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `wms.offline_stock_conflict` | 409 | `POST /api/wms/offline-scans`, `POST /api/wms/offline-scans/batch` | Insufficient stock for this offline scan: requested :requested, available :available. |
| `wms.offline_scan_scope_mismatch` | 422 | `POST /api/wms/offline-scans`, `POST /api/wms/offline-scans/batch` | The selected :field does not belong to the active company, warehouse, or branch. |

## Commit & rollback cutover migrasi data (T7A-PR4, #1600)

Endpoint: `POST /api/data-migration/commit`, `POST /api/data-migration/batches/{migrationBatch}/commit`, `POST /api/data-migration/rollback`, `POST /api/data-migration/batches/{migrationBatch}/rollback`.
Respons penolakan operasi cutover (`not_commit_ready`, `commit_duplicate_documents`, `rollback_*`) menambahkan kunci `data` berisi rincian alasan (mis. cabang dengan 39900 tidak nol, dokumen dengan aktivitas hilir).

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `data_migration.not_commit_ready` | 422 | `POST /api/data-migration/commit`, `POST /api/data-migration/batches/{migrationBatch}/commit` | The cutover is not commit-ready: it has row errors, a closed fiscal period, an unbalanced journal, or a non-zero 39900 clearing balance. |
| `data_migration.commit_duplicate_documents` | 422 | `POST /api/data-migration/commit` | :count document number(s) already exist or are duplicated in this cutover. |
| `data_migration.commit_requires_group` | 422 | `POST /api/data-migration/batches/{migrationBatch}/commit` | Financial cutover batches must be committed together through the cutover commit endpoint so the 39900 clearing gate can validate the whole set. |
| `data_migration.commit_invalid_status` | 422 | `POST /api/data-migration/commit`, `POST /api/data-migration/batches/{migrationBatch}/commit` | This migration batch cannot be committed in status :status. |
| `data_migration.commit_nothing_to_commit` | 422 | `POST /api/data-migration/commit` | There are no committable staged rows in the selected batches. |
| `data_migration.commit_account_missing` | 422 | `POST /api/data-migration/commit` (job commit) | The 39900 clearing or control account is not configured / no fiscal year covers the cutover date. |
| `data_migration.commit_invalid_row` | 422 | `POST /api/data-migration/commit` (job commit) | Row :row cannot be committed: :reason |
| `data_migration.commit_unsupported_entity` | 422 | `POST /api/data-migration/commit` (job commit) | Unsupported cutover entity type: :type. |
| `data_migration.commit_failed` | 500 | `POST /api/data-migration/commit` (antrean sync) | The cutover commit failed and was rolled back. Review the batch metadata and retry with a new batch. |
| `data_migration.cutover_in_progress` | 409 | commit & rollback cutover | Another cutover commit or rollback is already running for this company. Try again when it has finished. |
| `data_migration.rollback_not_committed` | 422 | `POST /api/data-migration/rollback`, `POST /api/data-migration/batches/{migrationBatch}/rollback` | Only committed migration batches can be rolled back (current status: :status). |
| `data_migration.rollback_period_closed` | 422 | rollback cutover | The cutover cannot be rolled back because a fiscal period containing its opening journals is now closed. |
| `data_migration.rollback_downstream_activity` | 422 | rollback cutover | The cutover cannot be rolled back because :count record(s) created by it already have downstream activity. |

Kunci pesan ada di `lang/{en,id}/data_migration.json`.

## Menambah kode baru

1. Pakai `ApiErrorException::translated($status, '<modul>.<alasan>', '<modul>_api.<key>')`.
2. Tambah baris ke tabel di atas.
3. Test `tests/Feature/Architecture/ZeroReworkGuardsTest.php` memastikan setiap kode literal di `app/` terdaftar di tabel ini dan terjemahannya ada di `lang/en.json` + `lang/id.json`.

## Proactive Financial Anomaly Guard (T8A-PR4, #1655)

Endpoint: `GET /api/anomaly-alerts`, `GET /api/anomaly-alerts/{financialAnomalyAlert}`, `POST /api/anomaly-alerts/scan`, `POST /api/anomaly-alerts/{financialAnomalyAlert}/resolve`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `anomaly_alert.already_closed` | 422 | `POST /api/anomaly-alerts/{financialAnomalyAlert}/resolve` | This financial anomaly alert is already resolved or dismissed. |

Kunci pesan ada di `lang/{en,id}/anomaly_alerts.json`.

## e-Meterai (T7B2-PR4, #1623)

Endpoint: `GET`/`PUT /api/emeterai/config`, `GET /api/emeterai/eligible-documents`, `GET`/`POST /api/emeterai/stamps`, `GET /api/emeterai/stamps/{documentStamp}`, `GET /api/emeterai/stamps/{documentStamp}/pdf`, `POST /api/emeterai/stamps/{documentStamp}/void`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `emeterai.connector_disabled` | 422 | `POST /api/emeterai/stamps` | The e-Meterai connector is disabled or not configured for this company. |
| `emeterai.unsafe_pdf_content` | 422 | `POST /api/emeterai/stamps` | The PDF file failed security validation. |
| `emeterai.document_ineligible` | 422 | `GET /api/emeterai/eligible-documents`, `POST /api/emeterai/stamps` | The selected document is not eligible for e-Meterai stamping. |
| `emeterai.branch_required` | 422 | `POST /api/emeterai/stamps` | A branch is required for e-Meterai stamping. |
| `emeterai.invalid_status` | 422 | `POST /api/emeterai/stamps/{documentStamp}/void` | This action is not allowed for the current e-Meterai stamp status. |
| `emeterai.account_not_configured` | 422 | `POST /api/emeterai/stamps` | Both prepaid and expense accounts must be active leaf accounts before e-Meterai stamping can post a journal. |
| `emeterai.period_closed` | 422 | `POST /api/emeterai/stamps` | The fiscal period for the document date is closed; the e-Meterai stamp was not requested. |
| `emeterai.endpoint_missing` | 422 | `PUT /api/emeterai/config`, `POST /api/emeterai/stamps` | The e-Meterai endpoint URL is not configured. |
| `emeterai.gateway_error` | 502 | `POST /api/emeterai/stamps` | The e-Meterai gateway request failed. |
| `emeterai.stamped_pdf_missing` | 404 | `GET /api/emeterai/stamps/{documentStamp}/pdf` | The stamped PDF file was not found. |
| `emeterai.idempotency_conflict` | 422 | `POST /api/emeterai/stamps` | The idempotency key is already used by another company. |

Kunci pesan ada di `lang/{en,id}/emeterai.json`.

## Three-Way Match (T8A-PR2, #1640)

Endpoint: `GET`/`PUT /api/three-way-match/policy`, `GET /api/supplier-bills/{supplierBill}/match-exceptions`, `POST /api/supplier-bills/{supplierBill}/approve-match-variance`, `PUT /api/supplier-bills/{supplierBill}`, `PUT /api/goods-receipts/{goodsReceipt}`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `three_way_match.variance_blocked` | 422 | `POST /api/supplier-bills`, `PUT /api/supplier-bills/{supplierBill}` | Supplier bill has unapproved three-way match variances and the company policy blocks confirmation. |
| `three_way_match.sod_violation` | 422 | `POST /api/supplier-bills/{supplierBill}/approve-match-variance` | The bill creator cannot approve their own three-way match variance override. |
| `three_way_match.not_pending_approval` | 422 | `POST /api/supplier-bills/{supplierBill}/approve-match-variance` | Supplier bill is not waiting for three-way match approval. |
| `three_way_match.gr_referenced_by_bill` | 422 | `PUT /api/goods-receipts/{goodsReceipt}` | Goods receipt is referenced by a supplier bill or posted billed quantity would exceed remaining confirmed receipt quantity. |

Kunci pesan ada di `lang/{en,id}/three_way_match.json`.

## AP OCR (T8A-PR3a, #1646; API & guard T8A-PR3b, #1650)

Endpoint: `GET`/`POST /api/supplier-bill-ocr-jobs`, `GET /api/supplier-bill-ocr-jobs/{supplierBillOcrJob}`, `POST /api/supplier-bill-ocr-jobs/{supplierBillOcrJob}/create-draft-bill`; layanan `ApOcrManager` dan job `ProcessSupplierBillOcrJob`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `ap_ocr.driver_disabled` | 422 | `ApOcrManager::extract`, `POST /api/supplier-bill-ocr-jobs` | AP OCR extraction driver is disabled. |
| `ap_ocr.driver_unsupported` | 422 | `ApOcrManager::driver`, `POST /api/supplier-bill-ocr-jobs` | AP OCR extraction driver is not supported. |
| `ap_ocr.driver_misconfigured` | 422 | `ApOcrManager::extract` | AP OCR extraction driver is not configured correctly. |
| `ap_ocr.endpoint_not_allowed` | 422 | `OnPremiseEndpointUrlGuard::validate` | AP OCR endpoint is not allowed by the on-premise network policy. |
| `ap_ocr.invalid_payload` | 422 | `OcrExtractionSanitizer::sanitize`, `ApOcrManager::extract`, `ApOcrDocumentBombGuard` | The AP OCR extraction payload is invalid. |
| `ap_ocr.unsafe_pdf_content` | 422 | `ApOcrManager::extract`, `ApOcrDocumentBombGuard` | The PDF document failed AP OCR security validation. |
| `ap_ocr.document_too_large` | 422 | `ApOcrDocumentBombGuard`, `ProcessSupplierBillOcrJob` | The AP OCR document exceeds the maximum allowed size. |
| `ap_ocr.pdf_page_limit_exceeded` | 422 | `ApOcrDocumentBombGuard`, `ProcessSupplierBillOcrJob` | The PDF document exceeds the maximum allowed page count. |
| `ap_ocr.pdf_text_limit_exceeded` | 422 | `ApOcrDocumentBombGuard`, `ProcessSupplierBillOcrJob` | The PDF document text exceeds the maximum allowed extraction size. |
| `ap_ocr.image_dimensions_exceeded` | 422 | `ApOcrDocumentBombGuard`, `ProcessSupplierBillOcrJob` | The image dimensions exceed the AP OCR safety limits. |
| `ap_ocr.job_not_completed` | 422 | `POST /api/supplier-bill-ocr-jobs/{supplierBillOcrJob}/create-draft-bill` | The AP OCR job has not completed successfully. |
| `ap_ocr.already_applied` | 422 | `POST /api/supplier-bill-ocr-jobs/{supplierBillOcrJob}/create-draft-bill` | This AP OCR job has already been applied to a supplier bill. |
| `ap_ocr.supplier_required` | 422 | `POST /api/supplier-bill-ocr-jobs/{supplierBillOcrJob}/create-draft-bill` | A supplier is required to create a draft supplier bill from this AP OCR job. |
| `ap_ocr.processing_failed` | 422 | `ProcessSupplierBillOcrJob` | The AP OCR job failed during processing. |
| `ap_ocr.upstream_error` | 502 | `ApOcrManager::extract` | The AP OCR upstream request failed. |

Kunci pesan ada di `lang/{en,id}/ap_ocr.json`.

## Daftar error_code v3.0.0 (Tracks 9A, 9B, 9C)

Kode berikut dipesan lebih awal agar gelombang implementasi `v3.0.0` tidak bertabrakan;
endpoint final diisi saat modul terkait diimplementasikan.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `accounting_book.statutory_protected` | 422 | TBD (T9A) | The STATUTORY accounting book is protected and cannot be modified or deleted. |
| `accounting_book.invalid_extension_base` | 422 | TBD (T9A) | An extension accounting book must reference STATUTORY or a leading book in the same company. |
| `accounting_book.has_journal_entries` | 422 | TBD (T9A) | Cannot delete an accounting book that still has journal entries. |
| `accounting_book.config_locked` | 422 | `PUT /api/accounting-books/{accountingBook}` | Cannot change code, ledger mode, or base book while journal entries or period closings exist for this book. |
| `accounting_book.has_closed_periods` | 422 | `PUT /api/accounting-books/{accountingBook}` | Cannot deactivate an extension accounting book while it has closed period closings. |
| `period_closing.dependent_extension_book_closed` | 422 | TBD (T9A) | A dependent extension book period is closed; reopen it first. |
| `period_closing.base_leading_book_not_closed` | 422 | TBD (T9A) | The base leading book period must be closed before closing an extension book. |
| `journal_entry.book_code_immutable` | 422 | TBD (T9A) | Journal entry book_code cannot be changed after creation. |
| `lease.not_draft` | 422 | TBD (T9A) | Only draft leases can be modified. |
| `lease.already_posted` | 422 | TBD (T9A) | The lease has already been posted. |
| `lease.invalid_status_transition` | 422 | TBD (T9A) | The lease status transition is not allowed. |
| `lease.exempt_cannot_capitalize` | 422 | TBD (T9A) | An exempt lease cannot be capitalized. |
| `lease.period_locked` | 422 | TBD (T9A) | The lease period is locked. |
| `ic_inventory.same_company_forbidden` | 422 | TBD (T9B) | Intercompany inventory transactions require two different companies. |
| `ic_inventory.locked_by_consolidation` | 422 | TBD (T9B) | The intercompany inventory transaction is locked by a consolidation run. |
| `finite_crp.zero_effective_capacity` | 422 | TBD (T9B) | Effective capacity is zero; finite CRP cannot be scheduled. |
| `finite_crp.horizon_exceeded` | 422 | TBD (T9B) | The finite CRP run exceeds the planning horizon. |
| `finite_crp.run_already_applied` | 422 | TBD (T9B) | The finite CRP run has already been applied. |
| `manufacturing.by_product_exceeds_joint_pool` | 422 | TBD (T9B) | By-product allocation exceeds the joint cost pool. |
| `manufacturing.zero_total_output_yield` | 422 | TBD (T9B) | Total output yield must be greater than zero. |
| `manufacturing.invalid_output_allocation_sum` | 422 | TBD (T9B) | Output allocation percentages must sum to 100. |
| `plm_eco.not_draft` | 422 | TBD (T9C) | Only draft engineering change orders can be modified. |
| `plm_eco.not_approved` | 422 | TBD (T9C) | The engineering change order must be approved. |
| `plm_eco.effective_date_in_future` | 422 | TBD (T9C) | The effective date cannot be in the future. |
| `plm_eco.active_version_conflict` | 422 | TBD (T9C) | Another active version conflicts with this change. |
| `plm_eco.bom_cycle_detected` | 422 | TBD (T9C) | The bill of materials contains a cycle. |
| `mes.idempotency_payload_conflict` | 409 | TBD (T9C) | The idempotency key was already used with a different payload. |
| `mes.invalid_operation_state` | 422 | TBD (T9C) | The operation is not in a valid state for this action. |
| `mes.invalid_gs1_lot` | 422 | TBD (T9C) | The GS1 lot identifier is invalid. |
| `itgc_audit.archive_not_ready` | 422 | TBD (T9C) | The audit archive is not ready for export. |
| `itgc_audit.package_not_found` | 404 | TBD (T9C) | The audit package was not found. |

## Paket izin (#2039)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `permission_preset.system_read_only` | 422 | `PUT`/`DELETE /api/permission-presets/{preset}` | Built-in permission presets cannot be changed or deleted. |
| `permission_preset.empty` | 422 | `POST /api/employees/{employee}/apply-permission-preset` | This permission preset has no permissions and cannot be applied. |
| `permission_preset.escalation_forbidden` | 403 | `POST /api/employees/{employee}/apply-permission-preset`, `POST /api/employees/{employee}/permissions` | You cannot grant :count permission(s) you do not hold yourself: :permissions. |

## Kirim dokumen lewat email (#2050)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `document_email.smtp_not_configured` | 422 | `POST /api/sales-quotations/{sales_quotation}/send-email`, `POST /api/customer-invoices/{customer_invoice}/send-email`, `POST /api/purchase-orders/{purchaseOrder}/send-email` | Outgoing email is not set up. Ask an administrator to fill in the SMTP host and sender address in Settings. |
| `document_email.send_failed` | 422 | `POST /api/sales-quotations/{sales_quotation}/send-email`, `POST /api/customer-invoices/{customer_invoice}/send-email`, `POST /api/purchase-orders/{purchaseOrder}/send-email` | The mail server could not send this email. Check the recipient address, or ask an administrator to check the SMTP settings. |

## Autentikasi dua faktor (#2076)

Langkah kedua login password. `POST /api/login` untuk akun ber-2FA aktif menjawab `200` berisi `requires_two_factor` dan `two_factor_ticket`, tanpa `token`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `two_factor.code_invalid` | 422 | `POST /api/login/two-factor/verify` | The code is incorrect or has already been used. |
| `two_factor.attempts_exceeded` | 422 | `POST /api/login/two-factor/verify` (kode salah ke-5 pada tiket yang sama; tiket hangus) | Too many incorrect codes. Sign in again with your password. |
| `two_factor.ticket_invalid` | 422 | `POST /api/login/two-factor/verify` (tiket tidak dikenal, kedaluwarsa, sudah dipakai, atau kata sandi/2FA berubah) | This sign-in attempt has expired. Sign in again with your password. |
| `two_factor.account_locked` | 429 | `POST /api/login/two-factor/verify` (10 kode salah per akun dalam 15 menit) | Too many incorrect codes for this account. Try again in 15 minutes. |
| `concurrency.conflict` | 409 | `POST /api/login/two-factor/verify` (akun yang sama sedang diverifikasi) | The data is being processed by another user. Reload the page and try again. |
| `two_factor.already_enabled` | 409 | `POST /api/two-factor`, `POST /api/two-factor/confirm` | Two-factor authentication is already on for this account. |
| `two_factor.setup_not_started` | 422 | `POST /api/two-factor/confirm` | Start the two-factor setup again to get a new QR code. |
| `two_factor.not_enabled` | 422 | `POST`/`PUT /api/two-factor/recovery-codes`, `POST /api/users/{user}/two-factor/reset` | Two-factor authentication is not on for this account. |
| `two_factor.password_required` | 422 | `POST`/`DELETE /api/two-factor`, `POST`/`PUT /api/two-factor/recovery-codes`, `POST /api/users/{user}/two-factor/reset` (akun tanpa kata sandi) | Set a password for this account before managing two-factor authentication. |
| `two_factor.user_not_found` | 404 | `POST /api/users/{user}/two-factor/reset` (tidak ada, atau di luar perusahaan aktif; jawabannya sama) | User not found. |
| `two_factor.reset_self_forbidden` | 422 | `POST /api/users/{user}/two-factor/reset` (akun sendiri) | You can't reset your own two-factor authentication here. Use Settings > Two-Factor Authentication instead. |
| `two_factor.reset_escalation_forbidden` | 403 | `POST /api/users/{user}/two-factor/reset` (pengguna memegang izin yang tidak dimiliki admin) | This user has permissions you don't have, so you can't reset their two-factor authentication. |
| `two_factor.password_invalid` | 422 | `POST /api/users/{user}/two-factor/reset` (kata sandi admin sendiri salah atau kosong) | Your password is incorrect. |

Pemeriksaan `POST /api/users/{user}/two-factor/reset` berurutan: `user_not_found`, `reset_self_forbidden`, `reset_escalation_forbidden`, `password_required`/`password_invalid`, lalu `not_enabled`.

## Lampiran dokumen (#2075)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `document_attachment.not_found` | 404 | `GET`/`DELETE /api/journal-entries/{journal_entry}/attachment`, `GET`/`DELETE /api/customer-invoices/{customer_invoice}/attachment` | This document has no attachment. |

## Uang muka pelanggan (#2096, #2097)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `customer_down_payment.not_draft` | 422 | `PUT`/`DELETE /api/customer-down-payments/{customerDownPayment}`, `POST .../confirm` | Only draft down payments can be changed, confirmed, or deleted. |
| `customer_down_payment.not_confirmed` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/void` | Only confirmed down payments can be voided. |
| `customer_down_payment.already_applied` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/void` | This down payment has already been applied, so it cannot be voided. |
| `customer_down_payment.tax_rule_not_effective` | 422 | `POST /api/customer-down-payments`, `PUT /api/customer-down-payments/{customerDownPayment}` | The selected tax group has no active output VAT rule on :date. |
| `customer_down_payment.bank_account_invalid` | 422 | `POST /api/customer-down-payments`, `PUT /api/customer-down-payments/{customerDownPayment}`, `POST .../confirm` | The bank account must be an active cash or bank account without child accounts in the chart of accounts that applies on :date. |
| `customer_down_payment.not_applicable` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | Only confirmed or partially applied down payments can be applied to an invoice. |
| `customer_down_payment.revenue_account_missing` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | No revenue account is available for the down payment exchange difference. Check the invoice journal or the account of its first item. |
| `customer_down_payment.invoice_customer_mismatch` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The invoice must belong to the same customer and company as the down payment. |
| `customer_down_payment.invoice_currency_mismatch` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The invoice must use the same currency as the down payment (:currency). |
| `customer_down_payment.invoice_not_open` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | Down payments can only be applied to sent, partially paid, or overdue invoices. |
| `customer_down_payment.application_date_invalid` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The application date must be between :from and :to. |
| `customer_down_payment.amount_exceeds_remaining` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The amount exceeds the remaining down payment (:max). |
| `customer_down_payment.amount_exceeds_invoice` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The amount exceeds the outstanding invoice balance (:max). |
| `customer_down_payment.invoice_vat_exceeded` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | This application would release :vat of VAT, but only :available of this invoice's VAT is still available. Apply a smaller amount or choose an invoice with enough VAT. |
| `customer_down_payment.allocation_already_reversed` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations/{allocation}/reverse` | This down payment application has already been reversed. |
| `customer_down_payment.clearing_account_missing` | 422 | `POST /api/customer-down-payments/{customerDownPayment}/allocations` | The invoice belongs to another branch, but the inter-branch clearing account :code is not in the chart of accounts that applies on :date. |

Pemakaian uang muka (#2097, #2104) hanya menerima faktur dengan mata uang yang sama. Untuk uang muka valas, selisih kurs antara nilai dasar uang muka dan nilai dasar piutang faktur menyesuaikan akun pendapatan faktur. Faktur yang masih memakai uang muka tidak bisa dibatalkan: `PUT /api/customer-invoices/{customer_invoice}` menjawab 422 pada `status` tanpa `error_code`, seperti alokasi penerimaan dan nota kredit.

Konfirmasi dan pemakaian juga bisa dijawab `accounting.gl_setting_not_configured` bila akun `customer_down_payment_account_id` belum diatur, atau akun 21320 di COA yang berlaku bukan liabilitas.

Kunci pesan ada di `lang/{en,id}/customer_down_payments.json`.

## Hapus entitas yang masih dipakai transaksi (#2100)

Selain kode spesifik yang sudah ada (`customer.has_portal_accounts`, `supplier.has_portal_accounts`, `supplier.has_subcontract_orders`, `qc.product_in_use`, `manufacturing.product_in_use`, `wms.product_has_putaway_rules`, `wms.pick_wave_in_use`), penghapusan yang ditolak foreign key `RESTRICT` lainnya dijawab 422 dengan kode berikut. Error integritas non-FK (mis. duplicate key) tetap dilempar sebagai error server.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `customer.in_use` | 422 | `DELETE /api/customers/{customer}` | This customer still has transactions and cannot be deleted. |
| `supplier.in_use` | 422 | `DELETE /api/suppliers/{supplier}` | This supplier still has transactions and cannot be deleted. |
| `product.in_use` | 422 | `DELETE /api/products/{product}` | This product is still referenced by transactions or records and cannot be deleted. |

Kunci pesan ada di `lang/{en,id}/customers.json`, `lang/{en,id}/suppliers.json`, dan `lang/{en,id}/products.json` (`*.cannot_delete_in_use`).

## Varian produk (#2254)

Berlaku untuk `POST /api/products/{product}/variants` dan pratinjaunya, `POST /api/products/{product}/variants/preview`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `product.variant_options_changed` | 422 | keduanya | The number or order of options in this variant group cannot be changed. |
| `product.variant_value_in_use` | 422 | keduanya | The value :value is used by product :product and cannot be removed. |
| `product.variant_source_mismatch` | 422 | keduanya | This product already has a different combination in its variant group. |
| `product.variant_conflict` | 409 | `POST /api/products/{product}/variants` | One of the variant codes was just used by another product. Check the codes and try again. |

Kombinasi yang tidak valid, terlalu banyak, atau kode yang sudah dipakai dijawab 422 biasa dengan `errors` per kolom. Kunci pesan ada di `lang/{en,id}/products.json`.

## Permintaan data pribadi (#2263)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `personal_data.already_anonymised` | 422 | `POST /api/personal-data-requests`, `POST /api/personal-data-requests/{personalDataRequest}/approve`, `POST .../execute` | This person's data has already been anonymised. |
| `personal_data.archive_required` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/approve`, `POST .../execute` | Save the documents that print this name first, then confirm it when approving. |
| `personal_data.export_required` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/complete` | Download the data first, then complete the request. |
| `personal_data.invalid_status` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/*`, `GET .../preview`, `GET .../pdf` | This action is not allowed while the request is ":status". |
| `personal_data.second_person_required` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/approve`, `POST .../execute` | Deletion must be approved by someone other than the person who recorded or verified the request. |
| `personal_data.subject_active` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/approve`, `POST .../execute` | Deletion is blocked: :reasons. |
| `personal_data.subject_unavailable` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/export`, `POST .../approve`, `POST .../execute` | This record is no longer available in this company. |
| `personal_data.type_mismatch` | 422 | `POST /api/personal-data-requests/{personalDataRequest}/*`, `GET .../preview`, `GET .../pdf` | This action does not apply to this type of request. |

Subjek yang tidak ada dan subjek milik perusahaan atau cabang lain sama-sama dijawab 422 pada `subject_id` dengan pesan yang sama. Permintaan milik perusahaan atau cabang lain dijawab 404. Kesalahan isian lain (catatan penyelesaian perbaikan wajib, tanggal pemberitahuan sebelum tanggal terima) juga dijawab 422 biasa dengan `errors` per kolom, bukan `error_code`.

Kunci pesan ada di `lang/{en,id}/personal_data.json` (`personal_data.error.*`).
## Pesanan melebihi stok (#2261)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `sales_backorder.delivery_exceeds_available` | 422 | `POST /api/delivery-orders/{delivery_order}/dispatch`, `POST /api/warehouse-pick-waves` (baris pesanan yang stoknya kurang) | Only :available of :product can be sent for now. Reduce the quantity or wait for more stock. |

Kunci pesan ada di `lang/{en,id}/sales_backorder.json`.

## Kontrol anggaran pembelian (#2288)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `budget.exceeded` | 422 | `POST/PUT /api/purchase-requests`, `POST/PUT /api/purchase-orders`, `POST /api/entity-states/{purchase_request\|purchase_order}/{id}/transition`, `POST /api/my-approvals/{approvalRequest}/approve` (mode `block`) | This transaction exceeds the active budget by :exceeded (projected total :projected vs budget :budget). |

Kunci pesan ada di `lang/{en,id}/budgets.json` (`budgets.error.*` dan `budgets.warning.*`).

## Tiket Dukungan Pelanggan (#2291)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `support_ticket.only_open_deletable` | 422 | `DELETE /api/support-tickets/{supportTicket}` | Only open support tickets can be deleted. |
| `support_ticket.has_escalations` | 422 | `DELETE /api/support-tickets/{supportTicket}` | Support tickets with SLA escalation history cannot be deleted. |
| `support_ticket.invalid_transition` | 422 | `POST /api/support-tickets/{supportTicket}/transition` | Cannot transition support ticket from ":from" to ":to". |
| `support_ticket.closed` | 422 | `PUT /api/support-tickets/{supportTicket}`, `POST /api/support-tickets/{supportTicket}/comments`, `POST /api/portal/v1/customer/support-tickets/{supportTicketUlid}/comments` | Closed support tickets cannot be modified or replied to. |
| `support_ticket.routing_rule_in_use` | 422 | `DELETE /api/support-tickets/assignment-rules/{assignmentRule}` | This routing rule is still used by support tickets and cannot be deleted. |

Kunci pesan ada di `lang/{en,id}/support_tickets.json` (`support_ticket.error.*`).

Aturan routing (`/api/support-tickets/assignment-rules`) dan riwayat eskalasi (`/api/support-tickets/escalations`) memakai ULID; rujukan pengguna perusahaan asing ditolak `403 company.scope_forbidden` sebelum validasi, record cabang lain `404`.

## Purchase RFQ & perbandingan penawaran (#2300)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `purchase_rfq.not_draft` | 422 | `PUT`/`DELETE /api/purchase-rfqs/{purchaseRfq}` | Only draft purchase RFQs can be modified. |
| `purchase_rfq.invalid_status` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/send`, `POST .../quotes`, `POST .../award` | This action is not allowed for the current purchase RFQ status. |
| `purchase_rfq.incomplete` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/send` | The RFQ needs at least one item and one supplier before it can be sent. |
| `purchase_rfq.invalid_reference` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/quotes`, `POST .../award` | The selected :attribute does not belong to this RFQ. |
| `purchase_rfq.already_awarded` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/award` | This purchase RFQ has already been awarded. |
| `purchase_rfq.incomplete_quote` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/award` | The selected supplier has not quoted every selected item in this RFQ. |
| `purchase_rfq.item_incomplete` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/award` | The selected item needs a product and unit before it can be awarded. |
| `purchase_rfq.not_cancellable` | 422 | `POST /api/purchase-rfqs/{purchaseRfq}/cancel` | Only draft, sent, or evaluating purchase RFQs can be cancelled. |
| `purchase_rfq.scope_forbidden` | 403 | All RFQ endpoints when a payload references another branch | You do not have access to the selected branch record. |

Kunci pesan ada di `lang/{en,id}/purchase_rfqs.json`.
## Insiden data pribadi (#2282)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `personal_data_incident.close_request_required` | 422 | `POST /api/personal-data-incidents/{personalDataIncident}/approve-close` | Closure notes must be submitted before closure can be approved. |
| `personal_data_incident.invalid_status` | 422 | `PUT /api/personal-data-incidents/{personalDataIncident}`, `DELETE /api/personal-data-incidents/{personalDataIncident}`, `POST .../assess`, `POST .../notify`, `POST .../request-close`, `POST .../approve-close` | This action is not allowed while the incident is ":status". |
| `personal_data_incident.second_person_required` | 422 | `POST /api/personal-data-incidents/{personalDataIncident}/approve-close` | Closure must be approved by someone other than the person who initiated closure. |

Insiden milik perusahaan atau cabang lain dijawab 404. Kesalahan isian lain (minimal satu waktu pemberitahuan wajib diisi, waktu pemberitahuan sebelum waktu deteksi) dijawab 422 biasa dengan `errors` per kolom, bukan `error_code`.

Kunci pesan ada di `lang/{en,id}/personal_data_incidents.json` (`personal_data_incident.error.*`).

## Jadwal pemeliharaan aset (#2293)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `asset_maintenance_schedule.inactive` | 422 | `POST /api/asset-maintenance-schedules/{schedule}/generate` | Inactive maintenance schedules cannot generate records. |
| `asset_maintenance_schedule.not_due` | 422 | `POST /api/asset-maintenance-schedules/{schedule}/generate` | This maintenance schedule is not due yet. |
| `asset_maintenance_schedule.already_generated` | 422 | `POST /api/asset-maintenance-schedules/{schedule}/generate` | Maintenance has already been generated for this due date. |
| `asset_maintenance_schedule.asset_unavailable` | 422 | `POST /api/asset-maintenance-schedules/{schedule}/generate` | The asset for this schedule is no longer available. |

Jadwal perusahaan atau cabang lain dijawab 404. Rujukan `asset_id` atau `assigned_to_employee_id` milik perusahaan lain pada payload tulis dijawab 403 `company.scope_forbidden`. Kunci pesan ada di `lang/{en,id}/asset_maintenance_schedules.json` (`asset_maintenance_schedule.error.*`).

## Promosi penjualan & kupon (#2302)

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `sales_promotion.inactive` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion is inactive. |
| `sales_promotion.not_started` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion has not started yet. |
| `sales_promotion.expired` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion has expired. |
| `sales_promotion.branch_mismatch` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion does not apply to this branch. |
| `sales_promotion.usage_limit_reached` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion has reached its usage limit. |
| `sales_promotion.customer_required` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | A customer is required to redeem this sales promotion. |
| `sales_promotion.customer_limit_reached` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This customer has reached the redemption limit for this sales promotion. |
| `sales_promotion.coupon_required` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | A coupon code is required for this sales promotion. |
| `sales_promotion.coupon_invalid` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | The coupon code is not valid for this sales promotion. |
| `sales_promotion.coupon_inactive` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This coupon is inactive. |
| `sales_promotion.coupon_expired` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This coupon has expired. |
| `sales_promotion.coupon_usage_limit_reached` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This coupon has reached its usage limit. |
| `sales_promotion.not_applicable` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | This sales promotion does not apply to the selected items. |
| `sales_promotion.min_subtotal_not_met` | 422 | `POST /api/sales-promotions/{salesPromotion}/redeem` | The subtotal does not meet the minimum requirement for this sales promotion. |

Evaluasi promosi (`POST /api/sales-promotions/evaluate`) mengembalikan alasan penolakan pada `data.rejected[].reason` dengan nilai `inactive`, `not_started`, `expired`, `branch_mismatch`, `max_total_uses_reached`, `customer_required`, `max_uses_per_customer_reached`, `coupon_required`, `coupon_invalid`, `coupon_inactive`, `coupon_expired`, `coupon_usage_limit_reached`, `no_eligible_items`, `min_subtotal_not_met`, `no_discount`, `not_selected`, atau `subtotal_exhausted` (bukan error HTTP). Kunci pesan ada di `lang/{en,id}/sales_promotions.json`.

## Blanket Purchase Agreements (#2304)

Berlaku untuk `/api/blanket-agreements` dan aksi `activate`, `release`, `close`. Record perusahaan lain ditolak 403 `company.scope_forbidden` sebelum validasi; record cabang lain 404.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `blanket_agreement.not_draft` | 422 | `PUT`/`DELETE /api/blanket-agreements/{blanketAgreement}` | Only draft blanket agreements can be modified or deleted. |
| `blanket_agreement.invalid_status` | 422 | `POST .../activate`, `POST .../release`, `POST .../close` | This action is not allowed for the current blanket agreement status. |
| `blanket_agreement.no_items` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/activate` | A blanket agreement must have at least one item before it can be activated. |
| `blanket_agreement.invalid_period` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/activate` (juga validasi `end_date`) | The agreement end date must be on or after the start date. |
| `blanket_agreement.release_outside_period` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/release` | The release date must be within the agreement start and end dates. |
| `blanket_agreement.release_exceeds_item_qty` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/release` | The release quantity exceeds the remaining contracted quantity. |
| `blanket_agreement.release_exceeds_max_amount` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/release` | The release total exceeds the remaining agreement max amount. |
| `blanket_agreement.item_not_found` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/release` | The selected agreement item was not found on this blanket agreement. |
| `blanket_agreement.invalid_quantity` | 422 | `POST /api/blanket-agreements/{blanketAgreement}/release` | The release quantity must be greater than zero. |

Kunci pesan ada di `lang/{en,id}/blanket_agreements.json`.

## Dokumen otomatis antar perusahaan (#2310)

Berlaku untuk endpoint aturan pairing (`/api/intercompany-auto-doc-rules`), mirror dokumen, dan riwayat mirror
(`/api/intercompany-auto-doc-links`). Rujukan cabang/gudang/pemasok/pelanggan perusahaan asing atau di luar sisi
perusahaan aturan dijawab `403 company.scope_forbidden` sebelum validasi (anti-oracle).

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `intercompany_auto_doc.same_company` | 422 | `POST`/`PUT /api/intercompany-auto-doc-rules` | Buyer and seller company must be different. |
| `intercompany_auto_doc.duplicate_pair` | 422 | `POST`/`PUT /api/intercompany-auto-doc-rules` | An auto-document rule for this buyer and seller pair already exists. |
| `intercompany_auto_doc.rule_in_use` | 409 | `DELETE /api/intercompany-auto-doc-rules/{intercompanyAutoDocRule}` | This rule already has mirror history and cannot be deleted. |
| `intercompany_auto_doc.rule_disabled` | 422 | `POST /api/intercompany-auto-doc-rules/{intercompanyAutoDocRule}/mirror-purchase-order`, `POST .../mirror-customer-invoice` | This pairing rule is disabled. Enable it before mirroring documents. |
| `intercompany_auto_doc.auto_generate_so_disabled` | 422 | `POST /api/intercompany-auto-doc-rules/{intercompanyAutoDocRule}/mirror-purchase-order` | Purchase order to sales order mirroring is disabled on this pairing rule. |
| `intercompany_auto_doc.auto_generate_bill_disabled` | 422 | `POST /api/intercompany-auto-doc-rules/{intercompanyAutoDocRule}/mirror-customer-invoice` | Customer invoice to supplier bill mirroring is disabled on this pairing rule. |
| `intercompany_auto_doc.already_mirrored` | 409 | `POST .../mirror-purchase-order`, `POST .../mirror-customer-invoice` | This source document has already been mirrored. |
| `intercompany_auto_doc.source_mismatch` | 422 | `POST .../mirror-purchase-order`, `POST .../mirror-customer-invoice` | The source document does not match the supplier or customer configured on this pairing rule. |
| `intercompany_auto_doc.source_status_invalid` | 422 | `POST .../mirror-purchase-order`, `POST .../mirror-customer-invoice` (status sumber draft/cancelled/closed/void) | The source document status (:status) cannot be mirrored. |
| `intercompany_auto_doc.seller_branch_required` | 422 | `POST .../mirror-purchase-order` | Select a seller branch or create a branch for the seller company first. |
| `intercompany_auto_doc.buyer_branch_required` | 422 | `POST .../mirror-customer-invoice` | Select a buyer branch or create a branch for the buyer company first. |

Respons `409 intercompany_auto_doc.already_mirrored` menyertakan `meta.link` berisi `link_ulid`, `rule_ulid`,
`source_type`, `source_ulid`, `source_number`, `target_type`, `target_ulid`, `target_number`, `target_status`, dan
`generated_at` dari tautan yang sudah ada. Validasi ULID dokumen yang tidak ditemukan dijawab 422 biasa pada field
`purchase_order_ulid`/`customer_invoice_ulid` tanpa `error_code`.

Kunci pesan ada di `lang/{en,id}/intercompany_auto_docs.json`.

## Dokumen berulang AR/AP (#2353)

Berlaku untuk endpoint `/api/recurring-documents` dan seluruh aksinya. Rujukan pelanggan, pemasok,
produk, atau aturan pajak milik perusahaan lain ditolak `403 company.scope_forbidden` sebelum validasi.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `recurring_document.not_editable` | 422 | `PUT /api/recurring-documents/{recurringDocument}` | Completed or cancelled recurring documents cannot be edited. |
| `recurring_document.in_use` | 422 | `DELETE /api/recurring-documents/{recurringDocument}` | This recurring document already has run history and cannot be deleted. |
| `recurring_document.invalid_status` | 422 | `POST .../pause`, `POST .../resume` | This action is not allowed for the current recurring document status. |
| `recurring_document.not_active` | 422 | `POST .../run-now` | Only active recurring documents can be executed. |
| `recurring_document.generation_failed` | 422 | `POST .../run-now` (dan eksekusi scheduler) | Failed to generate the recurring document. See the run history for details. |

Kunci pesan ada di `lang/{en,id}/recurring_documents.json`.

## Peramalan permintaan — pengisian ulang draf (#2355)

Berlaku untuk `POST /api/reports/demand-forecast/replenishments` (dan daftar riwayat
`GET /api/reports/demand-forecast/replenishments`). Endpoint tulis membuat dokumen **draft** saja
(`purchase_request` atau `purchase_rfq`), tidak pernah menyetujui atau membuat PO otomatis.
Rujukan cabang/gudang/produk/pemasok milik perusahaan atau cabang lain dijawab
`403 company.scope_forbidden` sebelum validasi; pengguna tanpa izin `stock_monitor` atau tanpa
`purchase_request.create` / `purchase_rfq.create` sesuai target dijawab `403 permission.denied`.

| error_code | HTTP | Endpoint | Pesan (en) |
|---|---|---|---|
| `demand_forecast.idempotency_key_conflict` | 409 | `POST /api/reports/demand-forecast/replenishments` | This idempotency key was already used for a different replenishment request. |

Kunci pesan ada di `lang/{en,id}/demand_forecast.json`.
