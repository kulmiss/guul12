<?php

namespace App\Models;

use App\Services\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Admin-editable setting (exam date, free limits, prices for the landing page, …).
 * Read through App\Services\Settings, which supplies defaults.
 *
 * @property int $id
 * @property string $key
 * @property mixed $value
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /**
     * Any save or delete (Nova, Settings::set(), a seeder) clears the cache: at once, and again after the
     * commit, so a request that read the old row meanwhile cannot keep it cached for 5 minutes.
     */
    protected static function booted(): void
    {
        $clear = static function (): void {
            app(Settings::class)->flush();
            DB::afterCommit(static fn () => app(Settings::class)->flush());
        };
        static::saved($clear);
        static::deleted($clear);
    }
}
