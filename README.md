# Аудит сайтов на 1С-Битрикс

Комплект инструментов для снимка живого сайта на 1С-Битрикс и отчёта по нему:
метаданные инфоблоков и HL-блоков, DDL без данных, настроечный слой,
безопасность, robots/sitemap, `.htaccess`, агенты, события — и один HTML-отчёт
с оценкой и находками.

Проект — рабочая площадка для развития инструментов. Эталонная копия
инструментов лежит в базе знаний: `D:\info-main\00-Общее\tools\bitrix`
(файлы синхронизируются вручную, SHA-256 сверяет `scripts\gate.bat`).

Публикация: https://github.com/elips0675-web/auditbitrix, ветка `main`.
CI — `.github/workflows/gate.yml`: `php -l`, smoke и гейт на push и pull
request на матрице PHP 8.0, 8.1, 8.3, 8.4; зеркало базы знаний живёт только на
рабочей машине, поэтому в CI гейт идёт с `--no-mirror`. Отдельные задачи
`tls-live` (живой TLS на `openssl s_server` с самоподписанным сертификатом) и
`web-linux` (веб-страница `elv-audit.php` на Linux с `proc_open`) — прогон
`49811347083` прошёл по всем job.

## Вход

| Хочу | Открыть |
|---|---|
| Быстро понять, что где | `ЧИТАЙ.md` |
| Работать как агент | `AGENTS.md` — команды, запреты, конец этапа |
| Увидеть стек, структуру, форматы | `project-context.md` |
| Найти документ | `docs\README.md` — карта: канон / черновик / архив |
| Взять чек-лист или шаблон договора | `docs\audit\README.md` |
| Взять открытый пункт | `Что доделать.txt` |
| Проверить правку | `scripts\gate.bat`, `templates\verify-checklist.md` |

## Состав

