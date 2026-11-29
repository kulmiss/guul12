<?php

namespace App\Models;

use App\Models\Concerns\RecordsContentChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        static::updated(function (TextbookReview $review): void {
            $old = $review->getOriginal('pdf_path');
            if ($review->wasChanged('pdf_path') && is_string($old) && $old !== '') {
                Storage::disk(self::PDF_DISK)->delete($old);
            }
        });
        static::deleted(function (TextbookReview $review): void {
            if ($review->pdf_path !== null && $review->pdf_path !== '') {
                Storage::disk(self::PDF_DISK)->delete($review->pdf_path);
            }
        });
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
