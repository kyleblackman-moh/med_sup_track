<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Enums\TrackStatus;
use App\Models\ProcurementCase;
use App\Models\User;
use App\Notifications\Cases\CaseAssigned;
use App\Notifications\Cases\FileSentToLegal;
use App\Workflow\Actions\ForwardForReview;
use App\Workflow\Actions\SendToLegal;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-03 (Group F): a move to a unit emails every active member of
// it, with "Case {ref} ({item}) is now with {unit} and needs your action." and
// a link. Staff only. Notification fake; DatabaseTransactions only.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Storage::fake('documents');
    Notification::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function ueCase(CaseStatus $status, array $extra = []): ProcurementCase
{
    $vendor = vendorUser(vendorOrg());
    $case = makeCase([
        'org_id' => $vendor->org_id,
        'created_by' => $vendor->id,
        'status' => $status,
        'reference_no' => 'NR-UE-'.Str::upper(Str::random(8)),
        'submitted_at' => CarbonImmutable::now('UTC')->subDay(),
        ...$extra,
    ]);

    return ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
}

it('emails every active Technocrat and CAB officer when the case is sent for review', function () {
    $techs = [caseUser(Role::Technocrat), caseUser(Role::Technocrat)];
    $cabs = [caseUser(Role::CabOfficer), caseUser(Role::CabOfficer)];
    $inactive = caseUser(Role::Technocrat, ['status' => User::STATUS_DISABLED]);
    $case = ueCase(CaseStatus::CMO_INTAKE);

    app(ForwardForReview::class)->handle($case, caseUser(Role::Cmo));

    foreach ([...$techs, ...$cabs] as $user) {
        Notification::assertSentTo($user, CaseAssigned::class, fn (CaseAssigned $n, array $channels) => in_array('mail', $channels, true)
            && str_contains((string) $n->unitLine(), 'is now with '.($user->hasRole('technocrat') ? 'Technocrats' : 'CAB').' and needs your action.'));
    }
    Notification::assertNotSentTo($inactive, CaseAssigned::class);
});

it('emails every Legal officer when the case is sent to the Legal Unit', function () {
    $legal = [caseUser(Role::LegalOfficer), caseUser(Role::LegalOfficer)];
    $case = ueCase(CaseStatus::FILE_PREPARED, [
        'technical_track' => TrackStatus::FAVOURABLE, 'funding_track' => TrackStatus::CONFIRMED, 'file_no' => 'HE:8/2/50/0001',
    ]);
    DB::table('cases')->where('id', $case->id)->update([
        'hardcopy_received_at' => now(), 'hardcopy_received_by' => caseUser(Role::CmoRegistry)->id,
        'hardcopy_received_on' => CarbonImmutable::now('America/Port_of_Spain')->toDateString(),
    ]);

    app(SendToLegal::class)->handle($case->refresh(), caseUser(Role::Cmo));

    foreach ($legal as $user) {
        Notification::assertSentTo($user, FileSentToLegal::class, fn (FileSentToLegal $n, array $channels) => in_array('mail', $channels, true)
            && $n->unitLine() === 'Case '.$case->reference_no.' is now with Legal Unit and needs your action.'
            && $n->toMail($user)->actionUrl === route('cases.show', $case->id));
    }
});

it('never puts the item description in the bell row', function () {
    $note = FileSentToLegal::for(ueCase(CaseStatus::WITH_LEGAL));
    $note->item = 'Insulin glargine';

    expect(json_encode($note->toDatabase(caseUser(Role::LegalOfficer))))->not->toContain('Insulin');
});
