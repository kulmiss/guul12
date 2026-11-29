<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\CurriculumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Owner (29 Nov): every grade shows its exam subjects as placeholders, no content yet. The eight
 * exam-linked subjects are taught in Grades 9–12; Scholastic Aptitude only in the Grade 12 exam.
 */
class SubjectGradesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_gives_each_subject_its_grades(): void
    {
        $this->seed(CurriculumSeeder::class);

        $grades = Subject::query()->pluck('grades', 'code')->all();
        $this->assertSame([12], $grades['aptitude']);
        foreach (['english', 'mathematics', 'physics', 'chemistry', 'biology', 'geography', 'history', 'economics'] as $code) {
            $this->assertSame([9, 10, 11, 12], $grades[$code], $code);
        }
    }

    public function test_the_catalog_sends_the_grades_of_each_subject(): void
    {
        $this->seed(CurriculumSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $subjects = collect((array) $this->getJson('/api/v1/catalog')->assertOk()->json('subjects'))->keyBy('code');
        $this->assertSame([9, 10, 11, 12], $subjects['physics']['grades']);
        $this->assertSame([12], $subjects['aptitude']['grades']);
    }

    public function test_grades_are_kept_tidy_whatever_is_saved(): void
    {
        $subject = Subject::factory()->create(['grades' => ['12', 9, 9, '10']]);
        $this->assertSame([9, 10, 12], Subject::query()->findOrFail($subject->id)->grades);

        $subject->update(['grades' => [8, 13, 'x', 11]]);
        $this->assertSame([11], Subject::query()->findOrFail($subject->id)->grades, 'only grades the app knows');

        $subject->update(['grades' => null]);
        $this->assertNull(Subject::query()->findOrFail($subject->id)->grades, 'none set: the app uses the grades that have units');
    }

    public function test_a_subject_without_grades_sends_an_empty_list(): void
    {
        $subject = Subject::factory()->create(['grades' => null]);
        Unit::factory()->create(['subject_id' => $subject->id, 'grade' => 11]);
        Sanctum::actingAs(User::factory()->create());

        $row = collect((array) $this->getJson('/api/v1/catalog')->json('subjects'))->firstWhere('id', $subject->id);
        $this->assertSame([], $row['grades']);
    }

    public function test_the_migration_fills_the_grades_of_existing_subjects(): void
    {
        // Subjects created before the column existed (the owner's database).
        $this->seed(CurriculumSeeder::class);
        DB::table('subjects')->update(['grades' => null]);
        Subject::factory()->create(['code' => 'art', 'grades' => null]);

        $migration = require database_path('migrations/2026_11_29_120000_add_grades_to_subjects.php');
        $migration->fillKnownSubjects();

        $grades = Subject::query()->pluck('grades', 'code')->all();
        $this->assertSame([12], $grades['aptitude']);
        $this->assertSame([9, 10, 11, 12], $grades['physics']);
        $this->assertNull($grades['art'], 'a subject staff added stays as it was');
    }
}
