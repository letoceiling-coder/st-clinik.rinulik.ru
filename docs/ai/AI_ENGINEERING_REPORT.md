# Отчёт: инженерная система навыков МирКлиник

Дата проверки: 2026-11-21. Прод `94.154.11.18` этой работой не изменялся: не было SSH, scp, миграций, перезапуска контейнеров и деплоя.

## 1. Навыки

30 каталогов, у каждого один `SKILL.md` с frontmatter `name` / `description`. Пустых `references/` нет. Общая проверка — `scripts/qa/validate-skills.php` (ровно эти 30 имён, заголовки, тело от 800 символов).

| Навык | Путь |
|---|---|
| laravel-best-practices | `.claude/skills/laravel-best-practices/SKILL.md` |
| mirklinik-architecture | `.claude/skills/mirklinik-architecture/SKILL.md` |
| database-engineering | `.claude/skills/database-engineering/SKILL.md` |
| redis-queue-engineering | `.claude/skills/redis-queue-engineering/SKILL.md` |
| api-integration-engineering | `.claude/skills/api-integration-engineering/SKILL.md` |
| inertia-react-development | `.claude/skills/inertia-react-development/SKILL.md` |
| design-system | `.claude/skills/design-system/SKILL.md` |
| react-component-engineering | `.claude/skills/react-component-engineering/SKILL.md` |
| responsive-mobile-ux | `.claude/skills/responsive-mobile-ux/SKILL.md` |
| interactive-ui-engineering | `.claude/skills/interactive-ui-engineering/SKILL.md` |
| testing-best-practices | `.claude/skills/testing-best-practices/SKILL.md` |
| qa-test-strategy | `.claude/skills/qa-test-strategy/SKILL.md` |
| playwright-e2e-testing | `.claude/skills/playwright-e2e-testing/SKILL.md` |
| visual-regression-testing | `.claude/skills/visual-regression-testing/SKILL.md` |
| bug-hunting-and-fixing | `.claude/skills/bug-hunting-and-fixing/SKILL.md` |
| integration-contract-testing | `.claude/skills/integration-contract-testing/SKILL.md` |
| security-testing | `.claude/skills/security-testing/SKILL.md` |
| medical-data-privacy | `.claude/skills/medical-data-privacy/SKILL.md` |
| medical-forms | `.claude/skills/medical-forms/SKILL.md` |
| authentication-authorization | `.claude/skills/authentication-authorization/SKILL.md` |
| clinic-catalog-engineering | `.claude/skills/clinic-catalog-engineering/SKILL.md` |
| booking-workflow-engineering | `.claude/skills/booking-workflow-engineering/SKILL.md` |
| payment-engineering | `.claude/skills/payment-engineering/SKILL.md` |
| ai-rag-engineering | `.claude/skills/ai-rag-engineering/SKILL.md` |
| notifications-engineering | `.claude/skills/notifications-engineering/SKILL.md` |
| performance-optimization | `.claude/skills/performance-optimization/SKILL.md` |
| docker-production-deployment | `.claude/skills/docker-production-deployment/SKILL.md` |
| production-observability | `.claude/skills/production-observability/SKILL.md` |
| accessibility-engineering | `.claude/skills/accessibility-engineering/SKILL.md` |
| infer-conventions | `.claude/skills/infer-conventions/SKILL.md` |

`php scripts/qa/validate-skills.php` → `Skills OK: 30`.

Cursor читает тот же каталог: `.cursor/skills` — junction на `.claude/skills`. `boost.json` оставлен с пустым `skills`, чтобы `boost:update` не скачал чужие пакеты поверх этих файлов.

## 2. Выбор навыков

Агент берёт 2–4 навыка по `description`, не весь каталог. Таблица задач — `docs/ai/SKILLS_ARCHITECTURE.md`.

Проверено на этой задаче: падение смоук-теста разобрано навыком `playwright-e2e-testing`. Причина оказалась в `URL::forceRootUrl(config('app.url'))` в `AppServiceProvider`: при `APP_URL` из `.env` скрипты Vite уходили на `https://st-clinik.rinulik.ru`, `#app` оставался пустым. Исправление — `APP_URL=http://127.0.0.1:8000` только у процесса `php artisan serve`, без правки `.env` и без прод-URL.

## 3. Новые проверки

- `scripts/qa/validate-skills.php` — структура навыков.
- `tests/playwright/e2e/public.spec.ts` — три сценария: главная, `/login`, `/moskva/clinics`. Падение сети ≥500 и `pageerror` валят тест. Trace и screenshot пишутся при падении (`playwright.config.ts`).
- Новых PHPUnit-тестов нет.

## 4. PHPUnit

`php artisan test --compact tests/Feature/TzPageTest.php` — 1 тест, 17 assertions, успешно.

Полный набор и `composer qa` не запускались. `composer qa` включает `pint --test` по всему дереву и весь PHPUnit; в рабочей копии уже есть незакоммиченный PHP (заявки на отзыв и календарь), прогон всего дерева смешал бы его с этой задачей.

