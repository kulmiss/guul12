<?php

namespace Tests\Feature;

use App\Content\ContentInvalid;
use App\Content\ImportReport;
use App\Content\TextbookReviewImporter;
use App\Models\Subject;
use App\Models\TextbookReview;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\CurriculumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Owner (29 Nov): "seed the pdfs". A review-u<N>.pdf next to review-u<N>.yaml is imported with it
 * (no Nova upload needed). Nova uploads still work and are kept when no file is in the folder.
 */
class TextbookReviewPdfImportTest extends TestCase
{
    use RefreshDatabase;

    private const YAML = <<<'YAML'
source:
  book: Mathematics Student Textbook, Grade 12
  unit: 1
  pages: 57–60
items:
  - ref: "1"
    question: 'List the first five terms where $a_n = 2n$.'
    answer: '$2, 4, 6, 8, 10$'
YAML;

    private const PDF = "%PDF-1.4\n% unit one\n%%EOF\n";

    private string $folder;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TextbookReview::PDF_DISK);
        $this->seed(CurriculumSeeder::class);
        $maths = Subject::query()->where('code', 'mathematics')->firstOrFail();
        $this->unit = Unit::factory()->create(['subject_id' => $maths->id, 'grade' => 12, 'number' => 1]);
        $this->folder = storage_path('framework/testing/textbook-pdf-'.Str::random(8));
        $this->file('grade12/mathematics/review-u1.yaml', self::YAML);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function file(string $relative, string $content): void
    {
        File::ensureDirectoryExists(dirname($this->folder.'/'.$relative));
        File::put($this->folder.'/'.$relative, $content);
    }

    private function import(): ImportReport
    {
        $importer = TextbookReviewImporter::forKnownSubjects();

        return $importer->import($importer->load($this->folder));
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        try {
            $this->import();
        } catch (ContentInvalid $e) {
            return $e->errors;
        }
        $this->fail('The folder was accepted.');
    }

    public function test_a_pdf_next_to_the_review_is_imported_and_reaches_the_app(): void
    {
        $this->file('grade12/mathematics/review-u1.pdf', self::PDF);
        $this->assertSame(1, $this->import()->get('pdfs_added'));

        $review = TextbookReview::query()->sole();
        $this->assertSame(strlen(self::PDF), $review->pdf_bytes);
        Storage::disk(TextbookReview::PDF_DISK)->assertExists((string) $review->pdf_path);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/units/{$this->unit->id}/review")->assertJsonPath('pdf.bytes', strlen(self::PDF));
        $this->assertSame(self::PDF, $this->get("/api/v1/units/{$this->unit->id}/review/pdf")->assertOk()->streamedContent());
    }

    public function test_importing_again_changes_nothing_and_a_changed_pdf_replaces_the_old_one(): void
    {
        $this->file('grade12/mathematics/review-u1.pdf', self::PDF);
        $this->import();
        $first = TextbookReview::query()->sole();

        $again = $this->import();
        $this->assertSame(1, $again->get('pdfs_unchanged'));
        $this->assertSame(0, $again->get('pdfs_updated'));
        $this->assertSame($first->pdf_path, TextbookReview::query()->sole()->pdf_path, 'same version: phones keep their copy');

        $this->file('grade12/mathematics/review-u1.pdf', self::PDF.'% fixed a typo'."\n");
        $this->assertSame(1, $this->import()->get('pdfs_updated'));
        $second = TextbookReview::query()->sole();
        $this->assertNotSame($first->pdfVersion(), $second->pdfVersion());
        Storage::disk(TextbookReview::PDF_DISK)->assertMissing((string) $first->pdf_path);
        Storage::disk(TextbookReview::PDF_DISK)->assertExists((string) $second->pdf_path);
    }

    public function test_without_a_pdf_in_the_folder_an_uploaded_pdf_is_kept(): void
    {
        $this->import();
        Storage::disk(TextbookReview::PDF_DISK)->put('textbook-pdfs/from-nova.pdf', self::PDF);
        TextbookReview::query()->sole()->forceFill(['pdf_path' => 'textbook-pdfs/from-nova.pdf', 'pdf_bytes' => 10])->save();

        $this->assertSame(0, $this->import()->get('pdfs_added'));
        $this->assertSame('textbook-pdfs/from-nova.pdf', TextbookReview::query()->sole()->pdf_path);
    }

    public function test_bad_pdfs_stop_the_whole_import(): void
    {
        $this->file('grade12/mathematics/review-u1.pdf', 'not a pdf');
        $this->file('grade12/mathematics/review-u2.pdf', self::PDF);
        $this->file('grade12/mathematics/review-u3.pdf', '');

        $this->assertSame([
            'grade12/mathematics/review-u1.pdf: not a PDF file',
            'grade12/mathematics/review-u3.pdf: not a PDF file',
            'grade12/mathematics/review-u2.pdf: there is no review-u2.yaml for this PDF',
        ], $this->errors());
        $this->assertSame(0, TextbookReview::query()->count());
        $this->assertSame([], Storage::disk(TextbookReview::PDF_DISK)->allFiles());
    }

    public function test_folders_inside_a_subject_are_ignored_but_other_files_are_not(): void
    {
        $this->file('grade12/mathematics/old/anything.pdf', self::PDF);
        $this->assertSame(1, $this->import()->get('reviews_created'));

        $this->file('grade12/mathematics/Unit1-Solved.pdf', self::PDF);
        $this->assertSame(
            ['grade12/mathematics/Unit1-Solved.pdf: unexpected file (use grade<N>/<subject>/review-u<unit>.yaml, and review-u<unit>.pdf for its solved PDF)'],
            $this->errors(),
        );
    }

    public function test_a_change_that_is_rolled_back_keeps_its_file(): void
    {
        $this->file('grade12/mathematics/review-u1.pdf', self::PDF);
        $this->import();
        $path = (string) TextbookReview::query()->sole()->pdf_path;

        try {
            DB::transaction(function (): void {
                TextbookReview::query()->sole()->forceFill(['pdf_path' => null, 'pdf_bytes' => null])->save();
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($path, TextbookReview::query()->sole()->pdf_path);
        Storage::disk(TextbookReview::PDF_DISK)->assertExists($path);
    }
}
