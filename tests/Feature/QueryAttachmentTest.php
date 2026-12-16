<?php

use App\Enums\AuditAction;
use App\Enums\CaseStatus as S;
use App\Enums\DocumentPurpose;
use App\Enums\DocumentVisibility;
use App\Enums\Role;
use App\Enums\ScanStatus;
use App\Models\CaseQuery;
use App\Models\Document;
use App\Models\ProcurementCase;
use App\Models\QueryMessage;
use App\Models\QueryRoute;
use App\Queries\QueryAccess;
use App\Queries\QueryView;
use Database\Seeders\ProcurementTypeSeeder;
use Database\Seeders\QueryRouteSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

// Kyle, 2026-12-16: files with query messages, on the raise and every reply, on either side.
// DatabaseTransactions only; helpers in tests/Support (CaseHelpers, DocumentFiles).

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(ProcurementTypeSeeder::class);
    $this->seed(QueryRouteSeeder::class);
    Notification::fake();
    Storage::fake('documents');
    Queue::fake();

    $this->org = vendorOrg();
    $tag = Str::upper(Str::random(4));
    $this->cmo = caseUser(Role::Cmo, ['name' => "QA CMO {$tag}"]);
    $this->technocrat = caseUser(Role::Technocrat, ['name' => "QA Tech {$tag}"]);
    $this->vendor = vendorUser($this->org, ['name' => "QA Vendor {$tag}"]);
    $case = makeCase([
        'org_id' => $this->org->id,
        'created_by' => $this->vendor->id,
        'status' => S::IN_REVIEW,
        'reference_no' => 'NR-QA-'.Str::upper(Str::random(8)),
        'submitted_at' => now()->subDays(3),
    ]);
    DB::table('case_assignments')->where('id', assign($case, Role::Technocrat, $this->technocrat)->id)->update(['purpose' => 'technical']);
    $this->case = ProcurementCase::withoutGlobalScopes()->findOrFail($case->id);
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    QueryAccess::forgetVendorRoles();
});

function qaRoute(string $from, string $to): QueryRoute
{
    return QueryRoute::query()->where('from_role', $from)->where('to_role', $to)->firstOrFail();
}

function qaLatestQuery(ProcurementCase $case): CaseQuery
{
    return CaseQuery::withoutGlobalScopes()->where('case_id', $case->id)->latest('created_at')->latest('id')->firstOrFail();
}

function qaLatestMessage(CaseQuery $query): QueryMessage
{
    return QueryMessage::query()->where('query_id', $query->id)->latest('created_at')->latest('id')->firstOrFail();
}

function qaClean(Document $document): Document
{
    DB::table('documents')->where('id', $document->id)->update(['scan_status' => ScanStatus::CLEAN->value]);

    return Document::withoutGlobalScopes()->findOrFail($document->id);
}

function qaFiles(QueryMessage $message): Collection
{
    return Document::withoutGlobalScopes()->where('query_message_id', $message->id)->orderBy('id')->get();
}

