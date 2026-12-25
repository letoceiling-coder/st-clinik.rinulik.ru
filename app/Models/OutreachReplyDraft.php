<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Черновик ответа клинике: готовит ассистент, отправляет менеджер. */
class OutreachReplyDraft extends Model
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const DISMISSED = 'dismissed';

    /** Клиника написала ещё раз: отвечать нужно на новое сообщение. */
    public const SUPERSEDED = 'superseded';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'needs_human' => 'boolean',
            'handled_at' => 'datetime',
        ];
    }

    public function campaignRecipient(): BelongsTo
    {
        return $this->belongsTo(CampaignRecipient::class);
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(OutreachMessage::class, 'inbound_message_id');
    }
}