| Путь | Что там |
|---|---|
| `tools\bitrix\make-snapshot.php` | сборка снимка: код, DDL, метаданные, runtime, архив, отчёт |
| `tools\bitrix\export-meta.php` | метаданные: ядро, модули, инфоблоки, HL-блоки, сайты, шаблоны |
| `tools\bitrix\export-runtime.php` | настройки: опции, галки безопасности, robots, sitemap, `.htaccess`, `.settings.php`, агенты, события, магазин, `SHOW VARIABLES`, гигиена дерева, веб-настройки PHP, хеши ядра |
| `tools\bitrix\make-report.php` | `report.html` и `data/findings.json`: проверки, находки, покрытие, домены, `ai_summary`, оценка; реестр работ в CSV/Markdown |
| `tools\bitrix\report\` | провайдеры проверок: реестр `providers.php` и `checks-*.php` по доменам |
| `tools\bitrix\compare-reports.php` | сравнение двух отчётов: новые, закрытые и оставшиеся находки, оценка, проверки |
| `tools\bitrix\check-external.php` | внешний контур по URL: TLS, редирект, заголовки, коды служебных путей (+ WAF/CDN), TTFB без подключения, статика, SEO, sitemap → `data/external.json` |
| `tools\bitrix\check-server.php` | opt-in read-only сбор сервера из CLI владельца/администратора: лимиты PHP веб-процесса, `SHOW GLOBAL STATUS`/`SHOW REPLICA STATUS`, права/umask, cron, флаги SSH, свежесть бэкапов → `data/server.json` вне `DOCUMENT_ROOT`, без секретов |
| `tools\bitrix\make-pdf.php` | PDF из готового `report.html` печатью headless Chrome/Edge |
| `tools\bitrix\elv-audit.php` | веб-страница «одной кнопкой»: снимок и отчёт из браузера; проверяет полноту набора, пишет `runner` в `meta.json` |
| `tools\bitrix\snapshot-report.bat` | то же на Windows-сервере без командной строки |
| `tools\bitrix\tests\smoke.php` | дымовой тест: robots, фильтры снимка, статусы отчёта, живое дерево, магазин, внешний контур, серверные факты, реестр, сравнение, guard'ы CLI |
| `tools\bitrix\README.md` | полная документация: опции, состав архива, формат данных, проверки |
| `scripts\gate.php`, `gate.bat` | гейт: состав, `php -l`, smoke, отчёт, сверка зеркала |
| `scripts\mirror.php` | синхронизация зеркала `tools\bitrix` → база знаний: копия и SHA-256, `--check` без записи |
| `scripts\pack-web.php` | сборка установочного набора для сайта: `elv-audit.php` + инструменты + `report/*.php` в `elv-audit/tools/` |
| `scripts\make-test-snapshot.php` | снимок кода и документации для AI-чата в `test\ai-chat` (тематические `.txt` + `ALL-IN-ONE.txt`) |
| `scripts\make-compact-snapshot.php` | компактная версия того же снимка в `test\ai-chat\compact` (пять файлов, 433 КБ) |
| `docs\` | карта документации, workflow, грабли, бриф, тест-план, архив |
| `docs\audit\` | справочник из базы знаний: чек-листы аудита и регламент проверок, шаблоны отчётов, SOW, NDA/ИС, оферта, DPA, EULA, хранение, пример отчёта и КП |
| `templates\verify-checklist.md` | чек-лист проверки до/после правки |
| `snapshot-2026-12-15\bitrix-snapshot` | эталонный снимок стенда 04 (Битрикс 26.150.0): на диске 47/100, 73 проверки, 0 критичных; текущие инструменты собирают по нему 87 проверок, 48/100 (сам файл не перезаписывался) |
| `snapshot-full-2026-12-17\` | живой полный снимок стенда 8081 без `--skip-*` (доказательство P1-3): 88 проверок, 21/100, `no_data` 0; `web-run\`, `web-run-external\` (веб-прогон с внешним контуром: `runner: spawn`, `no_data` 0), `site-full.tar.gz`, `README.md` |
| `Что доделать.txt` | открытые пункты P0–P2 |
| `Что сделано.txt` | журнал: что сделано, чем проверено, что не проверено |

## Запуск

CLI (Linux/Windows), снимок и отчёт сразу:

```bat
php tools\bitrix\make-snapshot.php --docroot="D:\bitrix doker\www" --out=%TEMP%\site.tar.gz
```

Отчёт по готовому снимку:

```bat
php tools\bitrix\make-report.php --snapshot=snapshot-2026-12-15\bitrix-snapshot
```

Внешний контур отдельно: TLS, редирект, заголовки, служебные пути, TTFB,
статика, SEO и sitemap.

```bat
php tools\bitrix\check-external.php --url=https://site.example/ ^
  --out=%TEMP%\external.json
```

Снимок с внешним контуром: `make-snapshot.php --docroot=… --url=https://site.example/`
кладёт `data/external.json` в архив, отчёт подхватывает его сам.

Серверные факты (opt-in, только чтение, запуск владельцем/администратором из
CLI на сервере; `--out` обязан быть вне `DOCUMENT_ROOT`; секреты не пишутся):

```bat
php tools\bitrix\check-server.php --docroot=/var/www/html --out=/tmp/server.json ^
  --web-php=/tmp/web-php.json --backup-path=/var/backups --backup-max-age=7
```

Отметка о проверенном восстановлении бэкапа — `--restore-verified[=YYYY-MM-DD]`;
без неё свежий бэкап остаётся `info`/`manual`, а не `pass`. `data/server.json`
кладётся в снимок (`data/server.json`) и отчёт сам выставляет статусы
`server.*` и обновляет инфраструктурные пункты ручного чек-листа; без файла
отчёт не меняется.

PDF из отчёта (нужен Chrome, Edge или Chromium):

```bat
php tools\bitrix\make-pdf.php --html=snapshot-2026-12-15\bitrix-snapshot\report.html
```

Сравнить два прогона «до/после» и выгрузить реестр работ:

```bat
php tools\bitrix\compare-reports.php --before=old --after=new
php tools\bitrix\make-report.php --snapshot=snapshot-2026-12-15\bitrix-snapshot ^
  --registry-csv=registry.csv --registry-md=registry.md
```

Веб-страница: `elv-audit.php` кладётся в корень сайта, инструменты — в
`elv-audit/tools/`, ключ `ELV_AUDIT_KEY` заменяется в начале файла. Подробности
и требования — `tools\bitrix\README.md`.

Windows без терминала: перетащить папку сайта на
`tools\bitrix\snapshot-report.bat`.

Проверка самих инструментов, без сайта:

```bat
php -d short_open_tag=1 tools\bitrix\tests\smoke.php
php scripts\mirror.php
scripts\gate.bat
```

`gate.bat` дополнительно проверяет состав проекта, `php -l`, отчёт по
эталонному снимку и совпадение SHA-256 с копией в базе знаний.

## Что проверяется

- **Безопасность** — 20 галок панели «Безопасность», антивирус, «Проверка
  системы», политика группы администраторов, 2FA.
- **Индексация** — `robots.txt` по группам User-agent (закрыт ли сайт для
  `*`/Yandex/Google, а не для случайного BadBot), админка, карта сайта.
- **Файлы и веб-сервер** — корневой и `upload/.htaccess`, PHP в `upload/`,
  `Options -Indexes`, HTTPS-редирект, `LimitRequestBody`; гигиена дерева —
  права 777, дампы в корне, размеры кеша, свободное место.
- **Настройки PHP** — `.settings.php`, отладка, cookie, локальная/удалённая БД;
  для веб-сбора — OPcache, `display_errors`, cookie сессии.
- **Агенты и события** — выключенные, падающие, режим cron, дубли обработчиков.
- **Кеш, шаблон, БД** — объединение CSS/JS, `.default` как норма, таблицы в
  DDL, отсутствие `INSERT INTO`, размеры БД, очередь `b_event`, администраторы
  без входа, переменные MySQL (буфер InnoDB, slow log), хеши ядра.
- **Магазин** — модули `sale`/`catalog`, заказы и неоплаченные, платёжные
  системы, доставка, товары и цены, журнал обмена с 1С; без магазина —
  `not_applicable`, а не «чисто».
- **Внешний контур** — 8 проверок по URL: сертификат TLS и срок, редирект
  HTTP→HTTPS, защитные заголовки, коды 12 служебных путей (`.git`, `.env`,
  `init.php`, …) с пометкой возможной блокировки WAF/CDN, TTFB без времени
  подключения, сжатие/кеш статики, SEO-теги главной и доступность sitemap.
- **Инфраструктура и сервер** — 9 проверок `server.*` по `data/server.json`:
  файл и формат, лимиты PHP веб-процесса, `SHOW GLOBAL STATUS`, репликация,
  права/umask, расписание и журнал cron, SSH, свежесть и подтверждение
  восстановления бэкапов; без файла проверок нет, а ручной чек-лист и блок
  «Не проверялось» честно остаются `not_checked`.
- **Покрытие и выжимка** — рядом с оценкой видно, сколько проверок покрыто
  (`pass`/`warning`/`critical`), сколько `no_data`/`not_checked`/
  `not_applicable`, баллы и покрытие по доменам, а `ai_summary` даёт краткий
  текст фактов для ИИ-разбора.
- **Ручной чек-лист и блок «Не проверялось»** — 18 пунктов по четырём слоям
  (инфраструктура, ядро и код, интеграции, безопасность и данные): что
  смотреть, где, норма, причина и отметка; плюс короткий список того, что
  снимок не видит. Статусы слоя «Безопасность и данные» выводятся из проверок
  отчёта: `admins` (2FA, политика, входы; при проблемах `warning`, при норме
  `info`, но не `pass`), `tls` (по `http.tls`/`redirect`/`headers`) и `surface`
  (по `http.paths` и закрытым служебным путям/загрузке PHP); без нужных данных
  они остаются `manual`. `pdn` остаётся `manual`: юридические документы
  проверяет человек.

Статусы проверок: `pass`, `warning`/`critical`, `not_applicable` (например,
CAPTCHA при выключенной регистрации), `no_data` (модуль/таблица не
установлены), `not_checked`. «Нет данных» больше не считается «чисто».

## Что закрыто по рецензиям 15.12.2026

Источники: `D:\Анализ info\151226` (`Оценка Claude.txt`, «Свести всё в один
PHP-файл — плохая идея дипсик.txt», «Про универсальный аудитор… квен.txt»).

P0:

1. Запасной путь «внутри страницы» оживлён: сняты ранние CLI-guard из
   библиотек, `elv_snapshot_fail()` в вебе бросает исключение, а не делает
   `exit`.
2. `robots.txt` разбирается по группам User-agent; `blocks_all` — только для
   `*`/Yandex/Google, посторонние боты считаются отдельно.
3. Код не пропадает из снимка: фильтр по конкретным путям кеша, а не по любому
   сегменту `cache`/`tmp`.
4. Ключ аудит-страницы не уезжает в снимок: `elv-audit.php`, `elv-audit/` и
   `elv-audit-data/` исключаются по умолчанию.
5. Доступ к странице усилен: `0700` на каталог результатов, `.htaccess` deny,
   CSRF на вход, лимит попыток по IP в файле, таймаут простоя 2 ч, путь сайта
   скрыт до входа, `run.lock` от параллельных прогонов.

Дешёвые P1: статусы `no_data`/`not_applicable`/`not_checked`, `.default` как
норма, политика группы администраторов (ID 1), CAPTCHA при выключенной
регистрации, проверка EOL PHP, метка с секундами в `.bat`, атомарная запись
JSON, `SCRIPT_NAME` вместо `PHP_SELF`.

## Ограничения

Инструмент — срез конфигурации, а не полный аудит. Сервер, тюнинг БД, бэкапы,
интеграции и нагрузка остаются ручными: отчёт печатает их в
разделе «Ручной чек-лист» и кратко в блоке «Не проверялось». Внешний контур
(TLS, заголовки, служебные пути, TTFB, статика, SEO, sitemap) автоматизирован,
но требует сборки с `--url=`, готового `external.json` (`--external-file=`) или
URL из белого списка `ELV_AUDIT_EXTERNAL_URLS` в веб-режиме: без него восемь
проверок `http.*` дают `no_data`. Серверные факты снимает opt-in
`check-server.php` в `data/server.json`; без него `server.*` нет, а ручной
чек-лист остаётся `not_checked`/`manual`, тест восстановления бэкапа — вручную.
Слой «Безопасность и данные» получает статусы `admins`/`tls`/`surface` из
проверок отчёта, когда они есть (без данных — `manual`), `pdn` остаётся
`manual`. Пункты «Ядро и код» и «Интеграции» (`update`, `mail`, `load`, `1c`,
`payments`) тоже частично обновляются по фактам (`core.age`, `db.event_queue`,
`http.ttfb`, `shop.*`): проблемы дают `warning`/`critical`, чистые частичные
факты — `info` (не `pass`, ручной остаток назван в причине), без магазина
`1c`/`payments` — `not_applicable`, без нужных данных — `manual`;
`scenarios`, `links`, `services` и `pdn` остаются ручными.
Подробнее — `tools\bitrix\README.md`, раздел «Ограничения».
