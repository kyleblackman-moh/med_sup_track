<?php

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\ProcurementCase;
use App\Workflow\CaseTransitionService;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

// Retraction (Kyle, 2026-12-04), Task 2: a vendor edits a RETRACTED request in place,
// exactly like a draft. Change type and delete stay DRAFT only. DatabaseTransactions.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    Storage::fake('documents');
    Queue::fake();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * A complete request, submitted, then retracted by its vendor through the service (T18).
 * The submitted application's documents and the retraction are dated in the past, so
 * anything made in the test body is after the retraction.
 */
function reRetractedCase(string $code = 'AD_HOC_TENDER_UNABLE'): array
{
    [$case, $vendor] = readyDraft($code);

    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::SUBMITTED->value]);
    DB::table('documents')->where('case_id', $case->id)->update(['created_at' => now()->subHours(2)]);

    $case = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
    // case_transitions is append-only (trigger), so the retraction is dated an hour back
    // by freezing the clock around it, never by updating the row afterwards.
    CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->subHour());
    try {
        app(CaseTransitionService::class)->transition($case, CaseStatus::RETRACTED, $vendor);
    } finally {
        CarbonImmutable::setTestNow();
    }

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor];
}

it('opens the edit page on a retracted request with the saved values', function () {
    [$case, $vendor] = reRetractedCase();

    expect($case->status)->toBe(CaseStatus::RETRACTED);

    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('requests/ad-hoc/edit')
            ->where('case.requisition.item_description', 'Infant feeding tube, size 6Fr')
            ->where('can.edit', true)->where('can.delete', false)
            ->where('case.can.delete', false));
});

it('opens the review page on a retracted request', function () {
    [$case, $vendor] = reRetractedCase();

    $this->actingAs($vendor)->get(route('requests.review', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('requests/review')->has('summary'));
});

it('saves a changed field and removes a row on a retracted request', function () {
    [$case, $vendor] = reRetractedCase();
    $rows = DB::table('case_quotations')->where('case_id', $case->id)->orderBy('sort_order')->pluck('id')->all();
    expect(count($rows))->toBeGreaterThan(1);

    $this->actingAs($vendor)->put(route('requests.update', $case->id), [
        'requisition' => ['strength' => '12Fr'],
        'quotations' => [['id' => $rows[0]]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(DB::table('case_requisitions')->where('case_id', $case->id)->value('strength'))->toBe('12Fr')
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->pluck('id')->all())->toBe([$rows[0]])
        ->and(DB::table('cases')->where('id', $case->id)->value('status'))->toBe('RETRACTED');
});

it('refuses a status other than draft or retracted on the same routes', function () {
    [$case, $vendor] = reRetractedCase();
    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::SUBMITTED->value]);

    $this->actingAs($vendor)->put(route('requests.update', $case->id), ['requisition' => ['strength' => '9Fr']])
        ->assertRedirect(route('requests.show', $case->id))->assertSessionHas('error');
    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertRedirect(route('requests.show', $case->id));
    $this->actingAs($vendor)->get(route('requests.review', $case->id))->assertRedirect(route('requests.show', $case->id));
});

it('keeps change type and delete draft only', function () {
    [$case, $vendor] = reRetractedCase();

    $this->actingAs($vendor)->put(route('requests.type', $case->id), ['procurement_type' => 'AD_HOC_EMERGENCY'])->assertForbidden();
    $this->actingAs($vendor)->delete(route('requests.destroy', $case->id))->assertForbidden();

    expect(DB::table('cases')->where('id', $case->id)->count())->toBe(1)
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->count())->toBeGreaterThan(0);
});

it('lets the vendor upload a document to a retracted request', function () {
    [$case, $vendor] = reRetractedCase();
    $before = DB::table('documents')->where('case_id', $case->id)->count();

    $this->actingAs($vendor)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('new.pdf', pdfBytes())])
        ->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

    expect(DB::table('documents')->where('case_id', $case->id)->count())->toBe($before + 1);
});

it('refuses to withdraw a document from the submitted application, and allows one added after the retraction', function () {
    [$case, $vendor] = reRetractedCase();
    $old = DB::table('documents')->where('case_id', $case->id)->value('id');

    $this->actingAs($vendor)->post(route('requests.documents.withdraw', [$case->id, $old]))
        ->assertRedirect()->assertSessionHas('error');
    expect(DB::table('documents')->where('id', $old)->value('withdrawn_at'))->toBeNull();

    $this->actingAs($vendor)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('after.pdf', pdfBytes())])
        ->assertSessionHas('success');
    $new = DB::table('documents')->where('case_id', $case->id)->where('original_name', 'after.pdf')->value('id');

    $this->actingAs($vendor)->post(route('requests.documents.withdraw', [$case->id, $new]))
        ->assertRedirect()->assertSessionHas('success');
    expect(DB::table('documents')->where('id', $new)->value('withdrawn_at'))->not->toBeNull();
});

