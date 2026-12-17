# snapshot-p0 — негативные тесты P0-1 (стенд 8081)

Снимки сняты 15.12.2026 с `D:\bitrix doker\new` (`bitrix-new-web`, 8081):
1С-Битрикс 26.150.0, PHP 8.3.36, MySQL 8.4.11, 457 таблиц, шаблон
`nlb_bootstrap`. Инструменты запускались CLI из `/tmp/bitrix-tools` внутри
контейнера, в сайт не копировались.

| Каталог | Что создано | Проверка | Оценка |
|---|---|---|---|
| `clean62` | ничего (чистый стенд) | 62 проверки, 36 в норме | 46/100 |
| `debug62` | `debug` => true в `.settings.php` | `settings_php.debug` = `critical` | 31/100 |
| `robots62` | `User-agent: BadBot` + `Disallow: /` | `robots.blocks_all` = `pass` (`blocks_all_bots=1`) | 46/100 |
| `template62` | шаблон `.default` в `b_site_template` | `template.active` = `pass` | 46/100 |
| `myisam` | таблица `audit_p0_myisam` (MyISAM) | `db.engine_myisam` = `warning` | 41/100 |
| `upload` | `upload/audit-p0-test.php` | `upload.php_files` = `warning`; HTTP 200 `text/plain` | 41/100 |

`before`, `debug`, `robots`, `template` — первый прогон той же методики
сборкой на 60 проверок (до добавления `db.engine_myisam` и
`upload.php_files`). `clean62`, `debug62`, `robots62`, `template62`, `myisam`,
`upload` — финальный набор одной сборкой, по 62 проверки.

После каждого теста файл, таблица или настройка возвращались; SHA-256
`robots.txt` (`B4E8ED9C…69EAA5`) и `.settings.php` (`FF277CE4…7976EE`) сверены
с бэкапом `D:\bitrix doker\backups\audit-p0-8081-2026-12-15\`.

## new-report — отчёт по стенду 8081 с серверными фактами

`new-report\` — отчёт по полному снимку стенда 8081 (`bitrix-new-web`,
`/var/www/html`, 1С-Битрикс 26.1200.0, PHP 8.3.36, 457 таблиц), снятому
17.12.2026. Источник — `new-report-source\`: распакованный полный снимок
(метаданные, `db_schema.sql`, `code\`, `data\runtime.json`), в который
добавлены `data\external.json` (внешний контур `http://127.0.0.1/`) и
`data\server.json` — безопасный сбор `check-server.php` с того же стенда
(PHP `apache2handler` 8.3.36 и его лимиты через `--web-php`, `SHOW GLOBAL
STATUS`, `SHOW REPLICA STATUS` без прав, права каталогов, cron, бэкапы;
секретов и паролей в файле нет). Эталон `snapshot-2026-12-15\` не менялся,
отчёт по нему без `server.json` по-прежнему даёт 87 проверок и 48/100.

Итог: 97 проверок, 6/100, 26 находок (17 `warning`, 9 `info`); покрытие —
проверено 90 из 97, `pass` 59, `no_data` 1 (`server.mysql_replica` — нет прав
`REPLICATION CLIENT`), `not_checked` 2 (`not_checked.integrations`,
`not_checked.load`), `not_applicable` 4. Серверные статусы: `server.file`,
`server.php_limits`, `server.mysql_status`, `server.cron_schedule` — `pass`;
`server.files_ownership`, `server.cron_log`, `server.backups` — `warning`;
`server.ssh` — `not_applicable` (sshd_config нет); `server.mysql_replica` —
`no_data`. Ручной чек-лист: 4 «вручную» (`scenarios`, `links`, `services`,
`pdn`), 6 `warning` (`mysql`, `backup`, `perms`, `cron`, `load`, `admins`),
2 `pass` (`php-fpm`, `surface`), 2 `info` (`update`, `mail`), 4
`not_applicable` (`ssh`, `tls`, `1c`, `payments`), 0 `not_checked`; слой
«Безопасность и данные» — `admins` `warning` (2FA/политика/входы), `tls`
`not_applicable` (сайт по HTTP), `surface` `pass` (служебные пути закрыты),
`pdn` `manual` (юридические документы); «Ядро и код»/«Интеграции» —
`update`/`mail` — `info` (ядро свежее, очередь событий пуста; лицензия,
реальные письма и т. п. вручную), `load` `warning` (TTFB), `1c`/`payments`
`not_applicable` (магазина нет);
`not_checked.server` перешёл из `not_checked` в `warning`, `not_checked.db` — в
`warning`, `not_checked.backup` — в `warning`. Раздел `db`: `db.size` — `pass` (457 таблиц),
`db.slow_log` — `warning` (`slow_query_log = OFF`).

Пересобрать:

```bat
php tools\bitrix\make-report.php --snapshot=snapshot-p0\new-report-source ^
  --html=snapshot-p0\new-report\report.html ^
  --json=snapshot-p0\new-report\findings.json ^
  --registry-csv=snapshot-p0\new-report\registry.csv ^
  --registry-md=snapshot-p0\new-report\registry.md
php tools\bitrix\make-pdf.php --html=snapshot-p0\new-report\report.html
```

Пересобрать отчёт по любому каталогу:

```bat
php tools\bitrix\make-report.php --snapshot=snapshot-p0\clean62
```

Сравнения «до/после» лежат в `compare\` и пересобираются так:

```bat
php tools\bitrix\compare-reports.php --before=snapshot-p0\clean62 --after=snapshot-p0\myisam
```

| Файл | Что показывает | Результат |
|---|---|---|
| `compare\self-clean62` | `clean62` с самим собой | 0 новых, 0 закрытых; оценка 46 → 46 |
| `compare\clean62-to-myisam` | чистая копия → MyISAM | новая находка `db.engine_myisam`; 46 → 41 |
| `compare\debug62-to-clean62` | с `debug=true` → чистый | закрыта `settings_php.debug`; 31 → 46 |
