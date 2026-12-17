<?php
/**
 * Настроечный слой живого сайта на 1С-Битрикс: что реально включено в БД.
 *
 * Дополняет export-meta.php (структура) и make-snapshot.php (код + DDL):
 *   - агенты (b_agent): что крутится по cron/хитам;
 *   - события (b_module_to_module): какие обработчики перехвачены;
 *   - шаблон сайта (b_site_template): что реально включено;
 *   - опции (b_option) по белому списку: безопасность и кеш;
 *   - безопасность: эффективные значения модуля security, политика групп
 *     (b_group), счётчики b_sec_*, чек-лист «включено/нет» как в панели
 *     «Безопасность» (security/admin/security_panel.php);
 *   - robots.txt и карта сайта: разобранные директивы, а не только файл;
 *   - .htaccess (корень, upload, bitrix): ключевые защитные директивы;
 *   - PHP-файлы в upload: счётчик и пути по живому дереву, без копирования;
 *   - bitrix/.settings.php: только структура (секции, флаги cookies,
 *     наличие кредов), значения паролей и ключей не выгружаются;
 *   - bitrix/php_interface/dbconn.php: три константы без выполнения файла
 *     (BX_CRONTAB_SUPPORT, DBDebug, BX_FILE_PERMISSIONS), пароли не выгружаются;
 *   - база данных: размеры таблиц (information_schema), зависшая очередь
 *     b_event и администраторы без входа — только SELECT, логины не выгружаются;
 *   - магазин: число заказов и дата последнего, неоплаченные и отменённые,
 *     платёжные системы и доставки (сколько включено), товары каталога и
 *     журнал обмена с 1С — только агрегаты и даты, без сумм и содержимого;
 *   - живое дерево вне снимка: служебные пути в корне (.git, .svn, .hg, .bzr,
 *     .env), подозрительные вызовы в local/ (eval, base64_decode, gzinflate) и
 *     размер init.php — только имена, счётчики и объём, без содержимого;
 *   - процесс сбора (SAPI и версия PHP) и дата сборки ядра (SM_VERSION_DATE).
 *
 * Пароли, ключи, лицензии, crypto-опции и admin password hash не выгружаются:
 * значения фильтруются белым списком имён и маскируются по шаблонам секретов.
 *
 * Запуск только из CLI. Часть make-snapshot.php (data/runtime.json) или
 * самостоятельный вызов:
 *   php export-runtime.php --docroot=/var/www/html [--out=/tmp/bitrix-runtime.json]
 */

// Файл — библиотека: запускается из CLI напрямую (проверка SCRIPT_FILENAME
// внизу) или вызывается из elv-audit.php внутри веб-процесса, когда proc_open
// недоступен. Ранний CLI-guard здесь нельзя: он убивал запасной путь.

require_once __DIR__ . '/export-meta.php';

const ELV_RUNTIME_FORMAT = 'elv-bitrix-runtime/2';

/**
 * Белый список опций: только то, что описывает поведение сайта.
 * Всё остальное из b_option не выгружается вовсе.
 *
 * @var array<string,array<int,string>>
 */
const ELV_RUNTIME_OPTION_KEYS = [
    'main' => [
        'vendor',
        'control_file_duplicates',
        'optimize_css_files',
        'optimize_js_files',
        'secure_logout',
        'secure_auth_forms',
        'use_secure_password_cookies',
        'update_use_https',
        'agents_use_crontab',
        'update_site',
        'captcha_registration',
        'captcha_restoring_password',
        'session_auth_only',
        'session_expand',
        'session_show_message',
        'store_password',
        'new_user_registration',
        'inactive_users_block_days',
        'error_reporting',
        'event_log_login_success',
        'event_log_login_fail',
        'event_log_logout',
        'event_log_register',
        'event_log_register_fail',
        'event_log_password_request',
        'event_log_password_change',
        'event_log_user_delete',
        'event_log_user_groups',
    ],
    'main_sec' => [
        'sec_actualize_vendor_notifications',
        'wwall_actualize_rules',
    ],
    'security' => [
        'filter_action',
        'filter_stop',
        'filter_duration',
        'filter_log',
        'ipcheck_allow_self_block',
        'otp_enabled',
        'otp_allow_remember',
        'otp_allow_recovery_codes',
        'otp_mandatory_using',
        'otp_default_algo',
        'antivirus_action',
        'antivirus_timeout',
        'session',
        'redirect_action',
        'redirect_log',
        'redirect_href_sign',
        'redirect_referer_check',
        'redirect_url',
        'security_event_db_active',
        'security_event_syslog_active',
        'security_event_file_active',
        'checker_region_kernel',
        'checker_region_root',
        'checker_region_personal_root',
        'checker_region_public',
        'checker_exts',
        'checker_time',
    ],
];

/**
 * Опции, от которых нужен только факт наличия, а не значение
 * (путь админки, ключи подписи, случайные идентификаторы).
 *
 * @var array<string,string>
 */
const ELV_RUNTIME_FLAG_KEYS = [
    'main.admin_lid' => 'admin_lid_set',
    'main.signer_default_key' => 'signer_default_key_set',
    'security.ipcheck_disable_file' => 'ipcheck_disable_file_set',
    'security.redirect_sid' => 'redirect_sid_set',
];

/**
 * Значения по умолчанию из default_option.php модуля security и вкладки
 * «Авторизация» модуля main. Нужны, чтобы отличить «галка снята» от
 * «опция ни разу не сохранялась»: в b_option таких строк просто нет.
 *
 * @return array<string,string>
 */
function elv_runtime_defaults(): array
{
    return [
        'main.captcha_registration' => 'N',
        'main.captcha_restoring_password' => 'N',
        'main.secure_logout' => 'N',
        'main.secure_auth_forms' => 'N',
        'main.use_secure_password_cookies' => 'N',
        'main.session_auth_only' => 'Y',
        'main.session_expand' => 'Y',
        'main.session_show_message' => 'Y',
        'main.store_password' => 'Y',
        'main.new_user_registration' => 'Y',
        'main.update_use_https' => 'N',
        'security.filter_action' => 'filter',
        'security.filter_stop' => 'N',
        'security.filter_duration' => '30',
        'security.filter_log' => 'Y',
        'security.ipcheck_allow_self_block' => 'N',
        'security.otp_enabled' => 'N',
        'security.otp_allow_remember' => 'N',
        'security.otp_allow_recovery_codes' => 'N',
        'security.otp_mandatory_using' => 'N',
        'security.otp_default_algo' => 'totp',
        'security.antivirus_action' => 'notify_only',
        'security.antivirus_timeout' => '10',
        'security.session' => 'N',
        'security.redirect_action' => 'show_message_and_stay',
        'security.redirect_log' => 'Y',
        'security.redirect_href_sign' => 'Y',
        'security.redirect_referer_check' => 'Y',
        'security.security_event_db_active' => 'Y',
        'security.security_event_syslog_active' => 'N',
        'security.security_event_file_active' => 'N',
        'security.checker_region_kernel' => 'Y',
        'security.checker_region_root' => 'Y',
        'security.checker_region_personal_root' => 'Y',
        'security.checker_region_public' => 'Y',
        'security.checker_exts' => 'php,js,htaccess',
        'security.checker_time' => '30',
    ];
}

/**
 * Чек-лист «галки», повторяющий панель «Безопасность» ядра.
 * `ok` — значения, которые считаются включённой защитой.
 *
 * @return array<int,array{key:string,module:string,option:string,label:string,ok:array<int,string>}>
 */
function elv_runtime_security_checks(): array
{
    return [
        ['key' => 'filter_action', 'module' => 'security', 'option' => 'filter_action', 'label' => 'Проактивный фильтр включён (filter/clear, не none)', 'ok' => ['filter', 'clear']],
        ['key' => 'filter_log', 'module' => 'security', 'option' => 'filter_log', 'label' => 'Фильтр пишет события в журнал', 'ok' => ['Y']],
        ['key' => 'otp_allow_recovery_codes', 'module' => 'security', 'option' => 'otp_allow_recovery_codes', 'label' => 'Резервные коды 2FA разрешены', 'ok' => ['Y']],
        ['key' => 'otp_enabled', 'module' => 'security', 'option' => 'otp_enabled', 'label' => 'Двухфакторная авторизация включена', 'ok' => ['Y']],
        ['key' => 'otp_mandatory_using', 'module' => 'security', 'option' => 'otp_mandatory_using', 'label' => '2FA обязательна для админов', 'ok' => ['Y']],
        ['key' => 'redirect_href_sign', 'module' => 'security', 'option' => 'redirect_href_sign', 'label' => 'Внешние ссылки подписаны', 'ok' => ['Y']],
        ['key' => 'redirect_referer_check', 'module' => 'security', 'option' => 'redirect_referer_check', 'label' => 'Проверка Referer при редиректе', 'ok' => ['Y']],
        ['key' => 'redirect_log', 'module' => 'security', 'option' => 'redirect_log', 'label' => 'Редиректы пишутся в журнал', 'ok' => ['Y']],
        ['key' => 'session_db', 'module' => 'security', 'option' => 'session', 'label' => 'Сессии хранятся в БД', 'ok' => ['Y']],
        ['key' => 'security_event_db_active', 'module' => 'security', 'option' => 'security_event_db_active', 'label' => 'События безопасности пишутся в БД', 'ok' => ['Y']],
        ['key' => 'checker_region_kernel', 'module' => 'security', 'option' => 'checker_region_kernel', 'label' => 'Проверка целостности ядра', 'ok' => ['Y']],
        ['key' => 'checker_region_public', 'module' => 'security', 'option' => 'checker_region_public', 'label' => 'Проверка целостности публичной части', 'ok' => ['Y']],
        ['key' => 'captcha_registration', 'module' => 'main', 'option' => 'captcha_registration', 'label' => 'CAPTCHA при регистрации', 'ok' => ['Y']],
        ['key' => 'captcha_restoring_password', 'module' => 'main', 'option' => 'captcha_restoring_password', 'label' => 'CAPTCHA при восстановлении пароля', 'ok' => ['Y']],
        ['key' => 'secure_logout', 'module' => 'main', 'option' => 'secure_logout', 'label' => 'Разлогин при смене IP/браузера', 'ok' => ['Y']],
        ['key' => 'secure_auth_forms', 'module' => 'main', 'option' => 'secure_auth_forms', 'label' => 'Формы входа защищены (secure_auth_forms)', 'ok' => ['Y']],
        ['key' => 'use_secure_password_cookies', 'module' => 'main', 'option' => 'use_secure_password_cookies', 'label' => 'Защищённые cookie паролей', 'ok' => ['Y']],
        ['key' => 'session_auth_only', 'module' => 'main', 'option' => 'session_auth_only', 'label' => 'Сессия только для авторизованных', 'ok' => ['Y']],
        ['key' => 'update_use_https', 'module' => 'main', 'option' => 'update_use_https', 'label' => 'HTTPS для обновлений и авторизации', 'ok' => ['Y']],
        ['key' => 'event_log_login', 'module' => 'main', 'option' => 'event_log_login', 'label' => 'Журнал: успешный и неуспешный вход', 'ok' => ['Y']],
    ];
}

