<?php

use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Enums\Role;

// Kyle, 2026-12-04 (retraction): the status, its wording and the permission. Enum reads only: no DB.

it('keeps RETRACTED open, with the same word for staff and vendor', function () {
    expect(CaseStatus::RETRACTED->isTerminal())->toBeFalse()
        ->and(CaseStatus::RETRACTED->label())->toBe('Retracted')
        ->and(CaseStatus::RETRACTED->vendorLabel())->toBe('Retracted')
        ->and(CaseStatus::RETRACTED->tone())->toBe('warning')
        ->and(CaseStatus::RETRACTED->vendorTone())->toBe('warning');
});

it('lets the vendor edit only a draft or a retracted request', function () {
    foreach (CaseStatus::cases() as $status) {
        expect($status->isVendorEditable())->toBe(in_array($status, [CaseStatus::DRAFT, CaseStatus::RETRACTED], true), $status->value);
    }
});

it('allows retraction from exactly the eight statuses before the PS decides', function () {
    $retractable = array_values(array_filter(CaseStatus::cases(), fn (CaseStatus $s) => $s->isRetractable()));

    expect($retractable)->toBe([
        CaseStatus::SUBMITTED, CaseStatus::CMO_INTAKE, CaseStatus::IN_REVIEW, CaseStatus::READY_FOR_FILE,
        CaseStatus::FILE_PREPARED, CaseStatus::WITH_LEGAL, CaseStatus::WITH_PS, CaseStatus::RETURNED_TO_CMO,
    ]);
});

it('gives case.retract_own a label and grants it to the vendor role only', function () {
    expect(Permission::CaseRetractOwn->value)->toBe('case.retract_own')
        ->and(Permission::CaseRetractOwn->label())->not->toBe('')
        ->and(Permission::CaseRetractOwn->group())->toBe('Case work')
        ->and(Role::VendorApplicant->permissions())->toContain(Permission::CaseRetractOwn);

    foreach (Role::cases() as $role) {
        if ($role !== Role::VendorApplicant) {
            expect($role->permissions())->not->toContain(Permission::CaseRetractOwn, $role->value);
        }
    }
});
