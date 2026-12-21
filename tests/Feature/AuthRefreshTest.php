<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_expired_token_is_exchanged_for_a_working_one(): void
    {
        $token = auth('api')->login(User::factory()->create(['is_active' => true, 'role' => 'REGISTERED_USER']));
        auth('api')->forgetUser();
        $this->travel(config('jwt.ttl') + 5)->minutes();

        $fresh = $this->withToken($token)->postJson('/api/auth/refresh')->assertOk()->json('data.token');

        $this->assertNotSame($token, $fresh);
        auth()->forgetGuards();
        $this->withToken($fresh)->getJson('/api/auth/me')->assertOk();
    }

    public function test_a_deactivated_account_or_a_bad_token_is_refused(): void
    {
        $user = User::factory()->create(['is_active' => true, 'role' => 'REGISTERED_USER']);
        $token = auth('api')->login($user);
        auth('api')->forgetUser();
        $user->update(['is_active' => false]);

        $this->withToken($token)->postJson('/api/auth/refresh')->assertUnauthorized();
        auth()->forgetGuards();
        $this->withToken('not-a-token')->postJson('/api/auth/refresh')->assertUnauthorized();
    }

    public function test_logging_out_ends_the_token_at_once_despite_the_refresh_grace_period(): void
    {
        $token = auth('api')->login(User::factory()->create(['is_active' => true, 'role' => 'REGISTERED_USER']));
        auth('api')->forgetUser();

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        auth()->forgetGuards();
        $this->withToken($token)->postJson('/api/auth/refresh')->assertUnauthorized();
    }
}
