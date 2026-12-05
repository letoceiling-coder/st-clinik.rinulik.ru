---
name: clinic-catalog-engineering
description: Каталог клиник МирКлиник: поиск, фильтры, город, карточка, карта, SEO. Применять при Clinics, Doctors, Search, Collections и репозиториях каталога.
---

# Каталог

## Назначение
Выдача клиник и врачей остаётся быстрой, городской и согласованной с URL.

## Когда применять
Список, фильтр, сортировка, карточка, карта, направление, подборка, sitemap.

## Границы
Не публиковать неопубликованную клинику в каталог. Превью сотрудника — уже есть у `ClinicController` и не индексируется. Не ломать SEO-URL.

## Порядок работы
1. Смотреть `CatalogController`, `ClinicController`, `DoctorController`, `SearchController`, репозитории `app/Repositories`.
2. Фильтр, который меняет выдачу, отражать в query, чтобы ссылка открывала то же.
3. Город задаёт `SetCurrentCity` и префикс вроде `/moskva/...`.
4. Карточка собирается существующими компонентами `ClinicCard` / страница `Clinics/Show`, не новым шаблоном.
5. Тяжёлые счётчики не считать в цикле по коллекции без `withCount`.

## Правила
Пагинация не сбрасывает фильтр. Пустая выдача — понятный empty state, не пустая белая страница. Сортировка по умолчанию в репозитории (`is_verified`, рейтинг) не меняется незаметно. Карта дублирует адрес текстом.

## Ориентиры в коде
`app/Repositories/Eloquent/EloquentClinicRepository.php`, `EloquentDoctorRepository.php`, `resources/js/pages/Clinics/Show.tsx`, `app/Http/Controllers/SeoController.php`, `tests/Feature/SeoUrlsAndSitemapTest.php`, `tests/Feature/ClinicPropertyFilterTest.php`.

## Типичные ошибки
N+1 на врачей карточки. Фильтр только на клиенте по одной странице. Утечка черновика в sitemap.

## Проверки
`ClinicPropertyFilterTest`, `SeoUrlsAndSitemapTest`, страница на 360px.

## Контрольный список
- [ ] URL повторяет фильтр
- [ ] Черновик не в каталоге
- [ ] Нет N+1 на списке
- [ ] Адрес есть без карты

## Связанные навыки
`interactive-ui-engineering`, `performance-optimization`, `design-system`.
Прод `31.192.111.33` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
