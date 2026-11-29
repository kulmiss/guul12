<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Referral;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Owner's choice (QUESTIONS #40, "on a NEW phone"): an invited friend counts only on a phone that
 * never belonged to another account and never counted before. The phone sends a one-way code of
 * its Android ID; the server keeps only a keyed hash of that.
 */
class ReferralNewPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function key(string $phone): string
    {
        return hash('sha256', 'guul12:'.$phone);
    }

    private function codeOf(User $user): string
    {
        Sanctum::actingAs($user);

        return (string) $this->getJson('/api/v1/referral')->assertOk()->json('referral.code');
    }

    /** Signs up on a phone the way the app does. */
    private function signUp(string $phone): User
    {
        $json = $this->postJson('/api/v1/auth/device', [
            'install_id' => (string) Str::uuid(), 'platform' => 'android', 'app_version' => '1.0.0',
            'device_key' => $this->key($phone),
        ])->assertSuccessful()->json();

        return User::query()->where('student_id', $json['user']['student_id'])->sole();
    }

    /**
     * @return TestResponse<Response>
     */
    private function enter(User $friend, string $code, ?string $phone): TestResponse
    {
        Sanctum::actingAs($friend);

        return $this->postJson('/api/v1/referral', array_filter(['code' => $code, 'device_key' => $phone === null ? null : $this->key($phone)]));
    }

    public function test_only_a_one_way_keyed_hash_of_the_phone_is_stored(): void
    {
        $this->signUp('phone-A');
        $stored = Device::query()->sole()->hardware_hash;
        $this->assertIsString($stored);
        $this->assertSame(64, strlen($stored));
        $this->assertNotSame($this->key('phone-A'), $stored, 'never the code the phone sent');
        $this->assertStringNotContainsString('phone-A', $stored);
    }

    public function test_a_friend_on_a_new_phone_can_enter_the_code(): void
    {
        $inviter = $this->signUp('phone-A');
        $friend = $this->signUp('phone-B');
        $this->enter($friend, $this->codeOf($inviter), 'phone-B')->assertCreated();
        $this->assertNotNull(Referral::query()->sole()->invitee_phone);
    }

    public function test_the_inviters_own_phone_does_not_count(): void
    {
        $inviter = $this->signUp('phone-A');
        // A second account made on the same phone (for example after reinstalling).
        $second = $this->signUp('phone-A');
        $this->enter($second, $this->codeOf($inviter), 'phone-A')->assertStatus(409)->assertJsonPath('code', 'phone_used');
        $this->assertSame(0, Referral::query()->count());
    }

    public function test_a_phone_of_any_other_account_does_not_count(): void
    {
        $inviter = $this->signUp('phone-A');
        $this->signUp('phone-C'); // someone else's account
        $friend = $this->signUp('phone-D');
        $this->enter($friend, $this->codeOf($inviter), 'phone-C')->assertStatus(409)->assertJsonPath('code', 'phone_used');
    }

    public function test_two_new_accounts_on_one_phone_cannot_both_be_invited(): void
    {
        $inviter = $this->signUp('phone-A');
        $code = $this->codeOf($inviter);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->enter($first, $code, 'phone-E')->assertCreated();
        $this->enter($second, $code, 'phone-E')->assertStatus(409)->assertJsonPath('code', 'phone_used');
    }

    public function test_a_phone_counts_only_once_even_after_the_account_is_deleted(): void
    {
        $inviter = $this->signUp('phone-A');
        $friend = $this->signUp('phone-F');
        $this->enter($friend, $this->codeOf($inviter), 'phone-F')->assertCreated();
        Referral::query()->update(['status' => Referral::VALID, 'valid_at' => now()]);
        app(ReferralService::class)->rememberCountedPhone(Referral::query()->sole());

        // Delete the account and make a new one on the same phone: not "new" again.
        $friend->delete();
        $this->assertSame(1, DB::table('referral_phones')->count(), 'only the one-way code stays, with no student');
        $this->assertSame(['hardware_hash', 'created_at'], array_keys((array) DB::table('referral_phones')->first()));
        $again = $this->signUp('phone-F');
        $this->enter($again, $this->codeOf($inviter), 'phone-F')->assertStatus(409)->assertJsonPath('code', 'phone_used');
    }

    public function test_without_the_phone_code_the_invite_is_refused(): void
    {
        $inviter = $this->signUp('phone-A');
        $friend = User::factory()->create();
        $this->enter($friend, $this->codeOf($inviter), null)->assertStatus(422)->assertJsonValidationErrors('device_key');
        Sanctum::actingAs($friend);
        $this->postJson('/api/v1/referral', ['code' => 'X', 'device_key' => 'not-a-hash'])->assertStatus(422)->assertJsonValidationErrors('device_key');
    }

    public function test_an_app_already_installed_sends_its_phone_code_once(): void
    {
        $json = $this->postJson('/api/v1/auth/device', ['install_id' => $install = (string) Str::uuid(), 'platform' => 'android'])->assertSuccessful()->json();
        $this->assertNull(Device::query()->sole()->hardware_hash);
        $this->withToken($json['token'])->postJson('/api/v1/device-key', ['install_id' => $install, 'device_key' => $this->key('phone-G')])->assertOk();
        $this->assertNotNull(Device::query()->sole()->hardware_hash);
        // Another student's install cannot be changed.
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/device-key', ['install_id' => $install, 'device_key' => $this->key('phone-H')])->assertOk();
        $this->assertSame(1, Device::query()->whereNotNull('hardware_hash')->count());
        $this->assertSame(Device::hashHardwareKey($this->key('phone-G')), Device::query()->sole()->hardware_hash);
    }
}
