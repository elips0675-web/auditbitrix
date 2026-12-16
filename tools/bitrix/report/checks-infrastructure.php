<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Инфраструктура»: версия PHP сборки, версия PHP
 * веб-процесса и возраст ядра.
 *
 *   elv_report_checks_infrastructure(array $ctx): array
 *
 * Контекст ($ctx) собирает make-report.php. Провайдер только читает факты
 * (manifest, runtime) и возвращает описания проверок в общем формате:
 * id, group, label, value, ok, severity, finding, status, reason.
 *
 * Новая проверка этого домена добавляется здесь, монолит make-report.php
 * не правится.
 */

function elv_report_checks_infrastructure(array $ctx): array
{
    $manifest = is_array($ctx['manifest'] ?? null) ? $ctx['manifest'] : [];
    $runtime = is_array($ctx['runtime'] ?? null) ? $ctx['runtime'] : null;
    $checks = [];

    $phpVersion = (string)($manifest['php_version'] ?? '');
    if ($phpVersion !== '') {
        $checks[] = [
            'id' => 'php.version',
            'group' => 'Инфраструктура',
            'label' => 'Версия PHP процесса сборки поддерживается',
            'value' => $phpVersion . ' (процесс сборки)',
            'ok' => version_compare($phpVersion, '8.1.0', '>='),
            'severity' => 'warning',
            'finding' => [
                'title' => 'Устаревшая версия PHP',
                'object' => 'PHP процесса сборки',
                'evidence' => 'php_version = ' . $phpVersion,
                'recommendation' => 'Перейти на PHP 8.2/8.3: ветки ниже 8.1 не получают обновлений безопасности. Версию PHP-FPM смотрите в проверке php.web_version.',
                'recheck' => 'php -v и phpinfo() на сайте',
            ],
        ];
    }

    $phpProcess = is_array($runtime['php'] ?? null) ? $runtime['php'] : null;
    if ($phpProcess === null) {
        $checks[] = [
            'id' => 'php.web_version',
            'group' => 'Инфраструктура',
            'label' => 'Версия PHP веб-процесса: данные получены',
            'value' => 'нет данных: раздел php отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела php',
        ];
    } elseif (empty($phpProcess['is_web'])) {
        $checks[] = [
            'id' => 'php.web_version',
            'group' => 'Инфраструктура',
            'label' => 'Версия PHP веб-процесса: данные получены',
            'value' => 'нет данных: сбор из CLI (' . (string)($phpProcess['sapi'] ?? 'cli') . ')',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран из CLI: версия веб-процесса не определена; запустите сбор через elv-audit.php',
        ];
    } else {
        $webVersion = (string)($phpProcess['version'] ?? '');
        $webSapi = (string)($phpProcess['sapi'] ?? '');
        $checks[] = [
            'id' => 'php.web_version',
            'group' => 'Инфраструктура',
            'label' => 'Версия PHP веб-процесса поддерживается',
            'value' => $webVersion . ' (' . $webSapi . ')',
            'ok' => version_compare($webVersion, '8.1.0', '>='),
            'severity' => 'warning',
            'finding' => [
                'title' => 'Устарела версия PHP веб-процесса',
                'object' => 'PHP ' . $webSapi,
                'evidence' => 'php.version = ' . $webVersion . ', sapi = ' . $webSapi,
                'recommendation' => 'Обновить PHP-FPM/Apache до 8.2 или 8.3: на старых ветках сайт получает уязвимости и теряет поддержку ядра.',
                'recheck' => 'phpinfo() на сайте или страница «Проверка системы» в админке',
            ],
        ];
    }

    $core = is_array($runtime['core'] ?? null) ? $runtime['core'] : null;
    $coreDate = is_array($core) ? (string)($core['date'] ?? '') : '';
    if ($core === null || $coreDate === '') {
        $checks[] = [
            'id' => 'core.age',
            'group' => 'Инфраструктура',
            'label' => 'Дата сборки ядра известна',
            'value' => 'нет данных: SM_VERSION_DATE не определён',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'константа SM_VERSION_DATE не определена, а bitrix/modules/main/classes/general/version.php не прочитан',
        ];
    } else {
        $coreDays = (int)($core['age_days'] ?? 0);
        $checks[] = [
            'id' => 'core.age',
            'group' => 'Инфраструктура',
            'label' => 'Ядро обновлялось за последние полгода',
            'value' => (string)($core['version'] ?? '') . ' от ' . $coreDate . ': ' . $coreDays . ' дн.',
            'ok' => $coreDays <= 180,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Ядро давно не обновлялось',
                'object' => 'bitrix/modules/main/classes/general/version.php',
                'evidence' => 'SM_VERSION_DATE = ' . $coreDate . ' (' . $coreDays . ' дней назад)',
                'recommendation' => 'Обновить ядро и модули через Marketplace → Обновление платформы. Устаревшее ядро — известные уязвимости и несовместимость с новыми версиями PHP.',
                'recheck' => 'Админка → Marketplace → Обновление платформы',
            ],
        ];
    }

    // Веб-настройки PHP: OPcache, display_errors, сессии. В CLI-сборе их нет
    // (php.ini и SAPI веб-процесса могут отличаться) — честный no_data.
    $webReason = '';
    if ($phpProcess === null) {
        $webReason = 'раздел php отсутствует в runtime.json';
    } elseif (empty($phpProcess['is_web'])) {
        $webReason = 'снимок собран из CLI (' . (string)($phpProcess['sapi'] ?? 'cli') . '): настройки веб-процесса не определены';
    }

    if ($webReason !== '' || !array_key_exists('display_errors', $phpProcess ?? [])) {
        $reason = $webReason !== '' ? $webReason : 'настройки веб-процесса не собраны (обновите export-runtime.php)';
        $checks[] = [
            'id' => 'php.display_errors',
            'group' => 'Инфраструктура',
            'label' => 'display_errors на сайте выключен',
            'value' => 'нет данных: ' . $reason,
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => $reason,
        ];
    } else {
        $raw = (string)$phpProcess['display_errors'];
        $on = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
        $checks[] = [
            'id' => 'php.display_errors',
            'group' => 'Инфраструктура',
            'label' => 'display_errors на сайте выключен',
            'value' => 'display_errors = ' . ($raw !== '' ? $raw : 'пусто'),
            'ok' => !$on,
            'severity' => 'warning',
            'finding' => $on ? [
                'title' => 'На сайте включён display_errors',
                'object' => 'PHP ' . (string)($phpProcess['sapi'] ?? 'веб-процесс'),
                'evidence' => 'display_errors = ' . $raw,
                'recommendation' => 'Выключить display_errors на проде (display_errors=Off) и включить log_errors=On: иначе ошибки PHP видят посетители и это раскрывает пути и SQL.',
                'recheck' => 'phpinfo() на сайте: display_errors = Off',
            ] : null,
        ];
    }

    if ($webReason !== '' || !is_array($phpProcess['opcache'] ?? null)) {
        $reason = $webReason !== '' ? $webReason : 'раздел php.opcache не собран (обновите export-runtime.php)';
        $checks[] = [
            'id' => 'php.opcache',
            'group' => 'Инфраструктура',
            'label' => 'OPcache включён в веб-процессе',
            'value' => 'нет данных: ' . $reason,
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => $reason,
        ];
    } else {
        $opcache = $phpProcess['opcache'];
        $available = !empty($opcache['available']);
        $enabled = !empty($opcache['enabled']);
        $ok = $available && $enabled;
        $value = $available
            ? ($enabled ? 'включён' : 'выключен')
            : 'расширение недоступно';
        if (isset($opcache['memory_used_bytes'])) {
            $value .= ', память ' . elv_report_size((int)$opcache['memory_used_bytes']);
            if (isset($opcache['memory_free_bytes'])) {
                $value .= ' (' . elv_report_size((int)$opcache['memory_free_bytes']) . ' свободно)';
            }
        }
        if (isset($opcache['hit_rate'])) {
            $value .= ', попаданий ' . (float)$opcache['hit_rate'] . '%';
        }
        $checks[] = [
            'id' => 'php.opcache',
            'group' => 'Инфраструктура',
            'label' => 'OPcache включён в веб-процессе',
            'value' => $value,
            'ok' => $ok,
            'severity' => 'warning',
            'finding' => $ok ? null : [
                'title' => $available ? 'OPcache выключен' : 'OPcache недоступен',
                'object' => 'PHP ' . (string)($phpProcess['sapi'] ?? 'веб-процесс'),
                'evidence' => 'opcache.available = ' . ($available ? 'true' : 'false')
                    . ', opcache.enabled = ' . ($enabled ? 'true' : 'false'),
                'recommendation' => 'Установить и включить Zend OPcache (opcache.enable=1) для веб-процесса: без кеша байткода каждый запрос заново компилирует PHP-файлы ядра и модулей.',
                'recheck' => 'phpinfo() на сайте: раздел OPcache',
            ],
        ];
    }

    if ($webReason !== '' || !is_array($phpProcess['session'] ?? null)) {
        $reason = $webReason !== '' ? $webReason : 'раздел php.session не собран (обновите export-runtime.php)';
        $checks[] = [
            'id' => 'php.session',
            'group' => 'Инфраструктура',
            'label' => 'Cookie сессии защищены',
            'value' => 'нет данных: ' . $reason,
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => $reason,
        ];
    } else {
        $session = $phpProcess['session'];
        $httpOnly = !empty($session['cookie_httponly']);
        $onlyCookies = !empty($session['use_only_cookies']);
        $strict = !empty($session['use_strict_mode']);
        $secure = !empty($session['cookie_secure']);
        $ok = $httpOnly && $onlyCookies;
        $value = 'httponly=' . ($httpOnly ? 'да' : 'нет')
            . ', use_only_cookies=' . ($onlyCookies ? 'да' : 'нет')
            . ', strict_mode=' . ($strict ? 'да' : 'нет')
            . ', secure=' . ($secure ? 'да' : 'нет');
        $checks[] = [
            'id' => 'php.session',
            'group' => 'Инфраструктура',
            'label' => 'Cookie сессии защищены',
            'value' => $value,
            'ok' => $ok,
            'severity' => 'warning',
            'finding' => $ok ? null : [
                'title' => 'Небезопасные настройки сессии PHP',
                'object' => 'session.*',
                'evidence' => $value,
                'recommendation' => 'Включить session.cookie_httponly=1 и session.use_only_cookies=1 (по HTTPS — ещё session.cookie_secure=1): иначе cookie сессии доступна скриптам и может уйти по незащищённому каналу.',
                'recheck' => 'phpinfo() на сайте: session.cookie_httponly, session.use_only_cookies',
            ],
        ];
    }

    // Хеши ключевых файлов ядра: сняты в runtime.core.hashes.
    $coreHashes = is_array($core['hashes'] ?? null) ? $core['hashes'] : null;
    if ($coreHashes === null || !is_array($coreHashes['files'] ?? null)) {
        $checks[] = [
            'id' => 'core.hashes',
            'group' => 'Инфраструктура',
            'label' => 'Хеши ключевых файлов ядра сняты',
            'value' => 'нет данных: раздел core.hashes отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела core.hashes',
        ];
    } else {
        $hashFiles = $coreHashes['files'];
        $collected = count($hashFiles);
        if ($collected === 0) {
            $checks[] = [
                'id' => 'core.hashes',
                'group' => 'Инфраструктура',
                'label' => 'Хеши ключевых файлов ядра сняты',
                'value' => 'нет данных: ключевые файлы ядра не найдены в docroot',
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => 'не найден ни один из ключевых файлов bitrix/modules/main/',
            ];
        } else {
            $missing = is_array($coreHashes['missing'] ?? null) ? $coreHashes['missing'] : [];
            $checks[] = [
                'id' => 'core.hashes',
                'group' => 'Инфраструктура',
                'label' => 'Хеши ключевых файлов ядра сняты',
                'value' => 'файлов с хешем: ' . $collected
                    . ($missing !== [] ? ', не найдено: ' . count($missing) : ''),
                'ok' => true,
                'severity' => 'info',
            ];
        }
    }

    return $checks;
}
