<?php

namespace App\Services\Offers;

use App\Models\AnalyticsEvent;
use App\Models\Clinic;
use App\Models\Lead;
use App\Models\ParsedOrganization;
use App\Models\PromotionPackage;
use App\Models\Tariff;
use App\Services\Monetization\MonetizationSettings;
use App\Services\PromotionService;
use App\Support\ClinicPublicPhotos;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Подставляет переменные в шаблон КП и собирает версии по каналам.
 *
 * Разметка тела: пустая строка — новый абзац, `# ` / `## ` — заголовки, `- ` — пункт списка,
 * `**текст**` — жирный, ссылки распознаются автоматически. HTML из шаблона экранируется.
 */
class OfferRenderer
{
    public const VARIABLES = [
        '{org.name}' => 'Название клиники',
        '{city}' => 'Город',
        '{city.in}' => 'Город в предложном падеже: «в Казани»',
        '{org.rating}' => 'Рейтинг клиники',
        '{org.reviews}' => 'Количество отзывов',
        '{competitors_in_city}' => 'Стоматологий в городе (по данным парсера)',
        '{platform.clinics_in_city}' => 'Клиник города на МирКлиник',
        '{platform.visitors_in_city}' => 'Просмотров карточек клиник города на МирКлиник',
        '{org.address}' => 'Адрес клиники',
        '{org.phone}' => 'Телефон клиники',
        '{org.hours}' => 'Часы работы',
        '{org.categories}' => 'Рубрики клиники',
        '{org.services_count}' => 'Услуг найдено в карточке',
        '{org.photos_count}' => 'Фото найдено в карточке',
        '{tariffs}' => 'Тарифы платформы (из раздела «Тарифы»)',
        '{promotions}' => 'Пакеты продвижения с ценами города',
        '{trial_days}' => 'Дней пробного периода',
        '{extra}' => 'Дополнительно: акции и предложения (вводится при отправке)',
        '{preview_link}' => 'Ссылка на предпросмотр страницы клиники',
        '{about_link}' => 'Ссылка «О сервисе для клиник»',
        '{demo_link}' => 'Ссылка на демо-кабинет',
        '{offer_link}' => 'Ссылка на страницу КП',
        '{stop_link}' => 'Ссылка: отказ и удаление клиники из каталога',
        '{manager.name}' => 'Имя менеджера',
        '{manager.phone}' => 'Телефон менеджера',
        '{unsubscribe_link}' => 'Ссылка для отписки',
        '{presentation_link}' => 'Ссылка на PDF-презентацию',
        '{org.rating_rank}' => 'Рейтинг: выше, чем у N% стоматологий города',
        '{org.views_30d}' => 'Просмотров страницы клиники за 30 дней',
        '{city.views_30d}' => 'Просмотров клиник города за 30 дней',
        '{city.leads_30d}' => 'Заявок клиник города за 30 дней',
    ];

    /** Показатели, строки с которыми не показываются, если значения нет или оно нулевое. */
    public const OPTIONAL_METRICS = [
        '{org.rating}', '{org.reviews}', '{competitors_in_city}', '{platform.clinics_in_city}', '{platform.visitors_in_city}',
        '{presentation_link}', '{org.rating_rank}', '{org.views_30d}', '{city.views_30d}', '{city.leads_30d}',
    ];

    /** Рекомендуемый предел: два SMS-сегмента кириллицей. */
    public const SMS_MAX_SEGMENTS = 2;

    public function __construct(
        private readonly OfferSettings $settings,
        private readonly PromotionService $promotions,
        private readonly MonetizationSettings $monetization,
    ) {}

