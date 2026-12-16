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
request; зеркало базы знаний живёт только на рабочей машине, поэтому в CI гейт
идёт с `--no-mirror`.

## Вход

| Хочу | Открыть |
|---|---|
| Быстро понять, что где | `ЧИТАЙ.md` |
| Работать как агент | `AGENTS.md` — команды, запреты, конец этапа |
| Увидеть стек, структуру, форматы | `project-context.md` |
| Найти документ | `docs\README.md` — карта: канон / черновик / архив |
| Взять открытый пункт | `Что доделать.txt` |
| Проверить правку | `scripts\gate.bat`, `templates\verify-checklist.md` |

## Состав

| Путь | Что там |
|---|---|
| `tools\bitrix\make-snapshot.php` | сборка снимка: код, DDL, метаданные, runtime, архив, отчёт |
| `tools\bitrix\export-meta.php` | метаданные: ядро, модули, инфоблоки, HL-блоки, сайты, шаблоны |
| `tools\bitrix\export-runtime.php` | настройки: опции, галки безопасности, robots, sitemap, `.htaccess`, `.settings.php`, агенты, события |
| `tools\bitrix\make-report.php` | `report.html` и `data/findings.json`: проверки, находки, оценка; реестр работ в CSV/Markdown |
| `tools\bitrix\report\` | провайдеры проверок: реестр `providers.php` и `checks-*.php` по доменам |
| `tools\bitrix\compare-reports.php` | сравнение двух отчётов: новые, закрытые и оставшиеся находки, оценка, проверки |
| `tools\bitrix\check-external.php` | внешний контур по URL: TLS, редирект, заголовки, коды служебных путей, TTFB → `data/external.json` |
| `tools\bitrix\make-pdf.php` | PDF из готового `report.html` печатью headless Chrome/Edge |
| `tools\bitrix\elv-audit.php` | веб-страница «одной кнопкой»: снимок и отчёт из браузера |
| `tools\bitrix\snapshot-report.bat` | то же на Windows-сервере без командной строки |
| `tools\bitrix\tests\smoke.php` | дымовой тест: robots, фильтры снимка, статусы отчёта, живое дерево, реестр, сравнение |
| `tools\bitrix\README.md` | полная документация: опции, состав архива, формат данных, проверки |
| `scripts\gate.php`, `gate.bat` | гейт: состав, `php -l`, smoke, отчёт, сверка зеркала |
| `scripts\mirror.php` | синхронизация зеркала `tools\bitrix` → база знаний: копия и SHA-256, `--check` без записи |
| `scripts\make-test-snapshot.php` | снимок кода и документации для AI-чата в `test\ai-chat` (тематические `.txt` + `ALL-IN-ONE.txt`) |
| `scripts\make-compact-snapshot.php` | компактная версия того же снимка в `test\ai-chat\compact` (пять файлов, 433 КБ) |
| `docs\` | карта документации, workflow, грабли, бриф, тест-план, архив |
| `templates\verify-checklist.md` | чек-лист проверки до/после правки |
| `snapshot-2026-12-15\bitrix-snapshot` | эталонный снимок стенда 04 (Битрикс 26.150.0): 47/100, 73 проверки, 0 критичных |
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

Внешний контур отдельно: TLS, редирект, заголовки, служебные пути, TTFB.

```bat
php tools\bitrix\check-external.php --url=https://site.example/ ^
  --out=%TEMP%\external.json
```

Снимок с внешним контуром: `make-snapshot.php --docroot=… --url=https://site.example/`
кладёт `data/external.json` в архив, отчёт подхватывает его сам.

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
  `Options -Indexes`, HTTPS-редирект, `LimitRequestBody`.
- **Настройки PHP** — `.settings.php`, отладка, cookie, локальная/удалённая БД.
- **Агенты и события** — выключенные, падающие, режим cron, дубли обработчиков.
- **Кеш, шаблон, БД** — объединение CSS/JS, `.default` как норма, таблицы в
  DDL, отсутствие `INSERT INTO`.
- **Внешний контур** — сертификат TLS и срок, редирект HTTP→HTTPS,
  защитные заголовки, коды 12 служебных путей (`.git`, `.env`, `init.php`, …)
  и TTFB; снимается отдельным скриптом по URL.
- **Ручной чек-лист и блок «Не проверялось»** — 18 пунктов по четырём слоям
  (инфраструктура, ядро и код, интеграции, безопасность и данные): что
  смотреть, где, норма, причина и отметка; плюс короткий список того, что
  снимок не видит.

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
(TLS, заголовки, TTFB) автоматизирован, но требует сборки с `--url=`: без него
пять проверок `http.*` дают `no_data`. Подробнее —
`tools\bitrix\README.md`, раздел «Ограничения».
