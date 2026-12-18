---
status: проверено
owner: команда Info
updated: 2026-12-18
tags: инструменты, снимки, 1с-битрикс, ии-разбор
review_due: 2027-06-30
artifact: `tools/bitrix/export-meta.php`, `tools/bitrix/export-runtime.php`, `tools/bitrix/make-snapshot.php`, `tools/bitrix/make-report.php`, `tools/bitrix/compare-reports.php`, `tools/bitrix/check-external.php`, `tools/bitrix/check-lighthouse.php`, `tools/bitrix/check-server.php`, `tools/bitrix/make-pdf.php`, `tools/bitrix/report/providers.php`, `tools/bitrix/report/checks-*.php`, `tools/bitrix/snapshot-report.bat`, `tools/bitrix/elv-audit.php`, `tools/bitrix/tests/smoke.php`
proof: прогоны на стенде 04 14–15.12.2026 и CI (прогон 49811347083 — success) — подробности по датам в CHANGELOG.md; отчёт по эталонному снимку — проверок 87, 48/100, 16 находок, 18 ручных пунктов; smoke — 325 проверок со снимком и 316 + 1 пропуск без него; редактор статусов — 23/23 сценария, 0 ошибок консоли; приватность: передача снимка в ИИ-сервисы — только с согласия заказчика.
---
# Снимок сайта на 1С-Битрикс для ИИ-разбора

Файловый снимок (`tools/build-snapshot.mjs`, пример
`tools/snapshot.examples/04-bitrix-template.json`) показывает код, но не
видит `IBLOCK_ID`, коды свойств, HL-блоки, версию ядра и таблицы БД. Этот
набор собирает вторую половину: метаданные, DDL и настроечный слой. Вместе
они дают ИИ-агенту карту «код → сущность → таблица → режим работы» без
гигабайтов ядра и картинок.

## Состав

| Файл | Что делает |
|---|---|
| `export-meta.php` | поднимает ядро и печатает JSON: `SM_VERSION`, PHP, модули с версиями, типы инфоблоков, инфоблоки (ID, код, URL, свойства с `USER_TYPE`, привязки `SECTION_PROPERTY`), HL-блоки с полями, сайты, шаблоны |
| `export-runtime.php` | читает из БД то, что определяет поведение сайта: активный шаблон (`b_site_template`), опции безопасности и кеша (`b_option`, белый список), агенты (`b_agent`), события (`b_module_to_module`), счётчики пользователей, размеры БД, очередь `b_event`, администраторов, `SHOW VARIABLES` MySQL и агрегаты магазина; отдельно — константы `bitrix/php_interface/dbconn.php` без выполнения файла, живое дерево (служебные пути, дампы, права 777, кеш, диск), веб-настройки PHP и хеши ключевых файлов ядра. Секреты, ключи и `~crypto_*` не выгружаются |
| `make-snapshot.php` | собирает архив: метаданные + `data/runtime.json` + `db_schema.sql` + кастомный код + `file_tree.txt` + `manifest.json` (включает `ai_summary` из отчёта) |
| `make-report.php` | читает готовый снимок и делает `data/findings.json` (проверки, находки, покрытие и домены, `ai_summary`, зависимости), `report.html` — самодостаточный отчёт для человека, `report.doc` — HTML-копию для Word, `report-editor.html` — компаньон для правки статусов; по флагам выгружает реестр работ в CSV и Markdown и CSV-пакет `--csv-dir=tasks/` (6 файлов) |
| `compare-reports.php` | сравнивает два отчёта «до/после»: новые, закрытые и оставшиеся находки, смену критичности, дельту оценки и проверок по доменам; пишет HTML и JSON |
| `check-external.php` | внешний контур по URL: сертификат TLS, редирект HTTP→HTTPS, защитные заголовки, коды служебных путей (`.git`, `.env`, `init.php`, …), TTFB без времени подключения, сжатие/кеш статики, SEO-теги главной и доступность sitemap по HTTP, пометка возможной блокировки WAF/CDN; пишет `data/external.json`, отчёт подхватывает его сам. Библиотечные помощники (`elv_external_canonical_url()`, `elv_external_url_allowed()`, `elv_external_read_file()`) проверяют белый список URL и готовый `external.json` для `elv-audit.php` и `make-snapshot.php --external-file=` |
| `check-lighthouse.php` | лабораторный замер скорости по URL: несколько прогонов Lighthouse (по умолчанию 3, 1–9), медиана по `performance`, компактный JSON `elv-bitrix-lighthouse/1` (`data/lighthouse.json`); таймаут на зависший прогон, понятные ошибки (нет `lighthouse`/Node/Chrome, адрес недоступен), прямой веб-вызов — 404; только CLI |
| `check-server.php` | opt-in read-only сбор сервера для отчёта (`elv-bitrix-server/1`): лимиты PHP CLI и веб-процесса (`--web-php`), `SHOW GLOBAL STATUS`/`SHOW REPLICA STATUS` MySQL через `--db-*`/`ELV_SERVER_DB_*`/`.settings.php`, владельцы/права/umask, `crontab -l` и `/etc/cron.d` с проверкой журнала cron, флаги `PasswordAuthentication`/`PermitRootLogin` и наличие ключей без чтения, свежесть бэкапов по `--backup-path=` и отметка `--restore-verified[=DATE]`; пишет только `--out` вне `DOCUMENT_ROOT` (иначе код 3), секреты и приватные ключи в JSON не попадают; прямой веб-вызов — 404; только CLI |
| `make-pdf.php` | PDF из готового `report.html` печатью headless Chrome/Edge: находит браузер сам или `--browser=`, проверяет сигнатуру и размер файла |
| `elv-audit.php` | веб-страница «одной кнопкой»: вход по ключу с CSRF, снимок и отчёт из браузера, журнал прогона; проверяет полноту набора инструментов, собирает веб-настройки PHP в веб-процессе и передаёт их CLI через `--web-php`, пишет в `meta.json`, каким путём шёл прогон (`spawn`/`inline`); для внешнего контура безопасно берёт загруженный `external.json` из `elv-audit-data/` или URL только из константы `ELV_AUDIT_EXTERNAL_URLS` (произвольный URL из формы и битый файл отклоняются) |
| `snapshot-report.bat` | одна кнопка для Windows: снимок + отчёт + распаковка + открытие `report.html`; путь к сайту запоминает |

Коллекторы, сборщик и отчёт — только CLI: прямой веб-запрос к ним получает
404 (`PHP_SAPI !== 'cli'` в каждом блоке прямого запуска), поэтому даже
случайно скопированный в сайт файл не открывает данные через HTTP. Встраивание
через `elv-audit.php` идёт библиотечным путём и проверку SAPI не задевает.

## Запуск на стенде 04 (Docker)

```bash
cd "D:\bitrix doker"
docker cp "D:\info-main\00-Общее\tools\bitrix" bitrix-web:/tmp/bitrix-tools
docker compose exec -T web php /tmp/bitrix-tools/make-snapshot.php \
  --docroot=/var/www/html --out=/tmp/bitrix-snapshot.tar.gz
docker cp bitrix-web:/tmp/bitrix-snapshot.tar.gz ./work/bitrix-snapshot.tar.gz
```

На обычном сервере — те же файлы во временном каталоге **вне**
`DOCUMENT_ROOT`:

```bash
php /tmp/bitrix-tools/make-snapshot.php --docroot=/var/www/site --out=/tmp/site-snapshot.tar.gz
```

Настроечный слой отдельно (без кода и DDL):

```bash
php /tmp/bitrix-tools/export-runtime.php --docroot=/var/www/site --out=/tmp/runtime.json
```

Проверить состав без распаковки:

```bash
tar -tzf /tmp/site-snapshot.tar.gz | head -40
```

## Кнопка в браузере (любой хостинг)

`elv-audit.php` — одна страница в корне сайта: две кнопки, «Сделать снимок» и
«Собрать отчёт». Ни командной строки, ни RDP не нужно; работает и на Linux, и
на Windows-хостинге.

Установка — файлы на сайт:

```
elv-audit.php                      ← в корень сайта, рядом с index.php
elv-audit/tools/make-snapshot.php
elv-audit/tools/make-report.php
elv-audit/tools/check-external.php
elv-audit/tools/check-server.php
elv-audit/tools/export-meta.php
elv-audit/tools/export-runtime.php
elv-audit/tools/report/providers.php
elv-audit/tools/report/checks-*.php    ← все 17 файлов checks-*.php каталога report/
```

Проще скопировать каталог `tools/bitrix` целиком (без `tests/` и `snapshots/`) или
собрать готовый набор: `php scripts/pack-web.php --out=<каталог>` — скрипт
раскладывает `elv-audit.php`, шесть инструментов и все `report/*.php` в
`elv-audit/tools/`. `elv-audit.php` проверяет полноту набора (шесть инструментов,
`report/providers.php` и все `report/checks-*.php`) и называет недостающие файлы.
Гейт отдельно собирает набор во временный каталог и подключает его минимальный
набор в чистом процессе.

Перед первым запуском откройте `elv-audit.php` в файловом менеджере и замените
в начале файла строку `const ELV_AUDIT_KEY = 'CHANGE_ME';` на свой ключ, не
короче 12 символов. Пока ключ не задан, страница ничего не показывает и ничего
не запускает.

Дальше: откройте `https://site.ru/elv-audit.php`, войдите ключом и нажмите
«Сделать снимок». Журнал идёт прямо на странице; в конце — оценка и ссылки на
`report.html`, `findings.json` и архив. Кнопка «Собрать отчёт» пересобирает
отчёт по любому прогону, в том числе по снимку, сделанному с `--no-report`.

Что важно знать:

- Результаты лежат **вне** `DOCUMENT_ROOT` — в `elv-audit-data/` рядом с корнем
  сайта, каталог создаётся с правами `0700` и `Require all denied` в
  `.htaccess`. По прямой ссылке архив и отчёт не открываются; скачивание —
  только после входа, через страницу, и только файлов из белого списка.
- Ключ проверяется формой с CSRF-токеном; пять неудачных попыток с одного IP
  закрывают вход на 5 минут (счётчик хранится в файле, а не в сессии, поэтому
  сброс cookie его не обнуляет). Два часа без запросов — снова вход. Путь к
  корню сайта скрыт до входа.
- Одновременно выполняется только один прогон (`run.lock`): второй не забивает
  диск и не нагружает БД. Во время сборки в `meta.json` раз в 5 секунд
  обновляется `heartbeat`; прогон без обновлений дольше 15 минут (900 секунд)
  считается оборванным и показывается как ошибка, а не как «выполняется» вечно.
  Фатальная ошибка PHP (`memory_limit` и т. п.) перехватывается shutdown-handler:
  в `meta.json` пишутся `state=failed`, `error_type=fatal`, `code=500` и текст
  ошибки, на странице — плашка «ошибка». Лимит памяти веб-прогона задаётся
  переменной `ELV_AUDIT_MEMORY_LIMIT` (по умолчанию `512M`).
- Если хостинг разрешает `proc_open`, инструменты запускаются отдельным
  процессом PHP CLI, как в командной строке. Если запрещает (и на Windows, где
  `stream_select` не работает с каналами `proc_open`) — вызываются внутри
  страницы; тогда в форме снимка есть галочки «без схемы БД», «без метаданных»,
  «без настроечного слоя». В `meta.json` прогона пишется `runner`:
  `spawn` для отдельного процесса или `inline` для вызова внутри страницы —
  по нему в CI проверяется Linux-ветка `proc_open`.
- Большой сайт собирается минутами. Если PHP-FPM обрывает запрос по
  `max_execution_time`, прогон может завершиться без страницы — откройте
  страницу заново, прогон будет в списке.
- После работы удалите `elv-audit.php` и папку `elv-audit/` с сервера: снимок
  содержит код сайта.
- Сама страница с ключом и её инструменты в снимок не попадают: страница
  передаёт `--exclude=` на себя и на `elv-audit/tools/`, а `make-snapshot.php`
  дополнительно исключает `elv-audit.php`, `elv-audit/` и `elv-audit-data/`
  по умолчанию — ключ не уезжает вместе с архивом, даже если сборку запустили
  из CLI или `.bat`.
