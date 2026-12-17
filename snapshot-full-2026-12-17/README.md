# snapshot-full-2026-12-17 — полный снимок без `--skip-*` (P1-3)

Живой полный прогон на стенде 8081 (`D:\bitrix doker\new`, контейнеры
`bitrix-new-web` / `bitrix-new-db`): 1С-Битрикс 26.1200.0, PHP 8.3.36
(apache2handler, OPcache), MySQL 8.4, 457 таблиц,
шаблон `nlb_bootstrap`. Инструменты запускались из `/tmp/bitrix-tools` внутри
контейнера, в сайт не копировались (кроме временной веб-точки в отдельном
контейнере `elv-audit-full` с read-only overlay; Docker создал в docroot
пустые точки монтирования `elv-audit.php` и `elv-audit/`, они удалены после
прогона, файлы сайта не менялись).

## Что внутри

| Путь | Что это | Итог |
|---|---|---|
| `bitrix-snapshot\` | полный снимок: `make-snapshot.php --docroot=/var/www/html --out=/tmp/site-full2.tar.gz --url=http://127.0.0.1/ --web-php=/tmp/web-php.json` без `--skip-db/--skip-meta/--skip-runtime` | 88 проверок, 21/100, 0 критичных, 14 `warning`, 9 `info`; `no_data` = **0**, `pass` = 55, `not_checked` = 5, `not_applicable` = 3 (`shop.modules`, `http.tls`, `http.redirect` — сайт по HTTP) |
| `site-full.tar.gz` | тот же снимок в архиве (465 187 байт, `tar`) | SHA-256 `2ab3e0bd90f04aacde0cfaaa4618920c9576df4397b3f7575fb3ba073439c850` |
| `web-run\` | полный прогон `elv-audit.php` в Apache (`runner: spawn`, флагов `--skip-*` нет, `meta.flags = []`) | 88 проверок, 26/100, `no_data` = 8 (только `http.*`: веб-страница не передаёт `--url=`), `php.*` = pass, `agents.crontab` = `N` (info) |
| `web-run-external\` | прогон `elv-audit.php` с `ELV_AUDIT_EXTERNAL_URLS=['http://127.0.0.1/']` (`runner: spawn`, `meta.flags = []`) | 88 проверок, 21/100, `no_data` = 0, статусы `http.*` совпадают с CLI (`headers/paths/static/seo/sitemap` — `pass`, `ttfb` — `warning`, `tls/redirect` — `not_applicable`) |
| `web-php.json` | веб-раздел `php` из `web-run` (apache2handler, OPcache, `display_errors`, сессии), переданный в CLI через `--web-php=` | `php.web_version`, `php.opcache`, `php.display_errors`, `php.session` — `pass` |

## Закрытые `no_data`

Все 22 `no_data` из `snapshot-p0\new-report` закрыты:

- `tree.*` (4), `code.*` (3), `core.hashes`, `db.*` (5), `http.*` (8) —
  свежий `export-runtime.php` / DDL / `check-external.php` (`--url=`);
- `php.*` (4) — веб-процесс `apache2handler` через `elv-audit.php` → `--web-php=`;
- `agents.crontab` — `elv_runtime_effective_crontab()`: опции нет в
  `b_option` (`known_absent`), действует дефолт ядра `N`
  (`COption::GetOptionString('main', 'agents_use_crontab', 'N')`);
- `core.age` — `SM_VERSION_DATE` прочитан из `version.php`/ядра.

## Прочее

- Эталонный `snapshot-2026-12-15\` не изменялся.
- Стенд 04 (8080) в этот прогон не входил: по журналу там истекла пробная
  лицензия и ядро не грузится; полный прогон выполнен на 8081.
- `upload.php_files` (pass) появляется потому, что на стенде есть раздел
  `runtime.upload`; на эталоне его нет, поэтому там 87 проверок.
