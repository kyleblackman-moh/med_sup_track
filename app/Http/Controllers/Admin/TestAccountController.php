<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-14: Create Test Accounts and Delete Test Accounts on
 * Roles & Permissions. 404 in production and for anyone but the ICT Super
 * Admin (TestAccounts::allowed).
 */
class TestAccountController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless(TestAccounts::allowed($request->user()), 404);

        $created = TestAccounts::create($request->user());

        return to_route('admin.roles.index')->with('success', "Created {$created} test accounts. Use Act As beside a role to test it.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort_unless(TestAccounts::allowed($request->user()), 404);

        if (UserSwitch::active($request)) {
            throw ValidationException::withMessages(['test_accounts' => 'Go back to your own account first.']);
        }

        $counts = TestAccounts::erase($request->user());

        return to_route('admin.roles.index')->with('success', "Test accounts deleted, with {$counts['cases']} test cases.");
    }
}
