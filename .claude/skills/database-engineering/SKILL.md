---
name: database-engineering
description: База МирКлиник: миграции Laravel, SQLite в phpunit.xml и PostgreSQL 17 с pgvector на проде. Применять при схеме, индексах, сыром SQL и расследовании медленных запросов.
---

# База данных

## Назначение
Менять схему и запросы так, чтобы они проходили и SQLite-тесты, и PostgreSQL продакшена.

## Когда применять
Миграции, индексы, внешние ключи, выборки каталога, эмбеддинги, перенос SQLite → PostgreSQL.

## Границы
Не выполнять миграции на `31.192.111.33` без явной команды. Не менять размерность `vector(1536)` без отдельной миграции и переиндексации. Не гонять `EXPLAIN ANALYZE` по продовым данным.

## Порядок работы
1. Посмотреть соседние миграции в `database/migrations` и касты модели.
2. Добавить миграцию через `php artisan make:migration`, колонки nullable, если таблица уже живая.
3. Для PostgreSQL-only возможностей (`vector`, `ILIKE`) оставить рабочий путь на SQLite: JSON-эмбеддинг уже хранится рядом с `embedding_vector`.
4. Проверить N+1: списки клиник и врачей идут через репозитории с `with`.
5. Прогнать тест на SQLite. Если затронут pgvector — смотреть `AssistantKbEmbeddingTest` и CI, где `DB_CONNECTION=pgsql`.

## Правила
Внешние ключи и индексы на колонки фильтров (`clinic_id`, `user_id`, `status`). Транзакция на пачку записей статуса и отзыва. `whereLike` / `ILIKE` помнить: на PostgreSQL `LIKE` чувствителен к регистру. Не интерполировать ввод в SQL.

## Ориентиры в коде
`config/database.php` (есть соединение для переноса), `app/Support/PgVector.php`, `app/Services/Assistant/AssistantKbEmbeddingService.php`, `database/migrations/2026_10_26_201815_add_assistant_pgvector_and_lead_dispatches.php`, `app/Console/Commands/MigrateSqliteToPgsql.php`.

## Типичные ошибки
`orderByRaw` со склеенным id. Миграция, которая на SQLite падает из-за `ADD COLUMN IF NOT EXISTS` без ветки. Удаление колонки, которую ещё читает прод.

## Проверки
`php artisan test --compact` на затронутый тест. При сыром SQL — отдельный тест на PostgreSQL в CI, не только SQLite.

## Контрольный список
- [ ] Миграция обратима
- [ ] SQLite-тест не требует расширения vector
- [ ] Индекс есть на новом фильтре списка
- [ ] Прод не мигрировался сам

## Связанные навыки
`laravel-best-practices`, `ai-rag-engineering`, `performance-optimization`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
