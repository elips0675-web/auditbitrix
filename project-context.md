# project-context — аудит сайтов на 1С-Битрикс

Стек, структура, точки входа и ограничения. Правила поведения — `AGENTS.md`,
полное описание инструментов — `tools\bitrix\README.md`.

## 1. Назначение

Снять с живого сайта на 1С-Битрикс то, что не видно по файлам: метаданные
инфоблоков и HL-блоков, DDL без данных, опции, галки безопасности, агенты,
события, robots, `.htaccess`, ``.settings.php`` (имена секций и флаги). Вместе с
кастомным кодом это даёт карту «код → сущность → таблица → режим работы» и
HTML-отчёт с оценкой и находками.

Пользователи:

- владелец сайта или студия — быстрый срез перед работами;
- аналитик или ИИ-агент — данные для разбора без выгрузки ядра и картинок;
- подрядчик — повторяемый отчёт «до/после».

## 2. Стек и зависимости

| Слой | Значение |
|---|---|
| Язык | PHP 8.0+; проверено на 8.3.30 (Windows) и 8.3.36 (стенд); матрица CI 8.0–8.4 — прогон `49811347083` success |
| Платформа | 1С-Битрикс: Управление сайтом 26.150.0 |
| БД | MySQL 8.4; доступ через API Битрикса, запросы read-only |
| Расширения PHP | `mysqli`, `mbstring`, `json`; `phar` — запасной путь упаковки |
| Внешние утилиты | `tar` (основной путь), `mysqldump` (если доступен); `lighthouse` + Node.js 22+ + Chrome — необязательно, только для лабораторного замера скорости из CLI |
| Пакетные менеджеры | нет: ни Composer, ни npm (для необязательного Lighthouse — `npm install -g lighthouse` вручную) |
| Тесты | собственный дымовой тест на PHP, 325 проверок (без эталонного снимка 316 + пропуск Lighthouse-блока); живая проверка `report-editor.html` в Chrome/Edge по `file://` (`tests/editor-browser.mjs`, 23/23 сценария, включая ручной чек-лист, фильтры и CSV, вне гейта); эталон `tests/baseline.json` |
| Веб | один файл `elv-audit.php`, HTML + inline CSS/JS |

Зависимостей, которые надо ставить, нет: комплект копируется на сервер как
каталог. Необязательный лабораторный Lighthouse (`check-lighthouse.php`) —
только CLI локальной машины/CI, в веб-набор не входит.

## 3. Структура

