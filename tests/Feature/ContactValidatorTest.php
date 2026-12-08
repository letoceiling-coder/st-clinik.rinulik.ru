<?php

namespace Tests\Feature;

use App\Services\Offers\ContactValidator;
use App\Services\Offers\DnsChecker;
use App\Services\Offers\MessengerOfferSender;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContactValidatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        $this->app->instance(DnsChecker::class, new class extends DnsChecker
        {
            public function hasMail(string $domain): bool
            {
                return $domain !== 'nomx.local';
            }
        });
    }

    public function test_telegram_mapsyandex_is_service(): void
    {
        $result = app(ContactValidator::class)->syntax('telegram', 'https://t.me/mapsyandex');
        $this->assertSame('service', $result['status']);
    }

    public function test_vk_yandex_maps_is_service(): void
    {
        $result = app(ContactValidator::class)->syntax('vk', 'https://vk.com/yandex.maps');
        $this->assertSame('service', $result['status']);
    }

    public function test_telegram_bot_suffix(): void
    {
        $result = app(ContactValidator::class)->syntax('telegram', '@clinicbot');
        $this->assertSame('bot', $result['status']);
    }

    public function test_telegram_invite_link_invalid(): void
    {
        $result = app(ContactValidator::class)->syntax('telegram', 'https://t.me/+AbCdEf');
        $this->assertSame('invalid', $result['status']);
    }

    public function test_telegram_phone_link_becomes_phone(): void
    {
        $validator = app(ContactValidator::class);

        $mobile = $validator->syntax('telegram', 'https://t.me/89682670367');
        $this->assertSame('unchecked', $mobile['status']);
        $this->assertSame('+79682670367', $mobile['normalized']);
        $this->assertSame('+79027028998', $validator->syntax('telegram', 'https://t.me/7+(902)+702-89-98')['normalized']);
        $this->assertSame('invalid', $validator->syntax('telegram', 'https://t.me/88612345678')['status']);
        $this->assertSame('invalid', $validator->syntax('telegram', 'https://t.me/s/clinic_channel')['status']);
    }

    public function test_email_denylist_and_mx(): void
    {
        $service = app(ContactValidator::class)->syntax('email', 'noreply@2gis.ru');
        $this->assertSame('service', $service['status']);
        $this->assertSame('unchecked', app(ContactValidator::class)->syntax('email', 'boss@clinic.test')['status']);
        $noMx = app(ContactValidator::class)->checkValue('email', 'info@nomx.local');
        $this->assertSame('not_found', $noMx['status']);
        $ok = app(ContactValidator::class)->checkValue('email', 'boss@clinic.test');
        $this->assertSame('ok', $ok['status']);
    }

    public function test_max_landline_invalid(): void
    {
        $result = app(ContactValidator::class)->syntax('max', '+74951234567');
        $this->assertSame('invalid', $result['status']);
    }

    public function test_remote_telegram_resolve_user(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake([
            'https://parser.test/api/v1/telegram/resolve*' => Http::response(['peer' => ['type' => 'user']]),
        ]);
        $result = app(ContactValidator::class)->checkValue('telegram', '@realclinic', remote: true);
        $this->assertSame('ok', $result['status']);
    }

    public function test_remote_vk_checks_person_and_rejects_community(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['vk' => ['community' => null, 'profiles' => [['id' => 'vp1', 'status' => 'authorized']]]]),
            'https://parser.test/api/v1/vk/profiles/vp1/people?ids=id100*' => Http::response(['people' => [['id' => 100, 'can_write_private_message' => 1]]]),
            'https://parser.test/api/v1/vk/profiles/vp1/people?ids=openclinic*' => Http::response(['people' => []]),
            'https://parser.test/api/v1/vk/profiles/vp1/call' => Http::response(['response' => ['groups' => [['id' => 5, 'can_message' => 1]]]]),
        ]);
        $validator = app(ContactValidator::class);

        $this->assertSame('ok', $validator->checkValue('vk', 'https://vk.ru/id100')['status']);
        $community = $validator->checkValue('vk', 'https://vk.com/club5');
        $this->assertSame('invalid', $community['status']);
        $this->assertStringContainsString('сообщество', (string) $community['note']);
        $groupRemote = $validator->checkValue('vk', 'https://vk.com/openclinic');
        $this->assertSame('invalid', $groupRemote['status']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v1/vk/resolve'));
    }

    public function test_vk_community_syntax_invalid_without_network(): void
    {
        $result = app(ContactValidator::class)->syntax('vk', 'https://vk.com/public12345');
        $this->assertSame('invalid', $result['status']);
        $this->assertStringContainsString('сообщество', (string) $result['note']);
    }

    public function test_remote_max_phone_exists(): void
    {
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'key']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'mp1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/max/profiles/mp1/people/phone*' => Http::response(['exists' => true]),
        ]);
        app()->forgetInstance(MessengerOfferSender::class);
        $result = app(ContactValidator::class)->checkValue('max', '+79001234567', remote: true);
        $this->assertSame('ok', $result['status']);
    }
}
