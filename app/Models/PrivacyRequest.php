<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrivacyRequest extends Model
{
    public const KINDS = [
        'info' => 'Доступ к персональным данным',
        'fix' => 'Уточнение (исправление) данных',
        'delete' => 'Удаление персональных данных',
        'revoke' => 'Отзыв согласия на обработку',
        'other' => 'Другое обращение',
    ];

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }
}
