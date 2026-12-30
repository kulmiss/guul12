<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * In Ethiopia many phones share one internet address (the mobile network puts them behind the same
 * IP). Signed-in students must each have their own request limit, not share one per address.
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const SHARED_IP = '196.188.1.1';

    public function test_signed_in_students_on_one_address_each_get_their_own_config_limit(): void
    {
        $students = User::factory()->count(125)->create();
        foreach ($students as $student) {
            $token = $student->createToken('app')->plainTextToken;
            $this->withServerVariables(['REMOTE_ADDR' => self::SHARED_IP])
                ->withToken($token)
                ->getJson('/api/v1/config')
                ->assertOk();
            $this->app['auth']->forgetGuards();
        }

        // One student alone is still limited.
        $token = $students->first()?->createToken('app')->plainTextToken;
        $this->assertIsString($token);
        for ($i = 0; $i < 119; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::SHARED_IP])->withToken($token)->getJson('/api/v1/config')->assertOk();
            $this->app['auth']->forgetGuards();
        }
        $this->withServerVariables(['REMOTE_ADDR' => self::SHARED_IP])->withToken($token)->getJson('/api/v1/config')->assertTooManyRequests();
    }

    public function test_without_a_token_the_config_limit_is_per_address(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => self::SHARED_IP])->getJson('/api/v1/config')->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => self::SHARED_IP])->getJson('/api/v1/config')->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '196.188.1.2'])->getJson('/api/v1/config')->assertOk();
    }
}
