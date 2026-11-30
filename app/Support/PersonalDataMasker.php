<?php

namespace App\Support;

class PersonalDataMasker
{
    /** @var array<string, string> */
    private array $map = [];

    private int $phoneIndex = 0;

    private int $emailIndex = 0;

    public function mask(string $text): string
    {
        $text = preg_replace_callback(
            '/(?:\+7|8)[\s\-()]*\d[\d\s\-()]{8,14}\d/u',
            fn (array $m) => $this->placeholder('PHONE', $m[0]),
            $text,
        ) ?? $text;

        return preg_replace_callback(
            '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u',
            fn (array $m) => $this->placeholder('EMAIL', $m[0]),
            $text,
        ) ?? $text;
    }

    public function unmask(string $text): string
    {
        foreach ($this->map as $token => $original) {
            $text = str_replace($token, $original, $text);
        }

        return $text;
    }

    private function placeholder(string $kind, string $original): string
    {
        $index = $kind === 'PHONE' ? ++$this->phoneIndex : ++$this->emailIndex;
        $token = "[[{$kind}_{$index}]]";
        $this->map[$token] = $original;

        return $token;
    }
}
