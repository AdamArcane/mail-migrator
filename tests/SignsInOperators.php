<?php

namespace Tests;

use App\Models\Operator;

trait SignsInOperators
{
    private function guestOperator(): static
    {
        \Illuminate\Support\Facades\Auth::logout();
        $this->app['auth']->forgetGuards();
        return $this;
    }

    private function signInOperator(string $role = 'admin'): array
    {
        config(['hashing.bcrypt.rounds' => 4]);
        $user = Operator::unguarded(fn () => Operator::firstOrCreate(['email' => 'fixture-'.$role.'@example.com'], [
            'password' => 'fixture-password-for-tests', 'role' => $role,
            'enabled' => true, 'session_version' => bin2hex(random_bytes(32)),
        ]));
        $this->actingAs($user)->withSession(['operator_session_version' => $user->session_version]);
        return [];
    }
}
