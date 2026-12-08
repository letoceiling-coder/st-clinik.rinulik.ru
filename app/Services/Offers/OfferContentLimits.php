<?php

namespace App\Services\Offers;

use Illuminate\Contracts\Validation\Validator;

class OfferContentLimits
{
    /** @var array<string, string> */
    public const CHANNEL_FIELDS = [
        'telegram' => 'telegram_text',
        'max' => 'max_text',
        'vk' => 'vk_text',
        'whatsapp' => 'whatsapp_text',
    ];

    /** @var array<string, string> */
    private const CHANNEL_LABELS = [
        'telegram' => 'Telegram',
        'max' => 'MAX',
        'vk' => 'ВКонтакте',
        'whatsapp' => 'WhatsApp',
    ];

    /**
     * @param  array<string, string|null>  $content
     */
    public function __construct(
        private readonly OfferRenderer $renderer,
    ) {}

    /**
     * @param  array<string, string|null>  $content
     */
    public function validate(Validator $validator, array $content): void
    {
        foreach (self::CHANNEL_FIELDS as $channel => $field) {
            $raw = (string) ($content[$field] ?? '');
            $source = filled($raw) ? $raw : (string) ($content['messenger_text'] ?? '');
            if ($source === '') {
                continue;
            }
            $length = $this->renderer->worstCaseLength($source, $channel);
            $limit = (int) config("outreach.limits.{$channel}", 4096);
            if ($length > $limit) {
                $label = self::CHANNEL_LABELS[$channel] ?? $channel;
                $validator->errors()->add($field, "{$label}: до {$limit} символов с подстановками, сейчас {$length}");
            }
        }
    }

    /**
     * @return array<string, int>
     */
    public static function messengerReserve(): array
    {
        $renderer = app(OfferRenderer::class);
        $reserve = [];
        foreach (self::CHANNEL_FIELDS as $channel => $field) {
            $base = '{offer_link}';
            $reserve[$field] = max(0, $renderer->worstCaseLength($base, $channel) - mb_strlen($base));
        }

        return $reserve;
    }
}
