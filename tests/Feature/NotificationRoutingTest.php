<?php

use App\Enums\CaseStatus as S;
use App\Enums\Role;
use App\Events\CaseTransitioned;
use App\Events\DocumentQuarantined;
use App\Events\HardcopyRecorded;
use App\Events\PasswordChanged;
use App\Models\CaseAssignment;
use App\Models\ProcurementCase;
use App\Models\QueryRoute;
use App\Models\User;
use App\Notifications\CaseNotification;
use App\Notifications\Cases\CaseAssigned;
use App\Notifications\Cases\CaseRetracted;
use App\Notifications\Cases\CaseSubmitted;
use App\Notifications\Cases\CaseWithdrawn;
use App\Notifications\Cases\FileSentToLegal;
use App\Notifications\Cases\FileSentToPs;
use App\Notifications\Cases\FundingReviewRecorded;
use App\Notifications\Cases\HardcopyReceived;
use App\Notifications\Cases\LegalConfirmed;
use App\Notifications\Cases\NonObjectionGranted;
use App\Notifications\Cases\ReadyToPrepareFile;
use App\Notifications\Cases\ReturnedToCmo;
use App\Notifications\Cases\TechnicalReviewRecorded;
use App\Notifications\Channels\CaseDatabaseChannel;
use App\Notifications\InfectedUpload;
use App\Notifications\Queries\DirectQueryActivity;
use App\Notifications\Queries\ForwardRequired;
use App\Notifications\Queries\ForwardResponse;
use App\Notifications\Queries\QueryAnswered;
use App\Notifications\Queries\QueryRaised;
use App\Notifications\Vendor\VendorApplicationApproved;
use App\Notifications\Vendor\VendorApplicationReceived;
use App\Notifications\Vendor\VendorApplicationRejected;
use App\Notifications\Vendor\VendorApplicationRetracted;
use App\Notifications\Vendor\VendorNotification;
use App\Notifications\Vendor\VendorQueryReceived;
use App\Notifications\Vendor\VendorQueryResponseSent;
use App\Queries\QueryAccess;
use App\Queries\QueryService;
use App\Submissions\RetractCase;
use App\Submissions\SubmitCase;
use App\Workflow\Actions\RecordFundingConfirmation;
use App\Workflow\Actions\RecordTechnicalReview;
use App\Workflow\TransitionRules;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

// NOTIF-2 (Step 7): each notification reaches exactly its people, vendors hear
// only four things and never anything internal, via-CMO queries wait for the
// forward (every route since 2026-12-03, except a message to or from the CMO's desk), a rolled-back action sends nothing, and recipients follow
// permissions, not role names. The dev database's own accounts are disabled
// inside each test's transaction, so only this test's users count.
// DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    DB::table('users')->update(['status' => User::STATUS_DISABLED]);
    Notification::fake();

    $this->a = qvActors();
    $this->a['colleague'] = vendorUser($this->a['vendor']->organisation); // same organisation, not the submitter
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
});

/** The user ids that received $class, sorted, each once. */
function nrTo(string $class): array
{
    $ids = [];
    foreach (Notification::getFacadeRoot()->sentNotifications() as $byId) {
        foreach ($byId as $id => $byClass) {
            if (isset($byClass[$class])) {
                $ids[] = (int) $id;
            }
        }
    }
    $ids = array_values(array_unique($ids));
    sort($ids);

    return $ids;
}

/** The ids of the named actors, sorted. */
function nrIds(string ...$keys): array
{
    $ids = array_map(fn (string $k) => (int) test()->a[$k]->id, $keys);
    sort($ids);

    return $ids;
}

/** Every notification instance a user received. @return list<CaseNotification> */
function nrReceived(User $user): array
{
    $all = [];
    foreach (Notification::getFacadeRoot()->sentNotifications()[User::class][$user->id] ?? [] as $sends) {
        foreach ($sends as $send) {
            $all[] = $send['notification'];
        }
    }

    return $all;
}

/** The default actor is not a CMO: a CMO is never copied on their own action (see the tests that say so). */
function nrTransition(ProcurementCase $case, S $from, S $to, ?User $actor = null): void
{
    CaseTransitioned::dispatch($case, $from, $to, $actor ?? test()->a['registry']);
}

function nrRoute(string $from, string $to): QueryRoute
{
    return QueryRoute::query()->where('from_role', $from)->where('to_role', $to)->firstOrFail();
}

// CMO --------------------------------------------------------------------------------------

it('tells intake and the CMO about a submission (action), and never the PS office', function () {
    nrTransition(qvCase($this->a, S::IN_REVIEW), S::DRAFT, S::SUBMITTED, $this->a['vendor']);

    expect(nrTo(CaseSubmitted::class))->toBe(nrIds('cmo', 'registry'))
        ->and(nrTo(CaseSubmitted::class))->not->toContain($this->a['ps']->id);
});

it('gives the person who submitted a receipt, by bell and email, and no colleague or other vendor', function () {
    $case = qvCase($this->a, S::IN_REVIEW);

    nrTransition($case, S::DRAFT, S::SUBMITTED, $this->a['vendor']);

    $received = nrReceived($this->a['vendor']);
    expect($received)->toHaveCount(1)
        ->and($received[0])->toBeInstanceOf(VendorApplicationReceived::class)
        ->and($received[0]->title())->toBe("Your application {$case->reference_no} was received by the Ministry.")
        ->and($received[0]->via($this->a['vendor']))->toContain('mail')
        ->and(nrReceived($this->a['colleague']))->toBe([])
        ->and(nrReceived($this->a['other_vendor']))->toBe([]);
});

