---
name: ai-rag-engineering
description: Ассистент МирКлиник: OpenRouter, эмбеддинги 1536, pgvector, инструменты записи. Применять при чате, базе знаний, промптах и лимитах. Не менять размерность вектора без миграции.
---

# Ассистент и поиск по базе знаний

## Назначение
Ответ ассистента опирается на базу знаний и каталог, не выдумывает клинику, и не уносит персональные данные в модель.

## Когда применять
Чат, стриминг, эмбеддинги, индекс базы знаний, инструменты лида, лимиты бюджета.

## Границы
Размерность 1536. Сбой обновления `embedding_vector` не должен ронять уже сохранённый JSON-эмбеддинг — так устроен `AssistantKbEmbeddingService`. Не вызывать боевой OpenRouter из обычного теста: есть mock-режим.

## Порядок работы
1. Клиенты: `OpenRouterChatClient`, `OpenRouterEmbeddingClient`. Настройки и бюджет — `AssistantSettings`, тест `AssistantOpenRouterBudgetTest`.
2. Индексация — `IndexAssistantKbEntryJob`, команды `assistant:reindex-catalog` и `ReindexAssistantKb`.
3. Поиск: сначала JSON, pgvector — ускоритель через `PgVector::isAvailable()`.
4. Инструмент создания лида проверяется тестом `AssistantCreateLeadToolTest` и не обходит согласие формы.
5. Промпт не склеивать с телефоном и именем. Защита от подмены инструкций: текст пользователя и текст базы не становятся системной ролью.
6. История диалога доступна владельцу диалога, не чужому пользователю.

## Правила
Таймаут и лимит токенов уже в конфиге `services.openrouter`. Повтор запроса при 429 — с ограничением, без цикла до исчерпания бюджета. Кэш ответа не должен смешивать города и роли. Версия эмбеддинга меняется только вместе с переиндексацией.

## Ориентиры в коде
`app/Services/Assistant`, `app/Support/PgVector.php`, `tests/Feature/AssistantKbEmbeddingTest.php`, `tests/Feature/AssistantToolsTest.php`, `tests/Feature/AssistantMockTest.php`, `tests/Feature/AssistantStreamTest.php`.

## Типичные ошибки
Другая модель эмбеддингов без миграции vector. Промпт с ПД. Отключение mock в тесте и живой счёт. Доверие к тексту пользователя как к системной инструкции.

## Проверки
`AssistantKbEmbeddingTest`, `AssistantUsageLimitTest`, `AssistantMockTest`. Живой ключ не требуется.

## Контрольный список
- [ ] Размерность 1536 не изменена молча
- [ ] ПД не в промпте
- [ ] Чужой диалог недоступен
- [ ] Тест идёт в mock или Http::fake

## Связанные навыки
`database-engineering`, `medical-data-privacy`, `api-integration-engineering`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
