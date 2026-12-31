<?php

namespace App\Http\Requests;

use App\Assistant\AssistantSettings;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\Account;
use App\Support\PaymentReminders\PaymentReminderSettings;
use App\Support\Privacy\PersonalDataRequestSettings;
use App\Support\Uploads\SafeSvgRule;
use App\Support\Uploads\UploadTokenRule;
use App\Theme\ThemePresets;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminSettingRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;

    /** Hard size limit for the company logo, in kilobytes. */
    public const LOGO_MAX_KB = 2048;

    /**
     * Content types accepted for the company logo.
     *
     * @var list<string>
     */
    public const LOGO_MIME_TYPES = ['image/svg+xml'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'company_name' => ['nullable', 'string', 'max:255'],
            'company_address' => ['nullable', 'string', 'max:1000'],
            'company_phone' => ['nullable', 'string', 'max:50'],
            'company_email' => ['nullable', 'string', 'email', 'max:255'],
            // Logo diunggah sebagai token chunk upload (#835, U4); berkas dipromosikan
            // ke folder permanen di dalam transaksi penyimpanan setting.
            'logo_upload_id' => ['nullable', 'string', new UploadTokenRule('company_logo'), SafeSvgRule::forUploadToken()],
            'company_logo_svg' => ['nullable', 'string', 'max:262144', SafeSvgRule::forInlineMarkup()],
            'theme_preset' => ['sometimes', 'required', 'string', Rule::in(ThemePresets::all())],
            'contextual_help_enabled' => ['nullable', 'boolean'],
            'currency' => ['nullable', ...$this->supportedCurrencyRules()],
            'date_format' => ['nullable', 'string', 'max:20'],
            'number_format_decimal' => ['nullable', 'string', 'max:5'],
            'number_format_thousand' => ['nullable', 'string', 'max:5'],
            'number_format_hide_decimal' => ['nullable', 'boolean'],
            'mail_host' => ['nullable', 'string', 'max:255'],
            'mail_port' => ['nullable', 'string', 'max:10'],
            'mail_username' => ['nullable', 'string', 'max:255'],
            'mail_password' => ['nullable', 'string', 'max:255'],
            'mail_password_clear' => ['sometimes', 'boolean'],
            'mail_encryption' => ['nullable', 'string', 'max:20'],
            'mail_from_address' => ['nullable', 'string', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:255'],
            'test_email' => ['nullable', 'string', 'email', 'max:255'],

            // Authentication policy (managed by admins, stored in `settings`).
            'social_login_enabled' => ['nullable', 'boolean'],
            'social_login_jit_provisioning' => ['nullable', 'boolean'],
            'social_login_auto_link_by_email' => ['nullable', 'boolean'],
            'social_login_allow_personal' => ['nullable', 'boolean'],
            'password_login_enabled' => ['nullable', 'boolean'],
            'social_login_allowed_domains' => ['nullable', 'string', 'max:4000'],
            'social_login_allowed_tenants' => ['nullable', 'string', 'max:4000'],

            'security_log_retention_days' => ['nullable', 'integer', 'min:30', 'max:3650'],
            'security_log_failed_login_threshold' => ['nullable', 'integer', 'min:1', 'max:100'],
            'security_log_failed_login_window_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],

            // Akun laba/rugi pelepasan aset (#442): id akun daun di COA aktif.
            'asset_disposal_gain_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'asset_disposal_loss_account_id' => ['nullable', 'integer', 'exists:accounts,id'],

            // Akun persediaan dalam perjalanan (#495): akun daun aktif di COA aktif.
            'inventory_in_transit_account_id' => ['nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL pajak (T1A-PR2, blueprint §5.1): akun daun aktif di COA aktif.
            // Mapping pajak TIDAK disimpan di account_mappings.
            'tax_ppn_output_default_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'tax_ppn_input_default_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'tax_pph_prepaid_default_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'tax_pph_payable_default_account_id' => ['nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL selisih kurs (T2A-PR2, #1004): akun daun aktif di COA aktif.
            'fx_realized_gain_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'fx_realized_loss_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'fx_unrealized_gain_account_id' => ['nullable', 'integer', $this->postableAccountRule()],
            'fx_unrealized_loss_account_id' => ['nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL payroll (T3A-PR1, #1035): akun daun aktif di COA aktif.
            'payroll_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_pph21_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_bpjs_kesehatan_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_bpjs_ketenagakerjaan_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_salary_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_allowance_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_bpjs_employer_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payroll_thr_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL Treasury (T3B-PR1, #1036): akun daun aktif di COA aktif.
            'treasury_petty_cash_default_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'treasury_employee_advance_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'treasury_expense_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL Proyek (T4C-PR1, #1073): akun daun aktif di COA aktif.
            'project_unbilled_revenue_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'project_revenue_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'project_direct_cost_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'project_labor_absorption_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            // Langganan berulang (T4A-PR1, #1075).
            'subscription_revenue_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'subscription_deferred_revenue_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL konsolidasi & antar perusahaan (T4D-PR1, #1069): akun daun aktif di COA aktif.
            'intercompany_receivable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'intercompany_payable_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'intercompany_revenue_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'intercompany_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'translation_reserve_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'non_controlling_interest_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL manufaktur (T4B-PR1, #1071): akun daun aktif di COA aktif.
            'manufacturing_wip_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'manufacturing_overhead_applied_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'manufacturing_variance_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL Payment Gateway (T5B-PG-PR1, #1195): akun daun aktif di COA aktif.
            'payment_gateway_clearing_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'payment_gateway_fee_expense_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],

            // Default akun GL POS native (T6C-POS-PR1, #1244): akun daun aktif di COA aktif + ambang persetujuan selisih kas.
            'pos_cash_register_default_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'pos_inventory_shortage_clearing_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'pos_cash_overage_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'pos_cash_shortage_account_id' => ['bail', 'nullable', 'integer', $this->postableAccountRule()],
            'pos_shift_variance_approval_threshold' => ['bail', 'nullable', 'string', 'regex:/\\A\\d{1,16}(\\.\\d{1,2})?\\z/'],

            // Kesehatan sistem: ambang pemeriksaan (grup system_health) dan alamat admin notifikasi.
            'system_health_disk_warning_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'system_health_disk_failed_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'system_health_memory_warning_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'system_health_memory_failed_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'system_health_queue_failed_jobs_warning' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'system_health_scheduler_stale_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'system_health_db_connections_warning' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'system_health_alert_email' => ['nullable', 'string', 'email', 'max:255'],

            // Retensi arsip backup (grup backup). Default sama dengan config/backup.php.
            'backup_keep_all_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'backup_keep_daily_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'backup_keep_weekly_weeks' => ['nullable', 'integer', 'min:0', 'max:104'],
            'backup_keep_monthly_months' => ['nullable', 'integer', 'min:0', 'max:60'],
            'backup_keep_yearly_years' => ['nullable', 'integer', 'min:0', 'max:10'],
            'backup_max_storage_mb' => ['nullable', 'integer', 'min:100', 'max:100000'],

            // Pengingat tagihan otomatis (grup payment_reminder, #2248).
            'payment_reminder_enabled' => ['nullable', 'boolean'],
            'payment_reminder_days' => ['nullable', 'string', 'max:40', $this->reminderDaysRule()],
            'payment_reminder_locale' => ['nullable', 'string', Rule::in(PaymentReminderSettings::LOCALES)],

            // Batas waktu permintaan data pribadi (grup personal_data, #2263).
            PersonalDataRequestSettings::KEY_DEADLINE_HOURS => [
                'sometimes', 'required', 'integer', 'min:1', 'max:' . PersonalDataRequestSettings::MAX_DEADLINE_HOURS,
            ],
            // Pesanan melebihi stok (grup sales, #2261).
            'sales_backorder_enabled' => ['nullable', 'boolean'],

            // Asisten AI (grup assistant). API key tidak pernah dikembalikan mentah.
            'assistant_enabled' => ['nullable', 'boolean'],
            'assistant_mode' => ['nullable', 'string', Rule::in([
                AssistantSettings::MODE_OFF,
                AssistantSettings::MODE_GUIDE_ONLY,
                AssistantSettings::MODE_LLM,
            ])],
            'assistant_base_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
            'assistant_model' => ['nullable', 'string', 'max:255'],
            AssistantSettings::API_KEY => ['nullable', 'string', 'max:512'],
            AssistantSettings::API_KEY_CLEAR => ['sometimes', 'boolean'],
            'assistant_supports_tools' => ['nullable', 'boolean'],
            'assistant_supports_stream_usage' => ['nullable', 'boolean'],
            'assistant_max_context_units' => ['nullable', 'integer', 'min:256', 'max:1000000'],
            'assistant_max_output_units' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'assistant_daily_budget_units' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'assistant_timeout_connect' => ['nullable', 'integer', 'min:1', 'max:120'],
            'assistant_timeout_total' => ['nullable', 'integer', 'min:1', 'max:600'],
            'assistant_pseudonymize_people' => ['nullable', 'boolean'],
            'assistant_price_input_per_million' => ['nullable', 'string', 'regex:/^\d{0,12}(\.\d{1,6})?$/', 'max:20'],
            'assistant_price_output_per_million' => ['nullable', 'string', 'regex:/^\d{0,12}(\.\d{1,6})?$/', 'max:20'],
        ];
    }

    /**
     * Ambang "gagal" harus lebih besar dari ambang "peringatan" (disk dan memori).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ([
                'system_health_disk' => ['system_health_disk_warning_percent', 'system_health_disk_failed_percent'],
                'system_health_memory' => ['system_health_memory_warning_percent', 'system_health_memory_failed_percent'],
            ] as $pair) {
                [$warning, $failed] = $pair;

                if (! $this->filled($warning) || ! $this->filled($failed)) {
                    continue;
                }

                if ((int) $this->input($failed) <= (int) $this->input($warning)) {
                    $validator->errors()->add($failed, __('system_health.threshold_order'));
                }
            }

            // Retensi harian harus mencakup seluruh periode "simpan semua".
            if (
                $this->filled('backup_keep_all_days')
                && $this->filled('backup_keep_daily_days')
                && (int) $this->input('backup_keep_daily_days') < (int) $this->input('backup_keep_all_days')
            ) {
                $validator->errors()->add('backup_keep_daily_days', __('admin.backup.order_error'));
            }
        });
    }

    private function reminderDaysRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (PaymentReminderSettings::parseDays($value) === null) {
                $fail(__('payment_reminder.days_invalid', [
                    'stages' => (string) PaymentReminderSettings::MAX_STAGES,
                    'max' => (string) PaymentReminderSettings::MAX_DAYS,
                ]));
            }
        };
    }

    /**
     * Akun harus aktif, berada di COA aktif, dan bukan induk (daun).
     */
    private function postableAccountRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // Tolak bool/array/notasi non-ID sebelum query (mencegah 500 dan salah tipe).
            if (is_bool($value) || (! is_int($value) && ! (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1))) {
                $fail(__('account.not_postable'));

                return;
            }

            $isPostable = Account::query()
                ->whereKey($value)
                ->where('is_active', true)
                ->whereHas('coaVersion', fn ($query) => $query->where('status', 'active'))
                ->whereDoesntHave('children')
                ->exists();

            if (! $isPostable) {
                $fail(__('account.not_postable'));
            }
        };
    }
}
