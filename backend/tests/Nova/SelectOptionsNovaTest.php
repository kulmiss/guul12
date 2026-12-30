<?php

namespace Tests\Nova;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Nova\Actions\Action;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Nova;
use Laravel\Nova\Panel;
use Laravel\Nova\Resource;
use Tests\TestCase;

/**
 * Bug hunt 3: Nova does not check a Select value against its options, and a text box with no
 * length limit lets MySQL refuse a long value. A crafted request could save any text (a server
 * error for enum fields such as the role, type, status or plan; wrong data for a unit's grade or
 * a setting key) or cause a server error. Every Select and every editable text box of every
 * resource and action must refuse such values.
 */
class SelectOptionsNovaTest extends TestCase
{
    use RefreshDatabase;
    use ResetsNovaPageData;

    /**
     * @template T of Field
     *
     * @param  iterable<mixed>  $fields
     * @param  class-string<T>  $type
     * @return list<T>
     */
    private static function only(iterable $fields, string $type): array
    {
        $out = [];
        foreach ($fields as $field) {
            if ($field instanceof Panel) {
                array_push($out, ...self::only($field->data, $type));
            } elseif ($field instanceof $type) {
                $out[] = $field;
            }
        }

        return $out;
    }

    private function signIn(): NovaRequest
    {
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $this->actingAs($admin)->getJson('/nova-api/students')->assertOk(); // Nova lists its resources when it serves
        $request = NovaRequest::create('/nova-api/x', 'POST');
        $request->setUserResolver(fn () => $admin);
        app()->instance('request', $request);

        return $request;
    }

    /**
     * The subject icon holds 48 characters, sources 191, picture paths 255.
     */
    public function test_every_editable_text_box_has_a_length_limit(): void
    {
        $request = $this->signIn();
        $open = [];
        $checked = 0;
        foreach (Nova::$resources as $class) {
            /** @var class-string<resource> $class */
            $resource = new $class($class::newModel());
            if (! $class::authorizedToCreate($request) && ! $resource->authorizedToUpdate($request)) {
                continue;
            }
            foreach (self::only($resource->fields($request), Text::class) as $text) {
                if ($text->isReadonly($request) || $text->isComputed() || (! $text->showOnCreation && ! $text->showOnUpdate)) {
                    continue;
                }
                $attribute = $text->attribute;
                $rules = array_merge($text->getCreationRules($request)[$attribute] ?? [], $text->getUpdateRules($request)[$attribute] ?? []);
                if (Validator::make([$attribute => str_repeat('x', 300)], [$attribute => $rules])->passes()) {
                    $open[] = class_basename($class).' '.$text->name;
                }
                $checked++;
            }
        }

        $this->assertSame([], $open, 'these take any length');
        $this->assertGreaterThanOrEqual(10, $checked);
    }

    public function test_every_select_refuses_a_value_that_is_not_an_option(): void
    {
        $request = $this->signIn();
        $checked = [];
        $open = [];
        foreach (Nova::$resources as $class) {
            /** @var class-string<resource> $class */
            $resource = new $class($class::newModel());
            $groups = ['fields' => $resource->fields($request)];
            foreach ($resource->actions($request) as $action) {
                if ($action instanceof Action) {
                    $groups[$action->uriKey()] = $action->fields($request);
                }
            }
            foreach ($groups as $where => $fields) {
                foreach (self::only($fields, Select::class) as $select) {
                    $attribute = $select->attribute;
                    $name = class_basename($class).' '.$where.' '.$select->name;
                    $rules = array_merge(
                        $select->getCreationRules($request)[$attribute] ?? [],
                        $select->getUpdateRules($request)[$attribute] ?? [],
                    );
                    if (Validator::make([$attribute => 'not-an-option'], [$attribute => $rules])->passes()) {
                        $open[] = $name;
                    }
                    $checked[] = $name;
                }
            }
        }

        $this->assertSame([], $open, 'these take any value');
        $this->assertGreaterThanOrEqual(15, count($checked), implode(', ', $checked));
    }
}
