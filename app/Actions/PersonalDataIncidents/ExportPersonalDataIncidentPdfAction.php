<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataIncidents;

use App\DTOs\Pdf\RenderedDocument;
use App\Models\PersonalDataIncident;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use Illuminate\Support\Carbon;

/**
 * Berita acara insiden kebocoran data pribadi (#2282). Hanya memuat metadata insiden non-PII, linimasa tenggat 72 jam,
 * status pemberitahuan, dan persetujuan penutupan dua orang.
 */
final class ExportPersonalDataIncidentPdfAction
{
    public function __construct(
        private readonly BrandedPdfRenderer $renderer,
        private readonly CompanyBrandingResolver $branding,
    ) {}

    public function execute(PersonalDataIncident $incident): RenderedDocument
    {
        $incident->loadMissing(['company', ...PersonalDataIncident::RESOURCE_RELATIONS]);
        $branding = $this->branding->resolve($incident->company);
        $title = __('personal_data_incident.pdf.title');
        $deadlineState = $incident->deadlineState();
        $categories = implode(
            ', ',
            array_map(
                static fn (string $category): string => __('personal_data_incident.category.' . $category),
                $incident->affected_data_categories,
            ),
        );

        $content = $this->renderer->render('pdf.personal-data-incident', [
            'locale' => str_starts_with(app()->getLocale(), 'en') ? 'en' : 'id',
            'branding' => $branding,
            'document' => (object) ['title' => $title, 'number' => $incident->incident_number],
            'incident' => $incident,
            'details' => [
                __('personal_data_incident.pdf.reference_ulid') => $incident->ulid,
                __('personal_data_incident.pdf.title_field') => $incident->title,
                __('personal_data_incident.pdf.branch') => $incident->branch !== null ? $incident->branch->name : __('personal_data_incident.branch_all'),
                __('personal_data_incident.pdf.severity') => __('personal_data_incident.severity.' . $incident->severity),
                __('personal_data_incident.pdf.status') => __('personal_data_incident.status.' . $incident->status),
                __('personal_data_incident.pdf.detected_at') => $this->moment($incident->detected_at, $incident->reporter?->name),
                __('personal_data_incident.pdf.deadline_at') => $this->moment($incident->deadline_at, null)
                    . ($deadlineState !== null ? ' (' . __('personal_data_incident.deadline.' . $deadlineState) . ')' : ''),
                __('personal_data_incident.pdf.categories') => $categories,
                __('personal_data_incident.pdf.estimated_count') => $incident->estimated_affected_count === null
                    ? '-'
                    : (string) $incident->estimated_affected_count,
                __('personal_data_incident.pdf.authority_notified') => $this->moment($incident->authority_notified_at, null),
                __('personal_data_incident.pdf.subjects_notified') => $this->moment($incident->subjects_notified_at, null),
                __('personal_data_incident.pdf.notification_reference') => $incident->notification_reference ?: '-',
                __('personal_data_incident.pdf.close_initiator') => $incident->closer !== null ? $incident->closer->name : '-',
                __('personal_data_incident.pdf.close_approver') => $this->moment($incident->closed_at, $incident->closeApprover?->name),
            ],
        ]);

        return new RenderedDocument($incident->incident_number . '.pdf', $content, $title, $incident->incident_number, $branding->name);
    }

    private function moment(?Carbon $time, ?string $actor): string
    {
        return $time === null ? '-' : $time->format('d/m/Y H:i T') . ($actor === null ? '' : ', ' . $actor);
    }
}