it('tells the CMO when the hardcopy is received (info only)', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    HardcopyRecorded::dispatch($case->id);

    expect(nrTo(HardcopyReceived::class))->toBe(nrIds('cmo'))
        ->and(nrTo(ReadyToPrepareFile::class))->toBe([])
        ->and(HardcopyReceived::for($case)->kind())->toBe(CaseNotification::INFO);
});

it('tells the CMO each review outcome (info), then Ready to Prepare File (action) once all three gates are met', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    DB::table('cases')->where('id', $case->id)->update([
        'hardcopy_received_on' => now()->toDateString(), 'hardcopy_received_at' => now(),
        'hardcopy_received_by' => $this->a['registry']->id, 'hardcopy_receipt_method' => 'manual',
    ]);

    app(RecordTechnicalReview::class)->handle(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['tech'], 'favourable');
    expect(nrTo(TechnicalReviewRecorded::class))->toBe(nrIds('cmo'))
        ->and(nrTo(ReadyToPrepareFile::class))->toBe([]);

    app(RecordFundingConfirmation::class)->handle(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['cab'], 'not_confirmed', 'No budget line for this item yet.');
    expect(nrTo(FundingReviewRecorded::class))->toBe(nrIds('cmo'))
        ->and(nrTo(ReadyToPrepareFile::class))->toBe([]);

    // Kyle, 2026-12-03 (Group E): one box alone leaves funding Pending, so no gate yet.
    app(RecordFundingConfirmation::class)->handle(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['cab'], 'confirmed');
    expect(nrTo(ReadyToPrepareFile::class))->toBe([]);

    app(RecordFundingConfirmation::class)->handle(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['cab'], 'funds_and_verified');
    expect(nrTo(ReadyToPrepareFile::class))->toBe(nrIds('cmo'));
    Notification::assertSentToTimes($this->a['cmo'], ReadyToPrepareFile::class, 1);

    $titles = collect(nrReceived($this->a['cmo']))->filter(fn ($n) => $n instanceof FundingReviewRecorded)->map->title()->all();
    expect(array_values($titles))->toBe([
        'Funding Recorded on '.$case->reference_no.': Virement Required',
        'Funding Recorded on '.$case->reference_no.': Availability of Funds',
        'Funding Recorded on '.$case->reference_no.': Availability of Funds; Verified by Accounts',
    ])->and(TechnicalReviewRecorded::for($case)->kind())->toBe(CaseNotification::INFO)
        ->and(ReadyToPrepareFile::for($case)->kind())->toBe(CaseNotification::ACTION);
});

// Kyle, 2026-12-07: the hardcopy is not part of the gate, so recording it never sends Ready to Prepare File.
it('does not send Ready to Prepare File when the hardcopy arrives', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    DB::table('cases')->where('id', $case->id)->update([
        'technical_track' => 'FAVOURABLE', 'funding_track' => 'CONFIRMED',
        'hardcopy_received_on' => now()->toDateString(), 'hardcopy_received_at' => now(),
        'hardcopy_received_by' => $this->a['registry']->id, 'hardcopy_receipt_method' => 'manual',
    ]);
    HardcopyRecorded::dispatch($case->id);

    expect(nrTo(ReadyToPrepareFile::class))->toBe([]);
});

it('tells the CMO a case was returned (action), naming who returned it', function (S $from, string $by) {
    $case = qvCase($this->a, S::WITH_PS);
    nrTransition($case, $from, S::RETURNED_TO_CMO, $this->a[$from === S::WITH_PS ? 'ps' : 'legal']);

    expect(nrTo(ReturnedToCmo::class))->toBe(nrIds('cmo'));
    $note = collect(nrReceived($this->a['cmo']))->first(fn ($n) => $n instanceof ReturnedToCmo);
    expect($note->title())->toBe('Case '.$case->reference_no.' Returned to the CMO by '.$by)
        ->and($note->kind())->toBe(CaseNotification::ACTION);
})->with([
    'by Legal' => [S::WITH_LEGAL, 'Legal'],
    'by the PS' => [S::WITH_PS, 'PS office'],
]);

it('tells the CMO Legal confirmed (info) and the PS office the file arrived (action)', function () {
    $case = qvCase($this->a, S::WITH_PS);
    nrTransition($case, S::WITH_LEGAL, S::WITH_PS, $this->a['legal']);

    expect(nrTo(LegalConfirmed::class))->toBe(nrIds('cmo'))
        ->and(nrTo(FileSentToPs::class))->toBe(nrIds('cmo', 'ps'))
        ->and(LegalConfirmed::for($case)->kind())->toBe(CaseNotification::INFO);
});

it('does not send Legal Confirmed when a returned case goes back to the PS', function () {
    nrTransition(qvCase($this->a, S::WITH_PS), S::RETURNED_TO_CMO, S::WITH_PS);

    expect(nrTo(LegalConfirmed::class))->toBe([])
        ->and(nrTo(FileSentToPs::class))->toBe(nrIds('cmo', 'ps'));
});

