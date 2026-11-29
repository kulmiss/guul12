<?php

namespace Tests\Nova;

use App\Enums\UserRole;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Content staff choose the grades a subject is taught in (placeholders in the app until units exist).
 * Runs only where the licensed Nova package is installed (php artisan test --testsuite=Nova).
 */
class SubjectGradesNovaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Nova's form sends a multi-select as a JSON string.
     *
     * @param  list<int|string>|null  $grades
     * @return array<string, mixed>
     */
    private function form(Subject $subject, ?array $grades): array
    {
        return [
            'name' => $subject->name, 'code' => $subject->code, 'stream' => null, 'grades' => $grades === null ? null : json_encode($grades),
            'is_exam_subject' => true, 'icon' => null, 'sort' => 0, 'is_active' => true,
        ];
    }

    public function test_content_staff_set_the_grades_of_a_subject(): void
    {
        $subject = Subject::factory()->create(['grades' => null]);
        $checker = User::factory()->staff(UserRole::ContentChecker)->create();

        $this->actingAs($checker)->putJson("/nova-api/subjects/{$subject->id}", $this->form($subject, ['12', '9']))->assertOk();
        $this->assertSame([9, 12], $subject->fresh()?->grades);

        $this->actingAs($checker)->getJson("/nova-api/subjects/{$subject->id}")->assertOk();

        $this->actingAs($checker)->putJson("/nova-api/subjects/{$subject->id}", [...$this->form($subject, null), 'grades' => 'not json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['grades']);
        $this->assertSame([9, 12], $subject->fresh()?->grades);

        $this->actingAs($checker)->putJson("/nova-api/subjects/{$subject->id}", $this->form($subject, null))->assertOk();
        $this->assertNull($subject->fresh()?->grades);
    }

    public function test_other_roles_cannot_change_subjects(): void
    {
        $subject = Subject::factory()->create(['grades' => [12]]);
        $helper = User::factory()->staff(UserRole::PaymentsHelper)->create();
        $this->actingAs($helper)->putJson("/nova-api/subjects/{$subject->id}", $this->form($subject, [9]))->assertForbidden();
        $this->assertSame([12], $subject->fresh()?->grades);
    }
}