    /**
     * @param  array<string, string|null>  $content  поля версии шаблона
     * @param  array<string, string>  $links  offer_link, demo_link, unsubscribe_link
     * @return array{web_title: string, web_html: string, email_subject: string, email_html: string, email_text: string, email_preheader: string, sms: string, messenger: string, telegram: string, max: string, vk: string, whatsapp: string, call_script: string|null}
     */
    public function render(array $content, Clinic $clinic, array $links): array
    {
        $vars = $this->variables($clinic, $links);
        $missing = $this->missingMetrics($vars);
        // Строки с показателями, которых у клиники нет («рейтинг — и 0 отзывов»), убираем целиком;
        // строки, от которых после подстановки остались только знаки препинания (пустые {manager.name}, {manager.phone}), тоже.
        $fill = function (?string $text) use ($vars, $missing): string {
            $text = (string) $text;
            if ($missing !== []) {
                $text = implode("\n", array_filter(
                    preg_split('/\R/u', $text) ?: [],
                    fn (string $line) => ! collect($missing)->contains(fn (string $var) => str_contains($line, $var)),
                ));
            }

            return preg_replace('/^[ \t]*[,.·:;–—-]*[ \t]*$/mu', '', strtr($text, $vars)) ?? '';
        };

        $emailText = $fill($content['email_body'] ?? '');
        if (! str_contains((string) ($content['email_body'] ?? ''), '{unsubscribe_link}') && ($links['unsubscribe_link'] ?? '') !== '') {
            $emailText .= "\n\nНе хотите получать предложения — отпишитесь: ".$links['unsubscribe_link'];
        }

        $messengerPlain = $this->toPlain($fill($content['messenger_text'] ?? ''));
        $channelPlain = fn (string $key) => $this->toPlain($fill(filled($content[$key] ?? null) ? $content[$key] : ($content['messenger_text'] ?? '')));

        return [
            'web_title' => $fill($content['web_title'] ?? ''),
            'web_html' => $this->toHtml($fill($content['web_body'] ?? '')),
            'email_subject' => Str::limit($fill($content['email_subject'] ?? ''), 150, ''),
            'email_html' => $this->toHtml($emailText),
            'email_text' => $this->toPlain($emailText),
            'email_preheader' => Str::limit($this->toPlain($fill($content['email_preheader'] ?? '')), 150, ''),
            'sms' => $this->sms($fill($content['sms_text'] ?? '')),
            'messenger' => $messengerPlain,
            'telegram' => $channelPlain('telegram_text'),
            'max' => $channelPlain('max_text'),
            'vk' => $channelPlain('vk_text'),
            'whatsapp' => $channelPlain('whatsapp_text'),
            'call_script' => filled($content['call_script'] ?? null) ? $this->toPlain($fill($content['call_script'])) : null,
        ];
    }

    public function worstCaseLength(string $text, string $channel): int
    {
        $links = $this->worstCaseLinks();
        $vars = $this->worstCaseVariables($links);
        $body = strtr($text, $vars);
        $body = $this->toPlain($body);
        $body = $this->withOptOutLine($body, $links['stop_link']);

        return mb_strlen($body);
    }

    /**
     * @return array<string, string>
     */
    public function worstCaseLinks(): array
    {
        return [
            'offer_link' => url('/o/XXXXXXXXXX'),
            'demo_link' => url('/o/XXXXXXXXXX/demo'),
            'stop_link' => url('/o/XXXXXXXXXX/stop'),
            'unsubscribe_link' => url('/unsubscribe/sample'),
            'preview_link' => url('/o/XXXXXXXXXX/preview'),
            'extra' => '',
        ];
    }

    /**
     * @param  array<string, string>  $links
     * @return array<string, string>
     */
    public function worstCaseVariables(array $links): array
    {
        return [
            '{org.name}' => str_repeat('А', 120),
            '{city}' => str_repeat('Г', 40),
            '{city.in}' => 'в '.str_repeat('Г', 36),
            '{org.rating}' => '5,0',
            '{org.reviews}' => '999',
            '{competitors_in_city}' => '500',
            '{platform.clinics_in_city}' => '120',
            '{platform.visitors_in_city}' => '1 000 000',
            '{org.address}' => str_repeat('У', 80),
            '{org.phone}' => '+79000000000',
            '{org.hours}' => '09:00–21:00',
            '{org.categories}' => 'Стоматология',
            '{org.services_count}' => '50',
            '{org.photos_count}' => '12',
            '{tariffs}' => 'Тариф',
            '{promotions}' => 'Акция',
            '{trial_days}' => '14',
            '{extra}' => '',
            '{preview_link}' => $links['preview_link'],
            '{about_link}' => url('/for-clinics'),
            '{demo_link}' => $links['demo_link'],
            '{offer_link}' => $links['offer_link'],
            '{stop_link}' => $links['stop_link'],
            '{manager.name}' => 'Менеджер',
            '{manager.phone}' => '+79000000001',
            '{unsubscribe_link}' => $links['unsubscribe_link'],
            '{presentation_link}' => 'https://example.com/o/XXXXXXXXXX/presentation',
            '{org.rating_rank}' => 'выше, чем у 75% стоматологий города',
            '{org.views_30d}' => '120',
            '{city.views_30d}' => '5 000',
            '{city.leads_30d}' => '24',
        ];
    }

