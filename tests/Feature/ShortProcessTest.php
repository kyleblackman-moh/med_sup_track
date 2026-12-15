<?php

use App\Documents\Scanning\ScanResult;
use App\Enums\CaseStatus;
use App\Models\CaseQuery;
use App\Models\CaseSend;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Notifications\Vendor\VendorLetterIssued;
use App\Queries\QueryAccess;
use App\Submissions\RetractCase;
use App\Support\WorkQueue;
use App\Workflow\ActionOwner;
use App\Workflow\Sends\CaseSends;
use App\Workflow\ShortProcess;
use Carbon\CarbonImmutable;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-10: Vendor -> CMO -> Vendor. DatabaseTransactions only. The queue is sync here, so
// "in 24 hours" runs its job at once: it must send nothing until the time has come.

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    config([ShortProcess::CONFIG => true]);
    Notification::fake();
    Storage::fake('documents');
    useScanner(new FakeScanner(ScanResult::clean()));
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:00', 'UTC'));

    $this->a = qvActors();
    $this->case = qvCase($this->a, CaseStatus::CMO_INTAKE);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function spAnswer(ProcurementCase $case, array $more = []): void
{
    DB::table('cases')->where('id', $case->id)->update(['priority' => 'VITAL', 'hardcopy_answered_no_at' => now(), ...$more]);
}

function spLetter(string $when = 'now'): mixed
{
    return test()->actingAs(test()->a['cmo'])->post(route('cases.send.letter', test()->case), [
        'file' => upload('signed.pdf', pdfBytes()), 'letter_date' => '2026-12-09', 'when' => $when,
    ]);
}

function spCase(): ProcurementCase
{
    return ProcurementCase::withoutGlobalScopes()->findOrFail(test()->case->id);
}

function spSend(): CaseSend
{
    return CaseSend::withoutGlobalScopes()->where('case_id', test()->case->id)->orderByDesc('id')->firstOrFail();
}

