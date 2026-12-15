# CHANGELOG — аудит сайтов на 1С-Битрикс

История изменений комплекта. Формат — Keep a Changelog; версия комплекта, а не
Битрикса. Версия пока документальная: отдельного релизного артефакта нет,
поставка — копирование `tools\bitrix`.

## [0.1.0] — 2026-12-15

Первый зафиксированный срез комплекта.

### Добавлено

- Снимок сайта: `make-snapshot.php` собирает метаданные, DDL без данных,
  настроечный слой, кастомный код, `file_tree.txt`, `manifest.json` и архив
  `tar.gz` (запасной путь — `PharData`).
- Экспортёры: `export-meta.php` (ядро, модули, инфоблоки, HL-блоки, сайты,
  шаблоны), `export-runtime.php` (опции, безопасность, robots, sitemap,
  `.htaccess`, `.settings.php`, агенты, события).
- Отчёт: `make-report.php` строит `report.html` и `data/findings.json`;
  оценка `100 − 15×критичных − 5×внимание − 1×к сведению`.
- Карточка находки для ручного аудита: `domain`, `recommendation`, `effect`,
  `effort`, `recheck` в JSON и HTML; у `no_data`/`not_checked` — причина.
- Ручной чек-лист «что автоматика не проверяет»: 18 пунктов по четырём слоям
  (`manual`/`not_checked`), с местом проверки, нормой, причиной и отметкой;
  сохраняется в `findings.json` и печатается в отчёте.
- Веб-страница `elv-audit.php`: вход по ключу и CSRF, лимит попыток по IP,
  простой 2 ч, `run.lock`, каталог `0700`, скрытый путь сайта, inline-путь без
  `proc_open`.
- Windows-режим: `snapshot-report.bat` — перетащить папку сайта, получить
  снимок, отчёт и распакованную копию.
- Проверки `db.engine_myisam` (таблицы MyISAM в `db_schema.sql`) и
  `upload.php_files` (php-файлы в `upload/` по живому дереву, раздел
  `runtime.upload`); обе подтверждены на стенде 8081 15.12.2026.
- `data/runtime.json`: раздел `dbconn` — `BX_CRONTAB_SUPPORT`, `DBDebug` и
  `BX_FILE_PERMISSIONS` читаются из `bitrix/php_interface/dbconn.php`
  регулярками, без выполнения файла; пароли БД не выгружаются, выражение
  `getenv(...)` даёт `value: null`. На стенде 8081 — `BX_FILE_PERMISSIONS` =
  0644 (420).
- `data/runtime.json`: раздел `db` — размеры таблиц из `information_schema`,
  очередь `b_event` (всего, в ожидании, зависло дольше 24 ч) и администраторы
  группы 1 без входа; только `SELECT`, логины и e-mail не выгружаются.
  Проверки отчёта — `db.size`, `db.event_queue`, `db.admins_login`; на стенде
  8081 — 457 таблиц, 18,0 МБ, очередь пуста, 1 администратор без входа.
- `data/runtime.json`: раздел `tree` — живое дерево вне снимка. `exposed`:
  `.git`, `.svn`, `.hg`, `.bzr`, `.env` в корне (тип, число файлов, объём) и
  признак, что корневой `.htaccess` упоминает эти имена; `code`: файлы `local/`
  с `eval`, `base64_decode`, `gzinflate` (кеш и `tmp` пропускаются, файлы
  больше 512 КБ — только в счётчике); `init`: размер, строки и число
  `require`/`include` в `local/php_interface/init.php` и
  `bitrix/php_interface/init.php`. Проверки отчёта — `code.exposed`,
  `code.suspicious`, `code.init_size`, домен «Код проекта».