/**
 * Значение опции: сохранённое в БД, иначе значение по умолчанию модуля.
 *
 * @param array<string,string> $found
 */
function elv_runtime_option_value(array $found, string $module, string $name, string $default = ''): string
{
    $key = $module . '.' . $name;
    if (array_key_exists($key, $found) && $found[$key] !== '') {
        return $found[$key];
    }

    return $default;
}

/**
 * Значение опции выглядит как секрет.
 */
function elv_runtime_value_is_secret(string $name, string $value): bool
{
    if (preg_match('/pass|secret|key|token|salt|license|sign|crypto|uniq|partner|crypt/i', $name)) {
        return true;
    }
    $patterns = [
        '/AKIA[0-9A-Z]{16}/',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/',
        '/\bxox[baprs]-[A-Za-z0-9-]{10,}/',
        '/\bsk_live_[A-Za-z0-9]{16,}/',
        '/\bsk-[A-Za-z0-9_-]{20,}/',
        '/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----/',
        '/\b[A-Za-z0-9._%+-]+:[^@\s]{6,}@[A-Za-z0-9.-]+/', // URL с паролем
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $value)) {
            return true;
        }
    }

    return false;
}

/**
 * Значение для выгрузки: секрет -> ***, длинное -> обрезка.
 */
function elv_runtime_safe_value(string $name, ?string $value, int $limit = 200): ?string
{
    if ($value === null) {
        return null;
    }
    if (elv_runtime_value_is_secret($name, $value)) {
        return '***';
    }
    if (strlen($value) > $limit) {
        return substr($value, 0, $limit) . '…';
    }

    return $value;
}

/**
 * Значение опции из белого списка: имя уже проверено, поэтому маска
 * срабатывает только на шаблоны секретов в самом значении.
 */
function elv_runtime_option_safe(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (elv_runtime_value_is_secret('', $value)) {
        return '***';
    }
    if (strlen($value) > 200) {
        return substr($value, 0, 200) . '…';
    }

    return $value;
}

/**
 * Счётчик строк таблицы; null — таблицы нет (модуль не установлен).
 */
