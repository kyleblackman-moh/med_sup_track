<?php

use App\Notifications\Cases\CaseAssigned;
use App\Notifications\Cases\CaseSubmitted;
use App\Notifications\Cases\FileSentToLegal;
use App\Notifications\Cases\FileSentToPs;
use App\Notifications\Cases\HardcopyReceived;
use App\Notifications\Cases\ReturnedToCmo;

// Kyle, 2026-12-03 (Group F): "Case {ref} ({item}) is now with {unit} and needs your action." No DB.

it('starts each unit move email with the unit sentence', function (string $class, ?string $detail, string $line) {
    $note = new $class('01JCASE', 'NR-2026-000012', 'Ad Hoc Emergency', 'With Legal', $detail, 'Paracetamol 500 mg');

    expect($note->unitLine())->toBe($line);
})->with([
    'submitted' => [CaseSubmitted::class, null, "Case NR-2026-000012 (Paracetamol 500 mg) is now with CMO's Office and needs your action."],
    'technocrats' => [CaseAssigned::class, 'Technocrats', 'Case NR-2026-000012 (Paracetamol 500 mg) is now with Technocrats and needs your action.'],
    'cab' => [CaseAssigned::class, 'CAB', 'Case NR-2026-000012 (Paracetamol 500 mg) is now with CAB and needs your action.'],
    'legal' => [FileSentToLegal::class, null, 'Case NR-2026-000012 (Paracetamol 500 mg) is now with Legal Unit and needs your action.'],
    'ps' => [FileSentToPs::class, null, 'Case NR-2026-000012 (Paracetamol 500 mg) is now with PS Office and needs your action.'],
    'returned' => [ReturnedToCmo::class, 'Legal Unit', "Case NR-2026-000012 (Paracetamol 500 mg) is now with CMO's Office and needs your action."],
]);

it('leaves the item out when there is none, and has no unit sentence for other events', function () {
    expect((new FileSentToLegal('01JCASE', 'NR-1', 'Tender', 'With Legal'))->unitLine())->toBe('Case NR-1 is now with Legal Unit and needs your action.')
        ->and((new HardcopyReceived('01JCASE', 'NR-1', 'Tender', 'In Review'))->unitLine())->toBeNull();
});