- `data/runtime.json`: раздел `php` — SAPI, версия PHP и `is_web` процесса
  сбора: версия веб-процесса известна только при сборе через `elv-audit.php`,
  CLI-прогон помечает `is_web: false`. Раздел `core` — версия ядра, дата
  сборки `SM_VERSION_DATE` и возраст в днях (дата читается из константы, а без
  загруженного ядра — из `version.php`). Проверки отчёта — `php.web_version`
  (версия веб-процесса, `no_data` при сборе из CLI) и `core.age` (`warning`,
  если ядру больше 180 дней).
- Сравнение прогонов «до/после»: `compare-reports.php` показывает новые,
  закрытые и оставшиеся находки, смену критичности, дельту оценки и проверок
  по доменам; пишет HTML и JSON, оценку берёт из `summary` отчётов.
- Реестр работ и акт приёмки: `make-report.php --registry-csv/--registry-md`
  выгружает 35 строк (17 находок + 18 ручных пунктов), статусы
  `open`/`fixed`/`accepted` — из `--statuses` JSON-карты; CSV для Excel
  (BOM, «;», CRLF), ручные пункты отдельным разделом.
- `tests/smoke.php` — 98 проверок: robots по группам, фильтры снимка, статусы
  отчёта без runtime, поля карточки находки, причина у `no_data`, ручной
  чек-лист (слои, поля, id, статусы, наличие в `findings.json`), php-файлы в
  `upload/` по живому дереву, проверки отчёта `db.engine_myisam` /
  `upload.php_files`, константы `dbconn.php` без выполнения файла, база данных
  по runtime (размер, очередь `b_event`, администраторы без входа, чистая база
  и снимок без раздела `db`), живое дерево (служебные пути, закрытие
  `.htaccess`, `eval`/`base64_decode` в `local/`, пропуск кеша, `init.php`,
  отчёт по разделу `tree`), процесс сбора и ядро (SAPI и версия PHP, дата
  сборки из `version.php`, отчёт `php.web_version` и `core.age`), сравнение
  отчётов и реестр работ (CSV, Markdown, `--statuses`).
- Проектная обвязка: `ЧИТАЙ.md`, `AGENTS.md`, `project-context.md`,
  `docs\`, `templates\`, `prompts.md`, `scripts\gate.php` и `gate.bat`.

### Изменено

- Инструменты переведены в библиотечный режим: ранние CLI-guard сняты,
  `elv_snapshot_fail()` в вебе бросает исключение, а не делает `exit`.
- `robots.txt` разбирается по группам `User-agent`; `blocks_all` — только для
  `*`, Yandex, Google; посторонние боты считаются отдельно.
- Фильтр снимка — по конкретным путям кеша (`ELV_SNAPSHOT_SKIP_DIRS`), а не по
  любому сегменту `cache`/`tmp`.
- Статусы проверок: `pass`, `warning`, `critical`, `not_applicable`, `no_data`,
  `not_checked`; `checks_ok` считает только `pass`.
- `.default` — норма; политика администраторов — по группе ID 1; CAPTCHA при
  выключенной регистрации — `not_applicable`; EOL PHP — ниже 8.1.

### Исправлено

- Ключ веб-страницы не уезжает в снимок: `elv-audit.php`, `elv-audit/`,
  `elv-audit-data/` исключаются по умолчанию.
- Атомарная запись JSON, `SCRIPT_NAME` вместо `PHP_SELF`, метка с секундами в
  `.bat`, `run.lock` и детектор «прерван».
- Эталонный снимок `snapshot-2026-12-15` пересобран: 47/100, 69 проверок,
  36 в норме, 0 критичных; `db.size`, `db.event_queue` и `db.admins_login` на
  старом `runtime.json` дают `no_data`.

### Не проверено

- Негативные тесты на стенде 8080: сайт отдаёт «trial истёк», лицензия не
  активирована; пять условий проверены на 8081 (`bitrix-new`).
- Ветка spawn (`proc_open`) на Linux: таймауты, большие архивы, обрыв FPM.
- Сравнение отчётов и реестр работ не выведены на веб-страницу
  `elv-audit.php`: только CLI.
- `report.pdf` в эталонном снимке остался от предыдущей версии отчёта.
