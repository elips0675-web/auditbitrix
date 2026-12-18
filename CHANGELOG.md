# CHANGELOG — аудит сайтов на 1С-Битрикс

История изменений комплекта. Формат — Keep a Changelog; версия комплекта, а не
Битрикса. Версия пока документальная: отдельного релизного артефакта нет,
поставка — копирование `tools\bitrix`.

## [0.8.8] — 2026-12-18

Версия инструментов `ELV_TOOLS_VERSION = 0.8.8` пишется в `manifest.json`,
`findings.json` и подвал `report.html`/`report.doc`. Закрыты пункты 3–15
бэклога: внешний контур без ложного «чисто» при коде 0 и флаг `--insecure`,
строгие заглушки сканера секретов, легенда `info` = штраф −1, граница
`elv_report_effort_class()`, `check-server.php` без пароля в argv, базовые
числа в `tests/baseline.json`, пропуск smoke без эталонного снимка,
shutdown-handler и heartbeat веб-прогона, три числа оценки и
сопоставимость дельты, редактирование ручного чек-листа и фильтры
редактора, остаток визуального слоя и печати, предупреждение о согласии на
передачу снимка в ИИ.

Проверено: `php -l` всех изменённых файлов — 0 ошибок; smoke — 325 проверок
с эталонным снимком и `316 (пропущено: 1)` без него (код 0);
`node tools/bitrix/tests/editor-browser.mjs` — 23/23 сценария, 0 ошибок
консоли; отчёт по эталонному снимку — 87 проверок, 48/100, 16 находок;
`scripts/gate.php` — exit 0 (включая сверку `tests/baseline.json`, версии
`0.8.8`, подписей, пропусков smoke). Не проверено: новый сценарий фатальной
ошибки памяти в CI `web-linux` на GitHub (добавлен в `.github/workflows/gate.yml`,
локально не запускался — прогон `49811347083` был до него); живые стенды и
живой Битрикс в этот заход не перепроверялись; согласие заказчика на передачу
снимка во внешние ИИ-сервисы — организационное.

## [0.8.7] — 2026-12-17

Ручной чек-лист «Ядро и код»/«Интеграции» частично обновляется по проверкам
отчёта: `update` (`core.age`), `mail` (`db.event_queue`), `load` (`http.ttfb`),
`1c` (`shop.exchange_1c`/`shop.modules`) и `payments`
(`shop.pay_systems`/`shop.delivery`) получают статус вместо постоянного
`manual`. Проблемы дают `warning`/`critical`, чистые частичные факты — `info`
с перечнем ручного остатка (никогда не `pass`), без нужных данных — `manual`,
без магазина `1c`/`payments` — `not_applicable`. `scenarios`, `links`,
`services` и `pdn` не трогаются. В `snapshot-p0\new-report` ручной чек-лист —
4 «вручную», 6 `warning`, 2 `pass`, 2 `info`, 4 `not_applicable`; проверки,
оценка и находки не изменились (97, 6/100, 26). Эталон без данных — по-прежнему
87 проверок, 48/100 и 18 ручных пунктов. Дымовой тест — 308 проверок.

### Добавлено

- `tools/bitrix/make-report.php` — `elv_report_manual_core_updates(?array $checks)`:
  - `update`: `core.age` `warning`/`critical` → тот же статус, `pass` → `info`
    с пометкой о ручной проверке лицензии, модулей и отложенных обновлений;
    нет проверки/`no_data` → `manual`;
  - `mail`: `db.event_queue` `warning`/`critical` → тот же статус, `pass` →
    `info` с пометкой о реальном письме, SMTP и журнале; нет данных — `manual`;
  - `load`: `http.ttfb` `warning`/`critical` → тот же статус, `pass` → `info`
    с пометкой о целевом RPS и Core Web Vitals (LCP/CLS); нет данных — `manual`;
  - `1c`: `shop.modules` = `not_applicable` → `not_applicable`; с магазином
    `shop.exchange_1c` `warning`/`critical` → тот же статус, `pass` → `info`
    с пометкой о полноте каталога/заказов/статусов; `not_applicable` →
    `not_applicable`; нет проверки — `manual`;
  - `payments`: без магазина → `not_applicable`; проблемы в
    `shop.pay_systems`/`shop.delivery` → `warning`/`critical` с перечнем
    недостающих данных; `info` только когда обе проверки есть и без проблем
    (тестовая оплата, ключи и чеки остаются ручными); неполный чистый набор —
    `manual`;
  - `scenarios`, `links`, `services`, `pdn` не меняются.
- `tools/bitrix/tests/smoke.php` — 7 проверок: без данных все `manual`;
  проблемы в фактах → `warning` без выдуманного `pass`; чистые частичные
  факты → `info` с ручным остатком; `no_data` остаётся `manual`, без магазина
  `1c`/`payments` — `not_applicable`; частичные данные магазина (проблема
  видна, неполный чистый набор `manual`); отчёт с чистыми фактами —
  `update`/`mail`/`load` = `info`, `1c`/`payments` = `not_applicable`; отчёт с
  проблемами — `update`/`mail`/`load` = `warning`; обновлены прежние ожидания
  `вручную 10` и `not_applicable 3` для отчёта с серверными фактами. Итого
  301 → 308 проверок.

### Изменено

- `elv_report_manual_checklist()` применяет обновления ядра/интеграций после
  обновлений безопасности; пояснение в отчёте уточняет, что ручной чек-лист
  частично обновляется автоматикой, а окончательное подтверждение — за
  человеком. Новых находок нет: находки, оценка и счётчики прежние.