it('tells the CMO to issue the letter (action) and the submitter it was approved', function () {
    $case = qvCase($this->a, S::NON_OBJECTION_GRANTED);
    nrTransition($case, S::WITH_PS, S::NON_OBJECTION_GRANTED, $this->a['ps']);

    expect(nrTo(NonObjectionGranted::class))->toBe(nrIds('cmo'))
        ->and(NonObjectionGranted::for($case)->title())->toBe('Issue Letter for '.$case->reference_no)
        ->and(nrTo(VendorApplicationApproved::class))->toBe(nrIds('vendor'));
});

it('tells the CMO when the vendor withdraws a submitted case (info), and nobody for a staff or draft withdrawal', function () {
    $case = qvCase($this->a, S::IN_REVIEW);

    nrTransition($case, S::SUBMITTED, S::WITHDRAWN, $this->a['vendor']);
    expect(nrTo(CaseWithdrawn::class))->toBe(nrIds('cmo'))
        ->and(CaseWithdrawn::for($case)->kind())->toBe(CaseNotification::INFO);

    Notification::fake();
    nrTransition($case, S::IN_REVIEW, S::WITHDRAWN, $this->a['cmo']);
    nrTransition($case, S::DRAFT, S::WITHDRAWN, $this->a['vendor']);
    expect(Notification::getFacadeRoot()->sentNotifications())->toBe([]);
});

// Retraction (Kyle, 2026-12-04) --------------------------------------------------------------

it('tells the CMO and the units that held the file when the vendor retracts (bell and email), the vendor a confirmation, and nobody else', function () {
    $case = qvCase($this->a, S::IN_REVIEW);

    app(RetractCase::class)->handle($case, $this->a['vendor'], 'Private reason words NR');

    expect(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'tech', 'cab'))
        ->and(nrTo(VendorApplicationRetracted::class))->toBe(nrIds('vendor'))
        ->and(nrReceived($this->a['registry']))->toBe([])
        ->and(nrReceived($this->a['ps']))->toBe([])
        ->and(nrReceived($this->a['colleague']))->toBe([]);

    $reference = $case->reference_no;
    $line = fn (string $k) => collect(nrReceived($this->a[$k]))->first(fn ($n) => $n instanceof CaseRetracted)->toMail($this->a[$k])->introLines[0];
    expect($line('cmo'))->toBe('Case '.$reference.' has been retracted by the vendor.')
        ->and($line('tech'))->toBe('Case '.$reference.' has been retracted by the vendor and is no longer with Technocrats.')
        ->and($line('cab'))->toBe('Case '.$reference.' has been retracted by the vendor and is no longer with CAB.');

    foreach (['cmo', 'tech', 'cab'] as $k) {
        $n = collect(nrReceived($this->a[$k]))->first(fn ($x) => $x instanceof CaseRetracted);
        expect($n->title())->toBe('Request '.$reference.' Retracted')
            ->and($n->via($this->a[$k]))->toContain('mail')
            ->and($n->kind())->toBe(CaseNotification::INFO);
    }
});

it('puts the item in the retracted line and no reason text in any retraction notice', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    $n = new CaseRetracted((string) $case->id, $case->reference_no, 'Type', 'Retracted', 'Technocrats', 'Paracetamol 500 mg');

    expect($n->toMail($this->a['tech'])->introLines[0])->toBe('Case '.$case->reference_no.' (Paracetamol 500 mg) has been retracted by the vendor and is no longer with Technocrats.');

    app(RetractCase::class)->handle($case, $this->a['vendor'], 'Private reason words NR');
    $vendorNote = collect(nrReceived($this->a['vendor']))->first(fn ($x) => $x instanceof VendorApplicationRetracted);
    $mail = $vendorNote->toMail($this->a['vendor']);
    $text = implode(' ', [$mail->subject, ...$mail->introLines, $vendorNote->title(), json_encode($vendorNote->toDatabase($this->a['vendor']))]);

    expect($mail->subject)->toBe('Application '.$case->reference_no.' retracted')
        ->and($vendorNote->title())->toBe('Your application has been retracted. Make your changes and re-submit it when ready.')
        ->and($text)->not->toContain('Private reason words NR');
    foreach (['cmo', 'tech', 'cab'] as $k) {
        $staff = collect(nrReceived($this->a[$k]))->first(fn ($x) => $x instanceof CaseRetracted);
        expect(json_encode($staff->toDatabase($this->a[$k])).implode(' ', $staff->toMail($this->a[$k])->introLines))->not->toContain('Private reason words NR');
    }
});

it('tells the PS desk too when the vendor retracts a case that is with the PS', function () {
    $case = qvCase($this->a, S::WITH_PS);

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    expect(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'ps'));
    $line = collect(nrReceived($this->a['ps']))->first(fn ($x) => $x instanceof CaseRetracted)->toMail($this->a['ps'])->introLines[0];
    expect($line)->toBe('Case '.$case->reference_no.' has been retracted by the vendor and is no longer with PS Office.');
});

