---
name: api-integration-engineering
description: Внешние API МирКлиник: Т-Банк, SMS, SMTP, Яндекс, VK, MAX, парсер, OpenRouter, S3. Применять при HTTP-клиентах, ключах интеграций и обработке ответов.
---

# Внешние API

## Назначение
Ходить во внешние сервисы с таймаутом, без секретов в логах и без платных вызовов из обычных тестов.

## Когда применять
Новый клиент, правка `IntegrationChecker`, вебхук, ключ в `config/integrations.php`.

## Границы
Ключи живут в `integration_settings` (секретные поля шифруются) и переопределяют config. Не читать прод-`.env`. Не вызывать боевой SMS, эквайринг и OpenRouter из PHPUnit.

## Порядок работы
1. Найти группу в `config/integrations.php` и клиент в `app/Services`.
2. Повторить `Http::timeout` / `acceptJson`. Для Т‑Банка — `TBankAcquiringService`, для парсера — `ParserOrganizationsClient`, для эмбеддингов — `OpenRouterEmbeddingClient`.
3. Ответ проверять по контракту (код, `Success`, обязательные поля), не по подстроке HTML.
4. Ошибку сети превратить в понятный статус проверки, как `IntegrationChecker` делает с `ConnectionException`.
5. Тест — `Http::fake` на конкретный хост.

## Правила
Таймаут обязателен. Повтор только для идемпотентных GET и безопасных операций; платёж и SMS не ретраить вслепую. Circuit breaker имеет смысл у парсера и OpenRouter, если сбой уже роняет страницу: не добавлять его «на всякий случай» в платёж. В лог писать код ответа и id операции, не пароль терминала и не тело с ПД.

## Ориентиры в коде
`app/Services/Integrations/IntegrationChecker.php`, `app/Services/Payments/TBankAcquiringService.php`, `app/Services/Parser/ParserOrganizationsClient.php`, `app/Services/Assistant/OpenRouterChatClient.php`, `config/services.php`.

## Типичные ошибки
`verify => false` у Т‑Банка. Секрет в `report()`. Бесконечный retry `Init`. Подмена базового URL на прод в тесте.

## Проверки
`tests/Feature/IntegrationSettingsTest.php` и узкий тест клиента с `Http::fake`. Убедиться, что фейк перехватывает URL и живой хост не вызывается (`Http::assertNothingSent` в негативных ветках).

## Контрольный список
- [ ] Таймаут есть
- [ ] Секрет не логируется
- [ ] Тест на отказ сети и на кривой JSON
- [ ] Боевой ключ не нужен для зелёного прогона

## Связанные навыки
`integration-contract-testing`, `payment-engineering`, `security-testing`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
