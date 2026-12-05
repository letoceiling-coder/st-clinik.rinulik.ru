---
name: notifications-engineering
description: Уведомления МирКлиник: in-app, почта, SMS, MAX, VK, Web Push. Применять при событиях записи, рассылках и предпочтениях каналов.
---

# Уведомления

## Назначение
Сообщение уходит в разрешённые каналы, один раз, и его доставка видна по журналу, а не по надежде.

## Когда применять
Новый тип события, шаблон письма, SMS, бот, push, рассылка.

## Границы
Не слать маркетинговое сообщение тем, кто его выключил. `PLATFORM_MARKETING` по умолчанию не включает in-app так же, как сервисные события — смотреть `NotificationPreferenceService`. Не обходить стоп-лист коммерческих писем.

## Порядок работы
1. Ключ события добавить в `NotificationEvents::all()` и `label`, иначе настройка канала его не примет.
2. Отправка записи — `NotificationDispatcher`, не `Notification::send` из случайного контроллера.
3. Каналы выбирает `via()` у `AppointmentStatusNotification`: почта, MAX, VK, Web Push.
4. SMS — провайдер из настроек (`smsru`, `smsc`, `smsaero`), баланс в тесте не запрашивать у боевого API.
5. Рассылки — джобы `SendBroadcastBatch` / `SendCampaignBatch` с идемпотентностью получателя.
6. Частота: не слать второе такое же сервисное сообщение, если признак уже сохранён.

## Правила
Текст без лишних ПД. Ошибка провайдера ретраится джобой, но не создаёт вторую запись «доставлено». Письмо КП содержит отписку. Web Push — `minishlink/web-push` и `SendWebPushNotificationJob`.

## Ориентиры в коде
`app/Services/Notifications/NotificationDispatcher.php`, `app/Notifications/AppointmentStatusNotification.php`, `app/Support/NotificationEvents.php`, `tests/Feature/AppointmentNotificationTest.php`, `tests/Feature/NotificationSubscriptionTest.php`, `tests/Feature/VkCommunityNotificationTest.php`.

## Типичные ошибки
Новый event key без `all()`. Письмо мимо предпочтений. Отметка «отправлено» до успеха. SMS в тесте на реальный номер.

## Проверки
`AppointmentNotificationTest` и фейк канала. Второй вызов не дублирует отправку.

## Контрольный список
- [ ] Событие зарегистрировано
- [ ] Канал уважает предпочтение
- [ ] Повтор безопасен
- [ ] Тест не шлёт наружу

## Связанные навыки
`redis-queue-engineering`, `booking-workflow-engineering`, `medical-data-privacy`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
