<?php

// Kyle, 2026-11-30: the plain letter (Change of Manufacturer/Country of Origin) as letters/request lays it out.
// Needs no data: the view is given a built letter.

function plainLetter(bool $plain, array $attachments = []): string
{
    $block = ['type' => 'bullets', 'items' => ['Change of Manufacturer – from A to B', 'Change of Country of Origin – from C to D']];

    return view('letters.request', ['annexInline' => true, 'letter' => [
        'kind' => 'variation', 'draft' => false, 'watermark' => 'DRAFT', 'band_colour' => '#000',
        'letterhead' => ['title' => 'Vendor', 'subtitle' => null, 'logo' => null],
        'date' => 'November 30, 2026', 'recipient' => ['The CMO'], 'salutation' => 'Dear Dr. Doe,',
        'subject' => 'Re: Request for Variation of Tender',
        'plain' => $plain,
        'sections' => $plain ? [] : [['number' => '1', 'title' => 'Purpose of Request', 'blocks' => [$block]]],
        'body' => $plain ? [['type' => 'p', 'text' => 'Your approval is sought.'], $block] : [],
        'close' => ['organisation' => 'VENDOR', 'name' => 'Jane', 'title' => null, 'division' => null],
        'attachments' => $attachments, 'annex' => null, 'running_header' => 'Item', 'footer' => '',
    ]])->render();
}

it('prints the plain letter unnumbered, with bulleted changes and no closing line', function () {
    $html = plainLetter(true, [['title' => 'letter.pdf', 'category' => 'Supplier Letter']]);

    expect($html)->toContain('<p>Your approval is sought.</p>')
        ->toContain('<ul class="bullets">')
        ->toContain('<li>Change of Manufacturer – from A to B</li>')
        ->not->toContain('<h2 class="section">')
        ->not->toContain('Submitted for your consideration and approval.')
        ->not->toContain('/Attach (not appended)')
        ->toContain('Yours faithfully,');
});

it('keeps the numbered letter for every other form', function () {
    $html = plainLetter(false, [['title' => 'letter.pdf', 'category' => 'Supplier Letter']]);

    expect($html)->toContain('<h2 class="section">1. Purpose of Request</h2>')
        ->toContain('Submitted for your consideration and approval.')
        ->toContain('/Attach (not appended)');
});
