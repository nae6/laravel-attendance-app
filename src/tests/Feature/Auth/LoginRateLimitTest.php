<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_equivalent_email_addresses_share_the_same_login_limit(): void
    {
        $user = User::factory()->create(['email' => 'limiter-fixture@example.test']);
        $limit = RateLimiter::limiter('login');

        $request = static fn (string $email, string $ip = '192.0.2.1') => Request::create(
            '/login',
            'POST',
            ['email' => $email],
            [],
            [],
            ['REMOTE_ADDR' => $ip],
        );

        $canonical = $limit($request($user->email));
        $alternate = $limit($request('LIMITER-FIXTURE@example.test'));

        $this->assertSame($user->id, User::where('email', 'LIMITER-FIXTURE@example.test')->firstOrFail()->id);
        $this->assertSame(10, $canonical->maxAttempts);
        $this->assertSame(60, $canonical->decaySeconds);
        $this->assertSame($canonical->key, $alternate->key);
        $this->assertSame($user->id, User::where('email', 'limíter-fixture@example.test')->firstOrFail()->id);
        $this->assertSame($canonical->key, $limit($request('limíter-fixture@example.test'))->key);

        $this->assertNotSame($canonical->key, $limit($request($user->email, '192.0.2.2'))->key);
        $otherUser = User::factory()->create(['email' => 'other-fixture@example.test']);
        $this->assertNotSame($canonical->key, $limit($request($otherUser->email))->key);
    }

    public function test_login_limit_is_enforced_for_equivalent_email_addresses(): void
    {
        $user = User::factory()->create(['email' => 'throttle-fixture@example.test']);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post('/login', [
                'login_type' => 'user',
                'email' => $user->email,
                'password' => 'synthetic-incorrect-password',
            ])->assertRedirect();
        }

        $this->post('/login', [
            'login_type' => 'user',
            'email' => 'THROTTLE-FIXTURE@example.test',
            'password' => 'synthetic-incorrect-password',
        ])->assertTooManyRequests();

        $this->assertGuest();
    }
}
