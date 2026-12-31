<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\DTOs\Pdf\RenderedDocument;
use App\Models\PersonalDataRequest;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use App\Support\Privacy\PersonalDataInventory;
use Illuminate\Support\Carbon;

/**
 * Berita acara penghapusan data pribadi (#2263). Isinya hanya nomor permintaan, ULID subjek, nama tabel dan kolom, jumlah,
 * pelaku, dan waktu; nama, kontak, dan teks bebas tidak dicetak.
 *
 * @phpstan-import-type InventorySummary from PersonalDataInventory
 */
final class ExportDeletionRecordPdfAction
{
    public function __construct(
        private readonly BrandedPdfRenderer $renderer,
        private readonly CompanyBrandingResolver $branding,
    ) {}

    public function execute(PersonalDataRequest $request): RenderedDocument
    {
        if ($request->type !== PersonalDataRequest::TYPE_DELETION) {
            throw PersonalDataRequestWorkflowAction::typeMismatch();
        }

        if ($request->status !== PersonalDataRequest::STATUS_COMPLETED) {
            throw PersonalDataRequestWorkflowAction::invalidStatus($request);
        }

        $request->loadMissing(['company', ...PersonalDataRequest::RESOURCE_RELATIONS]);
        $branding = $this->branding->resolve($request->company);
        $title = __('personal_data.pdf.title');
        /** @var InventorySummary $result */
        $result = $request->result;

        $content = $this->renderer->render('pdf.personal-data-deletion', [
            'locale' => str_starts_with(app()->getLocale(), 'en') ? 'en' : 'id',
            'branding' => $branding,
            'document' => (object) ['title' => $title, 'number' => $request->request_number],
            'details' => [
                __('personal_data.pdf.subject') => __('personal_data.subject.' . $request->subject_type) . ' ' . $request->subject_ulid,
                __('personal_data.pdf.received') => $this->moment($request->received_at, $request->registrar?->name),
                __('personal_data.pdf.verified') => $this->moment($request->verified_at, $request->verifier?->name),
                __('personal_data.pdf.approved') => $this->moment($request->approved_at, $request->approver?->name),
                __('personal_data.pdf.executed') => $this->moment($request->completed_at, $request->completer?->name),
                __('personal_data.pdf.notified') => $request->notified_at === null
                    ? __('personal_data.pdf.not_notified')
                    : $this->moment($request->notified_at, $request->notifier?->name),
            ],
            'result' => $result,
        ]);

        return new RenderedDocument($request->request_number . '.pdf', $content, $title, $request->request_number, $branding->name);
    }

    private function moment(?Carbon $time, ?string $actor): string
    {
        return $time === null ? '-' : $time->format('d/m/Y H:i T') . ($actor === null ? '' : ', ' . $actor);
    }
}
