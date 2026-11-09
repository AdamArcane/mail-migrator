<?php

namespace Tests;

use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class OperatorUsersTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private function account(string $email = 'new@example.com', string $role = 'operator'): array
    {
        return ['email' => $email, 'role' => $role, 'password' => 'a-long-unique-password', 'password_confirmation' => 'a-long-unique-password'];
    }

    public function test_guests_and_operators_cannot_read_or_mutate_users(): void
    {
        $this->get('/operator/settings/users')->assertRedirect('/operator/login');
        $this->post('/operator/settings/users', $this->account())->assertRedirect('/operator/login');
        $this->post('/operator/settings/users/1', ['role' => 'admin', 'enabled' => 0])->assertRedirect('/operator/login');
        $this->signInOperator('operator');
        $this->get('/operator/settings/users')->assertForbidden();
        $this->get('/operator/settings/users/new')->assertForbidden();
        $this->get('/operator/settings/users/'.Auth::id().'/edit')->assertForbidden();
        $this->post('/operator/settings/users', $this->account())->assertForbidden();
        $this->post('/operator/settings/users/'.Auth::id(), ['role' => 'admin', 'enabled' => 1])->assertForbidden();
        $this->assertDatabaseCount('operators', 1);
        $this->assertSame('operator', Auth::user()->fresh()->role);
    }

    public function test_settings_categories_render_and_admin_can_create_both_roles_without_exposing_secrets(): void
    {
        $this->signInOperator();
        $this->get('/operator/settings')->assertOk()->assertSee('Settings categories')->assertSee('Notifications')->assertSee('Users')->assertSee('Email delivery');
        $this->get('/operator/settings/users')->assertOk()->assertSee('Create account')->assertSee('aria-label="Workspace accounts"', false)->assertDontSee('name="password"', false)->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/operator/settings/users/new')->assertOk()->assertSee('Confirm password');
        foreach (['operator', 'admin'] as $role) {
            $this->post('/operator/settings/users', $this->account(strtoupper($role).'@EXAMPLE.COM', $role))->assertRedirect('/operator/settings/users');
            $user = Operator::where('email', $role.'@example.com')->firstOrFail();
            $this->assertSame($role, $user->role);
            $this->assertTrue($user->enabled);
            $this->assertTrue(Hash::check('a-long-unique-password', $user->password));
            $this->get('/operator/settings/users')->assertOk()->assertSee($user->email)->assertDontSee($user->password)->assertDontSee($user->session_version)->assertDontSee('a-long-unique-password');
        }
    }

    public function test_creation_validates_duplicates_roles_and_password_confirmation_without_flashing_passwords(): void
    {
        $this->signInOperator();
        $this->post('/operator/settings/users', $this->account('FIXTURE-ADMIN@EXAMPLE.COM'))->assertSessionHasErrors(['email'], null, 'create');
        $this->post('/operator/settings/users', array_replace($this->account(), ['role' => 'owner', 'password_confirmation' => 'wrong']))->assertSessionHasErrors(['role', 'password'], null, 'create');
        $this->assertArrayNotHasKey('password', session()->getOldInput());
        $this->assertArrayNotHasKey('password_confirmation', session()->getOldInput());
        $this->post('/operator/settings/users', array_replace($this->account(), ['password' => str_repeat('é', 40), 'password_confirmation' => str_repeat('é', 40)]))->assertSessionHasErrors(['password'], null, 'create');
        $this->post('/operator/settings/users', array_replace($this->account(), ['password' => ['invalid']]))->assertSessionHasErrors(['password'], null, 'create');
        $this->assertDatabaseCount('operators', 1);
    }

    public function test_admin_can_change_roles_disable_and_reenable_and_revoke_sessions(): void
    {
        $this->signInOperator();
        $this->post('/operator/settings/users', $this->account())->assertRedirect();
        $user = Operator::where('email', 'new@example.com')->firstOrFail();
        $version = $user->session_version;
        $this->post('/operator/settings/users/'.$user->id, ['role' => 'admin', 'enabled' => 1])->assertRedirect('/operator/settings/users');
        $this->assertSame('admin', $user->fresh()->role);
        $this->assertNotSame($version, $user->fresh()->session_version);
        $version = $user->fresh()->session_version;
        $this->post('/operator/settings/users/'.$user->id, ['role' => 'admin', 'enabled' => 0])->assertRedirect('/operator/settings/users');
        $this->assertFalse($user->fresh()->enabled);
        $this->actingAs($user->fresh())->withSession(['operator_session_version' => $version]);
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->signInOperator();
        $this->post('/operator/settings/users/'.$user->id, ['role' => 'operator', 'enabled' => 1])->assertRedirect('/operator/settings/users');
        $this->assertTrue($user->fresh()->enabled);
        $this->assertSame('operator', $user->fresh()->role);
        $this->post('/operator/settings/users/'.$user->id, ['role' => 'invalid', 'enabled' => 1])->assertSessionHasErrors('role');
        $this->post('/operator/settings/users/999999', ['role' => 'operator', 'enabled' => 1])->assertNotFound();
    }

    public function test_last_admin_is_protected_and_self_demotion_with_another_admin_revokes_own_session(): void
    {
        $this->signInOperator();
        $id = Auth::id();
        $this->post('/operator/settings/users/'.$id, ['role' => 'operator', 'enabled' => 1])->assertSessionHasErrors('role');
        $this->post('/operator/settings/users/'.$id, ['role' => 'admin', 'enabled' => 0])->assertSessionHasErrors('role');
        $this->assertTrue(Auth::user()->fresh()->enabled);
        $this->assertSame('admin', Auth::user()->fresh()->role);
        $this->post('/operator/settings/users', $this->account('second@example.com', 'admin'))->assertRedirect();
        $this->post('/operator/settings/users/'.$id, ['role' => 'operator', 'enabled' => 1])->assertRedirect('/operator/login');
        $this->get('/operator')->assertRedirect('/operator/login');
    }

    public function test_password_reset_requires_an_administrator(): void
    {
        $payload = ['password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'];
        $this->post('/operator/settings/users/1/password', $payload)->assertRedirect('/operator/login');
        $this->signInOperator('operator');
        $user = Auth::user();
        $hash = $user->password;
        $this->post('/operator/settings/users/'.$user->id.'/password', $payload)->assertForbidden();
        $this->assertSame($hash, $user->fresh()->password);
    }

    public function test_password_reset_changes_only_password_and_session_version_and_revokes_old_login(): void
    {
        $this->signInOperator();
        $this->post('/operator/settings/users', $this->account())->assertRedirect();
        $user = Operator::where('email', 'new@example.com')->firstOrFail();
        $version = $user->session_version;
        $this->post('/operator/settings/users/'.$user->id.'/password', [
            'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password',
            'enabled' => 0, 'role' => 'admin',
        ])->assertRedirect('/operator/settings/users');
        $updated = $user->fresh();
        $this->assertTrue(Hash::check('a-new-long-password', $updated->password));
        $this->assertFalse(Hash::check('a-long-unique-password', $updated->password));
        $this->assertNotSame($version, $updated->session_version);
        $this->assertSame('operator', $updated->role);
        $this->assertTrue($updated->enabled);
        $this->get('/operator/settings/users/'.$user->id.'/edit')->assertOk()->assertSee('Reset password')->assertDontSee('a-new-long-password')->assertDontSee($updated->password);
        $this->actingAs($updated)->withSession(['operator_session_version' => $version]);
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->post('/operator/login', ['email' => $updated->email, 'password' => 'a-long-unique-password'])->assertSessionHasErrors('email');
        $this->post('/operator/login', ['email' => $updated->email, 'password' => 'a-new-long-password'])->assertRedirect();
        $this->get('/operator')->assertOk();
    }

    public function test_password_reset_validates_confirmation_and_length_without_flashing_secrets(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $hash = $user->password;
        $path = '/operator/settings/users/'.$user->id.'/password';
        foreach ([['short', 'short'], ['a-new-long-password', 'mismatch'], [str_repeat('é', 40), str_repeat('é', 40)], [['invalid'], 'invalid']] as [$password, $confirmation]) {
            $this->from('/operator/settings/users/'.$user->id.'/edit')->post($path, ['password' => $password, 'password_confirmation' => $confirmation])
                ->assertSessionHasErrors(['password'], null, 'reset'.$user->id);
            $this->assertSame($hash, $user->fresh()->password);
            $this->assertArrayNotHasKey('password', session()->getOldInput());
            $this->assertArrayNotHasKey('password_confirmation', session()->getOldInput());
        }
        $this->get('/operator/settings/users/'.$user->id.'/edit')->assertOk()->assertSee('Reset password')->assertSee('role="alert"', false);
        $this->post('/operator/settings/users/999999/password', ['password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])->assertNotFound();
    }

    public function test_resetting_own_password_signs_out_and_disabled_accounts_stay_disabled(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $this->post('/operator/settings/users/'.$user->id.'/password', ['password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])->assertRedirect('/operator/login');
        $this->assertGuest();
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->assertTrue($user->fresh()->enabled);
        $this->assertSame('admin', $user->fresh()->role);
        $this->post('/operator/login', ['email' => $user->email, 'password' => 'a-new-long-password'])->assertRedirect();
        $this->post('/operator/settings/users', $this->account())->assertRedirect();
        $target = Operator::where('email', 'new@example.com')->firstOrFail();
        $this->post('/operator/settings/users/'.$target->id, ['role' => 'operator', 'enabled' => 0])->assertRedirect();
        $this->post('/operator/settings/users/'.$target->id.'/password', ['password' => 'another-new-password', 'password_confirmation' => 'another-new-password'])->assertRedirect('/operator/settings/users');
        $this->assertFalse($target->fresh()->enabled);
        $this->assertTrue(Hash::check('another-new-password', $target->fresh()->password));
    }

}
