<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\TestAccounts;
use App\Accounts\UserSwitch;
use App\Enums\OrganisationType;
use App\Enums\Role;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-14: Create Test Accounts and Delete Test Accounts on
 * the Act As page, and Create Test Account on Users. 404 in production and for anyone but the ICT Super
 * Admin (TestAccounts::allowed).
 */
class TestAccountController extends Controller
{
    /** Kyle, 2026-12-14: Users → Create Test Account (any email, a password, one role). */
    public function storeOne(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless(TestAccounts::allowed($actor), 404);

        $roles = array_map(fn (Role $r) => $r->value, TestAccounts::roles());
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:'.TestAccounts::PASSWORD_MIN, 'max:255', 'confirmed'],
            'role' => ['required', 'string', Rule::in($roles)],
            'organisation_id' => ['nullable', 'string'],
        ]);
        $role = Role::from($data['role']);

        if ($role->userType() === UserType::Vendor) {
            $request->validate(['organisation_id' => [
                'required', Rule::exists('organisations', 'id')->where('type', OrganisationType::Vendor->value),
            ]], ['organisation_id.required' => 'Choose the vendor organisation.']);
        }

        $user = TestAccounts::createOne($actor, trim((string) ($data['name'] ?? '')), mb_strtolower(trim($data['email'])), $data['password'], $role, $data['organisation_id'] ?? null);

        return to_route('admin.users.show', $user)->with('success', 'Test account created. It can sign in now; no email was sent.');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(TestAccounts::allowed($request->user()), 404);

        $created = TestAccounts::create($request->user());

        return to_route('admin.act-as.index')->with('success', "Created {$created} test accounts. Use Act As beside a role to test it.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort_unless(TestAccounts::allowed($request->user()), 404);

        if (UserSwitch::active($request)) {
            throw ValidationException::withMessages(['test_accounts' => 'Go back to your own account first.']);
        }

        $counts = TestAccounts::erase($request->user());

        return to_route('admin.act-as.index')->with('success', "Test accounts deleted, with {$counts['cases']} test cases.");
    }
}
