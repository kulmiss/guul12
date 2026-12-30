<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Question;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttemptTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->create();
        Sanctum::actingAs($this->student);
    }

    /**
     * @param  list<array<string, mixed>>  $answers
     * @return array<string, mixed>
     */
    private function payload(array $answers, ?string $uuid = null): array
    {
        return [
            'client_uuid' => $uuid ?? (string) Str::uuid(),
            'mode' => 'quick10',
            'started_at' => now()->subMinutes(5)->toIso8601String(),
            'finished_at' => now()->toIso8601String(),
            'answers' => $answers,
        ];
    }

    public function test_server_scores_the_answers_and_ignores_what_the_phone_claims(): void
    {
        $q1 = Question::factory()->withOptions()->create();
        $q2 = Question::factory()->create(['type' => QuestionType::Numeric, 'answer_key' => ['value' => 2, 'tolerance' => 0]]);

        $response = $this->postJson('/api/v1/attempts', $this->payload([
            ['question_id' => $q1->id, 'version' => 1, 'response' => 'B', 'time_ms' => 5000, 'is_correct' => false],
            ['question_id' => $q2->id, 'version' => 1, 'response' => '3', 'time_ms' => 5000, 'is_correct' => true],
        ]));

        $response->assertCreated()
            ->assertJsonPath('attempt.total', 2)
            ->assertJsonPath('attempt.correct', 1)
            ->assertJsonPath('attempt.answers.0.is_correct', true)
            ->assertJsonPath('attempt.answers.1.is_correct', false);

        $this->assertSame(1, $q1->refresh()->times_answered);
        $this->assertSame(1, $q1->times_correct);
        $this->assertSame(1, $q2->refresh()->times_answered);
        $this->assertSame(0, $q2->times_correct);
    }

    /** @param  list<array<string, mixed>>  $answers */
    private function queriesToSave(array $answers): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson('/api/v1/attempts', $this->payload($answers))->assertCreated();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /**
     * Speed (bug hunt 2): saving an attempt used 2 queries per answer, so a 60-question mock was ~130
     * queries in one transaction. Now the number of queries does not grow with the answers.
     */
    public function test_saving_more_answers_does_not_need_more_queries(): void
    {
        $questions = Question::factory()->withOptions()->count(30)->create();
        $answers = array_values($questions->map(fn (Question $q, int $i): array => [
            'question_id' => $q->id, 'version' => 1, 'response' => $i % 3 === 0 ? null : ($i % 2 === 0 ? 'A' : 'B'), 'time_ms' => 5000,
        ])->all());
        $this->queriesToSave([$answers[0]]); // warm up (settings cache)
        $this->assertSame($this->queriesToSave([$answers[0], $answers[1], $answers[2]]), $this->queriesToSave($answers));

        // Same results as one by one: stats per question, answers stored in the order sent.
        $before = Question::query()->pluck('times_correct', 'id')->all();
        $answered = Question::query()->pluck('times_answered', 'id')->all();
        $attempt = $this->postJson('/api/v1/attempts', $this->payload($answers))->assertCreated()->json('attempt');
        $this->assertSame($questions->pluck('id')->all(), array_column($attempt['answers'], 'question_id'));
        $this->assertSame(count(array_filter(array_column($attempt['answers'], 'is_correct'))), $attempt['correct']);
        $this->assertGreaterThan(0, $attempt['correct']);
        foreach ($questions as $i => $q) {
            $q->refresh();
            $this->assertSame($answered[$q->id] + 1, $q->times_answered, "answered {$i}");
            $this->assertSame($before[$q->id] + ($attempt['answers'][$i]['is_correct'] ? 1 : 0), $q->times_correct, "correct {$i}");
        }
        $rows = AttemptAnswer::query()->where('attempt_id', Attempt::query()->where('client_uuid', $attempt['client_uuid'])->value('id'))->orderBy('id')->get();
        $this->assertSame([null, 'B', 'A'], $rows->take(3)->pluck('response')->all());
        $this->assertSame([[1, 5000, false]], $rows->map(fn (AttemptAnswer $a): array => [$a->question_version, $a->time_ms, $a->too_fast])->unique()->values()->all());
        $this->assertNotNull($rows->first()?->created_at);
    }

    /**
     * Bug hunt 3: an answer's response had no size limit, so one upload could store megabytes per
     * answer. The app sends at most 120 typed characters or a short list of keys.
     */
    public function test_a_huge_response_is_refused_and_a_long_real_one_is_kept(): void
    {
        $question = Question::factory()->withOptions()->create();
        $answer = fn (mixed $response): array => [['question_id' => $question->id, 'version' => 1, 'response' => $response, 'time_ms' => 5000]];

        $this->postJson('/api/v1/attempts', $this->payload($answer(str_repeat('x', 100_000))))
            ->assertStatus(422)->assertJsonValidationErrors('answers.0.response');
        $this->postJson('/api/v1/attempts', $this->payload($answer(array_fill(0, 5000, 'A'))))
            ->assertStatus(422)->assertJsonValidationErrors('answers.0.response');
        $this->assertSame(0, AttemptAnswer::query()->count());

        // The longest the app can send: 120 typed characters of Amharic (3 bytes each).
        $this->postJson('/api/v1/attempts', $this->payload($answer(str_repeat('ሀ', 120))))->assertCreated();
        $this->assertSame(str_repeat('ሀ', 120), AttemptAnswer::query()->sole()->response);
    }

    public function test_times_with_an_offset_are_stored_in_utc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'UTC'));
        $q = Question::factory()->withOptions()->create();
        $payload = [
            ...$this->payload([['question_id' => $q->id, 'version' => 1, 'response' => 'B', 'time_ms' => 5000]]),
            'started_at' => '2026-11-25T12:30:00+03:00',
            'finished_at' => '2026-11-25T12:45:00+03:00',
        ];
        $this->postJson('/api/v1/attempts', $payload)->assertCreated();
        Carbon::setTestNow();

        $row = DB::table('attempts')->where('client_uuid', $payload['client_uuid'])->first();
        $this->assertNotNull($row);
        $this->assertSame('2026-11-25 09:30:00', (string) $row->started_at);
        $this->assertSame('2026-11-25 09:45:00', (string) $row->finished_at);
    }

    public function test_uploading_the_same_attempt_twice_counts_once(): void
    {
        $question = Question::factory()->withOptions()->create();
        $payload = $this->payload([['question_id' => $question->id, 'version' => 1, 'response' => 'B', 'time_ms' => 4000]]);

        $this->postJson('/api/v1/attempts', $payload)->assertCreated();
        $this->postJson('/api/v1/attempts', $payload)->assertOk()->assertJsonPath('attempt.correct', 1);

        $this->assertDatabaseCount('attempts', 1);
        $this->assertSame(1, $question->refresh()->times_answered);
    }

    public function test_hidden_unknown_and_repeated_questions_are_ignored(): void
    {
        $visible = Question::factory()->withOptions()->create();
        $draft = Question::factory()->status(QuestionStatus::Draft)->create();

        $this->postJson('/api/v1/attempts', $this->payload([
            ['question_id' => $visible->id, 'version' => 1, 'response' => 'B', 'time_ms' => 3000],
            ['question_id' => $visible->id, 'version' => 1, 'response' => 'B', 'time_ms' => 3000],
            ['question_id' => $draft->id, 'version' => 1, 'response' => 'B', 'time_ms' => 3000],
            ['question_id' => 999999, 'version' => 1, 'response' => 'B', 'time_ms' => 3000],
        ]))->assertCreated()->assertJsonPath('attempt.total', 1)->assertJsonPath('attempt.correct', 1);

        $this->assertSame(0, $draft->refresh()->times_answered);
    }

    public function test_too_fast_answers_are_flagged_and_time_is_capped(): void
    {
        app(Settings::class)->set('min_answer_ms', 800);
        app(Settings::class)->set('max_answer_ms', 60000);
        $question = Question::factory()->withOptions()->create();
        $other = Question::factory()->withOptions()->create();

        $this->postJson('/api/v1/attempts', $this->payload([
            ['question_id' => $question->id, 'version' => 1, 'response' => 'B', 'time_ms' => 120],
            ['question_id' => $other->id, 'version' => 1, 'response' => 'B', 'time_ms' => 999999999],
        ]))->assertCreated();

        $this->assertDatabaseHas('attempts', ['user_id' => $this->student->id, 'too_fast' => 1]);
        $this->assertDatabaseHas('attempt_answers', ['question_id' => $question->id, 'too_fast' => true, 'time_ms' => 120]);
        $this->assertDatabaseHas('attempt_answers', ['question_id' => $other->id, 'too_fast' => false, 'time_ms' => 60000]);
    }

    public function test_skipped_answer_counts_as_wrong(): void
    {
        $question = Question::factory()->withOptions()->create();

        $this->postJson('/api/v1/attempts', $this->payload([
            ['question_id' => $question->id, 'version' => 1, 'response' => null, 'time_ms' => 3000],
        ]))->assertCreated()->assertJsonPath('attempt.correct', 0)->assertJsonPath('attempt.total', 1);
    }

    /**
     * A phone whose clock runs fast (often: the wrong time zone with the right time on screen, so
     * its UTC clock is hours ahead) sends finish times in the future. They were refused, and the
     * app drops refused attempts, so all the student's answers were lost. Now the attempt keeps
     * its length and is moved back to end now: nothing is stored in the future.
     */
    public function test_an_attempt_from_a_phone_with_a_fast_clock_is_kept(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-30 09:00:00', 'UTC'));
        $question = Question::factory()->withOptions()->create();
        $fast = now()->addHours(3);

        $this->postJson('/api/v1/attempts', [
            ...$this->payload([['question_id' => $question->id, 'version' => 1, 'response' => 'A', 'time_ms' => 4000]]),
            'started_at' => $fast->copy()->subMinutes(7)->toIso8601String(),
            'finished_at' => $fast->toIso8601String(),
        ])->assertCreated();

        $attempt = Attempt::query()->sole();
        $this->assertTrue($attempt->finished_at->equalTo(now()), 'ends now, not in the future');
        $this->assertTrue($attempt->started_at->equalTo(now()->subMinutes(7)), 'the same length');
        Carbon::setTestNow();
    }

    public function test_attempt_validation(): void
    {
        $this->postJson('/api/v1/attempts', [
            'client_uuid' => 'x',
            'mode' => 'cheat',
            'started_at' => now()->toIso8601String(),
            'finished_at' => now()->addDay()->toIso8601String(),
            'answers' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['client_uuid', 'mode', 'answers'])
            // A finish time in the future is not an error (a phone with a fast clock; see the test above).
            ->assertJsonMissingValidationErrors(['finished_at']);

        $this->postJson('/api/v1/attempts', $this->payload([['question_id' => 1, 'version' => 0, 'time_ms' => -1]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['answers.0.version', 'answers.0.time_ms', 'answers.0.response']);

        // Finished before it started.
        $this->postJson('/api/v1/attempts', [...$this->payload([]), 'started_at' => now()->toIso8601String(), 'finished_at' => now()->subMinute()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors(['finished_at']);
        // A number instead of a date: a clear error, not a server crash (bug hunt).
        $this->postJson('/api/v1/attempts', [...$this->payload([]), 'started_at' => PHP_INT_MAX, 'finished_at' => now()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors(['started_at'])->assertJsonMissingValidationErrors(['finished_at']);
        $this->postJson('/api/v1/attempts', [...$this->payload([]), 'started_at' => now()->toIso8601String(), 'finished_at' => PHP_INT_MAX])
            ->assertUnprocessable()->assertJsonValidationErrors(['finished_at']);
    }

    public function test_every_mode_the_app_sends_is_accepted(): void
    {
        $q = Question::factory()->withOptions()->create();
        // Must match app/lib/domain/practice.dart (PracticeMode) and exam.dart (ExamKind).
        foreach (['onboarding', 'quick10', 'chapter', 'unit', 'mixed', 'timed', 'wrong_only', 'quick_revise', 'chapter_quiz', 'review', 'smart', 'exam_random', 'exam_weak', 'exam_mistakes'] as $mode) {
            $payload = [...$this->payload([['question_id' => $q->id, 'version' => 1, 'response' => 'B', 'time_ms' => 5000]]), 'mode' => $mode];
            $this->postJson('/api/v1/attempts', $payload)->assertCreated();
        }
    }

    public function test_attempts_of_two_students_with_the_same_uuid_are_separate(): void
    {
        $question = Question::factory()->withOptions()->create();
        $uuid = (string) Str::uuid();
        $payload = $this->payload([['question_id' => $question->id, 'version' => 1, 'response' => 'A', 'time_ms' => 3000]], $uuid);

        $this->postJson('/api/v1/attempts', $payload)->assertCreated();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/attempts', $payload)->assertCreated();

        $this->assertDatabaseCount('attempts', 2);
    }

    public function test_bookmarks_toggle(): void
    {
        $question = Question::factory()->create();
        $draft = Question::factory()->status(QuestionStatus::Draft)->create();

        $this->putJson("/api/v1/bookmarks/{$question->id}")->assertOk();
        $this->putJson("/api/v1/bookmarks/{$question->id}")->assertOk();
        $this->getJson('/api/v1/bookmarks')->assertJsonPath('question_ids', [$question->id]);

        $this->putJson("/api/v1/bookmarks/{$draft->id}")->assertNotFound();

        $this->deleteJson("/api/v1/bookmarks/{$question->id}")->assertOk();
        $this->getJson('/api/v1/bookmarks')->assertJsonPath('question_ids', []);
    }

    /**
     * The app's bookmark sync can run twice at once and send the same bookmark twice. Here the
     * other request saves it just after this one looked for it: that must not be a server error.
     */
    public function test_the_same_bookmark_saved_by_two_requests_at_once(): void
    {
        $question = Question::factory()->create();
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $question): void {
            if (! $done && preg_match('/^select \* from [`"]bookmarks[`"] where/i', $query->sql) === 1) {
                $done = true;
                DB::table('bookmarks')->insert(['user_id' => $this->student->id, 'question_id' => $question->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->putJson("/api/v1/bookmarks/{$question->id}")->assertOk();
        $this->assertSame(1, DB::table('bookmarks')->count());

        // Already saved before: the insert meets the existing one and keeps it.
        $this->putJson("/api/v1/bookmarks/{$question->id}")->assertOk();
        $this->getJson('/api/v1/bookmarks')->assertJsonPath('question_ids', [$question->id]);
    }
}