- `snapshot-p0\new-report\` пересобран: 97 проверок, 6/100, 26 находок
  (17 `warning`, 9 `info`), ручной чек-лист — 4 «вручную» (`scenarios`,
  `links`, `services`, `pdn`), 6 `warning` (`mysql`, `backup`, `perms`, `cron`,
  `load`, `admins`), 2 `pass` (`php-fpm`, `surface`), 2 `info` (`update`,
  `mail`), 4 `not_applicable` (`ssh`, `tls`, `1c`, `payments`), 0 `not_checked`;
  обновлены `findings.json`, `report.html`, `report.doc`, `registry.*`,
  `report.pdf` (`report-editor.html` не менялся).
- Документация и состояние: `Что доделать.txt`, `Что сделано.txt`,
  `snapshot-p0\README.md`, `tools/bitrix/README.md`, `README.md`, `ЧИТАЙ.md`,
  `AGENTS.md`, `project-context.md`, `docs/Тест-план.md`,
  `templates/verify-checklist.md`, `test/ai-chat/compact/01-context.txt`;
  снимки `test/ai-chat` и зеркало обновлены. В бэклоге остались только
  заблокированные P0-1 и P1-2.

### Проверено

- `php -l tools/bitrix/make-report.php tools/bitrix/tests/smoke.php` —
  0 ошибок; smoke — 308/308, exit 0.
- `snapshot-p0\new-report` пересобран: 97 проверок, 6/100, 26 находок,
  покрытие 90/97, ручной чек-лист 4/6/2/2/4.
- Эталон без данных не изменился: 87 проверок, 48/100, 15 доменов, 16 находок,
  18 ручных пунктов, файлы эталона на диске не перезаписывались.
- `scripts\gate.bat` — exit 0 (состав, `php -l`, smoke, отчёт по эталону,
  счётчики, `pack-web`, зеркало).

### Не проверено

- Живой сайт с установленными `sale`/`catalog` для ветки `info` у `1c` и
  `payments`: проверено фикстурами smoke; ветка `not_applicable` подтверждена
  на `snapshot-p0\new-report`.
- Реальное тестовое письмо/SMTP, лицензия и отложенные обновления, нагрузка
  под RPS и Core Web Vitals, тестовая оплата и чеки — остаются ручными по
  замыслу (статус `info`, не `pass`).
- Негативные сценарии Linux-ветки `proc_open` (P0-1) и стенд с
  `sale`/`catalog` (P1-2) — остаются открытыми.

## [0.8.6] — 2026-12-17

Слой «Безопасность и данные» ручного чек-листа (`admins`, `tls`, `surface`)
получает статусы из проверок отчёта вместо постоянного `manual`: без нужных
фактов остаётся `manual`, `admins` никогда не `pass`, `pdn` остаётся ручным.
В `snapshot-p0\new-report` ручной чек-лист — 9 «вручную», 5 `warning`, 2 `pass`,
2 `not_applicable` (`admins=warning`, `tls=not_applicable`, `surface=pass`,
`pdn=manual`); проверки, оценка и находки не изменились (97, 6/100, 26). Эталон
без данных — по-прежнему 87 проверок, 48/100, 15 доменов и 18 ручных пунктов.
Дымовой тест — 301 проверок. В бэклоге остались только заблокированные P0-1 и
P1-2.

### Добавлено

- `tools/bitrix/make-report.php` — `elv_report_manual_security_updates(?array $checks)`:
  - `admins` требует все четыре проверки `security.otp_enabled`,
    `security.otp_mandatory_using`, `security.otp_allow_recovery_codes`,
    `security.admin_policy` с реальным статусом (иначе `manual`); проблемы среди
    них и опциональных `security.users_2fa`/`db.admins_login` → `warning` с
    причинами; при норме `info` с пометкой, что список пользователей и пароли
    проверяются вручную; `admins` никогда не `pass`;
  - `tls` требует `http.tls`, `http.redirect`, `http.headers` (иначе `manual`):
    HTTP-only → `not_applicable` (заголовки `pass`) или `warning` (заголовки с
    проблемами); HTTPS с `warning`/`critical` → тот же статус; HTTPS всё `pass`
    с мягкими CSP/Referrer-Policy → `info`; иначе `pass`;
  - `surface` требует `http.paths` в `pass`/`warning`/`critical` (иначе
    `manual`) и смотрит `http.paths`, `robots.closes_admin`,
    `htaccess.upload`, `htaccess.upload_php`, `upload.php_files`: `critical`
    при любом `critical`, иначе `warning`; `pass` только когда все пять есть и
    `pass`; при неполных данных без проблем — `manual`;
  - `pdn` не меняется и остаётся `manual` — юридические документы проверяет
    человек.
- `tools/bitrix/tests/smoke.php` — 7 проверок слоя «Безопасность и данные»:
  без данных все четыре пункта `manual`; HTTP-стенд; HTTPS в норме (`admins`
  `info`, не `pass`); мягкие заголовки (`tls` `info`); ошибки HTTPS
  (`tls=warning`, `surface=critical`); HTTP с плохими заголовками
  (`tls=warning`); неполные данные (`admins`/`surface` остаются `manual`).

### Изменено

- `elv_report_manual_checklist(?array $server = null, ?array $runtime = null,
  ?array $checks = null)` — обратно совместимая сигнатура; `elv_report_build()`
  передаёт `$b->checks`; обновления безопасности применяются после серверных.
  Новых находок нет: меняются только статусы и `why` пунктов, находки, оценка
  и счётчики прежние.
- `snapshot-p0\new-report\` пересобран: 97 проверок, 6/100, 26 находок
  (17 `warning`, 9 `info`); ручной чек-лист — 9 «вручную», 5 `warning`, 2
  `pass`, 2 `not_applicable`, 0 `not_checked` (`admins=warning`,
  `tls=not_applicable`, `surface=pass`, `pdn=manual`); обновлены
  `findings.json`, `report.html`, `report.doc`, `registry.*`, `report.pdf`,
  `snapshot-p0\README.md` (`report-editor.html` не менялся).
- `Что доделать.txt` (пункт добавлен и закрыт в том же заходе, в бэклоге
  осталось 2: P0-1, P1-2), `Что сделано.txt`, `tools/bitrix/README.md`,
  `README.md`, `ЧИТАЙ.md`, `AGENTS.md`, `project-context.md`,
  `docs/Тест-план.md`, `templates/verify-checklist.md`,
  `test/ai-chat/compact/01-context.txt`; снимки `test/ai-chat` и зеркало
  обновлены.

### Проверено

- `php -l tools/bitrix/make-report.php tools/bitrix/tests/smoke.php` —
  0 ошибок; smoke — 301/301, exit 0.
- `snapshot-p0\new-report` пересобран: 97 проверок, 6/100, 26 находок,
  покрытие 90/97 (`pass` 59, `warning` 20, `info` 11, `not_applicable` 4,
  `no_data` 1, `not_checked` 2), ручной чек-лист 9/5/2/2.
- Эталон без данных не изменился: 87 проверок, 48/100, 15 доменов, 16 находок,
  18 ручных пунктов (`admins=warning`, `tls`/`surface`/`pdn` = `manual`), файлы
  эталона на диске не перезаписывались.
- `scripts\gate.bat` — exit 0 (состав, `php -l`, smoke, отчёт по эталону,
  счётчики, `pack-web`, зеркало).

### Не проверено

- Живой HTTPS-сайт для `tls`/`surface`: стенд 8081 работает по HTTP; ветка
  HTTPS проверена фикстурами smoke и CI `tls-live`.
- Ручная проверка списка пользователей и паролей (`admins` намеренно не
  `pass`) и юридическая проверка документов (`pdn` остаётся `manual`).
- Негативные сценарии Linux-ветки `proc_open` (P0-1) и стенд с
  `sale`/`catalog` (P1-2) — остаются открытыми.

## [0.8.5] — 2026-12-17

Закрыт P1 «Инфраструктура и сервер»: безопасный opt-in read-only сбор
`check-server.php` и провайдер `report/checks-server.php` дают реальные статусы
вместо `not_checked` для PHP-лимитов, MySQL, прав/umask, cron, SSH и бэкапов.
`snapshot-p0\new-report` пересобран с `data/server.json` со стенда 8081:
97 проверок, 6/100, 26 находок (17 `warning`, 9 `info`); без `server.json`
эталонный отчёт по-прежнему 87 проверок, 48/100, 15 доменов и 18 ручных
пунктов. Дымовой тест — 294 проверок. В бэклоге остались только заблокированные
P0-1 и P1-2.

### Добавлено

- `tools/bitrix/check-server.php` — библиотека и CLI `elv-bitrix-server/1`:
  `--docroot=` и `--out=` обязательны, `--out` внутри `DOCUMENT_ROOT` — код 3,
  ошибка выполнения — 1, аргументы — 2, прямой веб-вызов — 404. Собирает
  лимиты PHP CLI и веб-процесса (`--web-php`), `SHOW GLOBAL STATUS` и
  `SHOW REPLICA STATUS` (read-only; `--db-*`/`ELV_SERVER_DB_*`/`--db-settings=`
  или `.settings.php`), владельцев/права/`world_writable` и `umask`, `cron` и
  `cron.d` со свежестью журнала и вычисткой секретов, флаги SSH
  `PasswordAuthentication`/`PermitRootLogin` и наличие ключей без чтения,
  свежесть бэкапов по `--backup-path=` и ручную отметку
  `--restore-verified[=DATE]`; пароли и приватные ключи в JSON/ошибки не
  попадают.
- `tools/bitrix/report/checks-server.php` — `elv_report_server_load()` (битый,
  неполный, чужой формат и секретный `server.json` отклоняются безопасной
  причиной, без падения и утечки), скан запрещённых ключей (исключения —
  `password_authentication`, `permit_root_login`) и 9 проверок `server.file`,
  `server.php_limits`, `server.mysql_status`, `server.mysql_replica`,
  `server.files_ownership`, `server.cron_schedule`, `server.cron_log`,
  `server.ssh`, `server.backups` (группа «Инфраструктура»); провайдер
  `server` в `report/providers.php` и допустимые статусы `warning`/`critical`.
- `snapshot-p0\new-report-source\data\server.json` — факты стенда 8081 (без
  секретов): PHP `apache2handler` 8.3.36, лимиты веб-процесса, MySQL status,
  реплика без прав (`no_data`), 7 world-writable путей, 1 задача cron без
  журнала, пустой `/var/backups`, отсутствие `sshd_config`.
- `tools/bitrix/tests/smoke.php` — раздел 11: guard/CLI-коды, запись вне
  docroot, `--web-php`, `.settings.php` без вывода пароля, скан секретов,
  cron-строки, отсутствие/битый/неполный/секретный/валидный `server.json`,
  статусы `server.*`, ручной чек-лист, HTML/CSV/реестр; 259 → 294 проверок.

### Изменено

- `tools/bitrix/export-runtime.php`: `elv_runtime_php_process()` добавляет
  `limits` (пять лимитов PHP веб-процесса) для `--web-php`.
- `tools/bitrix/report/checks-manual.php` и `make-report.php`: при валидном
  `server.json` `not_checked.server/db/backup` и пункты `ssh`/`php-fpm`/`mysql`/
  `backup`/`perms`/`cron` получают реальные статусы (`pass`/`warning`/`info`/
  `not_applicable`), `integrations`/`load` остаются `not_checked`; свежий
  бэкап без подтверждения восстановления — не `pass`; общие подписи/классы
  статусов в таблице, реестре, CSV.
- `snapshot-p0\new-report\` пересобран: 97 проверок, 6/100, 26 находок
  (17 `warning`, 9 `info`), `pass` 59, `no_data` 1, `not_checked` 2,
  `not_applicable` 4; ручной чек-лист — 12 «вручную», 4 `warning`, 1 `pass`,
  1 `not_applicable`, 0 `not_checked`; обновлены `findings.json`, `report.html`,
  `report.doc`, `report-editor.html`, `registry.*`, `report.pdf`, описание
  `snapshot-p0\README.md`.
- `scripts/pack-web.php` и `elv-audit.php`: `check-server.php` в наборе и
  проверке полноты (шесть инструментов); `scripts/gate.php` — обязательный
  файл; документация (`tools/bitrix/README.md`, `AGENTS.md`, `README.md`,
  `project-context.md`, `ЧИТАЙ.md`, `docs/Тест-план.md`,
  `templates/verify-checklist.md`), бэклог (2 пункта), журнал, снимки
  `test/ai-chat` и зеркало обновлены.

### Проверено

- `php -l` изменённых файлов — 0 ошибок; smoke — 294/294, exit 0.
- `check-server.php` на стенде 8081 (CLI, `/tmp/bitrix-tools`, `--out` вне
  `DOCUMENT_ROOT`): валидный `server.json` без паролей, `bitrix_pass` и
  приватных ключей; отчёт по `new-report-source` — 97 проверок, 6/100,
  26 находок; `server.file/php_limits/mysql_status/cron_schedule` — `pass`,
  `files_ownership/cron_log/backups` — `warning`, `ssh` — `not_applicable`,
  `mysql_replica` — `no_data`.
- Эталон без `data/server.json` не изменился: 87 проверок, 48/100, 15 доменов,
  18 ручных пунктов; битый/секретный `server.json` не валят отчёт.
- `scripts\gate.bat` — exit 0 (состав, `php -l`, smoke, отчёт по эталону,
  счётчики, `pack-web`, зеркало).

### Не проверено

- Восстановление бэкапа вживую: на стенде 8081 `/var/backups` пуст, поэтому
  `server.backups` — `warning`, а `--restore-verified` не выставлялся; ручная
  проверка восстановления остаётся за владельцем.
- `SHOW REPLICA STATUS` с правами `REPLICATION CLIENT`/`SUPER`: у пользователя
  стенда прав нет, проверка реплики — `no_data`; ветка `configured/lag`
  проверена фикстурами smoke.
- SSH-конфиг с флагами `PasswordAuthentication`/`PermitRootLogin`: на стенде
  нет `/etc/ssh/sshd_config`, `server.ssh` — `not_applicable`; положительные и
  отрицательные случаи проверены фикстурами smoke.
- Негативные сценарии Linux-ветки `proc_open` (P0-1) и стенд с
  `sale`/`catalog` (P1-2) — остаются открытыми.

## [0.8.4] — 2026-12-17

Закрыты P1-3 (пересборка `snapshot-p0\new-report` современными коллекторами),
P1-4 (`data/external.json` для 8 `http.*`) и P2-5 (безопасный внешний контур в
веб-режиме `elv-audit.php`). `snapshot-p0\new-report` теперь даёт 88 проверок,
21/100, `no_data` 0; живой веб-прогон на стенде 8081 — `runner: spawn`, 88
проверок, 21/100, `no_data` 0. Дымовой тест — 259 проверок. В бэклоге остались
только заблокированные пункты P0-1 и P1-2.

### Добавлено

- `make-snapshot.php --external-file=PATH` — приложить готовый
  `data/external.json` без нового GET-запроса; файл проверяется
  `elv_external_read_file()` (не пустой, ≤ 2 МБ, `elv-bitrix-external/1`,
  обязательные секции, `http(s)` URL), битый отклоняется с предупреждением,
  в манифесте `external.source = file`.
- `check-external.php` — библиотечные `elv_external_canonical_url()`,
  `elv_external_url_allowed()` (белый список, отказ чужого хоста и IP из
  служебных диапазонов), `elv_external_read_file()`.
- `elv-audit.php` — выбор внешнего контура: готовый `external.json` из
  `elv-audit-data/` или URL только из константы `ELV_AUDIT_EXTERNAL_URLS`
  (по умолчанию пуста); произвольный URL из `$_POST` и битый файл отклоняются
  до запуска, в `meta.json` пишется `external.source` (`url`/`file`).
  `ELV_AUDIT_LIB_ONLY` позволяет подключать страницу в smoke без запуска.
- `snapshot-p0\new-report-source\data\external.json` — HTTP-контур стенда
  8081 (12 путей + baseline, TTFB 2425 мс, статика, SEO, sitemap); отчёт
  `snapshot-p0\new-report` пересобран: `http.headers/paths/static/seo/sitemap`
  — `pass`, `http.ttfb` — `warning`, `http.tls`/`http.redirect` —
  `not_applicable`.
- `snapshot-full-2026-12-17\web-run-external\` — доказательство веб-прогона:
  `meta.json` (`state=done`, `runner=spawn`, `flags=[]`,
  `external={source:url,url:http://127.0.0.1/}`), `findings.json` и
  `report.html` (88 проверок, 21/100, `no_data` 0).

### Изменено

- `tools/bitrix/tests/smoke.php`: +7 проверок внешнего контура (канонический
  URL, белый список и отказ чужого URL/метаданных, выбор из формы, битый,
  неполный и валидный `external.json`, `--external-file=` в архиве); 252 → 259.
- `tools/bitrix/README.md`, `docs/Тест-план.md`, `project-context.md`,
  `AGENTS.md`, `ЧИТАЙ.md`, `CHANGELOG.md`, `test/ai-chat/compact/01-context.txt`
  — счётчики 259 и описание внешнего контура; `snapshot-full-2026-12-17\README.md`
  дополнен `web-run-external\`; бэклог сокращён до 2 пунктов (P0-1, P1-2),
  журнал `Что сделано.txt` дополнен; снимки `test/ai-chat` и зеркало обновлены.

### Проверено

- `php -l` изменённых файлов — 0 ошибок; smoke — 259/259, exit 0.
- `snapshot-p0\new-report` пересобран текущими инструментами: 88 проверок,
  21/100, `no_data` 0; все 22 прежних `no_data` имеют реальные статусы
  (`tree.world_writable` — `warning`, `php.*`/`core.hashes`/`code.*` — `pass`
  и т. д.); `registry.*`, `report-editor.html`, `report.doc`, `report.html`
  (без блока «Как получить полный отчёт») и `report.pdf` обновлены.
- Живой веб-прогон `elv-audit.php` на стенде 8081 (порт 8099, временный
  роутер, `ELV_AUDIT_EXTERNAL_URLS=['http://127.0.0.1/']`, docroot не
  изменялся): `runner=spawn`, `state=done`, 88 проверок, 21/100, `no_data` 0.
- `scripts\gate.bat` — exit 0 (состав, `php -l`, smoke, отчёт по эталону,
  счётчики, `pack-web`, зеркало).

### Не проверено

- Живой HTTPS-прогон внешнего контура: стенд 8081 работает по HTTP, поэтому
  `http.tls`/`http.redirect` — `not_applicable`; TLS-ветка проверена
  фикстурами и CI `tls-live` (прогон `49811347083`).
- Негативные сценарии Linux-ветки `proc_open` (таймаут, `kill -9 php-fpm`,
  большой архив) — остаются в P0-1.
- Стенд с модулями `sale`/`catalog` — остаётся в P1-2.

## [0.8.3] — 2026-12-17

Доделан `report-editor.html`: черновик больше не смешивается между отчётами,
добавлены импорт `statuses.json`/черновика, экспорт комментариев и копирование
находки в JSON для Jira; интерактивная работа проверена в реальном Chrome по
`file://`. Дымовой тест — 252 проверок. Бэклог не изменился: P0-1 и P1-2.

### Изменено

- `make-report.php`: `elv_report_editor_store_key()` — ключ localStorage
  `storeKey` из `docroot`, `collected_at` и отсортированного набора id находок
  (SHA-256, 16 hex), встроен в `editor-data`; JS использует `DATA.storeKey`
  вместо id первой находки; комментарии и статусы из localStorage валидируются
  по известным id и допустимым статусам.
- `report-editor.html`: кнопки «Скачать черновик» (`editor-draft.json`:
  `{statuses, comments}`; `statuses.json` остаётся плоской картой для
  `--statuses=`), «Загрузить statuses.json / черновик» (файл как плоская
  карта или черновик; неизвестные id и недопустимые статусы пропускаются со
  счётчиком), «Копировать» у каждой находки (JSON: `id`, `severity`,
  `domain`, `title`, `object`, `recommendation`, `status`, `comment`);
  общий `copyText()` с запасным `execCommand('copy')`, сообщения в `#io-note`.

### Добавлено

- `tests/editor-browser.mjs` — живая проверка `report-editor.html` по
  `file://` в headless Chrome/Edge через DevTools Protocol без npm (Node.js
  22+): 15 проверок, 0 ошибок консоли; в `scripts\gate.bat` не входит.
- `tests/smoke.php`: +2 проверки (ключ черновика для двух отчётов с одинаковой
  первой находкой; импорт/экспорт черновика и копирование находки), 250 → 252.
- `docs\Тест-план.md`: строка «Редактор статусов» и команда браузерной
  проверки; `README.md`, `AGENTS.md`, `project-context.md`, `ЧИТАЙ.md` —
  счётчики и описание редактора; `snapshot-p0\new-report\report-editor.html`
  пересобран; `test\ai-chat` и зеркало обновлены.

## [0.8.2] — 2026-12-17

Закрыты пункты P1-3 (живой полный снимок без `--skip-*`) и P2-4 (учёт
`agents.crontab` в блоке «Как получить полный отчёт»); открытыми остались
2 заблокированных пункта (P0-1 и P1-2). Дымовой тест — 250 проверок.

### Изменено

- `make-report.php`: `agents.crontab` отнесён к действию 1 блока «Как
  получить полный отчёт»; на эталоне — 27 из 27 (было 26 из 27), на
  `snapshot-p0\new-report` — 22 из 22.
- `export-runtime.php`: `elv_runtime_effective_crontab()` — при отсутствии
  `main.agents_use_crontab` в `b_option` действует дефолт ядра `N`
  (`COption::GetOptionString('main', 'agents_use_crontab', 'N')`), `null`
  остаётся только у снимка без раздела `options`.
- `tests/smoke.php`: проверка хелпера и обновлённая фикстура блока; 250
  проверок (было 249).

### Добавлено

- `snapshot-full-2026-12-17\` — доказательства живого полного прогона на
  стенде 8081 (Битрикс 26.1200.0): 88 проверок, 21/100, `no_data` 0,
  `not_checked` 5, `not_applicable` 3; веб-прогон `elv-audit.php` —
  `runner: spawn`, `php.*` из `apache2handler`; `site-full.tar.gz`, `web-run\`,
  `web-php.json`, `README.md`.
- `snapshot-p0\new-report\` пересобран текущими инструментами: блок — 22 из 22.

### Документация

- Счётчики 249→250 (`AGENTS.md`, `project-context.md`, `docs/Тест-план.md`,
  `templates/verify-checklist.md`, `tools/bitrix/README.md`, `ЧИТАЙ.md`,
  `compact/01-context.txt`), бэклог — 2 пункта (P0-1, P1-2), снимки
  `test/ai-chat`, зеркало.

## [0.8.1] — 2026-12-17

Пункты 3–4 бэклога по Lighthouse: лабораторный замер скорости без влияния на
оценку и находки. Открытыми остались 2 заблокированных пункта (P0-1 и P1-2).

### Добавлено

- `tools/bitrix/check-lighthouse.php` — библиотека и CLI
  `--url=http(s)://... --out=... [--runs=3] [--desktop] [--timeout=120]`:
  1–9 прогонов Lighthouse, медиана по `performance`, компактный JSON
  `elv-bitrix-lighthouse/1` (`url`, `collected_at`, `device`, `runs_ok`,
  `runs_failed`, `errors`, `median` с версией, оценками и метриками
  `fcp_ms`/`lcp_ms`/`tbt_ms`/`cls`/`speed_index_ms`); таймаут на зависший
  прогон, понятные ошибки (нет `lighthouse`/Node/Chrome, адрес недоступен);
  при всех неудачных прогонах — код 1 и файл не пишется; прямой веб-вызов —
  404; в `pack-web.php` не входит.
- `make-snapshot.php --lighthouse --url=` — запускает сборщик и кладёт
  `data/lighthouse.json` (сводка в `manifest.json.lighthouse`); без флага или
  без `--url=` поведение снимка прежнее; ошибка замера — предупреждение.
- `report/checks-lighthouse.php` и провайдер `lighthouse` в
  `report/providers.php`: проверок не добавляет, `make-report.php` выводит
  отдельный блок «Скорость (лабораторный замер)» (URL, дата, устройство,
  версия, удачные/неудачные прогоны, оценки категорий, FCP/LCP/TBT/CLS;
  пороги LCP ≤2500/≤4000, CLS ≤0.1/≤0.25, TBT mobile ≤200/≤600, desktop TBT
  справочно; предупреждение о лабораторном замере; `mobile` и `desktop` не
  смешиваются; данные — в `findings.json.lighthouse`). Без
  `data/lighthouse.json` блока, CSS и TOC нет; битый/неполный JSON не валит
  отчёт; 87 проверок, оценка 48/100, находки, реестр и `compare-reports.php`
  не меняются; `report.html` без JS/CDN и внешних стилей.
- `tools/bitrix/tests/smoke.php` — раздел 10 (Lighthouse), всего 249 проверок
  (было 227); реестр провайдеров — 17 доменов; guard `PHP_SAPI` проверен во
  всех семи инструментах.
- Документация и состояние: `tools/bitrix/README.md` (инструкция Lighthouse,
  предупреждение о `localhost`/одной машине, пороги и состав блока),
  `docs/Тест-план.md`, `project-context.md`, `AGENTS.md`,
  `templates/verify-checklist.md`, `ЧИТАЙ.md`, `compact/01-context.txt`,
  снимки `test/ai-chat`, зеркало; в бэклоге — 2 открытых пункта.

## [0.8.0] — 2026-12-17

Доработки по оценкам экспорта и улучшений отчёта
(`D:\Анализ info\171226\Экспорт и улучшения отчёта`: `клауд.txt`,
`Общее.txt`): закрыты 12 пунктов бэклога (8 P1, 4 P2), открытыми остались
2 заблокированных пункта (1×P0, 1×P1).

### Добавлено

- `--web-php=` в `make-snapshot.php` и `elv_runtime_php_process()` в
  `export-runtime.php`: `elv-audit.php` собирает веб-настройки PHP до
  запуска CLI и подмешивает раздел `php` в `runtime.json` через временный
  JSON-файл (удаляется после прогона); CLI-режим не изменился.
- `report.doc` — HTML-копия отчёта с Word MIME (`application/msword`),
  `ProgId` и UTF-8 BOM (без DOCX/PHPWord); `--csv-dir=tasks/` пишет 6 CSV
  (`summary`, `findings`, `checks`, `manual`, `deps`, `domains`) с UTF-8
  BOM, «;», CRLF и экранированием формул; в подвале `report.html` —
  относительные ссылки на существующие `report.doc`, `findings.json`,
  `tasks/summary.csv`, `report-editor.html` и `report.pdf`.
- `report.html`: якоря `id="finding-<id>"` и видимый ID у находок; рядом с
  оценкой — разбивка `100 − 15×критично − 5×внимание − 1×к сведению = N` и
  пошаговый расчёт (нули не скрываются, штраф больше 100 даёт 0); оглавление
  `position: sticky`, читаемое в печати и на узком экране.
- Блок «Как получить полный отчёт» при `no_data > 0` — 4 действия
  (13/8/4/1 проверок, итого 26 из 27 по эталону), предупреждение о
  возможном снижении оценки и печатный CSS; без `no_data` блока нет.
- `report-editor.html` — отдельный компаньон статусов: встроенный JSON,
  выбор `open`/`fixed`/`accepted`, комментарий, черновик в `localStorage`,
  скачивание `statuses.json`, копирование команды пересборки и сброс;
  `report.html` остаётся read-only без JS/`<select>`/`<input>`.
- `tools/bitrix/tests/smoke.php` — раздел 9 по пунктам 3–14; всего 227
  проверок (было 185).

### Исправлено

- `checks-files.php`: рекомендация `htaccess.bitrix` больше не советует
  `deny from all` на весь `/bitrix/` — точечно закрыть служебные
  подкаталоги (не админку, JS/CSS и обработчики) и проверить на стенде.
- `export-runtime.php`, `checks-security.php`: канонический порядок 2FA
  (резервные коды → проверка входа → обязательная 2FA);
  `otp_allow_recovery_codes` — `warning`, `otp_mandatory_using` — `info`;
  порядок сохраняется в топ-3, «Плане работ» и карточках.
- `make-report.php`: балл домена `score = null` при `checked = 0` (в HTML
  «—» вместо 100); 7 плашек покрытия считаются по статусам проверок и в
  сумме дают `summary.checks`, подписи «находок»/«проверок» и
  «Проверено»/«В норме» разделены; `finding.effect` берётся из провайдера
  для конкретной находки (групповой фолбэк сохранён); `agents.crontab`
  при `agents_use_crontab = null` получает `no_data` без находки,
  `N`/`Y` — как раньше; `--statuses` нормализуется (массив, JSON-строка,
  путь к файлу) и отражается в карточке и сводке (`fixed`/`accepted`), без
  карты HTML не меняется.
- Эталонный прогон текущими инструментами: 87 проверок, 48/100 (было
  47/100), 0 критичных, 9 `warning`, 7 `info`, 16 находок, 36 в норме,
  покрытие 54 из 87 (`no_data` 27, `not_checked` 5, `not_applicable` 1),
  реестр 34 строки (16 + 18). Сам эталонный снимок на диске не
  перезаписывался.

## [0.7.0] — 2026-12-17

### Добавлено

- `report.html` — визуальный слой по оценкам `D:\Анализ info\171226\Анализ
  аудит сайта bitrix` (Qwen и объединённая рецензия): у каждого из 7 статусов
  своя иконка, подпись и класс (`td.st.ok/fail/critical/info/nodata/notchk/na`),
  сворачиваемая легенда из 7 строк, `@media print` сохраняет рамки, иконки и
  полосу критичности без заливки; `no_data` и `not_checked` визуально не
  «норма».
- Сводка: полоса покрытия и разбивка по статусам, блок «Что чинить первым»
  (топ-3 находки с бейджами `severity` и `effort`).
- После сводки: «Что уже сделано хорошо» (до 7 значимых `pass`), план работ по
  `effort` («Быстрые победы», «Средне», «Требует разработчика/DevOps»); у
  находки бейджи `severity` + `effort`, последствие (`effect`) — в блоке
  «Риск» по критичности.
- Таблица доменов: иконки и полосы покрытия у 15 доменов; подвал: команда
  `php make-report.php --snapshot=... --registry-csv=tasks.csv --registry-md=tasks.md`
  и сворачиваемый глоссарий из 13 терминов.
- `tools/bitrix/tests/smoke.php` — 15 проверок визуального слоя (всего 185);
  `scripts/gate.php` — 9 проверок отчёта по эталонному снимку (без JS/CDN,
  легенда, статусы, покрытие/топ-3, «Быстрые победы», «Что уже сделано
  хорошо», риск на каждой находке, 15 доменов, глоссарий и команда реестра).
- Закрыты 4 пункта P2 бэклога; открыто 2 пункта (1×P0, 1×P1).

## [0.6.2] — 2026-12-16

### Добавлено

- `docs\audit\` — справочный набор из базы знаний `D:\info-main\00-Общее`:
  методика аудита Битрикса и упаковка услуги, чек-листы аудита и десктопа,
  регламент проверок, внешний скрипт `audit-site.ps1` с конфигами заголовков,
  шаблоны отчёта, discovery, SOW, due diligence, лицензий, оферты SaaS, DPA/ROPA,
  EULA, хранения данных и договоров/NDA/ИС, пример отчёта и КП по аудиту.
- `docs\README.md`, `ЧИТАЙ.md`, `README.md`, `project-context.md` и `AGENTS.md`
  указывают на справочник.

## [0.6.1] — 2026-12-16

Исправления по внешним оценкам (`D:\Анализ info\161226\Анализ аудит сайта
bitrix`): установка на сайт, веб-доступ, TLS в PHP 8, ложные срабатывания
внешнего контура, схема магазина, покрытие и выжимка для ИИ, CI-матрица и
живые проверки TLS и Linux-страницы.

### Добавлено

- `scripts/pack-web.php` — собирает установочный набор для сайта
  (`elv-audit.php` + пять инструментов + `report/*.php` в `elv-audit/tools/`);
  `elv-audit.php` проверяет полноту набора и называет недостающие файлы; гейт
  подключает собранный набор в чистом процессе.
- Внешний контур: факты `static` (сжатие и кеш первого CSS/JS/картинки), `seo`
  (`title`, `description`, `h1`, `canonical`, изображения без `alt`) и
  `sitemap` (GET `/sitemap.xml`); проверки `http.static`, `http.seo`,
  `http.sitemap`; всего восемь проверок `http.*`.
- `runtime.db.variables` — 16 переменных MySQL по белому списку (`SHOW
  VARIABLES`); проверки `db.innodb_buffer` и `db.slow_log`.
- `runtime.tree.hygiene` — права 777 в корне, `upload`, `local`, `bitrix`;
  дампы и архивы в корне; размеры и число файлов кеша; свободное место и
  процент на диске; проверки `tree.world_writable`, `tree.dumps`,
  `tree.cache_size`, `tree.disk_free`.
- `runtime.php` для веб-сбора: `opcache` (доступность, память, hit rate),
  `display_errors`, `session` (save_path, cookie-флаги); проверки
  `php.opcache`, `php.display_errors`, `php.session`. Из CLI поля не
  собираются и честно дают `no_data`.
- `runtime.core.hashes` — SHA-256 шести ключевых файлов ядра; проверка
  `core.hashes`.
- Покрытие и выжимка: `summary.coverage` (`checked`, `total`, `no_data`,
  `not_checked`, `not_applicable`), `domains` с проверками и баллами по
  доменам, `ai_summary` в `findings.json` и `manifest.json`; вывод покрытия,
  доменов и выжимки в `report.html`.
- CI `.github/workflows/gate.yml`: матрица PHP 8.0, 8.1, 8.3, 8.4; задача
  `tls-live` (`openssl s_server` с самоподписанным сертификатом на 5 дней,
  `days_left` 3–5, `verified=false`); задача `web-linux` (`pack-web.php`,
  `php -S`, 404 на прямой вызов инструментов, вход по CSRF, снимок с
  `skip_db/skip_meta/skip_runtime`, `meta.state=done`, `meta.runner=spawn`,
  скачивание `report.html`).
- `meta.runner` в `meta.json` прогона `elv-audit.php`: `spawn` или `inline`.
- Дымовой тест: 170 проверок (было 128).

### Изменено

- Прямой веб-вызов всех шести инструментов (`export-meta.php`,
  `export-runtime.php`, `make-report.php`, `check-external.php`,
  `compare-reports.php`, `make-snapshot.php`) отдаёт 404: `PHP_SAPI !== 'cli'`
  в блоке прямого запуска, сравнение путей через `realpath(...) ===
  realpath(__FILE__)`.
- TLS в PHP 8: сертификат принимается как `OpenSSLCertificate`, строка или
  ресурс; при отказе разбора причина пишется в `reason`; протокол при `null`
  помечается «версия не определена».
- Вердикты внешних путей: VCS проверяются по формату (`ref:`/40 hex, `[core]`,
  формат `entries`, маркеры `requires`), HTML не считается утечкой; PHP — только
  не-HTML ответ, начинающийся с PHP-тега; `.env` — непустой ответ с `KEY=VALUE`.
  Массовые 403 без единого `exposed` дают `warning` «возможна блокировка
  WAF/CDN» (`paths.waf_suspected`).
- TTFB считается как `STARTTRANSFER_TIME − PRETRANSFER_TIME` (ожидание
  сервера), подключение — отдельно `connect_ms`; стримовый fallback помечен
  «включая подключение».
- `Content-Security-Policy` и `Referrer-Policy` — мягкие заголовки (`info`);
  `warning` остаётся для HSTS, `nosniff` и защиты от фреймов.
- Магазин: `orders_unpaid` исключает завершённые заказы (статус `F`); наличие
  таблиц и колонок проверяется по фактической схеме (`SHOW COLUMNS`), для
  журнала обмена есть запасное имя `b_sale_exchange_log_1c`, при нестандартной
  схеме — `shop.orders_data` с причиной, а не падение.
- Сканер секретов: плейсхолдеры проверяются по значению, имя ключа не
  участвует (`Prod-test-2026!` — находка, `your_password_here` — нет).
- Реестр работ: CSV-значения, начинающиеся с `=`, `+`, `-`, `@`, табуляции или
  CR, экранируются префиксом `'`.
- `ElvReportBuilder::check()` бросает исключение при `warning`/`critical` без
  карточки находки; `info` без находки остаётся допустимым.
- `urlrewrite.php` и `.access.php` входят в снимок как публичные файлы (без
  секретов).
- Веб-страница: проверка ключа сравнивает константу с плейсхолдером,
  собранным из двух частей, — массовая замена `CHANGE_ME` по файлу больше не
  ломает вход; CI `web-linux` меняет только строку константы, сохраняет cookie
  сессии на первом `GET` страницы входа и печатает начало страницы при пустом
  CSRF-токене.
- Гейт: счётчики документов сверяются с одним источником (smoke, отчёт,
  пункты бэклога, оба `01-context`), `ai_summary` в `findings.json` не пуст,
  набор `pack-web` подключается в чистом процессе.
- Документация: `tools/bitrix/README.md`, `README.md`, `docs/Тест-план.md`,
  `project-context.md`, `ЧИТАЙ.md`, `templates/verify-checklist.md`,
  `Что доделать.txt`, `test/ai-chat/01-context.txt` и
  `test/ai-chat/compact/01-context.txt` приведены к 170 проверкам smoke и
  87 проверкам отчёта.

### Проверено

- `php -l` изменённых файлов — 0 ошибок; smoke — 170/170; гейт (с зеркалом) —
  exit 0, 70 проверок, 0 провалов; отчёт по эталонному снимку — 87 проверок,
  47/100, 36 в норме, 0 критичных, 9 `warning`, 8 `info`, покрытие 55 из 87
  (`no_data` 26, `not_checked` 5, `not_applicable` 1), 15 доменов,
  `ai_summary` заполнен.
- Эталонный снимок на диске не перезаписывался (`report.html` и
  `findings.json` — прежние, 73 проверки); пересборка — только с
  подтверждением владельца.
- CI на GitHub: прогон `49811347083` по коммиту `b9054e2` — success по всем
  job (матрица PHP 8.0/8.1/8.3/8.4, `tls-live`, `web-linux` с
  `meta.runner=spawn`, `findings.json` и скачиванием `report.html`).

### Не проверено

- Негативные сценарии Linux-ветки `proc_open` вживую (таймаут, `kill -9
  php-fpm`, большой архив): в задачу CI не входят, локальный Docker-прогон не
  выполнялся.
- Живой HTTPS-сайт: TLS-ветка проверена фикстурами и CI `tls-live` на
  самоподписанном сертификате.
- Магазин на стенде с `sale`/`catalog`: такого стенда нет, проверки — на
  фикстурах.
- Повторный прогон `check-external.php` на стенде 8081 после правки TTFB не
  выполнялся (стенд не трогали); логика проверена фикстурами.

## [0.6.0] — 2026-12-16

Домен «Магазин»: проверки `sale`/`catalog` и обмена с 1С на агрегатах
`runtime.shop`. Живого стенда с магазином нет, поэтому проверки покрыты
фикстурами, а прогон на реальном `sale` остаётся открытым пунктом бэклога.

### Добавлено

- `tools/bitrix/report/checks-shop.php` — 8 проверок: модули `sale`/`catalog`,
  заказы и дата последнего, неоплаченные заказы старше 7 дней, включённые
  платёжные системы, службы доставки, товары каталога, товары без цены,
  давность журнала обмена с 1С. Нет модулей — одна строка `shop.modules`
  со статусом `not_applicable`; нет журнала обмена — `not_applicable`, а не
  находка.
- `elv_runtime_shop()` в `export-runtime.php` — раздел `runtime.shop`: только
  `SELECT` и агрегаты (заказы, оплата, доставка, товары и цены, журнал обмена).
  Суммы заказов, содержимое корзин, логины покупателей и текст журнала не
  выгружаются. Нет таблицы — `false`, а не падение снимка.
- Реестр провайдеров: 16 доменов, «Магазин» идёт после «Базы данных»;
  в карты `elv_report_domain()` и `elv_report_advice()` добавлена группа.
- Дымовой тест: 128 проверок (было 124) — магазин без модулей (`not_applicable`),
  магазин с данными (заказы, неоплаченные, оплата, доставка, пустой каталог,
  товары без цены, просроченный обмен), чистая витрина (`pass`), отсутствие
  раздела `shop` (`no_data` с причиной).

### Изменено

- `export-runtime.php`: раздел `shop` собирается всегда; сборка дополнена
  шагом 6c, шапка файла описывает новый раздел.
- Документация: строка провайдера и раздел `runtime.shop` в
  `tools/bitrix/README.md`, правило «магазин — только по агрегатам» в
  `AGENTS.md`, структура в `project-context.md`, 128 проверок в тест-плане и
  чек-листе, 74 проверки в отчёте по эталонному снимку.

### Проверено

- `php -l` изменённых файлов — 0 ошибок; smoke — 128/128; гейт — exit 0,
  57 проверок, 0 провалов; CI на GitHub — прогон `49766314719` success
  (55 проверок, зеркала в CI нет).
- Отчёт по эталонному снимку: 74 проверки (73 + `shop.modules`),
  47/100, 36 в норме; все прочие проверки, находки, сводка и HTML совпадают с
  отчётом до правки, кроме числа проверок и даты сборки.

### Не проверено

- Прогон на стенде с установленными `sale`/`catalog`: реальные имена таблиц и
  колонок (в частности, справочник доставки и журнал обмена) сверены с
  документацией, но не с живой базой магазина. Пункт P1 бэклога остаётся.

## [0.5.0] — 2026-12-16

Все домены проверок вынесены в провайдеры: `make-report.php` больше не
содержит проверок, только сборку контекста, шаблонный расчёт активного
шаблона, зависимости и сводку.

### Добавлено

- `tools/bitrix/report/checks-security.php` — 20 галок панели «Безопасность» и
  счётчики: антивирус, «Проверка системы», политика админов, 2FA. Две функции
  (`elv_report_checks_security`, `..._security_extra`), потому что домен
  печатается в двух местах отчёта; порядок проверок сохранён.
- `checks-indexing.php`, `checks-files.php`, `checks-code.php`,
  `checks-settings-php.php`, `checks-agents.php`, `checks-events.php`,
  `checks-cache.php`, `checks-template.php`, `checks-db.php`,
  `checks-manual.php` — остальные домены; правила галок безопасности
  (`elv_report_security_rules()`) переехали в `checks-security.php`.
- Дымовой тест: 124 проверки (было 123) — 15 доменов в реестре вместо трёх,
  домены без данных дают `no_data`, ручные пункты на месте.

### Изменено

- `make-report.php`: 1373 строки вместо 2640, проверок нет; активный шаблон
  считается здесь и передаётся провайдеру в `$ctx['active_template']`, потому
  что то же значение уходит в сводку `findings.json`.
- `tools/bitrix/report/providers.php`: 15 записей в порядке печати доменов.
- Убрано предупреждение `Undefined array key "tree"`: провайдер кода читает
  раздел через `?? []` и честно отдаёт `no_data`, как и раньше по смыслу.
- Документация: таблица провайдеров и счётчики в `tools/bitrix/README.md`,
  правило в `AGENTS.md`, структура в `project-context.md`, 124 проверки в
  тест-плане и чек-листе.

### Проверено

- `php -l` всех файлов `report/`, `make-report.php` и smoke — 0 ошибок;
  smoke — 124/124; гейт — exit 0, 56 проверок, 0 провалов, зеркало 26 файлов.
- Отчёт по эталонному снимку: 73 проверки, 47/100, 0 критичных; `findings.json`
  и `report.html` совпадают с отчётом до переноса, кроме даты сборки.
- CI на GitHub: прогон `49762084594` — success (54 проверки, без зеркала).

### Не проверено

- Полный прогон `make-snapshot.php --url=` на стенде не повторялся: перенос
  доменов не меняет сбор данных, но живого прогона в этом заходе не было.

## [0.4.0] — 2026-12-16

Провайдеры проверок: проверки доменов вынесены из монолита `make-report.php`
в отдельные файлы с общим форматом описаний.

### Добавлено

- `tools/bitrix/report/providers.php` — реестр провайдеров, загрузка файла,
  проверка описаний (обязательные `id`/`group`/`label`/`value`/`ok`, уникальный
  `id`, допустимый `status`) и `elv_report_apply_checks()` — единственное место,
  где описание становится проверкой и находкой. Ошибка провайдера — исключение,
  а не тихий пустой домен.
- `tools/bitrix/report/checks-snapshot.php`, `checks-infrastructure.php`,
  `checks-external.php` — проверки доменов «Снимок» (3), «Инфраструктура» (3)
  и «Внешний контур» (5) в формате `id, group, label, value, ok, severity,
  finding, status, reason`.
- Дымовой тест: 4 новые проверки (119 → 123) — реестр и файлы провайдеров,
  общий формат описаний, исключение на неизвестный домен, провал описания
  становится находкой.

### Изменено

- `make-report.php`: 170 строк проверок заменены вызовами провайдеров; контекст
  `$ctx` собирается из фактов снимка. Отчёт по эталонному снимку совпадает с
  прежним: 73 проверки, 47/100, в `report.html` и `findings.json` отличается
  только дата сборки.
- `scripts/gate.php` линтует `tools/bitrix/report/*.php` и требует
  `report/providers.php` в составе проекта.
- Документация: раздел «Провайдеры проверок» в `tools/bitrix/README.md`,
  правило в `AGENTS.md`, структура в `project-context.md` и `README.md`,
  123 проверки в тест-плане и чек-листе.

### Проверено

- `php -l` изменённых и новых файлов — 0 ошибок; smoke — 123/123; гейт —
  exit 0, 45 проверок, 0 провалов, зеркало 15 файлов.
- CI на GitHub: прогон `49757156115` — success; в логе smoke 123, отчёт 73.
- Отчёт по эталонному снимку: 73 проверки, 47/100; `report.html` и
  `findings.json` совпадают с прежними, кроме даты сборки.

### Не проверено

- Остальные домены (безопасность, индексация, файлы, база, администраторы,
  код проекта) по-прежнему в `make-report.php`: P2 сужен до их переноса, это
  открытый пункт бэклога, а не сделанное.
- `make-snapshot.php` с провайдерами прогнан только через дымовой тест и
  эталонный снимок; полный прогон на стенде с `--url=` не повторялся.

## [0.3.0] — 2026-12-16

Три P2 из бэклога: PDF пересобирается тем же инструментом, зеркало
синхронизируется скриптом, публикация проверяется в CI.

### Добавлено

- `tools/bitrix/make-pdf.php` — PDF из готового `report.html` печатью headless
  Chrome/Edge/Chromium: поиск браузера (`--browser=`, `ELV_BROWSER`, типовые
  пути Windows/Linux/macOS), временный профиль, отключённые колонтитулы,
  проверка сигнатуры `%PDF-` и размера. Эталонный `report.pdf` пересобран:
  505,5 КБ, 20 страниц.
- `scripts/mirror.php` — синхронизация `tools\bitrix` → база знаний: копия
  новых и изменённых файлов через временный файл, сверка SHA-256, `--check`
  без записи, `--prune` для лишних файлов; отказ, если источник и цель вложены
  друг в друга.
- `.github/workflows/gate.yml` — CI на push и pull request: PHP 8.3, `php -l`
  инструментов, smoke и гейт с `--no-mirror` (зеркала в CI нет).
- Гейт требует `make-pdf.php`, `scripts/mirror.php` и файл workflow в составе
  проекта.

### Изменено

- Позиционирование отчёта: заголовок — «Срез конфигурации 1С-Битрикс», подзаголовок
  «срез конфигурации и карта проекта»; «аудит сайта» в шапке отчёта больше нет.
- `report.pdf` в эталонном снимке соответствует `report.html` от 16.12.2026.

### Проверено

- CI-прогон на GitHub: `49754271684` (job `153273032746`) — success, все шаги
  прошли: «Синтаксис PHP», «Дымовой тест», «Гейт». В логе: smoke — 119
  проверок, отчёт — 73 проверки, `Итог: проверок 38, провалов 0`; 38, а не 40,
  потому что проверок зеркала в CI нет.
- Локально: гейт — exit 0, 40 проверок, 0 провалов, зеркало 11 файлов.

### Не проверено

- PDF печатается браузером: разрывы страниц и вид зависят от версии
  Chrome/Edge, постраничная вёрстка не настраивается.

## [0.2.0] — 2026-12-16

Внешний контур: то, что снимок файлов и БД не видит, снимается отдельно и
попадает в тот же отчёт.

### Добавлено

- `check-external.php` — проверка сайта по URL без записи в него: сертификат
  TLS (протокол, шифр, CN, издатель, даты, `days_left`, `verified`; при ошибке
  цепочки — повтор без проверки, чтобы прочитать срок), редирект HTTP→HTTPS,
  защитные заголовки (HSTS только для HTTPS, `nosniff`, `X-Frame-Options` или
  CSP `frame-ancestors`, CSP, `Referrer-Policy`), 12 служебных путей с
  вердиктами (`exposed`, `executes`, `listing`, `blocked`, `redirect`,
  `neutral`, `soft_404`, `open`, `unknown`) и TTFB (медиана и p90 по трём
  запросам). Пишет `data/external.json` (формат `elv-bitrix-external/1`);
  тела ответов обрезаются до 2 КБ и в файл не попадают.
- `make-snapshot.php --url=` (он же `--external-url=`) и `--skip-external`:
  шаг «2b. Внешний контур» кладёт `data/external.json` в снимок; сетевые
  ошибки — только `warning`, снимок собирается.
- Отчёт: домен `external`, пять проверок `http.tls`, `http.redirect`,
  `http.headers`, `http.paths`, `http.ttfb`, карточки находок с последствием,
  трудозатратами и командой перепроверки; раздел 12d. Файл берётся из
  `<snapshot>/data/external.json` или по `--external=`. Без файла — пять
  `no_data` с причиной, а не «чисто».
- `tests/smoke.php` — 119 проверок: добавлены фикстуры заголовков (HTTPS и
  HTTP), шесть вердиктов путей, софт-404 по базовому ответу, плохие факты
  (четыре `warning` и `critical` у путей, сертификат на 8 дней), хорошие факты
  (пять `pass`), HTTP без TLS и редиректа, чужой формат, отсутствие файла,
  находки в формате отчёта и отчёт с `external.json` / без него.

### Изменено

- Блок «Не проверялось» сокращён с шести пунктов до пяти: внешняя поверхность
  больше не ручная.
- Эталонный снимок 15.12.2026: отчёт 73 проверки (68 + 5 `no_data` внешнего
  слоя), 47/100, 36 в норме, 17 находок; `registry.csv` — 36 строк с шапкой.

### Не проверено

- `make-snapshot.php --url=` полным прогоном: внешний слой проверен отдельным
  запуском `check-external.php`, шаг 2b покрыт только чтением кода.
- Ветка TLS на живом HTTPS-сайте: стенд 8081 отвечает по HTTP, поэтому
  `http.tls` и `http.redirect` — `not_applicable`; факты TLS проверены
  фикстурами.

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
- `tests/smoke.php` — 119 проверок: robots по группам, фильтры снимка, статусы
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
- Эталонный снимок `snapshot-2026-12-15` пересобран: 47/100, 73 проверки,
  36 в норме, 0 критичных; `db.size`, `db.event_queue` и `db.admins_login` на
  старом `runtime.json` дают `no_data`.

### Не проверено

- Негативные тесты на стенде 8080: сайт отдаёт «trial истёк», лицензия не
  активирована; пять условий проверены на 8081 (`bitrix-new`).
- Ветка spawn (`proc_open`) на Linux: таймауты, большие архивы, обрыв FPM.
- Сравнение отчётов и реестр работ не выведены на веб-страницу
  `elv-audit.php`: только CLI.
- `report.pdf` в эталонном снимке остался от предыдущей версии отчёта.
