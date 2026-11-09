<?php

namespace App\Http;

use App\Models\Operator;
use App\Support\OperatorAccounts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OperatorUsersController
{
    public function index()
    {
        return view('operator-users', ['users' => Operator::orderBy('email')->paginate(20)]);
    }

    public function create()
    {
        return view('operator-user-create');
    }

    public function edit(int $id)
    {
        return view('operator-user-edit', ['user' => Operator::findOrFail($id)]);
    }

    public function store(Request $request)
    {
        $request->merge(['email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : $request->input('email')]);
        $data = $request->validateWithBag('create', [
            'email' => ['required', 'string', 'email', 'max:254', Rule::unique('operators', 'email')],
            'role' => ['required', Rule::in(['admin', 'operator'])],
            'password' => $this->passwordRules(),
        ]);
        $user = new Operator;
        $user->email = $data['email'];
        $user->role = $data['role'];
        $user->password = $data['password'];
        $user->enabled = true;
        $user->session_version = bin2hex(random_bytes(32));
        $user->save();

        return redirect()->route('admin.users', [], 303)->with('operator_notice', 'Account created for '.$user->email.'.');
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['role' => ['required', Rule::in(['admin', 'operator'])], 'enabled' => ['required', 'boolean']]);
        $updated = OperatorAccounts::update($id, $data['role'], (bool) $data['enabled']);
        if ($id === $request->user()->id && ! hash_equals($request->user()->session_version, $updated->session_version)) {
            // Role changes revoke this session too. Send the administrator straight to sign-in.
            \Illuminate\Support\Facades\Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return redirect()->route('login', [], 303);
        }
        return redirect()->route('admin.users', [], 303)->with('operator_notice', 'Account updated. Access changes revoke existing sessions.');
    }

    public function resetPassword(Request $request, int $id)
    {
        $data = $request->validateWithBag('reset'.$id, ['password' => $this->passwordRules()]);
        $user = OperatorAccounts::resetPassword($id, $data['password']);
        if ($id === $request->user()->id) {
            \Illuminate\Support\Facades\Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return redirect()->route('login', [], 303);
        }
        return redirect()->route('admin.users', [], 303)->with('operator_notice', 'Password reset for '.$user->email.'. Existing sessions have been revoked.');
    }

    private function passwordRules(): array
    {
        return ['bail', 'required', 'string', 'min:15', 'confirmed', function ($attribute, $value, $fail): void {
            if (strlen($value) > 72) { $fail('The password must be no more than 72 bytes.'); }
        }];
    }

}