it('tells the Legal officer when the vendor retracts a case that is with Legal', function () {
    $case = qvCase($this->a, S::WITH_LEGAL);

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    // Only the assigned Legal officer: not the rest of the Legal Unit, not the earlier review desks.
    expect(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'legal'));
    $line = collect(nrReceived($this->a['legal']))->first(fn ($x) => $x instanceof CaseRetracted)->toMail($this->a['legal'])->introLines[0];
    expect($line)->toBe('Case '.$case->reference_no.' has been retracted by the vendor and is no longer with Legal Unit.');
});

it('does not tell Technocrats or CAB whose review rows are still active when a case with Legal is retracted', function () {
    $case = qvCase($this->a, S::WITH_LEGAL);
    // Production: AssignmentRound does not complete the review rows when the case moves on.
    DB::table('case_assignments')->where('case_id', $case->id)->whereIn('purpose', ['technical', 'funding'])->update(['completed_at' => null]);

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    // RetractCase cancels the still-active review rows too, but only Legal held the file.
    expect(CaseAssignment::query()->where('case_id', $case->id)->whereIn('purpose', ['technical', 'funding'])->whereNull('cancelled_at')->count())->toBe(0)
        ->and(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'legal'))
        ->and(nrReceived($this->a['tech']))->toBe([])
        ->and(nrReceived($this->a['cab']))->toBe([]);
});

it('gives every active assignment one identical cancelled_at and tells both their users', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    (new CaseAssignment)->forceFill(['case_id' => $case->id, 'role' => 'technocrat', 'purpose' => 'technical', 'user_id' => $this->a['tech_named']->id, 'assigned_at' => now()])->save();

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    $stamps = CaseAssignment::query()->where('case_id', $case->id)->whereNotNull('user_id')->whereIn('user_id', [$this->a['tech']->id, $this->a['tech_named']->id, $this->a['cab']->id])->pluck('cancelled_at')->map->toDateTimeString()->unique();
    expect($stamps)->toHaveCount(1)
        ->and(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'tech', 'tech_named', 'cab'));
});

it('does not tell people whose assignment was cancelled before the retraction', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    DB::table('case_assignments')->where('case_id', $case->id)->where('user_id', $this->a['cab']->id)->update(['cancelled_at' => now()->subDays(2)]);

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    expect(nrTo(CaseRetracted::class))->toBe(nrIds('cmo', 'tech'));
});

it('lists a CMO who also held the file once, with the CMO line', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    (new CaseAssignment)->forceFill(['case_id' => $case->id, 'role' => 'technocrat', 'purpose' => 'technical', 'user_id' => $this->a['cmo']->id, 'assigned_at' => now()])->save();

    app(RetractCase::class)->handle($case, $this->a['vendor'], null);

    Notification::assertSentToTimes($this->a['cmo'], CaseRetracted::class, 1);
});

it('tells the CMO and the Registry "Re-submitted" when a retracted case is re-submitted, and gives the vendor a receipt', function () {
    $case = qvCase($this->a, S::RETRACTED);

    nrTransition($case, S::RETRACTED, S::SUBMITTED, $this->a['vendor']);

    expect(nrTo(CaseSubmitted::class))->toBe(nrIds('cmo', 'registry'))
        ->and(nrTo(CaseRetracted::class))->toBe([])
        ->and(array_map(fn ($n) => $n::class, nrReceived($this->a['vendor'])))->toBe([VendorApplicationReceived::class]);
    foreach (['cmo', 'registry'] as $k) {
        expect(nrReceived($this->a[$k])[0]->title())->toBe('Request '.$case->reference_no.' Re-submitted');
    }

    // An ordinary first submission keeps its wording.
    Notification::fake();
    nrTransition($case, S::DRAFT, S::SUBMITTED, $this->a['vendor']);
    expect(nrReceived($this->a['cmo'])[0]->title())->toBe('Request '.$case->reference_no.' Submitted');
});

// Technocrats, CAB, Legal, PS --------------------------------------------------------------

it('tells a Technocrat assigned for review, and CAB asked to confirm funding, in parallel (action), naming the unit', function () {
    $case = makeCase(['org_id' => $this->a['vendor']->org_id, 'created_by' => $this->a['vendor']->id, 'status' => S::IN_REVIEW, 'reference_no' => 'NR-NR-'.Str::upper(Str::random(6))]);
    foreach ([['technocrat', 'technical', 'tech'], ['cab_officer', 'funding', 'cab']] as [$role, $purpose, $key]) {
        (new CaseAssignment)->forceFill(['case_id' => $case->id, 'role' => $role, 'purpose' => $purpose, 'user_id' => $this->a[$key]->id, 'assigned_at' => now()])->save();
    }

    // Kyle, 2026-12-04: the CMO's Office is copied, once per unit.
    expect(nrTo(CaseAssigned::class))->toBe(nrIds('cmo', 'tech', 'cab'));
    $titles = fn (string $k) => collect(nrReceived($this->a[$k]))->map->title()->all();
    // Kyle, 2026-12-03 (Groups C, F): the case is with a unit.
    expect($titles('tech'))->toBe(['Case '.$case->reference_no.' Is Now With Technocrats'])
        ->and($titles('cab'))->toBe(['Case '.$case->reference_no.' Is Now With CAB'])
        ->and($titles('cmo'))->toBe(['Case '.$case->reference_no.' Is Now With Technocrats', 'Case '.$case->reference_no.' Is Now With CAB']);
    Notification::assertSentToTimes($this->a['cmo'], CaseAssigned::class, 2);

    // The unit's line is an action for the unit; the CMO's copy only says where the case is.
    $line = fn (string $k, int $i) => nrReceived($this->a[$k])[$i]->toMail($this->a[$k])->introLines[0];
    expect($line('tech', 0))->toEndWith('is now with Technocrats and needs your action.')
        ->and($line('cmo', 0))->toEndWith('is now with Technocrats.')
        ->and($line('cmo', 1))->toEndWith('is now with CAB.');
});

