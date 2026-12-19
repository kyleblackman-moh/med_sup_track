<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * Kyle, 2026-12-14: the password rules shown as a live checklist under every
 * new-password field, read from the app's policy (Password::defaults() in
 * AppServiceProvider) so the screen never disagrees with the server.
 */
final class PasswordPolicy
{
    /** @return list<array{key: string, label: string, min?: int}> */
    public static function checklist(): array
    {
        $rules = Password::default()->appliedRules();
        $items = [];

        if ($rules['min'] > 0) {
            $items[] = ['key' => 'length', 'label' => "At least {$rules['min']} characters", 'min' => (int) $rules['min']];
        }
        if ($rules['mixedCase']) {
            $items[] = ['key' => 'upper', 'label' => 'An uppercase letter (A–Z)'];
            $items[] = ['key' => 'lower', 'label' => 'A lowercase letter (a–z)'];
        } elseif ($rules['letters']) {
            $items[] = ['key' => 'letter', 'label' => 'A letter'];
        }
        if ($rules['numbers']) {
            $items[] = ['key' => 'number', 'label' => 'A number (0–9)'];
        }
        if ($rules['symbols']) {
            $items[] = ['key' => 'symbol', 'label' => 'A symbol, such as ! or #'];
        }

        return $items;
    }
}
