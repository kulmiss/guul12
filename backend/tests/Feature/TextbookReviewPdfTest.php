<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Models\TextbookReview;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\CurriculumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The solved PDF of a unit's review exercise (owner, 29 Nov): uploaded in Nova, opened in the app,
 * free for every signed-in student, never public.
 */
class TextbookReviewPdfTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n% a tiny test file\n%%EOF\n";

    private Unit $unit;

    private TextbookReview $review;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TextbookReview::PDF_DISK);
        $this->seed(CurriculumSeeder::class);
        $maths = Subject::query()->where('code', 'mathematics')->firstOrFail();
        $this->unit = Unit::factory()->create(['subject_id' => $maths->id, 'grade' => 12, 'number' => 1]);
        $this->review = TextbookReview::query()->create([
            'unit_id' => $this->unit->id, 'book' => 'Mathematics Student Textbook, Grade 12', 'pages' => '57–60',
            'intro' => null, 'items' => [['ref' => '1', 'question' => 'Q', 'answer' => 'A']], 'question_count' => 1,
        ]);
    }

    private function attach(string $path, string $bytes = self::PDF): void
    {
        Storage::disk(TextbookReview::PDF_DISK)->put($path, $bytes);
        $this->review->forceFill(['pdf_path' => $path, 'pdf_bytes' => strlen($bytes)])->save();
    }

    private function pdfUrl(): string
    {
        return "/api/v1/units/{$this->unit->id}/review/pdf";
    }

    public function test_without_a_pdf_the_app_gets_no_button_and_the_address_is_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->assertNull($this->getJson("/api/v1/units/{$this->unit->id}/review")->assertOk()->json('pdf'));
        $this->getJson($this->pdfUrl())->assertNotFound();
    }

    public function test_a_signed_in_student_gets_the_pdf_and_its_version(): void
    {
        $this->attach(TextbookReview::PDF_DIR.'/abc.pdf');
        Sanctum::actingAs(User::factory()->create());

        $pdf = $this->getJson("/api/v1/units/{$this->unit->id}/review")->assertOk()->json('pdf');
        $this->assertSame(strlen(self::PDF), $pdf['bytes']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $pdf['version']);

        $response = $this->get($this->pdfUrl().'?v='.$pdf['version'])->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    public function test_the_pdf_streams_in_parts(): void
    {
        $this->attach(TextbookReview::PDF_DIR.'/abc.pdf');
        Sanctum::actingAs(User::factory()->create());

        $response = $this->get($this->pdfUrl(), ['Range' => 'bytes=0-7'])->assertStatus(206);
        $this->assertSame('bytes', $response->headers->get('Accept-Ranges'));
        $this->assertSame('%PDF-1.4', $response->streamedContent());
    }

    public function test_the_pdf_is_never_public_and_follows_the_unit(): void
    {
        $this->attach(TextbookReview::PDF_DIR.'/abc.pdf');
        $this->getJson($this->pdfUrl())->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->unit->update(['is_active' => false]);
        $this->getJson($this->pdfUrl())->assertNotFound();

        $this->unit->update(['is_active' => true]);
        Storage::disk(TextbookReview::PDF_DISK)->delete(TextbookReview::PDF_DIR.'/abc.pdf');
        $this->getJson($this->pdfUrl())->assertNotFound();
        $this->getJson('/api/v1/units/999999/review/pdf')->assertNotFound();
    }

    public function test_a_new_pdf_replaces_the_old_file_and_changes_the_version(): void
    {
        $disk = Storage::disk(TextbookReview::PDF_DISK);
        $this->attach(TextbookReview::PDF_DIR.'/old.pdf');
        $old = $this->review->pdfVersion();

        $this->attach(TextbookReview::PDF_DIR.'/new.pdf', self::PDF.'more');
        $this->assertFalse($disk->exists(TextbookReview::PDF_DIR.'/old.pdf'), 'no forgotten files');
        $this->assertTrue($disk->exists(TextbookReview::PDF_DIR.'/new.pdf'));
        $this->assertNotSame($old, $this->review->pdfVersion(), 'the phone downloads the new one');

        $this->review->forceFill(['pdf_path' => null, 'pdf_bytes' => null])->save();
        $this->assertFalse($disk->exists(TextbookReview::PDF_DIR.'/new.pdf'), 'removing the PDF removes the file');
        $this->assertNull($this->review->pdfVersion());
    }

    public function test_deleting_the_review_deletes_its_pdf(): void
    {
        $this->attach(TextbookReview::PDF_DIR.'/abc.pdf');
        $this->review->delete();
        $this->assertFalse(Storage::disk(TextbookReview::PDF_DISK)->exists(TextbookReview::PDF_DIR.'/abc.pdf'));
    }
}