it('copies the CMO once per round, not once per unit member', function () {
    $case = makeCase(['org_id' => $this->a['vendor']->org_id, 'created_by' => $this->a['vendor']->id, 'status' => S::IN_REVIEW, 'reference_no' => 'NR-NR-'.Str::upper(Str::random(6))]);
    foreach (['tech', 'tech_named'] as $key) {
        (new CaseAssignment)->forceFill(['case_id' => $case->id, 'role' => 'technocrat', 'purpose' => 'technical', 'user_id' => $this->a[$key]->id, 'assigned_at' => now()])->save();
    }

    expect(nrTo(CaseAssigned::class))->toBe(nrIds('cmo', 'tech', 'tech_named'));
    Notification::assertSentToTimes($this->a['cmo'], CaseAssigned::class, 1);
});

it('notifies a CMO who is also the direct recipient once, as the recipient and not as a copy', function () {
    $case = makeCase(['org_id' => $this->a['vendor']->org_id, 'created_by' => $this->a['vendor']->id, 'status' => S::IN_REVIEW, 'reference_no' => 'NR-NR-'.Str::upper(Str::random(6))]);
    (new CaseAssignment)->forceFill(['case_id' => $case->id, 'role' => 'technocrat', 'purpose' => 'technical', 'user_id' => $this->a['cmo']->id, 'assigned_at' => now()])->save();

    Notification::assertSentToTimes($this->a['cmo'], CaseAssigned::class, 1);
    expect(nrReceived($this->a['cmo'])[0]->cmoCopy)->toBeFalse()
        ->and(nrReceived($this->a['cmo'])[0]->toMail($this->a['cmo'])->introLines[0])->toEndWith('and needs your action.');
});

it('sends the CMO copy by bell and email even when the notice is info (bell only) for its own recipients', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    $info = new DirectQueryActivity((string) $case->id, $case->reference_no);

    expect($info->kind())->toBe(CaseNotification::INFO)
        ->and($info->via($this->a['cmo']))->toBe([CaseDatabaseChannel::class])
        ->and($info->asCmoCopy()->via($this->a['cmo']))->toBe([CaseDatabaseChannel::class, 'mail'])
        ->and($info->cmoCopy)->toBeFalse(); // the original is untouched

    // Every case notice the CMO is copied on emails: here a Legal arrival the CMO is not otherwise told about.
    nrTransition(qvCase($this->a, S::WITH_LEGAL), S::FILE_PREPARED, S::WITH_LEGAL);
    $copy = collect(nrReceived($this->a['cmo']))->first(fn ($n) => $n instanceof FileSentToLegal);
    expect($copy->cmoCopy)->toBeTrue()
        ->and($copy->via($this->a['cmo']))->toContain('mail')
        ->and($copy->toMail($this->a['cmo'])->introLines[0])->toEndWith('is now with Legal Unit.');
});

it('tells the assigned Legal officer the file arrived (action), else every legal.confirm holder', function () {
    nrTransition(qvCase($this->a, S::WITH_LEGAL), S::FILE_PREPARED, S::WITH_LEGAL);
    expect(nrTo(FileSentToLegal::class))->toBe(nrIds('cmo', 'legal'));

    Notification::fake();
    $unassigned = makeCase(['org_id' => $this->a['vendor']->org_id, 'created_by' => $this->a['vendor']->id, 'status' => S::WITH_LEGAL, 'reference_no' => 'NR-NR-'.Str::upper(Str::random(6))]);
    nrTransition($unassigned, S::FILE_PREPARED, S::WITH_LEGAL);
    expect(nrTo(FileSentToLegal::class))->toBe(nrIds('cmo', 'legal', 'legal_unassigned', 'legal_named'));
});

// Queries ----------------------------------------------------------------------------------

it('holds a Legal query for the CMO and tells the Technocrats only once forwarded, then routes the answer back', function () {
    $case = qvCase($this->a, S::WITH_LEGAL);
    $route = nrRoute('legal_officer', 'technocrat');

    $query = qvDrive($this->a, $case, $route, 'legal', 'tech', 'tech_named', 'held');
    expect(nrTo(ForwardRequired::class))->toBe(nrIds('cmo'))
        ->and(nrTo(QueryRaised::class))->toBe([]);

    $held = qvHeld($query);
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, $held->id]), ['officer_id' => $this->a['tech_named']->id])->assertSessionHasNoErrors();
    // The CMO who forwarded it is not copied on their own action (Kyle, 2026-12-04).
    expect(nrTo(QueryRaised::class))->toBe(nrIds('tech', 'tech_named'))
        ->and(nrTo(QueryRaised::class))->not->toContain($this->a['tech_unassigned']->id);

    $this->actingAs($this->a['tech_named'])->post(route('cases.queries.reply', [$case, $query->id]), ['body' => 'Answer words NR'])->assertSessionHasNoErrors();
    expect(nrTo(ForwardResponse::class))->toBe(nrIds('cmo'))
        ->and(nrTo(QueryAnswered::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    expect(nrTo(QueryAnswered::class))->toBe(nrIds('legal'));

    foreach ([ForwardRequired::class, ForwardResponse::class, QueryRaised::class, QueryAnswered::class] as $class) {
        expect((new $class($case->id, $case->reference_no))->kind())->toBe(CaseNotification::ACTION);
    }
});

