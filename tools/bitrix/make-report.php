<?php

declare(strict_types=1);

/**
 * make-report.php — отчёт по уже собранному снимку 1С-Битрикс.
 *
 * Читает только файлы снимка (ничего не подключает к Битриксу и не пишет в БД):
 *   manifest.json       что и сколько собрано;
 *   data/runtime.json   шаблон, опции, безопасность, robots, htaccess, .settings.php,
 *                       агенты, события;
 *   db_schema.sql       DDL (проверка на INSERT);
 *   code/               дерево кода (наличие шаблона).
 *
 * Пишет рядом два артефакта из одних и тех же находок:
 *   data/findings.json  машинно-читаемый разбор: проверки, находки, зависимости;
 *   report.html         самодостаточный отчёт для человека (инлайн-CSS, без CDN,
 *                       без JS, печатается в PDF из браузера).
 *
 * Ничего не исправляет: только находит, объясняет и предлагает шаг.
 *
 * Запуск отдельно:
 *   php make-report.php --snapshot=/path/to/bitrix-snapshot [--quiet]
 *   php make-report.php --snapshot=... --html=/tmp/report.html --json=/tmp/findings.json
 *
 * Из make-snapshot.php вызывается как elv_report_generate($payload, $manifest).
 */

const ELV_REPORT_FORMAT = 'elv-bitrix-findings/1';
const ELV_REPORT_PENALTY = ['critical' => 15, 'warning' => 5, 'info' => 1];
const ELV_REPORT_SEVERITY_LABEL = [
    'critical' => 'критично',
    'warning' => 'внимание',
    'info' => 'к сведению',
];

require_once __DIR__ . '/check-external.php';

function elv_report_usage(): void
{
    fwrite(STDOUT, <<<TXT
Отчёт по снимку сайта 1С-Битрикс: data/findings.json и report.html.

  php make-report.php --snapshot=/path/to/bitrix-snapshot [--quiet]

  --snapshot=  каталог bitrix-snapshot (где лежат manifest.json и data/runtime.json)
  --external=  файл фактов внешнего контура (по умолчанию <snapshot>/data/external.json)
  --html=      куда писать HTML (по умолчанию <snapshot>/report.html)
  --json=      куда писать JSON (по умолчанию <snapshot>/data/findings.json)
  --no-html    не собирать HTML, только JSON
  --quiet      не печатать итог
  --registry-csv=ФАЙЛ  реестр работ в CSV (Excel: BOM, разделитель «;», CRLF)
  --registry-md=ФАЙЛ   реестр работ в Markdown
  --statuses=JSON      статусы находок: JSON-карта id→open|fixed|accepted или путь к JSON-файлу

Отчёт не меняет проект: только читает файлы снимка и пишет артефакты.

TXT);
}

function elv_report_fail(string $message, int $code = 1): void
{
    fwrite(STDERR, 'ОШИБКА: ' . $message . "\n");
    exit($code);
}

function elv_report_read_json(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function elv_report_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * ISO-время снимка → «15.12.2026 06:28 UTC» (пустое значение — прочерк).
 */
function elv_report_date(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    try {
        $date = new DateTimeImmutable($iso);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('d.m.Y H:i') . ' UTC';
    } catch (Throwable) {
        return $iso;
    }
}

/**
 * Сборщик проверок и находок: одна находка = одна неуспешная проверка.
 */
final class ElvReportBuilder
{
    /** @var array<int,array{id:string,domain:string,group:string,label:string,value:string,ok:bool,status:string,severity:?string,reason:string}> */
    public array $checks = [];

    /** @var array<int,array{id:string,domain:string,group:string,severity:string,title:string,object:string,evidence:string,recommendation:string,effect:string,effort:string,recheck:string}> */
    public array $findings = [];

    /**
     * @param array{title:string,object?:string,evidence?:string,recommendation:string,recheck:string,effect?:string,effort?:string}|null $finding
     * @param string $status pass|fail|warn|info|not_applicable|no_data|not_checked; по умолчанию выводится из $ok и $severity
     * @param string $reason почему проверка не выполнена; обязательно для no_data и not_checked
     */
    public function check(
        string $id,
        string $group,
        string $label,
        mixed $value,
        bool $ok,
        string $severity = 'info',
        ?array $finding = null,
        string $status = '',
        string $reason = ''
    ): void {
        $display = is_bool($value) ? ($value ? 'да' : 'нет') : (is_scalar($value) ? (string)$value : '');
        if ($status === '') {
            $status = $ok ? 'pass' : ($finding === null ? 'info' : $severity);
        }
        [$domain] = elv_report_domain($group);
        $reasonText = '';
        if (in_array($status, ['no_data', 'not_checked'], true)) {
            $reasonText = $reason !== '' ? $reason : ($display !== '' ? $display : 'причина не указана');
        }
        $this->checks[] = [
            'id' => $id,
            'domain' => $domain,
            'group' => $group,
            'label' => $label,
            'value' => $display,
            'ok' => $ok,
            'status' => $status,
            'severity' => $ok ? null : $severity,
            'reason' => $reasonText,
        ];
        if ($ok || $finding === null) {
            return;
        }
        [$effect, $effort] = elv_report_advice($group, $severity);
        $this->findings[] = [
            'id' => $id,
            'domain' => $domain,
            'group' => $group,
            'severity' => $severity,
            'title' => $finding['title'],
            'object' => $finding['object'] ?? '',
            'evidence' => $finding['evidence'] ?? ($label . ': ' . $display),
            'recommendation' => $finding['recommendation'],
            'effect' => $finding['effect'] ?? $effect,
            'effort' => $finding['effort'] ?? $effort,
            'recheck' => $finding['recheck'],
        ];
    }
}

/**
 * Правила для 20 галок панели «Безопасность».
 *
 * @return array<string,array{0:string,1:string,2:string,3:string}> [severity, заголовок находки, рекомендация, где перепроверить]
 */
function elv_report_security_rules(): array
{
    return [
        'filter_action' => ['critical', 'Проактивный фильтр выключен', 'Включить проактивную защиту: Настройки → Проактивная защита → «Агрессивность» = filter (или clear).', 'Панель «Безопасность» → Проактивный фильтр'],
        'filter_log' => ['warning', 'Фильтр не пишет события в журнал', 'Включить запись срабатываний фильтра в журнал.', 'Панель «Безопасность» → Проактивный фильтр → журнал'],
        'otp_enabled' => ['warning', 'Двухфакторная авторизация выключена', 'Включить двухфакторную авторизацию и проверить вход на одном администраторе.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'otp_mandatory_using' => ['warning', '2FA не обязательна для администраторов', 'Сделать 2FA обязательной для групп администраторов.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'otp_allow_recovery_codes' => ['info', 'Резервные коды 2FA запрещены', 'Разрешить резервные коды: иначе потеря телефона блокирует вход администратора.', 'Настройки → Безопасность → Двухфакторная авторизация'],
        'redirect_href_sign' => ['warning', 'Внешние ссылки не подписаны', 'Включить подпись внешних ссылок (redirect_href_sign = Y).', 'Настройки → Безопасность → Редиректы'],
        'redirect_referer_check' => ['info', 'Нет проверки Referer при редиректе', 'Включить проверку Referer при редиректе.', 'Настройки → Безопасность → Редиректы'],
        'redirect_log' => ['info', 'Редиректы не пишутся в журнал', 'Включить журнал редиректов.', 'Настройки → Безопасность → Редиректы'],
        'session_db' => ['info', 'Сессии не хранятся в БД', 'Хранить сессии в БД: нужно при нескольких серверах и для принудительного разлогина.', 'Настройки → Безопасность → Сессии'],
        'security_event_db_active' => ['warning', 'События безопасности не пишутся в БД', 'Включить запись событий безопасности в БД.', 'Настройки → Безопасность → Журнал событий'],
        'checker_region_kernel' => ['warning', 'Проверка целостности ядра выключена', 'Включить проверку целостности ядра.', 'Настройки → Безопасность → Проверка целостности'],
        'checker_region_public' => ['warning', 'Проверка целостности публичной части выключена', 'Включить проверку целостности публичной части.', 'Настройки → Безопасность → Проверка целостности'],
        'captcha_registration' => ['warning', 'CAPTCHA при регистрации выключена', 'Включить CAPTCHA при регистрации или защитить форму внешним сервисом.', 'Настройки → Безопасность → CAPTCHA'],
        'captcha_restoring_password' => ['warning', 'CAPTCHA при восстановлении пароля выключена', 'Включить CAPTCHA при восстановлении пароля.', 'Настройки → Безопасность → CAPTCHA'],
        'secure_logout' => ['warning', 'Нет разлогина при смене IP или браузера', 'Включить разлогин при смене IP или браузера (secure_logout).', 'Настройки → Безопасность → Сессии'],
        'secure_auth_forms' => ['warning', 'Формы входа не защищены (secure_auth_forms)', 'Включить защиту форм входа (secure_auth_forms).', 'Настройки → Безопасность → Авторизация'],
        'use_secure_password_cookies' => ['info', 'Cookie паролей без Secure', 'Включить Secure-cookie для паролей, если сайт работает по HTTPS.', 'Настройки → Безопасность → Авторизация'],
        'session_auth_only' => ['info', 'Сессия доступна неавторизованным', 'Ограничить сессию только авторизованными пользователями.', 'Настройки → Безопасность → Сессии'],
        'update_use_https' => ['warning', 'HTTPS не обязателен для обновлений и авторизации', 'Включить HTTPS для обновлений и авторизации.', 'Настройки → Безопасность → Авторизация'],
        'event_log_login' => ['warning', 'Журнал входов выключен', 'Включить журнал успешных и неуспешных входов.', 'Настройки → Безопасность → Журнал событий'],
    ];
}

/**
 * Домен проверки: машинный ключ и подпись для отчёта.
 *
 * @return array{0:string,1:string} [ключ, подпись]
 */
function elv_report_domain(string $group): array
{
    return [
        'Безопасность' => ['security', 'Безопасность'],
        'Индексация' => ['seo', 'Индексация'],
        'Файлы и веб-сервер' => ['files', 'Файлы и веб-сервер'],
        'Настройки PHP' => ['config', 'Настройки PHP'],
        'Агенты' => ['agents', 'Агенты и cron'],
        'События' => ['events', 'События'],
        'Кеш' => ['performance', 'Кеш и производительность'],
        'Шаблон' => ['template', 'Шаблон'],
        'База данных' => ['data', 'База данных'],
        'Код проекта' => ['code', 'Код проекта'],
        'Снимок' => ['snapshot', 'Полнота снимка'],
        'Инфраструктура' => ['infrastructure', 'Инфраструктура'],
        'Внешний контур' => ['external', 'Внешний контур'],
        'Не проверялось' => ['manual', 'Ручная проверка'],
    ][$group] ?? ['other', $group];
}

/**
 * Размер в байтах по-человечески: 512 байт, 1.5 КБ, 12.4 МБ, 1.24 ГБ.
 */
function elv_report_size(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 байт';
    }
    $units = ['байт', 'КБ', 'МБ', 'ГБ', 'ТБ'];
    $value = (float)$bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }
    $formatted = $unit === 0
        ? (string)(int)$value
        : number_format($value, $value < 10 ? 2 : 1, '.', ' ');

    return $formatted . ' ' . $units[$unit];
}

/**
 * Последствие находки и оценка трудозатрат по домену.
 *
 * Это ориентир для карточки ручного аудита, а не замер: часы зависят от
 * проекта и квалификации исполнителя. Точные значения можно передать в
 * $finding['effect'] и $finding['effort'].
 *
 * @return array{0:string,1:string} [последствие, трудозатраты]
 */
function elv_report_advice(string $group, string $severity): array
{
    $map = [
        'Безопасность' => [
            'Настройка входит в базовую защиту сайта: при инциденте она первой окажется слабым звеном.',
            '≈0,5 ч администратора',
        ],
        'Индексация' => [
            'Поисковики видят сайт хуже: теряется поисковый трафик и заказы из него.',
            '≈0,5 ч SEO-специалиста',
        ],
        'Файлы и веб-сервер' => [
            'Конфигурация веб-сервера отличается от штатной: лишний доступ к файлам или неверные ЧПУ.',
            '≈0,5 ч DevOps',
        ],
        'Настройки PHP' => [
            'Режим PHP нештатный: возможна утечка путей и ошибок, сложнее диагностика.',
            '≈0,5 ч DevOps',
        ],
        'Агенты' => [
            'Фоновые задачи идут на хитах или падают: рассылки, очистка и обмен нестабильны, ответ зависит от посетителя.',
            '≈1 ч разработчика',
        ],
        'События' => [
            'Обработчики срабатывают не так, как задумано: двойные записи, письма или потеря данных.',
            '≈1 ч разработчика',
        ],
        'Кеш' => [
            'Страницы собираются дольше: TTFB и нагрузка растут, особенно на каталоге.',
            '≈1–2 ч разработчика',
        ],
        'Шаблон' => [
            'Сайт может отдавать не тот шаблон: правки уходят «в никуда».',
            '≈0,5 ч разработчика',
        ],
        'База данных' => [
            'Схема неполная: структура и связи не разбираются, оценки по таблицам неточны.',
            '≈0,5 ч DevOps',
        ],
        'Код проекта' => [
            'В коде сайта есть следы, которых не должно быть: утечка исходников, обфускация или чуждая вставка.',
            '≈1–2 ч разработчика',
        ],
        'Снимок' => [
            'Снимок неполный: часть проверок не выполнится, отчёт осторожнее обычного.',
            '≈0,25 ч',
        ],
        'Инфраструктура' => [
            'Среда отличается от требований платформы: возможны несовместимости и уязвимости.',
            '≈1 ч DevOps',
        ],
        'Внешний контур' => [
            'Снаружи сайт отдаёт лишнее или отвечает медленно: это видно любому посетителю и сканеру.',
            '≈0,5–1 ч DevOps',
        ],
        'Не проверялось' => [
            'Пункт вне автоматики: без него картина неполная, причина указана в значении.',
            'ручная проверка',
        ],
    ];
    [$effect, $effort] = $map[$group] ?? ['Последствие для этой группы не описано.', 'уточнить'];
    if ($severity === 'critical') {
        $effect = 'Критично. ' . $effect;
    } elseif ($severity === 'info') {
        $effect = 'К сведению. ' . $effect;
    }
    return [$effect, $effort];
}

