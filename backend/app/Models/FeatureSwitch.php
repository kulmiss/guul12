<?php

namespace App\Models;

use App\Services\FeatureSwitches;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $key
 * @property bool $enabled
 * @property string|null $description
 */
class FeatureSwitch extends Model
{
    protected $fillable = ['key', 'enabled', 'description'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    /**
     * Any save or delete (Nova, FeatureSwitches::set(), a seeder) clears the cache: at once, and again after the
     * commit, so a request that read the old row meanwhile cannot keep it cached for 5 minutes.
     */
    protected static function booted(): void
    {
        $clear = static function (): void {
            app(FeatureSwitches::class)->flush();
            DB::afterCommit(static fn () => app(FeatureSwitches::class)->flush());
        };
        static::saved($clear);
        static::deleted($clear);
    }
}
