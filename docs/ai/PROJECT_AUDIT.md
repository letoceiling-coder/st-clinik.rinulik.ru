# Аудит проекта «МирКлиник»

Дата фиксации: 2026-11-21. Источник — репозиторий, не продакшен. Сервер `94.154.11.18` этим аудитом не изменялся.

## Текущее состояние

Публичный сайт — `https://mirklinik.ru`. Код — Laravel 13.34, PHP 8.3, Inertia Laravel 3.5 и React 19. Страницы живут в `resources/js/pages`, маршруты — в `routes/web.php` и `routes/api.php`. Отдельного React Router нет.

Локально `phpunit.xml` поднимает SQLite `:memory:`, очередь `sync`, кэш и сессии `array`, почту `array`. На проде Docker Compose (`deploy/docker-compose.yml`): PHP-FPM, nginx 1.27, PostgreSQL 17 + pgvector, Redis 7, queue, scheduler, SSR на Node 22. Очереди и кэш продакшена — Redis. Домен и SSH: `94.154.11.18:2222`, каталог `/opt/st-clinik`.

Модули бэкенда — каталоги `app/Services`: Admin, Analytics, Assistant, Auth, Broadcasts, Cabinet, Clinics, Integrations, Leads, Max, Monetization, Notifications, Offers, Organization, Parser, Payments, System, Vk. Репозитории каталога — `app/Repositories`. Политика одна: `app/Policies/OrganizationPolicy.php`. Доступ к админке и кабинету режут middleware `perm`, `clinic.owner`, `cabinet.ability` (`bootstrap/app.php`).

Интерфейс — свои CSS (`resources/css/tokens.css` и соседние файлы), компоненты `resources/js/components/ui/` (Button, Fields, Overlay, Misc, FileDropzone). Шрифт Geist. Галереи — Swiper, обрезка фото — Cropper.js, карты — Яндекс.Карты. Tailwind и Bootstrap не подключены.

Интеграции настраиваются в админке через `config/integrations.php` и `App\Services\Integrations\IntegrationChecker`: Т‑Банк, Яндекс ID, VK ID, бот MAX, сообщество VK, две почты, SMS (SMS.ru, SMSC.ru, SMS Aero), Web Push, парсер, OpenRouter, Яндекс.Карты, Метрика, S3-бэкапы, Sentry/GlitchTip.

Тесты: около 60 feature-классов в `tests/Feature`, PHPUnit 12. CI — `.github/workflows/deploy.yml`: Pint, `tsc` (не блокирует деплой), Vite build, PHPUnit на PostgreSQL, затем SSH-деплой. Playwright (`tests/playwright/visual.spec.ts`) снимает экраны и проверяет горизонтальный overflow, но не сравнивает эталоны через `toHaveScreenshot`.

## Риски

- Правило агента `.cursor/rules/deploy-after-changes.mdc` требовало выкладку на прод после каждой правки. Это конфликтует с запретом менять прод без явного разрешения. Правило переписано вместе с системой навыков.
- Playwright по умолчанию смотрел на `https://st-clinik.rinulik.ru`. Для автоматических прогонов базой должен быть локальный стенд.
- Вебхуки Т‑Банка, MAX, VK и отписка исключены из CSRF (`bootstrap/app.php`). Подпись Т‑Банка проверяется в `TBankAcquiringService::verifyNotification`. Ослаблять эту проверку нельзя.
- Подписанные ссылки записи (`appointments.show`) открывают страницу без входа и отдают имя и телефон пациента (`BookingController::payload`). Файл календаря из незакоммиченной правки вкладывает эту ссылку в `.ics`.
- Корень Минцифры добавлен в `deploy/Dockerfile` и `deploy/certs/`, иначе PHP не доверяет `securepay.tinkoff.ru`.

## Пробелы в тестах

- PHPUnit по умолчанию идёт на SQLite. Ветки pgvector (`AssistantKbEmbeddingService`, `App\Support\PgVector`) на SQLite не исполняются. CI гоняет PostgreSQL, локальный `composer test` — нет.
- Нет браузерных сценариев записи, входа и кабинета. Визуальный spec только пишет PNG и проверяет overflow.
- `npx tsc --noEmit` в CI помечен `continue-on-error` из‑за старых ошибок в `Dash.tsx`, `YandexMap.tsx`, `web-push.ts`.
- Незакоммиченные `SendReviewRequests` и маршрут `.ics` не покрыты тестами. Команда шлёт отзыв только при статусе записи `completed`, форма отзыва не читает `review_prefill`.

## Безопасность

- Секреты интеграций шифруются в `integration_settings` (`config/integrations.php`, флаг `secret`). В логи и Sentry их писать нельзя.
- Формы записи, заявок и отзывов требуют `consent` и проходят `SensitiveTextGuard`. Отзыв — один на клинику за 30 дней (`ReviewService`).
- Роли админки проверяются тестами `AdminRolesAccessTest`, кабинет — `CabinetRoleAccessTest`. Новые действия с чужой клиникой должны повторять `ownedBy` / `RequireCabinetAbility`, а не только `auth`.
- Загрузка файлов идёт через `FileDropzone` и правила валидации соседних контроллеров. Новый upload без ограничения типа и размера — дыра.

## Архитектура

- Контроллеры тонкие не везде: часть сценариев живёт в сервисах (`AppointmentBookingService`, `ReviewService`, `PromotionService`, `PaymentService`), часть — в контроллерах кабинета. Новый код класть в существующий сервис модуля, не заводить второй слой «Actions», пока в проекте его нет.
- Уведомления записей идут через `NotificationDispatcher` и `AppointmentStatusNotification` (очередь, каналы email / MAX / VK / Web Push / in-app). Предпочтения — `NotificationPreferenceService`. Новый тип события добавляется в `NotificationEvents::all()`.
- Парсер не создаёт опубликованные клиники сам: задачи в `ParserTaskService`, импорт — отдельные команды и джобы. Правки клиники из кабинета публикуются только после модерации.

## Интерфейс

- Токены: слоновая кость `#f5f4f0`, текст `#151613`, акцент `#caf65a`, радиусы 12–24 и pill, шкала `--space-1`…`--space-16`, контейнер 1280px. Тёмной темы в `:root` нет — не добавлять её попутно.
- Набор UI уже закрывает кнопки, поля, оверлеи, тосты и бейджи. Новые кнопки и инпуты не писать сырым CSS в странице.
- Мобильная вёрстка проверяется ширинами в `playwright.config.ts`. Отдельной mobile-навигации в виде отдельной библиотеки нет: это те же страницы и `layout.css`.

## Что улучшать дальше

1. Довести браузерные тесты до локального стенда с фиктивными пользователями и сравнением скриншотов только после осознанного обновления эталона.
2. Покрыть тестом статусы оплаты Т‑Банка и отказ при неверной подписи вебхука (часть уже есть в `PaymentLifecycleTest` и `PaymentRefundTest` — расширять их, не плодить третий набор).
3. Связать просьбу об отзыве со статусом визита и формой `ReviewForm`, не обещая предзаполнение, пока prop не читается.
4. Снять `continue-on-error` с `tsc`, когда старые ошибки типов будут закрыты.
