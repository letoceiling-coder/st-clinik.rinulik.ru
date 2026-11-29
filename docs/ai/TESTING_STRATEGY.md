# Проверки

## Что уже есть

`phpunit.xml` ставит SQLite в памяти, очередь `sync`, почту `array`. Feature-тесты лежат в `tests/Feature` и уже закрывают запись, оплату, роли, парсер, ассистента, уведомления. CI на pull request и push повторяет Pint, сборку Vite и PHPUnit на PostgreSQL 17 с pgvector, затем при push деплоит. `tsc` в CI не блокирует деплой: в репозитории заранее отмечены старые ошибки `Dash.tsx`, `YandexMap.tsx`, `web-push.ts`.

Playwright: `tests/playwright/visual.spec.ts` обходит главную, поиск, клиники, врачей, направления и логин на наборе ширин и проверяет горизонтальный overflow. Попиксельного сравнения нет, PNG пишутся в `tests/playwright/screenshots`. `tests/playwright/e2e/public.spec.ts` открывает главную, логин и `/moskva/clinics` и падает на 5xx и `pageerror`.

## Как выбирать

- Права, деньги, статус записи, отзыв — feature-тест, не браузер.
- Вёрстка и навигация — Playwright на локальном стенде.
- Договор с Т‑Банком, SMS, OpenRouter — `Http::fake`, без боевого ключа.
- pgvector — не считать покрытым SQLite-прогоном. Смотреть CI и `AssistantKbEmbeddingTest`.

## Чего нет

Нет браузерного сценария оплаты, входа под демо-пользователем и кабинета. Нет `toHaveScreenshot`. Эти дыры не закрыты пустым spec, чтобы не создавать видимость регрессии.

Эталонные картинки не обновлять командой `--update-snapshots`, пока отличие не разобрано. Скрипт `npm run test:visual:update` для этого существует и сам по себе ничего не запускает.
