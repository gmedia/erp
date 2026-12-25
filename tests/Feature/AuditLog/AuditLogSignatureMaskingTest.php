<?php

use App\Exports\AuditLogExport;
use App\Http\Resources\AuditLogs\AuditLogResource;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class)->group('audit-logs');

test('company pdf_signature_path is masked in audit log resource and export without hiding the change', function () {
    $oldPath = 'companies/signatures/old-signature-secret.png';
    $newPath = 'companies/signatures/new-signature-secret.png';

    $company = Company::factory()->create(['pdf_signature_path' => $oldPath]);
    Activity::query()->delete();

    $company->update(['pdf_signature_path' => $newPath]);

    $activity = Activity::query()
        ->where('subject_type', Company::class)
        ->where('subject_id', $company->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->attribute_changes['old'])->toHaveKey('pdf_signature_path')
        ->and($activity->attribute_changes['attributes'])->toHaveKey('pdf_signature_path');

    // The model attribute itself is not mutated by rendering the resource.
    expect($company->fresh()->pdf_signature_path)->toBe($newPath);

    $resourceData = (new AuditLogResource($activity))->toArray(request());
    $json = json_encode($resourceData, JSON_THROW_ON_ERROR);
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['attribute_changes']['old'])->toHaveKey('pdf_signature_path')
        ->and($decoded['attribute_changes']['old']['pdf_signature_path'])->toBe('[hidden]')
        ->and($decoded['attribute_changes']['attributes'])->toHaveKey('pdf_signature_path')
        ->and($decoded['attribute_changes']['attributes']['pdf_signature_path'])->toBe('[hidden]')
        ->and($json)->not->toContain($oldPath)
        ->and($json)->not->toContain($newPath)
        ->and($json)->not->toContain('companies/signatures');

    $exportRow = (new AuditLogExport)->map($activity->fresh());
    $changesColumn = json_decode($exportRow[6], true, 512, JSON_THROW_ON_ERROR);

    expect($changesColumn['old']['pdf_signature_path'])->toBe('[hidden]')
        ->and($changesColumn['attributes']['pdf_signature_path'])->toBe('[hidden]')
        ->and(json_encode($exportRow, JSON_THROW_ON_ERROR))->not->toContain($newPath);
});
