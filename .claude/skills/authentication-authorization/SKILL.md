---
name: authentication-authorization
description: Вход и права МирКлиник: сессии Laravel, Яндекс ID, VK ID, MAX, роли админки и способности кабинета. Применять при auth, policies, middleware perm и привязке соцаккаунтов.
---

# Вход и права

## Назначение
Понимать, кто вошёл и что ему можно, не смешивая пациентский кабинет, кабинет клиники и админку.

## Когда применять
Логин, OAuth, привязка соцсети, роли, новый раздел `/admin` или `/clinic-cabinet`.

## Границы
Не выдавать права по email из OAuth без существующей проверки. Не хранить пароль соцсети. Не расширять демо-вход на прод.

## Порядок работы
1. Пациент: `routes` группы `auth`, редирект гостя на `login`, пользователя на `account.overview` (`bootstrap/app.php`).
2. Яндекс — `YandexOAuthController` и Socialite. VK — `VkOAuthController`. Привязка — `SocialLinkController`. MAX mini app — middleware `PrepareMaxMiniAppSession`.
3. Админка — middleware `perm`. Кабинет клиники — `clinic.owner` и `cabinet.ability`. Организация — `OrganizationPolicy`.
4. Новый раздел копирует алиас middleware соседнего маршрута, а не самодельную проверку роли в каждом методе.
5. Тест от имени роли без права ждёт 403.

## Правила
Сессия — драйвер из env (на проде Redis, в тесте array). `EnsureActiveUser` уже режет заблокированных. Связка аккаунтов не должна прикреплять VK к чужому пользователю по одному id без подтверждения, если текущий код этого не делает — не ослаблять.

## Ориентиры в коде
`app/Http/Controllers/Auth`, `app/Policies/OrganizationPolicy.php`, `app/Http/Middleware/RequirePermission.php`, `tests/Feature/AuthAccountTest.php`, `tests/Feature/AdminRolesAccessTest.php`.

## Типичные ошибки
Скрыть кнопку в React и оставить маршрут открытым. Проверять роль строкой в JS. Общий аккаунт демо в боевом сценарии.

## Проверки
`AuthAccountTest` и тест доступа кабинета/админки для затронутого маршрута.

## Контрольный список
- [ ] Маршрут закрыт middleware, не только кнопкой
- [ ] Чужая роль получает 403
- [ ] OAuth-тест с Http::fake
- [ ] Блокировка пользователя не обойдена

## Связанные навыки
`security-testing`, `laravel-best-practices`, `medical-data-privacy`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
