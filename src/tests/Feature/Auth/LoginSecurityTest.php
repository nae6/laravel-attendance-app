<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authentication_timebox_is_configured_for_four_hundred_milliseconds(): void
    {
        $this->assertSame(400_000, config('auth.timebox_duration'));
    }

    public function test_admin_email_with_wrong_password_on_user_login_returns_generic_error(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->from('/login')->post('/login', [
            'login_type' => 'user',
            'email' => $admin->email,
            'password' => 'wrong-password',
        ]);

        $response->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'ログイン情報が登録されていません'])
            ->assertSessionDoesntHaveErrors(['role']);

        $this->assertGuest();
    }

    public function test_user_email_with_wrong_password_on_admin_login_returns_generic_error(): void
    {
        $user = User::factory()->create();

        $response = $this->from('/admin/login')->post('/login', [
            'login_type' => 'admin',
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertRedirect('/admin/login')
            ->assertSessionHasErrors(['email' => 'ログイン情報が登録されていません'])
            ->assertSessionDoesntHaveErrors(['role']);

        $this->assertGuest();
    }
}
