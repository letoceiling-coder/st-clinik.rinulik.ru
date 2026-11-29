# Выкладка

Пока пользователь прямо не попросил выкладку, список ниже не выполняется.

Сервер: `root@94.154.11.18`, порт `2222`, каталог `/opt/st-clinik`, сайт `https://mirklinik.ru`.

Если просьба была:

1. Локально зелёные Pint и узкие тесты затронутого модуля, `npm run build`, если менялись `resources/js`, `resources/css` или Vite.
2. В архив не попадают незакоммиченные чужие фичи и `.env`.
3. `scp -P 2222` архива и на сервере `SKIP_GIT_PULL=1 bash scripts/deploy-production.sh`, либо обычный путь CI: push в `master` после зелёной джобы `tests`.
4. Скрипт сам мигрирует (`php artisan migrate --force`) и перезапускает очередь. Это допустимо только внутри явно запрошенной выкладки.
5. В ответе — строки `Deploy finished` и хеши `app-*.js` / `app-*.css` из manifest.
6. Откат — предыдущий образ и бэкап `BackupDatabase`, не `docker compose down -v`.

CI: `.github/workflows/deploy.yml`. Джоба `deploy` зависит от `tests`. Падение Pint, PHPUnit, сборки или `scripts/qa/validate-skills.php` выкладку не запускает. `tsc` по-прежнему `continue-on-error` из-за старых ошибок типов. Playwright в этот gate не входит: ему нужен живой локальный стенд, а прогон против прода запрещён конфигом.