/**
 * Слои ручного чек-листа.
 *
 * @return array<string,string> ключ слоя => подпись
 */
function elv_report_manual_layers(): array
{
    return [
        'infrastructure' => 'Инфраструктура и сервер',
        'core' => 'Ядро и код',
        'integrations' => 'Интеграции',
        'security' => 'Безопасность и данные',
    ];
}

/**
 * Ручной чек-лист: то, что автоматика по снимку не проверяет.
 *
 * Статус `manual` — проверяется действием в админке или браузере;
 * `not_checked` — нужен доступ к серверу, которого у снимка нет.
 * `why` объясняет, почему пункт не автоматизирован, `expect` — что считается
 * нормой. Отметку о выполнении ставит человек, отчёт её не выдумывает.
 *
 * @return array<int,array{id:string,layer:string,item:string,where:string,expect:string,status:string,why:string}>
 */
function elv_report_manual_checklist(): array
{
    $manual = 'результат виден только при ручной проверке: в файлах снимка его нет';
    $server = 'нужен доступ к серверу: снимок читает только файлы сайта и схему БД';
    return [
        // Инфраструктура и сервер.
        [
            'id' => 'ssh',
            'layer' => 'infrastructure',
            'item' => 'Вход по SSH: ключи, запрет пароля и root',
            'where' => 'сервер: /etc/ssh/sshd_config, /var/log/auth.log, список ключей',
            'expect' => 'вход по ключам, PasswordAuthentication и PermitRootLogin выключены',
            'status' => 'not_checked',
            'why' => $server,
        ],
        [
            'id' => 'php-fpm',
            'layer' => 'infrastructure',
            'item' => 'PHP-FPM: пул, OPcache, лимиты памяти и времени',
            'where' => 'сервер: php-fpm.d/*.conf, phpinfo() на сайте, панель хостинга',
            'expect' => 'OPcache включён, memory_limit не ниже 256 МБ, display_errors выключен',
            'status' => 'not_checked',
            'why' => 'снимок видит версию процесса сбора, но не настройки пула PHP-FPM, OPcache и лимиты веб-процесса',
        ],
        [
            'id' => 'mysql',
            'layer' => 'infrastructure',
            'item' => 'Тюнинг MySQL: буферы, медленные запросы, репликация',
            'where' => 'MySQL: SHOW VARIABLES, SHOW GLOBAL STATUS, slow_query_log',
            'expect' => 'innodb_buffer_pool_size под размер базы, медленные запросы разобраны, репликация без отставания',
            'status' => 'not_checked',
            'why' => 'снимок видит размеры таблиц из information_schema, но не значения и статистику сервера',
        ],
        [
            'id' => 'backup',
            'layer' => 'infrastructure',
            'item' => 'Резервные копии и проверка восстановления',
            'where' => 'панель хостинга и бэкапов: последняя копия, тестовое восстановление',
            'expect' => 'копия свежая, восстановление проверено на отдельной копии сайта',
            'status' => 'not_checked',
            'why' => 'наличие копии и её пригодность не видны по файлам и схеме',
        ],
        [
            'id' => 'perms',
            'layer' => 'infrastructure',
            'item' => 'Права на файлах: 777, владелец, umask',
            'where' => 'SSH: find . -perm -o+w, ls -la по upload/ и bitrix/',
            'expect' => 'нет 777 на файлах и каталогах, владелец совпадает с пользователем PHP',
            'status' => 'not_checked',
            'why' => 'в снимке нет прав и владельцев файлов ОС',
        ],
        [
            'id' => 'cron',
            'layer' => 'infrastructure',
            'item' => 'Cron и системные задачи',
            'where' => 'SSH: crontab -l, /etc/cron.d, журнал выполнения',
            'expect' => 'агенты идут по cron без дублей с хит-режимом, задачи не падают',
            'status' => 'not_checked',
            'why' => 'режим cron виден по опции, а расписание и журнал запусков — нет',
        ],
        // Ядро и код.
        [
            'id' => 'update',
            'layer' => 'core',
            'item' => 'Обновления ядра и модулей, лицензия',
            'where' => 'админка: Marketplace → Обновление, Настройки → Лицензия',
            'expect' => 'ядро и модули обновлены, лицензия активна, обновления не отложены',
            'status' => 'manual',
            'why' => 'возраст ядра по дате сборки проверяется, а состояние обновлений, лицензия и отложенные обновления — нет',
        ],
        [
            'id' => 'scenarios',
            'layer' => 'core',
            'item' => 'Ключевые сценарии: заявка, заказ, оплата, регистрация',
            'where' => 'сайт в браузере под тестовым пользователем, письма и статусы',
            'expect' => 'сценарий проходит до конца, письма приходят, статусы меняются',
            'status' => 'manual',
            'why' => $manual,
        ],
        [
            'id' => 'mail',
            'layer' => 'core',
            'item' => 'Почтовые отправки: тестовое письмо и журнал',
            'where' => 'админка: Настройки → Почта, журнал b_event, тестовое письмо',
            'expect' => 'письма уходят, ошибок отправки нет',
            'status' => 'manual',
            'why' => 'отправку подтверждает только реальное письмо; состояние очереди b_event проверяет db.event_queue',
        ],
        [
            'id' => 'links',
            'layer' => 'core',
            'item' => 'Битые ссылки, 404 и цепочки редиректов',
            'where' => 'Яндекс.Вебмастер, access-логи, сканер ссылок по сайту',
            'expect' => 'важные страницы отдают 200, цепочек 301 и мягких 404 нет',
            'status' => 'manual',
            'why' => 'нужен обход сайта по HTTP, снимок коды ответов не видит',
        ],
        [
            'id' => 'load',
            'layer' => 'core',
            'item' => 'Нагрузка и Core Web Vitals',
            'where' => 'Lighthouse, ab или JMeter, мониторинг сервера под нагрузкой',
            'expect' => 'TTFB и LCP в норме, сайт держит целевой RPS без 502',
            'status' => 'manual',
            'why' => 'поведение под нагрузкой проверяется только на трафике или стенде',
        ],
        // Интеграции.
        [
            'id' => '1c',
            'layer' => 'integrations',
            'item' => 'Обмен с 1С: каталог, заказы, статусы',
            'where' => 'админка: Настройки → Обмен с 1С, журнал обмена, тестовая выгрузка',
            'expect' => 'обмен завершается без ошибок, дублей и потерянных заказов нет',
            'status' => 'manual',
            'why' => 'модуля обмена может не быть в снимке, а журнал обмена в него не входит',
        ],
        [
            'id' => 'payments',
            'layer' => 'integrations',
            'item' => 'Платёжные шлюзы и доставки',
            'where' => 'админка магазина: платёжные системы, тестовый заказ и оплата',
            'expect' => 'тестовая оплата проходит, статус заказа и чек меняются',
            'status' => 'manual',
            'why' => 'внешний шлюз требует тестового платежа, ключи в снимок не попадают',
        ],
        [
            'id' => 'services',
            'layer' => 'integrations',
            'item' => 'Внешние сервисы: Битрикс24, карты, CAPTCHA, CDN',
            'where' => 'настройки модулей и ключи, ответы сервисов в журнале',
            'expect' => 'ключи действуют, интеграция отвечает, ошибок в журнале нет',
            'status' => 'manual',
            'why' => 'ответы внешних сервисов не входят в снимок',
        ],
        // Безопасность и данные.
        [
            'id' => 'admins',
            'layer' => 'security',
            'item' => 'Пользователи и права: лишние администраторы, 2FA, пароли',
            'where' => 'админка: Пользователи, группы, политика паролей',
            'expect' => 'администраторов по минимуму, 2FA у всех, пароли по политике',
            'status' => 'manual',
            'why' => 'снимок видит галки 2FA и администраторов без входа, но не список всех пользователей и их пароли',
        ],
        [
            'id' => 'tls',
            'layer' => 'security',
            'item' => 'TLS, HSTS и security-заголовки',
            'where' => 'curl -I по сайту, SSL Labs, сканер заголовков',
            'expect' => 'HTTPS без ошибок, HSTS, CSP, X-Frame-Options, Referrer-Policy',
            'status' => 'manual',
            'why' => 'заголовки отдаёт веб-сервер и CDN, а не файлы снимка',
        ],
        [
            'id' => 'surface',
            'layer' => 'security',
            'item' => 'Служебные пути по HTTP: админка, upload/, .git/',
            'where' => 'curl по списку путей: /bitrix/admin/, /upload/, /.git/',
            'expect' => 'админка закрыта, листинг и .git недоступны, PHP в upload/ не исполняется',
            'status' => 'manual',
            'why' => 'доступность путей проверяется запросом к живому сайту',
        ],
        [
            'id' => 'pdn',
            'layer' => 'security',
            'item' => 'Персональные данные: согласия, политика, сроки хранения',
            'where' => 'страницы сайта, формы, договор и политика обработки ПДн',
            'expect' => 'согласие на обработку есть, политика опубликована, сроки заданы',
            'status' => 'manual',
            'why' => 'юридическая часть вне автоматики: нужен человек и документы',
        ],
    ];
}

/**
 * Статусы реестра работ: что стало с находкой после аудита.
 *
 * @return array<string,string> ключ => подпись
 */
function elv_report_registry_statuses(): array
{
    return [
        'open' => 'открыт',
        'fixed' => 'исправлен',
        'accepted' => 'принят: решено не исправлять',
    ];
}

/**
 * Реестр работ: находки автоматических проверок и ручной чек-лист одной
 * таблицей «проблема → место → что сделать → статус».
 *
 * Находки идут первыми, ручные пункты — следом с пометкой раздела: у них своя
 * природа (проверяет человек), поэтому статусы `manual`/`not_checked` не
 * смешиваются со статусами находок. Карта $statuses задаёт статус находки по
 * id; неизвестные id и недопустимые статусы игнорируются — по умолчанию
 * находка «открыта», отчёт ничего не придумывает.
 *
 * @param array<string,mixed> $report
 * @param array<string,string> $statuses id находки => open|fixed|accepted
 * @return array<int,array<string,string|int>>
 */
