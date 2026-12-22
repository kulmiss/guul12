<?php

namespace App\Nova\Resources;

use App\Models\AppSetting as AppSettingModel;
use App\Nova\Actions\StaffTool;
use App\Services\Settings;
use Illuminate\Validation\Rule;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Fields\Code;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Panel;

/**
 * App settings: prices (landing page only), free limits, exam date, AI cap, update prompts, maintenance.
 *
 * @extends \App\Nova\Resources\Resource<AppSettingModel>
 */
class AppSetting extends Resource
{
    /** @var class-string<AppSettingModel> */
    public static $model = AppSettingModel::class;

    /** Kept out of the search box at the top: too noisy to be useful there. */
    public static $globallySearchable = false;

    public static $title = 'key';

    /** @var array<int, string> */
    public static $search = ['key'];

    public static string $ability = 'manage-settings';

    /** @return array<int, Field|Panel> */
    public function fields(NovaRequest $request): array
    {
        $keys = array_keys(Settings::defaults());

        return [
            ID::make(),
            Select::make('Key')->options(array_combine($keys, $keys))->rules('required', Rule::in($keys))
                ->creationRules('unique:app_settings,key')
                ->updateRules('unique:app_settings,key,{{resourceId}}'),
            Code::make('Value')->json()->rules('required', 'json')
                ->help('JSON value, e.g. 250, "2027-06-29", null, true'),
        ];
    }

    /** @return array<int, Action> */
    public function actions(NovaRequest $request): array
    {
        return [new StaffTool('refresh'), new StaffTool('telegram'), new StaffTool('email'), new StaffTool('backup')];
    }
}