it('refuses the letter until the priority and the hardcopy are answered', function () {
    spLetter()->assertSessionHasErrors('send');

    expect(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and(Document::withoutGlobalScopes()->where('case_id', $this->case->id)->exists())->toBeFalse();
});

it('sends the letter immediately: Letter Issued, visible to the vendor, who is told', function () {
    spAnswer($this->case);
    spLetter()->assertSessionHasNoErrors();

    $case = spCase();
    expect($case->status)->toBe(CaseStatus::LETTER_ISSUED)
        ->and($case->letter_date->toDateString())->toBe('2026-12-09')
        ->and(spSend()->sent_at)->not->toBeNull();
    Notification::assertSentTo($this->a['vendor'], VendorLetterIssued::class);
    Notification::assertNotSentTo($this->a['other_vendor'], VendorLetterIssued::class);

    $letter = CaseSends::issuedLetter($case);
    $props = pageProps($this->actingAs($this->a['vendor'])->get(route('requests.show', $case))->assertOk());
    expect($props['case']['letter']['document_id'])->toBe($letter->id);
    $this->actingAs($this->a['other_vendor'])->get(route('documents.download', $letter->id))->assertNotFound();
});

it('holds the letter for 24 hours, hidden from the vendor, then sends it', function () {
    spAnswer($this->case);
    spLetter('in_24_hours')->assertSessionHasNoErrors();

    $send = spSend();
    expect(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and($send->isWaiting())->toBeTrue()
        ->and($send->due_at->toDateTimeString())->toBe('2026-12-11 15:00:00')
        ->and($send->document->visibility->value)->toBe('INTERNAL');
    Notification::assertNothingSentTo($this->a['vendor']);

    $this->travel(24)->hours();
    app(CaseSends::class)->deliver($send->id);
    app(CaseSends::class)->deliver($send->id); // twice is safe

    expect(spCase()->status)->toBe(CaseStatus::LETTER_ISSUED);
    Notification::assertSentToTimes($this->a['vendor'], VendorLetterIssued::class, 1);
});

it('cancels a waiting letter, and never sends it', function () {
    spAnswer($this->case);
    spLetter('in_24_hours');
    $send = spSend();

    $this->actingAs($this->a['cmo'])->post(route('cases.send.cancel', [$this->case, $send->id]))->assertSessionHasNoErrors();
    $this->travel(25)->hours();
    app(CaseSends::class)->deliver($send->id);

    expect(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and(spSend()->cancelled_at)->not->toBeNull();
});

it('cancels a waiting letter when the vendor retracts the request', function () {
    spAnswer($this->case);
    spLetter('in_24_hours');

    app(RetractCase::class)->handle(spCase(), $this->a['vendor'], 'We need to change the price.');

    expect(spCase()->status)->toBe(CaseStatus::RETRACTED)
        ->and(spSend()->cancelled_at)->not->toBeNull();
});

it('lets only one answer wait at a time', function () {
    spAnswer($this->case);
    spLetter('in_24_hours');
    spLetter()->assertSessionHasErrors('send');

    expect(CaseSend::withoutGlobalScopes()->where('case_id', $this->case->id)->count())->toBe(1);
});

it('never sends a letter that fails its virus check, and says so on the page', function () {
    useScanner(new FakeScanner(ScanResult::infected('Eicar')));
    spAnswer($this->case);
    spLetter();

    expect(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and(spSend()->failure)->toBe('letter_scan');
    $flow = pageProps($this->actingAs($this->a['cmo'])->get(route('cases.show', $this->case))->assertOk())['flow'];
    expect($flow['failure'])->toBe(CaseSend::FAILURES['letter_scan'])
        ->and($flow['waiting'])->toBeNull();
});

it('does not send when the person who scheduled it lost the permission', function () {
    spAnswer($this->case);
    spLetter('in_24_hours');
    $this->a['cmo']->syncRoles([]);
    $this->travel(24)->hours();
    app(CaseSends::class)->deliver(spSend()->id);

    expect(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and(spSend()->failure)->toBe('not_allowed');
});

it('sends a query to the vendor now or later, and keeps its text out of the audit log', function () {
    spAnswer($this->case);
    $post = fn (string $when) => $this->actingAs($this->a['cmo'])->post(route('cases.send.query', $this->case), [
        'subject' => 'Pack size', 'body' => 'Please confirm the zebra pack size.', 'when' => $when,
    ]);

    $post('in_24_hours')->assertSessionHasNoErrors();
    expect(DB::table('queries')->where('case_id', $this->case->id)->exists())->toBeFalse();

    $this->travel(24)->hours();
    auth()->guard('web')->logout(); // the queue worker has nobody signed in
    app(CaseSends::class)->deliver(spSend()->id);

    expect(DB::table('queries')->where('case_id', $this->case->id)->count())->toBe(1)
        ->and(spCase()->status)->toBe(CaseStatus::CMO_INTAKE)
        ->and(DB::table('audit_logs')->where('case_id', $this->case->id)->where('metadata', 'like', '%zebra%')->exists())->toBeFalse();

    // One query to the vendor at a time.
    $post('now')->assertSessionHasErrors('body');
});

it('records the hardcopy answer: No, then Yes with a scan that can be replaced', function () {
    $this->actingAs($this->a['cmo'])->post(route('cases.hardcopy.no', $this->case))->assertSessionHasNoErrors();
    expect(spCase()->hardcopyAnswered())->toBeTrue()->and(spCase()->hardcopyReceived())->toBeFalse();

    $this->actingAs($this->a['cmo'])->post(route('cases.hardcopy.store', $this->case), ['received_on' => '2026-12-10'])->assertSessionHasNoErrors();
    expect(spCase()->hardcopyReceived())->toBeTrue()->and(spCase()->hardcopy_answered_no_at)->toBeNull();

    foreach (['first.pdf', 'second.pdf'] as $name) {
        $this->actingAs($this->a['cmo'])->post(route('cases.hardcopy.scan', $this->case), ['file' => upload($name, pdfBytes())])->assertSessionHasNoErrors();
    }
    $scans = Document::withoutGlobalScopes()->where('case_id', $this->case->id)->where('purpose', 'hardcopy_request');
    expect((clone $scans)->count())->toBe(2) // the earlier one is kept
        ->and((clone $scans)->current()->sole()->original_name)->toBe('second.pdf')
        ->and((clone $scans)->current()->sole()->visibility->value)->toBe('INTERNAL');
});

// Kyle, 2026-12-11: once the letter is sent it can only be viewed.
it('never takes back or replaces a letter that was sent, and lets staff view it', function () {
    spAnswer($this->case);
    spLetter();
    $letter = CaseSends::issuedLetter(spCase());

    spLetter(); // a second one is refused
    $this->actingAs($this->a['cmo'])->post(route('cases.send.cancel', [$this->case, spSend()->id]));
    expect(app(RetractCase::class)->handle(spCase(), $this->a['vendor'], 'We need to change the price.')->matched)->toBeFalse()
        ->and(Route::has('cases.send.letter.replace'))->toBeFalse()
        ->and(spCase()->status)->toBe(CaseStatus::LETTER_ISSUED)
        ->and(spSend()->cancelled_at)->toBeNull()
        ->and(CaseSends::issuedLetter(spCase())->id)->toBe($letter->id);

    $props = pageProps($this->actingAs($this->a['cmo'])->get(route('cases.show', $this->case))->assertOk());
    expect($props['letter']['document_id'])->toBe($letter->id)
        ->and($props['flow'])->toBeNull();
});

// Kyle, 2026-12-11: a query to the vendor waits for the reply, in Pending Response and on the Queries page.
it('leaves the To Do while the vendor has not replied, and comes back with the reply', function () {
    spAnswer($this->case);
    $steps = fn () => collect(WorkQueue::for($this->a['cmo'])['items'])->where('case_id', $this->case->id)->pluck('step')->all();
    $this->actingAs($this->a['cmo']);
    expect($steps())->toBe(['forward']);

    $this->post(route('cases.send.query', $this->case), ['subject' => 'Pack size', 'body' => 'Please confirm the pack size.', 'when' => 'now'])
        ->assertSessionHasNoErrors();
    $query = CaseQuery::withoutGlobalScopes()->where('case_id', $this->case->id)->sole();
    $row = fn (string $who) => collect(pageProps($this->actingAs($this->a[$who])->get(route('queries.index'))->assertOk())['queries'])->firstWhere('id', (string) $query->id);

    expect($steps())->toBe([])
        ->and(ActionOwner::staff(spCase())['label'])->toStartWith('Pending Response ') // and the applicant (Kyle, 2026-12-14)
        ->and($row('cmo')['state']['label'])->toBe('Awaiting Response')
        ->and($row('vendor')['state']['label'])->toBe('Reply Needed');

    $this->actingAs($this->a['vendor'])->post(route('requests.queries.reply', [$this->case, $query->id]), ['body' => 'Thirty tablets a pack.'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->a['cmo']);
    expect($steps())->toContain('forward')
        ->and(ActionOwner::staff(spCase())['label'])->toBe('CMO to Action')
        ->and($row('cmo')['state']['label'])->toBe('Response Received')
        ->and($row('vendor')['state']['label'])->toBe('Replied');
});

// Kyle, 2026-12-11: the vendor's Non Objection Granted Letter page.
it('lists the vendor\'s granted applications with their letter, to that vendor only', function () {
    $row = fn (string $who) => collect(pageProps($this->actingAs($this->a[$who])->get(route('letters.index'))->assertOk())['letters']['data'])
        ->firstWhere('id', $this->case->id);
    expect($row('vendor'))->toBeNull();

    spAnswer($this->case);
    spLetter();

    expect($row('vendor')['letter'])->toBe(['date_label' => '9 Dec 2026', 'reference' => null, 'document_id' => CaseSends::issuedLetter(spCase())->id])
        ->and($row('other_vendor'))->toBeNull();

    $nav = pageProps($this->actingAs($this->a['vendor'])->get(route('letters.index')))['nav'];
    expect($nav['letters'])->toBeTrue()->and($nav['section'])->toBe('letters');

    foreach (['cmo', 'tech', 'ps'] as $staff) {
        $this->actingAs($this->a[$staff])->get(route('letters.index'))->assertForbidden();
    }
});

it('refuses everyone but the CMO', function (string $who) {
    spAnswer($this->case);
    $status = $this->actingAs($this->a[$who])->post(route('cases.send.letter', $this->case), [
        'file' => upload('signed.pdf', pdfBytes()), 'letter_date' => '2026-12-09', 'when' => 'now',
    ])->status();

    expect($status)->toBeIn([403, 404])
        ->and(spCase()->status)->toBe(CaseStatus::CMO_INTAKE);
})->with(['vendor', 'other_vendor', 'tech', 'legal', 'ps', 'registry']);

it('shows the CMO the guided page without the later units\' tabs and buttons', function () {
    $props = pageProps($this->actingAs($this->a['cmo'])->get(route('cases.show', $this->case))->assertOk());

    expect($props['flow']['guided'])->toBeTrue()
        ->and($props['flow']['unanswered'])->toBe(['priority', 'hardcopy'])
        ->and($props['flow']['can_query'])->toBeTrue()
        ->and($props['timeline'])->toBeNull()
        ->and($props['tracking'])->toBeNull()
        ->and($props['queries']['raise'])->toBeNull()
        ->and($props['can']['forward_for_review'])->toBeFalse()
        ->and(array_column($props['priority_options'], 'label'))->toBe(['Critical', 'Essential', 'Vital']);

    config([ShortProcess::CONFIG => false]);
    $full = pageProps($this->actingAs($this->a['cmo'])->get(route('cases.show', $this->case))->assertOk());
    expect($full['flow'])->toBeNull()
        ->and($full['timeline'])->not->toBeNull()
        ->and($full['can']['forward_for_review'])->toBeTrue();
});

// Kyle, 2026-12-11: Applications in Queue.
it('lists what waits to be sent with its time, and counts it in the sidebar', function () {
    spAnswer($this->case);
    $queue = fn () => pageProps($this->actingAs($this->a['cmo'])->get(route('queue.index'))->assertOk());
    $row = fn (array $props) => collect($props['sends']['data'])->firstWhere('id', $this->case->id);
    $before = $queue()['queuedSendsCount'];
    expect($row($queue()))->toBeNull();

    spLetter('in_24_hours');
    $props = $queue();

    expect($props['nav']['queue'])->toBeTrue()
        ->and($props['nav']['section'])->toBe('queue')
        ->and($props['queuedSendsCount'])->toBe($before + 1)
        ->and($props['sends']['total'])->toBe($before + 1)
        ->and($props['now'])->toBe('2026-12-10T15:00:00Z')
        ->and($row($props)['reference_no'])->toBe($this->case->reference_no)
        ->and($row($props)['send'])->toMatchArray([
            'id' => (string) spSend()->id,
            'kind' => 'LETTER',
            'due_at' => '2026-12-11T15:00:00Z',
            'due_label' => '11 Dec 2026, 11:00 am',
            'by' => $this->a['cmo']->name,
        ]);

    // Sent: it leaves the queue.
    $this->travel(24)->hours();
    app(CaseSends::class)->deliver(spSend()->id);
    expect($row($queue()))->toBeNull();
});

it('puts a cancelled application back in the To Do', function () {
    spAnswer($this->case);
    $toDo = fn () => collect(WorkQueue::for($this->a['cmo'])['items'])->contains('case_id', $this->case->id);
    $this->actingAs($this->a['cmo']);
    expect($toDo())->toBeTrue();

    spLetter('in_24_hours');
    expect($toDo())->toBeFalse();

    $this->from(route('queue.index'))->post(route('cases.send.cancel', [$this->case, spSend()->id]))
        ->assertRedirect(route('queue.index'))->assertSessionHasNoErrors();

    expect($toDo())->toBeTrue()
        ->and(collect(pageProps($this->get(route('queue.index')))['sends']['data'])->contains('id', $this->case->id))->toBeFalse();
});

it('keeps Applications in Queue to whoever answers the vendor', function (string $who) {
    expect($this->actingAs($this->a[$who])->get(route('queue.index'))->status())->toBeIn([403, 404])
        ->and(pageProps($this->get(route('profile.edit'))->assertOk())['nav']['queue'])->toBeFalse();
})->with(['vendor', 'other_vendor', 'tech', 'legal', 'ps', 'registry']);
