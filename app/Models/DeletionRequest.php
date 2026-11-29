<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeletionRequest extends Model
{
    public const STATUSES = [
        'pending' => 'Ожидает',
        'done' => 'Выполнено',
        'rejected' => 'Отклонено',
        'kept' => 'Скрыта (есть история)',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'execute_after' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function parsedOrganization(): BelongsTo
    {
        return $this->belongsTo(ParsedOrganization::class);
    }
}
