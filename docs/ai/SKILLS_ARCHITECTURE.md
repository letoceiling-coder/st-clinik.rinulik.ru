# Как выбираются навыки

Каталог один: `.claude/skills/<имя>/SKILL.md`. Для Cursor тот же каталог подключён как `.cursor/skills` (junction). `boost.json` список навыков пустой: туда нельзя класть эти имена, иначе `boost:update` попытается скачать официальные пакеты Laravel и затрёт каталог.

Агент читает frontmatter `description` и берёт 2–4 навыка. Остальные не открывать.

| Задача | Навыки |
|---|---|
| Главная, карточка, вёрстка | `inertia-react-development`, `design-system`, `react-component-engineering`, `responsive-mobile-ux`, `accessibility-engineering` |
| Регистрация и вход | `laravel-best-practices`, `authentication-authorization`, `medical-forms`, `security-testing`, `testing-best-practices` |
| Медленный или неверный SQL | `database-engineering`, `performance-optimization`, `testing-best-practices` |
| Оплата | `payment-engineering`, `integration-contract-testing`, `security-testing` |
| Запись и заявка | `booking-workflow-engineering`, `medical-forms`, `notifications-engineering` |
| Каталог, поиск, карта | `clinic-catalog-engineering`, `interactive-ui-engineering`, `performance-optimization` |
| Ассистент | `ai-rag-engineering`, `medical-data-privacy`, `database-engineering` |
| Письмо, SMS, бот | `notifications-engineering`, `redis-queue-engineering`, `integration-contract-testing` |
| Падение бага | `bug-hunting-and-fixing`, `qa-test-strategy` и навык модуля |
| Деплой и Docker | `docker-production-deployment`, `production-observability` |
| Неясный стиль | `infer-conventions`, `mirklinik-architecture` |

Общие запреты (прод, секреты, эталоны скриншотов) не копируются в каждый навык целиком: они в `CLAUDE.md`, `.cursor/rules/engineering-system.mdc` и короткой врезке в конце каждого `SKILL.md`.

Проверка, что набор цел: `php scripts/qa/validate-skills.php`. Её же запускает CI до тестов и деплоя.
