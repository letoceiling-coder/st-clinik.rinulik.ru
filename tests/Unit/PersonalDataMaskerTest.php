<?php

namespace Tests\Unit;

use App\Support\PersonalDataMasker;
use PHPUnit\Framework\TestCase;

class PersonalDataMaskerTest extends TestCase
{
    public function test_masks_and_unmasks_phone_and_email(): void
    {
        $masker = new PersonalDataMasker;
        $original = 'Звоните +7 (900) 111-22-33 или пишите help@example.com';
        $masked = $masker->mask($original);

        $this->assertStringNotContainsString('+7 (900)', $masked);
        $this->assertStringNotContainsString('help@example.com', $masked);
        $this->assertSame($original, $masker->unmask($masked));
    }
}
