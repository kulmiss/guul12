<?php

namespace App\Models;

use App\Models\Concerns\RecordsContentChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The solved review exercise of one textbook unit.
 *
 * @property int $id
 * @property int $unit_id
 * @property string $book
 * @property string|null $pages
 * @property string|null $intro
 * @property list<array<string, mixed>> $items
 * @property int $question_count
 * @property string|null $pdf_path the solved PDF on the private disk (uploaded in Nova)
 * @property int|null $pdf_bytes
 * @property-read Unit $unit
 */
class TextbookReview extends Model
{
    use RecordsContentChanges;

    /** Private storage: the PDF is only sent to signed-in students through the API. */
    public const PDF_DISK = 'local';

    public const PDF_DIR = 'textbook-pdfs';

    protected $fillable = ['unit_id', 'book', 'pages', 'intro', 'items', 'question_count'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'question_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // A replaced or removed PDF leaves no forgotten file behind.
        // Only after the database change is saved for good: a change that is rolled back keeps its file.
        static::updated(function (TextbookReview $review): void {
            $old = $review->getOriginal('pdf_path');
            if ($review->wasChanged('pdf_path') && is_string($old) && $old !== '') {
                DB::afterCommit(fn () => self::deleteUnusedPdf($old));
            }
        });
        static::deleted(function (TextbookReview $review): void {
            $path = $review->pdf_path;
            if ($path !== null && $path !== '') {
                DB::afterCommit(fn () => self::deleteUnusedPdf($path));
            }
        });
    }

    /** Two units never share a file, but a file still named by another row is never removed. */
    private static function deleteUnusedPdf(string $path): void
    {
        if (! self::query()->where('pdf_path', $path)->exists()) {
            Storage::disk(self::PDF_DISK)->delete($path);
        }
    }

    /**
     * Changes with every new upload, so the phone downloads the new PDF (null: no PDF).
     */
    public function pdfVersion(): ?string
    {
        return $this->pdf_path === null || $this->pdf_path === '' ? null : substr(sha1($this->pdf_path), 0, 12);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function contentEntity(): string
    {
        return 'textbook_review';
    }

    public function contentChapterId(): ?int
    {
        return null;
    }
}
