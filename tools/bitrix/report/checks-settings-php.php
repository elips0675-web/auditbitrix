<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Настройки PHP»: bitrix/.settings.php и связи БД.
 *
 *   elv_report_checks_settings_php(array $ctx): array
 */

function elv_report_checks_settings_php(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['settings_php'] ?? null)) {
        $sp = $runtime['settings_php'];
        $present = !empty($sp['present']);
        $checks[] = [
            'id' => 'settings_php.present',
            'group' => 'Настройки PHP',
            'label' => 'bitrix/.settings.php найден',
            'value' => $present ? 'да' : 'нет',
            'ok' => $present,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Нет bitrix/.settings.php',
                'object' => '/bitrix/.settings.php',
                'evidence' => 'settings_php.present = false',
                'recommendation' => 'Файл создаётся установщиком; без него часть настроек ядра берётся из dbconn.php или отсутствует.',
                'recheck' => 'Открыть /bitrix/.settings.php',
            ],
        ];
        $safe = is_array($sp['safe_values'] ?? null) ? $sp['safe_values'] : [];
        $debug = !empty($safe['exception_handling.debug']);
        $checks[] = [
            'id' => 'settings_php.debug',
            'group' => 'Настройки PHP',
            'label' => 'Отладка исключений выключена',
            'value' => $debug ? 'включена' : 'выключена',
            'ok' => !$debug,
            'severity' => 'critical',
            'finding' => [
                'title' => 'Включена отладка исключений',
                'object' => 'bitrix/.settings.php → exception_handling.debug',
                'evidence' => 'debug = true',
                'recommendation' => 'Выключить debug на проде: он показывает пути, SQL и стек ошибок посетителю.',
                'recheck' => 'Вызвать ошибку на тестовой странице',
            ],
        ];
        $cookieSecure = !empty($safe['cookies.secure']);
        $https = false;
        foreach (($runtime['security']['checks'] ?? []) as $check) {
            if (($check['key'] ?? '') === 'update_use_https') {
                $https = !empty($check['ok']);
            }
        }
        $checks[] = [
            'id' => 'settings_php.cookies_secure',
            'group' => 'Настройки PHP',
            'label' => 'Cookie только по HTTPS',
            'value' => $cookieSecure ? 'да' : 'нет',
            'ok' => $cookieSecure || !$https,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Cookie не помечены Secure при работе по HTTPS',
                'object' => 'bitrix/.settings.php → cookies',
                'evidence' => 'cookies.secure = false, update_use_https = Y',
                'recommendation' => 'Включить cookies.secure (и http_only), иначе cookie уйдут по HTTP при первой возможности.',
                'recheck' => 'Ответ сервера: Set-Cookie с Secure',
                'effect' => 'Cookie сессии могут уйти по незащищённому HTTP и быть перехвачены: сессия администратора или пользователя окажется под угрозой.',
            ],
        ];
        $remote = false;
        foreach (($sp['connections'] ?? []) as $connection) {
            if (($connection['host'] ?? '') === 'remote') {
                $remote = true;
            }
        }
        $checks[] = [
            'id' => 'settings_php.db_local',
            'group' => 'Настройки PHP',
            'label' => 'БД на том же сервере',
            'value' => $remote ? 'удалённая' : 'локальная',
            'ok' => !$remote,
            'severity' => 'info',
            'finding' => [
                'title' => 'База данных на отдельном сервере',
                'object' => 'bitrix/.settings.php → connections',
                'evidence' => 'host = remote',
                'recommendation' => 'Удалённая БД добавляет сетевую задержку на каждый запрос. Проверьте пинг и кеш; это не дефект, если так задумано.',
                'recheck' => 'Замер TTFB и время запросов',
                'effect' => 'Каждый запрос к базе идёт по сети: страницы отвечают медленнее, а обрыв канала между серверами делает сайт недоступным.',
            ],
        ];
    }

    return $checks;
}
