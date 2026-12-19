<?php

use App\Enums\Permission;
use App\Enums\Role;

// Kyle, 2026-12-03: the Roles & Permissions page reads these. No DB.

it('labels and groups every permission and describes every role', function () {
    foreach (Permission::cases() as $p) {
        expect($p->label())->not->toBe('')
            ->and(Permission::GROUPS)->toContain($p->group());
    }

    foreach (Role::cases() as $r) {
        expect($r->description())->not->toBe('');
    }
});

it('gives MFA reset and the ICT Super Admin grant to ICT only', function () {
    $holders = fn (Permission $p) => array_values(array_map(fn (Role $r) => $r->value, array_filter(Role::cases(), fn (Role $r) => in_array($p, $r->permissions(), true))));

    expect($holders(Permission::UsersMfaReset))->toBe(['system_admin'])
        ->and($holders(Permission::UsersGrantAdmin))->toBe(['system_admin'])
        ->and(Role::SystemAdmin->label())->toBe('ICT Super Admin');
});
