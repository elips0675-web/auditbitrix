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

## new-report — отчёт по эталону стенда 04

`new-report\` — отчёт по эталонному снимку стенда 04 (`bitrix-web`, 8080,
`/var/www/html`, 436 таблиц), обновлённый после добавления Lighthouse.
Источник — `new-report-source\`: копия `snapshot-2026-12-15\bitrix-snapshot`
с разделом `db` в `data\runtime.json`, снятым с живого стенда 04 17.12.2026
(read-only; сам эталон `snapshot-2026-12-15\` не менялся). Проверки `db.*`
в отчёте — с данными: 87 проверок, 43/100, 17 находок (10 `warning`,
7 `info`), `no_data` 22; `db.size` — `pass` (17.4 МБ, 436 таблиц),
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
