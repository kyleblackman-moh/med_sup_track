<?php

use App\Enums\CaseStatus;
use App\Models\ProcurementCase;
use App\Workflow\CaseTransitionService;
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
function retractedCase(string $code = 'AD_HOC_TENDER_UNABLE'): array
{
    [$case, $vendor] = readyDraft($code);

    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::SUBMITTED->value]);
    DB::table('documents')->where('case_id', $case->id)->update(['created_at' => now()->subHours(2)]);

    $case = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
    app(CaseTransitionService::class)->transition($case, CaseStatus::RETRACTED, $vendor);
    DB::table('case_transitions')->where('case_id', $case->id)->where('to_status', 'RETRACTED')->update(['created_at' => now()->subHour()]);

    return [ProcurementCase::withoutGlobalScopes()->findOrFail($case->id), $vendor];
}

it('opens the edit page on a retracted request with the saved values', function () {
    [$case, $vendor] = retractedCase();

    expect($case->status)->toBe(CaseStatus::RETRACTED);

    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('requests/ad-hoc/edit')
            ->where('case.requisition.item_description', 'Infant feeding tube, size 6Fr')
            ->where('can.edit', true)->where('can.delete', false)
            ->where('case.can.delete', false));
});

it('opens the review page on a retracted request', function () {
    [$case, $vendor] = retractedCase();

    $this->actingAs($vendor)->get(route('requests.review', $case->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('requests/review')->has('summary'));
});

it('saves a changed field and removes a row on a retracted request', function () {
    [$case, $vendor] = retractedCase();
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
    [$case, $vendor] = retractedCase();
    DB::table('cases')->where('id', $case->id)->update(['status' => CaseStatus::SUBMITTED->value]);

    $this->actingAs($vendor)->put(route('requests.update', $case->id), ['requisition' => ['strength' => '9Fr']])
        ->assertRedirect(route('requests.show', $case->id))->assertSessionHas('error');
    $this->actingAs($vendor)->get(route('requests.edit', $case->id))->assertRedirect(route('requests.show', $case->id));
    $this->actingAs($vendor)->get(route('requests.review', $case->id))->assertRedirect(route('requests.show', $case->id));
});

it('keeps change type and delete draft only', function () {
    [$case, $vendor] = retractedCase();

    $this->actingAs($vendor)->put(route('requests.type', $case->id), ['procurement_type' => 'AD_HOC_EMERGENCY'])->assertForbidden();
    $this->actingAs($vendor)->delete(route('requests.destroy', $case->id))->assertForbidden();

    expect(DB::table('cases')->where('id', $case->id)->count())->toBe(1)
        ->and(DB::table('case_quotations')->where('case_id', $case->id)->count())->toBeGreaterThan(0);
});

it('lets the vendor upload a document to a retracted request', function () {
    [$case, $vendor] = retractedCase();
    $before = DB::table('documents')->where('case_id', $case->id)->count();

    $this->actingAs($vendor)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('new.pdf', pdfBytes())])
        ->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

    expect(DB::table('documents')->where('case_id', $case->id)->count())->toBe($before + 1);
});

it('refuses to withdraw a document from the submitted application, and allows one added after the retraction', function () {
    [$case, $vendor] = retractedCase();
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
    [$case, $vendor] = retractedCase();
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
    [$case] = retractedCase();
    $other = vendorUser(vendorOrg());

    $this->actingAs($other)->get(route('requests.edit', $case->id))->assertNotFound();
    $this->actingAs($other)->get(route('requests.review', $case->id))->assertNotFound();
    $this->actingAs($other)->put(route('requests.update', $case->id), ['requisition' => ['strength' => '1Fr']])->assertNotFound();
    $this->actingAs($other)->post(route('requests.documents.store', $case->id), ['purpose' => 'bids', 'file' => upload('x.pdf', pdfBytes())])->assertNotFound();
});