it('holds a PS query for the CMO and tells Legal only once forwarded, then the PS the answer', function () {
    $case = qvCase($this->a, S::WITH_PS);
    $query = qvDrive($this->a, $case, nrRoute('ps_office', 'legal_officer'), 'ps', 'legal', null, 'held');

    expect(nrTo(ForwardRequired::class))->toBe(nrIds('cmo'))
        ->and(nrTo(QueryRaised::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    expect(nrTo(QueryRaised::class))->toBe(nrIds('legal'));

    $this->actingAs($this->a['legal'])->post(route('cases.queries.reply', [$case, $query->id]), ['body' => 'Legal answer NR'])->assertSessionHasNoErrors();
    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    expect(nrTo(QueryAnswered::class))->toBe(nrIds('ps'));
});

// Kyle, 2026-12-03 (D4): every route goes via the CMO, so a Technocrat's query to the vendor is held both ways.
it('holds a Technocrat query to the vendor for the CMO, tells the vendor once forwarded, and holds the answer too', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    $query = qvDrive($this->a, $case, nrRoute('technocrat', 'vendor_applicant'), 'tech', 'vendor', null, 'held');

    expect(nrTo(ForwardRequired::class))->toBe(nrIds('cmo'))
        ->and(nrTo(VendorQueryReceived::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    expect(nrTo(VendorQueryReceived::class))->toBe(nrIds('vendor'))
        ->and(nrTo(DirectQueryActivity::class))->toBe([])
        ->and(nrTo(QueryRaised::class))->toBe([]);

    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$case, $query->id]), ['body' => 'Vendor answer NR'])->assertSessionHasNoErrors();
    expect(nrTo(ForwardResponse::class))->toBe(nrIds('cmo'))
        ->and(nrTo(VendorQueryResponseSent::class))->toBe(nrIds('vendor'))
        ->and(nrTo(QueryAnswered::class))->toBe([]);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    expect(nrTo(QueryAnswered::class))->toBe(nrIds('tech'))
        ->and(nrTo(DirectQueryActivity::class))->toBe([]);
});

// Kyle, 2026-12-04: nobody is copied on their own action; another CMO account still is.
it('does not copy the CMO who forwarded a held query message, but copies another CMO account', function () {
    $this->a['cmo2'] = caseUser(Role::Cmo, ['name' => 'QV CMO Two']);
    $case = qvCase($this->a, S::WITH_LEGAL);
    $query = qvDrive($this->a, $case, nrRoute('legal_officer', 'technocrat'), 'legal', 'tech', 'tech_named', 'held');
    $held = qvHeld($query);

    $this->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, $held->id]), ['officer_id' => $this->a['tech_named']->id])->assertSessionHasNoErrors();

    expect((int) $held->fresh()->forwarded_by_cmo_id)->toBe((int) $this->a['cmo']->id)
        ->and(nrTo(QueryRaised::class))->toBe(nrIds('cmo2', 'tech', 'tech_named'))
        ->and(nrReceived($this->a['cmo']))->each->not->toBeInstanceOf(QueryRaised::class);
    $copy = collect(nrReceived($this->a['cmo2']))->first(fn ($n) => $n instanceof QueryRaised);
    expect($copy->cmoCopy)->toBeTrue()
        ->and($copy->title())->toBe('Query Raised on '.$case->reference_no)
        ->and($copy->via($this->a['cmo2']))->toContain('mail')
        ->and($copy->toDatabase($this->a['cmo2'])['kind'])->toBe(CaseNotification::INFO);
});

it('does not copy a CMO on a transition they performed, but copies another CMO account', function () {
    $this->a['cmo2'] = caseUser(Role::Cmo, ['name' => 'QV CMO Two']);

    nrTransition(qvCase($this->a, S::WITH_LEGAL), S::FILE_PREPARED, S::WITH_LEGAL, $this->a['cmo']);

    expect(nrTo(FileSentToLegal::class))->toBe(nrIds('cmo2', 'legal'));
});

// Kyle, 2026-12-03 (D3, D4): the CMO's own query to the vendor needs no forward either way.
it('delivers a CMO query to the vendor at once and the answer straight back to the CMO', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    $query = qvDrive($this->a, $case, nrRoute('cmo', 'vendor_applicant'), 'cmo', 'vendor', null, 'delivered');

    expect(nrTo(VendorQueryReceived::class))->toBe(nrIds('vendor'))
        ->and(nrTo(ForwardRequired::class))->toBe([])
        ->and(qvHeld($query))->toBeNull();

    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$case, $query->id]), ['body' => 'Vendor answer NR'])->assertSessionHasNoErrors();
    expect(qvHeld($query))->toBeNull()
        ->and(nrTo(ForwardResponse::class))->toBe([])
        ->and(nrTo(QueryAnswered::class))->toContain($this->a['cmo']->id)
        ->and(nrTo(VendorQueryResponseSent::class))->toBe(nrIds('vendor'));
});

