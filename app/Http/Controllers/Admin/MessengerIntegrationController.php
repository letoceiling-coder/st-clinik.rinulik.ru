<?php

namespace App\Http\Controllers\Admin;

use App\Services\IntegrationSettings;
use App\Services\Offers\OutreachRateGuard;
use App\Services\Parser\ParserMessengerClient;
use App\Services\Parser\ParserMessengerException;
use Illuminate\Http\RedirectResponse;
use Inertia\Response;
use RuntimeException;

class MessengerIntegrationController extends AdminController
{
    public function index(ParserMessengerClient $client, OutreachRateGuard $guard): Response
    {
        $webhookSecretOk = filled(config('services.parser_ai.webhook_secret'));

        $accounts = [];
        $webhook = null;
        $maxProfiles = [];
        $vkProfiles = [];
        $error = null;

        if ($client->configured()) {
            try {
                $connections = $client->connections();
                $accounts = $this->flattenAccounts($connections);
                $webhook = $client->webhook()['webhook'] ?? null;
                $maxProfiles = $client->maxProfiles()['profiles'] ?? [];
                $vkProfiles = $client->vkProfiles()['profiles'] ?? [];
                foreach ($maxProfiles as $profile) {
                    if (is_array($profile) && isset($profile['limits']['sentToday'], $profile['limits']['dailyLimit'])) {
                        $guard->applyParserDaily('send', 'max', (int) $profile['limits']['sentToday'], (int) $profile['limits']['dailyLimit']);
                        break;
                    }
                }
                foreach ($vkProfiles as $profile) {
                    if (is_array($profile) && isset($profile['limits']['sentToday'], $profile['limits']['dailyMessages'])) {
                        $guard->applyParserDaily('send', 'vk', (int) $profile['limits']['sentToday'], (int) $profile['limits']['dailyMessages']);
                        break;
                    }
                }
            } catch (ParserMessengerException|\Throwable $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = 'Укажите URL и API-ключ парсера в интеграции «Парсер организаций».';
        }

        return $this->render('Admin/Messengers', 'Мессенджеры парсера', [
            'configured' => $client->configured(),
            'error' => $error,
            'accounts' => $accounts,
            'max_profiles' => $maxProfiles,
            'vk_profiles' => $vkProfiles,
            'webhook' => $webhook,
            'webhook_secret_saved' => $webhookSecretOk,
            'webhook_url' => url('/webhooks/parser'),
            'rate_status' => $guard->status(),
        ]);
    }

    public function connectLink(ParserMessengerClient $client): RedirectResponse
    {
        if (! $client->configured()) {
            return back()->withErrors(['parser' => 'Парсер не настроен.']);
        }
        try {
            $result = $client->createConnectLink('МирКлиник', 24);
            $url = (string) ($result['url'] ?? '');

            return back()->with('success', $url !== '' ? "Ссылка подключения (24 ч): {$url}" : 'Ссылка создана.');
        } catch (ParserMessengerException|\Throwable $e) {
            return back()->withErrors(['parser' => $e->getMessage()]);
        }
    }

    public function enableWebhook(ParserMessengerClient $client, IntegrationSettings $settings): RedirectResponse
    {
        if (! $client->configured()) {
            return back()->withErrors(['parser' => 'Парсер не настроен.']);
        }
        try {
            $result = $client->putWebhook(url('/webhooks/parser'), true, null, ParserMessengerClient::WEBHOOK_EVENTS);
            $secret = (string) ($result['secret'] ?? ($result['webhook']['secret'] ?? ''));
            if ($secret === '') {
                throw new RuntimeException('Секрет вебхука не получен от парсера.');
            }
            $settings->put('parser', 'webhook_secret', $secret);

            return back()->with('success', 'Приём ответов включён, секрет сохранён.');
        } catch (ParserMessengerException|\Throwable $e) {
            return back()->withErrors(['parser' => $e->getMessage()]);
        }
    }

    public function testWebhook(ParserMessengerClient $client): RedirectResponse
    {
        if (! $client->configured()) {
            return back()->withErrors(['parser' => 'Парсер не настроен.']);
        }
        try {
            $result = $client->testWebhook();

            return back()->with('success', 'Проверка вебхука: '.json_encode($result, JSON_UNESCAPED_UNICODE));
        } catch (ParserMessengerException|\Throwable $e) {
            return back()->withErrors(['parser' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $connections
     * @return list<array<string, mixed>>
     */
    private function flattenAccounts(array $connections): array
    {
        // `accounts` уже содержит все сервисы; разбивка по сервисам — только если его нет.
        $accounts = array_values(array_filter((array) ($connections['accounts'] ?? []), 'is_array'));
        if ($accounts !== []) {
            return $accounts;
        }

        $rows = [];
        foreach (['telegram', 'max'] as $key) {
            foreach ((array) ($connections[$key] ?? []) as $item) {
                if (is_array($item)) {
                    $rows[] = $item;
                }
            }
        }
        $vk = $connections['vk'] ?? [];
        if (is_array($vk)) {
            foreach ((array) ($vk['profiles'] ?? []) as $item) {
                if (is_array($item)) {
                    $rows[] = array_merge($item, ['service' => 'vk']);
                }
            }
        }

        return $rows;
    }
}
