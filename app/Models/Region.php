<?php

namespace App\Models;

use App\Support\RegionTimezones;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Region extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (Region $region): void {
            if (! filled($region->timezone)) {
                $region->timezone = RegionTimezones::forRegionName($region->name);
            }
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function cities(): HasMany
    {
        return $this->hasMany(City::class);
    }
}