- Отключить проверку секретов из веб-формы нельзя: снимок с найденными
  паролями не должен уехать в браузер. На стенде `make-snapshot.php
  --no-secret-check` остаётся доступен из командной строки.
- Приватность: снимок содержит код сайта, DDL и настройки. В `manifest.json`
  пишется `privacy.ai_transfer_requires_consent = true` и предупреждение
  `приватность: передача снимка (код, DDL, настройки) в ИИ-сервисы требует
  согласия заказчика`; на странице перед кнопкой — та же памятка («Приватность:
  передавать снимок во внешние ИИ-сервисы можно только с согласия заказчика»).
- Внешний контур в веб-режиме: на странице есть выбор источника — готовый
  `external.json` (положите файл в `elv-audit-data/`, он проверяется по формату
  `elv-bitrix-external/1`) или URL только из белого списка константы
  `ELV_AUDIT_EXTERNAL_URLS` в начале `elv-audit.php` (по умолчанию пустой —
  доступны только файлы). Произвольный URL из `$_POST`, чужой хост, IP из
  служебных диапазонов и битый файл отклоняются до запуска (SSRF-гард); в
  `meta.json` пишется `external.source` (`url`/`file`). Если ничего не выбрано,
  восемь `http.*` честно дают `no_data`, как и раньше.

Проверка на чистой установке: `php -l elv-audit.php`, затем прогон снимка с
галочками «без базы», «без метаданных», «без настроечного слоя» — страница
должна показать оценку и ссылки, а `snapshots`-папка появиться вне
`DOCUMENT_ROOT`.

## Одна кнопка на Windows-сервере

`snapshot-report.bat` делает то же самое без командной строки: снимок,
`report.html`, `findings.json` и распакованную копию.

1. Скопируйте папку `tools\bitrix` на сервер **вне** `DOCUMENT_ROOT`
   (например, `C:\bitrix-audit`).
2. Проверьте PHP CLI: `php -v` — версия 8.0 или новее, `php -m` — есть
   `mysqli`, `mbstring`, `json` (те же расширения, что у сайта). Если PHP не в
   `PATH`, скрипт ищет его рядом с собой, в Laragon, XAMPP и стандартных
   каталогах. Если ядро сайта открывается коротким тегом `<?` (частая сборка
   Битрикса), запустите с `-d short_open_tag=1`: при выключенном параметре
   ядро печатается как текст, и инструмент честно скажет, что `CMain` не
   определён, вместо загадочной ошибки.
