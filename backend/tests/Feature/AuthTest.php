<?php

namespace Tests\Feature;

use App\Enums\PremiumPlan;
use App\Enums\UserRole;
use App\Models\Attempt;
use App\Models\Bookmark;
use App\Models\Device;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Auth\GoogleIdTokenVerifier;
use App\Services\FeatureSwitches;
use App\Services\PremiumService;
use App\Services\StudentIdGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakeGoogleVerifier;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(GoogleIdTokenVerifier::class, new FakeGoogleVerifier);
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function registerDevice(?string $installId = null): array
    {
        $installId ??= (string) Str::uuid();
        $response = $this->postJson('/api/v1/auth/device', [
            'install_id' => $installId,
            'platform' => 'android',
            'app_version' => '1.0.0+1',
        ]);
        $response->assertSuccessful();

        return [$installId, (string) $response->json('token'), (array) $response->json('user')];
    }

    public function test_new_install_gets_an_anonymous_account_with_a_student_id(): void
    {
        $response = $this->postJson('/api/v1/auth/device', [
            'install_id' => (string) Str::uuid(),
            'platform' => 'android',
        ]);

        $response->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('user.signed_in', false)
            ->assertJsonPath('user.premium.active', false);

        $this->assertTrue(StudentIdGenerator::isValid((string) $response->json('user.student_id')));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('devices', 1);
    }

    /**
     * The app's requests can all get "signed out" at once and each register the same install. On
     * MySQL the second one then meets a deadlock (seen with parallel processes: 2 of 3 failed with
     * a server error). It must try again and get the account the first one made.
     */
    public function test_the_same_install_registering_twice_at_once_gets_one_account(): void
    {
        $installId = (string) Str::uuid();
        $this->app->instance(StudentIdGenerator::class, new class($installId) extends StudentIdGenerator
        {
            public int $calls = 0;

            public function __construct(private readonly string $installId) {}

            public function generate(): string
            {
                if (++$this->calls === 1) {
                    // Meanwhile the other request made the account, and the database stopped this one.
                    $winner = User::factory()->create();
                    Device::query()->create([
                        'user_id' => $winner->id, 'device_hash' => Device::hashInstallId($this->installId),
                        'platform' => 'android', 'first_seen_at' => now(), 'last_seen_at' => now(),
                    ]);
                    throw new QueryException('mysql', 'insert into `devices` …', [], new \PDOException(
                        'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }

                return parent::generate();
            }
        });

        $response = $this->postJson('/api/v1/auth/device', ['install_id' => $installId, 'platform' => 'android']);

        $response->assertOk()->assertJsonPath('created', false);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('devices', 1);
        $this->assertSame(User::query()->sole()->student_id, $response->json('user.student_id'));
    }

    public function test_other_errors_while_registering_are_not_tried_again(): void
    {
        $generator = new class extends StudentIdGenerator
        {
            public int $calls = 0;

            public function generate(): string
            {
                $this->calls++;
                throw new \RuntimeException('Could not generate a unique student ID.');
            }
        };
        $this->app->instance(StudentIdGenerator::class, $generator);

        $this->postJson('/api/v1/auth/device', ['install_id' => (string) Str::uuid(), 'platform' => 'android'])->assertServerError();
        $this->assertSame(1, $generator->calls);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_install_id_is_stored_hashed(): void
    {
        $installId = (string) Str::uuid();
        $this->registerDevice($installId);

        $this->assertDatabaseMissing('devices', ['device_hash' => $installId]);
        $this->assertDatabaseHas('devices', ['device_hash' => Device::hashInstallId($installId)]);
    }

    public function test_same_install_gets_the_same_account_and_old_token_stops_working(): void
    {
        [$installId, $firstToken, $firstUser] = $this->registerDevice();

        $again = $this->postJson('/api/v1/auth/device', ['install_id' => $installId, 'platform' => 'android']);

        $again->assertOk()->assertJsonPath('created', false)
            ->assertJsonPath('user.student_id', $firstUser['student_id']);
        $this->assertDatabaseCount('users', 1);

        $this->app['auth']->forgetGuards();
        $this->withToken($firstToken)->getJson('/api/v1/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken((string) $again->json('token'))->getJson('/api/v1/me')->assertOk();
    }

    public function test_device_registration_validates_input(): void
    {
        $this->postJson('/api/v1/auth/device', ['install_id' => 'not-a-uuid', 'platform' => 'android'])
            ->assertUnprocessable()->assertJsonValidationErrors('install_id');
        $this->postJson('/api/v1/auth/device', ['install_id' => (string) Str::uuid(), 'platform' => 'windows'])
            ->assertUnprocessable()->assertJsonValidationErrors('platform');
    }

    public function test_api_needs_a_token(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->getJson('/api/v1/catalog')->assertUnauthorized();
        $this->postJson('/api/v1/attempts', [])->assertUnauthorized();
    }

    public function test_google_sign_in_links_the_current_account(): void
    {
        [$installId, $token, $user] = $this->registerDevice();

        $response = $this->withToken($token)->postJson('/api/v1/auth/google', [
            'id_token' => 'good:sub-1:hodan@example.com',
            'install_id' => $installId,
        ]);

        $response->assertOk()
            ->assertJsonPath('merged', false)
            ->assertJsonPath('user.signed_in', true)
            ->assertJsonPath('user.student_id', $user['student_id']);
        $this->assertDatabaseHas('users', ['student_id' => $user['student_id'], 'google_sub' => 'sub-1', 'email' => 'hodan@example.com']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.google_linked']);
    }

    public function test_google_sign_in_on_a_new_phone_moves_progress_into_the_existing_account(): void
    {
        // Phone 1: signed in, has one attempt and a bookmark.
        [$install1, $token1, $user1] = $this->registerDevice();
        $this->withToken($token1)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-1:', 'install_id' => $install1])->assertOk();
        $owner = User::query()->where('student_id', $user1['student_id'])->firstOrFail();
        $question = Question::factory()->withOptions()->create();
        Attempt::query()->create(['user_id' => $owner->id, 'client_uuid' => (string) Str::uuid(), 'mode' => 'quick10', 'started_at' => now(), 'finished_at' => now(), 'total' => 1, 'correct' => 1]);

        // Phone 2: anonymous, has its own attempt, a bookmark, a shared attempt uuid and a paid Premium grant.
        $this->app['auth']->forgetGuards();
        [$install2, $token2, $user2] = $this->registerDevice();
        $anon = User::query()->where('student_id', $user2['student_id'])->firstOrFail();
        Attempt::query()->create(['user_id' => $anon->id, 'client_uuid' => (string) Str::uuid(), 'mode' => 'quick10', 'started_at' => now(), 'finished_at' => now(), 'total' => 2, 'correct' => 1]);
        Bookmark::query()->create(['user_id' => $anon->id, 'question_id' => $question->id]);
        $helper = User::factory()->staff(UserRole::PaymentsHelper)->create();
        app(PremiumService::class)->grant($anon, PremiumPlan::Term, $helper, 'TX-1');

        $response = $this->withToken($token2)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-1:', 'install_id' => $install2]);

        $response->assertOk()
            ->assertJsonPath('merged', true)
            ->assertJsonPath('user.student_id', $user1['student_id'])
            ->assertJsonPath('user.premium.active', true);

        $this->assertDatabaseMissing('users', ['id' => $anon->id]);
        $this->assertSame(2, Attempt::query()->where('user_id', $owner->id)->count());
        $this->assertSame(1, Bookmark::query()->where('user_id', $owner->id)->count());
        $this->assertSame(2, Device::query()->where('user_id', $owner->id)->count());

        // The old anonymous token is gone; the new one works.
        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/v1/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken((string) $response->json('token'))->getJson('/api/v1/me')
            ->assertOk()->assertJsonPath('user.student_id', $user1['student_id']);
    }

    /**
     * Bug hunt 4: the merge moved attempts, bookmarks, devices and Premium, then deleted the phone's
     * account, and the database deleted everything else with it: a friend's battle, a payment request,
     * reports, rewarded-ad unlocks, today's AI use (the daily limit reset), friends invited with the
     * phone's code. All of it now moves to the kept account.
     */
    public function test_google_sign_in_on_a_new_phone_keeps_battles_payments_reports_and_more(): void
    {
        [$install1, $token1, $user1] = $this->registerDevice();
        $this->withToken($token1)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-9:', 'install_id' => $install1])->assertOk();
        $owner = User::query()->where('student_id', $user1['student_id'])->firstOrFail();

        $this->app['auth']->forgetGuards();
        [$install2, $token2, $user2] = $this->registerDevice();
        $anon = User::query()->where('student_id', $user2['student_id'])->firstOrFail();
        $friend = User::factory()->create(['nickname' => 'Friend']);
        $joiner = User::factory()->create();
        $question = Question::factory()->withOptions()->create();
        $subject = Subject::query()->firstOrFail();
        $explanation = DB::table('ai_explanations')->insertGetId(['question_id' => $question->id, 'question_version' => 1, 'body' => 'x', 'model' => 'm', 'input_tokens' => 1, 'output_tokens' => 1, 'cost_micro_usd' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $rows = [
            'battles' => DB::table('battles')->insertGetId(['code' => 'ABC123', 'key' => 'g12-natural', 'is_random' => false, 'question_ids' => json_encode([$question->id]), 'creator_id' => $friend->id, 'opponent_id' => $anon->id, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]),
            'payment_requests' => DB::table('payment_requests')->insertGetId(['user_id' => $anon->id, 'plan' => 'term', 'payment_ref' => 'TX-9', 'created_at' => now(), 'updated_at' => now()]),
            'question_reports' => DB::table('question_reports')->insertGetId(['question_id' => $question->id, 'user_id' => $anon->id, 'question_version' => 1, 'reason' => 'wrong_key', 'created_at' => now(), 'updated_at' => now()]),
            'nickname_reports' => DB::table('nickname_reports')->insertGetId(['reporter_id' => $anon->id, 'reported_user_id' => $friend->id, 'nickname' => 'Friend', 'reason' => 'rude', 'created_at' => now(), 'updated_at' => now()]),
            'ad_rewards' => DB::table('ad_rewards')->insertGetId(['user_id' => $anon->id, 'kind' => 'explanation', 'created_at' => now()]),
            'ai_requests' => DB::table('ai_requests')->insertGetId(['user_id' => $anon->id, 'ai_explanation_id' => $explanation, 'cached' => false, 'created_at' => now()]),
            'ai_feedback' => DB::table('ai_feedback')->insertGetId(['user_id' => $anon->id, 'ai_explanation_id' => $explanation, 'helpful' => true, 'created_at' => now(), 'updated_at' => now()]),
            'reported' => DB::table('nickname_reports')->insertGetId(['reporter_id' => $friend->id, 'reported_user_id' => $anon->id, 'nickname' => 'Anon', 'reason' => 'rude', 'created_at' => now(), 'updated_at' => now()]),
            'referrals' => DB::table('referrals')->insertGetId(['inviter_id' => $anon->id, 'invitee_id' => $joiner->id, 'created_at' => now(), 'updated_at' => now()]),
            'random_exam_draws' => DB::table('random_exam_draws')->insertGetId(['user_id' => $anon->id, 'subject_id' => $subject->id, 'question_count' => 50, 'created_at' => now()]),
        ];

        // Rows the kept account already has, or that would point at itself, stay behind without an error.
        DB::table('question_reports')->insert(['question_id' => $question->id, 'user_id' => $owner->id, 'question_version' => 1, 'reason' => 'typo', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_feedback')->insert(['user_id' => $owner->id, 'ai_explanation_id' => $explanation, 'helpful' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nickname_reports')->insert(['reporter_id' => $owner->id, 'reported_user_id' => $friend->id, 'nickname' => 'FRIEND', 'reason' => 'rude', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nickname_reports')->insert(['reporter_id' => $owner->id, 'reported_user_id' => $anon->id, 'nickname' => 'Anon', 'reason' => 'rude', 'created_at' => now(), 'updated_at' => now()]);
        $selfBattle = DB::table('battles')->insertGetId(['code' => 'SELF12', 'key' => 'g12-natural', 'is_random' => false, 'question_ids' => json_encode([$question->id]), 'creator_id' => $owner->id, 'opponent_id' => $anon->id, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $this->withToken($token2)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-9:', 'install_id' => $install2])
            ->assertOk()->assertJsonPath('merged', true);
        $this->assertDatabaseMissing('battles', ['id' => $selfBattle]);
        $this->assertSame(0, DB::table('nickname_reports')->whereColumn('reporter_id', 'reported_user_id')->count());
        $this->assertSame(1, DB::table('question_reports')->where('user_id', $owner->id)->count(), 'the kept report stays, the copy goes');

        $this->assertDatabaseMissing('users', ['id' => $anon->id]);
        $owners = [
            'battles' => 'opponent_id', 'payment_requests' => 'user_id',
            'ad_rewards' => 'user_id', 'ai_requests' => 'user_id', 'referrals' => 'inviter_id',
            'random_exam_draws' => 'user_id',
        ];
        foreach ($owners as $table => $column) {
            $this->assertSame($owner->id, DB::table($table)->where('id', $rows[$table])->value($column), $table);
        }
        $this->assertSame($owner->id, DB::table('nickname_reports')->where('id', $rows['reported'])->value('reported_user_id'), 'a report about the student moves');
        // The kept account's own feedback and report win; the phone's copies go with its account.
        $this->assertSame([0], DB::table('ai_feedback')->where('user_id', $owner->id)->pluck('helpful')->map(fn ($h) => (int) $h)->all());
        $this->assertGreaterThanOrEqual(1, DB::table('nickname_reports')->where('reporter_id', $owner->id)->where('reported_user_id', $friend->id)->count());
    }

    public function test_google_sign_in_with_another_google_account_is_refused(): void
    {
        [$installId, $token] = $this->registerDevice();
        $this->withToken($token)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-1:', 'install_id' => $installId])->assertOk();

        $user = User::query()->where('google_sub', 'sub-1')->firstOrFail();
        $newToken = $user->createToken('t')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-2:', 'install_id' => $installId])
            ->assertStatus(409)->assertJsonPath('code', 'account_conflict');
    }

    public function test_invalid_google_token_is_refused(): void
    {
        [$installId, $token] = $this->registerDevice();

        $this->withToken($token)->postJson('/api/v1/auth/google', ['id_token' => 'forged', 'install_id' => $installId])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_google_token');
        $this->assertDatabaseMissing('users', ['google_sub' => 'forged']);
    }

    public function test_google_identity_of_a_staff_member_cannot_be_taken(): void
    {
        $staff = User::factory()->staff(UserRole::SuperAdmin)->create();
        $staff->google_sub = 'staff-sub';
        $staff->save();

        [$installId, $token] = $this->registerDevice();

        $this->withToken($token)->postJson('/api/v1/auth/google', ['id_token' => 'good:staff-sub:', 'install_id' => $installId])
            ->assertStatus(409);
        $this->assertDatabaseHas('users', ['id' => $staff->id, 'role' => 'super_admin']);
    }

    public function test_google_sign_in_can_be_switched_off(): void
    {
        app(FeatureSwitches::class)->set('google_sign_in', false);
        [$installId, $token] = $this->registerDevice();

        $this->withToken($token)->postJson('/api/v1/auth/google', ['id_token' => 'good:sub-1:', 'install_id' => $installId])
            ->assertForbidden()->assertJsonPath('code', 'feature_disabled');
    }

    public function test_logout_revokes_the_token(): void
    {
        [, $token] = $this->registerDevice();

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }
}
