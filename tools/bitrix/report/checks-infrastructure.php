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

    return $checks;
}
