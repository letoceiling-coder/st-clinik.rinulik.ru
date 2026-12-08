<?php

namespace App\Services\Offers;

use App\Exceptions\OutreachBlockedException;
use Illuminate\Support\Facades\Log;

class OutreachGate
{
    private const MODE_LABELS = [
        'off' => 'выключены',
        'test' => 'только тестовые получатели',
        'live' => 'боевой режим',
    ];

    public function __construct(private readonly OfferSettings $settings) {}

    public function outreachModeLabel(string $mode): string
    {
        return self::MODE_LABELS[$mode] ?? $mode;
    }

    public function normalize(string $channel, string $recipient): string
    {
        $channel = strtolower(trim($channel));
        $recipient = trim($recipient);

        if ($channel === 'email') {
            return strtolower($recipient);
        }

        if ($channel === 'vk') {
            $peer = strtolower($recipient);
            $peer = (string) preg_replace('#^https?://(www\.)?(vk\.com|vk\.ru)/#i', '', $peer);
            $peer = ltrim($peer, '/');

            return $peer;
        }

        $digits = preg_replace('/\D+/', '', $recipient) ?? '';
        if ($digits !== '' && strlen($digits) >= 10) {
            return $this->normalizePhoneDigits($digits);
        }

        return strtolower($recipient);
    }

    public function isTestRecipient(string $channel, string $recipient): bool
    {
        $channelNorm = strtolower(trim($channel));
        $recipientNorm = $this->normalize($channelNorm, $recipient);

        foreach ($this->settings->testRecipients() as $testEntry) {
            if ($testEntry === '') {
                continue;
            }
            if ($this->normalize($channelNorm, $testEntry) === $recipientNorm) {
                return true;
            }
            if ($this->entryLooksLikePhone($testEntry) && $this->channelUsesPhone($channelNorm)) {
                if ($this->normalizePhoneDigits(preg_replace('/\D+/', '', $testEntry) ?? '') === $recipientNorm) {
                    return true;
                }
            }
            if ($channelNorm === 'email' && str_contains($testEntry, '@')
                && strtolower(trim($testEntry)) === $recipientNorm) {
                return true;
            }
            if ($channelNorm === 'vk' && $this->normalize('vk', $testEntry) === $recipientNorm) {
                return true;
            }
        }

        return false;
    }

    /** Пропустит ли защита обычную (не тестовую) отправку этому получателю. */
    public function allows(string $channel, string $recipient): bool
    {
        return match ($this->settings->outreachMode()) {
            'live' => true,
            'test' => $this->isTestRecipient($channel, $recipient),
            default => false,
        };
    }

    public function assertCanSend(string $channel, string $recipient, bool $isTest = false): void
    {
        $mode = $this->settings->outreachMode();

        if ($mode === 'off') {
            $this->block($channel, $recipient, $mode);
        }

        $allowed = $this->isTestRecipient($channel, $recipient);

        if ($mode === 'test' && ! $allowed) {
            $this->block($channel, $recipient, $mode);
        }

        if ($isTest && ! $allowed) {
            $this->block($channel, $recipient, $mode);
        }
    }

    private function block(string $channel, string $recipient, string $mode): never
    {
        $label = $this->outreachModeLabel($mode);
        Log::warning('Outreach send blocked', [
            'channel' => $channel,
            'recipient' => $this->maskRecipient($recipient),
            'mode' => $mode,
        ]);

        throw new OutreachBlockedException("Отправка заблокирована: режим рассылок «{$label}»");
    }

    private function maskRecipient(string $recipient): string
    {
        $len = mb_strlen($recipient);
        if ($len <= 4) {
            return '****';
        }

        return str_repeat('*', max(0, $len - 4)).mb_substr($recipient, -4);
    }

    private function normalizePhoneDigits(string $digits): string
    {
        if (strlen($digits) === 11 && str_starts_with($digits, '8')) {
            $digits = '7'.substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            $digits = '7'.$digits;
        }

        return $digits;
    }

    private function entryLooksLikePhone(string $entry): bool
    {
        $digits = preg_replace('/\D+/', '', $entry) ?? '';

        return strlen($digits) >= 10;
    }

    private function channelUsesPhone(string $channel): bool
    {
        return in_array($channel, ['sms', 'phone', 'whatsapp', 'telegram', 'max'], true);
    }
}
