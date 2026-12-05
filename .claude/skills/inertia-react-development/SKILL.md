---
name: inertia-react-development
description: Страницы Inertia 3 и React 19 МирКлиник: resources/js/pages, useForm, Link, shared props, SSR. Применять при страницах, формах и навигации. React Router не добавлять.
---

# Inertia и React

## Назначение
Клиентские страницы остаются страницами Laravel. Навигация — `<Link>` и `router` из `@inertiajs/react`.

## Когда применять
Новая страница, форма, частичная перезагрузка, prefetch, deferred props, правка `resources/js/app.tsx` и `HandleInertiaRequests`.

## Границы
Не ставить React Router, Redux и Axios. Не переименовывать props без PHP. SSR собирается `vite build --ssr` в `bootstrap/ssr`; код страницы не должен трогать `window` без проверки.

## Порядок работы
1. Найти страницу в `resources/js/pages` и тип в `resources/js/lib/types.ts`.
2. Форму делать через `useForm`, как `ReviewForm`. Ошибки сервера показывать рядом с полем из `resources/js/components/ui/Fields.tsx`.
3. Ссылки внутри сайта — `Link` / `LinkButton`. Внешние и скачивание файлов — обычный `<a>`.
4. Тяжёлый блок, если уже есть паттерн deferred в соседней странице, снабжать скелетом, а не пустым экраном.
5. Проверить `npm run typecheck` на изменённых файлах.

## Правила
Общие данные сессии приходят из `HandleInertiaRequests`. Город — cookie `city`, middleware `SetCurrentCity`. После успеха формы не стирать ввод при ошибке: `useForm` это уже умеет, не вызывать `reset` в `onError`. Частичный визит — `only`, если страница так устроена (`Pagination` на отзывах клиники).

## Ориентиры в коде
`resources/js/app.tsx`, `resources/js/pages/Clinics/Show.tsx`, `resources/js/components/ReviewForm.tsx`, `vite.config.ts`, `app/Http/Middleware/HandleInertiaRequests.php`.

## Типичные ошибки
`fetch` туда, где нужен Inertia-визит. `useEffect` для данных, которые уже в props. Обращение к `document` в рендере, из-за которого падает SSR.

## Проверки
`npx tsc --noEmit`. Страница открывается и в SSR-HTML есть основной заголовок, если контейнер SSR жив. Существующие известные ошибки типов в `Dash.tsx`, `YandexMap.tsx`, `web-push.ts` не маскировать новым `@ts-ignore`.

## Контрольный список
- [ ] Нет React Router
- [ ] Props совпадают с PHP
- [ ] Ошибки формы на русском рядом с полем
- [ ] SSR не читает `window` на первом рендере

## Связанные навыки
`design-system`, `react-component-engineering`, `accessibility-engineering`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
