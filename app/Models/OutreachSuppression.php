<?php

namespace App\Models;

use App\Rules\RussianPhone;
use Illuminate\Database\Eloquent\Model;

class OutreachSuppression extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public static function hash(string $kind, string $value): string
    {
        $normalized = match ($kind) {
            'email' => mb_strtolower(trim($value)),
            'phone' => RussianPhone::isValid($value) ? RussianPhone::normalize($value) : '+'.preg_replace('/\D+/', '', $value),
            'domain' => mb_strtolower(preg_replace('~^www\.~', '', (string) parse_url(trim($value), PHP_URL_HOST) ?: trim($value))),
            default => mb_strtolower(trim($value)),
        };

        return hash('sha256', $normalized);
    }

    public static function blocks(string $kind, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        return self::query()->where('kind', $kind)->where('value_hash', self::hash($kind, $value))->exists();
    }

    public static function add(string $kind, string $value, string $reason): self
    {
        return self::query()->firstOrCreate(
            ['kind' => $kind, 'value_hash' => self::hash($kind, $value)],
            ['reason' => $reason, 'created_at' => now()],
        );
    }
}