// Vendors ----------------------------------------------------------------------------------

it('gives a vendor nothing for any transition except received, approved, rejected, retracted and the letter sent by the CMO', function () {
    $case = qvCase($this->a, S::IN_REVIEW);

    $failures = [];
    foreach (TransitionRules::all() as $rule) {
        foreach ($rule->from as $from) {
            foreach ([$this->a['cmo'], $this->a['vendor']] as $actor) {
                Notification::fake();
                nrTransition($case, $from, $rule->to, $actor);
                $got = collect([$this->a['vendor'], $this->a['colleague'], $this->a['other_vendor']])
                    ->flatMap(fn (User $u) => array_map(fn ($n) => $u->id.':'.class_basename($n), nrReceived($u)))->all();

                $expected = match ($rule->to) {
                    S::SUBMITTED => [$this->a['vendor']->id.':VendorApplicationReceived'], // Kyle, 2026-12-16
                    S::NON_OBJECTION_GRANTED => [$this->a['vendor']->id.':VendorApplicationApproved'],
                    S::LETTER_ISSUED => $from === S::CMO_INTAKE ? [$this->a['vendor']->id.':VendorLetterIssued'] : [], // Kyle, 2026-12-10
                    S::REJECTED_FINAL => [$this->a['vendor']->id.':VendorApplicationRejected'],
                    S::RETRACTED => [$this->a['vendor']->id.':VendorApplicationRetracted'],
                    default => [],
                };
                if ($got !== $expected) {
                    $failures[] = "{$rule->code} {$from->value} -> {$rule->to->value}: ".json_encode($got);
                }
            }
        }
    }

    // Nor for the hardcopy, review assignments or a staff-only query.
    Notification::fake();
    HardcopyRecorded::dispatch($case->id);
    qvDrive($this->a, qvCase($this->a, S::WITH_LEGAL), nrRoute('legal_officer', 'technocrat'), 'legal', 'tech', null, 'answered');
    foreach (['vendor', 'colleague', 'other_vendor'] as $k) {
        if (nrReceived($this->a[$k]) !== []) {
            $failures[] = "{$k}: told about a hardcopy or an internal query";
        }
    }

    expect($failures)->toBe([]);
});

it('gives vendors only the vendor classes, never a staff notification, whatever happens', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    $query = qvDrive($this->a, $case, nrRoute('technocrat', 'vendor_applicant'), 'tech', 'vendor', null, 'delivered');
    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$case, $query->id]), ['body' => 'Vendor answer NR']);
    nrTransition($case, S::WITH_PS, S::NON_OBJECTION_GRANTED, $this->a['ps']);
    nrTransition($case, S::WITH_PS, S::REJECTED_FINAL, $this->a['ps']);

    $classes = array_map(fn ($n) => $n::class, nrReceived($this->a['vendor']));
    expect(array_values(array_unique($classes)))->toEqualCanonicalizing([
        VendorQueryReceived::class, VendorQueryResponseSent::class, VendorApplicationApproved::class, VendorApplicationRejected::class,
    ]);
    foreach (nrReceived($this->a['vendor']) as $n) {
        expect($n)->toBeInstanceOf(VendorNotification::class)
            ->and($n->via($this->a['vendor']))->toContain('mail');
    }
    expect(nrReceived($this->a['colleague']))->toBe([]);
});

it('never puts query text, reasons or internal document names in a vendor notification', function () {
    $case = qvCase($this->a, S::IN_REVIEW);
    DB::table('documents')->insert([
        'id' => Str::lower((string) Str::ulid()), 'case_id' => $case->id, 'purpose' => 'bids', 'version' => 1,
        'original_name' => 'LEAKDOC Internal Minute.pdf', 'storage_key' => "cases/{$case->id}/leak",
        'mime' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('0', 64),
        'scan_status' => 'CLEAN', 'visibility' => 'INTERNAL', 'uploaded_by' => $this->a['tech']->id,
        'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $query = app(QueryService::class)->raise(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['tech'], nrRoute('technocrat', 'vendor_applicant')->id, 'LEAKBODY please send the dossier');
    // Via the CMO since 2026-12-03: forwarded before the vendor sees it.
    test()->actingAs($this->a['cmo'])->post(route('cases.queries.forward', [$case, $query->id, qvHeld($query)->id]))->assertSessionHasNoErrors();
    test()->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$case, $query->id]), ['body' => 'LEAKREPLY here it is'])->assertSessionHasNoErrors();
    nrTransition($case, S::WITH_PS, S::NON_OBJECTION_GRANTED, $this->a['ps']);
    nrTransition($case, S::WITH_PS, S::REJECTED_FINAL, $this->a['ps']);

    $sent = nrReceived($this->a['vendor']);
    expect($sent)->toHaveCount(4);
    foreach ($sent as $n) {
        $payload = json_encode($n->toDatabase($this->a['vendor']));
        $mail = (string) $n->toMail($this->a['vendor'])->render();
        expect(array_keys($n->toDatabase($this->a['vendor'])))->toBe(['case_id', 'reference', 'event', 'kind', 'title', 'url']);
        foreach (['LEAKBODY', 'LEAKREPLY', 'LEAKDOC', 'dossier', $this->a['tech']->name, 'Technocrat', '/cases/'] as $secret) {
            expect($payload)->not->toContain($secret)
                ->and($mail)->not->toContain($secret);
        }
        expect($payload)->toContain($case->reference_no);
    }
});

