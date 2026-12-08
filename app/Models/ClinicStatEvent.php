<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicStatEvent extends Model
{
    public const UPDATED_AT = null;

    public const VIEW = 'view';

    public const PHONE = 'phone';

    public const FAVORITE = 'favorite';

    public const COMPARE = 'compare';

    /** @var list<string> */
    public const EVENTS = [
        self::VIEW,
        self::PHONE,
        self::FAVORITE,
        self::COMPARE,
    ];

    /** @var array<string, string> */
    public const LABELS = [
        self::VIEW => 'Просмотры карточки',
        self::PHONE => 'Звонки (нажатия на телефон)',
        self::FAVORITE => 'Добавили в избранное',
        self::COMPARE => 'Добавили в сравнение',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
