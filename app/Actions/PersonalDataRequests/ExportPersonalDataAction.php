<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\Casts\SafeEncryptedString;
use App\Exports\PersonalData\PersonalDataExport;
use App\Exports\PersonalData\PersonalDataSheet;
use App\Models\EmployeeHrProfile;
use App\Models\PersonalDataRequest;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use App\Support\ExportStorage;
use App\Support\Privacy\PersonalDataColumn;
use App\Support\Privacy\PersonalDataMap;
use App\Support\Privacy\PersonalDataRows;
use App\Support\Privacy\PersonalDataSource;
use App\Support\Privacy\PersonalDataSubjectLocator;
use Illuminate\Support\Facades\DB;

/**
 * Berkas Excel berisi data yang disimpan tentang subjek permintaan akses, satu lembar per tabel (#2263).
 *
 * Hanya setelah identitas diperiksa dan selama permintaannya masih terbuka. Berkasnya tidak disimpan di server. Kata sandi,
 * token, dan hash tidak pernah disertakan.
 */
final class ExportPersonalDataAction
{
    public function __construct(
        private readonly PersonalDataRows $rows,
        private readonly PersonalDataSubjectLocator $subjects,
    ) {}

    public function execute(PersonalDataRequest $request, User $actor): string
    {
        return TransactionRetrier::run(function () use ($request, $actor): string {
            $locked = PersonalDataRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->type !== PersonalDataRequest::TYPE_ACCESS) {
                throw PersonalDataRequestWorkflowAction::typeMismatch();
            }

            if ($locked->status !== PersonalDataRequest::STATUS_VERIFIED) {
                throw PersonalDataRequestWorkflowAction::invalidStatus($locked);
            }

            if ($this->subjects->find($locked->subject_type, $locked->subject_id, $locked->company_id) === null) {
                throw DeletionPreconditions::subjectUnavailable();
            }

            $content = ExportStorage::raw(new PersonalDataExport($this->sheets($locked)));
            $locked->update(['exported_at' => now(), 'exported_by' => $actor->id]);

            return $content;
        });
    }

    /**
     * @return list<PersonalDataSheet>
     */
    private function sheets(PersonalDataRequest $request): array
    {
        $sheets = [new PersonalDataSheet(__('personal_data.export.summary'), [
            __('personal_data.export.field'),
            __('personal_data.export.value'),
        ], [
            [__('personal_data.export.request_number'), $request->request_number],
            [__('personal_data.export.subject_type'), __('personal_data.subject.' . $request->subject_type)],
            [__('personal_data.export.created_at'), now()->format('Y-m-d H:i T')],
            [__('personal_data.export.scope'), __('personal_data.export.scope_note')],
        ])];

        $sources = PersonalDataMap::sources($request->subject_type);
        $definitionLabels = $this->customFieldDefinitionLabels($sources);

        foreach ($sources as $source) {
            $columns = $source->exportedColumns();

            if ($columns === []) {
                continue;
            }

            $rows = $this->rows->query($request->subject_type, $request->subject_id, $source, $request->company_id)
                ->orderBy($source->primaryKey)
                ->get(array_keys($columns));

            if ($rows->isNotEmpty()) {
                $sheets[] = new PersonalDataSheet(
                    count($sheets) . '. ' . __('personal_data.table.' . $source->table),
                    array_map(static fn (string $name): string => __('personal_data.column.' . $name), array_keys($columns)),
                    $rows->map(fn (object $row): array => $this->values($source, $columns, (array) $row, $definitionLabels))->values()->all(),
                );
            }
        }

        return $sheets;
    }

    /**
     * Label definisi custom field dimuat sekali sebelum loop lembar, bukan per baris nilai.
     *
     * @param  array<string, PersonalDataSource>  $sources
     * @return array<int, string|null>
     */
    private function customFieldDefinitionLabels(array $sources): array
    {
        foreach ($sources as $source) {
            if ($source->table === 'custom_field_values') {
                return DB::table('custom_field_definitions')->pluck('label', 'id')->all();
            }
        }

        return [];
    }

    /**
     * @param  array<string, PersonalDataColumn>  $columns
     * @param  array<string, mixed>  $row
     * @param  array<int, string|null>  $definitionLabels
     * @return list<string|null>
     */
    private function values(PersonalDataSource $source, array $columns, array $row, array $definitionLabels): array
    {
        $values = [];

        foreach ($columns as $name => $column) {
            $value = $row[$name] ?? null;

            if ($column->encrypted) {
                $value = (new SafeEncryptedString)->get(new EmployeeHrProfile, $name, $value, $row);
            } elseif ($source->table === 'custom_field_values' && $name === 'custom_field_definition_id') {
                $value = $value === null ? null : ($definitionLabels[(int) $value] ?? null);
            }

            $values[] = $value === null ? null : (string) $value;
        }

        return $values;
    }
}
