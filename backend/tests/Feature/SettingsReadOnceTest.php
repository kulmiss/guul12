<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\FeatureSwitch;
use App\Models\User;
use App\Services\Branding\Branding;
use App\Services\FeatureSwitches;
use App\Services\Settings;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Speed (bug hunt 2): settings and feature switches were read from the cache once per value, so one
 * request did up to ~20 cache reads (each one a database query with the database cache store on the
 * live server). They are now read once per request and remembered, and a change is seen at once.
 */
class SettingsReadOnceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, int>
     */
    private function cacheReads(callable $do): array
    {
        $reads = [];
        // A real request starts with fresh services (a new PHP process, or Laravel resetting them).
        $this->app->forgetScopedInstances();
        Event::listen([CacheHit::class, CacheMissed::class], function (CacheHit|CacheMissed $e) use (&$reads): void {
            $reads[$e->key] = ($reads[$e->key] ?? 0) + 1;
        });
        $do();

        return $reads;
    }

    public function test_one_request_reads_settings_and_switches_once(): void
    {
        Sanctum::actingAs(User::factory()->create()->refresh());
        $this->getJson('/api/v1/config')->assertOk(); // warm the cache

        $reads = $this->cacheReads(fn () => $this->getJson('/api/v1/config')->assertOk());
        $this->assertSame(1, $reads['app_settings.all'] ?? 0, 'settings');
        $this->assertSame(1, $reads['branding.current.v2'] ?? 0, 'branding');
        $this->assertLessThanOrEqual(1, $reads['feature_switches.all'] ?? 0, 'switches');

        $reads = $this->cacheReads(fn () => $this->getJson('/api/v1/me')->assertOk());
        $this->assertLessThanOrEqual(1, $reads['app_settings.all'] ?? 0, 'settings on /me');
    }

    public function test_a_change_is_seen_at_once_in_the_same_request(): void
    {
        $settings = app(Settings::class);
        $this->assertSame(app(Settings::class), $settings, 'one per request');
        $before = $settings->int('referral_premium_days');

        $settings->set('referral_premium_days', $before + 3);
        $this->assertSame($before + 3, app(Settings::class)->int('referral_premium_days'));

        AppSetting::query()->where('key', 'referral_premium_days')->update(['value' => json_encode($before + 5)]); // raw query: no model cast, so JSON by hand
        app(Settings::class)->flush();
        $this->assertSame($before + 5, app(Settings::class)->int('referral_premium_days'), 'flush after a direct change');

        $switches = app(FeatureSwitches::class);
        $switches->set('leaderboard', false);
        $this->assertFalse(app(FeatureSwitches::class)->enabled('leaderboard'));
        $switches->set('leaderboard', true);
        $this->assertTrue(app(FeatureSwitches::class)->enabled('leaderboard'));
    }

    public function test_each_new_request_reads_fresh_values(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('features.leaderboard', true);

        // Another process (Nova, a second PHP worker) changes the switch and clears the shared cache.
        FeatureSwitch::query()->updateOrCreate(['key' => 'leaderboard'], ['enabled' => false]);
        Cache::forget('feature_switches.all');
        $this->app->forgetScopedInstances(); // what Laravel does between requests and queue jobs

        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('features.leaderboard', false);
    }

    public function test_config_does_not_ask_the_database_for_the_branding_version_each_time(): void
    {
        Sanctum::actingAs(User::factory()->create()->refresh());
        $first = $this->getJson('/api/v1/config')->assertOk()->json('branding.version');

        $this->app->forgetScopedInstances();
        DB::enableQueryLog();
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('branding.version', $first);
        $branding = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'branding_versions'));
        $this->assertSame([], array_values($branding), 'served from the cache');
    }

    public function test_a_new_branding_version_is_sent_at_once(): void
    {
        Sanctum::actingAs(User::factory()->create()->refresh());
        $before = $this->getJson('/api/v1/config')->assertOk()->json('branding.version');

        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $saved = app(Branding::class)->save(Branding::sunrise(), $admin);
        $this->assertNotSame($before, $saved->id);

        $this->app->forgetScopedInstances();
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('branding.version', $saved->id);
    }

    public function test_the_branding_cache_is_cleared_only_after_the_save_is_committed(): void
    {
        $branding = app(Branding::class);
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $first = $branding->save(Branding::sunrise(), $admin);
        $this->assertSame($first->id, $branding->currentVersionId());

        DB::beginTransaction();
        $second = $branding->save(Branding::sunrise(), $admin);
        // Not committed yet: a request now must not be told to forget, or it could cache the old version for good.
        $this->assertSame($first->id, $branding->currentVersionId());
        DB::commit();

        $this->assertSame($second->id, $branding->currentVersionId(), 'cleared after the commit');
    }

    public function test_a_rolled_back_save_keeps_the_branding(): void
    {
        $branding = app(Branding::class);
        $admin = User::factory()->staff(UserRole::SuperAdmin)->create();
        $first = $branding->save(Branding::sunrise(), $admin);

        try {
            DB::transaction(function () use ($branding, $admin): void {
                $branding->save(Branding::sunrise(), $admin);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($first->id, $branding->currentVersionId());
    }
}
