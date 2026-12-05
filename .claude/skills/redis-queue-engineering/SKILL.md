---
name: redis-queue-engineering
description: Очереди и планировщик МирКлиник: Redis на проде, sync в phpunit.xml, джобы app/Jobs и команды в routes/console.php. Применять при очередях, ретраях, расписании и идемпотентности.
---

# Очереди и планировщик

## Назначение
Фоновые задачи не должны списывать деньги дважды, слать одно уведомление пачкой и зависать без ретрая.

## Когда применять
Новая джоба, правка `routes/console.php`, воркер, блокировки, failed jobs.

## Границы
Не перезапускать контейнеры `st-clinik-queue` и `st-clinik-scheduler` без разрешения. Локальные тесты оставляют `QUEUE_CONNECTION=sync`.

## Порядок работы
1. Посмотреть существующую джобу того же типа (`SendBroadcastBatch`, `SendWebPushNotificationJob`, `IndexAssistantKbEntryJob`).
2. Повесить задачу на очередь, если есть сеть или рассылка. Тяжёлое не делать в HTTP-запросе.
3. Повтор безопасен: ключ идемпотентности или флаг «уже отправлено» до побочного эффекта.
4. В расписании повторить `withoutOverlapping()->onOneServer()`, как у `notifications:appointment-reminders`.
5. Падение джобы видно в failed jobs и в `SystemHealthCheck`, а не только в `storage/logs`.

## Правила
`ShouldQueue`, `--tries` и backoff как у воркера compose: `queue:work --sleep=1 --tries=3 --backoff=10 --max-time=3600`. После деплоя код уже вызывает `queue:restart`. Не слать SMS и платёж из scheduled-команды без лимита выборки (`chunkById`). Не ставить отметку «отправлено» до успешной постановки в очередь, если при ошибке нужен повтор.

## Ориентиры в коде
`routes/console.php`, `app/Jobs`, `app/Console/Commands/SendAppointmentReminders.php`, `deploy/docker-compose.yml` сервисы `queue` и `scheduler`.

## Типичные ошибки
`chunk()` при обновлении строк той же выборки. Команда без `onOneServer` на двух планировщиках. Вечный retry платежа без идемпотентного `OrderId`.

## Проверки
Feature-тест с `Queue::fake` или `Bus::fake` на факт постановки и на второй вызов, который не дублирует эффект. `Mail::fake` / `Http::fake` для провайдера.

## Контрольный список
- [ ] Повтор не создаёт вторую оплату и второе SMS
- [ ] Расписание с lock
- [ ] Тест не ходит в Redis прода
- [ ] Ошибка провайдера не помечает задачу вечно успешной

## Связанные навыки
`notifications-engineering`, `payment-engineering`, `docker-production-deployment`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
