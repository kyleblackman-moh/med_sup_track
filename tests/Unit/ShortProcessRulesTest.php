<?php

use App\Enums\CaseStatus as S;
use App\Enums\Permission as P;
use App\Models\ProcurementCase;
use App\Workflow\CaseHolders;
use App\Workflow\ShortProcess;
use App\Workflow\TransitionRules;
use Tests\TestCase;

// Kyle, 2026-12-10: Vendor -> CMO -> Vendor, switched by one setting. No database.

uses(TestCase::class);

it('sends a case from the CMO straight to Letter Issued, and to review no longer', function () {
    config([ShortProcess::CONFIG => true]);

    expect(TransitionRules::find(S::CMO_INTAKE, S::LETTER_ISSUED)?->code)->toBe('T20')
        ->and(TransitionRules::find(S::CMO_INTAKE, S::LETTER_ISSUED)->permission)->toBe(P::LetterIssue->value)
        ->and(TransitionRules::find(S::CMO_INTAKE, S::IN_REVIEW))->toBeNull()
        // A case already past the CMO finishes under the full process.
        ->and(TransitionRules::find(S::IN_REVIEW, S::READY_FOR_FILE)?->code)->toBe('T4')
        ->and(TransitionRules::find(S::NON_OBJECTION_GRANTED, S::LETTER_ISSUED)?->code)->toBe('T13')
        ->and(CaseHolders::stageOwnerRole(S::LETTER_ISSUED))->toBe('cmo');
});

it('brings the full process back with the setting off', function () {
    config([ShortProcess::CONFIG => false]);

    expect(TransitionRules::find(S::CMO_INTAKE, S::IN_REVIEW)?->code)->toBe('T3')
        ->and(TransitionRules::find(S::CMO_INTAKE, S::LETTER_ISSUED))->toBeNull();
});

it('waits for the priority and the hardcopy answer, and takes No as an answer', function () {
    $case = new ProcurementCase;
    expect(ShortProcess::unanswered($case))->toBe(['priority', 'hardcopy']);

    $case->forceFill(['priority' => 'VITAL']);
    expect(ShortProcess::unanswered($case))->toBe(['hardcopy']);

    $no = (clone $case)->forceFill(['hardcopy_answered_no_at' => now()]);
    $yes = (clone $case)->forceFill(['hardcopy_received_on' => '2026-12-10']);
    expect(ShortProcess::unanswered($no))->toBe([])
        ->and($no->hardcopyReceived())->toBeFalse()
        ->and(ShortProcess::unanswered($yes))->toBe([]);
});
