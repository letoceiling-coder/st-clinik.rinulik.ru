<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Создаёт новые юридические страницы и заменяет черновики.
     * Страницы, уже отредактированные в админке (без пометки «Черновик»), не трогаются.
     */
    public function up(): void
    {
        foreach (require database_path('seeders/data/legal.php') as $page) {
            $current = DB::table('cms_pages')->where('slug', $page['slug'])->first();

            if ($current !== null && ! str_contains((string) $current->body, 'Черновик')) {
                continue;
            }

            $values = [
                'title' => $page['title'],
                'body' => $page['body'],
                'meta_title' => $page['title'].' | МирКлиник',
                'meta_description' => $page['meta_description'],
                'status' => 'published',
                'updated_at' => now(),
            ];

            if ($current === null) {
                DB::table('cms_pages')->insert($values + ['slug' => $page['slug'], 'created_at' => now()]);

                continue;
            }

            DB::table('cms_pages')->where('id', $current->id)->update($values);
        }

        DB::table('cms_pages')->where('slug', 'review-rules')->where('body', 'like', '> Черновик%')->get()
            ->each(fn (object $page) => DB::table('cms_pages')->where('id', $page->id)->update([
                'body' => preg_replace('/\A> Черновик[^\n]*\n+/u', '', $page->body),
                'updated_at' => now(),
            ]));
    }

    public function down(): void
    {
        // Откат не возвращает черновики: прежние тексты остаются в истории git.
    }
};
