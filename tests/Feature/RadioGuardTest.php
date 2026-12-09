<?php

// RADIO-1 and NEXT-DRAWER-1: static guards (same style as ThemeGuardTest).
// 1. Every radio group is the shared RadioGroup / RadioOption (components/ui/radio-group.tsx):
//    options stacked, never side by side. The one other radio is the quotation row's
//    Recommended (one per row, chosen across the rows), which uses the same radio-sm.
// 2. The staff case page opens its next step in a pop-up window (Kyle, 2026-12-08: was a
//    right-side drawer), opened from the Next Step button in the header.

it('renders radios only through the shared radio component', function () {
    // quotation-section.tsx passes type="radio" to the row's EntryInlineCheck (entry-fields.tsx).
    $allowed = ['radio-group.tsx', 'entry-fields.tsx', 'quotation-section.tsx'];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));

    $hits = [];
    foreach ($files as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true) || in_array($file->getFilename(), $allowed, true)) {
            continue;
        }
        if (str_contains(file_get_contents($file->getPathname()), 'type="radio"')) {
            $hits[] = $file->getFilename();
        }
    }

    expect($hits)->toBe([]);
});

it('stacks the options of a radio group vertically, one size of radio', function () {
    $source = file_get_contents(resource_path('js/components/ui/radio-group.tsx'));

    expect($source)->toContain("'flex min-w-0 flex-col gap-2'")
        ->and($source)->toContain('className="radio radio-sm mt-px shrink-0"')
        // Kyle, 2026-12-09: a softer chosen state, a medium teal outline and a soft tint.
        ->and($source)->toContain('has-[:checked]:border-secondary/70 has-[:checked]:bg-accent/30')
        ->and($source)->toContain('<fieldset')
        ->and($source)->toContain('<legend')
        ->and($source)->not->toMatch('/\b(?:sm|md|lg|xl|2xl):(?:flex-row|grid-cols-|inline-flex)/');

    expect(file_get_contents(resource_path('js/components/requests/ad-hoc/entry-fields.tsx')))->toContain("'radio radio-sm shrink-0'");
});

it('opens the next step in a pop-up window from the header button', function () {
    $page = file_get_contents(resource_path('js/pages/cases/show.tsx'));

    expect($page)->toContain('className="modal print:hidden"')
        ->and($page)->toContain('className="modal-box')
        ->and($page)->toContain('className="modal-backdrop"')
        ->and($page)->toContain('showModal()')
        ->and($page)->not->toContain('drawer-side')
        // Kyle, 2026-12-08: no "Next Step" wording; the button says where the file goes.
        ->and($page)->toContain('aria-label="Close case actions"')
        ->and($page)->toContain('`Forward to ${mainAction.destination}`')
        ->and($page)->not->toContain('Your Next Step')
        // Kyle, 2026-12-09: a white light moving round the button, with no glow or shadow behind it or the pop-up.
        ->and($page)->toContain('aura text-base-100 shadow-none before:hidden after:hidden')
        ->and($page)->not->toContain('aura-glow')
        ->and($page)->toContain('max-w-3xl p-0 shadow-none')
        ->and($page)->toContain('<NextStepCard')
        ->and($page)->toContain('<CaseActions')
        // The old right-hand action column is gone: the record uses the full width.
        ->and($page)->not->toContain('<aside')
        ->and($page)->not->toContain('xl:grid-cols-[minmax(0,1fr)_24rem]');
});