## 5. TypeScript

`npx tsc --noEmit` — код 1. Ошибки только в трёх файлах, они были до этой системы и в CI помечены `continue-on-error`:

- `resources/js/components/Dash.tsx` — `row.props` / `cell.props` типа `unknown` (TS18046).
- `resources/js/components/YandexMap.tsx` — у `Map` нет `controls` и `container` (TS2339).
- `resources/js/lib/web-push.ts` — `Uint8Array` не совпадает с `BufferSource` (TS2322).

## 6. Vite и SSR

`npm run build` в этой задаче завершился с кодом 0: Vite 8.3.2, клиент и `bootstrap/ssr`. Предупреждение `SOURCEMAP_BROKEN` от `@inertiajs/vite` сборку не остановило. После правки только смоук-теста сборку заново не гонял.

## 7. Playwright

`npm run test:e2e` (`--project=1280`) после локального `php artisan serve` с `APP_URL=http://127.0.0.1:8000`:

```text
3 passed (43.3s)
```

До этого тот же набор падал трижды по разным причинам, все локальные:

1. Не был установлен Chromium. Поставлен `npx playwright install chromium` (Chrome for Testing 153).
2. Сервер не слушал `127.0.0.1:8000` — `ERR_CONNECTION_REFUSED`. На прод URL не переключал: конфиг это запрещает без `PLAYWRIGHT_ALLOW_REMOTE=1`.
3. Сервер отвечал 200, но страница была белой: ассеты указывали на чужой хост. Плюс `h1` главной имеет класс `visually-hidden`, `toBeVisible` его не принимает. Утверждения смоука сверены с `Home.tsx` и `Auth/Login.tsx`.

## 8. Визуальные проверки

`npm run test:visual` не запускался.

`tests/playwright/visual.spec.ts` не сравнивает эталон. Он ждёт `networkidle`, проверяет горизонтальное переполнение и каждый раз пишет PNG в `tests/playwright/screenshots`. Яндекс.Карты и метрика держат соединения, поэтому `networkidle` здесь ненадёжен. Пиксельный baseline не вводился: обновлять эталоны, чтобы тест стал зелёным, нельзя, а локальная база — не фикстура.

Команда `test:visual:update` есть и не использовалась.

## 9. Найденные ошибки

- Смоук не видел интерфейс, пока Vite смотрел на `APP_URL` из `.env`.
- Заголовок главной скрыт для зрячих (`visually-hidden`).
- Пять ошибок `tsc` в `Dash.tsx`, `YandexMap.tsx`, `web-push.ts`.
- Визуальный spec не является регрессией по пикселям.

Логика заявок на отзыв и ICS в незакоммиченных файлах в этот отчёт не входит: её разбирали раньше и здесь не меняли.

## 10. Что исправлено в этой задаче

- Смоук-тест смотрит видимый текст главной и заголовок «Вход».
- В навыке Playwright и в `docs/ai/DEVELOPMENT_WORKFLOW.md` записано, что локальному `artisan serve` нужен `APP_URL=http://127.0.0.1:8000`.
- Ошибки типов не заглушались.

## 11. Что осталось

- `tsc` не зелёный; CI его не блокирует.
- Playwright не стоит в воротах деплоя.
- Визуальный spec не хранит управляемый эталон.
- Полный PHPUnit и `composer qa` не прогнаны.
- В локальном HTML имя приложения приходит с битой кодировкой из окружения. Код страниц это не чинил.

## 12. CI

В `.github/workflows/deploy.yml` после `composer install` добавлен шаг `Validate AI skills` (`php scripts/qa/validate-skills.php`) до `pint --test`. Job `deploy` по-прежнему `needs: tests` и только на `push`. Механизм деплоя по SSH не менялся. `tsc` оставлен `continue-on-error`. Playwright в workflow нет. Branch protection не трогал.

## 13. Как пользоваться

1. Задачу сопоставить с таблицей в `docs/ai/SKILLS_ARCHITECTURE.md` и открыть 2–4 `SKILL.md`.
2. Правила агента: `CLAUDE.md` и `.cursor/rules/engineering-system.mdc`. Деплой только по явной команде: `.cursor/rules/deploy-after-changes.mdc`.
3. После PHP: `vendor/bin/pint --dirty` и узкий `php artisan test --compact`.
4. После TypeScript: `npm run qa`.
5. Перед релизом локально: `composer qa`, `npm run build`, при стенде — `npm run test:e2e`.
6. Стенд: `APP_URL=http://127.0.0.1:8000 php artisan serve --host=127.0.0.1 --port=8000`. Файл `.env` не переписывать.

## 14. Прод

Эта система навыков, документы, смоук и правки CI лежат только в локальной копии. На `94.154.11.18` в рамках этой задачи ничего не выкладывалось.
