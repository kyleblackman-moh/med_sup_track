<?php

namespace App\Support;

/**
 * Kyle, 2026-12-07: the server's fuzzy matching for the live searches. A search
 * is split into words on spaces; every word must match one of a record's
 * fields, in any order. A word matches when a field contains it (case
 * ignored). A word of letters and digits only may also match the start of a
 * field's word with one typo (4 to 7 letters) or two (8 or more), or by its
 * letters in order inside a word that starts with the same letter. A word with
 * other characters (%, _, [, -) matches literally only.
 */
final class FuzzyMatch
{
    /** The most words read from one search. */
    public const MAX_WORDS = 8;

    /**
     * The search's words, in order.
     *
     * @return list<string>
     */
    public static function words(string $search): array
    {
        $words = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values($words), 0, self::MAX_WORDS);
    }

    /**
     * The record's score for the words (higher is better), or null when a word
     * matches none of its fields.
     *
     * @param  list<string>  $words
     * @param  list<string|null>  $fields
     */
    public static function score(array $words, array $fields): ?int
    {
        $fields = array_values(array_filter(array_map(
            fn (?string $field) => $field === null ? '' : mb_strtolower($field),
            $fields,
        ), fn (string $field) => $field !== ''));

        $total = 0;
        foreach ($words as $word) {
            $best = self::wordScore(mb_strtolower($word), $fields);
            if ($best === 0) {
                return null;
            }
            $total += $best;
        }

        return $total;
    }

    /** @param list<string> $fields lower case */
    private static function wordScore(string $word, array $fields): int
    {
        foreach ($fields as $field) {
            if (str_contains($field, $word)) {
                return 3;
            }
        }

        if (preg_match('/^[\p{L}\p{N}]+$/u', $word) !== 1) {
            return 0; // punctuation matches literally only
        }

        $length = mb_strlen($word);
        $typos = $length < 4 ? 0 : ($length < 8 ? 1 : 2);
        $best = 0;
        foreach ($fields as $field) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $field, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
                if ($typos > 0) {
                    $start = mb_substr($candidate, 0, $length + $typos);
                    $distance = min(
                        levenshtein($word, mb_substr($start, 0, $length)),
                        levenshtein($word, $start),
                    );
                    if ($distance <= $typos) {
                        return 2;
                    }
                }
                if ($length >= 3 && mb_substr($candidate, 0, 1) === mb_substr($word, 0, 1) && self::inOrder($word, $candidate)) {
                    $best = 1;
                }
            }
        }

        return $best;
    }

    /** True when every letter of $needle appears in $haystack, in order. */
    private static function inOrder(string $needle, string $haystack): bool
    {
        $letters = mb_str_split($needle);
        $at = 0;
        foreach (mb_str_split($haystack) as $letter) {
            if ($letter === $letters[$at]) {
                $at++;
                if ($at === count($letters)) {
                    return true;
                }
            }
        }

        return false;
    }
}