    public function withOptOutLine(string $text, string $stopUrl): string
    {
        $line = str_replace('{stop_link}', $stopUrl, (string) config('outreach.opt_out_line'));
        if ($text === '') {
            return $line;
        }
        if (str_contains($text, $stopUrl) || str_contains($text, 'СТОП')) {
            return $text;
        }

        return rtrim($text)."\n\n".$line;
    }

    /**
     * @param  array<string, string>  $links
     * @return array<string, string>
     */
    public function variables(Clinic $clinic, array $links): array
    {
        $clinic->loadMissing(['city:id,name,name_in', 'clinicServices', 'photos']);
        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->first();
        $cityId = (int) $clinic->city_id;
        $published = Clinic::query()->where('city_id', $cityId)->where('status', 'published');
        $manager = $this->settings->manager();

        return [
            '{org.name}' => (string) $clinic->name,
            '{city}' => (string) ($clinic->city?->name ?? ''),
            '{city.in}' => (string) ($clinic->city?->name_in ?: ($clinic->city ? 'в городе '.$clinic->city->name : '')),
            '{org.rating}' => $parsed?->rating ? number_format((float) $parsed->rating, 1, ',', '') : '—',
            '{org.reviews}' => (string) ($parsed?->reviews_count ?? 0),
            '{competitors_in_city}' => (string) max(ParsedOrganization::query()->where('city_id', $cityId)->count(), (clone $published)->count()),
            '{platform.clinics_in_city}' => (string) (clone $published)->count(),
            '{platform.visitors_in_city}' => number_format((int) (clone $published)->sum('views_count'), 0, ',', ' '),
            '{org.address}' => (string) ($clinic->address ?: ($parsed?->address ?? '')),
            '{org.phone}' => (string) ($clinic->phone ?? ''),
            '{org.hours}' => (string) ($parsed?->hours ?? ''),
            '{org.categories}' => implode(', ', array_map('strval', (array) ($parsed?->categories ?? []))),
            '{org.services_count}' => (string) $clinic->clinicServices->count(),
            '{org.photos_count}' => (string) ClinicPublicPhotos::visible($clinic->photos, $clinic)->count(),
            '{tariffs}' => $this->plansText(),
            '{promotions}' => $this->tariffs($cityId),
            '{trial_days}' => (string) $this->monetization->trialDays(),
            '{extra}' => $links['extra'] ?? '',
            '{preview_link}' => $links['preview_link'] ?? '',
            '{about_link}' => route('alias.for-clinics'),
            '{demo_link}' => $links['demo_link'] ?? '',
            '{offer_link}' => $links['offer_link'] ?? '',
            '{stop_link}' => $links['stop_link'] ?? '',
            '{manager.name}' => $manager['name'],
            '{manager.phone}' => $manager['phone'],
            '{unsubscribe_link}' => $links['unsubscribe_link'] ?? '',
            '{presentation_link}' => (string) ($links['presentation_link'] ?? ''),
            '{org.rating_rank}' => $this->ratingRank($parsed, $cityId),
            '{org.views_30d}' => $this->clinicViews30d((int) $clinic->id),
            '{city.views_30d}' => $this->cityViews30d($cityId),
            '{city.leads_30d}' => $this->cityLeads30d($cityId),
        ];
    }

    private function ratingRank(?ParsedOrganization $parsed, int $cityId): string
    {
        if ($parsed === null || ! $parsed->rating || (float) $parsed->rating <= 0) {
            return '';
        }

        $clinicKey = (int) ($parsed->clinic_id ?? $parsed->id);

        return Cache::remember("offer:metric:rating_rank:{$clinicKey}", 3600, function () use ($parsed, $cityId): string {
            $rated = ParsedOrganization::query()->where('city_id', $cityId)->where('rating', '>', 0);
            $total = (clone $rated)->count();
            if ($total < 10) {
                return '';
            }
            $lower = (clone $rated)->where('rating', '<', (float) $parsed->rating)->count();
            $percent = (int) (floor(($lower / $total) * 100 / 5) * 5);
            if ($percent < 30) {
                return '';
            }

            return "выше, чем у {$percent}% стоматологий города";
        });
    }

