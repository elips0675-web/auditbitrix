<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Файлы и веб-сервер»: .htaccess, upload и PHP
 * в медиакаталоге.
 *
 *   elv_report_checks_files(array $ctx): array
 */

function elv_report_checks_files(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['htaccess'] ?? null)) {
        $ht = $runtime['htaccess'];
        $root = is_array($ht['root'] ?? null) ? $ht['root'] : [];
        $upload = is_array($ht['upload'] ?? null) ? $ht['upload'] : [];
        $bitrixHt = is_array($ht['bitrix'] ?? null) ? $ht['bitrix'] : [];

        $rootPresent = !empty($root['present']);
        $checks[] = [
            'id' => 'htaccess.root',
            'group' => 'Файлы и веб-сервер',
            'label' => 'Корневой .htaccess',
            'value' => $rootPresent ? ((int)($root['bytes'] ?? 0) . ' байт') : 'нет',
            'ok' => $rootPresent,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Нет корневого .htaccess',
                'object' => '/.htaccess',
                'evidence' => 'htaccess.root.present = false',
                'recommendation' => 'Вернуть штатный .htaccess Битрикса (ЧПУ, запреты, кеш). На nginx его роль выполняет конфиг сервера — тогда проверьте правила там.',
                'recheck' => 'Открыть /.htaccess',
            ],
        ];
        if ($rootPresent) {
            $rules = (int)($root['rewrite_rules'] ?? 0);
            $checks[] = [
                'id' => 'htaccess.root_rewrite',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Правила RewriteRule в корне',
                'value' => $rules . ' шт.',
                'ok' => $rules > 0,
                'severity' => 'warning',
                'finding' => [
                    'title' => 'В .htaccess нет правил RewriteRule',
                    'object' => '/.htaccess',
                    'evidence' => 'rewrite_rules = 0',
                    'recommendation' => 'Без правил не работают ЧПУ и urlrewrite.php. Взять штатный .htaccess из дистрибутива.',
                    'recheck' => 'Открыть любую ЧПУ-страницу',
                ],
            ];
            $noIndex = !empty($root['no_indexes']);
            $checks[] = [
                'id' => 'htaccess.no_indexes',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Листинг каталогов запрещён',
                'value' => $noIndex ? 'Options -Indexes' : 'нет',
                'ok' => $noIndex,
                'severity' => 'info',
                'finding' => [
                    'title' => 'Каталоги можно листать',
                    'object' => '/.htaccess',
                    'evidence' => 'no_indexes = false',
                    'recommendation' => 'Добавить Options -Indexes.',
                    'recheck' => 'Открыть каталог без index-файла',
                ],
            ];
            $httpsRedirect = !empty($root['https_redirect']);
            $checks[] = [
                'id' => 'htaccess.https_redirect',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Редирект на HTTPS в .htaccess',
                'value' => $httpsRedirect ? 'да' : 'нет',
                'ok' => $httpsRedirect,
                'severity' => 'info',
                'finding' => [
                    'title' => 'В .htaccess нет редиректа на HTTPS',
                    'object' => '/.htaccess',
                    'evidence' => 'https_redirect = false',
                    'recommendation' => 'Если HTTPS уже обязателен, редирект может быть на nginx — проверьте, что HTTP не отдаёт сайт напрямую.',
                    'recheck' => 'Открыть http:// без S',
                ],
            ];
            $limitBody = !empty($root['limit_request_body']);
            $checks[] = [
                'id' => 'htaccess.limit_request_body',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Ограничен размер запроса',
                'value' => $limitBody ? 'да' : 'нет',
                'ok' => $limitBody,
                'severity' => 'info',
                'finding' => [
                    'title' => 'Нет LimitRequestBody',
                    'object' => '/.htaccess',
                    'evidence' => 'limit_request_body = false',
                    'recommendation' => 'Ограничить размер тела запроса (например, 10–20 МБ), чтобы не принимать гигантские загрузки.',
                    'recheck' => '/.htaccess',
                ],
            ];
        }

        $uploadPresent = !empty($upload['present']);
        $checks[] = [
            'id' => 'htaccess.upload',
            'group' => 'Файлы и веб-сервер',
            'label' => 'upload/.htaccess существует',
            'value' => $uploadPresent ? 'да' : 'нет',
            'ok' => $uploadPresent,
            'severity' => 'critical',
            'finding' => [
                'title' => 'Каталог upload без .htaccess',
                'object' => '/upload/.htaccess',
                'evidence' => 'htaccess.upload.present = false',
                'recommendation' => 'Закрыть исполнение PHP в upload: SetHandler text/plain, php_flag engine off (как в штатном файле).',
                'recheck' => 'Положить тестовый .php в /upload/ и открыть его',
            ],
        ];
        if ($uploadPresent) {
            $phpOff = !empty($upload['php_disabled']);
            $checks[] = [
                'id' => 'htaccess.upload_php',
                'group' => 'Файлы и веб-сервер',
                'label' => 'PHP в upload не исполняется',
                'value' => $phpOff ? 'запрещён' : 'разрешён',
                'ok' => $phpOff,
                'severity' => 'critical',
                'finding' => [
                    'title' => 'В upload исполняется PHP',
                    'object' => '/upload/.htaccess',
                    'evidence' => 'php_disabled = false',
                    'recommendation' => 'Вернуть штатный upload/.htaccess: SetHandler text/plain и php_flag engine off.',
                    'recheck' => 'Загрузить .php в медиабиблиотеку и открыть ссылку',
                ],
            ];
        }
        // Живое дерево upload: сам снимок каталог не копирует, поэтому
        // исполняемый/загруженный код проверяем по данным runtime.json.
        if (is_array($runtime['upload'] ?? null)) {
            $uploadPhp = $runtime['upload'];
            $phpCount = (int)($uploadPhp['count'] ?? 0);
            $phpSamples = is_array($uploadPhp['php'] ?? null) ? $uploadPhp['php'] : [];
            $sampleText = $phpSamples === [] ? '' : '; например: ' . implode(', ', array_slice($phpSamples, 0, 5));
            $checks[] = [
                'id' => 'upload.php_files',
                'group' => 'Файлы и веб-сервер',
                'label' => 'В upload нет PHP-файлов',
                'value' => $phpCount === 0
                    ? 'нет'
                    : $phpCount . ' шт.' . (!empty($uploadPhp['truncated']) ? ' (список частичный)' : ''),
                'ok' => $phpCount === 0,
                'severity' => 'warning',
                'finding' => [
                    'title' => 'В upload лежат PHP-файлы',
                    'object' => '/upload/',
                    'evidence' => 'upload.php count = ' . $phpCount . $sampleText,
                    'recommendation' => 'Удалить PHP-файлы из upload: там только медиа. Проверить журнал доступа — загрузка кода в медиакаталог типовой след взлома.',
                    'recheck' => 'Найти в /upload/ файлы *.php',
                ],
            ];
        }
        $bitrixPresent = !empty($bitrixHt['present']);
        $checks[] = [
            'id' => 'htaccess.bitrix',
            'group' => 'Файлы и веб-сервер',
            'label' => 'bitrix/.htaccess закрывает служебный каталог',
            'value' => $bitrixPresent ? 'да' : 'нет',
            'ok' => $bitrixPresent,
            'severity' => 'info',
            'finding' => [
                'title' => 'Нет bitrix/.htaccess',
                'object' => '/bitrix/.htaccess',
                'evidence' => 'htaccess.bitrix.present = false',
                'recommendation' => 'Закрыть прямой доступ к служебным скриптам (deny from all), если веб-сервер это позволяет.',
                'recheck' => 'Открыть /bitrix/',
            ],
        ];
    }

    return $checks;
}
