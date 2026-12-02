<?php

return [

    /*
    | VAT rate the request form's VAT tick charged (Kyle, 2026-11-23), as a
    | decimal fraction: 0.125 = 12.5%. Kyle, 2026-12-02: VAT is now typed per
    | quotation as a percentage; this is read only by the 2026_12_02 migration,
    | which gives ticked quotations this rate so their totals do not change.
    */
    'vat_rate' => '0.125',

    /*
    | The request letter PDF (App\Letters\RequestLetter). The recipient is the
    | Ministry's addressee, so it lives here, not in the template. The letterhead,
    | sign-off and footer come from the vendor's organisation record.
    */
    'letter' => [
        'recipient' => [
            'name' => env('LETTER_RECIPIENT_NAME', 'Dr. Jeanine St. Bernard'),
            'title' => env('LETTER_RECIPIENT_TITLE', 'Chief Medical Officer (Ag)'),
            'ministry' => 'Ministry of Health',
            'address_lines' => ['4-6 Queen\'s Park East'],
            'city' => 'Port of Spain',
        ],
        'salutation' => env('LETTER_SALUTATION', 'Dear Dr. St. Bernard,'),

        // letter | a4
        'paper' => env('LETTER_PAPER', 'letter'),

        // The letterhead's left band. Until organisations carry their own colour.
        'band_colour' => '#ee8b5e',

        // qpdf appends the vendor's uploaded PDFs to the letter. The binary's
        // path, or its name when it is on PATH. Without it the letter lists the
        // documents instead.
        'qpdf' => env('QPDF_PATH', 'qpdf'),
    ],

];
