<?php

namespace Tests\Nova;

use App\Enums\UserRole;
use App\Models\Subject;
use App\Models\TextbookReview;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\CurriculumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Content staff upload the solved PDF of a review exercise in Nova; students open it in the app.
 * Runs only where the licensed Nova package is installed (php artisan test --testsuite=Nova).
 */
class TextbookReviewNovaTest extends TestCase
{
    use RefreshDatabase;

    private TextbookReview $review;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TextbookReview::PDF_DISK);
        $this->seed(CurriculumSeeder::class);
        $maths = Subject::query()->where('code', 'mathematics')->firstOrFail();
        $unit = Unit::factory()->create(['subject_id' => $maths->id, 'grade' => 12, 'number' => 1]);
        $this->review = TextbookReview::query()->create([
            'unit_id' => $unit->id, 'book' => 'Mathematics Student Textbook, Grade 12', 'pages' => '57–60',
            'intro' => null, 'items' => [['ref' => '1', 'question' => 'Q', 'answer' => 'A']], 'question_count' => 1,
        ]);
    }

    /**
     * A real file, so the type is read from its content (a fake file takes it from the name).
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nova-pdf');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdf(string $name = 'unit1.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj << >> endobj\n%%EOF\n");
    }

    private function upload(User $staff, UploadedFile $file): TestResponse
    {
        return $this->actingAs($staff)->post("/nova-api/textbook-reviews/{$this->review->id}?editing=true&editMode=update", [
            '_method' => 'PUT', 'pdf_path' => $file,
        ], ['Accept' => 'application/json']);
    }

    public function test_a_content_checker_uploads_the_pdf_and_students_can_open_it(): void
    {
        $checker = User::factory()->staff(UserRole::ContentChecker)->create();
        $this->upload($checker, $this->pdf())->assertOk();

        $review = $this->review->fresh();
        $this->assertNotNull($review?->pdf_path);
        $this->assertStringStartsWith(TextbookReview::PDF_DIR.'/', $review->pdf_path);
        $this->assertSame(strlen("%PDF-1.4\n1 0 obj << >> endobj\n%%EOF\n"), $review->pdf_bytes);
        Storage::disk(TextbookReview::PDF_DISK)->assertExists($review->pdf_path);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/units/{$review->unit_id}/review")->assertJsonPath('pdf.bytes', $review->pdf_bytes);
        $this->get("/api/v1/units/{$review->unit_id}/review/pdf")->assertOk();
    }

    public function test_a_new_upload_replaces_the_old_file_and_delete_removes_it(): void
    {
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $this->upload($admin, $this->pdf('a.pdf'))->assertOk();
        $first = (string) $this->review->fresh()?->pdf_path;

        $this->upload($admin, $this->pdf('b.pdf'))->assertOk();
        $second = (string) $this->review->fresh()?->pdf_path;
        $this->assertNotSame($first, $second);
        Storage::disk(TextbookReview::PDF_DISK)->assertMissing($first);

        $this->actingAs($admin)->deleteJson("/nova-api/textbook-reviews/{$this->review->id}/field/pdf_path")->assertOk();
        $this->assertNull($this->review->fresh()?->pdf_path);
        $this->assertNull($this->review->fresh()?->pdf_bytes);
        Storage::disk(TextbookReview::PDF_DISK)->assertMissing($second);
    }

    public function test_only_pdf_files_are_accepted(): void
    {
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $this->upload($admin, $this->file('notes.txt', 'hello'))->assertUnprocessable();
        $this->upload($admin, $this->file('fake.pdf', 'not a pdf, only the name'))->assertUnprocessable();
        $this->upload($admin, $this->file('real.txt', "%PDF-1.4\n%%EOF\n"))->assertUnprocessable();
        $this->upload($admin, UploadedFile::fake()->create('huge.pdf', 20481, 'application/pdf'))->assertUnprocessable();
        $this->assertNull($this->review->fresh()?->pdf_path);
    }

    public function test_reviews_are_not_created_or_deleted_in_nova_and_other_roles_are_refused(): void
    {
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $this->actingAs($admin)->getJson('/nova-api/textbook-reviews')->assertOk()
            ->assertJsonPath('resources.0.authorizedToDelete', false);
        $this->actingAs($admin)->postJson('/nova-api/textbook-reviews', ['book' => 'x'])->assertForbidden();
        $this->actingAs($admin)->deleteJson("/nova-api/textbook-reviews?resources[]={$this->review->id}");
        $this->assertNotNull($this->review->fresh());

        $helper = User::factory()->staff(UserRole::PaymentsHelper)->create();
        $this->actingAs($helper)->getJson('/nova-api/textbook-reviews')->assertForbidden();
        $this->upload($helper, $this->pdf())->assertForbidden();
        $this->assertNull($this->review->fresh()?->pdf_path);
    }
}
