<?php

use App\Models\ProcurementType;
use App\Submissions\ProcurementTypeProfile;
use App\Support\FormDocumentText;
use Database\Seeders\ProcurementTypeSeeder;

// Kyle, 2026-12-09: the request form has its own Signed Document upload, and its rows are shaded alternately.

beforeEach(function () {
    $this->seed(ProcurementTypeSeeder::class);
});

it('lists an optional Signed Document upload, last, on every request form type', function (string $code) {
    $documents = ProcurementType::where('code', $code)->firstOrFail()->documents()->orderBy('sort_order')->get();
    $signed = $documents->last();

    expect($signed->purpose->value)->toBe('signed_request')
        ->and($signed->label)->toBe(FormDocumentText::SIGNED_LABEL)
        ->and(FormDocumentText::SIGNED_LABEL)->toBe('Upload Signed Documents')
        ->and($signed->hint)->toBe(FormDocumentText::HINTS['signed_request'])
        ->and((bool) $signed->is_required)->toBeFalse();
})->with(ProcurementTypeProfile::REQUEST_TYPES);

it('shades alternate document rows', function () {
    expect(file_get_contents(resource_path('js/components/requests/supporting-documents.tsx')))
        ->toContain('<tr className="border-accent even:bg-base-200/50 align-top">');
});
