<?php

namespace App\Models;

use App\Models\Concerns\RecordsContentChanges;
use Database\Factories\SubjectFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $stream
 * @property list<int>|null $grades grades the subject is taught in (null: the grades that have units)
 * @property bool $is_exam_subject
 * @property string|null $icon
 * @property int $sort
 * @property bool $is_active
 */
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
    use HasFactory, RecordsContentChanges;

    public const STREAM_NATURAL = 'natural';

    public const STREAM_SOCIAL = 'social';

    public const STREAMS = [self::STREAM_NATURAL, self::STREAM_SOCIAL];

    protected $fillable = ['code', 'name', 'stream', 'grades', 'is_exam_subject', 'icon', 'sort', 'is_active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_exam_subject' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * Stored sorted, without repeats, and only grades the app knows (Unit::GRADES).
     *
     * @return Attribute<list<int>|null, mixed>
     */
    protected function grades(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?array => $value === null ? null : self::tidyGrades(json_decode($value, true)),
            set: fn (mixed $value): ?string => $value === null ? null : (string) json_encode(self::tidyGrades($value)),
        );
    }

    /**
     * @return list<int>
     */
    private static function tidyGrades(mixed $value): array
    {
        $grades = [];
        foreach (is_array($value) ? $value : [] as $grade) {
            if ((is_int($grade) || (is_string($grade) && ctype_digit($grade))) && in_array((int) $grade, Unit::GRADES, true)) {
                $grades[(int) $grade] = (int) $grade;
            }
        }
        ksort($grades);

        return array_values($grades);
    }

    /**
     * @return HasMany<Unit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    public function contentEntity(): string
    {
        return 'subject';
    }

    public function contentChapterId(): ?int
    {
        return null;
    }
}