// Kyle, 2026-12-04: the CMO's copy covers staff case notices only.
it('never copies the CMO on a vendor notice, an account notice or an infected-upload notice', function () {
    $case = qvCase($this->a, S::WITH_PS);

    nrTransition($case, S::WITH_PS, S::REJECTED_FINAL, $this->a['ps']);
    PasswordChanged::dispatch((int) $this->a['vendor']->id);
    event(new PasswordReset($this->a['tech']));

    $admin = caseUser(Role::SystemAdmin);
    $documentId = Str::lower((string) Str::ulid());
    DB::table('documents')->insert([
        'id' => $documentId, 'case_id' => $case->id, 'purpose' => 'bids', 'version' => 1,
        'original_name' => 'infected.pdf', 'storage_key' => "cases/{$case->id}/{$documentId}",
        'mime' => 'application/pdf', 'size_bytes' => 10, 'sha256' => str_repeat('0', 64),
        'scan_status' => 'INFECTED', 'visibility' => 'INTERNAL', 'uploaded_by' => $this->a['tech']->id,
        'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DocumentQuarantined::dispatch($documentId);

    expect(nrTo(VendorApplicationRejected::class))->toBe(nrIds('vendor'))
        ->and(nrTo(App\Notifications\PasswordChanged::class))->toBe(nrIds('tech', 'vendor'))
        ->and(nrTo(InfectedUpload::class))->toBe([(int) $admin->id])
        ->and(nrReceived($this->a['cmo']))->toBe([]);

    // Vendor-facing query and approval notices: the CMO gets only the staff ones, never a Vendor* class.
    qvDrive($this->a, qvCase($this->a, S::IN_REVIEW), nrRoute('technocrat', 'vendor_applicant'), 'tech', 'vendor', null, 'delivered');
    nrTransition($case, S::WITH_PS, S::NON_OBJECTION_GRANTED, $this->a['ps']);
    foreach (nrReceived($this->a['cmo']) as $n) {
        expect($n)->not->toBeInstanceOf(VendorNotification::class);
    }
    expect(nrTo(VendorQueryReceived::class))->toBe(nrIds('vendor'))
        ->and(nrTo(VendorApplicationApproved::class))->toBe(nrIds('vendor'));
});

// Rollback and permissions -----------------------------------------------------------------

// Kyle, 2026-12-03 (Group D1): the automatic intake (T2, as the system) tells nobody more.
it('tells intake and the CMO once on a real submission, which lands at CMO intake', function () {
    [$draft, $vendor] = readyDraft();

    app(SubmitCase::class)->handle($draft, $vendor);

    expect(ProcurementCase::withoutGlobalScopes()->find($draft->id)->status)->toBe(S::CMO_INTAKE)
        ->and(nrTo(CaseSubmitted::class))->toBe(nrIds('cmo', 'registry'));
    Notification::assertSentToTimes($this->a['cmo'], CaseSubmitted::class, 1);
    expect(nrReceived($this->a['cmo']))->toHaveCount(1)
        ->and(array_map(fn ($n) => $n::class, nrReceived($vendor)))->toBe([VendorApplicationReceived::class]);
});

it('sends nothing when the transaction around an action rolls back', function () {
    [$draft, $vendor] = readyDraft();
    try {
        DB::transaction(function () use ($draft, $vendor) {
            app(SubmitCase::class)->handle($draft, $vendor);
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    $case = qvCase($this->a, S::IN_REVIEW);
    try {
        DB::transaction(function () use ($case) {
            app(QueryService::class)->raise(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['tech'], nrRoute('technocrat', 'vendor_applicant')->id, 'Rolled back words');
            app(RecordTechnicalReview::class)->handle(ProcurementCase::withoutGlobalScopes()->find($case->id), $this->a['tech'], 'favourable');
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(ProcurementCase::withoutGlobalScopes()->find($draft->id)->status)->toBe(S::DRAFT);
    Notification::assertNothingSent();
});

it('resolves recipients by permission: renaming the roles does not stop delivery', function () {
    $case = qvCase($this->a, S::WITH_LEGAL);
    foreach ([Role::Cmo, Role::CmoRegistry, Role::LegalOfficer, Role::PsOffice] as $role) {
        RoleModel::findByName($role->value)->forceFill(['name' => $role->value.'_renamed_'.Str::lower(Str::random(4))])->save();
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    nrTransition($case, S::DRAFT, S::SUBMITTED, $this->a['vendor']);
    nrTransition($case, S::FILE_PREPARED, S::WITH_LEGAL);
    nrTransition($case, S::WITH_LEGAL, S::WITH_PS, $this->a['legal']);

    expect(nrTo(CaseSubmitted::class))->toBe(nrIds('cmo', 'registry'))
        ->and(nrTo(FileSentToLegal::class))->toBe(nrIds('cmo', 'legal'))
        ->and(nrTo(FileSentToPs::class))->toBe(nrIds('cmo', 'ps'));
});
