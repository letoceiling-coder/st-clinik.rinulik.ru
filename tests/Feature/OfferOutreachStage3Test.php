<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\OfferTemplateVersion;
use App\Models\OrganizationContact;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\User;
use App\Services\Offers\MessengerOfferSender;
use App\Services\Offers\OfferRenderer;
use App\Services\Offers\OfferService;
use App\Services\Parser\ParsedOrganizationImporter;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SetsOutreachGateLive;
use Tests\TestCase;

class OfferOutreachStage3Test extends TestCase
{
    use RefreshDatabase;
    use SetsOutreachGateLive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FoundationSeeder::class);
        $this->setOutreachGateLive();
    }

    public function test_admin_uploads_and_replaces_presentation_pdf(): void
    {
        Storage::fake('public');
        $admin = $this->superadmin();
        $template = OfferTemplate::factory()->create();
        $pdf = UploadedFile::fake()->create('slide.pdf', 120, 'application/pdf');

        $this->actingAs($admin)->post(route('admin.offers.templates.presentation.store', $template), ['file' => $pdf])
            ->assertRedirect();
        $template->refresh();
        $this->assertNotNull($template->presentation_path);
        Storage::disk('public')->assertExists((string) $template->presentation_path);
        $first = $template->presentation_path;

        $pdf2 = UploadedFile::fake()->create('slide2.pdf', 100, 'application/pdf');
        $this->actingAs($admin)->post(route('admin.offers.templates.presentation.store', $template), ['file' => $pdf2])
            ->assertRedirect();
        $template->refresh();
        Storage::disk('public')->assertMissing((string) $first);
        Storage::disk('public')->assertExists((string) $template->presentation_path);
    }

    public function test_non_pdf_rejected_and_delete_clears_fields(): void
    {
        Storage::fake('public');
        $admin = $this->superadmin();
        $template = OfferTemplate::factory()->create();
        $this->actingAs($admin)->post(route('admin.offers.templates.presentation.store', $template), [
            'file' => UploadedFile::fake()->create('x.txt', 10, 'text/plain'),
        ])->assertSessionHasErrors('file');

        $pdf = UploadedFile::fake()->create('a.pdf', 50, 'application/pdf');
        $this->actingAs($admin)->post(route('admin.offers.templates.presentation.store', $template), ['file' => $pdf]);
        $path = $template->fresh()->presentation_path;
        $this->actingAs($admin)->delete(route('admin.offers.templates.presentation.destroy', $template))->assertRedirect();
        $template->refresh();
        $this->assertNull($template->presentation_path);
        Storage::disk('public')->assertMissing((string) $path);
    }

    public function test_presentation_redirect_and_dropped_line_without_file(): void
    {
        Storage::fake('public');
        $offer = $this->draftOffer();
        $this->get(route('offer.presentation', ['code' => $offer->short_code]))->assertNotFound();

        $template = $offer->templateVersion->template;
        $path = 'offers/presentations/'.$template->id.'-test.pdf';
        Storage::disk('public')->put($path, '%PDF');
        $template->update(['presentation_path' => $path, 'presentation_name' => 'a.pdf', 'presentation_size' => 100]);

        $url = Storage::disk('public')->url($path);
        $this->get(route('offer.presentation', ['code' => $offer->short_code]))->assertRedirect($url);

        $version = $offer->templateVersion;
        $content = $version->only(OfferTemplateVersion::CONTENT_FIELDS);
        $content['telegram_text'] = "Строка\nПрезентация: {presentation_link}\nКонец";
        $rendered = app(OfferRenderer::class)->render($content, $offer->clinic, app(OfferService::class)->links($offer->fresh()));
        $this->assertStringNotContainsString('{presentation_link}', $rendered['telegram']);
        $template->update(['presentation_path' => null]);
        $renderedEmpty = app(OfferRenderer::class)->render($content, $offer->clinic, app(OfferService::class)->links($offer->fresh()));
        $this->assertStringNotContainsString('Презентация:', $renderedEmpty['telegram']);
    }

    public function test_whatsapp_text_renders_separately_and_falls_back_to_messenger(): void
    {
        $offer = $this->draftOffer();
        $content = $offer->templateVersion->only(OfferTemplateVersion::CONTENT_FIELDS);
        $content['messenger_text'] = 'Общий текст {offer_link}';
        $content['whatsapp_text'] = 'Текст для WhatsApp {offer_link}';
        $links = app(OfferService::class)->links($offer->fresh());

        $rendered = app(OfferRenderer::class)->render($content, $offer->clinic, $links);
        $this->assertSame('Текст для WhatsApp '.$offer->shortUrl(), $rendered['whatsapp']);

        $content['whatsapp_text'] = null;
        $fallback = app(OfferRenderer::class)->render($content, $offer->clinic, $links);
        $this->assertSame('Общий текст '.$offer->shortUrl(), $fallback['whatsapp']);
    }

    public function test_telegram_attaches_document_when_caption_fits(): void
    {
        Storage::fake('public');
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 's1', 'chat' => ['id' => '1'], 'messageIds' => ['1']], 201),
        ]);

        $offer = $this->draftOffer();
        $path = 'offers/presentations/p.pdf';
        Storage::disk('public')->put($path, '%PDF');
        $offer->templateVersion->template->update(['presentation_path' => $path, 'attach_presentation' => true]);
        $offer->refresh();

        $recipient = $this->queuedRecipient($offer, 'telegram', '@clinic');
        app(MessengerOfferSender::class)->send($recipient, null);

        Http::assertSent(function (Request $r) use ($path): bool {
            if ($r->url() !== 'https://parser.test/api/v1/telegram/messages') {
                return false;
            }
            $media = $r['media'][0] ?? null;

            return is_array($media)
                && ($media['type'] ?? '') === 'document'
                && str_contains((string) ($media['url'] ?? ''), $path);
        });
    }

    public function test_telegram_skips_attachment_when_text_over_caption_limit(): void
    {
        Storage::fake('public');
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['accounts' => [['service' => 'telegram', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/telegram/messages' => Http::response(['sentId' => 's1', 'chat' => ['id' => '1'], 'messageIds' => ['1']], 201),
        ]);

        $offer = $this->draftOffer();
        $path = 'offers/presentations/p2.pdf';
        Storage::disk('public')->put($path, '%PDF');
        $template = $offer->templateVersion->template;
        $template->update(['presentation_path' => $path, 'attach_presentation' => true]);
        $version = $offer->templateVersion;
        $content = $version->only(OfferTemplateVersion::CONTENT_FIELDS);
        $content['telegram_text'] = str_repeat('А', 900);
        $version->update($content);
        $offer->update(['snapshot' => app(OfferService::class)->snapshot($offer, $version->fresh())]);

        $recipient = $this->queuedRecipient($offer, 'telegram', '@clinic');
        app(MessengerOfferSender::class)->send($recipient, null);

        Http::assertSent(function (Request $r): bool {
            return $r->url() === 'https://parser.test/api/v1/telegram/messages' && ! isset($r['media']);
        });
        $msg = OutreachMessage::query()->where('campaign_recipient_id', $recipient->id)->first();
        $this->assertSame('caption_limit', $msg->payload['presentation_skipped'] ?? null);
    }

    public function test_max_send_uses_file_media_type(): void
    {
        Storage::fake('public');
        config(['services.parser_ai.base_url' => 'https://parser.test', 'services.parser_ai.api_key' => 'pai_test']);
        Http::fake([
            'https://parser.test/api/v1/connections' => Http::response(['max' => [['id' => 'p1', 'status' => 'authorized']]]),
            'https://parser.test/api/v1/max/profiles/p1/messages' => Http::response(['sentId' => 's1', 'chatId' => '1', 'messageIds' => ['1']], 201),
        ]);

        $offer = $this->draftOffer();
        $path = 'offers/presentations/m.pdf';
        Storage::disk('public')->put($path, '%PDF');
        $offer->templateVersion->template->update(['presentation_path' => $path, 'attach_presentation' => true]);

        $recipient = $this->queuedRecipient($offer, 'max', '+79001112233');
        app(MessengerOfferSender::class)->send($recipient, null);

        Http::assertSent(fn (Request $r) => ($r['media'][0]['type'] ?? '') === 'file');
    }

    public function test_rating_rank_shows_and_hides_by_thresholds(): void
    {
        $cityId = (int) City::query()->where('name', 'Краснодар')->value('id');
        $clinic = $this->draftOffer()->clinic;
        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->firstOrFail();
        $parsed->update(['rating' => 4.5, 'city_id' => $cityId]);

        foreach (array_merge(array_fill(0, 9, 3.0), [4.5, 4.5]) as $rating) {
            ParsedOrganization::factory()->create(['city_id' => $cityId, 'rating' => $rating]);
        }

        Cache::flush();
        $vars = app(OfferRenderer::class)->variables($clinic->fresh(), []);
        $this->assertSame('выше, чем у 75% стоматологий города', $vars['{org.rating_rank}']);

        ParsedOrganization::query()->where('city_id', $cityId)->where('id', '!=', $parsed->id)->delete();
        Cache::flush();
        $varsFew = app(OfferRenderer::class)->variables($clinic->fresh(), []);
        $this->assertSame('', $varsFew['{org.rating_rank}']);
    }

    public function test_org_views_metric_respects_threshold(): void
    {
        $offer = $this->draftOffer();
        $clinic = $offer->clinic;
        for ($i = 0; $i < 10; $i++) {
            AnalyticsEvent::query()->create([
                'event' => AnalyticsEvent::EVENT_CLINIC_VIEW,
                'meta' => ['clinic_id' => $clinic->id],
                'created_at' => now()->subDays(2),
            ]);
        }
        Cache::flush();
        $low = app(OfferRenderer::class)->variables($clinic, [])['{org.views_30d}'];
        $this->assertSame('', $low);

        for ($i = 0; $i < 25; $i++) {
            AnalyticsEvent::query()->create([
                'event' => AnalyticsEvent::EVENT_CLINIC_VIEW,
                'meta' => ['clinic_id' => $clinic->id],
                'created_at' => now()->subDays(1),
            ]);
        }
        Cache::flush();
        $high = app(OfferRenderer::class)->variables($clinic->fresh(), [])['{org.views_30d}'];
        $this->assertSame('35', $high);
    }

    public function test_offer_page_includes_presentation_prop(): void
    {
        Storage::fake('public');
        $offer = $this->draftOffer();
        $path = 'offers/presentations/show.pdf';
        Storage::disk('public')->put($path, '%PDF');
        $offer->templateVersion->template->update([
            'presentation_path' => $path,
            'presentation_size' => 2048,
        ]);

        $this->get($offer->url())->assertOk()->assertInertia(fn ($page) => $page
            ->where('presentation.url', route('offer.presentation', ['code' => $offer->short_code]))
            ->where('presentation.size', 2048));
    }

    public function test_staff_visit_does_not_count_as_offer_view(): void
    {
        $offer = $this->draftOffer();

        $this->actingAs($this->superadmin())->get($offer->url())->assertOk();
        $this->assertSame(0, (int) $offer->fresh()->views_count);

        auth()->logout();
        $this->get($offer->url())->assertOk();
        $this->assertSame(1, (int) $offer->fresh()->views_count);
    }

    private function superadmin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'superadmin', 'status' => 'active'])->save();

        return $admin;
    }

    private function draftOffer(): Offer
    {
        $parsed = ParsedOrganization::factory()->create(['city_id' => (int) City::query()->where('name', 'Краснодар')->value('id')]);
        $clinic = app(ParsedOrganizationImporter::class)->import($parsed, null, false);
        OrganizationContact::query()->create([
            'clinic_id' => $clinic->id,
            'parsed_organization_id' => $parsed->id,
            'type' => 'email',
            'value' => 'clinic'.uniqid().'@example.com',
        ]);

        return app(OfferService::class)->createFor($clinic, OfferTemplate::factory()->create());
    }

    private function queuedRecipient(Offer $offer, string $channel, string $contact): CampaignRecipient
    {
        $campaign = Campaign::query()->create([
            'offer_template_id' => $offer->templateVersion->offer_template_id,
            'name' => 'direct',
            'channels' => [$channel],
            'status' => 'direct',
            'created_by' => $this->superadmin()->id,
            'started_at' => now(),
        ]);

        return CampaignRecipient::query()->create([
            'campaign_id' => $campaign->id,
            'offer_id' => $offer->id,
            'clinic_id' => $offer->clinic_id,
            'channel' => $channel,
            'contact' => $contact,
            'status' => 'queued',
        ]);
    }
}
