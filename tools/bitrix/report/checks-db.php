<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «База данных»: DDL, размеры, очередь писем и
 * администраторы.
 *
 *   elv_report_checks_db(array $ctx): array
 *
 * DDL приходит текстом (`ddl`), агрегаты — из `runtime.db`. Снимок содержит
 * только агрегаты, никаких логинов и строк пользователей: admin-проверка
 * оперирует ID и датами входа.
 */

function elv_report_checks_db(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $ddl = $ctx['ddl'] ?? null;
    $counts = is_array($ctx['counts'] ?? null) ? $ctx['counts'] : [];
    $checks = [];
    $dbTables = (int)($counts['db_tables'] ?? 0);

    if ($ddl === null) {
        $checks[] = [
            'id' => 'db.schema',
            'group' => 'База данных',
            'label' => 'DDL-схема снята',
            'value' => 'нет: снимок собран с --skip-db',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
        ];
    } else {
        $checks[] = [
            'id' => 'db.tables',
            'group' => 'База данных',
            'label' => 'Таблицы в DDL',
            'value' => $dbTables . ' шт.',
            'ok' => $dbTables > 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'В DDL нет таблиц',
                'object' => 'db_schema.sql',
                'evidence' => 'CREATE TABLE = ' . $dbTables,
                'recommendation' => 'Переснять схему: без неё ИИ не увидит структуру проекта.',
                'recheck' => 'Открыть db_schema.sql',
            ],
        ];
        $myisam = [];
        if (preg_match_all('/CREATE TABLE\s+`?([A-Za-z0-9_$]+)`?[^;]*?ENGINE\s*=\s*MyISAM/is', $ddl, $mm)) {
            $myisam = array_values(array_unique($mm[1]));
        }
        $myisamCount = count($myisam);
        $checks[] = [
            'id' => 'db.engine_myisam',
            'group' => 'База данных',
            'label' => 'Таблицы на InnoDB',
            'value' => $myisamCount === 0 ? 'все InnoDB' : 'MyISAM: ' . $myisamCount,
            'ok' => $myisamCount === 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Есть таблицы MyISAM',
                'object' => 'db_schema.sql',
                'evidence' => 'ENGINE=MyISAM: ' . $myisamCount
                    . ($myisam === [] ? '' : ' (' . implode(', ', array_slice($myisam, 0, 5)) . ')'),
                'recommendation' => 'Перевести таблицы на InnoDB: MyISAM не умеет транзакции, блокирует таблицу целиком и теряет данные после сбоя. Перед сменой проверить FULLTEXT-индексы.',
                'recheck' => 'SHOW TABLE STATUS WHERE Engine = \'MyISAM\'',
            ],
        ];
        $hasInsert = stripos($ddl, 'INSERT INTO') !== false;
        $checks[] = [
            'id' => 'db.no_data',
            'group' => 'База данных',
            'label' => 'В DDL нет данных',
            'value' => $hasInsert ? 'есть INSERT INTO' : 'да',
            'ok' => !$hasInsert,
            'severity' => 'critical',
            'finding' => [
                'title' => 'В схеме БД есть INSERT INTO',
                'object' => 'db_schema.sql',
                'evidence' => 'найден INSERT INTO',
                'recommendation' => 'Снять только структуру (--no-data). Данные в снимок не выгружаются.',
                'recheck' => 'grep INSERT INTO db_schema.sql',
            ],
        ];
    }

    $variablesChecks = static function (?array $vars, string $missingReason): array {
        $out = [];
        $ids = [
            ['db.innodb_buffer', 'Буфер InnoDB настроен'],
            ['db.slow_log', 'Медленные запросы логируются'],
        ];
        if ($vars === null) {
            foreach ($ids as [$id, $label]) {
                $out[] = [
                    'id' => $id,
                    'group' => 'База данных',
                    'label' => $label,
                    'value' => 'нет данных: ' . $missingReason,
                    'ok' => false,
                    'severity' => 'info',
                    'status' => 'no_data',
                    'reason' => $missingReason,
                ];
            }

            return $out;
        }
        if (empty($vars['available'])) {
            $reason = (string)($vars['error'] ?? 'SHOW VARIABLES не выполнен');
            foreach ($ids as [$id, $label]) {
                $out[] = [
                    'id' => $id,
                    'group' => 'База данных',
                    'label' => $label,
                    'value' => 'нет данных: SHOW VARIABLES недоступен',
                    'ok' => false,
                    'severity' => 'info',
                    'status' => 'no_data',
                    'reason' => $reason,
                ];
            }

            return $out;
        }
        $pool = isset($vars['innodb_buffer_pool_bytes']) && $vars['innodb_buffer_pool_bytes'] !== null
            ? (int)$vars['innodb_buffer_pool_bytes']
            : null;
        $key = isset($vars['key_buffer_bytes']) && $vars['key_buffer_bytes'] !== null
            ? (int)$vars['key_buffer_bytes']
            : null;
        if ($pool === null) {
            $reason = 'переменная innodb_buffer_pool_size не найдена в SHOW VARIABLES';
            $out[] = [
                'id' => 'db.innodb_buffer',
                'group' => 'База данных',
                'label' => 'Буфер InnoDB настроен',
                'value' => 'нет данных: ' . $reason,
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => $reason,
            ];
        } else {
            $ok = $pool >= 64 * 1024 * 1024;
            $value = 'InnoDB buffer pool ' . elv_report_size($pool)
                . ($key !== null ? ', key_buffer ' . elv_report_size($key) : '');
            $out[] = [
                'id' => 'db.innodb_buffer',
                'group' => 'База данных',
                'label' => 'Буфер InnoDB не меньше 64 МБ',
                'value' => $value,
                'ok' => $ok,
                'severity' => 'warning',
                'finding' => $ok ? null : [
                    'title' => 'Маленький InnoDB buffer pool',
                    'object' => 'MySQL innodb_buffer_pool_size',
                    'evidence' => 'innodb_buffer_pool_size = ' . $pool . ' байт (' . elv_report_size($pool) . ')'
                        . ($key !== null ? ', key_buffer_size = ' . elv_report_size($key) : ''),
                    'recommendation' => 'Увеличить innodb_buffer_pool_size до 64–256 МБ (и выше для крупной базы) в my.cnf: иначе рабочие таблицы InnoDB читаются с диска на каждый запрос.',
                    'recheck' => "SHOW VARIABLES LIKE 'innodb_buffer_pool_size'",
                ],
            ];
        }
        if (!array_key_exists('slow_query_log', $vars) || $vars['slow_query_log'] === null) {
            $reason = 'переменная slow_query_log не найдена в SHOW VARIABLES';
            $out[] = [
                'id' => 'db.slow_log',
                'group' => 'База данных',
                'label' => 'Медленные запросы логируются',
                'value' => 'нет данных: ' . $reason,
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => $reason,
            ];
        } else {
            $on = !empty($vars['slow_query_log']);
            $lqt = $vars['long_query_time'] ?? null;
            $value = 'slow_query_log = ' . ($on ? 'ON' : 'OFF')
                . ($lqt !== null ? ', long_query_time = ' . (float)$lqt . ' с' : '');
            $out[] = [
                'id' => 'db.slow_log',
                'group' => 'База данных',
                'label' => 'Медленные запросы логируются',
                'value' => $value,
                'ok' => $on,
                'severity' => 'warning',
                'finding' => $on ? null : [
                    'title' => 'Slow query log выключен',
                    'object' => 'MySQL slow_query_log',
                    'evidence' => 'slow_query_log = OFF'
                        . ($lqt !== null ? ', long_query_time = ' . (float)$lqt : ''),
                    'recommendation' => 'Включить slow_query_log=1 и long_query_time=2 на время диагностики: без журнала медленных запросов причина тормозов сайта не видна.',
                    'recheck' => "SHOW VARIABLES LIKE 'slow_query_log'",
                ],
            ];
        }

        return $out;
    };

    if ($runtime === null) {
        return array_merge($checks, $variablesChecks(null, 'снимок собран без runtime.json'));
    }

    // База данных по runtime: размеры, очередь писем и администраторы.
    // В снимок попадают только агрегаты; запросы — SELECT.
    $db = is_array($runtime['db'] ?? null) ? $runtime['db'] : [];

    $size = is_array($db['size'] ?? null) ? $db['size'] : null;
    if ($size === null) {
        $checks[] = [
            'id' => 'db.size',
            'group' => 'База данных',
            'label' => 'Размер базы: данные получены',
            'value' => 'нет данных: раздел db.size отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела db',
        ];
    } elseif (empty($size['available'])) {
        $checks[] = [
            'id' => 'db.size',
            'group' => 'База данных',
            'label' => 'Размер базы: данные получены',
            'value' => 'нет данных: information_schema недоступна',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => (string)($size['error'] ?? 'запрос к information_schema не выполнен'),
        ];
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
        $checks[] = [
            'id' => 'db.size',
            'group' => 'База данных',
            'label' => 'Размер базы известен',
            'value' => $value,
            'ok' => true,
            'severity' => 'info',
        ];
    }

    $queue = is_array($db['event_queue'] ?? null) ? $db['event_queue'] : null;
    if ($queue === null) {
        $checks[] = [
            'id' => 'db.event_queue',
            'group' => 'База данных',
            'label' => 'Очередь событий: данные получены',
            'value' => 'нет данных: раздел db.event_queue отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела db',
        ];
    } elseif (empty($queue['present'])) {
        $checks[] = [
            'id' => 'db.event_queue',
            'group' => 'База данных',
            'label' => 'Очередь событий: данные получены',
            'value' => 'нет данных: таблицы b_event нет',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'таблица b_event отсутствует или недоступна',
        ];
    } else {
        $total = (int)($queue['total'] ?? 0);
        $pending = (int)($queue['pending'] ?? 0);
        $stuck = (int)($queue['stuck'] ?? 0);
        $hours = (int)($queue['older_than_hours'] ?? 24);
        $oldest = $queue['oldest_pending'] ?? null;
        $checks[] = [
            'id' => 'db.event_queue',
            'group' => 'База данных',
            'label' => 'Очередь событий не зависла',
            'value' => $stuck === 0
                ? ('в ожидании ' . $pending . ' из ' . $total)
                : ('зависло ' . $stuck . ' из ' . $pending . ', всего ' . $total),
            'ok' => $stuck === 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Очередь событий зависла',
                'object' => 'b_event',
                'evidence' => 'SUCCESS_EXEC = N старше ' . $hours . ' ч: ' . $stuck
                    . ($oldest === null ? '' : '; старейшее с ' . $oldest),
                'recommendation' => 'Проверить агента отправки почты и настройки SMTP: необработанные события означают, что письма (заказы, восстановление пароля) не уходят. После починки запустить агента вручную.',
                'recheck' => 'SELECT COUNT(*) FROM b_event WHERE SUCCESS_EXEC = \'N\'',
            ],
        ];
    }

    $admins = is_array($db['admins'] ?? null) ? $db['admins'] : null;
    if ($admins === null) {
        $checks[] = [
            'id' => 'db.admins_login',
            'group' => 'Безопасность',
            'label' => 'Администраторы: данные получены',
            'value' => 'нет данных: раздел db.admins отсутствует',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => 'снимок собран инструментами без раздела db',
        ];
    } elseif (empty($admins['available'])) {
        $checks[] = [
            'id' => 'db.admins_login',
            'group' => 'Безопасность',
            'label' => 'Администраторы: данные получены',
            'value' => 'нет данных: b_user / b_user_group недоступны',
            'ok' => false,
            'severity' => 'info',
            'status' => 'no_data',
            'reason' => (string)($admins['error'] ?? 'запрос к b_user не выполнен'),
        ];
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
        $checks[] = [
            'id' => 'db.admins_login',
            'group' => 'Безопасность',
            'label' => 'Администраторы входят в панель',
            'value' => $value,
            'ok' => $adminCount > 0 && $never === [] && $stale === [],
            'severity' => $adminSeverity,
            'finding' => [
                'title' => $adminTitle,
                'object' => 'b_user + b_user_group.GROUP_ID = 1',
                'evidence' => implode('; ', $evidence),
                'recommendation' => $adminCount === 0
                    ? 'Назначить активного администратора: без него панель недоступна, а сброс пароля некому подтвердить.'
                    : 'Отключить или понизить права учётным записям администраторов, которыми не пользуются: это лишний вход в панель. Если аккаунт нужен — проверить, что у него включена 2FA.',
                'recheck' => 'Настройки → Пользователи → группа «Администраторы» → дата последнего входа',
            ],
        ];
    }

    $dbVariables = is_array($db['variables'] ?? null) ? $db['variables'] : null;
    $checks = array_merge($checks, $variablesChecks(
        $dbVariables,
        'раздел db.variables отсутствует (обновите export-runtime.php)'
    ));

    return $checks;
}
