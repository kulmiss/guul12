<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Admin-editable settings with safe defaults. Values live in app_settings and are edited in Nova.
 */
class Settings
{
    private const CACHE_KEY = 'app_settings.all';

    /** @var array<string, mixed>|null the stored values, remembered for this request */
    private ?array $stored = null;

    /**
     * Every known setting and its default. Unknown keys are refused, so a typo cannot hide a setting.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            // Landing page only. NEVER sent to the app (Google Play payments policy).
            'premium_price_term_birr' => 250,
            'premium_price_year_birr' => 600,
            'premium_term_days' => 120,
            'premium_year_days' => 365,

            // Landing page only (never sent to the app): how to pay and where to download.
            // null = not set yet; the page then says "coming soon" instead of a wrong number.
            'contact_whatsapp' => null,
            // Telegram user or channel name (or a t.me link) for the app's Premium page.
            'contact_telegram' => null,
            'contact_email' => null,
            'play_store_url' => null,

            // Exam date (Gregorian, Y-m-d). null = not announced yet.
            'exam_date' => null,

            // Free limits.
            // Fixed mocks are free or Premium per mock (content/<grade>/mocks/*.yaml, DECISIONS #16).
            'free_random_exams_per_day' => 1,
            // Extra random exams a free student can unlock per day by watching a rewarded video.
            'rewarded_random_exams_per_day' => 2,
            'premium_explain_more_per_day' => 20,

            // AI spending.
            'ai_monthly_cap_usd' => 20,

            // App updates.
            'min_supported_build' => 1,
            'recommended_build' => 1,

            // Maintenance message shown in the app; null = none.
            'maintenance_message' => null,

            // Score scale per exam paper (EAES has not confirmed the Aptitude scale).
            'paper_max_score' => 100,

            // Anti-cheat: answers faster than this are flagged.
            'min_answer_ms' => 800,
            'max_answer_ms' => 600000,

            // Quality gate. A Beta question becomes Published after this many answers with no
            // open report; if fewer than this share (percent) answer it right, it goes to review.
            'beta_min_answers' => 30,
            'quality_min_correct_percent' => 15,
            // Open reports on the same question version that send it to review.
            'report_threshold' => 3,

            // "Better than X% of students" on a mock result, once this many students took it (DECISIONS #19).
            'percentile_min_students' => 30,

            // Referral (owner, QUESTIONS #40): a friend counts after answering this many different
            // questions for real (not too fast) within the days below. Every time this many friends
            // have counted, the inviter gets this many Premium days (0 = no Premium reward), at most
            // this many rewards a month. A code can be entered up to this many days after first
            // opening the app.
            'referral_min_answers' => 20,
            'referral_qualify_days' => 14,
            'referral_friends_per_reward' => 3,
            'referral_premium_days' => 7,
            'referral_max_per_month' => 2,
            'referral_enter_days' => 7,

            // Start of the current school term (YYYY-MM-DD) for the "This term" range on the Nova
            // dashboard. Empty = the most recent 11 September or 1 February.
            'term_starts_on' => null,
        ];
    }

    /**
     * Keys the app may receive in /api/v1/config.
     *
     * @return list<string>
     */
    public static function publicKeys(): array
    {
        return [
            'exam_date',
            'free_random_exams_per_day',
            'rewarded_random_exams_per_day',
            'premium_explain_more_per_day',
            'min_supported_build',
            'recommended_build',
            'maintenance_message',
            'paper_max_score',
        ];
    }

    public function get(string $key): mixed
    {
        $defaults = self::defaults();

        if (! array_key_exists($key, $defaults)) {
            throw new \InvalidArgumentException("Unknown setting [{$key}].");
        }

        $stored = $this->stored();

        return array_key_exists($key, $stored) ? $stored[$key] : $defaults[$key];
    }

    public function int(string $key): int
    {
        $value = $this->get($key);

        return is_numeric($value) ? (int) $value : (int) self::defaults()[$key];
    }

    public function set(string $key, mixed $value): void
    {
        if (! array_key_exists($key, self::defaults())) {
            throw new \InvalidArgumentException("Unknown setting [{$key}].");
        }

        AppSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicValues(): array
    {
        $out = [];

        foreach (self::publicKeys() as $key) {
            $out[$key] = $this->publicValue($key);
        }

        return $out;
    }

    /**
     * A value for the app in the type it reads, whatever was typed in Nova (values are JSON typed
     * by hand). The app cannot read anything else, so one typo would break every phone's settings,
     * old app versions too. A bad number becomes the default; a bad date or message, none.
     */
    private function publicValue(string $key): mixed
    {
        return match ($key) {
            'exam_date' => self::validDate($this->get($key)),
            'maintenance_message' => is_string($this->get($key)) ? $this->get($key) : null,
            default => $this->int($key),
        };
    }

    /** The value when it is a real date written Y-m-d (as the app reads it), else null. */
    public static function validDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        $this->stored = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        // Read once per request or queue job (this class is "scoped"), not once per setting.
        if ($this->stored === null) {
            /** @var array<string, mixed> $values */
            $values = Cache::remember(self::CACHE_KEY, 300, function (): array {
                return AppSetting::query()->pluck('value', 'key')->all();
            });
            $this->stored = $values;
        }

        return $this->stored;
    }
}
