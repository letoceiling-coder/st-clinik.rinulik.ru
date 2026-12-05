---
name: production-observability
description: Наблюдаемость МирКлиник: Sentry/GlitchTip, логи, health /up, ошибки очередей и SSR. Применять при логировании и алертах. Не отправлять ПД и секреты.
---

# Наблюдаемость

## Назначение
О сбое узнают по исключению и проверке здоровья, а не по жалобе пациента, и в событии нет медицинских данных.

## Когда применять
Новый `Log::`, `report()`, правка `bootstrap/app.php` exceptions, Sentry, healthcheck, failed jobs.

## Границы
Не поднимать уровень логов до debug на проде. Не слать в Sentry тело формы записи, переписку ассистента и заголовки Authorization.

## Порядок работы
1. Исключения уже уходят в Sentry через `Integration::handles` в `bootstrap/app.php`. Пользователь на проде видит страницу `Error`.
2. Проверка живости приложения — маршрут `/up`. SSR проверяет скрипт деплоя по наличию `<h1>` на главной.
3. Очередь: failed jobs и команда `SystemHealthCheck`.
4. Новое сообщение лога: код операции и класс исключения, без телефона и ключа.
5. Тревога — существующий канал здоровья (почта и MAX у суперадминов, как в `routes/console.php`), не новый бот.

## Правила
`LOG_LEVEL` на проде не debug. Трассировки Sentry по умолчанию не разгонять: поле `traces_sample_rate` в интеграции. Ошибку SSR не глушить пустым catch на клиенте так, что страница молча без контента.

## Ориентиры в коде
`bootstrap/app.php`, `config/sentry.php`, `config/logging.php`, `app/Console/Commands/SystemHealthCheck.php`, `routes/console.php`.

## Типичные ошибки
`Log::info($request->all())`. DSN в репозитории. Отключение страницы Error, чтобы «видеть стек» на проде.

## Проверки
Поиск diff на `Log::` и `request->all`. Тест, если менялся health-ответ (`SystemHealthTest`).

## Контрольный список
- [ ] В логе нет ПД и секретов
- [ ] Исключение не проглатывается
- [ ] /up не сломан
- [ ] Прод-логи не включены в debug этой правкой

## Связанные навыки
`docker-production-deployment`, `security-testing`, `medical-data-privacy`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