function elv_runtime_count(\CDatabase $DB, string $table, string $where = ''): ?int
{
    try {
        $sql = 'SELECT COUNT(*) AS CNT FROM ' . $table . ($where === '' ? '' : ' WHERE ' . $where);
        $rs = $DB->Query($sql);
        if ($rs && ($row = $rs->Fetch())) {
            return (int)$row['CNT'];
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

/**
 * Есть ли колонка у таблицы. Схема разных версий sale/catalog отличается,
 * поэтому перед запросом проверяется фактический состав таблицы, а не
 * предполагается по имени.
 */
function elv_runtime_column_exists(\CDatabase $DB, string $table, string $column): bool
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return false;
    }
    try {
        $rs = $DB->Query("SHOW COLUMNS FROM " . $table . " LIKE '" . $column . "'");
        if ($rs && $rs->Fetch()) {
            return true;
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

/**
 * Политика безопасности группы: только требования, без пользователей.
 *
 * @return array<string,mixed>|null
 */
function elv_runtime_group_policy(\CDatabase $DB, int $groupId): ?array
{
    $allowed = [
        'SESSION_TIMEOUT', 'SESSION_IP_MASK', 'MAX_STORE_NUM', 'STORE_IP_MASK',
        'STORE_TIMEOUT', 'CHECKWORD_TIMEOUT', 'PASSWORD_LENGTH', 'PASSWORD_UPPERCASE',
        'PASSWORD_LOWERCASE', 'PASSWORD_DIGITS', 'PASSWORD_PUNCTUATION',
        'LOGIN_ATTEMPTS', 'LOGIN_TIMEOUT',
    ];
    try {
        $rs = $DB->Query('SELECT SECURITY_POLICY FROM b_group WHERE ID = ' . $groupId);
        if (!$rs || !($row = $rs->Fetch())) {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    $raw = (string)($row['SECURITY_POLICY'] ?? '');
    if ($raw === '') {
        return null;
    }
    $policy = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($policy)) {
        return null;
    }
    $out = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $policy)) {
            $out[$key] = is_scalar($policy[$key]) ? $policy[$key] : null;
        }
    }

    return $out === [] ? null : $out;
}

/**
 * robots.txt: разобранные директивы, а не только сам файл.
 *
 * @return array<string,mixed>
 */
function elv_runtime_parse_robots(string $docroot): array
{
    $out = [
        'present' => false,
        'bytes' => 0,
        'sha256' => null,
        'lines' => 0,
        'comments' => 0,
        'user_agents' => [],
        'allow' => [],
        'disallow' => [],
        'sitemap' => [],
        'host' => [],
        'clean_param' => 0,
        'groups' => [],
        'primary_user_agents' => [],
        'blocks_all' => false,
        'blocks_all_bots' => 0,
        'closes_admin' => false,
        'closes_service' => false,
        'closes_dynamic' => false,
    ];
    $path = $docroot . '/robots.txt';
    if (!is_file($path)) {
        return $out;
    }
    $text = (string)file_get_contents($path);
    $out['present'] = true;
    $out['bytes'] = strlen($text);
    $out['sha256'] = hash('sha256', $text);

    // Разбор по группам User-agent. Раньше все Disallow сваливались в один
    // список: «Disallow: /» для BadBot давал ложное «сайт закрыт целиком».
    $groups = [];
    $current = null;
    $addGroup = static function () use (&$groups, &$current): void {
        if ($current === null) {
            return;
        }
        $current['allow'] = array_values(array_unique($current['allow']));
        $current['disallow'] = array_values(array_unique($current['disallow']));
        if ($current['user_agents'] === []) {
            $current['user_agents'] = ['*'];
        }
        $groups[] = $current;
        $current = null;
    };

    foreach (preg_split('/\R/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            $addGroup();
            continue;
        }
        $out['lines']++;
        if (str_starts_with($line, '#')) {
            $out['comments']++;
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $directive = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        if ($value === '') {
            continue;
        }
        switch ($directive) {
            case 'user-agent':
                $out['user_agents'][] = $value;
                if ($current === null) {
                    $current = ['user_agents' => [], 'allow' => [], 'disallow' => []];
                } elseif ($current['disallow'] !== [] || $current['allow'] !== []) {
                    // Правило после правил закрывает прошлую группу.
                    $addGroup();
                    $current = ['user_agents' => [], 'allow' => [], 'disallow' => []];
                }
                $current['user_agents'][] = $value;
                break;
            case 'allow':
            case 'disallow':
                if ($current === null) {
                    $current = ['user_agents' => ['*'], 'allow' => [], 'disallow' => []];
                }
                $current[$directive][] = $value;
                break;
            case 'sitemap':
                $out['sitemap'][] = $value;
                break;
            case 'host':
                $out['host'][] = $value;
                break;
            case 'clean-param':
                $out['clean_param']++;
                break;
        }
    }
    $addGroup();

    // robots.txt без User-agent: правила относятся ко всем — в списке
    // агентов должен быть «*», иначе отчёт покажет пустое поле.
    foreach ($groups as $group) {
        foreach ($group['user_agents'] as $agent) {
            $out['user_agents'][] = $agent;
        }
    }
    $out['user_agents'] = array_values(array_unique($out['user_agents']));
    $out['sitemap'] = array_values(array_unique($out['sitemap']));
    $out['host'] = array_values(array_unique($out['host']));
    $primaryNames = ['*', 'yandex', 'yandexbot', 'googlebot', 'google'];
    $primaryRules = ['disallow' => [], 'allow' => []];
    foreach ($groups as $group) {
        $isPrimary = false;
        foreach ($group['user_agents'] as $agent) {
            if (in_array(strtolower(trim($agent)), $primaryNames, true)) {
                $isPrimary = true;
                break;
            }
        }
        $closed = in_array('/', $group['disallow'], true) && !in_array('/', $group['allow'], true);
        if ($closed) {
            if ($isPrimary) {
                $out['blocks_all'] = true;
            } else {
                $out['blocks_all_bots']++;
            }
        }
        if ($isPrimary) {
            $out['primary_user_agents'] = array_merge($out['primary_user_agents'], $group['user_agents']);
            foreach (['disallow', 'allow'] as $kind) {
                foreach ($group[$kind] as $rule) {
                    $primaryRules[$kind][] = $rule;
                    if ($kind !== 'disallow') {
                        continue;
                    }
                    if (str_starts_with($rule, '/bitrix')) {
                        $out['closes_admin'] = true;
                    }
                    if (str_starts_with($rule, '/search') || str_starts_with($rule, '/auth')) {
                        $out['closes_service'] = true;
                    }
                    if (str_contains($rule, '?')) {
                        $out['closes_dynamic'] = true;
                    }
                }
            }
        }
        // Компактная копия для отчёта и ИИ: без содержимого, только правила.
        $out['groups'][] = [
            'user_agents' => array_slice(array_values(array_unique($group['user_agents'])), 0, 10),
            'allow' => array_slice($group['allow'], 0, 40),
            'disallow' => array_slice($group['disallow'], 0, 40),
            'blocks_all' => $closed,
        ];
    }
    $out['primary_user_agents'] = array_values(array_unique($out['primary_user_agents']));
    $out['allow'] = array_slice(array_values(array_unique(array_merge(...array_column($groups, 'allow') ?: [[]]))), 0, 100);
    $out['disallow'] = array_slice(array_values(array_unique(array_merge(...array_column($groups, 'disallow') ?: [[]]))), 0, 100);
    $out['groups'] = array_slice($out['groups'], 0, 40);

    return $out;
}

/**
 * Файлы карты сайта в корне и настройки генератора в модуле seo.
 *
 * @return array<string,mixed>
 */
function elv_runtime_sitemap(string $docroot, \CDatabase $DB): array
{
    $files = [];
    foreach (glob($docroot . '/sitemap*.xml') ?: [] as $file) {
        if (!is_file($file)) {
            continue;
        }
        $files[] = [
            'name' => basename($file),
            'bytes' => (int)filesize($file),
            'sha256' => hash_file('sha256', $file),
        ];
    }
    sort($files);

    return [
        'files' => $files,
        'files_total' => count($files),
        'seo' => [
            'sitemap' => elv_runtime_count($DB, 'b_seo_sitemap'),
            'sitemap_entity' => elv_runtime_count($DB, 'b_seo_sitemap_entity'),
            'sitemap_iblock' => elv_runtime_count($DB, 'b_seo_sitemap_iblock'),
            'search_engine' => elv_runtime_count($DB, 'b_seo_search_engine'),
        ],
        'notes' => [
            'карта может быть статическим файлом в корне или генерироваться модулем seo (b_seo_sitemap)',
            'файлы sitemap*.xml в снимок кода попадают только по одному — корневой sitemap.xml',
        ],
    ];
}

/**
 * .htaccess: какие защитные директивы реально стоят.
 *
 * @return array<string,mixed>
 */
function elv_runtime_htaccess(string $docroot, string $rel, int $maxContent = 8192): array
{
    $path = $docroot . '/' . ltrim($rel, '/');
    $out = [
        'file' => $rel,
        'present' => false,
        'bytes' => 0,
        'sha256' => null,
        'php_disabled' => false,
        'deny_all' => false,
        'no_indexes' => false,
        'limit_request_body' => false,
        'https_redirect' => false,
        'rewrite_rules' => 0,
        'headers' => [],
        'content' => null,
    ];
    if (!is_file($path)) {
        return $out;
    }
    $text = (string)file_get_contents($path);
    $out['present'] = true;
    $out['bytes'] = strlen($text);
    $out['sha256'] = hash('sha256', $text);
    $lower = strtolower($text);
    $out['php_disabled'] = (bool)preg_match('/php_flag\s+engine\s+off|php_value\s+engine\s+off|SetHandler\s+none/i', $text);
    $out['deny_all'] = (bool)preg_match('/deny\s+from\s+all|Require\s+all\s+denied|Require\s+not\s+all\s+granted/i', $text);
    $out['no_indexes'] = (bool)preg_match('/Options\s+[^#\r\n]*-Indexes/i', $text);
    $out['limit_request_body'] = (bool)preg_match('/LimitRequestBody/i', $text);
    $out['https_redirect'] = str_contains($lower, 'https://') && (str_contains($lower, 'rewriterule') || str_contains($lower, 'redirect'));
    $out['rewrite_rules'] = preg_match_all('/^\s*RewriteRule/mi', $text);
    if (preg_match_all('/^\s*Header\s+(set|always|append|add)\s+([A-Za-z0-9-]+)/mi', $text, $m)) {
        $out['headers'] = array_slice(array_values(array_unique($m[2])), 0, 20);
    }
    if ($out['bytes'] <= $maxContent) {
        $out['content'] = $text;
    }

    return $out;
}

/**
 * PHP-файлы в upload/: каталог не входит в снимок, но загруженный код там —
 * типовой след взлома. Считаем по живому дереву, в архив ничего не копируется:
 * только относительные пути (не больше $maxList).
 *
 * @return array{present:bool,scanned:int,count:int,php:list<string>,truncated:bool,error?:string}
 */
function elv_runtime_upload_php(string $docroot, int $maxFiles = 20000, int $maxList = 20): array
{
    $out = ['present' => is_dir($docroot . '/upload'), 'scanned' => 0, 'count' => 0, 'php' => [], 'truncated' => false];
    if (!$out['present']) {
        return $out;
    }
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($docroot . '/upload', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $out['scanned']++;
            if ($out['scanned'] > $maxFiles) {
                $out['truncated'] = true;
                break;
            }
            if (strtolower($file->getExtension()) !== 'php') {
                continue;
            }
            $out['count']++;
            if (count($out['php']) < $maxList) {
                $rel = str_replace('\\', '/', (string)substr($file->getPathname(), strlen($docroot) + 1));
                $out['php'][] = elv_runtime_safe_value('upload.php', $rel, 200) ?? $rel;
            } else {
                $out['truncated'] = true;
            }
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * bitrix/php_interface/dbconn.php: три константы без выполнения файла.
 *
 * Файл не входит в снимок (в нём бывают логин и пароль БД), поэтому читаем его
 * как текст и берём только белый список констант. Регулярка не исполняет PHP:
 * строка с `define('DBDebug', getenv(...))` даёт `value: null`, а не запуск.
 *
 * @return array{present:bool,file:string,constants:array<int,array{name:string,literal:string,value:mixed}>}
 */
function elv_runtime_dbconn(string $docroot): array
{
    $file = 'bitrix/php_interface/dbconn.php';
    $out = ['present' => false, 'file' => $file, 'constants' => []];
    $path = $docroot . '/' . $file;
    if (!is_file($path) || !is_readable($path)) {
        return $out;
    }
    $out['present'] = true;
    $text = (string)file_get_contents($path);
    if ($text === '') {
        return $out;
    }

    $allowed = ['BX_CRONTAB_SUPPORT', 'DBDebug', 'BX_FILE_PERMISSIONS'];
    foreach ($allowed as $name) {
        $pattern = '/define\s*\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*(.+?)\s*\)\s*;/is';
        if (preg_match($pattern, $text, $m) !== 1) {
            continue;
        }
        $literal = trim($m[1]);
        $value = null;
        if (preg_match('/^(true|false)$/i', $literal) === 1) {
            $value = strtolower($literal) === 'true';
        } elseif (preg_match('/^0[xX][0-9a-fA-F]+$|^0[0-7]*$|^-?\d+$/', $literal) === 1) {
            $value = (int)intval($literal, 0);
        } elseif (preg_match('/^([\'"])(.*)\1$/s', $literal, $quoted) === 1) {
            $value = elv_runtime_safe_value('dbconn.' . $name, $quoted[2], 100) ?? '';
            $literal = "'" . $value . "'";
        } else {
            // Выражение, константа или переменная: значение не вычисляем.
            $literal = 'expression';
        }
        $out['constants'][] = ['name' => $name, 'literal' => $literal, 'value' => $value];
    }

    return $out;
}

/**
 * Действующий режим агентов (cron или хиты).
 *
 * Если опции `main.agents_use_crontab` нет в b_option, но БД прочитана
 * (`known_absent`), действует дефолт ядра `N`
 * (`COption::GetOptionString('main', 'agents_use_crontab', 'N')`).
 * null остаётся только у старого снимка, где раздел options не собирался.
 *
 * @param list<string> $knownAbsent
 */
function elv_runtime_effective_crontab(?string $value, array $knownAbsent): ?string
{
    if ($value !== null && $value !== '') {
        return $value;
    }

    return in_array('main.agents_use_crontab', $knownAbsent, true) ? 'N' : null;
}

/**
 * Версия PHP того процесса, который собирает снимок.
 *
 * Версия веб-процесса известна только тогда, когда снимок собирается
 * веб-страницей (`elv-audit.php`): тогда SAPI не `cli`. В CLI-прогоне раздел
 * честно помечает `is_web: false`, и отчёт не выдаёт версию CLI за веб-версию.
 *
 * @return array{sapi:string,version:string,version_id:int,is_web:bool}
 */
function elv_runtime_php_process(): array
{
    $sapi = (string)PHP_SAPI;
    $isWeb = !in_array($sapi, ['cli', 'phpdbg'], true);
    $out = [
        'sapi' => $sapi,
        'version' => PHP_VERSION,
        'version_id' => PHP_VERSION_ID,
        'is_web' => $isWeb,
    ];
    if (!$isWeb) {
        // Веб-настройки из CLI недостоверны: php.ini, OPcache и сессии у
        // веб-процесса могут быть другими. Отчёт честно покажет no_data.
        return $out;
    }
    $toBool = static function (string $name): bool {
        return filter_var((string)ini_get($name), FILTER_VALIDATE_BOOLEAN);
    };
    $opcacheLoaded = function_exists('opcache_get_status') || extension_loaded('Zend OPcache');
    $opcache = [
        'available' => $opcacheLoaded,
        'enabled' => $toBool('opcache.enable'),
        'memory_used_bytes' => null,
        'memory_free_bytes' => null,
        'wasted_percentage' => null,
        'hit_rate' => null,
    ];
    if (function_exists('opcache_get_status')) {
        $status = @opcache_get_status(false);
        if (is_array($status)) {
            if (!empty($status['opcache_enabled'])) {
                $opcache['enabled'] = true;
            }
            $memory = is_array($status['memory_usage'] ?? null) ? $status['memory_usage'] : [];
            if (isset($memory['used_memory'])) {
                $opcache['memory_used_bytes'] = (int)$memory['used_memory'];
            }
            if (isset($memory['free_memory'])) {
                $opcache['memory_free_bytes'] = (int)$memory['free_memory'];
            }
            if (isset($memory['current_wasted_percentage'])) {
                $opcache['wasted_percentage'] = round((float)$memory['current_wasted_percentage'], 1);
            }
            $stats = is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];
            if (isset($stats['hit_rate'])) {
                $opcache['hit_rate'] = round((float)$stats['hit_rate'], 1);
            }
        }
    }
    $out['opcache'] = $opcache;
    $out['display_errors'] = (string)ini_get('display_errors');
    $out['limits'] = [
        'memory_limit' => (string)ini_get('memory_limit'),
        'max_execution_time' => (string)ini_get('max_execution_time'),
        'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
        'post_max_size' => (string)ini_get('post_max_size'),
        'max_input_vars' => (string)ini_get('max_input_vars'),
    ];
    $out['session'] = [
        'save_path' => (string)ini_get('session.save_path'),
        'cookie_httponly' => $toBool('session.cookie_httponly'),
        'cookie_secure' => $toBool('session.cookie_secure'),
        'use_only_cookies' => $toBool('session.use_only_cookies'),
        'use_strict_mode' => $toBool('session.use_strict_mode'),
    ];

    return $out;
}

/**
 * SHA-256 ключевых файлов ядра: по ним видно подмену/изменение ядра и
 * можно сравнить два снимка или с эталоном того же релиза.
 *
 * @return array{files:array<string,string>,collected:int,missing:list<string>}
 */
function elv_runtime_core_hashes(string $docroot): array
{
    $relative = [
        'bitrix/modules/main/classes/general/version.php',
        'bitrix/modules/main/include.php',
        'bitrix/modules/main/classes/general/main.php',
        'bitrix/modules/main/tools.php',
        'bitrix/modules/main/classes/general/module.php',
        'bitrix/php_interface/dbconn.php',
    ];
    $files = [];
    $missing = [];
    foreach ($relative as $rel) {
        $path = $docroot . '/' . $rel;
        if (is_file($path) && is_readable($path)) {
            $hash = @hash_file('sha256', $path);
            if (is_string($hash) && $hash !== '') {
                $files[$rel] = $hash;
                continue;
            }
        }
        $missing[] = $rel;
    }

    return ['files' => $files, 'collected' => count($files), 'missing' => $missing];
}

/**
 * Версия и дата сборки ядра.
 *
 * `SM_VERSION_DATE` определяется при загрузке ядра; если константы нет (ядро
 * не инициализировано), дата читается из `version.php` как текст. Возраст —
 * сколько дней прошло с даты сборки: по нему видно, как давно ядро обновляли.
 *
 * @return array{version:?string,date:?string,age_days:?int,source:?string}
 */
function elv_runtime_core(string $docroot): array
{
    $out = [
        'version' => defined('SM_VERSION') ? (string)SM_VERSION : null,
        'date' => null,
        'age_days' => null,
        'source' => null,
    ];
    if (defined('SM_VERSION_DATE')) {
        $out['date'] = (string)SM_VERSION_DATE;
        $out['source'] = 'SM_VERSION_DATE';
    } else {
        $file = $docroot . '/bitrix/modules/main/classes/general/version.php';
        if (is_file($file) && is_readable($file)) {
            $text = (string)file_get_contents($file);
            if (preg_match('/define\s*\(\s*[\'"]SM_VERSION_DATE[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $text, $m) === 1) {
                $out['date'] = trim($m[1]);
                $out['source'] = 'version.php';
            }
        }
    }
    if ($out['date'] !== null) {
        $ts = strtotime($out['date']);
        if ($ts !== false) {
            $out['date'] = gmdate('Y-m-d', $ts);
            $out['age_days'] = max(0, (int)floor((time() - $ts) / 86400));
        } else {
            $out['date'] = null;
        }
    }

    return $out;
}

/**
 * Служебные пути в корне, которых не должно быть в веб-доступном каталоге:
 * каталоги контроля версий и файл `.env`. Снимок их не копирует, поэтому
 * проверяем живое дерево. Содержимое не читается: только тип, число файлов и
 * объём; у `.git` обход ограничен, чтобы не тормозить на больших историях.
 *
 * @return array{checked:list<string>,found:list<array{name:string,type:string,files:int,bytes:int,truncated:bool}>,closed_by_htaccess:bool,htaccess_bytes:int}
 */
function elv_runtime_exposed_paths(string $docroot, int $maxFiles = 5000): array
{
    $names = ['.git', '.svn', '.hg', '.bzr', '.env'];
    $out = ['checked' => $names, 'found' => [], 'closed_by_htaccess' => false, 'htaccess_bytes' => 0];
    foreach ($names as $name) {
        $path = $docroot . '/' . $name;
        if (!file_exists($path)) {
            continue;
        }
        $entry = ['name' => $name, 'type' => is_dir($path) ? 'dir' : 'file', 'files' => 0, 'bytes' => 0, 'truncated' => false];
        if (!is_dir($path)) {
            $entry['files'] = 1;
            $entry['bytes'] = (int)@filesize($path);
            $out['found'][] = $entry;
            continue;
        }
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                $entry['files']++;
                if ($file->isFile()) {
                    $entry['bytes'] += (int)$file->getSize();
                }
                if ($entry['files'] >= $maxFiles) {
                    $entry['truncated'] = true;
                    break;
                }
            }
        } catch (Throwable $e) {
            $entry['truncated'] = true;
        }
        $out['found'][] = $entry;
    }

    $htaccess = $docroot . '/.htaccess';
    if (is_file($htaccess) && is_readable($htaccess)) {
        $text = (string)file_get_contents($htaccess);
        $out['htaccess_bytes'] = strlen($text);
        // Правило закрывает служебный каталог, если упоминает его имя:
        // RewriteRule ^\.git, RedirectMatch 404 /\.git, <Files .env>.
        $out['closed_by_htaccess'] = (bool)preg_match('/\.(git|svn|hg|bzr|env)(?:[\/\s"\'$*]|$)/i', $text);
    }

    return $out;
}

/**
 * Подозрительные вызовы в пользовательском коде `local/`: eval, base64_decode,
 * gzinflate — типовые обёртки вредоносных вставок и «защиты» лицензий.
 *
 * Снимок копирует `local/` в архив, но проверки по содержимому нужны по
 * живому дереву: каталоги кеша и временных файлов в снимок не попадают.
 * Файлы больше $maxBytes не читаются (только отмечаются в skipped), всего
 * просматривается не больше $maxFiles файлов.
 *
 * @return array{present:bool,scanned:int,files_with_hits:int,matches:list<array{path:string,tokens:array<string,int>}>,skipped_large:int,truncated:bool,error?:string}
 */
function elv_runtime_code_scan(string $docroot, int $maxFiles = 5000, int $maxBytes = 524288, int $maxHits = 30): array
{
    $root = $docroot . '/local';
    $out = [
        'present' => is_dir($root),
        'scanned' => 0,
        'files_with_hits' => 0,
        'matches' => [],
        'skipped_large' => 0,
        'truncated' => false,
    ];
    if (!$out['present']) {
        return $out;
    }
    $skipDirs = ['local/cache', 'local/tmp'];
    $extensions = ['php', 'phtml', 'inc', 'php5', 'php7', 'php8'];
    $tokens = ['eval', 'base64_decode', 'gzinflate'];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', (string)substr($file->getPathname(), strlen($docroot) + 1));
            $skip = false;
            foreach ($skipDirs as $dir) {
                if (str_starts_with($rel, $dir . '/')) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            if (!in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }
            $out['scanned']++;
            if ($out['scanned'] > $maxFiles) {
                $out['truncated'] = true;
                break;
            }
            if ((int)$file->getSize() > $maxBytes) {
                $out['skipped_large']++;
                continue;
            }
            $text = @file_get_contents($file->getPathname());
            if (!is_string($text) || $text === '') {
                continue;
            }
            $hits = [];
            foreach ($tokens as $token) {
                $count = preg_match_all('/\b' . preg_quote($token, '/') . '\s*\(/i', $text);
                if ($count > 0) {
                    $hits[$token] = (int)$count;
                }
            }
            if ($hits === []) {
                continue;
            }
            $out['files_with_hits']++;
            if (count($out['matches']) < $maxHits) {
                $out['matches'][] = [
                    'path' => elv_runtime_safe_value('local.code', $rel, 200) ?? $rel,
                    'tokens' => $hits,
                ];
            } else {
                $out['truncated'] = true;
            }
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Файлы `init.php`: точка входа в пользовательский код ядра. Большой файл —
 * не приговор, но типовой признак свалки автозагрузок и вставок.
 *
 * @return list<array{file:string,present:bool,bytes:int,lines:int,includes:int,sha256:?string}>
 */
function elv_runtime_init_files(string $docroot): array
{
    $files = ['local/php_interface/init.php', 'bitrix/php_interface/init.php'];
    $out = [];
    foreach ($files as $rel) {
        $path = $docroot . '/' . $rel;
        $entry = ['file' => $rel, 'present' => false, 'bytes' => 0, 'lines' => 0, 'includes' => 0, 'sha256' => null];
        if (is_file($path) && is_readable($path)) {
            $text = (string)file_get_contents($path);
            $entry['present'] = true;
            $entry['bytes'] = strlen($text);
            $entry['lines'] = $text === ''
                ? 0
                : substr_count($text, "\n") + (str_ends_with($text, "\n") ? 0 : 1);
            $entry['includes'] = preg_match_all('/\b(?:require|include)(?:_once)?\b/i', $text);
            $entry['sha256'] = hash('sha256', $text);
        }
        $out[] = $entry;
    }

    return $out;
}

/**
 * Размеры таблиц из information_schema: только SELECT.
 *
 * TABLE_ROWS у InnoDB — оценка, поэтому в отчёте она подписана как «≈».
 * Список крупнейших ограничен десятью таблицами.
 *
 * @return array{available:bool,database:?string,tables:int,rows_approx:int,data_bytes:int,index_bytes:int,total_bytes:int,top:list<array{name:string,engine:string,rows:int,data_bytes:int,index_bytes:int,total_bytes:int}>,error?:string}
 */
function elv_runtime_db_size(\CDatabase $DB): array
{
    $out = [
        'available' => false,
        'database' => null,
        'tables' => 0,
        'rows_approx' => 0,
        'data_bytes' => 0,
        'index_bytes' => 0,
        'total_bytes' => 0,
        'top' => [],
    ];
    try {
        $rs = $DB->Query('SELECT DATABASE() AS DBNAME');
        if ($rs && ($row = $rs->Fetch())) {
            $out['database'] = ($row['DBNAME'] ?? null) === null ? null : (string)$row['DBNAME'];
        }
        $rs = $DB->Query(
            'SELECT COUNT(*) AS CNT, COALESCE(SUM(TABLE_ROWS), 0) AS ROWS_APPROX, '
            . 'COALESCE(SUM(DATA_LENGTH), 0) AS DATA_BYTES, COALESCE(SUM(INDEX_LENGTH), 0) AS INDEX_BYTES '
            . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        );
        if ($rs && ($row = $rs->Fetch())) {
            $out['tables'] = (int)($row['CNT'] ?? 0);
            $out['rows_approx'] = (int)($row['ROWS_APPROX'] ?? 0);
            $out['data_bytes'] = (int)($row['DATA_BYTES'] ?? 0);
            $out['index_bytes'] = (int)($row['INDEX_BYTES'] ?? 0);
        }
        $out['total_bytes'] = $out['data_bytes'] + $out['index_bytes'];
        $rs = $DB->Query(
            'SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH '
            . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
            . 'ORDER BY (COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) DESC, TABLE_NAME ASC LIMIT 10'
        );
        while ($rs && ($row = $rs->Fetch())) {
            $data = (int)($row['DATA_LENGTH'] ?? 0);
            $index = (int)($row['INDEX_LENGTH'] ?? 0);
            $out['top'][] = [
                'name' => substr((string)$row['TABLE_NAME'], 0, 64),
                'engine' => substr((string)($row['ENGINE'] ?? ''), 0, 20),
                'rows' => (int)($row['TABLE_ROWS'] ?? 0),
                'data_bytes' => $data,
                'index_bytes' => $index,
                'total_bytes' => $data + $index,
            ];
        }
        $out['available'] = true;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Очередь b_event: сколько писем ждёт и сколько висит дольше суток.
 *
 * Очередь чистится агентом и хитами; «зависло» — это события, которые так и
 * не обработались (SUCCESS_EXEC = 'N') и лежат дольше $olderThanHours.
 *
 * @return array{present:bool,total:int,pending:int,stuck:int,older_than_hours:int,oldest_pending:?string,error?:string}
 */
function elv_runtime_event_queue(\CDatabase $DB, int $olderThanHours = 24): array
{
    $out = [
        'present' => false,
        'total' => 0,
        'pending' => 0,
        'stuck' => 0,
        'older_than_hours' => $olderThanHours,
        'oldest_pending' => null,
    ];
    if (elv_runtime_count($DB, 'b_event') === null) {
        return $out;
    }
    $out['present'] = true;
    try {
        $rs = $DB->Query(
            'SELECT COUNT(*) AS TOTAL, '
            . "COALESCE(SUM(CASE WHEN SUCCESS_EXEC = 'N' THEN 1 ELSE 0 END), 0) AS PENDING "
            . 'FROM b_event'
        );
        if ($rs && ($row = $rs->Fetch())) {
            $out['total'] = (int)($row['TOTAL'] ?? 0);
            $out['pending'] = (int)($row['PENDING'] ?? 0);
        }
        $rs = $DB->Query(
            "SELECT COUNT(*) AS CNT, MIN(DATE_EXEC) AS OLDEST FROM b_event "
            . "WHERE SUCCESS_EXEC = 'N' AND DATE_EXEC IS NOT NULL "
            . 'AND DATE_EXEC < DATE_SUB(NOW(), INTERVAL ' . max(1, $olderThanHours) . ' HOUR)'
        );
        if ($rs && ($row = $rs->Fetch())) {
            $out['stuck'] = (int)($row['CNT'] ?? 0);
            $out['oldest_pending'] = ($row['OLDEST'] ?? null) === null ? null : (string)$row['OLDEST'];
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Переменные MySQL, важные для производительности (только SHOW VARIABLES):
 * буферы InnoDB/MyISAM, slow log, лимиты соединений. Значения не содержат
 * секретов и логинов.
 *
 * @return array{available:bool,variables:array<string,string>,innodb_buffer_pool_bytes:?int,key_buffer_bytes:?int,slow_query_log:?bool,long_query_time:?float,max_connections:?int,sql_mode:string,error:?string}
 */
function elv_runtime_db_variables(\CDatabase $DB): array
{
    $wanted = [
        'version' => true,
        'innodb_buffer_pool_size' => true,
        'key_buffer_size' => true,
        'max_connections' => true,
        'slow_query_log' => true,
        'long_query_time' => true,
        'tmp_table_size' => true,
        'max_heap_table_size' => true,
        'sort_buffer_size' => true,
        'join_buffer_size' => true,
        'max_allowed_packet' => true,
        'sql_mode' => true,
        'character_set_server' => true,
        'collation_server' => true,
        'query_cache_type' => true,
        'wait_timeout' => true,
    ];
    $out = [
        'available' => false,
        'variables' => [],
        'innodb_buffer_pool_bytes' => null,
        'key_buffer_bytes' => null,
        'slow_query_log' => null,
        'long_query_time' => null,
        'max_connections' => null,
        'sql_mode' => '',
        'error' => null,
    ];
    try {
        $rs = $DB->Query('SHOW VARIABLES');
        if (!$rs) {
            throw new RuntimeException('SHOW VARIABLES не выполнен');
        }
        while ($row = $rs->Fetch()) {
            $name = strtolower((string)($row['Variable_name'] ?? ($row['variable_name'] ?? '')));
            if ($name !== '' && isset($wanted[$name])) {
                $out['variables'][$name] = (string)($row['Value'] ?? ($row['value'] ?? ''));
            }
        }
        $out['available'] = true;
        $vars = $out['variables'];
        if (isset($vars['innodb_buffer_pool_size']) && is_numeric($vars['innodb_buffer_pool_size'])) {
            $out['innodb_buffer_pool_bytes'] = (int)$vars['innodb_buffer_pool_size'];
        }
        if (isset($vars['key_buffer_size']) && is_numeric($vars['key_buffer_size'])) {
            $out['key_buffer_bytes'] = (int)$vars['key_buffer_size'];
        }
        if (isset($vars['slow_query_log'])) {
            $out['slow_query_log'] = in_array(strtolower($vars['slow_query_log']), ['on', '1', 'true'], true);
        }
        if (isset($vars['long_query_time']) && is_numeric($vars['long_query_time'])) {
            $out['long_query_time'] = (float)$vars['long_query_time'];
        }
        if (isset($vars['max_connections']) && is_numeric($vars['max_connections'])) {
            $out['max_connections'] = (int)$vars['max_connections'];
        }
        $out['sql_mode'] = (string)($vars['sql_mode'] ?? '');
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Гигиена живого дерева вне снимка: права 777, дампы/архивы в корне,
 * размеры кешей и свободное место на диске.
 *
 * @return array{world_writable:list<string>,world_writable_truncated:bool,dumps:list<array{name:string,bytes:int}>,dumps_truncated:bool,cache:array<string,array{bytes:int,files:int,truncated:bool}>,cache_total_bytes:int,disk_free_bytes:?int,disk_total_bytes:?int,disk_free_percent:?float}
 */
function elv_runtime_tree_hygiene(string $docroot, int $maxCacheFiles = 50000): array
{
    $out = [
        'world_writable' => [],
        'world_writable_truncated' => false,
        'dumps' => [],
        'dumps_truncated' => false,
        'cache' => [],
        'cache_total_bytes' => 0,
        'disk_free_bytes' => null,
        'disk_total_bytes' => null,
        'disk_free_percent' => null,
    ];
    // 1. Права с битом записи для всех (0002): корень, upload, local, bitrix —
    //    первый уровень; глубже сканировать слишком дорого для большого сайта.
    $scanDirs = ['', 'upload', 'local', 'bitrix'];
    foreach ($scanDirs as $dir) {
        $base = $dir === '' ? $docroot : $docroot . '/' . $dir;
        if (!is_dir($base)) {
            continue;
        }
        $entries = @scandir($base);
        if (!is_array($entries)) {
            continue;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $base . '/' . $entry;
            $perms = @fileperms($path);
            if ($perms !== false && ($perms & 0002) !== 0) {
                $out['world_writable'][] = ($dir === '' ? '' : $dir . '/') . $entry;
                if (count($out['world_writable']) >= 50) {
                    $out['world_writable_truncated'] = true;
                    break 2;
                }
            }
        }
    }
    // 2. Дампы и архивы в корне сайта (веб-доступны, если не закрыты правилами).
    $dumpPattern = '/\.(?:sql|sql\.gz|sql\.bz2|dump|bak|zip|tar|tar\.gz|tgz|rar|7z|gz)$/i';
    $entries = @scandir($docroot);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            $path = $docroot . '/' . $entry;
            if ($entry === '.' || $entry === '..' || !is_file($path)) {
                continue;
            }
            if (preg_match($dumpPattern, $entry) === 1) {
                $out['dumps'][] = ['name' => $entry, 'bytes' => (int)@filesize($path)];
                if (count($out['dumps']) >= 100) {
                    $out['dumps_truncated'] = true;
                    break;
                }
            }
        }
    }
    // 3. Размеры штатных каталогов кеша.
    $cacheDirs = [
        'bitrix/cache',
        'bitrix/managed_cache',
        'bitrix/stack_cache',
        'local/cache',
        'local/managed_cache',
    ];
    $budget = max(1, $maxCacheFiles);
    foreach ($cacheDirs as $rel) {
        $path = $docroot . '/' . $rel;
        if (!is_dir($path)) {
            continue;
        }
        $info = ['bytes' => 0, 'files' => 0, 'truncated' => false];
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($budget <= 0) {
                    $info['truncated'] = true;
                    break;
                }
                $info['files']++;
                $budget--;
                if ($file->isFile()) {
                    $info['bytes'] += (int)$file->getSize();
                }
            }
        } catch (Throwable $e) {
            $info['truncated'] = true;
        }
        $out['cache'][$rel] = $info;
        $out['cache_total_bytes'] += $info['bytes'];
    }
    // 4. Свободное место на диске.
    $free = @disk_free_space($docroot);
    $total = @disk_total_space($docroot);
    if (is_float($free) || is_int($free)) {
        $out['disk_free_bytes'] = (int)$free;
    }
    if (is_float($total) || is_int($total)) {
        $out['disk_total_bytes'] = (int)$total;
    }
    if ($out['disk_free_bytes'] !== null && $out['disk_total_bytes'] !== null && $out['disk_total_bytes'] > 0) {
        $out['disk_free_percent'] = round($out['disk_free_bytes'] / $out['disk_total_bytes'] * 100, 1);
    }

    return $out;
}

/**
 * Администраторы (группа 1): кто ни разу не входил и кто не заходил давно.
 *
 * Логины и e-mail не выгружаются — только ID и давность входа в днях.
 *
 * @return array{available:bool,admins:int,never_logged_in:list<int>,stale:list<array{id:int,days:int}>,stale_days:int,error?:string}
 */
function elv_runtime_admins(\CDatabase $DB, int $staleDays = 180): array
{
    $out = [
        'available' => false,
        'admins' => 0,
        'never_logged_in' => [],
        'stale' => [],
        'stale_days' => $staleDays,
    ];
    try {
        $rs = $DB->Query(
            'SELECT DISTINCT u.ID, u.LAST_LOGIN, DATEDIFF(NOW(), u.LAST_LOGIN) AS DAYS_SINCE '
            . 'FROM b_user u INNER JOIN b_user_group ug ON ug.USER_ID = u.ID '
            . "WHERE ug.GROUP_ID = 1 AND u.ACTIVE = 'Y' ORDER BY u.ID"
        );
        while ($rs && ($row = $rs->Fetch())) {
            $id = (int)$row['ID'];
            $out['admins']++;
            $days = ($row['DAYS_SINCE'] ?? null) === null ? null : (int)$row['DAYS_SINCE'];
            if ($days === null) {
                $out['never_logged_in'][] = $id;
            } elseif ($days >= $staleDays) {
                $out['stale'][] = ['id' => $id, 'days' => $days];
            }
        }
        $out['available'] = true;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

/**
 * Магазин: заказы, оплата, доставка, каталог и обмен с 1С.
 *
 * Только агрегаты и даты, ни одного логина, суммы заказа или содержимого
 * корзины. Каждый запрос — SELECT и в своём try: таблицы нет (модуль не
 * установлен или другая версия) — раздел остаётся false, а не падает весь
 * снимок. Схема `b_sale_order` (PAYED, CANCELED, DATE_INSERT) не менялась
 * годами, поэтому проверки опираются на неё; таблица доставки у старых
 * версий называется иначе, поэтому имя запоминается в отчёте.
 *
 * @return array{orders:array{table:bool,total:int,last_date:?string,last_30_days:int,unpaid:int,unpaid_days:int,canceled:int},pay_systems:array{table:bool,total:int,active:int},delivery:array{table:?string,total:int,active:int},catalog:array{products:?int,priced:?int},exchange:array{table:bool,rows:int,last_date:?string,stale_days:int}}
 */
function elv_runtime_shop(\CDatabase $DB, int $unpaidDays = 7, int $exchangeStaleDays = 7): array
{
    $out = [
        'orders' => [
            'table' => false,
            'total' => 0,
            'last_date' => null,
            'last_30_days' => 0,
            'unpaid' => 0,
            'unpaid_days' => $unpaidDays,
            'canceled' => 0,
        ],
        'pay_systems' => ['table' => false, 'total' => 0, 'active' => 0],
        'delivery' => ['table' => null, 'total' => 0, 'active' => 0],
        'catalog' => ['products' => null, 'priced' => null],
        'exchange' => ['table' => false, 'rows' => 0, 'last_date' => null, 'stale_days' => $exchangeStaleDays],
    ];

    // 1. Заказы: сколько, когда последний, сколько висит неоплаченными.
    //    Завершённый заказ с PAYED='N' — норма для оплаты при получении,
    //    поэтому статус F исключается, если колонка STATUS_ID есть в схеме.
    if (elv_runtime_count($DB, 'b_sale_order') !== null) {
        $out['orders']['table'] = true;
        $hasStatus = elv_runtime_column_exists($DB, 'b_sale_order', 'STATUS_ID');
        try {
            $rs = $DB->Query(
                'SELECT COUNT(*) AS TOTAL, MAX(DATE_INSERT) AS LAST_DATE, '
                . "COALESCE(SUM(CASE WHEN DATE_INSERT >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END), 0) AS LAST_30, "
                . "COALESCE(SUM(CASE WHEN PAYED = 'N' AND CANCELED = 'N' "
                . ($hasStatus ? "AND (STATUS_ID IS NULL OR STATUS_ID <> 'F') " : '')
                . "AND DATE_INSERT < DATE_SUB(NOW(), INTERVAL " . max(1, $unpaidDays) . " DAY) THEN 1 ELSE 0 END), 0) AS UNPAID, "
                . "COALESCE(SUM(CASE WHEN CANCELED = 'Y' THEN 1 ELSE 0 END), 0) AS CANCELED "
                . 'FROM b_sale_order'
            );
            if ($rs && ($row = $rs->Fetch())) {
                $out['orders']['total'] = (int)($row['TOTAL'] ?? 0);
                $out['orders']['last_date'] = ($row['LAST_DATE'] ?? null) === null ? null : (string)$row['LAST_DATE'];
                $out['orders']['last_30_days'] = (int)($row['LAST_30'] ?? 0);
                $out['orders']['unpaid'] = (int)($row['UNPAID'] ?? 0);
                $out['orders']['canceled'] = (int)($row['CANCELED'] ?? 0);
                $out['orders']['status_filter'] = $hasStatus;
            }
        } catch (Throwable $e) {
            $out['orders']['error'] = $e->getMessage();
        }
    }

    // 2. Платёжные системы: сколько подключено и сколько включено.
    if (elv_runtime_count($DB, 'b_sale_pay_system') !== null) {
        $out['pay_systems']['table'] = true;
        try {
            $hasActive = elv_runtime_column_exists($DB, 'b_sale_pay_system', 'ACTIVE');
            $rs = $DB->Query(
                "SELECT COUNT(*) AS TOTAL, "
                . ($hasActive
                    ? "COALESCE(SUM(CASE WHEN ACTIVE = 'Y' THEN 1 ELSE 0 END), 0) AS ACTIVE "
                    : 'NULL AS ACTIVE ')
                . 'FROM b_sale_pay_system'
            );
            if ($rs && ($row = $rs->Fetch())) {
                $out['pay_systems']['total'] = (int)($row['TOTAL'] ?? 0);
                $out['pay_systems']['active'] = $hasActive ? (int)($row['ACTIVE'] ?? 0) : 0;
            }
            if (!$hasActive) {
                $out['pay_systems']['error'] = 'колонка ACTIVE отсутствует в схеме';
            }
        } catch (Throwable $e) {
            $out['pay_systems']['error'] = $e->getMessage();
        }
    }

    // 3. Доставка: до 18.x справочник жил в b_sale_delivery_handler.
    foreach (['b_sale_delivery', 'b_sale_delivery_handler'] as $deliveryTable) {
        if (elv_runtime_count($DB, $deliveryTable) === null) {
            continue;
        }
        $out['delivery']['table'] = $deliveryTable;
        try {
            $hasActive = elv_runtime_column_exists($DB, $deliveryTable, 'ACTIVE');
            $rs = $DB->Query(
                'SELECT COUNT(*) AS TOTAL, '
                . ($hasActive
                    ? "COALESCE(SUM(CASE WHEN ACTIVE = 'Y' THEN 1 ELSE 0 END), 0) AS ACTIVE "
                    : 'NULL AS ACTIVE ')
                . 'FROM ' . $deliveryTable
            );
            if ($rs && ($row = $rs->Fetch())) {
                $out['delivery']['total'] = (int)($row['TOTAL'] ?? 0);
                $out['delivery']['active'] = $hasActive ? (int)($row['ACTIVE'] ?? 0) : 0;
            }
            if (!$hasActive) {
                $out['delivery']['error'] = 'колонка ACTIVE отсутствует в схеме';
            }
        } catch (Throwable $e) {
            $out['delivery']['error'] = $e->getMessage();
        }
        break;
    }

    // 4. Каталог: товары и сколько из них с ненулевой ценой.
    $out['catalog']['products'] = elv_runtime_count($DB, 'b_catalog_product');
    if (elv_runtime_count($DB, 'b_catalog_price') !== null) {
        try {
            $rs = $DB->Query('SELECT COUNT(DISTINCT PRODUCT_ID) AS CNT FROM b_catalog_price WHERE PRICE > 0');
            if ($rs && ($row = $rs->Fetch())) {
                $out['catalog']['priced'] = (int)($row['CNT'] ?? 0);
            }
        } catch (Throwable $e) {
            $out['catalog']['error'] = $e->getMessage();
        }
    }

    // 5. Обмен с 1С: журнал сделок sale. Нет таблицы — обмен не логируется,
    // это не дефект, поэтому в отчёте будет not_applicable, а не warning.
    foreach (['b_sale_exchange_log', 'b_sale_exchange_log_1c'] as $exchangeTable) {
        if (elv_runtime_count($DB, $exchangeTable) === null) {
            continue;
        }
        $out['exchange']['table'] = true;
        $out['exchange']['name'] = $exchangeTable;
        try {
            $dateColumn = elv_runtime_column_exists($DB, $exchangeTable, 'TIMESTAMP_X')
                ? 'TIMESTAMP_X'
                : (elv_runtime_column_exists($DB, $exchangeTable, 'DATE_INSERT') ? 'DATE_INSERT' : null);
            if ($dateColumn === null) {
                $out['exchange']['error'] = 'нет колонки даты последней записи (TIMESTAMP_X/DATE_INSERT)';
                break;
            }
            $rs = $DB->Query(
                'SELECT COUNT(*) AS CNT, MAX(' . $dateColumn . ') AS LAST_DATE FROM ' . $exchangeTable
            );
            if ($rs && ($row = $rs->Fetch())) {
                $out['exchange']['rows'] = (int)($row['CNT'] ?? 0);
                $out['exchange']['last_date'] = ($row['LAST_DATE'] ?? null) === null ? null : (string)$row['LAST_DATE'];
            }
        } catch (Throwable $e) {
            $out['exchange']['error'] = $e->getMessage();
        }
        break;
    }

    return $out;
}

/**
 * bitrix/.settings.php: только структура и безопасные флаги.
 *
 * @return array<string,mixed>
 */
function elv_runtime_settings_php(string $docroot): array
{
    $known = [
        'cache', 'cache_flags', 'cookies', 'crypto', 'exception_handling',
        'connections', 'messenger', 'log', 'http_client', 'services',
        'pull', 'queue', 'session', 'smtp', 'uid',
    ];
    $safePaths = [
        'cookies.secure', 'cookies.http_only', 'exception_handling.debug',
        'cache.type', 'cache.sid', 'cache.cache_time', 'session.mode',
        'session.lifetime', 'messenger.run_mode', 'log.type', 'log.level',
    ];
    $out = [
        'present' => false,
        'sections' => [],
        'absent_defaults' => [],
        'safe_values' => [],
        'connections' => [],
        'redacted' => [],
    ];
    $file = $docroot . '/bitrix/.settings.php';
    if (!is_file($file)) {
        return $out;
    }
    $out['present'] = true;
    try {
        $cfg = @include $file;
    } catch (Throwable $e) {
        return $out;
    }
    if (!is_array($cfg)) {
        return $out;
    }
    $out['sections'] = array_keys($cfg);
    $out['absent_defaults'] = array_values(array_diff($known, $out['sections']));

    foreach ($cfg as $section => $node) {
        if (!is_array($node) || !array_key_exists('value', $node) || !is_array($node['value'])) {
            continue;
        }
        foreach ($node['value'] as $key => $value) {
            $path = $section . '.' . $key;
            if (in_array($path, $safePaths, true) && is_scalar($value)) {
                $out['safe_values'][$path] = $value;
            }
        }
    }

    if (isset($cfg['connections']['value']) && is_array($cfg['connections']['value'])) {
        foreach ($cfg['connections']['value'] as $name => $connection) {
            if (!is_array($connection)) {
                continue;
            }
            $host = (string)($connection['host'] ?? '');
            $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            $out['connections'][] = [
                'name' => (string)$name,
                'host' => $local ? 'localhost' : 'remote',
                'database_set' => (string)($connection['database'] ?? '') !== '',
                'login_set' => (string)($connection['login'] ?? '') !== '',
                'password_set' => (string)($connection['password'] ?? '') !== '',
            ];
            if ((string)($connection['password'] ?? '') !== '') {
                $out['redacted'][] = 'connections.' . $name . '.password';
            }
            if ((string)($connection['login'] ?? '') !== '') {
                $out['redacted'][] = 'connections.' . $name . '.login';
            }
        }
    }
    if (isset($cfg['crypto']['value']['crypto_key'])) {
        $out['redacted'][] = 'crypto.crypto_key';
    }

    return $out;
}

/**
 * Собирает настроечный слой сайта.
 *
 * @param string $docroot абсолютный путь к корню сайта (где лежит bitrix/)
 * @return array
 */
function elv_bitrix_export_runtime(string $docroot): array
{
    global $DB;

    $docroot = rtrim(str_replace('\\', '/', $docroot), '/');
    elv_bitrix_boot_kernel($docroot);

    if (!is_object($DB)) {
        throw new RuntimeException('Соединение Битрикса с БД недоступно');
    }

    $result = [
        'format' => ELV_RUNTIME_FORMAT,
        'collected_at' => gmdate('c'),
        'docroot' => $docroot,
        'bitrix_version' => defined('SM_VERSION') ? SM_VERSION : null,
        'sites' => [],
        'options' => [],
        'security' => [],
        'cache' => [],
        'robots' => [],
        'sitemap' => [],
        'htaccess' => [],
        'settings_php' => [],
        'dbconn' => [],
        'db' => [],
        'tree' => [],
        'php' => [],
        'core' => [],
        'agents' => ['total' => 0, 'active' => 0, 'by_module' => [], 'items' => []],
        'events' => ['total' => 0, 'by_from_module' => [], 'items' => []],
        'warnings' => [],
    ];

    // 1. Шаблон сайта: b_site_template — единственный источник правды.
    $templatesBySite = [];
    $rs = $DB->Query('SELECT ID, SITE_ID, SORT, TEMPLATE, `CONDITION` FROM b_site_template ORDER BY SITE_ID, SORT');
    while ($row = $rs->Fetch()) {
        $siteId = (string)$row['SITE_ID'];
        $templatesBySite[$siteId][] = [
            'ID' => (int)$row['ID'],
            'TEMPLATE' => (string)$row['TEMPLATE'],
            'SORT' => (int)$row['SORT'],
            'CONDITION' => ($row['CONDITION'] ?? '') === '' ? null : (string)$row['CONDITION'],
        ];
    }
    $rs = $DB->Query('SELECT LID, SORT, DEF, ACTIVE, NAME, DIR, LANGUAGE_ID, SERVER_NAME FROM b_lang ORDER BY SORT, LID');
    while ($row = $rs->Fetch()) {
        $lid = (string)$row['LID'];
        $templates = $templatesBySite[$lid] ?? [];
        $active = null;
        foreach ($templates as $template) {
            if ($template['CONDITION'] === null) {
                $active = $template['TEMPLATE'];
                break;
            }
        }
        $result['sites'][] = [
            'LID' => $lid,
            'NAME' => (string)$row['NAME'],
            'ACTIVE' => (string)$row['ACTIVE'],
            'DEF' => (string)$row['DEF'],
            'DIR' => (string)$row['DIR'],
            'LANGUAGE_ID' => (string)$row['LANGUAGE_ID'],
            'SERVER_NAME' => $row['SERVER_NAME'] === null || $row['SERVER_NAME'] === '' ? null : (string)$row['SERVER_NAME'],
            'ACTIVE_TEMPLATE' => $active,
            'TEMPLATES' => $templates,
        ];
    }

    // 2. Опции: белый список имён, значения маскируются.
    $moduleCounts = [];
    $rs = $DB->Query('SELECT MODULE_ID, COUNT(*) AS CNT FROM b_option GROUP BY MODULE_ID ORDER BY MODULE_ID');
    while ($row = $rs->Fetch()) {
        $moduleCounts[(string)$row['MODULE_ID']] = (int)$row['CNT'];
    }
    $result['options'] = [
        'total_by_module' => $moduleCounts,
        'items' => [],
        'known_absent' => [],
    ];
    $found = [];
    $rs = $DB->Query(
        "SELECT MODULE_ID, NAME, VALUE FROM b_option WHERE MODULE_ID IN ('main', 'main_sec', 'security') "
        . 'ORDER BY MODULE_ID, NAME'
    );
    while ($row = $rs->Fetch()) {
        $module = (string)$row['MODULE_ID'];
        $name = (string)$row['NAME'];
        $key = $module . '.' . $name;
        // Флаги «настроено/нет» читаем даже если значения в выгрузку не идут.
        if (isset(ELV_RUNTIME_FLAG_KEYS[$key])) {
            $found[$key] = (string)($row['VALUE'] ?? '');
            continue;
        }
        if (!in_array($name, ELV_RUNTIME_OPTION_KEYS[$module] ?? [], true)) {
            continue;
        }
        $found[$key] = (string)($row['VALUE'] ?? '');
        $result['options']['items'][] = [
            'MODULE_ID' => $module,
            'NAME' => $name,
            'VALUE' => elv_runtime_option_safe((string)($row['VALUE'] ?? '')),
        ];
    }
    foreach (ELV_RUNTIME_OPTION_KEYS as $module => $names) {
        foreach ($names as $name) {
            if (!array_key_exists($module . '.' . $name, $found)) {
                $result['options']['known_absent'][] = $module . '.' . $name;
            }
        }
    }

    // 3. Флаги «настроено/нет» без выгрузки значения.
    $flags = [];
    foreach (ELV_RUNTIME_FLAG_KEYS as $key => $flag) {
        [$module, $name] = explode('.', $key, 2);
        $value = $found[$module . '.' . $name] ?? null;
        $flags[$flag] = $value !== null && $value !== '';
    }

    // 4. Безопасность: эффективные значения, политика групп, счётчики, чек-лист.
    $defaults = elv_runtime_defaults();
    $users = ['total' => 0, 'active' => 0, 'admins' => 0];
    $rs = $DB->Query("SELECT COUNT(*) AS TOTAL, SUM(CASE WHEN ACTIVE = 'Y' THEN 1 ELSE 0 END) AS ACTIVE_CNT FROM b_user");
    if ($row = $rs->Fetch()) {
        $users['total'] = (int)$row['TOTAL'];
        $users['active'] = (int)($row['ACTIVE_CNT'] ?? 0);
    }
    $rs = $DB->Query('SELECT COUNT(DISTINCT USER_ID) AS CNT FROM b_user_group WHERE GROUP_ID = 1');
    if ($row = $rs->Fetch()) {
        $users['admins'] = (int)($row['CNT'] ?? 0);
    }

    $eventLog = [];
    foreach (ELV_RUNTIME_OPTION_KEYS['main'] as $name) {
        if (!str_starts_with($name, 'event_log_')) {
            continue;
        }
        $eventLog[substr($name, strlen('event_log_'))] = elv_runtime_option_value(
            $found,
            'main',
            $name,
            $defaults['main.' . $name] ?? 'N'
        );
    }

    $settings = [];
    $defaulted = [];
    foreach (array_merge(ELV_RUNTIME_OPTION_KEYS['security'], [
        'use_https', 'secure_logout', 'secure_auth_forms', 'use_secure_password_cookies',
        'captcha_registration', 'captcha_restoring_password', 'session_auth_only',
        'session_expand', 'session_show_message', 'store_password', 'new_user_registration',
    ]) as $name) {
        $module = in_array($name, ELV_RUNTIME_OPTION_KEYS['security'], true) ? 'security' : 'main';
        $option = $module === 'main' && $name === 'use_https' ? 'update_use_https' : $name;
        $fallback = $defaults[$module . '.' . $option] ?? '';
        $value = elv_runtime_option_value($found, $module, $option, $fallback);
        if (!array_key_exists($module . '.' . $option, $found)) {
            $defaulted[] = $module . '.' . $option;
        }
        $settings[$name] = elv_runtime_option_safe($value);
    }
    $settings['session_store_in_db'] = $settings['session'] ?? 'N';
    unset($settings['session']);
    $settings['redirect_sid_set'] = $flags['redirect_sid_set'] ?? false;
    $settings['ipcheck_disable_file_set'] = $flags['ipcheck_disable_file_set'] ?? false;
    $settings['admin_lid_set'] = $flags['admin_lid_set'] ?? false;
    $settings['signer_default_key_set'] = $flags['signer_default_key_set'] ?? false;

    $checks = [];
    $checksOk = 0;
    foreach (elv_runtime_security_checks() as $check) {
        if ($check['key'] === 'event_log_login') {
            $value = (
                ($eventLog['login_success'] ?? 'N') === 'Y'
                && ($eventLog['login_fail'] ?? 'N') === 'Y'
            ) ? 'Y' : 'N';
        } else {
            $value = elv_runtime_option_value(
                $found,
                $check['module'],
                $check['option'],
                $defaults[$check['module'] . '.' . $check['option']] ?? ''
            );
        }
        $ok = in_array($value, $check['ok'], true);
        if ($ok) {
            $checksOk++;
        }
        $checks[] = [
            'key' => $check['key'],
            'label' => $check['label'],
            'value' => elv_runtime_option_safe($value),
            'ok' => $ok,
        ];
    }

    $policyLevel = null;
    try {
        ob_start();
        \Bitrix\Main\Loader::includeModule('security');
        ob_end_clean();
        if (class_exists('CCheckListTools') && method_exists('CCheckListTools', 'AdminPolicyLevel')) {
            $policyLevel = (string)\CCheckListTools::AdminPolicyLevel();
        }
    } catch (Throwable $e) {
        $result['warnings'][] = 'уровень политики админов не определён: ' . $e->getMessage();
    }

    $counts = [
        'ip_rules' => elv_runtime_count($DB, 'b_sec_iprule'),
        'ip_rules_excl' => elv_runtime_count($DB, 'b_sec_iprule_excl_ip'),
        'ip_rules_incl' => elv_runtime_count($DB, 'b_sec_iprule_incl_ip'),
        'white_list' => elv_runtime_count($DB, 'b_sec_white_list'),
        'waf_rules' => elv_runtime_count($DB, 'b_sec_wwall_rules'),
        'filter_masks' => elv_runtime_count($DB, 'b_sec_filter_mask'),
        'frame_masks' => elv_runtime_count($DB, 'b_sec_frame_mask'),
        'active_sessions' => elv_runtime_count($DB, 'b_sec_session'),
        'users_with_2fa' => elv_runtime_count($DB, 'b_sec_user'),
        'recovery_codes' => elv_runtime_count($DB, 'b_sec_recovery_codes'),
        'antivirus_findings' => elv_runtime_count($DB, 'b_sec_virus'),
        'sitecheck_results' => elv_runtime_count($DB, 'b_security_sitecheck'),
        'xscan_results' => elv_runtime_count($DB, 'b_sec_xscan_results'),
        'users_total' => $users['total'],
        'users_active' => $users['active'],
        'admins' => $users['admins'],
        'groups_with_policy' => elv_runtime_count($DB, 'b_group', "SECURITY_POLICY IS NOT NULL AND SECURITY_POLICY <> ''"),
    ];

    $result['security'] = [
        'checks' => $checks,
        'checks_ok' => $checksOk,
        'checks_total' => count($checks),
        'settings' => $settings,
        'defaulted' => $defaulted,
        'event_log' => $eventLog,
        'admin_policy_level' => $policyLevel,
        'admin_group_policy' => elv_runtime_group_policy($DB, 1),
        'counts' => $counts,
        'users' => $users,
        'notes' => [
            'defaulted — опции, которых нет в b_option: показано значение модуля по умолчанию, а не сохранённая настройка',
            'для ipcheck_disable_file, redirect_sid, admin_lid, signer_default_key выгружается только флаг наличия',
            'antivirus_action=notify_only означает, что антивирус только уведомляет, а не лечит',
        ],
    ];

    $crontab = elv_runtime_effective_crontab(
        $found['main.agents_use_crontab'] ?? null,
        $result['options']['known_absent']
    );

    // 5. Кеш: что есть в БД; тип кеша — в bitrix/.settings.php (см. settings_php).
    $result['cache'] = [
        'optimize_css_files' => $found['main.optimize_css_files'] ?? null,
        'optimize_js_files' => $found['main.optimize_js_files'] ?? null,
        'agents_use_crontab' => $crontab,
        'notes' => [
            'cache.type и session.* берутся из bitrix/.settings.php — в разделе settings_php видно, какие секции заданы',
            'композитный кеш включается настройками сайта/компонентов и в b_option не хранится',
        ],
    ];

    // 6. robots.txt, карта сайта и .htaccess: SEO и защита уровня веб-сервера.
    $result['robots'] = elv_runtime_parse_robots($docroot);
    $result['sitemap'] = elv_runtime_sitemap($docroot, $DB);
    $result['htaccess'] = [
        'root' => elv_runtime_htaccess($docroot, '.htaccess'),
        'upload' => elv_runtime_htaccess($docroot, 'upload/.htaccess'),
        'bitrix' => elv_runtime_htaccess($docroot, 'bitrix/.htaccess'),
    ];
    $result['upload'] = elv_runtime_upload_php($docroot);
    $result['tree'] = [
        'exposed' => elv_runtime_exposed_paths($docroot),
        'code' => elv_runtime_code_scan($docroot),
        'init' => elv_runtime_init_files($docroot),
        'hygiene' => elv_runtime_tree_hygiene($docroot),
    ];
    $result['php'] = elv_runtime_php_process();
    $result['core'] = elv_runtime_core($docroot);
    $result['core']['hashes'] = elv_runtime_core_hashes($docroot);
    $result['settings_php'] = elv_runtime_settings_php($docroot);
    $result['dbconn'] = elv_runtime_dbconn($docroot);

    // 6b. База данных: размеры, очередь b_event, администраторы. Только SELECT.
    $result['db'] = [
        'size' => elv_runtime_db_size($DB),
        'event_queue' => elv_runtime_event_queue($DB),
        'admins' => elv_runtime_admins($DB),
        'variables' => elv_runtime_db_variables($DB),
    ];

    // 6c. Магазин: заказы, оплата, доставка, каталог и журнал обмена с 1С.
    // Раздел собирается всегда: нет таблиц — в отчёте not_applicable.
    $result['shop'] = elv_runtime_shop($DB);

    // 7. Агенты: что крутится.
    $rs = $DB->Query(
        'SELECT ID, MODULE_ID, ACTIVE, IS_PERIOD, AGENT_INTERVAL, NEXT_EXEC, SORT, RETRY_COUNT, NAME '
        . 'FROM b_agent ORDER BY MODULE_ID, ID'
    );
    $agentsByModule = [];
    while ($row = $rs->Fetch()) {
        $module = (string)$row['MODULE_ID'];
        $agentsByModule[$module] = ($agentsByModule[$module] ?? 0) + 1;
        $result['agents']['items'][] = [
            'ID' => (int)$row['ID'],
            'MODULE_ID' => $module,
            'ACTIVE' => (string)$row['ACTIVE'],
            'IS_PERIOD' => (string)$row['IS_PERIOD'],
            'AGENT_INTERVAL' => (int)$row['AGENT_INTERVAL'],
            'NEXT_EXEC' => $row['NEXT_EXEC'] === null ? null : (string)$row['NEXT_EXEC'],
            'SORT' => (int)$row['SORT'],
            'RETRY_COUNT' => (int)($row['RETRY_COUNT'] ?? 0),
            'NAME' => elv_runtime_safe_value('agent.name', (string)($row['NAME'] ?? ''), 500),
        ];
        if ((string)$row['ACTIVE'] === 'Y') {
            $result['agents']['active']++;
        }
    }
    ksort($agentsByModule);
    $result['agents']['total'] = count($result['agents']['items']);
    $result['agents']['by_module'] = $agentsByModule;

    // 8. События: какие обработчики перехвачены.
    $rs = $DB->Query(
        'SELECT FROM_MODULE_ID, MESSAGE_ID, TO_MODULE_ID, TO_CLASS, TO_METHOD, SORT '
        . 'FROM b_module_to_module ORDER BY FROM_MODULE_ID, MESSAGE_ID, TO_MODULE_ID, SORT'
    );
    $eventsByFrom = [];
    while ($row = $rs->Fetch()) {
        $from = (string)$row['FROM_MODULE_ID'];
        $eventsByFrom[$from] = ($eventsByFrom[$from] ?? 0) + 1;
        $result['events']['items'][] = [
            'FROM_MODULE_ID' => $from,
            'MESSAGE_ID' => (string)$row['MESSAGE_ID'],
            'TO_MODULE_ID' => (string)$row['TO_MODULE_ID'],
            'TO_CLASS' => elv_runtime_safe_value('event.class', (string)($row['TO_CLASS'] ?? ''), 300),
            'TO_METHOD' => elv_runtime_safe_value('event.method', (string)($row['TO_METHOD'] ?? ''), 120),
            'SORT' => (int)$row['SORT'],
        ];
    }
    ksort($eventsByFrom);
    $result['events']['total'] = count($result['events']['items']);
    $result['events']['by_from_module'] = $eventsByFrom;

    return $result;
}

/**
 * CLI-обёртка standalone-запуска.
 */
function elv_bitrix_export_runtime_cli(array $argv): int
{
    $docroot = null;
    $out = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, "Настроечный слой сайта 1С-Битрикс из БД.\n\n"
                . "  php export-runtime.php --docroot=/path/to/site [--out=/tmp/bitrix-runtime.json]\n\n"
                . "  --docroot=  корень сайта (где лежит bitrix/), обязателен\n"
                . "  --out=      файл JSON; по умолчанию печатается на stdout\n");
            return 0;
        }
        if (str_starts_with($arg, '--docroot=')) {
            $docroot = substr($arg, strlen('--docroot='));
            continue;
        }
        if (str_starts_with($arg, '--out=')) {
            $out = substr($arg, strlen('--out='));
            continue;
        }
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . " (см. --help)\n");
        return 2;
    }
    if ($docroot === null) {
        fwrite(STDERR, "Не указан --docroot=/path/to/site (см. --help)\n");
        return 2;
    }
    try {
        $runtime = elv_bitrix_export_runtime($docroot);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . "\n");
        return 1;
    }
    $json = json_encode(
        $runtime,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        fwrite(STDERR, 'ОШИБКА: не удалось закодировать JSON: ' . json_last_error_msg() . "\n");
        return 1;
    }
    $json .= "\n";
    if ($out !== null) {
        if (file_put_contents($out, $json) === false) {
            fwrite(STDERR, 'ОШИБКА: не удалось записать ' . $out . "\n");
            return 1;
        }
        fwrite(STDOUT, 'Готово: ' . $out . "\n");
        return 0;
    }
    fwrite(STDOUT, $json);

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_bitrix_export_runtime_cli($argv ?? []));
}
