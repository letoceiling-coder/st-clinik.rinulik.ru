# Как вести задачу

1. По `docs/ai/SKILLS_ARCHITECTURE.md` выбрать навыки и прочитать их `SKILL.md`.
2. Прочитать соседний контроллер, сервис, страницу и тест.
3. Сделать минимальную правку. Не менять прод.
4. Проверить только затронутое.

Быстро, после правки кода:

- PHP: `vendor/bin/pint --dirty`, затем `php artisan test --compact tests/Feature/ИмяTest.php`
- TypeScript и React: `npm run qa` (`tsc --noEmit`)
- Навыки, если менялся каталог: `php scripts/qa/validate-skills.php`

Полный прогон перед релизом, локально:

- `composer qa` — Pint по всему проекту, проверка навыков, полный `php artisan test --compact` на SQLite из `phpunit.xml`
- PostgreSQL-набор — как в `.github/workflows/deploy.yml` (CI), не вместо локального SQLite
- `npm run qa`
- `npm run build` — клиент и SSR
- `npm run test:e2e` и `npm run test:visual` при запущенном `http://127.0.0.1:8000`. Процесс `php artisan serve` должен получить `APP_URL=http://127.0.0.1:8000`: иначе `URL::forceRootUrl` отдаёт скрипты Vite на хост из `.env`, страница остаётся пустой. `.env` для этого не менять.

`composer qa` гоняет весь Pint и весь PHPUnit. Он красный, если в дереве уже есть неотформатированный PHP или падающий старый тест. Это не повод сужать команду.

В ответе перечислять команды и их код возврата. Непрогнанное так и называть.
