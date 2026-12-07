<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\PayrollTaxPreviewRequest;
use App\Services\Hr\BpjsCalculator;
use App\Services\Hr\Pph21TerCalculator;
use Illuminate\Http\JsonResponse;

/**
 * Simulasi PPh 21 TER bulanan & rekonsiliasi Desember serta iuran BPJS (T3A-PR4, #1037).
 *
 * Tidak menulis ke database: hanya menjalankan kalkulator stateless.
 */
class PayrollTaxPreviewController extends Controller
{
    public function __invoke(
        PayrollTaxPreviewRequest $request,
        BpjsCalculator $bpjs,
        Pph21TerCalculator $pph21,
    ): JsonResponse {
        $validated = $request->validated();

        $asOf = (string) $validated['as_of_date'];
        $ptkp = (string) $validated['ptkp_code'];
        $method = (string) ($validated['method'] ?? Pph21TerCalculator::METHOD_GROSS);

        $bpjsResult = null;

        if (isset($validated['bpjs_wage'])) {
            $bpjsResult = $bpjs->calculate(
                wage: (string) $validated['bpjs_wage'],
                asOfDate: $asOf,
                participation: (array) ($validated['participation'] ?? []),
                jkkProgram: isset($validated['jkk_program']) ? (string) $validated['jkk_program'] : null,
            );
        }

        if ($validated['mode'] === 'december') {
            $december = $pph21->calculateDecemberAnnualization(
                ytdTaxableGross: (string) $validated['ytd_taxable_gross'],
                ytdEmployeeJhtJp: (string) $validated['ytd_employee_jht_jp'],
                ytdPph21Paid: (string) $validated['ytd_pph21_paid'],
                monthsWorked: (int) $validated['months_worked'],
                ptkpCode: $ptkp,
                asOfDate: $asOf,
                method: $method,
            );

            return response()->json([
                'mode' => 'december',
                'pph21' => $december,
                'bpjs' => $bpjsResult,
            ]);
        }

        $monthly = $pph21->calculateMonthlyTer(
            taxableGross: (string) $validated['taxable_gross'],
            ptkpCode: $ptkp,
            asOfDate: $asOf,
            method: $method,
        );

        return response()->json([
            'mode' => 'monthly',
            'pph21' => $monthly,
            'bpjs' => $bpjsResult,
        ]);
    }
}
