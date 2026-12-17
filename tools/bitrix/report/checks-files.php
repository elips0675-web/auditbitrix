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
                'recommendation' => 'Не закрывайте весь /bitrix/ общим запретом: оттуда работают админка, JS/CSS и служебные обработчики. Точечно закройте только служебные подкаталоги, которым не нужен прямой доступ (например, резервные копии и внутренние хранилища), не затрагивая админку, JS/CSS и обработчики. Обязательно проверьте результат на тестовом стенде: откройте сайт, админку и публичные формы.',
                'recheck' => 'Проверить на тестовом стенде: сайт, админка и публичные формы работают; закрытые служебные подкаталоги отдают 403.',
            ],
        ];
    }

    // Гигиена живого дерева: права 777, дампы/архивы в корне, кеш, диск.
    $hygiene = is_array($runtime['tree']['hygiene'] ?? null) ? $runtime['tree']['hygiene'] : null;
    if ($hygiene === null) {
        foreach ([
            ['tree.world_writable', 'В корне и штатных каталогах нет прав 777'],
            ['tree.dumps', 'В корне сайта нет дампов и архивов'],
            ['tree.cache_size', 'Размеры каталогов кеша'],
            ['tree.disk_free', 'На диске достаточно свободного места'],
        ] as [$id, $label]) {
            $checks[] = [
                'id' => $id,
                'group' => 'Файлы и веб-сервер',
                'label' => $label,
                'value' => 'нет данных: раздел tree.hygiene отсутствует',
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => 'снимок собран инструментами без раздела tree.hygiene (обновите export-runtime.php)',
            ];
        }
    } else {
        $worldWritable = is_array($hygiene['world_writable'] ?? null) ? $hygiene['world_writable'] : [];
        $wwTruncated = !empty($hygiene['world_writable_truncated']);
        $checks[] = [
            'id' => 'tree.world_writable',
            'group' => 'Файлы и веб-сервер',
            'label' => 'В корне и штатных каталогах нет прав 777',
            'value' => $worldWritable === []
                ? 'не найдено'
                : count($worldWritable) . ' шт.' . ($wwTruncated ? ' (список частичный)' : '')
                    . ': ' . implode(', ', array_slice($worldWritable, 0, 5)),
            'ok' => $worldWritable === [],
            'severity' => 'warning',
            'finding' => $worldWritable === [] ? null : [
                'title' => 'Есть файлы или каталоги с правом записи для всех',
                'object' => (string)($worldWritable[0] ?? ''),
                'evidence' => 'world-writable: ' . implode(', ', array_slice($worldWritable, 0, 10)),
                'recommendation' => 'Исправить права (chmod 755 для каталогов, 644 для файлов) и убрать запись для others: иначе любой процесс или пользователь может подменить файл сайта.',
                'recheck' => 'find . -maxdepth 2 -perm -0002 -ls',
            ],
        ];

        $dumps = is_array($hygiene['dumps'] ?? null) ? $hygiene['dumps'] : [];
        $dumpNames = [];
        foreach ($dumps as $dump) {
            if (is_array($dump)) {
                $dumpNames[] = (string)($dump['name'] ?? '');
            }
        }
        $checks[] = [
            'id' => 'tree.dumps',
            'group' => 'Файлы и веб-сервер',
            'label' => 'В корне сайта нет дампов и архивов',
            'value' => $dumps === []
                ? 'не найдено'
                : count($dumps) . ' шт.: ' . implode(', ', array_slice($dumpNames, 0, 5)),
            'ok' => $dumps === [],
            'severity' => 'warning',
            'finding' => $dumps === [] ? null : [
                'title' => 'В веб-корне лежат дампы или архивы',
                'object' => (string)($dumpNames[0] ?? ''),
                'evidence' => 'файлы в корне: ' . implode(', ', array_slice($dumpNames, 0, 10)),
                'recommendation' => 'Перенести дампы и архивы за пределы веб-корня или удалить: дамп базы в корне сайта доступен по прямому адресу и содержит данные пользователей.',
                'recheck' => 'ls -la DOCUMENT_ROOT | grep -Ei "\\.(sql|zip|tar|gz|rar|7z|bak)$"',
            ],
        ];

        $cache = is_array($hygiene['cache'] ?? null) ? $hygiene['cache'] : [];
        if ($cache === []) {
            $checks[] = [
                'id' => 'tree.cache_size',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Размеры каталогов кеша',
                'value' => 'нет данных: штатные каталоги кеша не найдены',
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => 'каталоги bitrix/cache, local/cache и другие отсутствуют в docroot',
            ];
        } else {
            $cacheParts = [];
            foreach ($cache as $dir => $info) {
                if (!is_array($info)) {
                    continue;
                }
                $cacheParts[] = (string)$dir . ' ' . elv_report_size((int)($info['bytes'] ?? 0))
                    . ' (' . (int)($info['files'] ?? 0) . ' файлов'
                    . (!empty($info['truncated']) ? ', обход ограничен' : '') . ')';
            }
            $checks[] = [
                'id' => 'tree.cache_size',
                'group' => 'Файлы и веб-сервер',
                'label' => 'Размеры каталогов кеша',
                'value' => elv_report_size((int)($hygiene['cache_total_bytes'] ?? 0))
                    . ' всего: ' . implode(', ', array_slice($cacheParts, 0, 4)),
                'ok' => true,
                'severity' => 'info',
            ];
        }

        $free = $hygiene['disk_free_bytes'] ?? null;
        $percent = $hygiene['disk_free_percent'] ?? null;
        if ($free === null || $percent === null) {
            $checks[] = [
                'id' => 'tree.disk_free',
                'group' => 'Файлы и веб-сервер',
                'label' => 'На диске достаточно свободного места',
                'value' => 'нет данных: disk_free_space() не вернул значение',
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => 'функция disk_free_space() недоступна или вернула false',
            ];
        } else {
            $ok = (float)$percent >= 10.0 && (int)$free >= 512 * 1024 * 1024;
            $checks[] = [
                'id' => 'tree.disk_free',
                'group' => 'Файлы и веб-сервер',
                'label' => 'На диске достаточно свободного места',
                'value' => 'свободно ' . elv_report_size((int)$free) . ' (' . (float)$percent . '%)',
                'ok' => $ok,
                'severity' => 'warning',
                'finding' => $ok ? null : [
                    'title' => 'На диске заканчивается место',
                    'object' => 'DOCUMENT_ROOT',
                    'evidence' => 'свободно ' . elv_report_size((int)$free) . ' (' . (float)$percent . '%)',
                    'recommendation' => 'Освободить место или расширить диск: при заполнении диска перестают работать загрузка файлов, кеш и резервные копии.',
                    'recheck' => 'df -h',
                ],
            ];
        }
    }

    return $checks;
}
