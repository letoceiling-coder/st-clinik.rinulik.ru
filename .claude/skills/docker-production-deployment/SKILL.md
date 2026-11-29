---
name: docker-production-deployment
description: Выкладка МирКлиник на свой сервер 94.154.11.18: Docker Compose, GitHub Actions, бэкапы. Применять при Dockerfile, compose и CI. Прод не менять без явной команды пользователя.
---

# Выкладка и Docker

## Назначение
Знать, как проект реально едет на сервер, и не нажимать это само.

## Когда применять
Правка `deploy/`, `scripts/deploy-production.sh`, workflow, вопрос «как выложить».

## Границы
Без отдельной просьбы пользователя нельзя: SSH на прод, `docker compose up`, миграции, рестарт queue/scheduler/ssr, смена `.env`, выкладка tarball. Локальная правка файлов деплоя допустима.

## Порядок работы
1. Прочитать `docs/server-and-deploy.md` и `scripts/deploy-production.sh`.
2. Образ PHP собирается из `deploy/Dockerfile` (контекст — корень, файл `deploy/Dockerfile`). Сертификат Минцифры копируется в образ до `update-ca-certificates`.
3. Compose-сервисы: app, web, postgres, redis, queue, scheduler, ssr. Порт сайта на хосте — 18744 только на localhost.
4. CI `.github/workflows/deploy.yml` гоняет тесты и только при push на master/main вызывает SSH. Падение тестов не должно деплоить: джоба `deploy` стоит `needs: tests`.
5. Если пользователь явно просит выкладку — `scp -P 2222` и `ssh -p 2222 root@94.154.11.18`, каталог `/opt/st-clinik`, затем скрипт. В отчёте — хеши ассетов из вывода скрипта.
6. Откат — предыдущий образ и бэкап БД (`BackupDatabase`, 03:30), не `down -v`.

## Правила
Секреты не попадают в git. `SKIP_GIT_PULL=1` используют, когда на сервер кладут архив, а не `git reset`. Не совмещать в одном архиве непрошенные локальные фичи.

## Ориентиры в коде
`deploy/docker-compose.yml`, `deploy/Dockerfile`, `deploy/certs/russian_trusted_root_ca.crt`, `scripts/deploy-production.sh`, `.github/workflows/deploy.yml`.

## Типичные ошибки
Деплой из-за правки документации. `docker compose down -v`. Выкладка незакоммиченного эксперимента вместе с однострочным фиксом. `git reset --hard` на сервере при локальных файлах, которые ещё нужны.

## Проверки
Локально `docker compose config` не обязателен, если Docker не установлен: тогда достаточно ревью YAML. На прод не заходить «проверить».

## Контрольный список
- [ ] Прод не изменён без просьбы
- [ ] Секреты не в diff
- [ ] CI по-прежнему блокирует деплой при падении тестов
- [ ] Сертификат Минцифры остаётся в образе

## Связанные навыки
`production-observability`, `redis-queue-engineering`, `database-engineering`.
Прод `94.154.11.18` / `mirklinik.ru` не трогать без явной команды пользователя: ни миграции, ни контейнеры, ни секреты. Общие команды качества — `docs/ai/DEVELOPMENT_WORKFLOW.md`.
