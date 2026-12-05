---
name: integration-contract-testing
description: Контрактные тесты интеграций МирКлиник через Http::fake и sandbox. Применять при Т-Банке, SMS, почте, OAuth, парсере, OpenRouter, Web Push, S3 и вебхуках.
---

# Контракты интеграций

## Назначение
Закрепить форму запроса и реакцию на ответ провайдера без сети и без денег.

## Когда применять
Правка клиента, вебхука, подписи, разбора статуса.

## Границы
Обычный прогон не открывает `securepay.tinkoff.ru`, SMS-шлюзы, OpenRouter и S3. Исключение — ручная кнопка «Проверить подключение» в админке, её нажимает человек.

## Порядок работы
1. Взять существующий тест: `PaymentLifecycleTest`, `PaymentRefundTest`, `IntegrationSettingsTest`, `MaxWebhookSyncTest`, `ParserOrganizationsTest`, `AssistantKbEmbeddingTest`.
2. Зафиксировать URL, метод и обязательные поля (`TerminalKey`, `Token`, `NotificationURL`).
3. Ответ успеха и ответ `Success: false` — два фейка.
4. Для вебхука подделать подпись и ждать отказ. Настоящую схему подписи читать в `TBankAcquiringService::verifyNotification`.
5. Убедиться, что `Http::assertNothingSent` там, где вызова быть не должно (пустой ключ, выключенный канал).

## Правила
Не проверять контракт по живому балансу SMS. Не хранить в тесте реальный DSN Sentry. Идемпотентность вебхука: второй одинаковый запрос не создаёт вторую услугу — смотреть, как это уже сделано в оплате, и расширять тот тест.

## Ориентиры в коде
`tests/Feature/PaymentLifecycleTest.php`, `tests/Feature/IntegrationSettingsTest.php`, `app/Http/Controllers/PaymentWebhookController.php`.

## Типичные ошибки
Ассерт «пришёл 200» без сверки, что заказ не стал оплаченным при битой подписи. Фейк на `*` слишком широкий и прячет лишний вызов.

## Проверки
Узкий PHPUnit с `Http::fake`. В выводе теста нет сетевых ошибок.

## Контрольный список
- [ ] Успех и отказ разобраны
- [ ] Подпись вебхука проверяется
- [ ] Повтор не дублирует услугу
- [ ] Сеть не используется

## Связанные навыки
`api-integration-engineering`, `payment-engineering`, `security-testing`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
