<?php

use App\Support\FuzzyMatch;

// Kyle, 2026-12-07: the server's fuzzy matching (the Requests live search's typo step). No DB.

const FUZZY_FIELDS = ['NOR-2026-0042', 'Amoxicillin capsules', '500mg', '02345678', 'Excess Tender'];

it('splits a search into words on spaces, at most eight', function () {
    expect(FuzzyMatch::words('  insulin   glargine '))->toBe(['insulin', 'glargine'])
        ->and(FuzzyMatch::words(''))->toBe([])
        ->and(FuzzyMatch::words('a b c d e f g h i j'))->toHaveCount(FuzzyMatch::MAX_WORDS);
});

it('matches every word in any order, case ignored', function (string $search) {
    expect(FuzzyMatch::score(FuzzyMatch::words($search), FUZZY_FIELDS))->not->toBeNull();
})->with(['amox', 'tender excess', 'CAPSULES amoxicillin', '0042', '500mg excess']);

it('allows a typo or two at the start of a word, and letters in order', function (string $search) {
    expect(FuzzyMatch::score(FuzzyMatch::words($search), FUZZY_FIELDS))->not->toBeNull();
})->with(['amoxcillin', 'amoxicilin', 'exess', 'capsuels', 'amx']);

it('needs every word to match something', function (string $search) {
    expect(FuzzyMatch::score(FuzzyMatch::words($search), FUZZY_FIELDS))->toBeNull();
})->with(['amoxicillin insulin', 'zzz', 'xyz', 'no such thing']);

it('matches words with punctuation literally only', function () {
    expect(FuzzyMatch::score(['nor-2026'], FUZZY_FIELDS))->not->toBeNull()
        ->and(FuzzyMatch::score(['amox%cillin'], FUZZY_FIELDS))->toBeNull()
        ->and(FuzzyMatch::score(['[a-z]mox'], FUZZY_FIELDS))->toBeNull();
});

it('scores a contained word above a typo', function () {
    expect(FuzzyMatch::score(['amoxicillin'], FUZZY_FIELDS))->toBeGreaterThan(FuzzyMatch::score(['amoxcillin'], FUZZY_FIELDS));
});
