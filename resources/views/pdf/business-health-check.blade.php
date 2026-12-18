@php
    $gradeColors = [
        'very_healthy' => ['#14532d', '#dcfce7'],
        'healthy' => ['#166534', '#ecfccb'],
        'fair' => ['#854d0e', '#fef9c3'],
        'watch' => ['#9a3412', '#ffedd5'],
        'critical' => ['#991b1b', '#fee2e2'],
        'needs_attention' => ['#854d0e', '#fef9c3'],
        'not_applicable' => ['#475569', '#f1f5f9'],
    ];
    $colorFor = fn($key) => $gradeColors[(string) $key] ?? $gradeColors['not_applicable'];
    [$gradeText, $gradeBg] = $colorFor($check->health_grade);
    $delta =
        $check->previous_overall_score === null
            ? null
            : bcsub((string) $check->overall_score, (string) $check->previous_overall_score, 2);
    $summary = (array) $check->executive_summary;
    $dimensions = (array) $check->dimensions_payload;
    $recommendations = (array) $check->priority_recommendations;
    $fmt = fn($value) => $benchmarks->formatNumber((string) $value, $locale);
    $date = fn($value) => \Illuminate\Support\Carbon::parse($value)->format('d/m/Y');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}">

<head>
    <meta charset="UTF-8">
    <title>{{ $t('document_title') }}</title>
    <style>
        @page {
            margin: 28mm 16mm 22mm 16mm;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9pt;
            color: #1e293b;
        }

        .header {
            position: fixed;
            top: -22mm;
            left: 0;
            right: 0;
            height: 18mm;
            border-bottom: 1.5px solid #0f172a;
        }

        .footer {
            position: fixed;
            bottom: -16mm;
            left: 0;
            right: 0;
            height: 10mm;
            font-size: 7pt;
            color: #64748b;
            border-top: 1px solid #cbd5e1;
            padding-top: 2mm;
        }

        table {
            border-collapse: collapse;
            width: 100%;
        }

        .logo {
            width: 14mm;
            height: 14mm;
        }

        .logo img {
            max-width: 14mm;
            max-height: 14mm;
        }

        .monogram {
            width: 13mm;
            height: 13mm;
            background: #0f172a;
            color: #ffffff;
            text-align: center;
            font-size: 12pt;
            font-weight: bold;
            line-height: 13mm;
        }

        .company {
            font-size: 12pt;
            font-weight: bold;
            color: #0f172a;
        }

        .doc-title {
            font-size: 9pt;
            color: #475569;
        }

        h1 {
            font-size: 15pt;
            margin: 4mm 0 1mm 0;
            color: #0f172a;
        }

        h2 {
            font-size: 10.5pt;
            margin: 6mm 0 2mm 0;
            color: #0f172a;
            border-bottom: 1px solid #cbd5e1;
            padding-bottom: 1mm;
        }

        .meta td {
            padding: 0.8mm 2mm 0.8mm 0;
            font-size: 8.5pt;
            vertical-align: top;
        }

        .meta .k {
            color: #64748b;
            width: 32mm;
        }

        .score-box {
            border: 1px solid #cbd5e1;
            margin-top: 3mm;
        }

        .score-box td {
            padding: 3mm;
            vertical-align: middle;
        }

        .score {
            font-size: 30pt;
            font-weight: bold;
            color: #0f172a;
            line-height: 1;
        }

        .badge {
            display: inline-block;
            padding: 1mm 3mm;
            font-size: 8pt;
            font-weight: bold;
        }

        .muted {
            color: #64748b;
        }

        ul {
            margin: 1mm 0 0 0;
            padding-left: 5mm;
        }

        li {
            margin-bottom: 1mm;
        }

        .grid th {
            background: #0f172a;
            color: #ffffff;
            font-size: 7.5pt;
            text-align: left;
            padding: 1.6mm 2mm;
        }

        .grid td {
            border-bottom: 1px solid #e2e8f0;
            padding: 1.6mm 2mm;
            font-size: 8pt;
            vertical-align: top;
        }

        .grid .num {
            text-align: right;
        }

        .dim-title {
            background: #f1f5f9;
            font-weight: bold;
            font-size: 8.5pt;
        }

        .nobreak {
            page-break-inside: avoid;
        }

        .two td {
            width: 50%;
            vertical-align: top;
            padding-right: 4mm;
        }
    </style>
