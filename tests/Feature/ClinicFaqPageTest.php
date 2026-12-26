<?php

namespace Tests\Feature;

use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicFaqPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_faq_page_is_published(): void
    {
        $this->seed(FoundationSeeder::class);

        $this->get('/faq')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Page')
            ->where('page.title', 'Вопросы и ответы для клиник'));
    }
}