    private function clinicViews30d(int $clinicId): string
    {
        $min = (int) config('outreach.metric_min.views_30d', 30);
        $count = Cache::remember("offer:metric:clinic_views:{$clinicId}", 3600, fn (): int => AnalyticsEvent::query()
            ->where('event', AnalyticsEvent::EVENT_CLINIC_VIEW)
            ->where('created_at', '>=', now()->subDays(30))
            ->where('meta->clinic_id', $clinicId)
            ->count());

        return $count >= $min ? (string) $count : '';
    }

    private function cityViews30d(int $cityId): string
    {
        $min = (int) config('outreach.metric_min.city_views_30d', 200);
        $clinicIds = Clinic::query()->where('city_id', $cityId)->pluck('id');
        $count = Cache::remember("offer:metric:city_views:{$cityId}", 3600, function () use ($cityId, $clinicIds): int {
            return AnalyticsEvent::query()
                ->where('event', AnalyticsEvent::EVENT_CLINIC_VIEW)
                ->where('created_at', '>=', now()->subDays(30))
                ->where(function ($q) use ($cityId, $clinicIds): void {
                    $q->where('city_id', $cityId);
                    foreach ($clinicIds as $id) {
                        $q->orWhere('meta->clinic_id', $id);
                    }
                })
                ->count();
        });

        return $count >= $min ? number_format($count, 0, ',', ' ') : '';
    }

    private function cityLeads30d(int $cityId): string
    {
        $min = (int) config('outreach.metric_min.city_leads_30d', 10);
        $count = Cache::remember("offer:metric:city_leads:{$cityId}", 3600, fn (): int => Lead::query()
            ->where('source', '!=', DemoCabinetData::LEAD_SOURCE)
            ->where('created_at', '>=', now()->subDays(30))
            ->whereHas('clinic', fn ($q) => $q->where('city_id', $cityId))
            ->count());

        return $count >= $min ? (string) $count : '';
    }

    /**
     * @param  array<string, string>  $vars
     * @return list<string>
     */
    private function missingMetrics(array $vars): array
    {
        return array_values(array_filter(
            self::OPTIONAL_METRICS,
            fn (string $var) => in_array(trim($vars[$var] ?? ''), ['', '—', '0'], true),
        ));
    }

    /** @return list<array{name: string, description: string|null, price: int|null, days: int}> */
    public function tariffList(int $cityId): array
    {
        return PromotionPackage::query()->where('is_active', true)->orderBy('sort')->get()
            ->map(fn (PromotionPackage $p) => [
                'name' => (string) $p->name,
                'description' => $p->description,
                // Цены продвижения хранятся в копейках.
                'price' => ($kopecks = $this->promotions->resolvePrice('package', $p->id, $cityId)?->price) !== null ? (int) round($kopecks / 100) : null,
                'days' => (int) $p->duration_days,
            ])
            ->values()->all();
    }

    /**
     * Тарифы платформы, настроенные в админке (раздел «Тарифы»).
     *
     * @return list<array{name: string, description: string|null, price: int, days: int, is_free: bool, limits: list<string>, features: list<string>}>
     */
    public function plans(): array
    {
        $limit = fn (?int $value, string $label) => $value === null ? "{$label}: без ограничений" : "{$label}: до {$value}";

        return Tariff::query()->where('is_active', true)->orderBy('sort')->orderBy('price')->get()
            ->map(fn (Tariff $t) => [
                'name' => (string) $t->name,
                'description' => $t->description,
                'price' => (int) round($t->price / 100),
                'days' => (int) $t->duration_days,
                'is_free' => (int) $t->price === 0,
                'limits' => [
                    $limit($t->max_branches, 'Филиалы'),
                    $limit($t->max_doctors, 'Врачи'),
                    $limit($t->max_photos, 'Фото'),
                ],
                'features' => array_values(array_map(fn (string $f) => Tariff::FEATURE_LABELS[$f] ?? $f, (array) ($t->features ?? []))),
            ])
            ->values()->all();
    }

