<?php

namespace Tests\Feature;

use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LegalPageTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_cells_carry_column_names_for_the_mobile_layout(): void
    {
        $this->seed(FoundationSeeder::class);
        $this->withoutVite();

        $this->get('/privacy')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('page.html', fn (string $html) => str_contains($html, '<td data-label="Кто">')
                && str_contains($html, '<td data-label="Основание">')));
    }
}
