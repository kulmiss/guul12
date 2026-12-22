<?php

namespace App\Nova\Resources;

use App\Models\Subject as SubjectModel;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\HasMany;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\MultiSelect;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Panel;

/**
 * @extends \App\Nova\Resources\Resource<SubjectModel>
 */
class Subject extends Resource
{
    /** @var class-string<SubjectModel> */
    public static $model = SubjectModel::class;

    public static $title = 'name';

    public function subtitle(): ?string
    {
        $row = $this->resource;
        if ($row === null) {
            return null;
        }

        return $row->code.' · '.($row->stream === null ? 'All streams' : self::words($row->stream));
    }

    /** @var array<int, string> */
    public static $search = ['name', 'code'];

    public static string $ability = 'manage-content';

    public static function indexQuery(NovaRequest $request, Builder $query): Builder
    {
        return $query->withCount('units');
    }

    /** @return array<int, Field|Panel> */
    public function fields(NovaRequest $request): array
    {
        return [
            ID::make()->sortable(),
            Text::make('Name')->rules('required', 'max:96')->sortable(),
            Text::make('Code')->rules('required', 'max:48', 'regex:/^[a-z0-9_]+$/')
                ->creationRules('unique:subjects,code')
                ->updateRules('unique:subjects,code,{{resourceId}}'),
            Select::make('Stream')->options([
                SubjectModel::STREAM_NATURAL => 'Natural',
                SubjectModel::STREAM_SOCIAL => 'Social',
            ])->nullable()->rules('nullable', Rule::in([SubjectModel::STREAM_NATURAL, SubjectModel::STREAM_SOCIAL]))->displayUsingLabels()->help('Empty = both streams'),
            MultiSelect::make('Grades')->options([9 => 'Grade 9', 10 => 'Grade 10', 11 => 'Grade 11', 12 => 'Grade 12'])
                ->rules('nullable', 'json')->nullable()
                ->help('Grades the subject is taught in. A grade without units shows as "coming soon" in the app. Empty = only the grades that have units.'),
            Boolean::make('Exam subject', 'is_exam_subject'),
            Text::make('Icon')->nullable()->rules('nullable', 'max:48')->hideFromIndex(),
            Number::make('Sort')->rules('required', 'integer', 'min:0'),
            Number::make('Units', 'units_count')->resolveUsing(fn (mixed $count): int => (int) $count)->onlyOnIndex()->sortable(),
            Boolean::make('Active', 'is_active'),
            HasMany::make('Units', 'units', Unit::class),
        ];
    }
}