| Путь | Роль |
|---|---|
| `tools\bitrix\make-snapshot.php` | оркестратор: метаданные, DDL, код, архив, манифест |
| `tools\bitrix\export-meta.php` | метаданные: ядро, модули, инфоблоки, HL-блоки, сайты, шаблоны |
| `tools\bitrix\export-runtime.php` | настройки: опции, безопасность, robots, sitemap, `.htaccess`, `.settings.php`, агенты, события, магазин (заказы, оплата, доставка, каталог, обмен с 1С), `SHOW VARIABLES`, гигиена дерева, веб-настройки PHP, хеши ядра |
| `tools\bitrix\make-report.php` | `report.html` и `data/findings.json`: сборка контекста, порядок доменов, сводка, покрытие, `ai_summary` и оценка; реестр работ в CSV/Markdown |
| `tools\bitrix\report\providers.php` | реестр провайдеров проверок: загрузка, проверка формата, применение к сборщику |
| `tools\bitrix\report\checks-*.php` | проверки всех доменов (безопасность, индексация, файлы, код, настройки PHP, агенты, события, кеш, шаблон, БД, магазин, снимок, инфраструктура, внешний контур, серверные факты `server.*`, ручные пункты, Lighthouse — провайдер без проверок, только отдельный блок отчёта); новый домен — новый файл |
| `tools\bitrix\compare-reports.php` | сравнение двух отчётов «до/после»: находки, оценка, проверки, домены |
| `tools\bitrix\check-external.php` | внешний контур по URL: TLS, редирект, заголовки, коды служебных путей (+ WAF/CDN), TTFB без подключения, статика, SEO, sitemap → `data/external.json`; проверка готового `external.json` и белого списка URL (`elv_external_read_file()`, `elv_external_url_allowed()`) |
| `tools\bitrix\check-lighthouse.php` | лабораторный замер скорости: 1–9 прогонов Lighthouse (по умолчанию 3), медиана по `performance`, таймаут и понятные ошибки, компактный JSON `data/lighthouse.json`; прямой веб-вызов — 404, в веб-набор не входит |
| `tools\bitrix\check-server.php` | opt-in read-only сбор инфраструктуры и сервера из CLI владельца/администратора: лимиты PHP CLI и веб-процесса (`--web-php`), `SHOW GLOBAL STATUS`/`SHOW REPLICA STATUS`, владельцы/umask, cron, флаги SSH и наличие ключей, свежесть бэкапов и отметка восстановления → `data/server.json` вне `DOCUMENT_ROOT`, без секретов; прямой веб-вызов — 404 |
| `tools\bitrix\make-pdf.php` | PDF из `report.html` печатью headless Chrome/Edge/Chromium |
| `tools\bitrix\elv-audit.php` | веб-страница «одной кнопкой»: снимок и отчёт из браузера; проверяет полноту набора, пишет `runner` (`spawn`/`inline`), `heartbeat` (раз в 5 с; 15 мин без обновлений → ошибка) и shutdown-handler фатальной ошибки (`state=failed`, `error_type=fatal`, `code=500`) в `meta.json`; лимит памяти `ELV_AUDIT_MEMORY_LIMIT` (по умолчанию `512M`); внешний контур — только готовый `external.json` или URL из `ELV_AUDIT_EXTERNAL_URLS` (SSRF-гард); памятка «Приватность:» о согласии на передачу снимка в ИИ |
| `tools\bitrix\snapshot-report.bat` | то же на Windows без терминала |
| `tools\bitrix\tests\smoke.php` | дымовой тест: robots, фильтры снимка, статусы отчёта, магазин, внешний контур (`no_data` при коде 0, `--insecure`), Lighthouse, реестр, сравнение, guard'ы CLI, приватность; без эталонного снимка Lighthouse-блок пропускается (`316 (пропущено: 1)`) |
| `tools\bitrix\tests\baseline.json` | эталон `elv-bitrix-baseline/1`: версия инструментов, число smoke (325), отчёт `87/48/16`, подписи легенды/формулы/итога/приватности — один источник для документов и гейта |
| `tools\bitrix\tests\editor-browser.mjs` | живая проверка `report-editor.html` по `file://` в Chrome/Edge через CDP (Node.js 22+, без npm, вне гейта): ручной чек-лист, фильтры, массовое применение, копирование ссылки, `editor-statuses.csv` |
| `snapshot-2026-12-15\` | эталонный снимок стенда 04 (данные, не код) |
| `scripts\gate.php`, `gate.bat` | гейт проекта: состав, `php -l`, smoke, отчёт, эталон `tests/baseline.json` (версия, счётчики, пропуски smoke, подписи), зеркало, счётчики документов, `pack-web` |
| `scripts\mirror.php` | синхронизация зеркала `tools\bitrix` → база знаний: копия, SHA-256, `--check`, `--prune` |
| `scripts\pack-web.php` | сборка набора для сайта: `elv-audit.php` + инструменты + `report/*.php` в `elv-audit/tools/` |
| `.github\workflows\gate.yml` | CI: матрица PHP 8.0/8.1/8.3/8.4 (`php -l`, smoke, гейт `--no-mirror`), задачи `tls-live` и `web-linux` (включая сценарий фатальной ошибки памяти, добавленный 18.12.2026); прогон `49811347083` — success по всем job, новый сценарий на GitHub ещё не запускался |
| `docs\` | карта, правила, бриф, тест-план, грабли, архив |
| `docs\audit\` | справочник из базы знаний: чек-листы аудита, регламент проверок, шаблоны отчётов и договоров, NDA/ИС, оферта, DPA, EULA, хранение |
| `templates\` | чек-лист проверки |

## 4. Конвейер

```text
DOCUMENT_ROOT
   │
   ├─ export-meta.php ──────► bitrix_metadata.json
   ├─ export-runtime.php ───► data/runtime.json
   ├─ DDL (mysqldump / SHOW CREATE TABLE) ─► db_schema.sql (без INSERT)
   ├─ копия кастомного кода ─► code/ (без upload, медиа, .git, дампов)
   ├─ check-external.php ──► data/external.json (TLS, заголовки, TTFB, статика, SEO, sitemap)
   ├─ check-server.php ────► data/server.json (PHP-лимиты, MySQL, права, cron, SSH, бэкапы; opt-in CLI)
   ├─ check-lighthouse.php (--lighthouse) ─► data/lighthouse.json (лабораторный замер, необязательно)
   └─ manifest.json + file_tree.txt
   │
   ▼
bitrix-snapshot.tar.gz  ──►  make-report.php  ──►  report.html + data/findings.json
```

Снимок можно собрать без БД (`--skip-db`) и без runtime (`--skip-runtime`):
отчёт тогда честно ставит `no_data`/`not_checked`, а не «норму».

Повторный прогон после исправлений сравнивается с предыдущим:
`compare-reports.php` даёт новые, закрытые и оставшиеся находки и дельту
оценки, а `make-report.php --registry-csv/--registry-md` — реестр работ для
акта приёмки.

## 5. Форматы данных

| Файл | Формат | Ключевое |
|---|---|---|
| `manifest.json` | JSON | `format: elv-bitrix-snapshot/1`, `tools_version`, `collected_at`, `docroot`, `db_schema`, `counts`, `files`, `code_bytes`, версии ядра и PHP, `ai_summary`, `privacy` (`ai_transfer_requires_consent: true`, `note`), `warnings` (в т. ч. предупреждение о согласии на передачу снимка в ИИ) |
| `bitrix_metadata.json` | JSON | версия, PHP, модули, типы инфоблоков, инфоблоки и свойства, HL-блоки, сайты, шаблоны |
| `data/runtime.json` | JSON | активный шаблон, опции, безопасность, агенты, события, robots, sitemap, `.htaccess`, секции `.settings.php`, константы `dbconn`, `db` (размеры, очередь `b_event`, администраторы, `variables` MySQL), живое дерево (`exposed`, код в `local/`, `init.php`, `hygiene`: права 777, дампы, кеш, диск), `shop`, `php` (SAPI, версия, веб-настройки: OPcache, `display_errors`, сессии), `core` (версия, дата сборки, `hashes`) |
| `db_schema.sql` | SQL | только DDL; `INSERT INTO` быть не должно |
| `file_tree.txt` | текст | относительные пути скопированного кода |
| `data/external.json` | JSON | `format: elv-bitrix-external/1`, `url`, `host`, `scheme`, `tls` (протокол, шифр, CN, издатель, даты, `days_left`, `verified`), `redirect`, `headers` (+`missing`), `paths` (items с вердиктами, `exposed`, `baseline`, `inconclusive`, `waf_suspected`), `ttfb` (`ttfb_ms`, `connect_ms`), `static`, `seo`, `sitemap`, `errors` |
| `data/server.json` | JSON | `format: elv-bitrix-server/1`, `collected_at`, `docroot`, `php` (`cli`/`web` SAPI, версия, лимиты, OPcache, `display_errors`), `mysql` (`status`: uptime, threads, slow queries, connections; `replica`: configured, lag, io/sql running; ошибки без секретов), `files` (umask, владелец/группа/права/`world_writable` путей), `cron` (crontab, `/etc/cron.d`, журналы по mtime), `ssh` (флаги `PasswordAuthentication`/`PermitRootLogin`, наличие ключей без чтения), `backups` (пути, свежесть, `fresh`, `restore_verified`, `restore_verified_at`); без файла серверные проверки не добавляются, ручной чек-лист остаётся `not_checked`/`manual` |
| `data/lighthouse.json` | JSON | `format: elv-bitrix-lighthouse/1`, `url`, `collected_at`, `device` (`mobile`/`desktop`), `runs_ok`, `runs_failed`, `errors`, `median` (`version`, `final_url`, `scores`, `metrics`: `fcp_ms`, `lcp_ms`, `tbt_ms`, `cls`, `speed_index_ms`); только при `--lighthouse --url=` |
| `data/findings.json` | JSON | `format: elv-bitrix-findings/1`, `tools_version`, `summary` (score, penalty, critical, warning, info, checks, checks_ok, `applicable`, `passed`, `coverage`), `domains` (сортировка по штрафу, затем по подписи), `ai_summary`, `checks[]` (id, domain, group, label, value, ok, status, severity, reason), `findings[]` (id, domain, group, severity, title, object, evidence, recommendation, effect, effort, recheck, `ai_summary`), `manual` (layers, items: id, layer, item, where, expect, status, why), `dependencies`, `notes`, `lighthouse` (только если есть `data/lighthouse.json`: нормализованные данные, `ok`/`error` или оценки/метрики/вердикты `verdicts`; в `summary` и `findings` не попадает) |
| `report.html` | HTML | самодостаточный отчёт без внешних ресурсов: `#hero` (оценка, «Пройдено N из M применимых», «Покрытие M из K», примечание, `hero-top3`), `#exec-summary`, `#top`/`.to-top`, `aria-label` статусов, `th scope="col"`, версия инструментов в подвале; блок «Скорость (лабораторный замер)» появляется только при `data/lighthouse.json`; `report-editor.html` добавляет ручной чек-лист `#manual-tbl`, фильтры, массовое применение, прогресс «Заполнено N из M», `.dirty` и CSV `editor-statuses.csv` |
| `registry.csv` / `registry.md` | CSV / Markdown | реестр работ: № , раздел (`Авто`/`Вручную`), id, проблема, место, блок, критичность, рекомендация, последствие, трудозатраты, перепроверка, статус |
| `comparison.json` | JSON | `format: elv-bitrix-comparison/1`, `tools_version`, `before`/`after` (дата, docroot, `tools_version`, summary, `three`: score, passed, applicable, coverage_checked, coverage_total), `three` (before/after), `comparability` (`comparable`, `label`, appeared/disappeared, checks_before/after, версии инструментов), `delta` (целые score/critical/warning/info), `findings` (new, closed, remaining, severity_changed), `checks` (appeared, disappeared, status_changed), `domains` |
| `compare.html` | HTML | сравнение «до/после» для человека: оценка, три числа, метка сопоставимости (класс `warn` при смене набора проверок), находки, проверки, домены |

Оценка: `100 − 15×критичных − 5×внимание − 1×к сведению`, не ниже 0. Это не
рейтинг сайта, а сводка найденного.

## 6. Точки входа

| Режим | Как запускается | Где результат |
|---|---|---|
| CLI | `php tools\bitrix\make-snapshot.php --docroot=… --out=…` | архив вне `DOCUMENT_ROOT`, затем `make-report.php` |
| Windows | перетащить папку сайта на `tools\bitrix\snapshot-report.bat` | `tools\bitrix\snapshots\<дата_время>\` |
| Веб | `elv-audit.php` в корне сайта, инструменты в `elv-audit/tools/` | `elv-audit-data/` (0700, deny) |
| Отчёт | `php tools\bitrix\make-report.php --snapshot=…` | `report.html`, `data/findings.json` в снимке |
| Сравнение | `php tools\bitrix\compare-reports.php --before=… --after=…` | `compare.html`, `data/comparison.json` рядом с отчётом «после» |
| Реестр | `make-report.php --registry-csv=… --registry-md=…` | CSV для Excel и Markdown для акта |
| Внешний контур | `php tools\bitrix\check-external.php --url=https://…` или `make-snapshot.php --external-file=…` | `data/external.json` в снимке или по `--out=` |
| Сервер | `php tools\bitrix\check-server.php --docroot=… --out=…` (CLI владельца/администратора, `--web-php`, `--db-*`/`.settings.php`, `--backup-path=…`, `--restore-verified[=дата]`) | `data/server.json` в снимке (вне `DOCUMENT_ROOT`), 9 проверок `server.*` и статусы ручного чек-листа |
| Lighthouse | `php tools\bitrix\check-lighthouse.php --url=… --out=… [--runs=3] [--desktop]` или `make-snapshot.php --url=… --lighthouse` | `data/lighthouse.json` → блок «Скорость (лабораторный замер)» в отчёте (баллы вне оценки) |
| PDF | `php tools\bitrix\make-pdf.php --html=…\report.html` | `report.pdf` рядом с HTML |
| Зеркало | `php scripts\mirror.php` (`--check` — без записи) | копия в `D:\info-main\00-Общее\tools\bitrix` |
| Набор для сайта | `php scripts\pack-web.php --out=<каталог>` | `elv-audit.php` + `elv-audit/tools/` для выкладки |

Веб-режим: ключ `ELV_AUDIT_KEY` заменяется в начале файла; вход по ключу с
CSRF, лимит попыток по IP, простой 2 ч, `run.lock` от параллельных прогонов,
путь сайта скрыт до входа.

## 7. Окружения

| Окружение | Что есть | Ограничение |
|---|---|---|
| Windows, Laragon | PHP 8.3.30 CLI, `php -S`, `short_open_tag=1` | spawn-ветка (`proc_open`) отключена: `stream_select` с каналами не работает |
| Docker-стенд `D:\bitrix doker` | Битрикс 26.150.0, PHP 8.3.36, MySQL 8.4, хост БД `db`; на 8081 `bitrix-new` сайт работает | 8080 (`bitrix-web`) отдаёт «trial истёк»: лицензия не активирована; тесты 15.12.2026 шли на 8081 |
| Linux-хостинг | PHP-FPM, `proc_open` разрешён | ветка spawn проверена в CI `web-linux` (прогон `49811347083`, `runner=spawn`); негативные сценарии (таймаут, обрыв воркера, большой архив) не проверялись; сценарий фатальной ошибки памяти в `web-linux` добавлен 18.12.2026 и на GitHub ещё не запускался |
| Эталон `D:\info-main\00-Общее\tools\bitrix` | копия инструментов | синхронизация — `scripts\mirror.php`, SHA-256 сверяет гейт |

## 8. Ограничения и чувствительные места

- Снимок — срез конфигурации, а не полный аудит: сервер и ОС, тюнинг БД,
  бэкапы, интеграции и нагрузка остаются ручными (внешний контур — TLS,
  заголовки, пути, TTFB, статика, SEO, sitemap — снимается отдельно с
  `--url=`). Серверный opt-in сбор `check-server.php` (PHP-лимиты, MySQL
  status, права, cron, SSH, свежесть бэкапов) даёт реальные статусы в отчёте,
  но не заменяет тест восстановления бэкапа и доступ к серверу: без
  `data/server.json` отчёт перечисляет ручное в блоке «Не проверялось» и
  ручном чек-листе.
- Ядро Битрикса грузится из `DOCUMENT_ROOT`; `bitrix/modules/main/include.php`
  использует короткий тег `<?`, поэтому CLI без `-d short_open_tag=1` даёт
  «CMain не определён».
- `.settings.php` не копируется: в снимке только имена секций и флаги.
- В снимок не попадают `upload/`, медиа, шрифты, архивы, дампы, `.git`,
  `node_modules`, `elv-audit.php`, `elv-audit/`, `elv-audit-data/`.
- Дымовой тест не видит живой Битрикс и БД: он проверяет парсеры и фильтры на
  фикстурах. Полный прогон — только на стенде.
- `report.pdf` — печать `report.html` браузером (`make-pdf.php`), поэтому
  разрывы страниц и колонтитулы зависят от версии Chrome/Edge; файл
  пересобирается после правки шаблона отчёта.
- Лабораторный Lighthouse (`check-lighthouse.php`, `--lighthouse`) требует
  Node.js 22+, Chrome и `lighthouse` в PATH; в веб-режим и `pack-web.php` не
  входит, его баллы и метрики не входят в оценку, `summary.checks`, находки и
  `compare-reports.php`. Живой прогон на Windows/стенде не проверялся —
  проверены фикстуры и фейковый `lighthouse` в smoke.
- Приватность снимка: он содержит код сайта, DDL и настройки. Передавать его
  во внешние ИИ-сервисы можно только с согласия заказчика; в `manifest.json`
  пишется `privacy.ai_transfer_requires_consent: true` и предупреждение, на
  странице `elv-audit.php` — памятка «Приватность:».

## 9. Зеркало

`tools\bitrix` повторяется в `D:\info-main\00-Общее\tools\bitrix`, потому что
база знаний использует те же инструменты. Правило: правишь здесь — запускаешь
`php scripts\mirror.php` (копирует новые и изменённые файлы, сверяет SHA-256;
`--check` — только проверка, `--prune` — удалить лишние), затем
`scripts\gate.bat` подтверждает совпадение. Обратная синхронизация не
выполняется: источник — этот каталог.

## 10. Ссылки

- `README.md` — описание и запуск.
- `AGENTS.md` — правила для агента.
- `docs\README.md` — карта документации.
- `docs\audit\README.md` — чек-листы, шаблоны отчётов и договоров.
- `docs\Тест-план.md` — уровни проверок и exit criteria.
- `tools\bitrix\README.md` — полная документация инструментов.