it('flags can_withdraw per document in the documents prop', function () {
    [$case, $vendor] = reRetractedCase();
    $this->actingAs($vendor)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('after.pdf', pdfBytes())]);

    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk()
        ->assertInertia(function (Assert $page) {
            $documents = collect($page->toArray()['props']['documents'])->pluck('documents')->flatten(1);
            $byName = $documents->keyBy('display_name');

            expect($byName['after.pdf']['can_withdraw'])->toBeTrue()
                ->and($documents->where('display_name', '!=', 'after.pdf')->every(fn ($d) => $d['can_withdraw'] === false && $d['can_replace'] === true))->toBeTrue();
        });
});

it('answers another organisation\'s vendor with 404 on every retracted-edit route', function () {
    [$case] = reRetractedCase();
    $other = vendorUser(vendorOrg());

    $this->actingAs($other)->get(route('requests.edit', $case->id))->assertNotFound();
    $this->actingAs($other)->get(route('requests.review', $case->id))->assertNotFound();
    $this->actingAs($other)->put(route('requests.update', $case->id), ['requisition' => ['strength' => '1Fr']])->assertNotFound();
    $this->actingAs($other)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('x.pdf', pdfBytes())])->assertNotFound();
});

// Task 8: the flags the Retract button, the Re-submitted badge and the edit links read.

it('sends can.retract on the vendor list as a page-level flag (vendor_applicant holds case.retract_own)', function () {
    [, $vendor] = reRetractedCase();

    $this->actingAs($vendor)->get(route('requests.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.retract', true)->where('can.create', true)->where('can.requests', true));
});

it('lists a retracted request as editable, not deletable, with the Retracted pill and no re-submitted flag', function () {
    [$case, $vendor] = reRetractedCase();

    $this->actingAs($vendor)->get(route('requests.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('requests.data.0', fn (Assert $row) => $row
                ->where('id', $case->id)
                ->where('status_label', 'Retracted')
                ->where('status_tone', 'warning')
                ->where('retracted', true)
                ->where('resubmitted', false)
                ->where('can', ['edit' => true, 'delete' => false])
                ->etc()));
});

it('shows a retracted request page as Retracted with an edit path, without the draft wording', function () {
    [$case, $vendor] = reRetractedCase();

    $this->actingAs($vendor)->get(route('requests.show', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('requests/show')
            ->where('case.hero.status_label', 'Retracted')
            ->where('case.hero.status_tone', 'warning')
            ->where('case.hero.resubmitted', false)
            ->where('case.retracted', true)
            ->where('case.can.edit', true)->where('case.can.delete', false)
            ->where('can.submit', true)
            ->where('progress', []));
});

it('marks a re-submitted case on the vendor list, the vendor hero and the staff case header and list', function () {
    [$case, $vendor] = reRetractedCase();
    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::IN_REVIEW->value, 'resubmitted_at' => now()]);
    $cmo = caseUser(Role::Cmo);

    $this->actingAs($vendor)->get(route('requests.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('requests.data.0.resubmitted', true)->where('requests.data.0.retracted', false));
    $this->actingAs($vendor)->get(route('requests.show', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('case.hero.resubmitted', true)->where('case.resubmitted', true));
    $this->actingAs($cmo)->get(route('cases.show', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('case.resubmitted', true));
    $this->actingAs($cmo)->get(route('cases.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('cases.data', fn ($rows) => collect($rows)->firstWhere('id', $case->id)['resubmitted'] === true));
});

it('flags re-submit by case.retract_own, the permission SubmitCase checks for T19, not case.submit', function () {
    [$case, $vendor] = reRetractedCase();
    // Rolled back with the transaction: a role that may retract but not submit a draft.
    Spatie\Permission\Models\Role::findByName('vendor_applicant')->revokePermissionTo('case.submit');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($vendor->fresh())->get(route('requests.show', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.submit', true)->where('case.can.edit', true));
    $this->actingAs($vendor->fresh())->get(route('requests.review', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.submit', true));
});
