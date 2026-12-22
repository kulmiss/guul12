<?php

namespace Tests\Feature;

use App\Enums\Access;
use App\Enums\PremiumPlan;
use App\Enums\UserRole;
use App\Models\Chapter;
use App\Models\Mock;
use App\Models\Question;
use App\Models\Subject;
use App\Models\TextbookReview;
use App\Models\Unit;
use App\Models\User;
use App\Services\PremiumService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bug hunt 2: hiding a subject or a unit must hide everything inside it. Before, a hidden subject
 * still had its units, chapters and mocks in the API (the mocks even showed in the mock list), and a
 * unit removed by the importer left its chapters downloadable.
 */
class HiddenContentTest extends TestCase
{
    use RefreshDatabase;

    private Chapter $chapter;

    private Mock $mock;

    protected function setUp(): void
    {
        parent::setUp();
        $student = User::factory()->create(['grade' => 12, 'stream' => 'natural']);
        $helper = User::factory()->staff(UserRole::PaymentsHelper)->create();
        app(PremiumService::class)->grant($student, PremiumPlan::Term, $helper, 'TX-H');
        Sanctum::actingAs($student);

        $this->chapter = Chapter::factory()->create();
        $question = Question::factory()->withOptions()->create(['chapter_id' => $this->chapter->id]);
        TextbookReview::query()->create([
            'unit_id' => $this->chapter->unit_id, 'book' => 'Book', 'pages' => '1–2', 'intro' => null,
            'items' => [['ref' => '1', 'question' => 'Q', 'answer' => 'A']], 'question_count' => 1,
        ]);
        $this->mock = Mock::query()->create([
            'uid' => 'g12-mock-x-1', 'subject_id' => $this->chapter->unit->subject_id, 'grade' => 12, 'number' => 1,
            'title' => 'Mock 1', 'minutes' => 60, 'access' => Access::Free, 'is_active' => true,
        ]);
        $this->mock->questions()->attach($question->id, ['sort' => 1]);
    }

    private function assertAllOpen(): void
    {
        $catalog = $this->getJson('/api/v1/catalog')->assertOk();
        $this->assertContains($this->chapter->id, array_column($catalog->json('chapters'), 'id'));
        $this->assertContains($this->chapter->unit_id, array_column($catalog->json('units'), 'id'));
        $this->getJson("/api/v1/chapters/{$this->chapter->id}")->assertOk();
        $this->getJson("/api/v1/units/{$this->chapter->unit_id}/review")->assertOk();
        $this->assertSame([$this->mock->id], array_column($this->getJson('/api/v1/mocks')->assertOk()->json('mocks'), 'id'));
        $this->getJson("/api/v1/mocks/{$this->mock->id}")->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/sync/pack?subject_id='.$this->chapter->unit->subject_id.'&grade=12')->assertOk()->json('chapters'));
    }

    private function assertAllHidden(bool $subjectHidden): void
    {
        $catalog = $this->getJson('/api/v1/catalog')->assertOk();
        $this->assertNotContains($this->chapter->id, array_column($catalog->json('chapters'), 'id'), 'catalog chapter');
        $this->assertNotContains($this->chapter->unit_id, array_column($catalog->json('units'), 'id'), 'catalog unit');
        $this->getJson("/api/v1/chapters/{$this->chapter->id}")->assertNotFound();
        $this->getJson("/api/v1/units/{$this->chapter->unit_id}/review")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/sync/pack?subject_id='.$this->chapter->unit->subject_id.'&grade=12')->assertOk()->json('chapters'));
        if ($subjectHidden) {
            $this->assertSame([], $this->getJson('/api/v1/mocks')->assertOk()->json('mocks'), 'mock list');
            $this->getJson("/api/v1/mocks/{$this->mock->id}")->assertNotFound();
            $this->postJson('/api/v1/exams/random', ['subject_id' => $this->chapter->unit->subject_id])
                ->assertNotFound()->assertJsonPath('code', 'no_questions');
        }
    }

    public function test_a_hidden_subject_hides_its_units_chapters_reviews_and_mocks(): void
    {
        $this->assertAllOpen();
        Subject::query()->whereKey($this->chapter->unit->subject_id)->update(['is_active' => false]);
        $this->assertAllHidden(subjectHidden: true);
    }

    public function test_a_hidden_unit_hides_its_chapters_even_when_they_are_still_on(): void
    {
        $this->assertAllOpen();
        Unit::query()->whereKey($this->chapter->unit_id)->update(['is_active' => false]);
        $this->assertTrue($this->chapter->refresh()->is_active);
        $this->assertAllHidden(subjectHidden: false);
    }
}