3. Перетащите папку сайта (где лежит `bitrix\`) на `snapshot-report.bat` или
   запустите его двойным щелчком и один раз укажите путь. Путь запоминается в
   `%LOCALAPPDATA%\ElvBitrix\snapshot-docroot.txt`.

Что происходит: снимок собирается в `snapshots\<дата_время>\`, отчёт
открывается в браузере. Рядом лежат `report.html`, `findings.json`,
`bitrix-snapshot.tar.gz` и распакованный `bitrix-snapshot\`.

Дополнительные аргументы `make-snapshot.php` передаются переменной, например
`set SNAPSHOT_ARGS=--skip-db`. Не открывать отчёт — `set NO_OPEN=1`, не ждать
нажатия клавиши — `set NO_PAUSE=1`, другая папка результата —
`set BITRIX_SNAPSHOT_DIR=D:\audit`.

На Linux `.bat` не нужен: снимок и отчёт — две команды.

```bash
php /tmp/bitrix-tools/make-snapshot.php --docroot=/var/www/site --out=/tmp/site-snapshot.tar.gz
mkdir -p /tmp/site-report
tar -xzf /tmp/site-snapshot.tar.gz -C /tmp/site-report
# отчёт уже внутри: /tmp/site-report/bitrix-snapshot/report.html
```

## Опции `make-snapshot.php`

| Опция | Смысл |
|---|---|
| `--docroot=` | корень сайта (где лежит `bitrix/`), обязателен |
| `--out=` | путь к архиву; по умолчанию системный tmp. Внутри `DOCUMENT_ROOT` запрещён (код 3) |
| `--keep` | оставить временный каталог сборки для разбора |
| `--skip-db` | не снимать DDL (не рекомендуется: без схемы теряется половина смысла) |
| `--skip-meta` | не собирать `bitrix_metadata.json` |
| `--skip-runtime` | не собирать `data/runtime.json` (настройки, агенты, события) |
| `--url=` / `--external-url=` | адрес сайта для внешней проверки: TLS, редирект, заголовки, служебные пути, TTFB → `data/external.json`; без него шаг пропускается; с `--lighthouse` тот же адрес идёт в Lighthouse |
| `--external-file=` | готовый `data/external.json` (снятый `check-external.php --url=…` отдельно): копируется в снимок без нового GET-запроса; файл проверяется по формату `elv-bitrix-external/1` (не пустой, ≤ 2 МБ, все секции, `http(s)` URL), битый отклоняется с предупреждением; с `--url=` одновременно не используется |
| `--lighthouse` | лабораторный замер Lighthouse по `--url=` (3 прогона, медиана) → `data/lighthouse.json`; без `--url=` — предупреждение и файла нет; ошибка замера — предупреждение, снимок собирается; нужны Node.js, Chrome и `lighthouse` в PATH |
| `--web-php=` | JSON раздела `php`, собранный в веб-процессе (`elv-audit.php`): подменяет `php` в `runtime.json` после CLI-сборки, чтобы веб-настройки PHP не становились `no_data` при `runner: spawn`; CLI-данные и битый файл игнорируются |
| `--skip-external` | не выполнять внешнюю проверку, даже если `--url=` указан |
| `--no-report` | не собирать `report.html` и `data/findings.json` |
| `--no-secret-check` | не падать на найденных секретах, только предупредить |
| `--exclude=` | путь (файл или каталог), который не попадает в снимок; можно повторять |
| `--max-file-bytes=` | лимит одного файла кода, по умолчанию 2 МБ |

Коды выхода: `0` — готово, `2` — аргументы/каталог, `3` — архив внутри
сайта, `4` — нет кредов БД или не снялась схема, `5` — найдены секреты.

Фильтр каталогов устроен по конкретным путям, а не по любому имени сегмента:
`local/cache`, `local/managed_cache`, `local/tmp`, `bitrix/cache`,
`bitrix/managed_cache`, `bitrix/stack_cache`, `bitrix/tmp` не попадают в
снимок, а `local/modules/vendor/lib/cache/` с настоящими классами остаётся.
Сегментно (`на любой глубине`) выкидываются только `node_modules`, `.git` и
`.svn`. Без `--exclude` в архив не попадают сама аудит-страница, её папка и
`elv-audit-data/`.

## Что внутри архива

```
bitrix-snapshot/
  bitrix_metadata.json   версия ядра, модули, инфоблоки, HL, сайты, шаблоны
  data/runtime.json      шаблон, опции, безопасность, robots, sitemap, .htaccess,
                         структура .settings.php, агенты, события
  data/external.json     внешний контур: TLS, редирект, заголовки, коды путей, TTFB
                         (только при сборке с --url=)
  data/server.json       серверные факты opt-in (check-server.php): PHP-лимиты,
                         MySQL, права, cron, SSH, бэкапы (если приложен к снимку)
  data/lighthouse.json   лабораторный замер Lighthouse: версия, оценки, метрики,
                         медиана прогонов (только при --lighthouse --url=)
  db_schema.sql          только DDL, без INSERT и паролей
  data/findings.json     проверки, находки, зависимости — машинный разбор
  report.html            самодостаточный отчёт (инлайн-CSS, без CDN и JS)
  code/local/            кастомный код: компоненты, модули, php_interface, шаблоны
  code/bitrix/templates/ пользовательские шаблоны (без .default, landing24, bitrix24, mail_*)
  code/bitrix/php_interface/ старый php_interface без dbconn.php и after_connect*.php
  code/public/           публичные PHP, меню, .htaccess, urlrewrite.php, robots.txt,
                         sitemap.xml, sw.js, manifest.webmanifest, offline.html,
                         composer.json/composer.lock
  file_tree.txt          отсортированное дерево файлов кода
  manifest.json          версия, метод DDL, счётчики, предупреждения
```

Чего в архиве нет и почему:

- ядро `bitrix/modules`, `bitrix/admin`, `upload/` — это не кастомный код;
- кеш и временные файлы: `local/cache`, `local/managed_cache`, `local/tmp`,
  `bitrix/cache`, `bitrix/managed_cache`, `bitrix/tmp` (иначе архив раздувается,
  а классы в `local/.../lib/cache/` при этом сохраняются);
- `.settings.php`, `dbconn.php`, `.env`, `*.pem`, `*.key`, дампы и логи;
- медиа и шрифты (`*.png`, `*.jpg`, `*.woff2`, `*.pdf` и т. п.) — ИИ-разбору
  они не нужны, а размер растят в разы. SVG и CSS/JS остаются: это текст.

## Настроечный слой (`data/runtime.json`)

`export-runtime.php` отвечает на вопросы, которые по коду не видны:

| Раздел | Источник | Что внутри |
|---|---|---|
| `sites` | `b_lang` + `b_site_template` | активный шаблон сайта, все шаблоны с сортировкой и условием |
| `options` | `b_option` | только белый список: `vendor`, `update_use_https`, `secure_logout`, `secure_auth_forms`, `optimize_css_files/js`, `control_file_duplicates`, `update_site`, `agents_use_crontab`, `antivirus_*`, `sec_actualize_vendor_notifications`, `wwall_actualize_rules`, галки CAPTCHA/сессий/журнала; плюс счётчики опций по модулям и список известных-но-отсутствующих ключей |
| `security.checks` | панель «Безопасность» (`security/admin/security_panel.php`) | 20 галок «включено/нет» с подписями: фильтр, его журнал, 2FA и её обязательность, резервные коды, подпись ссылок и Referer, сессии в БД, события безопасности в БД, проверка целостности ядра и публичной части, CAPTCHA регистрации и восстановления, `secure_logout`, `secure_auth_forms`, защищённые cookie, `session_auth_only`, HTTPS, журнал входов |
| `security.settings` | `b_option` + `default_option.php` | эффективные значения модуля `security` (фильтр, IP-правила, OTP, антивирус, редиректы, проверка целостности) и модуля `main` (CAPTCHA, сессии, cookie, регистрация); `defaulted` перечисляет ключи, которых в БД нет и которые взяты из умолчаний модуля |
| `security.event_log` | `b_option` `main` | какие события пишутся в журнал: успешный и неуспешный вход, выход, регистрация, смена/запрос пароля, удаление пользователя, группы |
| `security.counts` | `b_sec_*`, `b_group`, `b_user` | IP-правила, белый список, правила WAF, маски фильтра и X-Frame, активные сессии, пользователи с 2FA, резервные коды, находки антивируса, результаты «Проверки системы», группы с политикой паролей, число пользователей и админов (только числа) |
| `security.admin_policy_level` | `CCheckListTools::AdminPolicyLevel()` | уровень политики группы администраторов: `high` / `middle` / `low`; политика группы (`b_group.SECURITY_POLICY`) — по требованиям к паролю и сессии, без пользователей |
| `cache` | `b_option` + `bitrix/.settings.php` | `optimize_css_files`, `optimize_js_files`, `agents_use_crontab`; физический тип кеша — в разделе `settings_php` |
| `robots` | `robots.txt` | разобранные директивы: `User-agent`, `Allow`, `Disallow`, `Sitemap`, `Host`, `Clean-param`, комментарии, sha256 файла; правила разложены по группам (`groups`, до 40 групп), флаги `blocks_all` — только для `*`/Yandex/Google, `blocks_all_bots` — сколько посторонних `User-agent` закрыто целиком, `closes_admin`, `closes_service`, `closes_dynamic` — по правилам основных групп. `Disallow: /` для BadBot больше не выглядит как «сайт закрыт целиком» |
| `sitemap` | `sitemap*.xml` + `b_seo_sitemap` | какие файлы карты лежат в корне, размер и sha256; сколько записей в таблицах генератора `seo` |
| `htaccess` | `.htaccess` (корень, `upload/`, `bitrix/`) | наличие, размер, sha256 и защитные директивы: `php_flag engine off`, `deny from all`, `Options -Indexes`, `LimitRequestBody`, редирект на HTTPS, число `RewriteRule`, список `Header`, полный текст (≤ 8 КБ) |
| `upload` | `upload/` (живое дерево) | PHP-файлы в медиакаталоге: наличие, сколько найдено, до 20 относительных путей; в архив ничего не копируется, дерево читается при сборе `runtime.json` |
| `settings_php` | `bitrix/.settings.php` | только структура: список секций, какие секции отсутствуют и работают по умолчанию (обычно `cache`, `session`, `log`), безопасные значения (`cookies.secure`, `cookies.http_only`, `exception_handling.debug`, `messenger.run_mode`), сводка по соединениям БД (`localhost`/`remote`, задан ли пароль) и список скрытых путей |
| `dbconn` | `bitrix/php_interface/dbconn.php` | три константы без выполнения файла: `BX_CRONTAB_SUPPORT`, `DBDebug`, `BX_FILE_PERMISSIONS` — значение и исходный литерал (`true`, `false`, `0644`); логин и пароль БД не выгружаются, выражение вроде `getenv(...)` даёт `value: null` |
| `db` | `information_schema`, `b_event`, `b_user` + `b_user_group`, `SHOW VARIABLES` | только `SELECT`/`SHOW VARIABLES`: размеры (таблиц, байты данных и индексов, до 10 крупнейших с `TABLE_ROWS` как оценкой), очередь писем (`b_event`: всего, в ожидании, зависло дольше 24 ч, дата старейшего), администраторы (группа 1: сколько активных, кто ни разу не входил, кто не заходил 180+ дней) и `variables` — белый список переменных MySQL: `version`, `innodb_buffer_pool_size`, `key_buffer_size`, `max_connections`, `slow_query_log`, `long_query_time`, `tmp_table_size`, `max_heap_table_size`, буферы сортировки/соединения, `max_allowed_packet`, `sql_mode`, кодировка и `wait_timeout`. Логины и e-mail не выгружаются — только ID и давность входа |
| `tree` | живое дерево: корень, `local/`, `init.php`, `hygiene` | `exposed` — служебные пути в корне (`.git`, `.svn`, `.hg`, `.bzr`, `.env`): тип, число файлов, объём, закрыты ли правилом в корневом `.htaccess`; `code` — файлы `local/` с вызовами `eval`, `base64_decode`, `gzinflate` (кеш и `tmp` пропускаются, файлы больше 512 КБ — только в счётчике); `init` — `local/php_interface/init.php` и `bitrix/php_interface/init.php`: размер, строки, число `require`/`include`, sha256. `hygiene` — гигиена веб-корня: объекты с правом записи для всех (первый уровень корня, `upload`, `local`, `bitrix`, до 50), дампы и архивы в корне (`.sql`, `.zip`, `.tar.gz` и т. п.), размеры и число файлов в штатных каталогах кеша, свободное место и процент на диске. Содержимое и пути за пределы корня не выгружаются |
| `shop` | `b_sale_order`, `b_sale_pay_system`, `b_sale_delivery`/`b_sale_delivery_handler`, `b_catalog_product`, `b_catalog_price`, `b_sale_exchange_log`/`b_sale_exchange_log_1c` | только `SELECT` и агрегаты: заказы (всего, за 30 дней, дата последнего, неоплаченные старше 7 дней без завершённых заказов со статусом `F`, отменённые), платёжные системы (всего и включённых), доставки (имя прочитанной таблицы, всего и включённых), каталог (товаров и с ценой > 0), журнал обмена с 1С (записей и дата последней). Перед запросом наличие таблицы и колонки проверяется по фактической схеме (`SHOW COLUMNS`), поэтому переименованная таблица или другое имя журнала дают честный `no_data`, а не падение. Суммы заказов, корзины, логины покупателей и содержимое журнала не выгружаются; нет таблицы — `false`, а не ошибка |
| `php` | процесс сбора | SAPI (`cli`, `fpm-fcgi`, `apache2handler`), версия и `PHP_VERSION_ID`, флаг `is_web`: версия веб-процесса известна только при сборе через `elv-audit.php`, CLI-прогон честно помечает `is_web: false`. Для веб-процесса дополнительно: `opcache` (доступность, включённость, память, hit rate), `display_errors`, `session` (`save_path`, `cookie_httponly`, `cookie_secure`, `use_only_cookies`, `use_strict_mode`). Из CLI эти поля не собираются — отчёт честно даёт `no_data` |
| `core` | `SM_VERSION` + `SM_VERSION_DATE` + хеши ключевых файлов | версия ядра, дата сборки и возраст в днях; дата берётся из константы, а если ядро не загружено — из `bitrix/modules/main/classes/general/version.php` как текст. `hashes` — SHA-256 шести ключевых файлов ядра (`version.php`, `include.php`, `main.php`, `tools.php`, `module.php`, `dbconn.php`), которых нет — в `missing` |
| `agents` | `b_agent` | ID, модуль, активность, период, следующий запуск, имя агента (обрезка 500) |
| `events` | `b_module_to_module` | `FROM_MODULE_ID`, `MESSAGE_ID`, `TO_MODULE_ID`, `TO_CLASS`, `TO_METHOD`, `SORT` + сводка по модулям-источникам |

Правила безопасности:

- значения фильтруются белым списком имён — `~crypto_*`, `~license_*`,
  `admin_passwordh`, пароли, токены и `server_uniq_id` не выгружаются вовсе;
- для `admin_lid`, `signer_default_key`, `redirect_sid`, `ipcheck_disable_file`
  пишется только факт наличия, без значения;
- значения опций из белого списка маскируются только по шаблонам секретов
  (AWS, GitHub, Slack, Stripe, OpenAI, PEM, URL с паролем) — иначе галка
  `captcha_restoring_password` превращалась бы в `***` из-за слова `password`
  в имени; совпал шаблон — `***`;
- `.settings.php` не копируется: выгружаются имена секций и флаги, а
  `connections.*.login/password` и `crypto.crypto_key` попадают в `redacted`;
- `dbconn.php` не выполняется: три константы читаются как текст, логин и
  пароль БД в выгрузку не попадают;
- длинные значения обрезаются до 200 символов, имена агентов — до 500;
- счётчики пользователей — только числа, без строк и e-mail.

Почему `security.settings` показывает умолчания: в `b_option` хранятся только
сохранённые значения, а «галка снята» и «до вкладки не доходили» выглядят
одинаково — строки просто нет. Поэтому для каждого ключа подставляется
значение из `security/default_option.php` или из вкладки «Авторизация»
`main/options.php`, а `defaulted` говорит, что именно взято из умолчаний.

## Внешний контур (`data/external.json`)

Снимок файлов и БД не видит того, что сервер отдаёт снаружи. `check-external.php`
собирает только эти факты и не пишет в сайт: GET-запросы без авторизации и форм,
тела ответов обрезаются до 2 КБ и в JSON не сохраняются — остаются коды,
заголовки и вердикты.

```bash
php /tmp/bitrix-tools/check-external.php --url=https://site.example/ \
    --out=/tmp/site-report/bitrix-snapshot/data/external.json \
    --findings=/tmp/external-findings.json
```

| Что | Как проверяется |
|---|---|
| `tls` | соединение на 443 с проверкой цепочки (`verify_peer`); если проверка не прошла — повтор без неё, чтобы прочитать срок и издателя. В выгрузке: протокол, шифр, CN, издатель, даты, `days_left`, `verified` |
| `redirect` | запрос на `http://` того же хоста: код и `Location`; `https_ok` — ведёт ли редирект на HTTPS |
| `headers` | заголовки главной: HSTS (только для HTTPS), `X-Content-Type-Options: nosniff`, `X-Frame-Options` или CSP `frame-ancestors`, CSP, `Referrer-Policy` |
| `paths` | 12 служебных путей: `.git/HEAD`, `.git/config`, `.svn/entries`, `.hg/requires`, `.env`, `bitrix/.settings.php`, `bitrix/php_interface/dbconn.php`, `local/php_interface/init.php`, `bitrix/backup/`, `bitrix/tools/`, `1c/`, `upload/` |
| `ttfb` | медиана и p90 ожидания сервера (`STARTTRANSFER_TIME − PRETRANSFER_TIME`) по 3 запросам к главной; подключение (DNS + TCP + TLS) — отдельно `connect_ms` (`PRETRANSFER_TIME`). Стримовый fallback помечен как «включая подключение» |
| `static` | первый локальный CSS/JS/изображение главной: код, `Content-Encoding`, `Cache-Control`/`Expires`, наличие сжатия и кеширования |
| `seo` | разбор HTML главной без сохранения: `title`, `description`, `h1` (ровно один), `canonical` и совпадение хоста, изображения без `alt` |
| `sitemap` | GET `/sitemap.xml`: код, `Content-Type`, признак индекса sitemap, число URL, ошибка соединения |
| `paths.baseline` | ответ на заведомо несуществующий путь: если сервер отвечает 200, коды путей недостоверны (софт-404), проверка честно даёт `no_data` |
| `paths.waf_suspected` | массовые 403 на служебных путях без единого `exposed`: проверка отдаёт `warning` «возможна блокировка WAF/CDN», а не `exposed`/ложный `critical` |

Вердикты по путям: `exposed` (служебный файл отдаёт содержимое — critical),
`executes` (PHP ответил непустым телом — warning), `listing` (листинг каталога —
warning), `blocked` (401/403/404/410/429), `redirect`, `neutral` (PHP выполнился
и ничего не вывел — не находка), `soft_404`, `open` (каталог отвечает без
листинга), `unknown`. Точность вердиктов: для VCS проверяются признаки формата
(`HEAD` — `ref:` или 40 hex, `config` — `[core]`, `.svn` — формат `entries`,
`.hg` — маркеры `requires`); HTML-страница никогда не считается утечкой VCS,
PHP-путь — утечкой только при ответе не-HTML, начинающемся с PHP-тега, `.env` —
только при непустом ответе с `KEY=VALUE`. Коды ответов и байты пишутся в
`paths.items`, поэтому видно, что именно проверено.

`make-report.php` берёт `external.json` из `<snapshot>/data/` сам или по
`--external=ФАЙЛ`. Без файла восемь проверок `http.*` (`http.tls`, `http.redirect`,
`http.headers`, `http.paths`, `http.ttfb`, `http.static`, `http.seo`,
`http.sitemap`) дают `no_data` с причиной, а не «чисто». Готовый `external.json`
можно приложить к снимку без нового GET-запроса: `make-snapshot.php
--external-file=PATH` (файл проверяется `elv_external_read_file()`); веб-страница
`elv-audit.php` передаёт его тем же флагом или берёт URL только из
`ELV_AUDIT_EXTERNAL_URLS`. Отдельный запуск с
`--findings=` печатает те же проверки и карточки находок в общем формате
отчёта — удобно проверить сайт без снимка. `Content-Security-Policy` и
`Referrer-Policy` — «мягкие» заголовки (`info`), `warning` остаётся для HSTS,
`nosniff` и защиты от фреймов. TLS разбирается и для объекта
`OpenSSLCertificate` в PHP 8; при отказе разбора причина пишется в `reason`.
Если запрос не получил HTTP-кода (код `0` — обрыв соединения, таймаут, отказ
TLS), проверка получает `no_data` с причиной из `paths.unreachable`, а не
ложное «чисто». Флаг `--insecure` отключает проверку TLS-цепочки (самоподписанный
стенд): в фактах пишется `insecure: true`, а `http.tls` при непроверенной цепочке
даёт `warning` («сертификат не прошёл проверку»), не `pass`.

## Сервер (`data/server.json`) — opt-in, только чтение

Снимок видит `DOCUMENT_ROOT` и схему БД, но не лимиты PHP веб-процесса, права,
cron, SSH и бэкапы. `check-server.php` — отдельный CLI-сборщик для владельца
или администратора сервера: запускается вручную (opt-in), ничего не пишет в
сайт или БД, не меняет настройки и не читает тела приватных ключей и бэкапов.
Результат — `elv-bitrix-server/1` в `--out`, обязательно **вне**
`DOCUMENT_ROOT` (иначе код 3).

```bash
php /tmp/bitrix-tools/check-server.php --docroot=/var/www/html \
  --out=/tmp/site-report/bitrix-snapshot/data/server.json \
  --web-php=/tmp/web-php.json \
  --backup-path=/var/backups --backup-max-age=7
```

| Опция | Смысл |
|---|---|
| `--docroot=` | корень сайта, обязателен; только чтение |
| `--out=` | файл JSON, обязателен; внутри `DOCUMENT_ROOT` запрещён (код 3) |
| `--web-php=` | JSON веб-процесса (`sapi`, `version`, `limits`, `opcache`, `display_errors`) из `elv-audit.php`/`export-runtime.php`; без него веб-лимиты не проверяются и `server.php_limits` честно даёт `info`/`no_data` |
| `--db-host=`, `--db-port=`, `--db-name=`, `--db-user=` | параметры MySQL; также берутся из переменных `ELV_SERVER_DB_*`; пароль — только из `ELV_SERVER_DB_PASSWORD` или `--db-settings=` (аргумент `--db-password=` отклоняется с кодом 2, чтобы не светить пароль в `ps`); пароль в JSON и сообщения об ошибках не попадает |
| `--db-settings=` | `.settings.php`, откуда прочитать соединение в память; файл подключается через `include` (PHP-код выполняется локально на сервере владельца, как в Битриксе), результат в JSON не попадает; по умолчанию `$docroot/bitrix/.settings.php` |
| `--backup-path=` | путь к файлу или каталогу бэкапов, можно повторять; проверяются только `stat`/mtime (до 2000 файлов в каталоге), содержимое не читается |
| `--backup-max-age=` | максимальный возраст свежей копии в днях, 1–3650 (по умолчанию 7) |
| `--restore-verified[=YYYY-MM-DD]` | отметка, что восстановление проверено человеком; без неё `server.backups` не может стать `pass` |

Что собирается: лимиты PHP CLI и веб-процесса (`memory_limit`,
`max_execution_time`, `upload_max_filesize`, `post_max_size`, `max_input_vars`,
OPcache, `display_errors`); `SHOW GLOBAL STATUS` и `SHOW REPLICA STATUS` MySQL
(только чтение; без прав `REPLICATION CLIENT` репликация остаётся `no_data`);
владелец, группа, права и `world_writable` штатных путей сайта + `umask`;
`crontab -l` и `/etc/cron.d` с вычисткой секретов из строк и свежесть журналов
cron по mtime; флаги `PasswordAuthentication`/`PermitRootLogin` из
`/etc/ssh/sshd_config` и наличие ключей (glob/stat, без чтения); свежесть
бэкапов и отметка восстановления. Коды выхода: `0` — файл записан, `1` — ошибка
выполнения, `2` — аргументы/нет docroot, `3` — `--out` внутри сайта. Прямой
веб-вызов получает 404.

Отчёт берёт `<snapshot>/data/server.json` сам (`elv_report_server_load()`):
файла нет — отчёт не меняется (эталонные 87 проверок, 48/100, 15 доменов,
18 ручных пунктов); JSON битый, чужого формата, неполный или с секретом/приватным
ключом — одна проверка `server.file` со статусом `no_data` и безопасной
причиной, без падения и без вывода значения. Валидный файл добавляет 9 проверок
домена «Сервер (opt-in сбор)» группы «Инфраструктура»: `server.file`,
`server.php_limits`, `server.mysql_status`, `server.mysql_replica`,
`server.files_ownership`, `server.cron_schedule`, `server.cron_log`,
`server.ssh`, `server.backups`, а также заменяет `not_checked` ручного
чек-листа (`server`, `db`, `backup`) и инфраструктурных пунктов (`ssh`,
`php-fpm`, `mysql`, `backup`, `perms`, `cron`) реальными статусами. Свежий
бэкап без отметки восстановления — `manual`/`info`/`warning`, но не `pass`;
подтверждённое восстановление снимается только человеком. `not_checked.integrations`
и `not_checked.load` остаются `not_checked`.

## Отчёт по снимку (`report.html` и `data/findings.json`)

Отчёт собирается из того, что уже лежит в снимке: `manifest.json`,
`data/runtime.json`, `db_schema.sql`, `code/`. Новых запросов к сайту и к БД
он не делает, ничего не исправляет и в базу не пишет: автофикса в снимке нет.
Публичного адреса у отчёта тоже нет — это файл, а не веб-страница сайта.

```bash
php /tmp/bitrix-tools/make-report.php --snapshot=/tmp/bitrix-snapshot
```

`make-snapshot.php` вызывает его сам после сборки; `--no-report` отключает.
Отдельный запуск нужен, когда снимок уже распакован или его пересматривают
без повторного обхода файлов.

Что проверяется:

| Блок | Примеры проверок |
|---|---|
| Безопасность | 20 галок панели «Безопасность» (фильтр, 2FA и её обязательность, CAPTCHA, `secure_auth_forms`, cookie, журнал входов, целостность), антивирус, «Проверка системы», политика админов |
| Индексация | `robots.txt` найден, сайт не закрыт целиком, админка закрыта, карта сайта есть и не битая ссылка из `robots.txt` |
| Файлы и веб-сервер | корневой `.htaccess` и `RewriteRule`, `Options -Indexes`, HTTPS-редирект, `LimitRequestBody`, `upload/.htaccess` и запрет PHP в `upload/`, PHP-файлы в `upload/` по живому дереву, `bitrix/.htaccess`, гигиена дерева: `tree.world_writable`, `tree.dumps`, `tree.cache_size`, `tree.disk_free` |
| Настройки PHP | `bitrix/.settings.php`, отладка исключений, `cookies.secure`, локальная или удалённая БД; для веб-сбора — `php.opcache`, `php.display_errors`, `php.session` |
| Агенты | выключенные, `RETRY_COUNT > 0`, режим cron |
| События | обработчики зарегистрированы, дубли ключей |
| Кеш и шаблон | объединение CSS/JS, активный шаблон есть в коде (`.default` — норма, если в `b_site_template` строки нет) |
| База и снимок | таблицы в DDL, отсутствие `INSERT INTO`, движок таблиц (MyISAM — находка), размеры БД, очередь `b_event`, администраторы без входа, переменные MySQL `db.innodb_buffer` / `db.slow_log`, файлы кода, предупреждения сборки |
| Внешний контур | 8 проверок по `data/external.json`: срок и цепочка TLS, редирект HTTP→HTTPS, защитные заголовки, коды служебных путей (+ WAF/CDN), TTFB без подключения, сжатие/кеш статики, SEO-теги главной, sitemap по HTTP |
| Сервер (opt-in) | 9 проверок по `data/server.json`: лимиты PHP веб-процесса, `SHOW GLOBAL STATUS`, `SHOW REPLICA STATUS`, права/umask, расписание и журнал cron, флаги SSH, свежесть бэкапов и отметка восстановления |
| Инфраструктура | `php.web_version`, `php.opcache`, `php.display_errors`, `php.session`, `core.age`, `core.hashes` |
| Покрытие и выжимка | в `summary` — `coverage` (проверено / `no_data` / `not_checked` / `not_applicable`), в `domains` — проверки и баллы по каждому домену, `ai_summary` — 1–2 абзаца фактов для ИИ |
| Не проверялось | честный список того, что снимок не видит: сервер и ОС, тюнинг БД, бэкапы, интеграции, нагрузка |

Отдельный раздел «Ручной чек-лист» — рабочий список по четырём слоям
(инфраструктура, ядро и код, интеграции, безопасность и данные), 18 пунктов.
У каждого пункта: что смотреть, где смотреть (админка, SSH, логи, HTTP), норма,
статус (`вручную`, `не проверялось`, а при валидном `data/server.json` — `норма`,
`внимание` или `не применимо`), причина, почему автоматика его не закрывает, и
пустая клетка «Отметка» для человека. Отчёт отметки не выдумывает: статус из
фактов сервера — только то, что собрал `check-server.php`; список печатается,
сохраняется в `findings.json` и прикладывается к акту.

Слой «Безопасность и данные» получает статусы из самих проверок отчёта, а не
только из `server.json`: `admins` — по 2FA, политике админов и входам
администраторов (при проблемах `warning`, при чистой картине `info`, но никогда
не `pass`: список пользователей и пароли остаются ручными); `tls` — по
`http.tls`, `http.redirect`, `http.headers` (HTTPS без ошибок — `pass`, HTTP —
`not_applicable`, неполные заголовки — `info`, ошибки — `warning`); `surface`
— по `http.paths`, `robots.closes_admin`, `htaccess.upload`,
`htaccess.upload_php`, `upload.php_files` (`pass` только когда все пять
проверок `pass`). Без нужных проверок (`no_data`/отсутствуют) пункты остаются
`manual`, чтобы «нет данных» не становилось `pass`. `pdn` остаётся `manual`:
юридические документы автоматика не оценивает.

Пункты «Ядро и код» и «Интеграции» тоже обновляются по фактам отчёта, но
только частично и без выдуманного `pass`:
- `update` по `core.age`: `warning`/`critical` — тот же статус, свежее ядро —
  `info` с пометкой, что лицензия, установленные модули и отложенные
  обновления проверяются вручную; без проверки/`no_data` — `manual`;
- `mail` по `db.event_queue`: застрявшая очередь — `warning`/`critical`,
  пустая/чистая — `info` с пометкой, что реальное тестовое письмо, SMTP и
  журнал отправки — вручную; без данных — `manual`;
- `load` по `http.ttfb`: медленный ответ — `warning`/`critical`, быстрый —
  `info` с пометкой, что нагрузка под целевым RPS и Core Web Vitals (LCP/CLS)
  — вручную; без данных — `manual`;
- `1c`: без магазина (`shop.modules` = `not_applicable`) —
  `not_applicable`; с магазином `shop.exchange_1c` `warning`/`critical` — тот
  же статус, `pass` — `info` с пометкой о ручной проверке полноты каталога,
  заказов и статусов; `shop.exchange_1c` = `not_applicable` —
  `not_applicable`; без проверки — `manual`;
- `payments`: без магазина — `not_applicable`; проблемы в
  `shop.pay_systems`/`shop.delivery` — `warning`/`critical` (с перечнем
  недостающих данных); чисто только когда обе проверки есть и `pass` — `info`
  с пометкой, что тестовая оплата, ключи и чеки вручную; неполный чистый
  набор — `manual`;
- `scenarios`, `links`, `services` и `pdn` автоматика не меняет: их результат
  виден только при ручной проверке.

У каждой проверки есть статус: `pass`, `warning`/`critical` (находка),
`not_applicable` (не применимо: например, CAPTCHA при выключенной регистрации),
`no_data` (модуль не установлен или таблицы нет) и `not_checked`. В «в норме»
считается только `pass`; `no_data` и `not_checked` не дают штрафа, но и не
выглядят как «чисто» — в таблице видно «нет данных» и «не проверялось», а в
`findings.json` у таких проверок заполнено поле `reason` — причина, по которой
она не выполнена. Настройка, которой нет в БД, показывает значение из умолчаний,
а не пустоту.

Статусы в `report.html` различаются не только цветом: у каждого своя иконка,
подпись и класс (`td.st.ok/fail/critical/info/nodata/notchk/na`), а легенда из
семи строк печатается вместе с отчётом. В сводке — полоса покрытия и разбивка
по статусам, ниже топ-3 «что чинить первым»; после сводки — легенда, «Что уже
сделано хорошо» (до 7 значимых `pass`) и план работ по трудозатратам
(«Быстрые победы», «Средне», «Требует разработчика/DevOps»). У каждой находки
бейджи `severity` и `effort`, а последствие (`effect`) вынесено в блок «Риск»
по критичности. В таблице доменов — иконки и полосы покрытия; в подвале —
команда выгрузки реестра и сворачиваемый глоссарий из 13 терминов. Всё это
инлайн-CSS без JS и CDN; `@media print` сохраняет смысл в ч/б (рамки, иконки,
полосу критичности), убирая заливку.

Дополнительно 17.12.2026:

- у каждой находки есть якорь `id="finding-<id>"` и видимый ID; рядом с
  оценкой — разбивка `100 − 15×критично − 5×внимание − 1×к сведению = N` и
  пошаговый расчёт (нули не скрываются, штраф больше 100 даёт 0);
  оглавление `position: sticky`, в печати и на узком экране остаётся
  читаемым;
- при `no_data > 0` выводится блок «Как получить полный отчёт» с 4 действиями
  (пересборка снимка, `--url=`, веб-PHP, дата ядра), числом закрываемых
  проверок и предупреждением, что после пересборки оценка может снизиться;
  без `no_data` блока нет; статусы `no_data`/`not_checked`/`not_applicable`
  не меняются;
- `--statuses` (JSON-карта `id → open|fixed|accepted` или путь к файлу)
  доходит до карточки находки и сводки: закрытые и принятые находки видны
  как `исправлен` / `принят: решено не исправлять`; без карты HTML не
  меняется;
- рядом с `report.html` пишутся `report.doc` (копия HTML с Word MIME/`ProgId`
  и UTF-8 BOM, без DOCX/PHPWord) и `report-editor.html` (встроенный JSON,
  `open`/`fixed`/`accepted`, комментарий, `localStorage` с ключом `storeKey`
  из снимка и набора находок, скачивание `statuses.json` и черновика
  `editor-draft.json` с комментариями, импорт `statuses.json`/черновика,
  копирование находки в JSON для Jira и команды пересборки); `report.html`
  остаётся read-only без `<script>`, `<select>`, `<input>` и
  `contenteditable`. Интерактивная работа по `file://` проверяется в
  Chrome/Edge: `node tools\bitrix\tests\editor-browser.mjs` (Node.js 22+, в
  `scripts\gate.bat` не входит — нужен браузер);
- `--csv-dir=tasks/` пишет 6 CSV (`summary`, `findings`, `checks`, `manual`,
  `deps`, `domains`) с UTF-8 BOM, разделителем «;», CRLF и экранированием
  формул; ссылки в подвале относительные и появляются только на
  существующие файлы (`report.doc`, `findings.json`, `tasks/summary.csv`,
  `report-editor.html`, `report.pdf` — если он есть).

Дополнительно 18.12.2026:

- сводка и сравнение: в шапке `#hero` — оценка, «Пройдено N из M применимых»,
  «Покрытие M из K», пометка «Оценка по найденному, не рейтинг сайта.» и
  `hero-top3`; в `#exec-summary` те же числа и формула; в
  `compare-reports.php`/`comparison.json` — `three.before`/`three.after`
  (оценка, пройдено/применимых, покрытие) и `comparability` (`comparable`,
  `label` «набор проверок изменился — дельта не сопоставима» / «набор
  проверок не изменился», число новых и пропавших проверок, версии
  инструментов), целочисленная `delta.score`, в HTML — класс `warn`;
- визуальный слой, печать и доступность: плавная прокрутка с уважением
  `prefers-reduced-motion`, `:hover`, `:target`, фиксированная кнопка
  «Наверх» (`.to-top` → `#top`), мобильные медиа-запросы, сортировка доменов
  по штрафу и подписи, `tabular-nums`, штриховка `no_data`/`not_checked`
  (различимы не только цветом), `break-inside: avoid` у карточек и
  `.full-report`, в печати `details.group > *` раскрываются, а `nav.toc`
  остаётся списком (без `display:none`); ячейки статусов — с `aria-label`
  («Статус проверки: …», «Статус пункта: …»), все заголовки таблиц —
  `<th scope="col">`;
- `report-editor.html`: ручной чек-лист редактируется (таблица `#manual-tbl`:
  статус, комментарий, прогресс «Заполнено N из M»), фильтры и сортировка
  находок, массовая установка статуса видимым строкам («Применено к видимым:
  N»), копирование ссылки («Ссылка скопирована»), пометка несохранённых
  строк `.dirty`, выгрузка `editor-statuses.csv` (UTF-8 BOM, заголовок
  `section;id;severity;domain;title;effort;status;comment`, CRLF), черновик
  `{statuses, comments, manual}`; `report.html` по-прежнему read-only;
- `tools/bitrix/tests/baseline.json` — эталон `elv-bitrix-baseline/1`:
  версия инструментов, число smoke, отчёт `87/48/16` и ключевые подписи
  (легенда, формула, итог, приватность). Гейт сверяет с ним документы,
  отчёт и пропуски smoke: без эталонного снимка Lighthouse-блок пропускает
  9 проверок, вывод — «316 (пропущено: 1)», с ним — 325 и 0 пропусков.

У каждой находки в `findings.json` и в HTML есть карточка для ручной работы:

| Поле | Что внутри |
|---|---|
| `domain` | домен проверки: `security`, `seo`, `files`, `config`, `agents`, `events`, `performance`, `template`, `data`, `code`, `external`, `snapshot`, `infrastructure`, `manual` |
| `recommendation` | что сделать: настройка в админке, правка конфига или шага сборки |
| `effect` | что будет, если не чинить: последствие для сайта и бизнеса |
| `effort` | ориентир трудозатрат по домену (`≈0,5 ч администратора`); это не замер, точные часы зависят от проекта |
| `recheck` | минимальная проверка после исправления: команда, путь в админке или SQL |

У каждой находки также есть объект, доказательство (имя опции и значение) и
заголовок. Таблица «Что проверялось» показывает и норму, и провал — видно, что
именно проверено, а не только список претензий.

Как читать:

- **оценка** — `100 − 15×критично − 5×внимание − 1×к сведению`, не ниже 0.
  Это сводка найденного, а не «рейтинг сайта»; формула напечатана в отчёте;
- **критично** — дыра или потеря данных (исполнение PHP в `upload/`, отладка
  на проде, `INSERT INTO` в снимке, сайт закрыт в `robots.txt`);
- **внимание** — настройка выключена и это влияет на защиту или работу
  (2FA, CAPTCHA, журнал входов, карта сайта, падающие агенты);
- **к сведению** — не дефект, а факт для решения (сессии в файлах, удалённая
  БД, нет `LimitRequestBody`).

**Индекс зависимостей** — число связей модуля в снимке: агенты + события
(входящие и исходящие) + опции. Чем выше, тем дороже ошибка в модуле: на
стенде 04 у `main` — 303 связи, у `rest` — 74, у `iblock` — 54.

Отчёт печатается в PDF из браузера: CSS инлайн, внешних шрифтов, картинок,
скриптов и CDN нет, поэтому он открывается и без сайта. Просрочка агентов по
`NEXT_EXEC` намеренно не считается: время хранится в часовом поясе сервера,
который снимку неизвестен, — проверяются только `RETRY_COUNT` и
`agents_use_crontab`.

### Провайдеры проверок (`report/`)

Проверки доменов вынесены из `make-report.php` в отдельные файлы
`tools/bitrix/report/`:

| Файл | Что даёт |
|---|---|
| `providers.php` | реестр провайдеров, загрузка, проверка формата описаний, применение к сборщику |
| `checks-security.php` | 20 галок панели «Безопасность» и счётчики: антивирус, «Проверка системы», политика админов, 2FA |
| `checks-indexing.php` | robots.txt и карта сайта |
| `checks-files.php` | `.htaccess` в корне, `upload` и `bitrix`, PHP в медиакаталоге, гигиена дерева: права 777, дампы в корне, размеры кеша, свободное место |
| `checks-code.php` | живое дерево: служебные пути в корне, `eval`/`base64_decode` в `local/`, размер `init.php` |
| `checks-settings-php.php` | `bitrix/.settings.php`: отладка, Secure-cookie, локальность БД |
| `checks-agents.php` | агенты: выключенные, `RETRY_COUNT`, cron |
| `checks-events.php` | обработчики событий и дубли |
| `checks-cache.php` | объединение CSS и JS |
| `checks-template.php` | активный шаблон есть в снимке |
| `checks-db.php` | DDL, MyISAM, `INSERT INTO`, размер БД, очередь `b_event`, администраторы, `db.innodb_buffer` (буфер ≥ 64 МБ) и `db.slow_log` |
| `checks-shop.php` | магазин: модули `sale`/`catalog`, `shop.orders_data` при нестандартной схеме, заказы и неоплаченные (завершённые статуса `F` исключены), платёжные системы, доставка, товары и цены, обмен с 1С (нет магазина — `not_applicable`) |
| `checks-snapshot.php` | полнота снимка: файлы кода, настроечный слой, предупреждения сборки |
| `checks-infrastructure.php` | PHP процесса сборки, PHP веб-процесса: версия, OPcache, `display_errors`, cookie сессии; возраст и хеши ядра `core.hashes` |
| `checks-external.php` | внешний контур: передаёт факты `elv_external_checks()` — 8 проверок `http.*` |
| `checks-server.php` | загрузка и проверка `data/server.json` (формат, структура, запрет секретов/ключей), 9 проверок `server.*` и статусы инфраструктурных пунктов ручного чек-листа |
| `checks-manual.php` | ручные направления: сервер, тюнинг БД, бэкапы, интеграции, нагрузка; при валидном `server.json` обновляет `not_checked.server/db/backup` и пункты `ssh`/`php-fpm`/`mysql`/`backup`/`perms`/`cron` |
| `checks-lighthouse.php` | скорость (лабораторный Lighthouse): проверок не добавляет, из `data/lighthouse.json` собирает отдельный блок отчёта и вердикты LCP/CLS/TBT |

Провайдер — функция `elv_report_checks_<домен>(array $ctx): array`, которая
получает только факты снимка (`manifest`, `runtime`, `ddl`, `dir`, `external`,
`counts`, `runtime_counts`, `active_template`, `lighthouse`) и возвращает описания проверок
в общем формате: `id`, `group`, `label`, `value`, `ok`, `severity`, `finding`,
`status`, `reason`. Ничего не пишет и не читает с диска; сеть и БД не трогает.

Домен «Безопасность» печатается в двух местах отчёта (галки панели первыми,
счётчики после базы), поэтому у него две функции и две строки в реестре —
порядок проверок в `findings.json` не меняется.

Добавить проверку в домен — это правка файла провайдера, монолит
`make-report.php` не меняется. Новый домен: файл `checks-<домен>.php`, функция
и строка в `elv_report_providers()`; в `elv_report_build()` добавляется один
вызов `elv_report_apply_checks()` в том месте, где домен должен идти по
порядку.

Ошибки не прячутся: неизвестный домен, файл без функции, описание без `id` или
с повтором `id`, недопустимый `status` — исключение, а не тихо пустой раздел
отчёта. Перенесены все домены: в `make-report.php` остались сборка контекста,
шаблонный расчёт активного шаблона, зависимости и сводка — проверок там нет.

### Реестр работ и акт приёмки

Тот же отчёт умеет выгрузить таблицу «проблема → место → что сделать →
статус»: 16 автоматических находок и 18 ручных пунктов, 34 строки. Это рабочий
документ для заказчика и подрядчика, а не ещё один отчёт.

```bash
php /tmp/bitrix-tools/make-report.php --snapshot=/tmp/bitrix-snapshot \
  --registry-csv=/tmp/site-registry.csv --registry-md=/tmp/site-registry.md \
  --statuses=/tmp/statuses.json
```

| Флаг | Смысл |
|---|---|
| `--registry-csv=` | CSV для Excel: UTF-8 BOM, разделитель «;», переводы строк CRLF |
| `--registry-md=` | Markdown: раздел находок и раздел ручного чек-листа |
| `--statuses=` | JSON-карта `id → open\|fixed\|accepted` или путь к JSON-файлу; статусы отражаются и в реестре, и в `report.html` |
| `--csv-dir=` | каталог CSV-пакета (относительно `report.html` или абсолютный): 6 файлов `summary`, `findings`, `checks`, `manual`, `deps`, `domains` с UTF-8 BOM, «;» и CRLF |

Статус ставит исполнитель: по умолчанию находка «открыта», «исправлен» —
проверка пройдена повторно, «принят» — решено не исправлять (риск осознан).
Неизвестные id и недопустимые значения игнорируются: отчёт статусы не
выдумывает. Ручные пункты идут отдельным разделом со статусами `manual` и
`not_checked`: их проверяет человек, а не снимок.

```json
{
  "settings_php.debug": "fixed",
  "robots.sitemap_missing": "accepted"
}
```

### Сравнение прогонов «до/после»

Контрольный аудит после исправлений — основной сценарий, поэтому два отчёта
можно сравнить: `compare-reports.php` показывает, что закрылось, что
появилось и что осталось, и не пересчитывает оценку — берёт её из `summary`
обоих отчётов.

```bash
php /tmp/bitrix-tools/compare-reports.php \
  --before=/tmp/snapshot-old --after=/tmp/snapshot-new \
  --html=/tmp/compare.html --json=/tmp/compare.json
```

Путь — каталог снимка (в нём `data/findings.json`) или сам `findings.json`.
Находки сравниваются по `id`: новый id — «появилась», пропавший — «закрыта»,
тот же id с другой критичностью — «изменилась». Отдельно печатаются проверки:
`appeared`, `disappeared`, `status_changed`, — новая проверка может означать
смену версии инструментов, а не правку сайта. В HTML и JSON также попадают
дельты оценки, критичных, внимания и проверок по доменам.

## PDF отчёта (`report.pdf`)

`report.html` самодостаточен, поэтому PDF — это его печать браузером, без
библиотек и зависимостей. `make-pdf.php` находит Chrome, Edge или Chromium
(сначала `--browser=`, потом `ELV_BROWSER`, потом типовые пути Windows, Linux и
macOS), печатает страницу в headless-режиме и проверяет результат: сигнатура
`%PDF-` и размер файла.

```bash
php tools/bitrix/make-pdf.php \
  --html=snapshot-2026-12-15/bitrix-snapshot/report.html
```

| Опция | Смысл |
|---|---|
| `--html=` | готовый `report.html`, обязателен |
| `--pdf=` | куда писать PDF; по умолчанию рядом с HTML, прежний файл заменяется |
| `--browser=` | путь к Chrome/Edge/Chromium, если автоматический поиск не подошёл |
| `--quiet` | не печатать итог |

Печать идёт с временным профилем браузера, поэтому открытый Chrome не мешает.
Разметка страницы — на усмотрение браузера: колонтитулы отключены, разрывы
таблиц и карточек не настраиваются. PDF пересобирается после каждой правки
шаблона отчёта, иначе он расходится с `report.html`.

## Скорость: лабораторный замер Lighthouse

`check-lighthouse.php` — отдельный CLI-сборщик для локальной машины или CI.
В веб-набор (`pack-web.php`) и `elv-audit.php` он не входит: на хостинге обычно
нет Chrome и Node.js, а прямой веб-вызов сборщика получает 404. Нужны Node.js
22+, Google Chrome и `lighthouse` в PATH:

```bash
npm install -g lighthouse
php tools/bitrix/check-lighthouse.php --url=http://localhost:8081/ \
  --out=/tmp/lighthouse.json [--runs=3] [--desktop] [--timeout=120]
```

| Опция | Смысл |
|---|---|
| `--url=` | адрес страницы `http://` или `https://`, обязателен |
| `--out=` | куда писать компактный JSON `elv-bitrix-lighthouse/1`, обязателен |
| `--runs=` | число прогонов 1–9 (по умолчанию 3; для оценки берут 3–5) |
| `--desktop` | замер на пресете desktop (не смешивается с mobile в одном JSON) |
| `--timeout=` | таймаут одного прогона в секундах, 1–3600 (по умолчанию 120) |

По умолчанию 3 прогона, в результат идёт медиана по `performance` (и медианы
оценок и метрик). В JSON пишутся `url`, `collected_at`, `device` (`mobile` или
`desktop`), `runs_ok`, `runs_failed`, `errors` и `median` с `version`,
`scores` (`performance`, `accessibility`, `best-practices`, `seo`) и метриками
`fcp_ms`, `lcp_ms`, `tbt_ms`, `cls`, `speed_index_ms`. Удачные прогоны без
оценки `performance` считаются неудачными; если не удался ни один — код 1 и
файл не пишется. Зависший Lighthouse останавливается по таймауту (на Windows
завершается всё дерево процессов). Если `lighthouse`, Node.js или Chrome не
найдены, а также если адрес недоступен, выводится понятная подсказка.

**Это лабораторный замер, а не рейтинг боевого сайта.** Замер на `localhost` и
на одной машине зависит от её загрузки, сети и настроек Chrome: сравнивать
«до/после» можно только на одной машине, одной версии Lighthouse и одних
настройках, а для боевых цифр нужны полевые данные посетителей (CrUX).

В снимок замер встраивается флагом `make-snapshot.php`:

```bash
php tools/bitrix/make-snapshot.php --docroot=/var/www/site \
  --out=/tmp/site.tar.gz --url=https://site.example/ --lighthouse
```

Файл ложится в `data/lighthouse.json` (сводка — в `manifest.json`, раздел
`lighthouse`). Без `--lighthouse` или без `--url=` поведение снимка прежнее:
при `--lighthouse` без URL выводится предупреждение, файла нет; ошибка замера
— предупреждение, снимок собирается дальше.

`make-report.php` читает `data/lighthouse.json` и добавляет в `report.html`
отдельный блок «Скорость (лабораторный замер)» после плана работ: URL, дата,
устройство, версия Lighthouse, число удачных и неудачных прогонов, оценки
категорий и FCP/LCP/TBT/CLS. Пороги: LCP ≤2500 мс — норма, >2500 и ≤4000 —
внимание, >4000 — плохо; CLS ≤0.1 — норма, >0.1 и ≤0.25 — внимание, >0.25 —
плохо; TBT для mobile ≤200 мс — норма, >200 и ≤600 — внимание, >600 — плохо;
для desktop TBT показывается справочно, без вердикта. В блоке напечатано
предупреждение о лабораторном замере.

Баллы и метрики Lighthouse не входят в `summary.checks` (87), оценку 48/100,
находки, штрафы, реестр и `compare-reports.php`: провайдер
`report/checks-lighthouse.php` возвращает пустой список и нужен только для
полноты реестра доменов. Без `data/lighthouse.json` в отчёте нет ни блока, ни
его CSS, ни пункта оглавления, ни лишних `no_data`. Битый или неполный JSON
отчёт не валит — в блоке выводится причина («Замер не разобран: …»). Данные
замера также лежат в `findings.json` в разделе `lighthouse`; `report.html`
остаётся без JS, CDN и внешних стилей. `--desktop` и `mobile` не смешиваются:
у каждого замера свой `device` и своя медиана.

## Как снимается схема БД

1. Креды читаются из `bitrix/.settings.php` (`connections.value.default`),
   затем из старого `bitrix/php_interface/dbconn.php`. Нет ни того, ни
   другого — понятная ошибка с кодом 4, а не пустой файл.
2. `mysqldump --no-data --single-transaction --skip-lock-tables --skip-triggers
   --skip-comments --no-tablespaces`, пароль — во временном
   `--defaults-extra-file` с правами `0600`, а не в `-p"$PASS"`.
3. Если `mysqldump` нет или он не соединился (например, MariaDB против
   самоподписанного TLS), — запасной путь `SHOW CREATE TABLE` через уже
   поднятое соединение Битрикса. Метод пишется в `manifest.json`, тихий
   пропуск исключён.

## Проверка на стенде 04, 14–15.12.2026

| Что | Результат |
|---|---|
| Версия ядра | 26.150.0, PHP 8.3.36 |
| Модулей | 26 |
| Инфоблоков / свойств | 9 / 74 |
| HL-блоков | 0 (модуль есть, блоков нет) |
| Сайтов / шаблонов | 1 / 3; активный — `nlb_bootstrap` (`b_site_template`) |
| Таблиц в DDL | 436, `INSERT INTO` — 0 |
| Агентов | 40, все активны; 11 модулей |
| Событий | 348, 69 обработчиков на `main` |
| Опций в выгрузке | 11 из 65 в `main`/`main_sec`/`security` (остальные — вне белого списка) |
| Безопасность | 11 из 20 галок включены; уровень политики админов — `low`, у группы админов политика паролей не задана; 2FA выключена (0 пользователей с OTP), CAPTCHA выключена, журнал входов выключен, `secure_logout` и HTTPS — включены, `secure_auth_forms` — нет |
| Защита уровня сервера | `robots.txt` — 825 Б, 9 запретов, админка закрыта, `Sitemap` указан; `sitemap*.xml` в корне нет, таблицы `b_seo_sitemap` пусты; `.htaccess` в корне (825 Б, `-Indexes`, 2 `RewriteRule`) и `upload/` (271 Б, `php_flag engine off`); `bitrix/.htaccess` отсутствует |
| `.settings.php` | секции `cache_flags`, `cookies`, `exception_handling`, `connections`, `crypto`, `messenger`; секций `cache`, `session`, `log`, `http_client` нет — работают по умолчанию; скрыты `connections.default.login/password` и `crypto.crypto_key` |
| `data/runtime.json` | 139 КБ |
| `data/external.json` | в эталонном снимке нет: он собран без `--url=`, поэтому `http.*` — `no_data` |
| `report.html` | 53,5 КБ, оценка 47/100: критично 0, внимание 9, к сведению 8; проверок 73, в норме 36; ручной чек-лист — 18 пунктов |
| `data/findings.json` | на диске 17 находок и 18 ручных пунктов, 44 модуля в индексе зависимостей; отчёт, собираемый текущими инструментами из этого снимка, даёт проверок 87, 36 в норме, 48/100, 16 находок (9 `warning`, 7 `info`), покрытие 54 из 87 (`no_data` 27, `not_checked` 5, `not_applicable` 1), 15 доменов и `ai_summary`; сам файл `report.html` в эталонном снимке не перезаписывался (пересборка — только с подтверждением владельца) |
| `registry.csv`, `registry.md` | реестр работ на диске: 35 строк (17 находок + 18 ручных пунктов), все находки «открыты»; текущие инструменты собирают 34 строки (16 находок + 18 ручных пунктов) |
| Файлов в архиве | 133 (128 кода + `robots.txt`, `sw.js`, `manifest.webmanifest`, `offline.html`, `preview/sitemap.xml`) |
| Размер архива | 0,38 МБ |
| `check-secrets` на распакованной копии | 0 находок (138 файлов) |
| Архив внутри `www/` | нет: `/tmp`, в сайт не отдаётся |

Запасной путь DDL проверен отдельно: при недоступном `mysqldump` архив
собирается с `db_schema.sql`, метод `show-create-table`, те же 436 таблиц.

Проверки после рецензии 15.12.2026 (фикстуры и Windows-копия `D:\bitrix doker\www`,
без запущенного Docker):

| Что | Результат |
|---|---|
| `robots.txt` с `Disallow: /` у BadBot | `blocks_all = false`, `blocks_all_bots = 1` — ложного «сайт закрыт» нет |
| `Disallow: /` у `*` и у Yandex | `blocks_all = true`; `Allow: /` в той же группе снимает флаг |
| robots без `User-agent` | правила относятся к `*`; списки обрезаются до 100, групп — до 40 |
| `local/modules/vendor/lib/cache/Class.php` | остаётся в снимке; `local/cache/`, `local/tmp/`, `.env`, `upload/` — нет |
| `elv-audit.php`, `elv-audit/`, `elv-audit-data/` | не попадают в архив без `--exclude` |
| Веб-страница на стенде | вход с CSRF; неверный токен и ключ — понятные ошибки; 5 неудач — блокировка на 5 мин (файл `auth.json`); снимок пути скрыт до входа; прогон старше 2 ч — «прерван»; размер прогона кэшируется в `meta.json` |
| Запасной путь из браузера (Windows) | снимок и отчёт собраны внутри веб-процесса без `proc_open`: архив, `report.html` и `findings.json` появились в прогоне; исключения аудит-файлов сработали |
| Снимок без `data/runtime.json` | отчёт собирается: 19 проверок, `no_data`/`not_checked` вместо ложных «норма» и «внимание» |
| Старый снимок 15.12.2026 | регрессия отчёта: 47/100, 73 проверки, 36 в норме — оценка не поехала; разделов `db`, `tree`, `php` и `core` в старом `runtime.json` нет, поэтому `db.*`, `code.*`, `php.web_version` и `core.age` — `no_data`; внешней проверки в нём тоже нет |

Негативные тесты на стенде 8081 (`bitrix-new`), 15.12.2026 — пять условий
P0-1. Снимок снимался CLI из `/tmp/bitrix-tools` (вне `DOCUMENT_ROOT`), после
каждого теста файл, таблица или настройка возвращались, SHA-256 сверялся с
бэкапом `backups\audit-p0-8081-2026-12-15\`:

| Условие | Проверка и статус |
|---|---|
| Чистый стенд | 62 проверки, 36 в норме, 0 критичных, 46/100 |
| `debug` => true в `.settings.php` | `settings_php.debug` = `critical`, 31/100 |
| BadBot + `Disallow: /` | `robots.blocks_all` = `pass` (`blocks_all=false`, `blocks_all_bots=1`, 2 группы) |
| Шаблон `.default` в `b_site_template` | `template.active` = `pass` (`.default` — норма), 46/100 |
| Таблица MyISAM | `db.engine_myisam` = `warning` («MyISAM: 1 (audit_p0_myisam)»), 41/100 |
| `upload/*.php` | `upload.php_files` = `warning` («1 шт.»); HTTP 200 `text/plain` — исходник, не выполнение; после удаления 404 |
| `dbconn.php` | `dbconn`: `BX_FILE_PERMISSIONS` = 0644 (420); `BX_CRONTAB_SUPPORT` и `DBDebug` не заданы — в выгрузке их нет |
| База данных (P1-2) | `db.size`: 457 таблиц, 18,0 МБ по `information_schema`, крупнейшая `b_location_area` — 448 КБ; `db.event_queue`: 0 в очереди; `db.admins_login`: 1 активный администратор, ни разу не входил (ID 1) — `warning` |
| Живое дерево (P1-2) | `code.exposed`: служебных путей нет — `pass`; `code.suspicious`: 1 файл, 1 вызов — `local/php_interface/include/nlb_push.php: base64_decode ×1` — `warning` (разбор ключа VAPID, не вставка); `code.init_size`: `local/php_interface/init.php` — 1,01 КБ, 26 строк, 12 `require`/`include` — `pass` |
| Процесс и ядро (P1-3) | `php`: `cli`, 8.3.36, `is_web = false` → `php.web_version` = `no_data` («сбор из CLI»); `core`: 26.1200.0 от 2026-10-28, 48 дней → `core.age` = `pass` |
| Внешний контур (P1-2, 16.12.2026) | 12 служебных путей проверены: `.git`, `.svn`, `.hg`, `.env` → 404, `bitrix/.settings.php` → 200 с пустым телом (`neutral`), `dbconn.php`, `init.php`, `bitrix/tools/`, `upload/` → 403 — `http.paths` = `pass`; заголовки все на месте — `http.headers` = `pass`; TTFB 2478 мс (3 запроса) — `http.ttfb` = `warning`; схема HTTP, поэтому `http.tls` и `http.redirect` — `not_applicable` |
| `new-report` и веб-режим (P1-3, P1-4, P2-5, 17.12.2026) | живой стенд 8081: `snapshot-p0\new-report` пересобран текущими инструментами (`88` проверок, `21/100`, `no_data` 0, `http.ttfb` 2425 мс `warning`, `http.headers/paths/static/seo/sitemap` `pass`, `http.tls/redirect` `not_applicable`); `elv-audit.php` с белым списком URL — `runner: spawn`, `88` проверок, `21/100`, `no_data` 0 (`snapshot-full-2026-12-17\web-run-external\`); smoke проверяет белый список, отказ чужого URL/метаданных, битый и неполный `external.json`, `--external-file=` |
| Сервер и инфраструктура (17.12.2026) | на стенде 8081 собран `snapshot-p0\new-report-source\data\server.json` (PHP `apache2handler` 8.3.36 через `--web-php`, `memory_limit=512M`, `max_execution_time=600`, upload/post 128M, `max_input_vars=10000`; `SHOW GLOBAL STATUS` — ok, реплика — нет прав; 7 world-writable путей; 1 задача cron, журнал отсутствует; `/var/backups` пуст; `sshd_config` нет) и пересобран `snapshot-p0\new-report` — 97 проверок, 6/100, 26 находок (17 `warning`, 9 `info`), `pass` 59, `no_data` 1 (`server.mysql_replica`), `not_checked` 2 (`integrations`, `load`); `server.file/php_limits/mysql_status/cron_schedule` — `pass`, `server.files_ownership/cron_log/backups` — `warning`, `server.ssh` — `not_applicable`; ручной чек-лист — 4 «вручную», 6 `warning`, 2 `pass`, 2 `info`, 4 `not_applicable`, 0 `not_checked` (`scenarios`/`links`/`services`/`pdn` — `manual`, `update`/`mail` — `info`, `load`/`admins`/`mysql`/`backup`/`perms`/`cron` — `warning`, `php-fpm`/`surface` — `pass`, `ssh`/`tls`/`1c`/`payments` — `not_applicable`); без `server.json` эталонные 87 проверок и 48/100 не меняются; smoke проверяет валидный, битый, неполный и секретный `server.json` |

Снимки лежат в `snapshot-p0\`: `clean62`, `debug62`, `robots62`, `template62`,
`myisam`, `upload`. Сравнения — в `snapshot-p0\compare\`: `self-clean62`
(0 изменений), `clean62-to-myisam` (новая находка `db.engine_myisam`, −5
балла), `debug62-to-clean62` (закрыта `settings_php.debug`, +15 баллов).

## Проверка инструментов

Дымовой тест не трогает сайт: собирает фикстуры во временном каталоге и
проверяет самое хрупкое — разбор robots по группам, фильтры снимка и статусы
отчёта.

```bash
php tools/bitrix/tests/smoke.php
node tools/bitrix/tests/editor-browser.mjs
```

`editor-browser.mjs` — необязательная живая проверка `report-editor.html` по
`file://` в headless Chrome/Edge через DevTools Protocol (Node.js 22+, без npm):
выбор статуса, комментарий, `localStorage`, перезагрузка, скачивание
`statuses.json` и `editor-draft.json`, импорт обеих карт, копирование находки
и команды, ручной чек-лист (статус, прогресс «Заполнено N из M», пометка
`.dirty`), фильтры и сортировка, массовое применение к видимым строкам,
копирование ссылки, выгрузка `editor-statuses.csv`, сброс и консоль без
ошибок. В `scripts\gate.bat` не входит: нужен установленный браузер (путь
можно задать через `ELV_CHROME`, PHP — через `ELV_PHP`). 18.12.2026 — 23/23
сценария, 0 ошибок консоли.

325 проверок smoke: пять фикстур robots (BadBot, `Disallow: /` для `*`, `Allow: /`,
правила без `User-agent`, Yandex), сохранение
`local/.../lib/cache/Class.php` и отбрасывание `local/cache`, `local/tmp`,
`.env`, `upload/`, `elv-audit.php`, `elv-audit/`; PHP-файлы в `upload/` по
живому дереву (найден, чистый каталог, каталога нет) и проверки отчёта
`db.engine_myisam` / `upload.php_files`; константы `dbconn.php` — три
значения, `0644` → 420, отсутствие пароля в выгрузке, отсутствие файла и
`value: null` для выражения; база данных по runtime — размер и крупнейшая
таблица, зависшая очередь `b_event`, администратор без входа, чистая база
(`pass`), снимок без раздела `db` (три `no_data` с причиной), формат размера;
живое дерево — найденные `.git`/`.svn`/`.env`, файлы и объём каталога,
закрытие правилом в `.htaccess`, `eval`/`base64_decode` в `local/`,
пропуск `local/cache`, размер и строки `init.php`; отчёт по дереву —
`code.exposed` (`warning`, `info` при закрытии `.htaccess`), `code.suspicious`,
`code.init_size`, чистое дерево (три `pass`) и снимок без раздела `tree`
(три `no_data` с причиной); процесс сбора — версия, SAPI и `is_web`, дата
сборки ядра из `version.php` и возраст; отчёт по ним — `php.web_version`
(`pass` для 8.3, `warning` для 7.4, `no_data` при CLI), `core.age` (`warning`
для старого ядра, `pass` для свежего, `no_data` без даты);
отчёт без `runtime.json` —
`no_data` вместо ложных «норма» и «внимание», блок «Не проверялось» из пяти
пунктов; внешний контур — все заголовки на месте, по HTTP HSTS не требуется,
шесть вердиктов путей (`exposed` для `.git` и `.env`, `blocked` на 403,
`neutral` на пустой ответ PHP, `listing`, `soft_404` по базовому ответу),
плохие факты (четыре `warning` и один `critical`, сертификат на 8 дней),
хорошие факты (пять `pass`), HTTP без TLS и редиректа (`not_applicable`),
софт-404 (`no_data` с причиной), чужой формат файла и отсутствие
`external.json` (пять `no_data`), находки в формате отчёта; отчёт с
`external.json` (домен `external`, `critical` у путей, `warning` у
сертификата) и без него; карточка находки — домен, рекомендация, последствие,
трудозатраты,
перепроверка; причина у `no_data` и `not_checked`; провайдеры проверок — реестр
из 18 доменов, файлы и функции, общий формат описаний, домены без данных дают
`no_data`, ручные пункты на месте, магазин без модулей даёт одну строку
`not_applicable`, магазин с данными — заказы, неоплаченные, оплата, доставка,
пустой каталог, товары без цены и просроченный обмен с 1С, чистая витрина
(`pass`), магазин без раздела `shop` — `no_data` с причиной, неизвестный домен
(исключение), провал описания становится находкой; ручной чек-лист — поля,
четыре слоя, уникальные id, оба статуса и наличие в `findings.json`;
сравнение отчётов — новые, закрытые и оставшиеся находки, смена критичности,
дельта из `summary`, проверки и домены, «отчёт сам с собой — без изменений»,
чтение снимка по каталогу, сборка HTML и JSON; реестр работ — строки находок и
ручных пунктов, статусы из карты, игнорирование неизвестных id, CSV с BOM и
CRLF, Markdown с двумя разделами, разбор `--statuses` из строки и файла,
отказ на битом JSON; новые проверки 16.12.2026 — guard `PHP_SAPI !== 'cli'`
во всех восьми инструментах (включая `check-lighthouse.php` и
`check-server.php`), полный набор `scripts/pack-web.php` и подключение в
чистом процессе, плейсхолдеры сканера секретов по значению (реальный пароль с
`test` внутри — находка), CSV-инъекция в реестре (`=cmd` → `'=cmd`), инвариант
`warning`/`critical` без находки, разбор TLS из `OpenSSLCertificate` и причина
при отказе, TTFB без времени подключения, мягкие заголовки CSP/Referrer-Policy,
вердикты путей без ложных `exposed`, массовые 403 → WAF/CDN, `orders_unpaid` без
завершённых заказов и `shop.orders_data`, `db.innodb_buffer`/`db.slow_log`,
`tree.world_writable`/`tree.dumps`/`tree.cache_size`/`tree.disk_free`,
`php.opcache`/`php.display_errors`/`php.session`, `core.hashes`,
`http.static`/`http.seo`/`http.sitemap`, покрытие и баллы доменов,
`ai_summary`; визуальный слой `report.html` — 7 статусов с иконками и
классами, самодостаточность без `<script>`/`<link>`/`@import`, легенда из 7
строк, CSS иконок и печати, `no_data`/`not_checked` не «норма», покрытие и
топ-3, группы `effort` и «Быстрые победы», «Что уже сделано хорошо», блок
риска на каждой находке, иконки и полосы доменов, команда реестра и глоссарий
≥12 терминов, порядок разделов; Lighthouse — разбор JSON и подсказки по ошибкам
(нет `lighthouse`/Chrome, адрес недоступен), медиана по `performance`, 3
прогона mobile и отдельный desktop, частичный и полный отказ прогонов, 1–9
прогонов, отказ не-http(s) адреса, таймаут зависшего прогона,
`make-snapshot.php --lighthouse --url=` с фейковым `lighthouse` в PATH
(`data/lighthouse.json`, `manifest.json`, `findings.json`, `report.html`), без
`--url=` — предупреждение, без флага — прежнее поведение; отчёт на копии
эталона — без файла 87 проверок/48/16 находок без блока и CSS, mobile-блок
(URL, дата, устройство, версия, прогоны, оценки, метрики, TOC), без JS/CDN,
пороги LCP 2500/4000, CLS 0.1/0.25, TBT 200/600, desktop TBT справочно, битый
и неполный JSON не валят отчёт, `compare-reports.php` без ложных дельт; внешний
контур в веб-режиме — `elv_external_canonical_url()`, белый список URL
(`elv_audit_external_allowed()` отклоняет чужой хост и IP из служебных
диапазонов), разбор выбора из формы, отказ битого/неполного `external.json`,
приём валидного `external.json` и `make-snapshot.php --external-file=`;
серверный opt-in сбор 17.12.2026 — `check-server.php` закрыт от веба 404,
коды выхода/аргументы, запись только вне `DOCUMENT_ROOT`, валидный
`server.json` без секретов, `--web-php` (веб-лимиты и разбор без утечек),
`.settings.php` в память через `include` (PHP-код файла выполняется; без вывода пароля), `--db-password=` отклоняется, скан запрещённых ключей и
приватных ключей (разрешены флаги SSH и сообщение MySQL
`(using password: YES|NO)`), вычистка cron-строк, отсутствие `server.json` не
меняет эталон (87 проверок, 48/100, 18 ручных пунктов), битый/чужой/неполный и
секретный файл дают одну `server.file` = `no_data` без падения и утечки,
валидный — 9 проверок `server.*` (лимиты, MySQL/реплика, права, cron, SSH,
бэкапы с `info`/`warning`/`pass` по отметке восстановления), обновление
`not_checked.server/db/backup` и ручного чек-листа, статусы в HTML/CSV/реестре
(`manual` → «вручную», `warning`/`pass`/`not_applicable` — общие классы);
17.12.2026 — ручной чек-лист слоя «Безопасность и данные»: без проверок
`admins`/`tls`/`surface`/`pdn` остаются `manual`, HTTP-стенд даёт
`admins=warning`, `tls=not_applicable`, `surface=pass`, `pdn=manual`; HTTPS в
норме — `tls=pass`, `surface=pass`, `admins=info` (не `pass`); мягкие
CSP/Referrer — `tls=info`; ошибки HTTPS — `tls=warning`, `surface=critical`;
HTTP с плохими заголовками — `tls=warning`; неполные данные (`security`,
`upload`, `http.paths` `no_data`) — `admins`/`surface` остаются `manual`;
`pdn` всегда `manual`; 17.12.2026 — ручной чек-лист «Ядро и код»/«Интеграции»:
без проверок `update`/`mail`/`load`/`1c`/`payments` остаются `manual`; проблемы
в `core.age`/`db.event_queue`/`http.ttfb`/`shop.exchange_1c`/`shop.pay_systems`/
`shop.delivery` дают `warning` (или `critical`), `pass` не выдумывается; чистые
частичные факты — `info` с ручным остатком (лицензия, письмо, RPS/Core Web
Vitals, полнота обмена, тестовая оплата); `no_data` остаётся `manual`; без
магазина (`shop.modules` = `not_applicable`) `1c`/`payments` — `not_applicable`;
неполный чистый набор `payments` (нет доставки) остаётся `manual`;
`scenarios`/`links`/`services`/`pdn` не меняются; в отчёте с чистыми фактами —
`update`/`mail`/`load` = `info`, `1c`/`payments` = `not_applicable` (без
магазина), остальные `manual`; 18.12.2026 (пункты 3–15 бэклога): внешний
контур — код 0 → `no_data` (`paths.unreachable`) и `--insecure` (`insecure:
true`, TLS — `warning`); строгие заглушки сканера секретов; легенда `info` =
«замечание, штраф −1»; граница `elv_report_effort_class()`; `check-server.php`
отклоняет `--db-password` (код 2), справка про `ELV_SERVER_DB_PASSWORD`,
`--db-settings=` и `include`; версия `0.8.8` в `findings.json`, `manifest.json`,
HTML и `CHANGELOG.md`; без эталонного снимка Lighthouse-блок пропускает 9
проверок («316 (пропущено: 1)», код 0), с ним — 325 и 0 пропусков; в отчёте —
`#hero` с тремя числами, `hero-top3`, примечание, `#exec-summary`,
`href="#top"` и `Версия инструментов: 0.8.8`; в сравнении — `three`,
`comparability` («набор проверок изменился — дельта не сопоставима» /
«набор проверок не изменился»), целые `delta.score` и `class="warn"`;
редактор — `#manual-tbl`, «Заполнено N из M», «Применено к видимым: N»,
«Ссылка скопирована», `.dirty`, `editor-statuses.csv` (BOM, заголовок
`section;id;severity;domain;title;effort;status;comment`, CRLF), черновик
`{statuses, comments, manual}`, read-only `report.html`; визуальный слой и
печать — плавная прокрутка/`prefers-reduced-motion`, `.to-top`/`#top`,
`nav.toc` без `display:none` в печати, `details.group > *`, `break-inside`,
`th scope="col"`, `aria-label` статусов, штриховка `no_data`/`not_checked`,
сортировка доменов; приватность — `manifest.privacy`
(`ai_transfer_requires_consent: true`), предупреждение сборки и памятка на
странице.
Код выхода `0` — всё прошло.

## Проверка в CI

`.github/workflows/gate.yml` гоняет три задачи:

- `gate` — матрица PHP 8.0, 8.1, 8.3, 8.4: `php -l`, smoke и гейт с
  `--no-mirror` (зеркала базы знаний в CI нет);
- `tls-live` — живой TLS на `openssl s_server` с самоподписанным сертификатом
  на 5 дней: `check-external.php --url=https://localhost:8443/`, проверка
  `tls.ok`, `days_left` 3–5 и `verified=false`;
- `web-linux` — веб-страница на Linux: `php -S`, сборка набора `pack-web.php`,
  404 на прямой вызов каждого инструмента, вход по ключу с CSRF, снимок с
  `skip_db/skip_meta/skip_runtime`, проверка `meta.state=done`,
  `meta.runner=spawn` (ветка `proc_open`) и `findings.json`, скачивание
  `report.html` после входа. Дополнительно (18.12.2026) — отдельный стенд на
  порту 8098 с принудительным `inline`-запуском и фатальной ошибкой памяти
  (`ELV_AUDIT_MEMORY_LIMIT=32M`, инъекция 64 МБ в копию `make-snapshot.php`):
  после POST `do=snapshot` в `meta.json` должны быть `state=failed`,
  `error_type=fatal`, `code=500` и текст `Allowed memory size`, а страница
  содержит «ошибка», но не «выполняется».

Прогон CI на GitHub `49811347083` (16.12.2026) — success по всем задачам:
матрица PHP 8.0/8.1/8.3/8.4, `tls-live` и `web-linux` (`meta.runner=spawn`).
Этот прогон был **до** добавления сценария фатальной ошибки памяти: новый
сценарий на GitHub ещё не запускался.

## Ограничения

- Это срез конфигурации и карты проекта, а не полный аудит: интеграции и
  нагрузка остаются ручными. Внешний контур
  (TLS, редирект, заголовки, служебные пути, TTFB, статика, SEO, sitemap)
  снимается отдельно и только при сборке с `--url=`; без него эти восемь
  проверок честно дают `no_data`. Серверные факты (лимиты PHP, MySQL, права,
  cron, SSH, бэкапы) собираются отдельным opt-in запуском `check-server.php`
  владельцем/администратором; без `data/server.json` они остаются в ручном
  чек-листе (18 пунктов) и блоке «Не проверялось» (`not_checked`). Слой
  «Безопасность и данные» получает статусы `admins`/`tls`/`surface` из проверок
  отчёта (без нужных данных — `manual`), `pdn` остаётся `manual`. Пункты
  «Ядро и код»/«Интеграции» `update`, `mail`, `load`, `1c`, `payments` тоже
  получают статусы из фактов (`core.age`, `db.event_queue`, `http.ttfb`,
  `shop.*`): проблемы — `warning`/`critical`, чистые частичные факты — `info`
  (не `pass`), без данных — `manual`, без магазина `1c`/`payments` —
  `not_applicable`; `scenarios`, `links`, `services` и `pdn` остаются ручными.
- Лабораторный замер Lighthouse (`check-lighthouse.php`, `--lighthouse`) —
  только CLI и только при установленных Node.js 22+, Chrome и `lighthouse` в
  PATH: в веб-набор и `elv-audit.php` он не входит, а его баллы и метрики не
  входят в оценку, `summary.checks`, находки, реестр и `compare-reports.php`.
  Живой прогон на Windows не проверялся (в PATH нет `lighthouse`); парсер,
  медиана, таймаут, `--lighthouse` и блок отчёта проверены фикстурами и
  фейковым `lighthouse` в smoke.
- Серверный сбор `check-server.php` требует CLI-доступа владельца или
  администратора на самом сервере: `SHOW REPLICA STATUS` без прав
  `REPLICATION CLIENT`/`SUPER` даёт `no_data` по реплике, журнал cron без
  файла — `warning`, бэкапы без `--backup-path=` — `no_data`. Проверка
  восстановления бэкапа остаётся ручной: `--restore-verified[=дата]` — это
  отметка человека, а не автоматический тест; содержимое бэкапов и ключей не
  читается.
- На Windows запасной путь внутри страницы включён всегда: `stream_select()`
  с каналами `proc_open` там не работает, поэтому отдельный PHP CLI не
  запускается, даже если `proc_open` разрешён.
- Сравнение отчётов и реестр работ — только CLI: веб-страница `elv-audit.php`
  их не показывает, файлы собираются по снимку после прогона.
- Если ядро сайта собрано с коротким тегом `<?`, CLI-запуску нужен
  `-d short_open_tag=1`. Без него инструмент сообщает, что `CMain` не
  определён, и подсказывает параметр.
- Редакция стенда — «Стандарт»: модулей `sale` и `catalog` нет, поэтому
  таблицы магазина и SKU в этом снимке не проверялись.
- Данные БД (элементы инфоблоков, заказы, пользователи) не выгружаются:
  только структура и настроечный слой. Счётчики пользователей — числа.
- `.settings.php` не копируется: видно, какие секции заданы и как настроены
  cookies/отладка/соединения, но фактический `cache.type` внутри секции
  `cache` показывается только если секция есть; при отсутствии секции
  действует умолчание ядра (обычно файловый кеш).
- Часть «галок» безопасности физически живёт вне БД и вне снимка: правила
  fail2ban, WAF хостера, TLS и заголовки nginx/Apache, права файлов,
  cron. Снимок показывает только то, что знает Битрикс.
- Снимок — статический слепок. После правок кода или инфоблоков его
  пересобирают, а не «дописывают».
- Скрипты не заменяют бэкап: они ничего не меняют, но и не восстанавливают.

## Связь с файловым снимком базы

`tools/build-snapshot.mjs` с конфигом
`tools/snapshot.examples/04-bitrix-template.json` даёт тексты документов и
шаблонов. `tools/bitrix/make-snapshot.php` — метаданные и БД. Для полного
разбора запускают оба и кладут архивы рядом; подробности — в
`Битрикс-практики.md`, раздел «Снимок сайта».
