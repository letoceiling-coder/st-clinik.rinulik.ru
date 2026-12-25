<?php

namespace App\Services\Offers;

use App\Models\SiteSetting;

/** База знаний для ответов клиникам. Отдельно от ассистента для пациентов, чтобы тексты не смешивались. */
class ReplyAssistantSettings
{
    public const KEY = 'outreach.reply_assistant';

    /** @return array{enabled: bool, knowledge: string} */
    public function get(): array
    {
        $stored = SiteSetting::query()->where('key', self::KEY)->value('value');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $decoded = is_array($decoded) ? $decoded : [];

        return [
            'enabled' => (bool) ($decoded['enabled'] ?? true),
            'knowledge' => (string) ($decoded['knowledge'] ?? ''),
        ];
    }

    public function save(bool $enabled, string $knowledge): void
    {
        SiteSetting::query()->updateOrCreate(
            ['key' => self::KEY],
            ['value' => json_encode(['enabled' => $enabled, 'knowledge' => trim($knowledge)], JSON_UNESCAPED_UNICODE)],
        );
    }
}