</head>

<body>
    <div class="header">
        <table>
            <tr>
                <td class="logo" style="width: 16mm;">
                    @if ($logoDataUri)
                        <img src="{{ $logoDataUri }}" alt="">
                    @else
                        <div class="monogram">{{ $monogram }}</div>
                    @endif
                </td>
                <td>
                    <div class="company">{{ $companyName }}</div>
                    <div class="doc-title">{{ $t('document_title') }}</div>
                </td>
                <td style="text-align: right;" class="muted">
                    {{ $t('generated_on', ['date' => $date($check->generated_at)]) }}</td>
            </tr>
        </table>
    </div>
    <div class="footer">{{ $t('footer') }}</div>

    <h1>{{ $check->title }}</h1>
    <table class="meta">
        <tr>
            <td class="k">{{ $t('period') }}</td>
            <td>{{ $date($check->period_start) }} - {{ $date($check->period_end) }}</td>
        </tr>
        @if ($check->comparison_start && $check->comparison_end)
            <tr>
                <td class="k">{{ $t('comparison_period') }}</td>
                <td>{{ $date($check->comparison_start) }} - {{ $date($check->comparison_end) }}</td>
            </tr>
        @endif
        <tr>
            <td class="k">{{ $t('scope') }}</td>
            <td>{{ $check->branch_id === null ? $t('scope_company') : $t('scope_branch', ['branch' => (string) $branchName]) }}
            </td>
        </tr>
        <tr>
            <td class="k">{{ $t('profile') }}</td>
            <td>{{ $profileName }}</td>
        </tr>
        <tr>
            <td class="k">{{ $t('narrative_source') }}</td>
            <td>{{ $t('narrative_sources.' . $check->narrative_source) }}</td>
        </tr>
    </table>

    <table class="score-box nobreak">
        <tr>
            <td style="width: 42mm;">
                <div class="score">{{ $fmt($check->overall_score) }}</div>
                <div class="muted" style="font-size: 7.5pt;">{{ $t('overall_score') }} {{ $t('out_of') }}</div>
            </td>
            <td style="width: 38mm;">
                <span class="badge"
                    style="color: {{ $gradeText }}; background: {{ $gradeBg }};">{{ $label('grades.' . $check->health_grade) }}</span>
            </td>
            <td>
                <table class="meta">
                    <tr>
                        <td class="k">{{ $t('completeness') }}</td>
                        <td>{{ $fmt($check->data_completeness_pct) }}%</td>
                    </tr>
                    @if ($check->previous_overall_score !== null)
                        <tr>
                            <td class="k">{{ $t('previous_score') }}</td>
                            <td>{{ $fmt($check->previous_overall_score) }}</td>
                        </tr>
                        <tr>
                            <td class="k">{{ $t('change') }}</td>
                            <td>{{ bccomp((string) $delta, '0', 2) > 0 ? '+' : '' }}{{ $fmt($delta) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <h2>{{ $t('executive_summary') }}</h2>
    <p style="line-height: 1.45;">{{ (string) ($summary['narrative'] ?? '') }}</p>
    <table class="two">
        <tr>
            <td>
                <strong>{{ $t('positive_highlights') }}</strong>
                @if (!empty($summary['positive_highlights']))
                    <ul>
                        @foreach ((array) $summary['positive_highlights'] as $line)
                            <li>{{ (string) $line }}</li>
                        @endforeach
                    </ul>
                @else
                    <div class="muted">{{ $t('none') }}</div>
                @endif
            </td>
            <td>
                <strong>{{ $t('warning_highlights') }}</strong>
                @if (!empty($summary['warning_highlights']))
                    <ul>
                        @foreach ((array) $summary['warning_highlights'] as $line)
                            <li>{{ (string) $line }}</li>
                        @endforeach
                    </ul>
                @else
                    <div class="muted">{{ $t('none') }}</div>
                @endif
            </td>
        </tr>
    </table>

    <h2>{{ $t('dimensions') }}</h2>
    <table class="grid">
        <thead>
            <tr>
                <th>{{ $t('dimension') }}</th>
                <th class="num" style="width: 18mm;">{{ $t('weight') }}</th>
                <th class="num" style="width: 18mm;">{{ $t('score') }}</th>
                <th style="width: 32mm;">{{ $t('grade') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($dimensions as $dimension)
                @php [$dt, $db] = $colorFor($dimension['grade'] ?? 'not_applicable'); @endphp
                <tr>
                    <td>{{ (string) ($dimension['label'] ?? '') }}</td>
                    <td class="num">{{ $fmt($dimension['effective_weight'] ?? '0.00') }}%</td>
                    <td class="num">{{ ($dimension['score'] ?? null) === null ? '-' : $fmt($dimension['score']) }}
                    </td>
                    <td>
                        @if (($dimension['grade'] ?? null) !== null)
                            <span class="badge"
                                style="color: {{ $dt }}; background: {{ $db }};">{{ $label('grades.' . $dimension['grade']) }}</span>
                        @else
                            <span class="muted">{{ $t('not_scored') }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>{{ $t('indicators') }}</h2>
    <table class="grid">
        <thead>
            <tr>
                <th>{{ $t('indicator') }}</th>
                <th style="width: 30mm;">{{ $t('value') }}</th>
                <th style="width: 44mm;">{{ $t('target') }}</th>
                <th style="width: 24mm;">{{ $t('status') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($dimensions as $dimension)
                <tr class="dim-title">
                    <td colspan="4">{{ (string) ($dimension['label'] ?? '') }}</td>
                </tr>
                @foreach ((array) ($dimension['indicators'] ?? []) as $indicator)
                    @php [$it, $ib] = $colorFor($indicator['status'] ?? 'not_applicable'); @endphp
                    <tr>
                        <td>{{ (string) ($indicator['code'] ?? '') }} - {{ (string) ($indicator['label'] ?? '') }}
                        </td>
                        <td>{{ (string) ($indicator['value_label'] ?? '') }}</td>
                        <td>{{ (string) ($indicator['target_benchmark'] ?? '') }}</td>
                        <td><span class="badge"
                                style="color: {{ $it }}; background: {{ $ib }};">{{ (string) ($indicator['status_label'] ?? '') }}</span>
                        </td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <h2>{{ $t('recommendations') }}</h2>
    @if ($recommendations === [])
        <p class="muted">{{ $t('no_recommendations') }}</p>
    @else
        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 20mm;">{{ $t('priority') }}</th>
                    <th>{{ $t('recommendation') }}</th>
                    <th style="width: 40mm;">{{ $t('target') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($recommendations as $recommendation)
                    @php
                        $level = (string) ($recommendation['priority_level'] ?? 'low');
                        [$rt, $rb] = match ($level) {
                            'high' => $colorFor('critical'),
                            'medium' => $colorFor('fair'),
                            default => $colorFor('healthy'),
                        };
                    @endphp
                    <tr class="nobreak">
                        <td><span class="badge"
                                style="color: {{ $rt }}; background: {{ $rb }};">{{ $label('priorities.' . $level) }}</span>
                        </td>
                        <td>
                            <strong>{{ (string) ($recommendation['indicator_code'] ?? '') }} -
                                {{ (string) ($recommendation['title'] ?? '') }}</strong>
                            <div>{{ (string) ($recommendation['action_detail'] ?? '') }}</div>
                            <div class="muted">{{ (string) ($recommendation['current_value'] ?? '') }}</div>
                        </td>
                        <td>{{ (string) ($recommendation['target_benchmark'] ?? '') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>

</html>
