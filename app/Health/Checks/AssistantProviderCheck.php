<?php

namespace App\Health\Checks;

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use App\Services\Assistant\AssistantConnectionTester;
use App\Services\Assistant\Llm\LlmClientException;
use Illuminate\Support\Facades\Log;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Status penyedia LLM Asisten. Probe jaringan hanya dilakukan saat asisten aktif dalam
 * mode `llm`; selain itu hasil ringkas tanpa panggilan keluar. Hasil probe di-cache
 * 10 menit (lihat AssistantConnectionTester). Pesan tidak memuat api_key atau URL.
 */
class AssistantProviderCheck extends Check
{
    public function run(): Result
    {
        $enabled = (bool) Setting::get('assistant_enabled', false);
        $mode = (string) Setting::get('assistant_mode', AssistantSettings::MODE_OFF);

        if (! $enabled || $mode !== AssistantSettings::MODE_LLM) {
            return Result::make()
                ->ok('Asisten AI tidak aktif dalam mode LLM; pemeriksaan penyedia dilewati.')
                ->meta(['mode' => $mode, 'enabled' => $enabled])
                ->shortSummary('Nonaktif');
        }

        try {
            $probe = app(AssistantConnectionTester::class)->probeCached();
        } catch (Throwable $exception) {
            Log::warning('assistant.provider_check_exception', ['exception' => class_basename($exception)]);

            return Result::make()
                ->failed('Pemeriksaan penyedia asisten gagal (' . class_basename($exception) . ').')
                ->meta(['code' => LlmClientException::CONNECTION_ERROR]);
        }

        if (! $probe->ok) {
            return Result::make()
                ->failed('Penyedia asisten tidak dapat diuji (' . ($probe->errorCode ?? 'unknown') . ').')
                ->meta(['latency_ms' => $probe->latencyMs, 'code' => $probe->errorCode ?? 'unknown']);
        }

        $meta = ['latency_ms' => $probe->latencyMs, 'supports_tools' => $probe->supportsTools];

        if (! $probe->supportsTools) {
            return Result::make()
                ->meta($meta)
                ->warning('Penyedia asisten merespons, tetapi tidak mengembalikan tool call.');
        }

        return Result::make()
            ->meta($meta)
            ->ok('Penyedia asisten merespons dan mendukung tool call.')
            ->shortSummary($probe->latencyMs . ' ms');
    }
}
