<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\FeatureSwitch;
use App\Services\FeatureSwitches;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bug hunt 2: Nova 5 has no "afterSave" hook, so a setting or switch changed in Nova stayed in the
 * 5-minute cache. Now any save or delete of the row (Nova, set(), a seeder) clears the cache, after
 * the change is committed.
 */
class SettingsCacheClearTest extends TestCase
{
    use RefreshDatabase;

    private function freshSettings(): Settings
    {
        $this->app->forgetScopedInstances();

        return app(Settings::class);
    }

    private function freshSwitches(): FeatureSwitches
    {
        $this->app->forgetScopedInstances();

        return app(FeatureSwitches::class);
    }

    public function test_saving_a_setting_row_clears_the_cache(): void
    {
        $row = AppSetting::query()->create(['key' => 'exam_date', 'value' => '2027-06-01']);
        $this->assertSame('2027-06-01', $this->freshSettings()->get('exam_date')); // now cached

        $row->value = '2027-06-29';
        $row->save();
        $this->assertSame('2027-06-29', $this->freshSettings()->get('exam_date'));

        $row->delete();
        $this->assertNull($this->freshSettings()->get('exam_date'));
    }

    public function test_saving_a_switch_row_clears_the_cache(): void
    {
        $row = FeatureSwitch::query()->create(['key' => 'leaderboard', 'enabled' => true]);
        $this->assertTrue($this->freshSwitches()->enabled('leaderboard')); // now cached

        $row->enabled = false;
        $row->save();
        $this->assertFalse($this->freshSwitches()->enabled('leaderboard'));

        $row->delete();
        $this->assertTrue($this->freshSwitches()->enabled('leaderboard'), 'back to the default');
    }

    public function test_the_cache_is_cleared_again_after_the_commit(): void
    {
        $row = AppSetting::query()->create(['key' => 'exam_date', 'value' => '2027-06-01']);

        DB::transaction(function () use ($row): void {
            $row->value = '2027-06-29';
            $row->save();
            // Another request, before the commit, reads the old row and caches it.
            Cache::put('app_settings.all', ['exam_date' => '2027-06-01'], 300);
        });

        $this->assertSame('2027-06-29', $this->freshSettings()->get('exam_date'));
    }
}
