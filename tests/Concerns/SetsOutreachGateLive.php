<?php

namespace Tests\Concerns;

use App\Services\Offers\OfferSettings;

trait SetsOutreachGateLive
{
    protected function setOutreachGateLive(): void
    {
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $all['gate'] = ['mode' => 'live', 'test_recipients' => []];
        $settings->save($all);
    }

    protected function allowOutreachTestRecipients(string ...$recipients): void
    {
        $settings = app(OfferSettings::class);
        $all = $settings->all();
        $existing = $all['gate']['test_recipients'] ?? [];
        $merged = array_values(array_unique([...$existing, ...$recipients]));
        $all['gate'] = ['mode' => $all['gate']['mode'] ?? 'live', 'test_recipients' => $merged];
        $settings->save($all);
    }
}
