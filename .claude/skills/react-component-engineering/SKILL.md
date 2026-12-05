---
name: react-component-engineering
description: Компоненты интерфейса МирКлиник в resources/js/components/ui. Применять, когда нужна кнопка, поле, модалка, тост, таблица или пустое состояние. Сначала искать существующий компонент.
---

# Компоненты интерфейса

## Назначение
Собирать экран из `Button`, `Fields`, `Overlay`, `Misc`, `FileDropzone`, а не из новой копии.

## Когда применять
Форма, диалог, список, пустое и ошибочное состояние, таблица кабинета, пагинация.

## Границы
Не публиковать вторую библиотеку компонентов. Не тащить MUI, Radix и Headless UI без согласованной замены. SSR: без обязательного `window` в теле компонента.

## Порядок работы
1. Просмотреть `resources/js/components/ui/` и `resources/js/components/`.
2. Если хватает `Button`, `TextField`, `SelectField`, `Check`, `Alert`, `StatusBadge`, `PageHead` — использовать их.
3. Новый компонент класть рядом, с типами props, и подключать токены.
4. Состояния: default, hover, focus-visible, disabled, loading, error, empty.
5. Для модалок смотреть `Overlay.tsx` и `resources/js/lib/dialog.ts`.

## Правила
Кнопка отправки блокируется на `form.processing`. Ошибка — `field__error` с `role="alert"`. Иконки — существующий `Icon`. Таблицы кабинета на узком экране не должны требовать только горизонтальный скролл без подписи. Пагинация отзывов уже есть, её не копировать.

## Ориентиры в коде
`resources/js/components/ui/Button.tsx`, `Fields.tsx`, `Overlay.tsx`, `Misc.tsx`, `FileDropzone.tsx`, `resources/js/components/Dash.tsx` (`StatusBadge`, `PageHead`).

## Типичные ошибки
Свой `<button className="green">`. Модалка без закрытия по Escape. Чекбокс согласия, отмеченный по умолчанию.

## Проверки
Typecheck. Клавиатура: Tab доходит до действия, фокус виден. На 360px блок не вылезает.

## Контрольный список
- [ ] Существующий компонент не сдублирован
- [ ] Props типизированы
- [ ] Disabled и loading есть у отправки
- [ ] Фокус видимый

## Связанные навыки
`design-system`, `inertia-react-development`, `accessibility-engineering`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
