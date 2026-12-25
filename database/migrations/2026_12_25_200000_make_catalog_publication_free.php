<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Публикация в каталоге бесплатна, платно только продвижение: платные тарифы и пакеты публикации
 * выключаются (не удаляются — на них ссылаются старые платежи), бесплатный тариф получает всё без лимитов.
 */
return new class extends Migration
{
    private const PAID_TARIFFS = ['standard', 'business', 'premium'];

    private const PACKAGES = ['publish_1m', 'publish_6m', 'publish_12m'];

    public function up(): void
    {
        // На пустой базе (тесты, новая установка) всё задают сидеры.
        if (! DB::table('tariffs')->where('slug', 'base')->exists()) {
            return;
        }

        DB::table('tariffs')->where('slug', 'base')->update([
            'name' => 'Бесплатная публикация',
            'description' => 'Публикация в каталоге бесплатна: все возможности кабинета без ограничений.',
            'max_branches' => null,
            'max_doctors' => null,
            'max_photos' => null,
            'features' => json_encode(['online_booking', 'statistics', 'promotions', 'assistant_leads', 'advertising']),
            'updated_at' => now(),
        ]);
        DB::table('tariffs')->whereIn('slug', self::PAID_TARIFFS)->update(['is_active' => false, 'updated_at' => now()]);
        DB::table('promotion_packages')->whereIn('code', self::PACKAGES)->update(['is_active' => false, 'updated_at' => now()]);

        foreach ([
            'boost' => 'Блок «Рекомендуем» вверху каталога и приоритет в списке. Платная услуга по желанию.',
            'banner_home' => 'Баннер на главной странице города. Платная услуга по желанию.',
            'banner_catalog' => 'Баннер над списком клиник. Платная услуга по желанию.',
        ] as $code => $description) {
            DB::table('promotion_products')->where('code', $code)->update(['description' => $description, 'updated_at' => now()]);
        }

        // Пробный период платного тарифа больше не имеет смысла.
        $stored = DB::table('site_settings')->where('key', 'monetization.settings')->value('value');
        $settings = is_string($stored) ? (json_decode($stored, true) ?: []) : [];
        $settings['trial_enabled'] = false;
        $settings['require_active_tariff_for_catalog'] = false;
        DB::table('site_settings')->updateOrInsert(
            ['key' => 'monetization.settings'],
            ['value' => json_encode($settings, JSON_UNESCAPED_UNICODE)],
        );
        Cache::forget('site_setting:monetization');
    }

    public function down(): void
    {
        DB::table('tariffs')->whereIn('slug', self::PAID_TARIFFS)->update(['is_active' => true]);
        DB::table('promotion_packages')->whereIn('code', self::PACKAGES)->update(['is_active' => true]);
        DB::table('tariffs')->where('slug', 'base')->update([
            'name' => 'Базовый',
            'max_branches' => 1,
            'max_doctors' => 3,
            'max_photos' => 10,
            'features' => json_encode(['online_booking']),
        ]);
    }
};
