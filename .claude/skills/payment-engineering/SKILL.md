---
name: payment-engineering
description: Оплаты Т-Банка в МирКлиник: Init, подпись, вебхук, GetState, возвраты. Применять при платежах, тарифах и продвижении. Переход на Success URL не означает оплату.
---

# Оплаты Т-Банка

## Назначение
Деньги двигаются только после проверки подписи и статуса у Т‑Банка, не после редиректа браузера.

## Когда применять
`TBankAcquiringService`, `PaymentWebhookController`, `PaymentService`, `PromotionService`, тарифы, возвраты.

## Границы
Не бить боевой терминал из тестов. Не отключать проверку TLS. Не логировать пароль терминала. Не проводить миграции оплат на проде без просьбы.

## Порядок работы
1. Создание платежа — `initPayment`: сумма в копейках, `OrderId`, `NotificationURL` на `payments.tbank.webhook`.
2. Подпись — `sign` / `verifyNotification`. Чужой вебхук не меняет заказ.
3. Истина по статусу — повторный запрос `GetState`, как уже сказано в коде `PromotionService` и в тексте интеграции.
4. Повторный вебхук с тем же платежом не выдаёт услугу второй раз.
5. Возврат — существующий сценарий `PaymentRefundTest`, не новый «просто update status».
6. Ошибка сертификата Минцифры лечится корнем в образе (`deploy/certs/russian_trusted_root_ca.crt`), не `verify => false`.

## Правила
Success URL и Fail URL — только возврат человека в кабинет. Кнопка «Проверить подключение» шлёт тестовый `GetState` без списания. Рекуррент и чек 54-ФЗ не выкидывать из payload, если они уже собираются.

## Ориентиры в коде
`app/Services/Payments/TBankAcquiringService.php`, `app/Services/Monetization/PaymentService.php`, `app/Services/PromotionService.php`, `config/tbank.php`, `tests/Feature/PaymentLifecycleTest.php`, `tests/Feature/PaymentRefundTest.php`, `tests/Feature/TariffSubscriptionTest.php`.

## Типичные ошибки
Считать заказ оплаченным в экшене return URL. Доверять телу вебхука без `GetState`. Повторный Init с новым OrderId при обновлении страницы.

## Проверки
Тесты жизненного цикла и возврата с `Http::fake`. Негатив: неверная подпись не меняет статус.

## Контрольный список
- [ ] Подпись проверяется
- [ ] GetState подтверждает статус
- [ ] Повтор вебхука идемпотентен
- [ ] TLS не отключён

## Связанные навыки
`integration-contract-testing`, `api-integration-engineering`, `security-testing`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