it('attaches files to the CMO\'s query to the vendor, and the vendor opens them once checked', function () {
    $this->actingAs($this->cmo)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('cmo', 'vendor_applicant')->id,
        'body' => 'Please see the attached clause.',
        'attachments' => [upload('clause.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $message = qaLatestMessage(qaLatestQuery($this->case));
    $files = qaFiles($message);
    expect($files)->toHaveCount(1)
        ->and($files[0]->purpose)->toBe(DocumentPurpose::query_attachment)
        ->and($files[0]->visibility)->toBe(DocumentVisibility::EXTERNAL)
        ->and($files[0]->scan_status)->toBe(ScanStatus::PENDING);

    // Not checked yet: listed to its uploader without a link, not to the vendor.
    $this->actingAs($this->vendor);
    $vendorView = QueryView::forVendor($this->case, $this->vendor);
    expect($vendorView[0]['messages'][0]['attachments'])->toBe([]);

    $file = qaClean($files[0]);
    $vendorView = QueryView::forVendor($this->case, $this->vendor);
    $listed = $vendorView[0]['messages'][0]['attachments'][0];
    expect($listed['name'])->toBe('clause.pdf')
        ->and($listed['url'])->toBe(route('requests.queries.attachment', [$this->case->getKey(), $message->query_id, $file->id]));

    $this->actingAs($this->vendor)->get($listed['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(DB::table('audit_logs')->where('action', AuditAction::DocumentDownloaded->value)->where('subject_id', $file->id)->exists())->toBeTrue();
});

it('takes files with the vendor\'s reply, and with a staff reply', function () {
    $this->actingAs($this->cmo)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('cmo', 'vendor_applicant')->id, 'body' => 'Please send the certificate.',
    ])->assertSessionHasNoErrors();
    $query = qaLatestQuery($this->case);

    $this->actingAs($this->vendor)->post(route('requests.queries.reply', [$this->case, $query->id]), [
        'body' => 'Here it is.',
        'attachments' => [upload('certificate.pdf', pdfBytes()), upload('letter.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect(qaFiles(qaLatestMessage($query)))->toHaveCount(2);

    $this->actingAs($this->cmo)->post(route('cases.queries.reply', [$this->case, $query->id]), [
        'body' => 'Thank you, one more.',
        'attachments' => [upload('form.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect(qaFiles(qaLatestMessage($query)))->toHaveCount(1);

    $audit = DB::table('audit_logs')->where('case_id', $this->case->id)->where('action', AuditAction::QueryMessagePosted->value)->orderBy('id')->pluck('metadata')
        ->map(fn ($m) => json_decode($m, true)['attachments'] ?? null)->all();
    expect($audit)->toBe([2, 1]);
});

it('refuses more than five files, or a file that is not an allowed type, and then saves no message', function () {
    $this->actingAs($this->cmo)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('cmo', 'vendor_applicant')->id, 'body' => 'Please send the certificate.',
    ])->assertSessionHasNoErrors();
    $query = qaLatestQuery($this->case);
    $before = QueryMessage::query()->where('query_id', $query->id)->count();

    $six = array_map(fn ($i) => upload("f{$i}.pdf", pdfBytes()), range(1, 6));
    $this->actingAs($this->vendor)->post(route('requests.queries.reply', [$this->case, $query->id]), ['body' => 'Six files.', 'attachments' => $six])
        ->assertSessionHasErrors('attachments');

    $this->actingAs($this->vendor)->post(route('requests.queries.reply', [$this->case, $query->id]), [
        'body' => 'A script.', 'attachments' => [upload('run.exe', 'MZ'.str_repeat("\0", 64))],
    ])->assertSessionHasErrors('attachments.0');

    expect(QueryMessage::query()->where('query_id', $query->id)->count())->toBe($before)
        ->and(Document::withoutGlobalScopes()->where('case_id', $this->case->id)->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('keeps a held message\'s file from the vendor until the CMO forwards it', function () {
    $this->actingAs($this->technocrat)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('technocrat', 'vendor_applicant')->id,
        'body' => 'Please explain the price.',
        'attachments' => [upload('price.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors();
    $query = qaLatestQuery($this->case);
    $message = qaLatestMessage($query);
    $file = qaClean(qaFiles($message)[0]);

    expect($message->isHeld())->toBeTrue();
    $this->actingAs($this->vendor)->get(route('requests.queries.attachment', [$this->case, $query->id, $file->id]))->assertNotFound();

    $this->actingAs($this->cmo)->post(route('cases.queries.forward', [$this->case, $query->id, $message->id]))->assertSessionHasNoErrors();
    $this->actingAs($this->vendor)->get(route('requests.queries.attachment', [$this->case, $query->id, $file->id]))->assertOk();
});

it('never serves an internal message\'s file to the vendor, nor any query file through the document routes', function () {
    $this->actingAs($this->technocrat)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('technocrat', 'cmo')->id,
        'body' => 'Internal note.',
        'attachments' => [upload('internal.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors();
    $query = qaLatestQuery($this->case);
    $file = qaClean(qaFiles(qaLatestMessage($query))[0]);

    expect($file->visibility)->toBe(DocumentVisibility::INTERNAL);
    $this->actingAs($this->vendor)->get(route('requests.queries.attachment', [$this->case, $query->id, $file->id]))->assertNotFound();
    $this->actingAs($this->cmo)->get(route('cases.queries.attachment', [$this->case, $query->id, $file->id]))->assertOk();
    // The general document routes refuse query files, for everyone.
    $this->actingAs($this->cmo)->get(route('cases.documents.download', [$this->case, $file->id]))->assertNotFound();
    // Another query on the same case does not reach it either.
    $this->actingAs($this->cmo)->get(route('cases.queries.attachment', [$this->case, (string) Str::ulid(), $file->id]))->assertNotFound();
});

it('leaves query files out of the request\'s documents', function () {
    $this->actingAs($this->cmo)->post(route('cases.queries.store', $this->case), [
        'route' => qaRoute('cmo', 'vendor_applicant')->id, 'body' => 'See attached.', 'attachments' => [upload('a.pdf', pdfBytes())],
    ])->assertSessionHasNoErrors();
    qaClean(qaFiles(qaLatestMessage(qaLatestQuery($this->case)))[0]);

    expect(Document::withoutGlobalScopes()->ofRequest()->where('case_id', $this->case->id)->count())->toBe(0);
});
