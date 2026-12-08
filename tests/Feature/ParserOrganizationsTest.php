<?php

namespace Tests\Feature;

use App\Jobs\SyncParserOrganizationsJob;
use App\Models\City;
use App\Models\Clinic;
use App\Models\ClinicPhoto;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\ParsedOrganization;
use App\Models\ParserTask;
use App\Models\User;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\Parser\ParsedOrganizationStore;
use App\Services\Parser\ParserTaskService;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ParserOrganizationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        config([
            'services.parser_ai.base_url' => 'https://parser.test',
            'services.parser_ai.api_key' => 'pai_test',
            'services.parser_ai.task_cost_limit_usd' => 0.5,
            'services.parser_ai.daily_budget_usd' => null,
        ]);
    }

    public function test_parser_section_is_only_for_superadmin(): void
    {
        $moderator = User::factory()->create();
        $moderator->forceFill(['role' => 'moderator', 'status' => 'active'])->save();

        $this->actingAs($moderator)->get('/admin/parser')->assertForbidden();
        $this->actingAs($this->admin())->get('/admin/parser')->assertOk();
    }

    public function test_organizations_can_be_filtered_by_city_id_or_name(): void
    {
        $this->stored($this->parserItem('3101', 'По городу', '+78612000031'));
        $cityId = City::query()->where('name', 'Краснодар')->value('id');
        $admin = $this->admin();

        $found = fn (string $city) => $this->actingAs($admin)->get('/admin/parser?tab=organizations&city='.urlencode($city))->assertOk()->inertiaProps('organizations.data');

        $this->assertCount(1, $found((string) $cityId));
        $this->assertCount(1, $found('Краснодар'));
        $this->assertCount(0, $found('Ростов-на-Дону'));
    }

    public function test_completed_task_fills_staging_table_without_creating_clinics(): void
    {
        $task = ParserTask::factory()->running()->create();
        Http::fake([
            "parser.test/api/v1/tasks/{$task->external_id}" => Http::response([
                'id' => $task->external_id, 'status' => 'completed', 'progress' => 100,
                'result' => ['organizations' => []], 'completedAt' => now()->toIso8601String(),
            ]),
            'parser.test/api/v1/organizations*' => Http::response([
                'items' => [$this->parserItem('1001', 'Улыбка', '+78612000001'), $this->parserItem('1002', 'Дента', '+78612000002')],
                'nextOffset' => null,
            ]),
        ]);
        $clinicsBefore = Clinic::query()->count();

        $this->artisan('parser:poll-tasks')->assertSuccessful();

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(2, $task->found_count);
        $this->assertSame(2, $task->new_count);
        $this->assertSame(2, ParsedOrganization::query()->where('parser_task_id', $task->id)->where('status', 'new')->count());
        $this->assertSame($clinicsBefore, Clinic::query()->count());
        $this->assertTrue(OrganizationContact::query()->where('type', 'phone')->where('value', '+78612000001')->exists());
    }

    public function test_import_creates_hidden_draft_without_yandex_rating(): void
    {
        $this->seedPhotoDonor();
        $parsed = $this->stored([
            ...$this->parserItem('2001', 'Белый зуб', '+78612000003', rating: 4.9, reviews: 300),
            'photoUrls' => ['https://avatars.mds.yandex.net/get-altay/1/preview/S', 'https://avatars.mds.yandex.net/get-altay/1/photo/XXL'],
        ]);

        $this->actingAs($this->admin())->post("/admin/parser/organizations/{$parsed->id}/import", ['photos' => true])->assertSessionHas('success');

        $parsed->refresh();
        $clinic = Clinic::query()->findOrFail($parsed->clinic_id);
        $this->assertSame('imported', $parsed->status);
        $this->assertSame('draft', $clinic->status);
        $this->assertNull($clinic->organization->owner_id);
        $this->assertSame(0, (int) $clinic->reviews_count);
        $this->assertEquals(0, $clinic->rating);
        $this->assertSame('2001', $clinic->yandex_org_id);
        $this->assertNull($clinic->description);
        $this->assertSame($clinic->id, OrganizationContact::query()->where('parsed_organization_id', $parsed->id)->value('clinic_id'));
        $this->assertGreaterThan(0, ClinicPhoto::query()->where('clinic_id', $clinic->id)->where('source', 'generated')->count());

        $city = City::query()->findOrFail($clinic->city_id);
        $this->get("/{$city->slug}/clinics")->assertDontSee('Белый зуб');
    }

    public function test_second_import_of_same_card_is_rejected(): void
    {
        Queue::fake();
        $parsed = $this->stored($this->parserItem('2002', 'Дентал Про', '+78612000004'));
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/parser/organizations/{$parsed->id}/import");
        $this->actingAs($admin)->post("/admin/parser/organizations/{$parsed->id}/import")->assertSessionHas('error');

        $this->assertSame(1, Clinic::query()->where('yandex_org_id', '2002')->count());
    }

    public function test_card_matching_existing_clinic_phone_is_flagged(): void
    {
        $city = City::query()->where('name', 'Краснодар')->firstOrFail();
        $org = Organization::create(['owner_id' => null, 'name' => 'Существующая']);
        $clinic = Clinic::create([
            'organization_id' => $org->id, 'city_id' => $city->id, 'name' => 'Клиника на сайте',
            'slug' => 'existing-'.uniqid(), 'address' => 'ул. Северная, 1', 'phone' => '8 (861) 200-00-05', 'status' => 'published',
        ]);

        $parsed = $this->stored($this->parserItem('3001', 'Совсем другое имя', '+78612000005'));

        $this->assertSame($clinic->id, $parsed->match_clinic_id);
        $this->assertSame('Совпадает телефон', $parsed->match_reason);
    }

    public function test_branches_with_shared_website_become_one_organization(): void
    {
        Queue::fake();
        $first = $this->stored($this->parserItem('4001', 'Сеть Дент на Красной', '+78612000006', website: 'https://set-dent.ru/'));
        $second = $this->stored($this->parserItem('4002', 'Сеть Дент на Северной', '+78612000007', website: 'https://www.set-dent.ru/contacts'));
        $this->assertSame('site:set-dent.ru', $second->refresh()->group_key);

        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/parser/organizations/import', ['ids' => [$first->id, $second->id], 'photos' => false])->assertSessionHas('success');

        $clinics = Clinic::query()->whereIn('yandex_org_id', ['4001', '4002'])->get();
        $this->assertCount(2, $clinics);
        $this->assertCount(1, $clinics->pluck('organization_id')->unique());
    }

    public function test_bulk_actions_move_cards_to_moderation_publish_and_back_to_draft(): void
    {
        Queue::fake();
        $fresh = $this->stored($this->parserItem('4101', 'Новая для модерации', '+78612000101'));
        $toPublish = $this->stored($this->parserItem('4102', 'Новая для каталога', '+78612000102'));
        $admin = $this->admin();
        $url = '/admin/parser/organizations/import';

        $this->actingAs($admin)->post($url, ['ids' => [$fresh->id], 'photos' => false, 'target' => 'pending'])
            ->assertSessionHas('success', 'Отправлено на модерацию: 1. Из них новых черновиков: 1.');
        $this->assertSame('pending', $fresh->refresh()->clinic->status);

        $this->actingAs($admin)->post($url, ['ids' => [$toPublish->id], 'photos' => false, 'target' => 'published'])->assertSessionHas('success');
        $published = $toPublish->refresh()->clinic;
        $this->assertSame('published', $published->status);

        $this->actingAs($admin)->post($url, ['ids' => [$toPublish->id], 'target' => 'pending'])
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'на модерацию отправляется только черновик'));
        $this->assertSame('published', $published->fresh()->status);

        $this->actingAs($admin)->post($url, ['ids' => [$fresh->id, $toPublish->id], 'target' => 'draft'])
            ->assertSessionHas('success', 'Импортировано в черновики: 0. Возвращено в черновики: 2.');
        $this->assertSame('draft', $published->fresh()->status);
        $this->assertSame(2, Clinic::query()->whereIn('yandex_org_id', ['4101', '4102'])->count());

        $this->actingAs($admin)->get('/admin/parser?tab=organizations&status=imported')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('organizations.data.0.clinic_status', 'draft')
                ->where('organizations.data.0.offer_id', null));
    }

    public function test_city_prefix_is_removed_and_settlements_belong_to_their_district_city(): void
    {
        $anapa = City::query()->where('name', 'Анапа')->firstOrFail();
        $town = $this->stored([...$this->parserItem('4201', 'Анапская', '+78613000001'), 'city' => 'Анапа', 'region' => 'муниципальный округ Анапа', 'address' => 'Анапа, ул. Ленина, 151']);
        $village = $this->stored([...$this->parserItem('4202', 'Сельская', '+78613000002'), 'city' => 'село Витязево', 'region' => 'муниципальный округ Анапа', 'address' => 'село Витязево, ул. Горького, 103']);
        $stanitsa = $this->stored([...$this->parserItem('4203', 'Станичная', '+78613000003'), 'city' => 'станица Гостагаевская', 'region' => 'муниципальный округ Анапа', 'address' => 'Советская ул., 73']);
        $foreign = $this->stored([...$this->parserItem('4204', 'Чужая', '+78613000004'), 'city' => 'станица Раевская', 'region' => 'городской округ Новороссийск', 'address' => 'станица Раевская, Красная ул., 51']);

        $this->assertSame('ул. Ленина, 151', $town->address);
        $this->assertSame([$anapa->id, 'село Витязево, ул. Горького, 103'], [$village->city_id, $village->address]);
        $this->assertSame([$anapa->id, 'станица Гостагаевская, Советская ул., 73'], [$stanitsa->city_id, $stanitsa->address]);
        $this->assertSame([null, 'станица Раевская, Красная ул., 51'], [$foreign->city_id, $foreign->address]);
    }

    public function test_unknown_city_is_added_and_linked(): void
    {
        $record = $this->stored([
            ...$this->parserItem('4601', 'Сызранская', '+78464000001'),
            'city' => 'Сызрань',
            'region' => 'Самарская область',
            'address' => 'Сызрань, просп. 50 лет Октября, 68',
        ]);

        $city = City::query()->where('name', 'Сызрань')->first();
        $this->assertNotNull($city);
        $this->assertSame($city->id, $record->city_id);
        $this->assertSame('Самарская область', $city->region);
        $this->assertSame('просп. 50 лет Октября, 68', $record->address);
        $this->assertFalse(app(CatalogRepository::class)->cities()->contains(fn (City $item) => $item->id === $city->id));
    }

    public function test_public_city_list_includes_only_cities_with_more_than_one_published_clinic(): void
    {
        $quiet = City::query()->create(['name' => 'Тихий', 'slug' => 'tihiy-test', 'is_active' => true, 'sort' => 10]);
        $busy = City::query()->create(['name' => 'Живой', 'slug' => 'zhivoy-test', 'is_active' => true, 'sort' => 11]);
        $org = Organization::create(['owner_id' => null, 'name' => 'Сеть']);
        foreach ([1, 2] as $index) {
            Clinic::create([
                'organization_id' => $org->id,
                'city_id' => $busy->id,
                'name' => 'Клиника '.$index,
                'slug' => 'busy-'.$index.'-'.uniqid(),
                'address' => 'ул. 1',
                'status' => 'published',
            ]);
        }
        Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $quiet->id,
            'name' => 'Одна',
            'slug' => 'quiet-'.uniqid(),
            'address' => 'ул. 2',
            'status' => 'published',
        ]);

        $slugs = app(CatalogRepository::class)->cities()->pluck('slug');

        $this->assertTrue($slugs->contains('zhivoy-test'));
        $this->assertFalse($slugs->contains('tihiy-test'));
    }

    public function test_counters_follow_list_filters_and_admin_can_assign_city(): void
    {
        $anapa = City::query()->where('name', 'Анапа')->firstOrFail();
        $this->stored($this->parserItem('4301', 'Краснодарская', '+78612000301'));
        $this->stored([...$this->parserItem('4302', 'Анапская', '+78613000302'), 'city' => 'Анапа', 'address' => 'ул. Ленина, 1']);
        $foreign = $this->stored([...$this->parserItem('4303', 'Станичная', '+78613000303'), 'city' => 'станица Раевская', 'region' => 'городской округ Новороссийск', 'address' => 'Красная ул., 51']);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/parser?tab=organizations')
            ->assertInertia(fn ($page) => $page->where('counts.new', 3)->where('counts.no_city', 1)->where('counts.scope', null));
        $this->actingAs($admin)->get("/admin/parser?tab=organizations&status=new&city={$anapa->id}")
            ->assertInertia(fn ($page) => $page
                ->where('counts.new', 1)
                ->where('counts.no_city', 0)
                ->where('counts.scope', 'Анапа')
                ->where('organizations.total', 1));

        $this->actingAs($admin)->post("/admin/parser/organizations/{$foreign->id}/city", ['city_id' => $anapa->id])->assertSessionHas('success');
        $foreign->refresh();
        $this->assertSame([$anapa->id, 'станица Раевская, Красная ул., 51'], [$foreign->city_id, $foreign->address]);

        $this->stored([...$this->parserItem('4303', 'Станичная', '+78613000303'), 'city' => 'станица Раевская', 'region' => 'городской округ Новороссийск', 'address' => 'Красная ул., 51']);
        $this->assertSame($anapa->id, $foreign->refresh()->city_id, 'повторная синхронизация не сбрасывает город, выбранный вручную');
    }

    public function test_renormalize_command_fixes_old_addresses_without_touching_sync_date(): void
    {
        $record = $this->stored([...$this->parserItem('4401', 'Старая', '+78612000401'), 'address' => 'Краснодар, ул. Северная, 5']);
        $record->forceFill(['address' => 'Краснодар, ул. Северная, 5', 'last_synced_at' => now()->subDays(3)])->save();
        $syncedAt = $record->refresh()->last_synced_at;

        $this->artisan('parser:renormalize')->expectsOutput('Обновлено карточек: 1.')->assertSuccessful();

        $record->refresh();
        $this->assertSame('ул. Северная, 5', $record->address);
        $this->assertTrue($syncedAt->equalTo($record->last_synced_at));
    }

    public function test_imported_card_page_shows_current_clinic_apart_from_yandex_snapshot(): void
    {
        Queue::fake();
        $parsed = $this->stored($this->parserItem('4501', 'Снимок Яндекса', '+78612000501'));
        $admin = $this->admin();
        $this->actingAs($admin)->post("/admin/parser/organizations/{$parsed->id}/import", ['photos' => false]);
        $clinic = $parsed->refresh()->clinic;
        $clinic->update(['name' => 'Название из админки', 'phone' => '+78612999999']);

        $this->actingAs($admin)->get("/admin/parser/organizations/{$parsed->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('organization.name', 'Снимок Яндекса')
                ->where('organization.phones.0', '+78612000501')
                ->where('organization.clinic.name', 'Название из админки')
                ->where('organization.clinic.phone', '+78612999999')
                ->where('organization.clinic.city', 'Краснодар')
                ->where('organization.stale', false)
                ->where('cities', []));
    }

    public function test_yandex_price_list_becomes_clinic_services_on_import_and_backfill(): void
    {
        Queue::fake();
        $products = [
            ['name' => 'Комплекс гигиенических процедур (снятие зубного камня, Air Flow)', 'price' => '4 000 ₽'],
            ['name' => 'Детская гигиена полости рта Air Flow', 'price' => '3 000 ₽'],
            ['name' => 'Удаление сложное молочного зуба', 'price' => '2 500 ₽'],
            ['name' => 'Безметалловая коронка на импланте Neodent', 'price' => '27500 р.'],
            ['name' => 'Внутрикостная дентальная имплантация «Straumann» (Швейцария)', 'price' => 'от 49 990 ₽'],
            ['name' => 'Бесплатная консультация', 'price' => '1 ₽'],
            ['name' => 'Удаление доброкачественных новообразований кожи', 'price' => '7 200 ₽'],
        ];
        $parsed = $this->stored([...$this->parserItem('4601', 'С прайсом', '+78612000601'), 'card' => ['cardOpened' => true, 'products' => $products]]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/parser/organizations/{$parsed->id}/import", ['photos' => false]);
        $clinic = $parsed->refresh()->clinic;
        $prices = $clinic->clinicServices()->with('service:id,slug')->get()->mapWithKeys(fn ($s) => [$s->service->slug => [$s->price_from, $s->price_to]])->all();

        ksort($prices);
        $this->assertEquals([
            'implant-premium' => [49990, null],
            'koronka-keramika' => [27500, null],
            'professionalnaya-chistka' => [3000, 4000],
            'udalenie-zuba-slozhnoe' => [2500, null],
        ], $prices, 'бесплатная консультация и позиции не про зубы не переносятся');
        $this->assertSame(2500, (int) $clinic->fresh()->min_price);

        $own = $clinic->clinicServices()->whereHas('service', fn ($q) => $q->where('slug', 'koronka-keramika'))->first();
        $own->update(['price_from' => 30000]);
        $clinic->clinicServices()->whereHas('service', fn ($q) => $q->where('slug', 'implant-premium'))->delete();

        $this->artisan('parser:import-prices')->expectsOutput('Клиник с новыми ценами: 1, добавлено услуг: 1.')->assertSuccessful();
        $this->assertSame(30000, (int) $own->fresh()->price_from, 'цены, поправленные клиникой, не перезаписываются');
        $this->assertSame(4, $clinic->clinicServices()->count());

        $this->actingAs($admin)->get("/admin/moderation/clinic/{$clinic->id}")
            ->assertInertia(fn ($page) => $page
                ->has('clinic.yandex_prices', 7)
                ->where('clinic.yandex_prices.6.service', null)
                ->where('clinic.yandex_prices.0.service', 'Профессиональная гигиена полости рта'));
    }

    public function test_resync_keeps_admin_decision(): void
    {
        $parsed = $this->stored($this->parserItem('5001', 'Скрытая', '+78612000008'));
        $parsed->update(['status' => 'ignored']);

        $this->stored($this->parserItem('5001', 'Скрытая (новое имя)', '+78612000008'));

        $parsed->refresh();
        $this->assertSame('ignored', $parsed->status);
        $this->assertSame('Скрытая (новое имя)', $parsed->name);
    }

    public function test_launching_same_collect_twice_a_day_reuses_it(): void
    {
        Http::fake(['parser.test/api/v1/organizations/collect' => Http::response([
            'taskId' => 'remote-1',
            'mode' => 'structured',
            'status' => ['stage' => 'queued', 'message' => 'В очереди (позиция 1)', 'progress' => 0],
            'links' => ['statusPage' => 'https://parser.test/status/remote-1/sig'],
        ], 202)]);
        $admin = $this->admin();
        $payload = ['city' => 'Краснодар', 'query' => 'детская стоматология', 'count' => 45];

        $this->actingAs($admin)->post('/admin/parser/tasks', $payload)->assertSessionHas('success');
        $this->actingAs($admin)->post('/admin/parser/tasks', $payload)->assertRedirect();

        $task = ParserTask::query()->sole();
        $this->assertSame([ParserTask::COLLECT, 'remote-1', 'В очереди (позиция 1)'], [$task->type, $task->external_id, $task->stage()]);
        $this->assertSame('https://parser.test/status/remote-1/sig', $task->status_page_url);
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), '/organizations/collect')));
        Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key')
            && $request['city'] === 'Краснодар'
            && $request['category'] === ParserTask::CATEGORY
            && $request['query'] === 'детская стоматология'
            && $request['count'] === 45
            && $request['fields'] === 'all_available');
    }

    public function test_relaunch_after_failed_task_creates_new_task_with_new_idempotency_key(): void
    {
        Http::fake(['parser.test/api/v1/organizations/collect' => Http::sequence()
            ->push(['taskId' => 'remote-1', 'status' => ['stage' => 'queued', 'progress' => 0]], 202)
            ->push(['taskId' => 'remote-2', 'status' => ['stage' => 'queued', 'progress' => 0]], 202)]);
        $admin = $this->admin();
        $payload = ['city' => 'Краснодар', 'query' => 'детская стоматология', 'count' => 45];

        $this->actingAs($admin)->post('/admin/parser/tasks', $payload)->assertSessionHas('success');
        $first = ParserTask::query()->sole();
        $first->update(['status' => 'failed', 'error' => 'NO_INTERACTIVE_SESSION']);

        // Раньше парсер возвращал тот же taskId по тому же Idempotency-Key и вставка падала на unique(external_id).
        $this->actingAs($admin)->post('/admin/parser/tasks', $payload)->assertSessionHas('success');

        $this->assertSame(2, ParserTask::query()->count());
        $second = ParserTask::query()->where('external_id', 'remote-2')->sole();
        $this->assertNotSame($first->idempotency_key, $second->idempotency_key);
        $keys = Http::recorded(fn ($request) => str_contains($request->url(), '/organizations/collect'))
            ->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0] ?? null);
        $this->assertCount(2, $keys->unique());
    }

    public function test_admin_is_warned_when_no_worker_can_collect(): void
    {
        Http::fake([
            'parser.test/api/v1/workers' => Http::response(['workers' => [
                ['id' => 'pc-a', 'connected' => true, 'capabilities' => ['task:avito.agent'], 'lastError' => null],
            ]]),
            'parser.test/api/v1/organizations/collect' => Http::response(['taskId' => 'remote-9', 'status' => ['stage' => 'queued', 'progress' => 0]], 202),
        ]);

        $this->actingAs($this->admin())->post('/admin/parser/tasks', ['city' => 'Краснодар', 'query' => 'детская стоматология', 'count' => 45])
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'ни один воркер'));
    }

    public function test_no_warning_when_a_healthy_capable_worker_is_online(): void
    {
        Http::fake([
            'parser.test/api/v1/workers' => Http::response(['workers' => [
                ['id' => 'pc-a', 'connected' => true, 'capabilities' => ['task:organizations.agent'], 'lastError' => null],
            ]]),
            'parser.test/api/v1/organizations/collect' => Http::response(['taskId' => 'remote-10', 'status' => ['stage' => 'queued', 'progress' => 0]], 202),
        ]);

        $this->actingAs($this->admin())->post('/admin/parser/tasks', ['city' => 'Краснодар', 'query' => 'детская стоматология', 'count' => 45])
            ->assertSessionHas('success', fn (string $message) => ! str_contains($message, 'Внимание'));
    }

    public function test_admin_gets_worker_installer_links_for_windows_and_mac(): void
    {
        Http::fake(['parser.test/api/v1/worker-installs' => Http::response([
            'workerId' => 'pc-a1b2c3',
            'expiresAt' => now()->addDay()->toIso8601String(),
            'maxUses' => 5,
            'pageUrl' => 'https://parser.test/get/wit_x',
            'windowsUrl' => 'https://parser.test/install/wit_x/windows.cmd',
            'macUrl' => 'https://parser.test/install/wit_x/mac',
            'macCommand' => "curl -fsSL 'https://parser.test/install/wit_x/mac' | bash",
            'statusUrl' => 'https://parser.test/install/wit_x/status',
        ], 201)]);

        $this->actingAs($this->admin())->postJson('/admin/parser/installer')
            ->assertOk()
            ->assertJsonPath('workerId', 'pc-a1b2c3')
            ->assertJsonPath('windowsUrl', 'https://parser.test/install/wit_x/windows.cmd')
            ->assertJsonPath('macCommand', "curl -fsSL 'https://parser.test/install/wit_x/mac' | bash");

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v1/worker-installs') && $request->hasHeader('Authorization'));
    }

    public function test_worker_installer_explains_a_missing_api_key_scope(): void
    {
        Http::fake(['parser.test/api/v1/worker-installs' => Http::response(['error' => 'Forbidden'], 403)]);

        $this->actingAs($this->admin())->postJson('/admin/parser/installer')
            ->assertStatus(502)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'workers:install'));
    }

    public function test_worker_installer_requires_parser_permission(): void
    {
        Http::fake();

        $this->assertNotSame(200, $this->actingAs(User::factory()->create())->postJson('/admin/parser/installer')->status());
        Http::assertNothingSent();
    }

    public function test_launch_is_limited_to_what_fits_into_task_time_limit(): void
    {
        Http::fake();

        $this->actingAs($this->admin())
            ->post('/admin/parser/tasks', ['city' => 'Краснодар', 'count' => ParserTask::MAX_COLLECT_COUNT + 1])
            ->assertSessionHasErrors('count');

        Http::assertNothingSent();
    }

    public function test_flat_collected_card_keeps_hours_services_and_schedule_on_import(): void
    {
        Queue::fake();
        $parsed = $this->stored([
            ...$this->parserItem('3001', 'Плоская карточка', '+78612000031'),
            'cardOpened' => true,
            'hours' => 'пн-пт 09:00–21:00',
            'hoursSchedule' => [
                ['day' => 'Понедельник', 'open' => '09:00', 'close' => '21:00'],
                ['day' => 'Воскресенье', 'closed' => true],
            ],
            'services' => ['Имплантация', 'Хирургия'],
        ]);

        $this->assertTrue($parsed->has_full_card);
        $this->assertSame('пн-пт 09:00–21:00', $parsed->hours);
        $this->actingAs($this->admin())->get("/admin/parser/organizations/{$parsed->id}")
            ->assertInertia(fn ($page) => $page->where('organization.services', ['Имплантация', 'Хирургия']));

        $this->actingAs($this->admin())->post("/admin/parser/organizations/{$parsed->id}/import", ['photos' => false])->assertSessionHas('success');

        $schedule = Clinic::query()->findOrFail($parsed->refresh()->clinic_id)->schedule;
        $this->assertSame(['open' => '09:00', 'close' => '21:00'], $schedule['mon']);
        $this->assertNull($schedule['sun']);
    }

    public function test_collect_brings_partial_cards_while_running_and_final_on_completion(): void
    {
        $task = ParserTask::factory()->collect()->running()->create();
        $status = fn (string $state, int $collected, array $extra = []) => Http::response([
            'status' => $state, 'stage' => $state === 'completed' ? 'done' : 'collecting', 'stageLabel' => 'Сбор карточек',
            'message' => "Сбор карточек: собрано {$collected} из 45", 'progress' => $state === 'completed' ? 100 : 27,
            'stages' => [['id' => 'queued', 'label' => 'В очереди', 'state' => 'done'], ['id' => 'collecting', 'label' => 'Сбор карточек', 'state' => 'active']],
            'counts' => ['target' => 45, 'collected' => $collected], 'timing' => ['etaSec' => 1130],
            ...$extra,
        ]);
        Http::fakeSequence("parser.test/api/v1/organizations/collect/{$task->external_id}")
            ->pushResponse($status('running', 1, ['needsAttention' => ['kind' => 'yandex_challenge', 'message' => 'Яндекс показал проверку']]))
            ->pushResponse($status('completed', 2));
        Http::fakeSequence("parser.test/api/v1/organizations/collect/{$task->external_id}/result*")
            ->push(['final' => false, 'partial' => true, 'organizations' => [$this->parserItem('9001', 'Первая', '+78612000021')]])
            ->push(['final' => true, 'partial' => false, 'organizations' => [$this->parserItem('9001', 'Первая', '+78612000021'), $this->parserItem('9002', 'Вторая', '+78612000022')]]);
        $service = app(ParserTaskService::class);

        $service->poll($task);
        $task->refresh();
        $this->assertSame(['running', 1, 1], [$task->status, $task->collected_count, $task->new_count]);
        $this->assertSame('Яндекс показал проверку', $task->attention());
        $this->assertSame(1130, $task->etaSeconds());

        $task->update(['result_fetched_at' => now()->subMinutes(5)]);
        $service->poll($task);
        $task->refresh();
        $this->assertSame(['completed', 2, 2, 2], [$task->status, $task->collected_count, $task->found_count, $task->new_count]);
        $this->assertNull($task->attention());
        $this->assertSame(2, ParsedOrganization::query()->where('parser_task_id', $task->id)->count());
    }

    public function test_launch_requires_city_from_dictionary_and_known_filter(): void
    {
        Http::fake();

        $this->actingAs($this->admin())
            ->post('/admin/parser/tasks', ['city' => 'Атлантида', 'query' => 'автосервис', 'count' => 20])
            ->assertSessionHasErrors(['city', 'query']);

        Http::assertNothingSent();
    }

    public function test_non_dental_organizations_are_skipped(): void
    {
        $dental = $this->parserItem('7001', 'Зубная', '+78612000010');
        $pharmacy = [...$this->parserItem('7002', 'Аптека', '+78612000011'), 'categories' => ['Аптека']];
        $supplier = [...$this->parserItem('7003', 'Дентал-маркет', '+78612000012'), 'categories' => ['Стоматологические материалы и оборудование']];

        $stats = app(ParsedOrganizationStore::class)->upsert([$dental, $pharmacy, $supplier]);

        $this->assertSame(1, $stats['created']);
        $this->assertSame(['7001'], ParsedOrganization::query()->pluck('external_id')->all());
    }

    public function test_loading_city_from_parser_base_is_tracked_as_task(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/parser/sync', ['city' => 'Краснодар'])->assertSessionHas('success');
        $this->actingAs($admin)->post('/admin/parser/sync', ['city' => 'Краснодар'])->assertSessionHas('error');

        $task = ParserTask::query()->sole();
        $this->assertSame(['base.sync', 'queued'], [$task->type, $task->status]);
        Queue::assertPushed(SyncParserOrganizationsJob::class, 1);

        Http::fake(['parser.test/api/v1/organizations*' => Http::response([
            'items' => [$this->parserItem('8001', 'Из базы', '+78612000013')],
            'nextOffset' => null,
        ])]);
        app()->call([new SyncParserOrganizationsJob($task->id), 'handle']);

        $task->refresh();
        $this->assertSame(['completed', 1, 1], [$task->status, $task->found_count, $task->new_count]);
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'category='.ParserTask::BASE_CATEGORY));
    }

    public function test_activity_reports_running_and_recently_finished_tasks(): void
    {
        $admin = $this->admin();
        $running = ParserTask::factory()->running()->create(['progress' => 40]);
        $since = now()->subMinute()->toIso8601String();
        $finished = ParserTask::factory()->create(['status' => 'completed', 'found_count' => 12, 'new_count' => 5]);

        $this->actingAs($admin)->getJson('/admin/parser/activity?since='.urlencode($since))
            ->assertOk()
            ->assertJsonPath('active.0.id', $running->id)
            ->assertJsonPath('active.0.progress', 40)
            ->assertJsonPath('finished.0.id', $finished->id)
            ->assertJsonPath('finished.0.created', 5);

        $this->actingAs($admin)->getJson('/admin/parser/activity')->assertOk()->assertJsonCount(0, 'finished');
    }

    public function test_email_search_result_is_saved_as_site_contact(): void
    {
        $parsed = $this->stored($this->parserItem('6001', 'С сайтом', '+78612000009', website: 'https://clinic.test/'));
        Http::fake(['parser.test/api/v1/tasks' => Http::response(['id' => 'remote-mail', 'status' => 'queued'], 201)]);
        $task = app(ParserTaskService::class)->launchEmailSearch($parsed, null);

        Http::fake(['parser.test/api/v1/tasks/remote-mail' => Http::response([
            'id' => 'remote-mail', 'status' => 'completed', 'progress' => 100,
            'result' => ['text' => 'Пишите: Info@Clinic.test или <a href="mailto:boss@clinic.test">', 'html' => '<img src="logo@2x.png">'],
        ])]);
        app(ParserTaskService::class)->poll($task);

        $emails = OrganizationContact::query()->where('parsed_organization_id', $parsed->id)->where('type', 'email')->pluck('value')->sort()->values()->all();
        $this->assertSame(['boss@clinic.test', 'info@clinic.test'], $emails);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }

    /** @param array<string, mixed> $item */
    private function stored(array $item): ParsedOrganization
    {
        app(ParsedOrganizationStore::class)->upsert([$item]);

        return ParsedOrganization::query()->where('external_id', $item['externalId'])->firstOrFail();
    }

    private function seedPhotoDonor(): Clinic
    {
        $cityId = City::query()->where('name', 'Краснодар')->value('id')
            ?? app(CatalogRepository::class)->defaultCity()->id;
        $org = Organization::create(['owner_id' => null, 'name' => 'Donor Org']);
        $donor = Clinic::create([
            'organization_id' => $org->id,
            'city_id' => $cityId,
            'name' => 'Donor Clinic',
            'slug' => 'donor-clinic-'.uniqid(),
            'address' => 'ул. Донорская, 1',
            'status' => 'published',
        ]);
        foreach (array_keys(config('clinic-photos.styles', [])) as $style) {
            ClinicPhoto::query()->create([
                'clinic_id' => $donor->id,
                'kind' => 'interior',
                'path' => "pool/{$donor->id}/{$style}.webp",
                'thumb_path' => "pool/{$donor->id}/{$style}-thumb.webp",
                'source' => 'generated',
                'style' => $style,
                'status' => 'approved',
                'sort' => 10,
            ]);
        }

        return $donor;
    }

    /** @return array<string, mixed> */
    private function parserItem(string $id, string $name, string $phone, ?string $website = null, float $rating = 4.8, int $reviews = 10): array
    {
        return [
            'id' => 'uuid-'.$id,
            'externalId' => $id,
            'source' => 'yandex',
            'name' => $name,
            'city' => 'Краснодар',
            'categories' => ['Стоматологическая клиника'],
            'address' => 'ул. Красная, '.$id.', Краснодар',
            'phones' => [$phone],
            'website' => $website,
            'rating' => $rating,
            'reviewCount' => $reviews,
            'coordinates' => ['lat' => 45.0 + ((int) $id % 100) / 100, 'lon' => 39.0],
            'sourceUrl' => "https://yandex.ru/maps/org/x/{$id}/",
            'updatedAt' => now()->toIso8601String(),
        ];
    }
}