    private function plansText(): string
    {
        return collect($this->plans())
            ->map(fn (array $t) => '- **'.$t['name'].'** — '.($t['is_free'] ? 'бесплатно' : number_format($t['price'], 0, ',', ' ').' ₽ за '.$t['days'].' дн.')
                .($t['features'] !== [] ? ': '.mb_strtolower(implode(', ', $t['features'])) : ''))
            ->implode("\n");
    }

    private function tariffs(int $cityId): string
    {
        return collect($this->tariffList($cityId))
            ->map(fn (array $t) => '- '.$t['name'].($t['price'] !== null ? ' — '.number_format($t['price'], 0, ',', ' ').' ₽ за '.$t['days'].' дн.' : ''))
            ->implode("\n");
    }

    public function toHtml(string $text): string
    {
        $blocks = preg_split('/\R{2,}/u', trim(str_replace("\r", '', $text))) ?: [];
        $html = [];
        foreach ($blocks as $block) {
            $lines = preg_split('/\R/u', $block) ?: [];
            if ($lines !== [] && collect($lines)->every(fn (string $l) => str_starts_with(ltrim($l), '- '))) {
                $html[] = '<ul>'.collect($lines)->map(fn (string $l) => '<li>'.$this->inline(substr(ltrim($l), 2)).'</li>')->implode('').'</ul>';

                continue;
            }
            if (str_starts_with($block, '## ')) {
                $html[] = '<h3>'.$this->inline(substr($block, 3)).'</h3>';

                continue;
            }
            if (str_starts_with($block, '# ')) {
                $html[] = '<h2>'.$this->inline(substr($block, 2)).'</h2>';

                continue;
            }
            $html[] = '<p>'.collect($lines)->map(fn (string $l) => $this->inline($l))->implode('<br>').'</p>';
        }

        return implode("\n", $html);
    }

    public function toPlain(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/u', '$1', str_replace("\r", '', $text)) ?? $text;
        $text = preg_replace('~\[([^\]]+)\]\((https?://[^\s)]+)\)~u', '$1: $2', $text) ?? $text;
        $text = preg_replace('/^#{1,2} /mu', '', $text) ?? $text;

        $text = preg_replace('/^- /mu', '• ', $text) ?? $text;

        // После удаления строк без данных не оставляем двойных пустых промежутков.
        return trim(preg_replace("/\n[ \t]*\n(?:[ \t]*\n)+/u", "\n\n", $text) ?? $text);
    }

    private function sms(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->toPlain($text)) ?? '');
    }

    /** Число SMS-сегментов: кириллица — 70 знаков в одном, 67 в составном; латиница — 160 и 153. */
    public static function smsSegments(string $text): int
    {
        $length = mb_strlen($text);
        $unicode = preg_match('/[^\x00-\x7F]/', $text) === 1;
        [$single, $multi] = $unicode ? [70, 67] : [160, 153];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }

    private function inline(string $text): string
    {
        $escaped = e($text);
        $escaped = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $escaped) ?? $escaped;

        // [текст](ссылка) — ссылка с подписью; прячем её от автоссылок ниже, чтобы не обернуть дважды.
        $named = [];
        $escaped = preg_replace_callback('~\[([^\]]+)\]\(([^)]+)\)~u', function (array $m) use (&$named): string {
            $href = trim($m[2]);
            if ($this->isSafeHref($href)) {
                $named[] = '<a href="'.$href.'" target="_blank" rel="noopener">'.$m[1].'</a>';

                return "\u{1}".(count($named) - 1)."\u{1}";
            }

            return $m[1];
        }, $escaped) ?? $escaped;

        $linked = preg_replace_callback(
            '~https?://[^\s<\x{1}]+~u',
            fn (array $m) => '<a href="'.$m[0].'" target="_blank" rel="noopener">'.$m[0].'</a>',
            $escaped,
        ) ?? $escaped;

        return preg_replace_callback("~\u{1}(\\d+)\u{1}~u", fn (array $m) => $named[(int) $m[1]], $linked) ?? $linked;
    }

    private function isSafeHref(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || str_contains($url, "\n") || str_contains($url, "\r")) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        return (bool) preg_match('~^(https?|mailto|tel):~i', $url);
    }
}
