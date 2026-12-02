<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\UserMessages;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_admin_login_opens_the_admin_dashboard(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->post(route('login.attempt'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_login_preserves_an_allowed_intended_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->withSession(['url.intended' => route('admin.jobs.index')])
            ->post(route('login.attempt'), [
                'email' => $admin->email,
                'password' => 'password',
            ])->assertRedirect(route('admin.jobs.index'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_member_login_falls_back_to_the_dashboard_for_an_admin_destination(): void
    {
        $member = User::factory()->create();

        $this->withSession(['url.intended' => route('admin.dashboard')])
            ->post(route('login.attempt'), [
                'email' => $member->email,
                'password' => 'password',
            ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($member);
        $this->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_an_incompatible_stored_hash_is_a_failed_login(): void
    {
        config(['hashing.driver' => 'bcrypt', 'hashing.bcrypt.verify' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        DB::table('users')->where('id', $admin->id)->update(['password' => 'invalid-test-hash']);

        $this->from(route('login'))->post(route('login.attempt'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => UserMessages::get('invalid_credentials')['message']]);

        $this->assertGuest();
        $this->assertDatabaseHas('user_activity_log', [
            'attempted_email' => $admin->email,
            'action' => 'login_failed',
        ]);
        $this->assertSame(1, RateLimiter::attempts($admin->email.'|127.0.0.1'));
    }

    public function test_unrelated_authentication_errors_are_reported(): void
    {
        Event::listen(Attempting::class, static function (): never {
            throw new \RuntimeException('Unexpected authentication error.');
        });

        $this->post(route('login.attempt'), [
            'email' => 'test@example.com',
            'password' => 'password',
        ])->assertServerError();
    }

    public function test_password_reset_restores_the_admin_login(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        DB::table('users')->where('id', $admin->id)->update(['password' => 'invalid-test-hash']);
        $password = 'new-test-password';

        $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($admin),
            'email' => $admin->email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check($password, $admin->fresh()->password));
        $this->post(route('login.attempt'), [
            'email' => $admin->email,
            'password' => $password,
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }
}
