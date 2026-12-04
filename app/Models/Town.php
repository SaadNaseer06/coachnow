<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/**
 * A town or city a coach serves (Temecula, Lake Elsinore…). Families pick a town to find coaches;
 * the exact field is set on each session.
 */
class Town extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'latitude',
        'longitude',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'sort_order' => 'integer',
        ];
    }

    public function coaches(): BelongsToMany
    {
        return $this->belongsToMany(Coach::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function distanceMilesFrom(float $lat, float $lng): ?float
    {
        return $this->hasCoordinates()
            ? Location::haversineMiles($lat, $lng, (float) $this->latitude, (float) $this->longitude)
            : null;
    }

    /** "Lake Elsinore", "lake elsinore, CA" or "Lake Elsinore, California" → that town. */
    public static function matching(string $query): ?self
    {
        $name = Str::lower(trim((string) preg_replace('/,\s*(ca|california)(\s+\d{5})?\s*$/i', '', trim($query))));
        if ($name === '') {
            return null;
        }

        return static::query()->whereRaw('LOWER(name) = ?', [$name])->first();
    }

    /**
     * Give coaches without a town the one their primary park is in: the town named in the park's
     * name or area ("Sommers Bend · Temecula, CA"), else the nearest town within 15 miles.
     * Returns how many coaches were placed.
     */
    public static function placeCoachesByPrimaryPark(): int
    {
        $towns = static::query()->get();
        if ($towns->isEmpty()) {
            return 0;
        }

        $placed = 0;
        Coach::query()
            ->whereNotNull('location_id')
            ->whereDoesntHave('towns')
            ->with('location')
            ->get()
            ->each(function (Coach $coach) use ($towns, &$placed) {
                $park = $coach->location;
                if (! $park) {
                    return;
                }

                $text = Str::lower($park->name.' '.$park->area);
                $town = $towns->first(fn (self $t) => str_contains($text, Str::lower($t->name)));

                if (! $town && $park->hasCoordinates()) {
                    $town = $towns
                        ->filter(fn (self $t) => ($t->distanceMilesFrom((float) $park->latitude, (float) $park->longitude) ?? INF) <= 15)
                        ->sortBy(fn (self $t) => $t->distanceMilesFrom((float) $park->latitude, (float) $park->longitude))
                        ->first();
                }

                if ($town) {
                    $coach->towns()->syncWithoutDetaching([$town->id]);
                    $placed++;
                }
            });

        return $placed;
    }

    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'town';
        $slug = $base;
        $i = 2;
        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
