<?php

namespace App\Nova\Resources;

use App\Models\TextbookReview as TextbookReviewModel;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\File;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Panel;

/**
 * Solved textbook review exercises. The questions come only from `php artisan content:import-textbook`
 * (DECISIONS #44); here staff upload the solved PDF that students open in the app (DECISIONS #84).
 *
 * @extends \App\Nova\Resources\Resource<TextbookReviewModel>
 */
class TextbookReview extends Resource
{
    /** @var class-string<TextbookReviewModel> */
    public static $model = TextbookReviewModel::class;

    public static $globallySearchable = false;

    public static $title = 'book';

    public static string $ability = 'manage-content';

    /** @var list<string> */
    public static $with = ['unit'];

    public static function label(): string
    {
        return 'Textbook reviews';
    }

    public static function singularLabel(): string
    {
        return 'Textbook review';
    }

    /** Rows come from the import only. */
    public static function authorizedToCreate(Request $request): bool
    {
        return false;
    }

    /** Removing a review is done in its file and the import, so both stay the same. */
    public function authorizedToDelete(Request $request): bool
    {
        return false;
    }

    /** @return array<int, Field|Panel> */
    public function fields(NovaRequest $request): array
    {
        return [
            ID::make(),
            BelongsTo::make('Unit', 'unit', Unit::class)->readonly(),
            Text::make('Book')->readonly(),
            Text::make('Pages')->readonly(),
            Number::make('Questions', 'question_count')->readonly(),
            File::make('Solved PDF', 'pdf_path')
                ->disk(TextbookReviewModel::PDF_DISK)
                ->path(TextbookReviewModel::PDF_DIR)
                ->acceptedTypes('.pdf,application/pdf')
                ->rules('nullable', 'file', 'mimetypes:application/pdf', 'extensions:pdf', 'max:20480')
                ->storeSize('pdf_bytes')
                ->deletable()
                ->help('Students open this in the app (free, online only). One PDF for this unit, at most 20 MB.'),
            Number::make('PDF size (KB)', fn (TextbookReviewModel $r): ?int => $r->pdf_bytes === null ? null : intdiv($r->pdf_bytes + 1023, 1024))
                ->onlyOnIndex(),
        ];
    }
}