function elv_report_registry_rows(array $report, array $statuses = []): array
{
    $statusLabels = elv_report_registry_statuses();
    $severityLabels = ['critical' => 'критично', 'warning' => 'внимание', 'info' => 'к сведению'];
    $layers = elv_report_manual_layers();
    $rows = [];
    $n = 0;

    foreach (($report['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $id = (string)($finding['id'] ?? '');
        $status = $statuses[$id] ?? 'open';
        if (!isset($statusLabels[$status])) {
            $status = 'open';
        }
        $severity = (string)($finding['severity'] ?? '');
        $n++;
        $rows[] = [
            'section' => 'auto',
            'section_label' => 'Авто',
            'n' => $n,
            'id' => $id,
            'group' => (string)($finding['group'] ?? ''),
            'title' => (string)($finding['title'] ?? ''),
            'where' => (string)($finding['object'] ?? ''),
            'severity' => $severity,
            'severity_label' => $severityLabels[$severity] ?? $severity,
            'recommendation' => (string)($finding['recommendation'] ?? ''),
            'effect' => (string)($finding['effect'] ?? ''),
            'effort' => (string)($finding['effort'] ?? ''),
            'recheck' => (string)($finding['recheck'] ?? ''),
            'status' => $status,
            'status_label' => $statusLabels[$status],
        ];
    }

    foreach (($report['manual']['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $layer = (string)($item['layer'] ?? '');
        $status = (string)($item['status'] ?? 'manual');
        $n++;
        $rows[] = [
            'section' => 'manual',
            'section_label' => 'Вручную',
            'n' => $n,
            'id' => (string)($item['id'] ?? ''),
            'group' => $layers[$layer] ?? $layer,
            'title' => (string)($item['item'] ?? ''),
            'where' => (string)($item['where'] ?? ''),
            'severity' => '',
            'severity_label' => '—',
            'recommendation' => (string)($item['expect'] ?? ''),
            'effect' => (string)($item['why'] ?? ''),
            'effort' => '',
            'recheck' => '',
            'status' => $status,
            'status_label' => $status === 'not_checked' ? 'не проверялось' : 'вручную',
        ];
    }

    return $rows;
}

/**
 * Счётчики реестра: сколько находок открыто, исправлено, принято.
 *
 * @param array<int,array<string,string|int>> $rows
 * @return array{auto:int,manual:int,open:int,fixed:int,accepted:int,manual_items:int,not_checked:int}
 */
function elv_report_registry_summary(array $rows): array
{
    $sum = ['auto' => 0, 'manual' => 0, 'open' => 0, 'fixed' => 0, 'accepted' => 0, 'manual_items' => 0, 'not_checked' => 0];
    foreach ($rows as $row) {
        if (($row['section'] ?? '') === 'manual') {
            $sum['manual']++;
            if (($row['status'] ?? '') === 'not_checked') {
                $sum['not_checked']++;
            } else {
                $sum['manual_items']++;
            }
            continue;
        }
        $sum['auto']++;
        if (isset($sum[(string)$row['status']]) && in_array($row['status'], ['open', 'fixed', 'accepted'], true)) {
            $sum[(string)$row['status']]++;
        }
    }

    return $sum;
}

/**
 * Разбор --statuses: JSON-карта id→статус или путь к JSON-файлу.
 *
 * @return array<string,string>
 */
function elv_report_registry_parse_statuses(?string $raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }
    if (is_file($raw)) {
        $raw = (string)file_get_contents($raw);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('--statuses: ожидается JSON-карта id→статус или путь к JSON-файлу');
    }
    $allowed = elv_report_registry_statuses();
    $map = [];
    foreach ($data as $id => $status) {
        if (is_string($id) && is_string($status) && isset($allowed[$status])) {
            $map[$id] = $status;
        }
    }

    return $map;
}

/**
 * CSV реестра для Excel: UTF-8 BOM, разделитель «;», переводы строк CRLF.
 *
 * @param array<int,array<string,string|int>> $rows
 */
function elv_report_registry_csv(array $rows): string
{
    $escape = static function (string $value): string {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (strpbrk($value, ";\n\"") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    };

    $lines = [];
    $lines[] = implode(';', array_map($escape, [
        '№', 'Раздел', 'id', 'Проблема', 'Где', 'Блок', 'Критичность',
        'Рекомендация / норма', 'Последствие / почему', 'Трудозатраты', 'Как перепроверить', 'Статус',
    ]));
    foreach ($rows as $row) {
        $lines[] = implode(';', array_map($escape, [
            (string)$row['n'],
            (string)$row['section_label'],
            (string)$row['id'],
            (string)$row['title'],
            (string)$row['where'],
            (string)$row['group'],
            (string)$row['severity_label'],
            (string)$row['recommendation'],
            (string)$row['effect'],
            (string)$row['effort'],
            (string)$row['recheck'],
            (string)$row['status_label'],
        ]));
    }

    return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
}

function elv_report_registry_md_cell(string $value): string
{
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? $value;

    return str_replace('|', '\\|', $value);
}

/**
 * Markdown реестра: два раздела (находки и ручной чек-лист) и счётчики.
 *
 * @param array<int,array<string,string|int>> $rows
 * @param array<string,mixed> $report
 */
function elv_report_registry_md(array $rows, array $report): string
{
    $sum = elv_report_registry_summary($rows);
    $snapshot = is_array($report['snapshot'] ?? null) ? $report['snapshot'] : [];
    $summary = is_array($report['summary'] ?? null) ? $report['summary'] : [];
    $cell = 'elv_report_registry_md_cell';

    $auto = [];
    $manual = [];
    foreach ($rows as $row) {
        if (($row['section'] ?? '') === 'manual') {
            $manual[] = $row;
        } else {
            $auto[] = $row;
        }
    }

    $out = [];
    $out[] = '# Реестр работ и акт приёмки';
    $out[] = '';
    $out[] = 'Снимок: ' . $cell((string)($snapshot['docroot'] ?? '—'))
        . ' · собран: ' . $cell(elv_report_date($snapshot['collected_at'] ?? null))
        . ' · Bitrix ' . $cell((string)($snapshot['bitrix_version'] ?? '—'))
        . ' · PHP ' . $cell((string)($snapshot['php_version'] ?? '—')) . '.';
    $out[] = 'Оценка отчёта: ' . (int)($summary['score'] ?? 0) . '/100'
        . ' (критично ' . (int)($summary['critical'] ?? 0)
        . ', внимание ' . (int)($summary['warning'] ?? 0)
        . ', к сведению ' . (int)($summary['info'] ?? 0) . ').';
    $out[] = '';
    $out[] = 'Находок автоматических проверок: ' . $sum['auto']
        . ' — открыто ' . $sum['open'] . ', исправлено ' . $sum['fixed'] . ', принято ' . $sum['accepted'] . '.';
    $out[] = 'Ручных пунктов: ' . $sum['manual']
        . ' — вручную ' . $sum['manual_items'] . ', нужен доступ к серверу ' . $sum['not_checked'] . '.';
    $out[] = '';
    $out[] = 'Статус ставит исполнитель после работы: «исправлен» — проверка пройдена повторно,'
        . ' «принят» — решено не исправлять (риск осознан). Отчёт статусы не выдумывает.'
        . ' Ручные пункты отмечает человек: снимок их не проверяет.';
    $out[] = '';
    $out[] = '## Находки автоматических проверок';
    $out[] = '';
    if ($auto === []) {
        $out[] = 'Находок нет.';
    } else {
        $out[] = '| № | Проблема | Где | Блок | Критичность | Рекомендация | Трудозатраты | Перепроверка | Статус |';
        $out[] = '|---|---|---|---|---|---|---|---|---|';
        foreach ($auto as $row) {
            $out[] = '| ' . (int)$row['n']
                . ' | ' . $cell((string)$row['title'])
                . ' | ' . $cell((string)$row['where'])
                . ' | ' . $cell((string)$row['group'])
                . ' | ' . $cell((string)$row['severity_label'])
                . ' | ' . $cell((string)$row['recommendation'])
                . ' | ' . $cell((string)$row['effort'])
                . ' | ' . $cell((string)$row['recheck'])
                . ' | ' . $cell((string)$row['status_label']) . ' |';
        }
    }
    $out[] = '';
    $out[] = '## Ручной чек-лист';
    $out[] = '';
    $out[] = 'Пункты, которые снимок не проверяет: сервер, обновления, сценарии, интеграции, права и ПДн.'
        . ' Норма — что должно быть; «почему вручную» — почему это не автоматизировано.';
    $out[] = '';
    if ($manual === []) {
        $out[] = 'Пунктов нет.';
    } else {
        $out[] = '| № | Пункт | Где | Норма | Почему вручную | Статус |';
        $out[] = '|---|---|---|---|---|---|';
        foreach ($manual as $row) {
            $out[] = '| ' . (int)$row['n']
                . ' | ' . $cell((string)$row['title'])
                . ' | ' . $cell((string)$row['where'])
                . ' | ' . $cell((string)$row['recommendation'])
                . ' | ' . $cell((string)$row['effect'])
                . ' | ' . $cell((string)$row['status_label']) . ' |';
        }
    }
    $out[] = '';

    return implode("\n", $out);
}

function elv_report_count_files(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $count = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $count++;
        }
    }
    return $count;
}

/**
 * @param array<string,mixed> $manifest
 * @param array<string,mixed>|null $runtime
 * @return array<string,mixed>
 */
function elv_report_build(array $manifest, ?array $runtime, ?string $ddl, string $dir, ?array $external = null): array
{
    $b = new ElvReportBuilder();
    $counts = is_array($manifest['counts'] ?? null) ? $manifest['counts'] : [];
    $runtimeCounts = is_array($runtime['security']['counts'] ?? null) ? $runtime['security']['counts'] : [];

    // 1. Безопасность: 20 галок панели.
    $checksTotal = 0;
    $checksOk = 0;
    if ($runtime !== null && is_array($runtime['security']['checks'] ?? null)) {
        $rules = elv_report_security_rules();
        foreach ($runtime['security']['checks'] as $check) {
            $key = (string)($check['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $label = (string)($check['label'] ?? $key);
            if ($key === 'captcha_registration'
                && (string)($runtime['security']['settings']['new_user_registration'] ?? 'Y') === 'N') {
                // Регистрация выключена — CAPTCHA на ней не нужна. Раньше это
                // давало ложное «внимание» и минус в оценке.
                $b->check(
                    'security.' . $key,
                    'Безопасность',
                    $label,
                    'регистрация выключена',
                    true,
                    'info',
                    null,
                    'not_applicable'
                );
                continue;
            }
            $checksTotal++;
            $ok = !empty($check['ok']);
            if ($ok) {
                $checksOk++;
            }
            $rule = $rules[$key] ?? ['warning', 'Не выполнена проверка: ' . $label, 'Проверить настройку ' . $key . ' в панели «Безопасность».', 'Панель «Безопасность»'];
            $b->check(
                'security.' . $key,
                'Безопасность',
                $label,
                $check['value'] ?? '',
                $ok,
                $rule[0],
                [
                    'title' => $rule[1],
                    'object' => 'Опция ' . $key . ' модуля security/main',
                    'evidence' => 'security.checks["' . $key . '"] = ' . (is_scalar($check['value'] ?? null) ? (string)$check['value'] : '—'),
                    'recommendation' => $rule[2],
                    'recheck' => $rule[3],
                ]
            );
        }
    } else {
        // Снимок собран с --skip-runtime: это не «плохо», а отсутствие данных.
        $b->check(
            'security.checks',
            'Безопасность',
            'Чек-лист панели «Безопасность»',
            'нет данных: снимок собран без --skip-runtime',
            false,
            'info',
            null,
            'no_data'
        );
    }
    $b->check(
        'security.checks_total',
        'Безопасность',
        'Галок безопасности включено',
        $checksTotal > 0 ? ($checksOk . ' из ' . $checksTotal) : 'нет данных',
        $checksTotal > 0 && $checksOk === $checksTotal,
        'info',
        null,
        $checksTotal > 0 ? '' : 'no_data'
    );

    // 2. Индексация: robots.txt и карта сайта.
    if ($runtime !== null && is_array($runtime['robots'] ?? null)) {
        $robots = $runtime['robots'];
        $present = !empty($robots['present']);
        $b->check(
            'robots.present',
            'Индексация',
            'robots.txt найден',
            $present ? 'да, ' . (int)($robots['bytes'] ?? 0) . ' байт' : 'нет',
            $present,
            'warning',
            [
                'title' => 'robots.txt не найден',
                'object' => 'Корень сайта',
                'evidence' => 'robots.present = false',
                'recommendation' => 'Создать robots.txt: закрыть админку и служебные разделы, указать Sitemap.',
                'recheck' => 'Открыть /robots.txt',
            ]
        );
        if ($present) {
            $blocksAll = !empty($robots['blocks_all']);
            $b->check(
                'robots.blocks_all',
                'Индексация',
                'Сайт не закрыт от поиска целиком',
                $blocksAll ? 'закрыт' : 'открыт',
                !$blocksAll,
                'critical',
                [
                    'title' => 'robots.txt закрывает сайт целиком',
                    'object' => 'robots.txt',
                    'evidence' => 'Disallow: / для всех или основного user-agent',
                    'recommendation' => 'Убрать общий Disallow: /, оставить только служебные разделы.',
                    'recheck' => 'Открыть /robots.txt и «Проверка страницы» в Яндекс.Вебмастере',
                ]
            );
            $closesAdmin = !empty($robots['closes_admin']);
            $b->check(
                'robots.closes_admin',
                'Индексация',
                'Админка закрыта в robots.txt',
                $closesAdmin ? 'да' : 'нет',
                $closesAdmin,
                'warning',
                [
                    'title' => 'Админка не закрыта в robots.txt',
                    'object' => 'robots.txt',
                    'evidence' => 'нет Disallow для /bitrix/',
                    'recommendation' => 'Добавить Disallow: /bitrix/ и Disallow: /upload/ (кроме нужных файлов).',
                    'recheck' => 'Открыть /robots.txt',
                ]
            );
            $sitemapDirective = is_array($robots['sitemap'] ?? null) ? $robots['sitemap'] : [];
            $sitemapFiles = (int)($runtime['sitemap']['files_total'] ?? 0);
            $seoSitemap = (int)($runtime['sitemap']['seo']['sitemap'] ?? 0);
            $mapExists = $sitemapFiles > 0 || $seoSitemap > 0;
            if ($mapExists) {
                $mapFinding = null;
            } elseif ($sitemapDirective !== []) {
                $mapFinding = [
                    'title' => 'robots.txt ссылается на карту, которой нет',
                    'object' => (string)($sitemapDirective[0] ?? 'Sitemap'),
                    'evidence' => 'Sitemap: ' . implode(', ', array_map('strval', $sitemapDirective)) . '; sitemap*.xml = 0; b_seo_sitemap = 0',
                    'recommendation' => 'Сгенерировать карту или убрать Sitemap из robots.txt, чтобы не отдавать 404 поисковику.',
                    'recheck' => 'Открыть адрес из Sitemap',
                ];
            } else {
                $mapFinding = [
                    'title' => 'Карты сайта нет',
                    'object' => 'robots.txt / модуль seo',
                    'evidence' => 'sitemap*.xml = 0; b_seo_sitemap = 0; Sitemap в robots.txt нет',
                    'recommendation' => 'Включить генерацию карты в модуле seo или положить sitemap.xml и указать его в robots.txt.',
                    'recheck' => 'Открыть /sitemap.xml',
                ];
            }
            $b->check(
                'sitemap.present',
                'Индексация',
                'Карта сайта есть',
                $mapExists ? ('файлов: ' . $sitemapFiles . ', записей seo: ' . $seoSitemap) : ('нет, Sitemap в robots.txt: ' . count($sitemapDirective)),
                $mapExists,
                'warning',
                $mapFinding
            );
        }
    } else {
        $b->check('robots.data', 'Индексация', 'robots.txt разобран', 'нет данных', false, 'info', null, 'no_data');
    }

    // 3. Файлы и веб-сервер.
    if ($runtime !== null && is_array($runtime['htaccess'] ?? null)) {
        $ht = $runtime['htaccess'];
        $root = is_array($ht['root'] ?? null) ? $ht['root'] : [];
        $upload = is_array($ht['upload'] ?? null) ? $ht['upload'] : [];
        $bitrixHt = is_array($ht['bitrix'] ?? null) ? $ht['bitrix'] : [];

        $rootPresent = !empty($root['present']);
        $b->check(
            'htaccess.root',
            'Файлы и веб-сервер',
            'Корневой .htaccess',
            $rootPresent ? ((int)($root['bytes'] ?? 0) . ' байт') : 'нет',
            $rootPresent,
            'warning',
            [
                'title' => 'Нет корневого .htaccess',
                'object' => '/.htaccess',
                'evidence' => 'htaccess.root.present = false',
                'recommendation' => 'Вернуть штатный .htaccess Битрикса (ЧПУ, запреты, кеш). На nginx его роль выполняет конфиг сервера — тогда проверьте правила там.',
                'recheck' => 'Открыть /.htaccess',
            ]
        );
        if ($rootPresent) {
            $rules = (int)($root['rewrite_rules'] ?? 0);
            $b->check(
                'htaccess.root_rewrite',
                'Файлы и веб-сервер',
                'Правила RewriteRule в корне',
                $rules . ' шт.',
                $rules > 0,
                'warning',
                [
                    'title' => 'В .htaccess нет правил RewriteRule',
                    'object' => '/.htaccess',
                    'evidence' => 'rewrite_rules = 0',
                    'recommendation' => 'Без правил не работают ЧПУ и urlrewrite.php. Взять штатный .htaccess из дистрибутива.',
                    'recheck' => 'Открыть любую ЧПУ-страницу',
                ]
            );
            $noIndex = !empty($root['no_indexes']);
            $b->check(
                'htaccess.no_indexes',
                'Файлы и веб-сервер',
                'Листинг каталогов запрещён',
                $noIndex ? 'Options -Indexes' : 'нет',
                $noIndex,
                'info',
                [
                    'title' => 'Каталоги можно листать',
                    'object' => '/.htaccess',
                    'evidence' => 'no_indexes = false',
                    'recommendation' => 'Добавить Options -Indexes.',
                    'recheck' => 'Открыть каталог без index-файла',
                ]
            );
            $httpsRedirect = !empty($root['https_redirect']);
            $b->check(
                'htaccess.https_redirect',
                'Файлы и веб-сервер',
                'Редирект на HTTPS в .htaccess',
                $httpsRedirect ? 'да' : 'нет',
                $httpsRedirect,
                'info',
                [
                    'title' => 'В .htaccess нет редиректа на HTTPS',
                    'object' => '/.htaccess',
                    'evidence' => 'https_redirect = false',
                    'recommendation' => 'Если HTTPS уже обязателен, редирект может быть на nginx — проверьте, что HTTP не отдаёт сайт напрямую.',
                    'recheck' => 'Открыть http:// без S',
                ]
            );
            $limitBody = !empty($root['limit_request_body']);
            $b->check(
                'htaccess.limit_request_body',
                'Файлы и веб-сервер',
                'Ограничен размер запроса',
                $limitBody ? 'да' : 'нет',
                $limitBody,
                'info',
                [
                    'title' => 'Нет LimitRequestBody',
                    'object' => '/.htaccess',
                    'evidence' => 'limit_request_body = false',
                    'recommendation' => 'Ограничить размер тела запроса (например, 10–20 МБ), чтобы не принимать гигантские загрузки.',
                    'recheck' => '/.htaccess',
                ]
            );
        }

        $uploadPresent = !empty($upload['present']);
        $b->check(
            'htaccess.upload',
            'Файлы и веб-сервер',
            'upload/.htaccess существует',
            $uploadPresent ? 'да' : 'нет',
            $uploadPresent,
            'critical',
            [
                'title' => 'Каталог upload без .htaccess',
                'object' => '/upload/.htaccess',
                'evidence' => 'htaccess.upload.present = false',
                'recommendation' => 'Закрыть исполнение PHP в upload: SetHandler text/plain, php_flag engine off (как в штатном файле).',
                'recheck' => 'Положить тестовый .php в /upload/ и открыть его',
            ]
        );
        if ($uploadPresent) {
            $phpOff = !empty($upload['php_disabled']);
            $b->check(
                'htaccess.upload_php',
                'Файлы и веб-сервер',
                'PHP в upload не исполняется',
                $phpOff ? 'запрещён' : 'разрешён',
                $phpOff,
                'critical',
                [
                    'title' => 'В upload исполняется PHP',
                    'object' => '/upload/.htaccess',
                    'evidence' => 'php_disabled = false',
                    'recommendation' => 'Вернуть штатный upload/.htaccess: SetHandler text/plain и php_flag engine off.',
                    'recheck' => 'Загрузить .php в медиабиблиотеку и открыть ссылку',
                ]
            );
        }
        // Живое дерево upload: сам снимок каталог не копирует, поэтому
        // исполняемый/загруженный код проверяем по данным runtime.json.
        if (is_array($runtime['upload'] ?? null)) {
            $uploadPhp = $runtime['upload'];
            $phpCount = (int)($uploadPhp['count'] ?? 0);
            $phpSamples = is_array($uploadPhp['php'] ?? null) ? $uploadPhp['php'] : [];
            $sampleText = $phpSamples === [] ? '' : '; например: ' . implode(', ', array_slice($phpSamples, 0, 5));
            $b->check(
                'upload.php_files',
                'Файлы и веб-сервер',
                'В upload нет PHP-файлов',
                $phpCount === 0
                    ? 'нет'
                    : $phpCount . ' шт.' . (!empty($uploadPhp['truncated']) ? ' (список частичный)' : ''),
                $phpCount === 0,
                'warning',
                [
                    'title' => 'В upload лежат PHP-файлы',
                    'object' => '/upload/',
                    'evidence' => 'upload.php count = ' . $phpCount . $sampleText,
                    'recommendation' => 'Удалить PHP-файлы из upload: там только медиа. Проверить журнал доступа — загрузка кода в медиакаталог типовой след взлома.',
                    'recheck' => 'Найти в /upload/ файлы *.php',
                ]
            );
        }
        $bitrixPresent = !empty($bitrixHt['present']);
        $b->check(
            'htaccess.bitrix',
            'Файлы и веб-сервер',
            'bitrix/.htaccess закрывает служебный каталог',
            $bitrixPresent ? 'да' : 'нет',
            $bitrixPresent,
            'info',
            [
                'title' => 'Нет bitrix/.htaccess',
                'object' => '/bitrix/.htaccess',
                'evidence' => 'htaccess.bitrix.present = false',
                'recommendation' => 'Закрыть прямой доступ к служебным скриптам (deny from all), если веб-сервер это позволяет.',
                'recheck' => 'Открыть /bitrix/',
            ]
        );
    }

    // Живое дерево вне снимка: служебные пути в корне, подозрительный код
    // в local/ и размер init.php. Снимок эти пути не копирует.
    if ($runtime !== null) {
        $tree = $runtime['tree'];

        $exposed = is_array($tree['exposed'] ?? null) ? $tree['exposed'] : null;
        if ($exposed === null) {
            $b->check(
                'code.exposed',
                'Код проекта',
                'Служебные пути в корне: данные получены',
                'нет данных: раздел tree.exposed отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела tree'
            );
        } else {
            $found = is_array($exposed['found'] ?? null) ? $exposed['found'] : [];
            $closed = !empty($exposed['closed_by_htaccess']);
            $names = [];
            $details = [];
            foreach ($found as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = (string)($item['name'] ?? '');
                $names[] = $name;
                $details[] = $name
                    . ' (' . (int)($item['files'] ?? 0) . ' файлов, '
                    . elv_report_size((int)($item['bytes'] ?? 0))
                    . (!empty($item['truncated']) ? ', обход прерван' : '') . ')';
            }
            $b->check(
                'code.exposed',
                'Код проекта',
                'Служебных путей в корне нет',
                $names === [] ? 'нет' : implode(', ', $names),
                $names === [],
                $closed ? 'info' : 'warning',
                [
                    'title' => 'В корне сайта лежат служебные файлы',
                    'object' => implode(', ', $names),
                    'evidence' => implode('; ', $details)
                        . '; .htaccess ' . ($closed ? 'упоминает эти имена' : 'не закрывает их'),
                    'recommendation' => 'Убрать каталог контроля версий и .env из веб-доступного корня: перенести выше docroot или удалить. Если оставить нельзя — закрыть правилом в .htaccess и проверить ответ 404.',
                    'recheck' => 'Открыть в браузере /.git/HEAD и /.env — должно быть 404 или 403',
                ]
            );
        }

        $code = is_array($tree['code'] ?? null) ? $tree['code'] : null;
        if ($code === null) {
            $b->check(
                'code.suspicious',
                'Код проекта',
                'Код в local/: данные получены',
                'нет данных: раздел tree.code отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела tree'
            );
        } elseif (empty($code['present'])) {
            $b->check(
                'code.suspicious',
                'Код проекта',
                'Подозрительных вызовов в local/ нет',
                'каталога local/ нет — проверять нечего',
                true,
                'warning',
                null,
                'not_applicable'
            );
        } else {
            $hits = is_array($code['matches'] ?? null) ? $code['matches'] : [];
            $filesWithHits = (int)($code['files_with_hits'] ?? 0);
            $calls = 0;
            $samples = [];
            foreach ($hits as $match) {
                if (!is_array($match)) {
                    continue;
                }
                $tokens = is_array($match['tokens'] ?? null) ? $match['tokens'] : [];
                $parts = [];
                foreach ($tokens as $token => $count) {
                    $parts[] = $token . ' ×' . (int)$count;
                    $calls += (int)$count;
                }
                $samples[] = (string)($match['path'] ?? '') . ': ' . implode(', ', $parts);
            }
            $value = $filesWithHits === 0
                ? 'вызовов нет, файлов: ' . (int)($code['scanned'] ?? 0)
                : 'файлов: ' . $filesWithHits . ', вызовов: ' . $calls
                    . (!empty($code['truncated']) ? ' (список частичный)' : '');
            $b->check(
                'code.suspicious',
                'Код проекта',
                'В local/ нет eval, base64_decode и gzinflate',
                $value,
                $filesWithHits === 0,
                'warning',
                [
                    'title' => 'В local/ есть eval, base64_decode или gzinflate',
                    'object' => 'local/',
                    'evidence' => implode('; ', array_slice($samples, 0, 5)),
                    'recommendation' => 'Проверить каждый файл: в штатном коде эти вызовы редки. Если файл не знаком — сверить дату изменения с журналом доступа и запустить проверку целостности в панели «Безопасность».',
                    'recheck' => 'grep -RnE "\\b(eval|base64_decode|gzinflate)\\s*\\(" local/',
                ]
            );
        }

        $init = is_array($tree['init'] ?? null) ? $tree['init'] : null;
        if ($init === null) {
            $b->check(
                'code.init_size',
                'Код проекта',
                'Размер init.php: данные получены',
                'нет данных: раздел tree.init отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела tree'
            );
        } else {
            $limit = 131072;
            $parts = [];
            $big = [];
            foreach ($init as $file) {
                if (!is_array($file) || empty($file['present'])) {
                    continue;
                }
                $bytes = (int)($file['bytes'] ?? 0);
                $parts[] = (string)($file['file'] ?? '') . ' — ' . elv_report_size($bytes);
                if ($bytes > $limit) {
                    $big[] = (string)($file['file'] ?? '');
                }
            }
            $b->check(
                'code.init_size',
                'Код проекта',
                'init.php не разросся',
                $parts === [] ? 'файлов init.php нет' : implode(', ', $parts),
                $big === [],
                'warning',
                [
                    'title' => 'init.php слишком большой',
                    'object' => implode(', ', $big),
                    'evidence' => 'больше 128 КБ: ' . implode(', ', $big),
                    'recommendation' => 'Разнести логику из init.php по отдельным файлам и подключать их: в большом init.php трудно найти вставку, а его правка затрагивает весь сайт.',
                    'recheck' => 'wc -c local/php_interface/init.php bitrix/php_interface/init.php',
                ]
            );
        }
    }

    // 4. bitrix/.settings.php и PHP-настройки.
    if ($runtime !== null && is_array($runtime['settings_php'] ?? null)) {
        $sp = $runtime['settings_php'];
        $present = !empty($sp['present']);
        $b->check(
            'settings_php.present',
            'Настройки PHP',
            'bitrix/.settings.php найден',
            $present ? 'да' : 'нет',
            $present,
            'warning',
            [
                'title' => 'Нет bitrix/.settings.php',
                'object' => '/bitrix/.settings.php',
                'evidence' => 'settings_php.present = false',
                'recommendation' => 'Файл создаётся установщиком; без него часть настроек ядра берётся из dbconn.php или отсутствует.',
                'recheck' => 'Открыть /bitrix/.settings.php',
            ]
        );
        $safe = is_array($sp['safe_values'] ?? null) ? $sp['safe_values'] : [];
        $debug = !empty($safe['exception_handling.debug']);
        $b->check(
            'settings_php.debug',
            'Настройки PHP',
            'Отладка исключений выключена',
            $debug ? 'включена' : 'выключена',
            !$debug,
            'critical',
            [
                'title' => 'Включена отладка исключений',
                'object' => 'bitrix/.settings.php → exception_handling.debug',
                'evidence' => 'debug = true',
                'recommendation' => 'Выключить debug на проде: он показывает пути, SQL и стек ошибок посетителю.',
                'recheck' => 'Вызвать ошибку на тестовой странице',
            ]
        );
        $cookieSecure = !empty($safe['cookies.secure']);
        $https = false;
        foreach (($runtime['security']['checks'] ?? []) as $check) {
            if (($check['key'] ?? '') === 'update_use_https') {
                $https = !empty($check['ok']);
            }
        }
        $b->check(
            'settings_php.cookies_secure',
            'Настройки PHP',
            'Cookie только по HTTPS',
            $cookieSecure ? 'да' : 'нет',
            $cookieSecure || !$https,
            'warning',
            [
                'title' => 'Cookie не помечены Secure при работе по HTTPS',
                'object' => 'bitrix/.settings.php → cookies',
                'evidence' => 'cookies.secure = false, update_use_https = Y',
                'recommendation' => 'Включить cookies.secure (и http_only), иначе cookie уйдут по HTTP при первой возможности.',
                'recheck' => 'Ответ сервера: Set-Cookie с Secure',
            ]
        );
        $remote = false;
        foreach (($sp['connections'] ?? []) as $connection) {
            if (($connection['host'] ?? '') === 'remote') {
                $remote = true;
            }
        }
        $b->check(
            'settings_php.db_local',
            'Настройки PHP',
            'БД на том же сервере',
            $remote ? 'удалённая' : 'локальная',
            !$remote,
            'info',
            [
                'title' => 'База данных на отдельном сервере',
                'object' => 'bitrix/.settings.php → connections',
                'evidence' => 'host = remote',
                'recommendation' => 'Удалённая БД добавляет сетевую задержку на каждый запрос. Проверьте пинг и кеш; это не дефект, если так задумано.',
                'recheck' => 'Замер TTFB и время запросов',
            ]
        );
    }

    // 5. Агенты.
    if ($runtime !== null && is_array($runtime['agents'] ?? null)) {
        $agents = $runtime['agents'];
        $total = (int)($agents['total'] ?? 0);
        $active = (int)($agents['active'] ?? 0);
        $inactive = max(0, $total - $active);
        $b->check(
            'agents.inactive',
            'Агенты',
            'Все агенты включены',
            $inactive === 0 ? 'да' : ($inactive . ' выключено из ' . $total),
            $inactive === 0,
            'info',
            [
                'title' => 'Часть агентов выключена',
                'object' => 'b_agent',
                'evidence' => 'активных ' . $active . ' из ' . $total,
                'recommendation' => 'Проверить, что выключенные агенты не нужны: очистка кеша, почта, экспорт.',
                'recheck' => 'Настройки → Агенты',
            ]
        );
        $retry = 0;
        foreach (($agents['items'] ?? []) as $agent) {
            if ((int)($agent['RETRY_COUNT'] ?? 0) > 0) {
                $retry++;
            }
        }
        $b->check(
            'agents.retry',
            'Агенты',
            'Агенты без ошибок выполнения',
            $retry === 0 ? 'да' : ($retry . ' с RETRY_COUNT > 0'),
            $retry === 0,
            'warning',
            [
                'title' => 'Агенты падают при выполнении',
                'object' => 'b_agent',
                'evidence' => 'RETRY_COUNT > 0 у ' . $retry . ' агентов',
                'recommendation' => 'Посмотреть журнал и код агента: падение агента тихо ломает рассылки, очистку и экспорт.',
                'recheck' => 'Настройки → Агенты → RETRY_COUNT',
            ]
        );
        $crontab = $runtime['cache']['agents_use_crontab'] ?? null;
        $b->check(
            'agents.crontab',
            'Агенты',
            'Агенты выполняются по cron',
            $crontab === null ? 'не задано' : (string)$crontab,
            $crontab === 'Y',
            'info',
            [
                'title' => 'Агенты работают на хитах',
                'object' => 'Настройки → Агенты → «Выполнять по cron»',
                'evidence' => 'agents_use_crontab = ' . ($crontab === null ? 'null' : (string)$crontab),
                'recommendation' => 'Перевести агентов на cron: иначе часть работы выполняется посетителями и время ответа зависит от зашедшего.',
                'recheck' => 'Настройки → Агенты',
            ]
        );
    }

    // 6. События.
    if ($runtime !== null && is_array($runtime['events'] ?? null)) {
        $events = $runtime['events'];
        $total = (int)($events['total'] ?? 0);
        $b->check(
            'events.total',
            'События',
            'Обработчики событий зарегистрированы',
            $total . ' шт.',
            $total > 0,
            'info',
            [
                'title' => 'Нет обработчиков событий',
                'object' => 'b_module_to_module',
                'evidence' => 'всего 0',
                'recommendation' => 'Проверить, что модули установлены и штатные обработчики не удалены.',
                'recheck' => 'Настройки → Обработчики событий',
            ]
        );
        $seen = [];
        foreach (($events['items'] ?? []) as $event) {
            $key = implode('|', [
                (string)($event['FROM_MODULE_ID'] ?? ''),
                (string)($event['MESSAGE_ID'] ?? ''),
                (string)($event['TO_CLASS'] ?? ''),
                (string)($event['TO_METHOD'] ?? ''),
            ]);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
        }
        $dups = array_filter($seen, static fn(int $n): bool => $n > 1);
        $b->check(
            'events.duplicates',
            'События',
            'Нет дублей обработчиков',
            $dups === [] ? 'да' : (count($dups) . ' ключей'),
            $dups === [],
            'warning',
            [
                'title' => 'Один обработчик зарегистрирован несколько раз',
                'object' => 'b_module_to_module',
                'evidence' => count($dups) . ' повторяющихся ключей, например: ' . implode(', ', array_slice(array_keys($dups), 0, 3)),
                'recommendation' => 'Убрать дубли: обработчик выполнится дважды (двойная запись, двойная почта).',
                'recheck' => 'Настройки → Обработчики событий',
            ]
        );
    }

    // 7. Кеш.
    if ($runtime !== null && is_array($runtime['cache'] ?? null)) {
        foreach (['optimize_css_files' => 'CSS', 'optimize_js_files' => 'JS'] as $key => $label) {
            $value = $runtime['cache'][$key] ?? null;
            $b->check(
                'cache.' . $key,
                'Кеш',
                'Объединение ' . $label . ' включено',
                $value === null ? 'не задано' : (string)$value,
                $value === 'Y',
                'info',
                [
                    'title' => 'Объединение ' . $label . ' выключено',
                    'object' => 'Настройки → Кеш → ' . $key,
                    'evidence' => $key . ' = ' . ($value === null ? 'null' : (string)$value),
                    'recommendation' => 'Включить объединение файлов: меньше запросов, выше скорость.',
                    'recheck' => 'Настройки → Кеш',
                ]
            );
        }
    }

    // 8. Шаблон.
    $activeTemplate = null;
    foreach (($runtime['sites'] ?? []) as $site) {
        if (!empty($site['ACTIVE_TEMPLATE'])) {
            $activeTemplate = (string)$site['ACTIVE_TEMPLATE'];
            break;
        }
    }
    if ($activeTemplate === null && is_array($manifest['runtime'] ?? null)) {
        $activeTemplate = $manifest['runtime']['active_template'] ?? null;
    }
    // Нет строки в b_site_template — Bitrix берёт .default. Это норма,
    // а не «шаблон не найден» (рецензия 15.12.2026).
    if ($activeTemplate === null) {
        $activeTemplate = '.default';
    }
    $templateDirs = [
        $dir . '/code/local/templates/' . (string)$activeTemplate,
        $dir . '/code/bitrix/templates/' . (string)$activeTemplate,
    ];
    $templateFound = false;
    foreach ($templateDirs as $templateDir) {
        if (is_dir($templateDir)) {
            $templateFound = true;
        }
    }
    $b->check(
        'template.active',
        'Шаблон',
        'Активный шаблон найден в снимке',
        $activeTemplate === null ? 'не определён' : $activeTemplate,
        $activeTemplate !== null && ($templateFound || in_array($activeTemplate, ['.default', 'bitrix24', 'landing24'], true)),
        'warning',
        [
            'title' => 'Шаблон из БД не найден в коде',
            'object' => 'local/templates/' . (string)$activeTemplate,
            'evidence' => 'active_template = ' . (string)$activeTemplate . '; каталог в снимке отсутствует',
            'recommendation' => 'Проверить, что шаблон не системный и действительно лежит в проекте; иначе сайт отдаёт другой шаблон.',
            'recheck' => 'Настройки → Сайты → Шаблон',
        ]
    );

    // 9. База данных.
    $dbTables = (int)($counts['db_tables'] ?? 0);
    if ($ddl === null) {
        $b->check('db.schema', 'База данных', 'DDL-схема снята', 'нет: снимок собран с --skip-db', false, 'info', null, 'no_data');
    } else {
        $b->check(
            'db.tables',
            'База данных',
            'Таблицы в DDL',
            $dbTables . ' шт.',
            $dbTables > 0,
            'warning',
            [
                'title' => 'В DDL нет таблиц',
                'object' => 'db_schema.sql',
                'evidence' => 'CREATE TABLE = ' . $dbTables,
                'recommendation' => 'Переснять схему: без неё ИИ не увидит структуру проекта.',
                'recheck' => 'Открыть db_schema.sql',
            ]
        );
        $myisam = [];
        if (preg_match_all('/CREATE TABLE\s+`?([A-Za-z0-9_$]+)`?[^;]*?ENGINE\s*=\s*MyISAM/is', $ddl, $mm)) {
            $myisam = array_values(array_unique($mm[1]));
        }
        $myisamCount = count($myisam);
        $b->check(
            'db.engine_myisam',
            'База данных',
            'Таблицы на InnoDB',
            $myisamCount === 0 ? 'все InnoDB' : 'MyISAM: ' . $myisamCount,
            $myisamCount === 0,
            'warning',
            [
                'title' => 'Есть таблицы MyISAM',
                'object' => 'db_schema.sql',
                'evidence' => 'ENGINE=MyISAM: ' . $myisamCount
                    . ($myisam === [] ? '' : ' (' . implode(', ', array_slice($myisam, 0, 5)) . ')'),
                'recommendation' => 'Перевести таблицы на InnoDB: MyISAM не умеет транзакции, блокирует таблицу целиком и теряет данные после сбоя. Перед сменой проверить FULLTEXT-индексы.',
                'recheck' => 'SHOW TABLE STATUS WHERE Engine = \'MyISAM\'',
            ]
        );
        $hasInsert = stripos($ddl, 'INSERT INTO') !== false;
        $b->check(
            'db.no_data',
            'База данных',
            'В DDL нет данных',
            $hasInsert ? 'есть INSERT INTO' : 'да',
            !$hasInsert,
            'critical',
            [
                'title' => 'В схеме БД есть INSERT INTO',
                'object' => 'db_schema.sql',
                'evidence' => 'найден INSERT INTO',
                'recommendation' => 'Снять только структуру (--no-data). Данные в снимок не выгружаются.',
                'recheck' => 'grep INSERT INTO db_schema.sql',
            ]
        );
    }

    // 9b. База данных по runtime: размеры, очередь писем и администраторы.
    // В снимок попадают только агрегаты; запросы — SELECT.
    if ($runtime !== null) {
        $db = is_array($runtime['db'] ?? null) ? $runtime['db'] : [];

        $size = is_array($db['size'] ?? null) ? $db['size'] : null;
        if ($size === null) {
            $b->check(
                'db.size',
                'База данных',
                'Размер базы: данные получены',
                'нет данных: раздел db.size отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела db'
            );
        } elseif (empty($size['available'])) {
            $b->check(
                'db.size',
                'База данных',
                'Размер базы: данные получены',
                'нет данных: information_schema недоступна',
                false,
                'info',
                null,
                'no_data',
                (string)($size['error'] ?? 'запрос к information_schema не выполнен')
            );
        } else {
            $top = is_array($size['top'] ?? null) ? $size['top'] : [];
            $largest = is_array($top[0] ?? null) ? $top[0] : null;
            $value = elv_report_size((int)($size['total_bytes'] ?? 0))
                . ', таблиц: ' . (int)($size['tables'] ?? 0)
                . ', строк ≈ ' . number_format((int)($size['rows_approx'] ?? 0), 0, '.', ' ');
            if ($largest !== null) {
                $value .= '; крупнейшая ' . (string)($largest['name'] ?? '')
                    . ' — ' . elv_report_size((int)($largest['total_bytes'] ?? 0));
            }
            $b->check('db.size', 'База данных', 'Размер базы известен', $value, true, 'info');
        }

        $queue = is_array($db['event_queue'] ?? null) ? $db['event_queue'] : null;
        if ($queue === null) {
            $b->check(
                'db.event_queue',
                'База данных',
                'Очередь событий: данные получены',
                'нет данных: раздел db.event_queue отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела db'
            );
        } elseif (empty($queue['present'])) {
            $b->check(
                'db.event_queue',
                'База данных',
                'Очередь событий: данные получены',
                'нет данных: таблицы b_event нет',
                false,
                'info',
                null,
                'no_data',
                'таблица b_event отсутствует или недоступна'
            );
        } else {
            $total = (int)($queue['total'] ?? 0);
            $pending = (int)($queue['pending'] ?? 0);
            $stuck = (int)($queue['stuck'] ?? 0);
            $hours = (int)($queue['older_than_hours'] ?? 24);
            $oldest = $queue['oldest_pending'] ?? null;
            $b->check(
                'db.event_queue',
                'База данных',
                'Очередь событий не зависла',
                $stuck === 0
                    ? ('в ожидании ' . $pending . ' из ' . $total)
                    : ('зависло ' . $stuck . ' из ' . $pending . ', всего ' . $total),
                $stuck === 0,
                'warning',
                [
                    'title' => 'Очередь событий зависла',
                    'object' => 'b_event',
                    'evidence' => 'SUCCESS_EXEC = N старше ' . $hours . ' ч: ' . $stuck
                        . ($oldest === null ? '' : '; старейшее с ' . $oldest),
                    'recommendation' => 'Проверить агента отправки почты и настройки SMTP: необработанные события означают, что письма (заказы, восстановление пароля) не уходят. После починки запустить агента вручную.',
                    'recheck' => 'SELECT COUNT(*) FROM b_event WHERE SUCCESS_EXEC = \'N\'',
                ]
            );
        }

        $admins = is_array($db['admins'] ?? null) ? $db['admins'] : null;
        if ($admins === null) {
            $b->check(
                'db.admins_login',
                'Безопасность',
                'Администраторы: данные получены',
                'нет данных: раздел db.admins отсутствует',
                false,
                'info',
                null,
                'no_data',
                'снимок собран инструментами без раздела db'
            );
        } elseif (empty($admins['available'])) {
            $b->check(
                'db.admins_login',
                'Безопасность',
                'Администраторы: данные получены',
                'нет данных: b_user / b_user_group недоступны',
                false,
                'info',
                null,
                'no_data',
                (string)($admins['error'] ?? 'запрос к b_user не выполнен')
            );
        } else {
            $adminCount = (int)($admins['admins'] ?? 0);
            $never = is_array($admins['never_logged_in'] ?? null) ? $admins['never_logged_in'] : [];
            $stale = is_array($admins['stale'] ?? null) ? $admins['stale'] : [];
            $staleDays = (int)($admins['stale_days'] ?? 180);
            $idList = static function (array $list, int $limit = 10): string {
                $parts = [];
                foreach (array_slice($list, 0, $limit) as $value) {
                    $parts[] = 'ID ' . (int)$value;
                }
                if (count($list) > $limit) {
                    $parts[] = '…';
                }
                return implode(', ', $parts);
            };
            $staleText = [];
            foreach (array_slice($stale, 0, 10) as $item) {
                if (is_array($item)) {
                    $staleText[] = 'ID ' . (int)($item['id'] ?? 0) . ' — ' . (int)($item['days'] ?? 0) . ' дн.';
                }
            }
            $value = 'активных администраторов: ' . $adminCount;
            if ($never !== []) {
                $value .= '; без входа: ' . count($never);
            }
            if ($stale !== []) {
                $value .= '; не заходили ' . $staleDays . '+ дней: ' . count($stale);
            }
            $evidence = [];
            if ($never !== []) {
                $evidence[] = 'ни разу не входили: ' . $idList($never);
            }
            if ($staleText !== []) {
                $evidence[] = 'давно не входили: ' . implode(', ', $staleText);
            }
            if ($adminCount === 0) {
                $evidence[] = 'в группе администраторов (ID 1) нет активных пользователей';
            }
            $adminSeverity = ($never !== [] || $adminCount === 0) ? 'warning' : 'info';
            $adminTitle = $adminCount === 0
                ? 'Нет активных администраторов'
                : ($never !== [] ? 'Администратор без входа' : 'Администратор давно не входил');
            $b->check(
                'db.admins_login',
                'Безопасность',
                'Администраторы входят в панель',
                $value,
                $adminCount > 0 && $never === [] && $stale === [],
                $adminSeverity,
                [
                    'title' => $adminTitle,
                    'object' => 'b_user + b_user_group.GROUP_ID = 1',
                    'evidence' => implode('; ', $evidence),
                    'recommendation' => $adminCount === 0
                        ? 'Назначить активного администратора: без него панель недоступна, а сброс пароля некому подтвердить.'
                        : 'Отключить или понизить права учётным записям администраторов, которыми не пользуются: это лишний вход в панель. Если аккаунт нужен — проверить, что у него включена 2FA.',
                    'recheck' => 'Настройки → Пользователи → группа «Администраторы» → дата последнего входа',
                ]
            );
        }
    }

    // 10. Счётчики безопасности. null значит «таблицы нет / модуль не
    // установлен»; это no_data, а не «0 находок, чисто» (рецензия 15.12.2026).
    if ($runtimeCounts !== []) {
        if (array_key_exists('antivirus_findings', $runtimeCounts) && $runtimeCounts['antivirus_findings'] !== null) {
            $antivirus = (int)$runtimeCounts['antivirus_findings'];
            $b->check(
                'security.antivirus',
                'Безопасность',
                'Антивирус без находок',
                $antivirus . ' находок',
                $antivirus === 0,
                'critical',
                [
                    'title' => 'Антивирус нашёл подозрительные файлы',
                    'object' => 'b_sec_virus / журнал',
                    'evidence' => 'antivirus_findings = ' . $antivirus,
                    'recommendation' => 'Разобрать находки в панели «Безопасность» → Антивирус, начиная с изменённых файлов ядра.',
                    'recheck' => 'Панель «Безопасность» → Антивирус',
                ]
            );
        } else {
            $b->check(
                'security.antivirus',
                'Безопасность',
                'Антивирус: данные получены',
                'нет данных: модуль security не установлен или таблицы b_sec_virus нет',
                false,
                'info',
                null,
                'no_data'
            );
        }
        if (array_key_exists('sitecheck_results', $runtimeCounts) && $runtimeCounts['sitecheck_results'] !== null) {
            $sitecheck = (int)$runtimeCounts['sitecheck_results'];
            $b->check(
                'security.sitecheck',
                'Безопасность',
                '«Проверка системы» запускалась',
                $sitecheck . ' записей',
                $sitecheck > 0,
                'info',
                [
                    'title' => '«Проверка системы» не запускалась',
                    'object' => 'Модуль main → Проверка системы',
                    'evidence' => 'sitecheck_results = 0',
                    'recommendation' => 'Запустить штатную проверку: она находит расхождения версий и прав.',
                    'recheck' => 'Настройки → Инструменты → Проверка системы',
                ]
            );
        } else {
            $b->check(
                'security.sitecheck',
                'Безопасность',
                '«Проверка системы»: данные получены',
                'нет данных: таблицы b_security_sitecheck нет',
                false,
                'info',
                null,
                'no_data'
            );
        }
        $policyLevel = (string)($runtime['security']['admin_policy_level'] ?? '');
        $groupsWithPolicy = (int)($runtimeCounts['groups_with_policy'] ?? 0);
        $adminPolicy = is_array($runtime['security']['admin_group_policy'] ?? null)
            ? $runtime['security']['admin_group_policy']
            : null;
        // Политика «любой» группы (например, покупателей) — не норма.
        // Проверяем группу администраторов (ID 1) и общий уровень.
        $adminPolicyOk = $adminPolicy !== null || $policyLevel === 'high';
        $b->check(
            'security.admin_policy',
            'Безопасность',
            'Политика группы администраторов задана',
            $adminPolicy !== null
                ? ('задана, параметров: ' . count($adminPolicy))
                : ($groupsWithPolicy > 0
                    ? ('задана у ' . $groupsWithPolicy . ' групп, но не у администраторов')
                    : ('уровень: ' . ($policyLevel === '' ? '—' : $policyLevel))),
            $adminPolicyOk,
            'warning',
            [
                'title' => 'Политика безопасности админов не задана',
                'object' => 'b_group.ID = 1 → SECURITY_POLICY',
                'evidence' => 'admin_group_policy = null, уровень: ' . ($policyLevel === '' ? '—' : $policyLevel),
                'recommendation' => 'Назначить группе администраторов политику (пароли, срок жизни, блокировка) — иначе требования не действуют.',
                'recheck' => 'Настройки → Пользователи → Группы → Политика безопасности',
            ]
        );
        if (array_key_exists('users_with_2fa', $runtimeCounts) && $runtimeCounts['users_with_2fa'] !== null) {
            $b->check(
                'security.users_2fa',
                'Безопасность',
                'Второй фактор настроен у пользователей',
                (int)$runtimeCounts['users_with_2fa'] . ' пользователей',
                (int)$runtimeCounts['users_with_2fa'] > 0,
                'info'
            );
        }
    }

    // 11. Паспорт снимка.
    $files = (int)($manifest['files'] ?? 0);
    $b->check(
        'snapshot.files',
        'Снимок',
        'Код проекта собран',
        $files . ' файлов',
        $files > 0,
        'critical',
        [
            'title' => 'В снимке нет файлов кода',
            'object' => 'code/',
            'evidence' => 'manifest.files = ' . $files,
            'recommendation' => 'Проверить --docroot и права на чтение local/, bitrix/templates/, корня сайта.',
            'recheck' => 'Открыть file_tree.txt',
        ]
    );
    $runtimePresent = $runtime !== null;
    $b->check(
        'snapshot.runtime',
        'Снимок',
        'Настроечный слой собран',
        $runtimePresent ? 'да' : 'нет',
        $runtimePresent,
        'warning',
        [
            'title' => 'Настроечный слой не собран',
            'object' => 'data/runtime.json',
            'evidence' => 'раздел отсутствует',
            'recommendation' => 'Пересобрать без --skip-runtime: без него нет агентов, событий, галок и robots.',
            'recheck' => 'ls data/runtime.json',
        ]
    );
    foreach (($manifest['warnings'] ?? []) as $warning) {
        if (!is_string($warning) || $warning === '') {
            continue;
        }
        $b->check(
            'snapshot.warning.' . substr(sha1($warning), 0, 8),
            'Снимок',
            'Предупреждение сборки',
            $warning,
            false,
            'info',
            [
                'title' => 'Предупреждение при сборке',
                'object' => 'manifest.warnings',
                'evidence' => $warning,
                'recommendation' => 'Проверить, не потерялся ли файл или раздел снимка.',
                'recheck' => 'manifest.json → warnings',
            ]
        );
    }

    // 12. Версия PHP и честный блок «не проверялось».
    $phpVersion = (string)($manifest['php_version'] ?? '');
    if ($phpVersion !== '') {
        $phpSupported = version_compare($phpVersion, '8.1.0', '>=');
        $b->check(
            'php.version',
            'Инфраструктура',
            'Версия PHP процесса сборки поддерживается',
            $phpVersion . ' (процесс сборки)',
            $phpSupported,
            'warning',
            [
                'title' => 'Устаревшая версия PHP',
                'object' => 'PHP процесса сборки',
                'evidence' => 'php_version = ' . $phpVersion,
                'recommendation' => 'Перейти на PHP 8.2/8.3: ветки ниже 8.1 не получают обновлений безопасности. Версию PHP-FPM смотрите в проверке php.web_version.',
                'recheck' => 'php -v и phpinfo() на сайте',
            ]
        );
    }

    // 12b. Версия PHP веб-процесса: известна только при сборе через веб-страницу.
    $phpProcess = is_array($runtime['php'] ?? null) ? $runtime['php'] : null;
    if ($phpProcess === null) {
        $b->check(
            'php.web_version',
            'Инфраструктура',
            'Версия PHP веб-процесса: данные получены',
            'нет данных: раздел php отсутствует',
            false,
            'info',
            null,
            'no_data',
            'снимок собран инструментами без раздела php'
        );
    } elseif (empty($phpProcess['is_web'])) {
        $b->check(
            'php.web_version',
            'Инфраструктура',
            'Версия PHP веб-процесса: данные получены',
            'нет данных: сбор из CLI (' . (string)($phpProcess['sapi'] ?? 'cli') . ')',
            false,
            'info',
            null,
            'no_data',
            'снимок собран из CLI: версия веб-процесса не определена; запустите сбор через elv-audit.php'
        );
    } else {
        $webVersion = (string)($phpProcess['version'] ?? '');
        $webSapi = (string)($phpProcess['sapi'] ?? '');
        $webSupported = version_compare($webVersion, '8.1.0', '>=');
        $b->check(
            'php.web_version',
            'Инфраструктура',
            'Версия PHP веб-процесса поддерживается',
            $webVersion . ' (' . $webSapi . ')',
            $webSupported,
            'warning',
            [
                'title' => 'Устарела версия PHP веб-процесса',
                'object' => 'PHP ' . $webSapi,
                'evidence' => 'php.version = ' . $webVersion . ', sapi = ' . $webSapi,
                'recommendation' => 'Обновить PHP-FPM/Apache до 8.2 или 8.3: на старых ветках сайт получает уязвимости и теряет поддержку ядра.',
                'recheck' => 'phpinfo() на сайте или страница «Проверка системы» в админке',
            ]
        );
    }

    // 12c. Возраст ядра по дате сборки: давно не обновляли — находка.
    $core = is_array($runtime['core'] ?? null) ? $runtime['core'] : null;
    $coreDate = is_array($core) ? (string)($core['date'] ?? '') : '';
    if ($core === null || $coreDate === '') {
        $b->check(
            'core.age',
            'Инфраструктура',
            'Дата сборки ядра известна',
            'нет данных: SM_VERSION_DATE не определён',
            false,
            'info',
            null,
            'no_data',
            'константа SM_VERSION_DATE не определена, а bitrix/modules/main/classes/general/version.php не прочитан'
        );
    } else {
        $coreDays = (int)($core['age_days'] ?? 0);
        $coreLimit = 180;
        $b->check(
            'core.age',
            'Инфраструктура',
            'Ядро обновлялось за последние полгода',
            (string)($core['version'] ?? '') . ' от ' . $coreDate . ': ' . $coreDays . ' дн.',
            $coreDays <= $coreLimit,
            'warning',
            [
                'title' => 'Ядро давно не обновлялось',
                'object' => 'bitrix/modules/main/classes/general/version.php',
                'evidence' => 'SM_VERSION_DATE = ' . $coreDate . ' (' . $coreDays . ' дней назад)',
                'recommendation' => 'Обновить ядро и модули через Marketplace → Обновление платформы. Устаревшее ядро — известные уязвимости и несовместимость с новыми версиями PHP.',
                'recheck' => 'Админка → Marketplace → Обновление платформы',
            ]
        );
    }
    // 12d. Внешний контур: TLS, редирект, заголовки, служебные пути, TTFB.
    // Проверки считает check-external.php, чтобы скрипт и отчёт не расходились.
    foreach (elv_external_checks($external) as $externalCheck) {
        $b->check(
            (string)$externalCheck['id'],
            (string)$externalCheck['group'],
            (string)$externalCheck['label'],
            $externalCheck['value'],
            (bool)$externalCheck['ok'],
            (string)$externalCheck['severity'],
            is_array($externalCheck['finding'] ?? null) ? $externalCheck['finding'] : null,
            (string)($externalCheck['status'] ?? ''),
            (string)($externalCheck['reason'] ?? '')
        );
    }
    foreach ([
        ['server', 'Сервер и ОС', 'SSH, PHP-FPM pool, OPcache, fail2ban, AIDE/SELinux, права на сервере'],
        ['db', 'База данных', 'тюнинг MySQL, медленные запросы, репликация'],
        ['backup', 'Резервные копии', 'наличие копий и проверка восстановления'],
        ['integrations', 'Интеграции', 'обмен с 1С, платёжные шлюзы, доставки, Битрикс24'],
        ['load', 'Нагрузка', 'поведение под RPS, Core Web Vitals'],
    ] as [$skipId, $skipLabel, $skipReason]) {
        $b->check('not_checked.' . $skipId, 'Не проверялось', $skipLabel, $skipReason, false, 'info', null, 'not_checked');
    }

    // Зависимости: сколько связей у каждого модуля в снимке.
    $dependencies = [];
    $bump = static function (string $name, string $kind) use (&$dependencies): void {
        if ($name === '') {
            return;
        }
        if (!isset($dependencies[$name])) {
            $dependencies[$name] = ['name' => $name, 'agents' => 0, 'events_from' => 0, 'events_to' => 0, 'options' => 0];
        }
        $dependencies[$name][$kind]++;
    };
    if ($runtime !== null) {
        foreach (($runtime['agents']['by_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'agents');
            }
        }
        foreach (($runtime['events']['by_from_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'events_from');
            }
        }
        foreach (($runtime['events']['items'] ?? []) as $event) {
            $bump((string)($event['TO_MODULE_ID'] ?? ''), 'events_to');
        }
        foreach (($runtime['options']['total_by_module'] ?? []) as $module => $count) {
            for ($i = 0; $i < (int)$count; $i++) {
                $bump((string)$module, 'options');
            }
        }
    }
    foreach ($dependencies as &$row) {
        $row['total'] = $row['agents'] + $row['events_from'] + $row['events_to'] + $row['options'];
    }
    unset($row);
    $dependencies = array_values($dependencies);
    usort($dependencies, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

    // Сводка.
    $summary = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($b->findings as $finding) {
        $summary[$finding['severity']] = ($summary[$finding['severity']] ?? 0) + 1;
    }
    $penalty = 0;
    foreach (ELV_REPORT_PENALTY as $severity => $weight) {
        $penalty += ($summary[$severity] ?? 0) * $weight;
    }
    $score = max(0, 100 - $penalty);
    $checksOk = 0;
    foreach ($b->checks as $check) {
        if (($check['status'] ?? '') === 'pass') {
            $checksOk++;
        }
    }

    return [
        'format' => ELV_REPORT_FORMAT,
        'generated_at' => gmdate('c'),
        'snapshot' => [
            'format' => $manifest['format'] ?? null,
            'collected_at' => $manifest['collected_at'] ?? null,
            'docroot' => $manifest['docroot'] ?? null,
            'bitrix_version' => $manifest['bitrix_version'] ?? null,
            'php_version' => $manifest['php_version'] ?? null,
            'files' => $files,
            'code_bytes' => (int)($manifest['code_bytes'] ?? 0),
            'db_tables' => $dbTables,
            'db_schema' => $manifest['db_schema'] ?? null,
            'runtime' => $runtimePresent,
            'active_template' => $activeTemplate,
        ],
        'summary' => [
            'score' => $score,
            'penalty' => $penalty,
            'critical' => $summary['critical'] ?? 0,
            'warning' => $summary['warning'] ?? 0,
            'info' => $summary['info'] ?? 0,
            'checks' => count($b->checks),
            'checks_ok' => $checksOk,
        ],
        'checks' => $b->checks,
        'findings' => $b->findings,
        'manual' => [
            'layers' => elv_report_manual_layers(),
            'items' => elv_report_manual_checklist(),
        ],
        'dependencies' => $dependencies,
        'notes' => [
            'Оценка: 100 − 15×критично − 5×внимание − 1×к сведению, не ниже 0. Это не «рейтинг сайта», а сводка найденного.',
            'Индекс зависимостей: число связей модуля в снимке — агенты + события (входящие и исходящие) + опции. Чем больше, тем дороже ошибка в модуле.',
            'Время NEXT_EXEC агентов хранится в часовом поясе сервера, поэтому просрочка по нему не считается: проверяются только RETRY_COUNT и режим cron.',
            'Отчёт ничего не исправляет и не пишет в БД: автофикс не входит в снимок.',
            'Домен, последствие и трудозатраты в карточке находки — ориентир для ручной работы: часы по домену, а не замер. Уточняйте под проект; команда «Как перепроверить» — минимальная проверка после исправления.',
            'Ручной чек-лист — то, что снимок не проверяет: сервер, обновления, сценарии, интеграции, права и ПДн. Пункт «вручную» проверяется в админке или браузере, «не проверялось» требует доступа к серверу. Отметку о выполнении ставит человек: отчёт её не выдумывает. Список прикладывается к акту.',
        ],
    ];
}

/**
 * @param array<string,mixed> $report
 */
function elv_report_render_html(array $report): string
{
    $h = 'elv_report_h';
    $snap = $report['snapshot'];
    $sum = $report['summary'];
    $findings = $report['findings'];
    $checks = $report['checks'];
    $deps = $report['dependencies'];
    $score = (int)$sum['score'];

    usort($findings, static function (array $a, array $b): int {
        $order = ['critical' => 0, 'warning' => 1, 'info' => 2];
        return ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9);
    });

    $groups = [];
    foreach ($checks as $check) {
        $groups[$check['group']][] = $check;
    }

    $css = <<<'CSS'
:root{--ink:#1c2430;--muted:#5b6776;--line:#dfe5ec;--bg:#f5f7fa;--card:#fff;--accent:#2b6cb0;--crit:#b42318;--warn:#b54708;--info:#456;--ok:#1c7c46}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 "Segoe UI",system-ui,-apple-system,Arial,sans-serif}
.wrap{max-width:1060px;margin:0 auto;padding:32px 20px 56px}
header.page-head{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:28px 30px}
.eyebrow{margin:0 0 6px;color:var(--muted);font-size:12px;letter-spacing:.12em;text-transform:uppercase}
h1{margin:0 0 8px;font-size:30px;line-height:1.2}
.lede{margin:0;color:var(--muted)}
.chips{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 0;padding:0;list-style:none}
.chips li{border:1px solid var(--line);border-radius:999px;padding:4px 11px;font-size:13px;color:var(--muted);background:#fbfcfe}
nav.toc{display:flex;flex-wrap:wrap;gap:14px;margin:18px 0 22px;font-size:14px}
nav.toc a{color:var(--accent);text-decoration:none;border-bottom:1px solid transparent}
nav.toc a:hover{border-color:currentColor}
section{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:24px 26px;margin:0 0 18px}
section h2{margin:0 0 14px;font-size:20px}
.summary{display:flex;flex-wrap:wrap;gap:26px;align-items:center}
.score{display:flex;align-items:baseline;gap:6px;min-width:150px}
.score b{font-size:52px;line-height:1;font-weight:700}
.score small{color:var(--muted)}
.score-bar{flex:1;min-width:220px}
.bar{height:10px;border-radius:999px;background:#e8edf3;overflow:hidden}
.bar span{display:block;height:100%;background:var(--accent)}
.counts{display:flex;flex-wrap:wrap;gap:10px;margin:14px 0 0;padding:0;list-style:none}
.counts li{border-radius:10px;padding:8px 12px;font-size:14px;border:1px solid var(--line)}
.counts .c{border-color:#f3c2bd;background:#fff4f3;color:var(--crit)}
.counts .w{border-color:#f5d6a8;background:#fff8ee;color:var(--warn)}
.counts .i{border-color:#d7dde5;background:#f7f9fb;color:var(--info)}
.counts .o{border-color:#c7e3d2;background:#f2faf5;color:var(--ok)}
.formula{margin:14px 0 0;color:var(--muted);font-size:13px}
.finding{border:1px solid var(--line);border-left-width:4px;border-radius:10px;padding:16px 18px;margin:0 0 14px;background:#fff}
.finding.sev-critical{border-left-color:var(--crit)}
.finding.sev-warning{border-left-color:var(--warn)}
.finding.sev-info{border-left-color:#98a2b3}
.finding h3{margin:0 0 10px;font-size:17px}
.badge{display:inline-block;margin-right:8px;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;vertical-align:middle}
.sev-critical .badge{background:#fff4f3;color:var(--crit);border:1px solid #f3c2bd}
.sev-warning .badge{background:#fff8ee;color:var(--warn);border:1px solid #f5d6a8}
.sev-info .badge{background:#f2f4f7;color:#475467;border:1px solid #d7dde5}
dl.meta{display:grid;grid-template-columns:150px 1fr;gap:6px 14px;margin:0;font-size:14px}
dl.meta dt{color:var(--muted)}
dl.meta dd{margin:0}
code{background:#f4f6f9;border:1px solid #e6ebf1;border-radius:5px;padding:1px 5px;font:13px/1.4 Consolas,Menlo,monospace;word-break:break-word}
details.group{border:1px solid var(--line);border-radius:10px;margin:0 0 10px;background:#fcfdfe}
details.group summary{cursor:pointer;padding:11px 14px;font-weight:600;list-style:none}
details.group summary::-webkit-details-marker{display:none}
details.group summary span{float:right;color:var(--muted);font-weight:400}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:8px 10px;border-top:1px solid var(--line);vertical-align:top}
th{background:#f7f9fb;color:var(--muted);font-weight:600}
td.st{white-space:nowrap;font-weight:600}
td.st.ok{color:var(--ok)}
td.st.fail{color:var(--warn)}
td.st.critical{color:var(--crit)}
td.st.info{color:var(--muted)}
.empty{color:var(--muted);margin:0}
.reason{color:var(--muted);font-size:13px;margin-top:4px}
h3.layer{margin:22px 0 8px;font-size:16px}
h3.layer span{float:right;color:var(--muted);font-weight:400;font-size:13px}
td.st.skip{color:var(--muted);font-weight:400}
td.mark{width:64px;text-align:center;font-size:17px;color:#98a2b3}
table.manual th:nth-child(1){width:28%}table.manual th:nth-child(2){width:26%}table.manual th:nth-child(3){width:26%}table.manual th:nth-child(4){width:12%}table.manual th:nth-child(5){width:8%}
footer{color:var(--muted);font-size:13px;padding:0 4px}
footer p{margin:0 0 8px}
@media (max-width:720px){dl.meta{grid-template-columns:1fr}dl.meta dt{margin-top:8px}.summary{gap:16px}}
@media print{body{background:#fff}.wrap{max-width:none;padding:0}section,header.page-head{border-color:#ccc;break-inside:avoid}nav.toc{display:none}details.group{break-inside:avoid}}
CSS;

    $chips = [
        'Ядро: ' . ($snap['bitrix_version'] ?: '—'),
        'PHP: ' . ($snap['php_version'] ?: '—'),
        'Файлов кода: ' . (int)$snap['files'],
        'Таблиц: ' . (int)$snap['db_tables'],
        'Шаблон: ' . ($snap['active_template'] ?: '—'),
        'Собрано: ' . elv_report_date($snap['collected_at'] ? (string)$snap['collected_at'] : null),
    ];
    $out = [];
    $out[] = '<!doctype html><html lang="ru"><head><meta charset="utf-8">';
    $out[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
    $out[] = '<title>Срез конфигурации 1С-Битрикс — отчёт по снимку</title>';
    $out[] = '<style>' . $css . '</style></head><body><div class="wrap">';
    $out[] = '<header class="page-head">';
    $out[] = '<p class="eyebrow">Снимок проекта · срез конфигурации и карта проекта</p>';
    $out[] = '<h1>Срез конфигурации сайта на 1С-Битрикс</h1>';
    $out[] = '<p class="lede">' . $h($snap['docroot'] ?: 'DOCUMENT_ROOT не указан') . ' · сформировано ' . $h(elv_report_date((string)$report['generated_at'])) . '</p>';
    $out[] = '<ul class="chips">';
    foreach ($chips as $chip) {
        $out[] = '<li>' . $h($chip) . '</li>';
    }
    $out[] = '</ul></header>';

    $out[] = '<nav class="toc"><a href="#summary">Сводка</a><a href="#findings">Находки</a><a href="#manual">Ручной чек-лист</a><a href="#checks">Что проверялось</a><a href="#deps">Зависимости</a><a href="#passport">Паспорт снимка</a></nav>';

    // Сводка.
    $out[] = '<section id="summary"><h2>Сводка</h2><div class="summary">';
    $out[] = '<div class="score"><b>' . $score . '</b><small>из 100</small></div>';
    $out[] = '<div class="score-bar"><div class="bar"><span style="width:' . $score . '%"></span></div>';
    $out[] = '<p class="formula">Проверок: ' . (int)$sum['checks'] . ', в норме: ' . (int)$sum['checks_ok'] . '. Штраф: ' . (int)$sum['penalty'] . '.</p></div></div>';
    $out[] = '<ul class="counts">';
    $out[] = '<li class="c">критично: <b>' . (int)$sum['critical'] . '</b></li>';
    $out[] = '<li class="w">внимание: <b>' . (int)$sum['warning'] . '</b></li>';
    $out[] = '<li class="i">к сведению: <b>' . (int)$sum['info'] . '</b></li>';
    $out[] = '<li class="o">проверок в норме: <b>' . (int)$sum['checks_ok'] . '</b> из ' . (int)$sum['checks'] . '</li>';
    $out[] = '</ul>';
    $out[] = '<p class="formula">' . $h($report['notes'][0]) . '</p></section>';

    // Находки.
    $out[] = '<section id="findings"><h2>Находки</h2>';
    $out[] = '<p class="formula">' . $h($report['notes'][4]) . '</p>';
    if ($findings === []) {
        $out[] = '<p class="empty">Находок нет: все проверки в норме.</p>';
    }
    foreach ($findings as $finding) {
        $severity = (string)$finding['severity'];
        $out[] = '<article class="finding sev-' . $h($severity) . '">';
        $out[] = '<h3><span class="badge">' . $h(ELV_REPORT_SEVERITY_LABEL[$severity] ?? $severity) . '</span>' . $h($finding['title']) . '</h3>';
        $out[] = '<dl class="meta">';
        $out[] = '<dt>Домен</dt><dd>' . $h(elv_report_domain((string)$finding['group'])[1]) . '</dd>';
        if ($finding['object'] !== '') {
            $out[] = '<dt>Объект</dt><dd><code>' . $h($finding['object']) . '</code></dd>';
        }
        $out[] = '<dt>Доказательство</dt><dd>' . $h($finding['evidence']) . '</dd>';
        $out[] = '<dt>Что будет, если не чинить</dt><dd>' . $h($finding['effect']) . '</dd>';
        $out[] = '<dt>Что сделать</dt><dd>' . $h($finding['recommendation']) . '</dd>';
        $out[] = '<dt>Трудозатраты</dt><dd>' . $h($finding['effort']) . '</dd>';
        $out[] = '<dt>Как перепроверить</dt><dd>' . $h($finding['recheck']) . '</dd>';
        $out[] = '</dl></article>';
    }
    $out[] = '</section>';

    // Ручной чек-лист: то, что автоматика не проверяет.
    $manual = $report['manual'] ?? ['layers' => [], 'items' => []];
    $manualItems = is_array($manual['items'] ?? null) ? $manual['items'] : [];
    $manualByLayer = [];
    foreach ($manualItems as $item) {
        $manualByLayer[(string)$item['layer']][] = $item;
    }
    $manualManual = 0;
    $manualServer = 0;
    foreach ($manualItems as $item) {
        if (($item['status'] ?? '') === 'manual') {
            $manualManual++;
        } elseif (($item['status'] ?? '') === 'not_checked') {
            $manualServer++;
        }
    }
    $out[] = '<section id="manual"><h2>Ручной чек-лист</h2>';
    $out[] = '<p class="formula">Пунктов: ' . count($manualItems) . ' (вручную — ' . $manualManual
        . ', нужен доступ к серверу — ' . $manualServer . '). ' . $h($report['notes'][5]) . '</p>';
    foreach (($manual['layers'] ?? []) as $layerKey => $layerLabel) {
        $items = $manualByLayer[$layerKey] ?? [];
        if ($items === []) {
            continue;
        }
        $out[] = '<h3 class="layer">' . $h($layerLabel) . ' <span>' . count($items) . '</span></h3>';
        $out[] = '<table class="manual"><thead><tr><th>Что смотреть</th><th>Где смотреть</th><th>Норма</th><th>Статус</th><th>Отметка</th></tr></thead><tbody>';
        foreach ($items as $item) {
            $status = (string)($item['status'] ?? '');
            $statusText = $status === 'not_checked' ? 'не проверялось' : 'вручную';
            $out[] = '<tr><td>' . $h($item['item'] ?? '')
                . '<div class="reason">' . $h($item['why'] ?? '') . '</div></td>'
                . '<td>' . $h($item['where'] ?? '') . '</td>'
                . '<td>' . $h($item['expect'] ?? '') . '</td>'
                . '<td class="st skip">' . $h($statusText) . '</td>'
                . '<td class="mark">☐</td></tr>';
        }
        $out[] = '</tbody></table>';
    }
    $out[] = '</section>';

    // Что проверялось.
    $out[] = '<section id="checks"><h2>Что проверялось</h2>';
    $out[] = '<p class="formula">Видно не только «плохо», но и «проверено и в норме»: это отличает отчёт от списка претензий.</p>';
    foreach ($groups as $group => $groupChecks) {
        $ok = 0;
        foreach ($groupChecks as $check) {
            if (($check['status'] ?? '') === 'pass') {
                $ok++;
            }
        }
        $out[] = '<details class="group" open><summary>' . $h($group) . ' <span>' . $ok . ' из ' . count($groupChecks) . '</span></summary>';
        $out[] = '<table><thead><tr><th>Проверка</th><th>Значение</th><th>Итог</th></tr></thead><tbody>';
        foreach ($groupChecks as $check) {
            $status = (string)($check['status'] ?? '');
            if ($status === 'not_applicable') {
                $statusClass = 'skip';
                $statusText = 'не применимо';
            } elseif ($status === 'not_checked') {
                $statusClass = 'skip';
                $statusText = 'не проверялось';
            } elseif ($status === 'no_data') {
                $statusClass = 'skip';
                $statusText = 'нет данных';
            } elseif ($check['ok']) {
                $statusClass = 'ok';
                $statusText = 'норма';
            } elseif ($check['severity'] === 'critical') {
                $statusClass = 'critical';
                $statusText = 'критично';
            } elseif ($check['severity'] === 'warning') {
                $statusClass = 'fail';
                $statusText = 'внимание';
            } else {
                $statusClass = 'info';
                $statusText = 'к сведению';
            }
            $reason = (string)($check['reason'] ?? '');
            $out[] = '<tr><td>' . $h($check['label']) . '</td><td><code>' . $h($check['value']) . '</code>'
                . ($reason !== '' && $reason !== $check['value'] ? '<div class="reason">причина: ' . $h($reason) . '</div>' : '')
                . '</td><td class="st ' . $statusClass . '">' . $h($statusText) . '</td></tr>';
        }
        $out[] = '</tbody></table></details>';
    }
    $out[] = '</section>';

    // Зависимости.
    $out[] = '<section id="deps"><h2>Индекс зависимостей</h2>';
    $out[] = '<p class="formula">' . $h($report['notes'][1]) . '</p>';
    if ($deps === []) {
        $out[] = '<p class="empty">Связей не найдено: настроечный слой пуст.</p>';
    } else {
        $out[] = '<table><thead><tr><th>Модуль</th><th>Агенты</th><th>События →</th><th>События ←</th><th>Опции</th><th>Всего</th></tr></thead><tbody>';
        foreach (array_slice($deps, 0, 15) as $dep) {
            $out[] = '<tr><td><code>' . $h($dep['name']) . '</code></td><td>' . (int)$dep['agents'] . '</td><td>' . (int)$dep['events_from'] . '</td><td>' . (int)$dep['events_to'] . '</td><td>' . (int)$dep['options'] . '</td><td><b>' . (int)$dep['total'] . '</b></td></tr>';
        }
        $out[] = '</tbody></table>';
    }
    $out[] = '</section>';

    // Паспорт снимка.
    $out[] = '<section id="passport"><h2>Паспорт снимка</h2><dl class="meta">';
    $passport = [
        'Формат снимка' => (string)($snap['format'] ?? '—'),
        'Собрано' => elv_report_date($snap['collected_at'] ? (string)$snap['collected_at'] : null),
        'Корень сайта' => (string)($snap['docroot'] ?? '—'),
        'Ядро' => (string)($snap['bitrix_version'] ?? '—'),
        'PHP' => (string)($snap['php_version'] ?? '—'),
        'Файлов кода' => (string)(int)$snap['files'],
        'Размер кода' => number_format(((int)$snap['code_bytes']) / 1048576, 2, '.', ' ') . ' МБ',
        'DDL' => (string)($snap['db_schema'] ?? 'не снималась') . ', таблиц: ' . (int)$snap['db_tables'],
        'Настроечный слой' => $snap['runtime'] ? 'есть (data/runtime.json)' : 'нет',
        'Активный шаблон' => (string)($snap['active_template'] ?? '—'),
        'Формат отчёта' => (string)$report['format'],
    ];
    foreach ($passport as $key => $value) {
        $out[] = '<dt>' . $h($key) . '</dt><dd>' . $h($value) . '</dd>';
    }
    $out[] = '</dl><p class="formula">' . $h($report['notes'][2]) . ' ' . $h($report['notes'][3]) . '</p></section>';

    $out[] = '<footer><p>Отчёт собран из файлов снимка: manifest.json, data/runtime.json, db_schema.sql, code/.';
    $out[] = 'Ничего не исправлялось и не записывалось в базу сайта.</p>';
    $out[] = '<p>data/findings.json — те же проверки и находки для машинной обработки.</p></footer>';
    $out[] = '</div></body></html>';

    return implode("\n", $out) . "\n";
}

/**
 * Собирает отчёт по каталогу снимка.
 *
 * @param array<string,mixed>|null $manifest передаётся из make-snapshot.php, иначе читается manifest.json
 * @param array{html?:string|null,json?:string|null,no_html?:bool} $options
 * @return array<string,mixed> отчёт (как записан в findings.json)
 */
function elv_report_generate(string $dir, ?array $manifest = null, array $options = []): array
{
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    if ($manifest === null) {
        $manifest = elv_report_read_json($dir . '/manifest.json');
        if ($manifest === null) {
            throw new RuntimeException('Не найден manifest.json в ' . $dir);
        }
    }
    $runtime = elv_report_read_json($dir . '/data/runtime.json');
    $externalPath = $options['external'] ?? ($dir . '/data/external.json');
    $external = $externalPath !== null && is_string($externalPath) ? elv_report_read_json($externalPath) : null;
    $ddl = is_file($dir . '/db_schema.sql') ? (string)file_get_contents($dir . '/db_schema.sql') : null;

    $report = elv_report_build($manifest, $runtime, $ddl, $dir, $external);

    $jsonPath = $options['json'] ?? ($dir . '/data/findings.json');
    if ($jsonPath !== null) {
        $jsonDir = dirname($jsonPath);
        if (!is_dir($jsonDir) && !mkdir($jsonDir, 0775, true) && !is_dir($jsonDir)) {
            throw new RuntimeException('Не удалось создать каталог для findings.json: ' . $jsonDir);
        }
        $json = json_encode(
            $report,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new RuntimeException('Не удалось закодировать findings.json: ' . json_last_error_msg());
        }
        file_put_contents($jsonPath, $json . "\n");
    }

    if (empty($options['no_html'])) {
        $htmlPath = $options['html'] ?? ($dir . '/report.html');
        $htmlDir = dirname($htmlPath);
        if (!is_dir($htmlDir) && !mkdir($htmlDir, 0775, true) && !is_dir($htmlDir)) {
            throw new RuntimeException('Не удалось создать каталог для report.html: ' . $htmlDir);
        }
        file_put_contents($htmlPath, elv_report_render_html($report));
    }

    if (!empty($options['registry_csv']) || !empty($options['registry_md'])) {
        $statuses = is_array($options['statuses'] ?? null) ? $options['statuses'] : [];
        $registryRows = elv_report_registry_rows($report, $statuses);
        if (!empty($options['registry_csv'])) {
            $path = (string)$options['registry_csv'];
            $registryDir = dirname($path);
            if (!is_dir($registryDir) && !mkdir($registryDir, 0775, true) && !is_dir($registryDir)) {
                throw new RuntimeException('Не удалось создать каталог для registry.csv: ' . $registryDir);
            }
            file_put_contents($path, elv_report_registry_csv($registryRows));
        }
        if (!empty($options['registry_md'])) {
            $path = (string)$options['registry_md'];
            $registryDir = dirname($path);
            if (!is_dir($registryDir) && !mkdir($registryDir, 0775, true) && !is_dir($registryDir)) {
                throw new RuntimeException('Не удалось создать каталог для registry.md: ' . $registryDir);
            }
            file_put_contents($path, elv_report_registry_md($registryRows, $report));
        }
    }

    return $report;
}

function elv_report_main(array $argv): int
{
    $options = ['snapshot' => null, 'html' => null, 'json' => null, 'no_html' => false, 'quiet' => false, 'registry_csv' => null, 'registry_md' => null, 'statuses' => null, 'external' => null];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_report_usage();
            return 0;
        }
        if ($arg === '--quiet') {
            $options['quiet'] = true;
            continue;
        }
        if ($arg === '--no-html') {
            $options['no_html'] = true;
            continue;
        }
        if (str_starts_with($arg, '--snapshot=')) {
            $options['snapshot'] = substr($arg, strlen('--snapshot='));
            continue;
        }
        if (str_starts_with($arg, '--html=')) {
            $options['html'] = substr($arg, strlen('--html='));
            continue;
        }
        if (str_starts_with($arg, '--external=')) {
            $options['external'] = substr($arg, strlen('--external='));
            continue;
        }
        if (str_starts_with($arg, '--json=')) {
            $options['json'] = substr($arg, strlen('--json='));
            continue;
        }
        if (str_starts_with($arg, '--registry-csv=')) {
            $options['registry_csv'] = substr($arg, strlen('--registry-csv='));
            continue;
        }
        if (str_starts_with($arg, '--registry-md=')) {
            $options['registry_md'] = substr($arg, strlen('--registry-md='));
            continue;
        }
        if (str_starts_with($arg, '--statuses=')) {
            $options['statuses'] = substr($arg, strlen('--statuses='));
            continue;
        }
        elv_report_fail('Неизвестный аргумент: ' . $arg . ' (см. --help)', 2);
    }
    if ($options['snapshot'] === null) {
        elv_report_usage();
        ;return 2;
    }
    try {
        $options['statuses'] = elv_report_registry_parse_statuses($options['statuses']);
    } catch (Throwable $e) {
        elv_report_fail($e->getMessage(), 2);
        return 2;
    }
    $dir = realpath($options['snapshot']);
    if ($dir === false || !is_file($dir . '/manifest.json')) {
        elv_report_fail('Каталог снимка не найден или в нём нет manifest.json: ' . $options['snapshot'], 3);
    }

    try {
        $report = elv_report_generate($dir, null, $options);
    } catch (Throwable $e) {
        elv_report_fail($e->getMessage(), 4);
        return 4;
    }

    if (!$options['quiet']) {
        $sum = $report['summary'];
        $htmlPath = $options['html'] ?? ($dir . '/report.html');
        $jsonPath = $options['json'] ?? ($dir . '/data/findings.json');
        $htmlInfo = empty($options['no_html'])
            ? 'report.html (' . number_format((int)@filesize($htmlPath) / 1024, 1, '.', ' ') . ' КБ)'
            : 'HTML пропущен';
        fwrite(STDOUT, 'Отчёт: ' . $htmlInfo . '; findings.json; оценка ' . $sum['score'] . '/100'
            . ' (критично ' . $sum['critical'] . ', внимание ' . $sum['warning'] . ', к сведению ' . $sum['info']
            . '; проверок ' . $sum['checks'] . ', в норме ' . $sum['checks_ok'] . ")\n");
        fwrite(STDOUT, 'JSON: ' . $jsonPath . "\n");
        if (!empty($options['registry_csv'])) {
            fwrite(STDOUT, 'Реестр CSV: ' . $options['registry_csv'] . "\n");
        }
        if (!empty($options['registry_md'])) {
            fwrite(STDOUT, 'Реестр Markdown: ' . $options['registry_md'] . "\n");
        }
    }
    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    exit(elv_report_main($argv ?? []));
}
