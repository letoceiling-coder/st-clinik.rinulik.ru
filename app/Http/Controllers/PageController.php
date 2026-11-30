<?php

namespace App\Http\Controllers;

use App\Models\CmsPage;
use App\Services\Seo;
use Illuminate\Support\Str;
use Inertia\Response;

class PageController extends Controller
{
    public function show(string $slug, Seo $seo): Response
    {
        $page = CmsPage::where('slug', $slug)->where('status', 'published')->firstOrFail();

        $seoData = $seo->build('page', ['name' => $page->title], canonical: route('pages.show', $page->slug));
        $seoData['title'] = $page->meta_title ?: $page->title.' | '.config('app.name');
        $seoData['description'] = $page->meta_description ?: '';
        $seoData['og'] = ['type' => 'article', 'title' => $seoData['title'], 'description' => $seoData['description'], 'url' => $seoData['canonical'], 'site_name' => config('app.name'), 'locale' => 'ru_RU'];

        return $this->page('Page', [
            'page' => [
                'slug' => $page->slug,
                'title' => $page->title,
                'html' => $this->labelTableCells(Str::markdown((string) $page->body, ['html_input' => 'strip', 'allow_unsafe_links' => false])),
                'updated_at' => $page->updated_at?->toDateString(),
            ],
        ], $seoData);
    }

    /** Подписывает ячейки названием колонки: на телефоне строка таблицы показывается отдельным блоком. */
    private function labelTableCells(string $html): string
    {
        return preg_replace_callback('~<table>.*?</table>~su', function (array $table): string {
            preg_match_all('~<th(?:\s[^>]*)?>(.*?)</th>~su', $table[0], $headers);
            $labels = array_map(fn (string $header) => e(html_entity_decode(strip_tags($header))), $headers[1]);

            return preg_replace_callback('~<tr>.*?</tr>~su', function (array $row) use ($labels): string {
                $column = 0;

                return preg_replace_callback('~<td~', function () use (&$column, $labels): string {
                    return '<td data-label="'.($labels[$column++] ?? '').'"';
                }, $row[0]);
            }, $table[0]);
        }, $html) ?? $html;
    }

    public function tz(Seo $seo): Response
    {
        $user = request()->user();
        abort_unless(
            config('demo.enabled') || ($user && $user->hasAnyAdminPermission()),
            404,
        );

        $path = base_path('tz.md');
        abort_unless(is_readable($path), 404);

        $seoData = $seo->private('Техническое задание');
        $seoData['description'] = 'Техническое задание на разработку веб-платформы поиска стоматологических клиник, врачей и онлайн-записи.';

        $demoLinks = config('demo.enabled')
            ? [
                ['href' => route('demo.cabinet'), 'label' => 'Демо: кабинет клиники'],
                ['href' => route('demo.admin'), 'label' => 'Демо: админ-панель'],
            ]
            : [];

        return $this->page('Tz', [
            'page' => [
                'html' => Str::markdown((string) file_get_contents($path), ['html_input' => 'strip', 'allow_unsafe_links' => false]),
                'updated_at' => date('Y-m-d', (int) filemtime($path)),
            ],
            'demo_links' => $demoLinks,
        ], $seoData);
    }
}
