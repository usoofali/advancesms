<?php

namespace App\Models;

use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $school_fee
 * @property int $sort_order
 * @property-read Collection<int, SchoolClass> $classes
 */
class EducationalStage extends Model
{
    use LogsActivity;

    public function getActivityLogName(): string
    {
        return 'academic';
    }

    protected $fillable = [
        'name',
        'slug',
        'school_fee',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'school_fee' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<SchoolClass, $this>
     */
    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class, 'stage', 'slug');
    }

    /**
     * Generate a unique snake_case slug from a display name.
     */
    public static function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name, '_');
        if ($base === '') {
            $base = 'stage';
        }
        $base = substr($base, 0, 45);
        $slug = $base;
        $counter = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = substr($base, 0, 45).'_'.$counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Ensure a stage slug exists in educational_stages when referenced by a class.
     */
    public static function ensureExistsForSlug(string $slug): self
    {
        $existing = static::where('slug', $slug)->first();
        if ($existing) {
            return $existing;
        }

        $nextOrder = ((int) static::max('sort_order')) + 1;

        return static::create([
            'name' => \App\Enums\EducationalStage::formatLabel($slug),
            'slug' => $slug,
            'school_fee' => null,
            'sort_order' => $nextOrder,
        ]);
    }
}
