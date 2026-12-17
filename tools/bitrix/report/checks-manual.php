<?php

declare(strict_types=1);

/**
 * Провайдер домена «Не проверялось»: ручные направления аудита.
 *
 *   elv_report_checks_manual(array $ctx): array
 *
 * Это не проверка конфигурации, а честная граница отчёта: без серверных
 * фактов сервер, тюнинг БД, бэкапы, интеграции и нагрузка остаются ручными
 * (пять записей со статусом `not_checked`). Если в снимке есть валидный
 * `data/server.json`, проверки `server`/`db`/`backup` получают реальный
 * статус по фактам (`elv_server_manual_updates`), а интеграции и нагрузка
 * остаются `not_checked`.
 */

require_once __DIR__ . '/checks-server.php';

function elv_report_checks_manual(array $ctx): array
{
    $state = is_array($ctx['server_state'] ?? null)
        ? $ctx['server_state']
        : elv_report_server_load((string)($ctx['dir'] ?? ''));
    $server = !empty($state['valid']) && is_array($state['data'] ?? null) ? $state['data'] : null;
    $runtime = is_array($ctx['runtime'] ?? null) ? $ctx['runtime'] : null;
    $updates = $server !== null ? elv_server_manual_updates($server, $runtime) : [];

    $checks = [];
    foreach ([
        ['server', 'Сервер и ОС', 'SSH, PHP-FPM pool, OPcache, fail2ban, AIDE/SELinux, права на сервере'],
        ['db', 'База данных', 'тюнинг MySQL, медленные запросы, репликация'],
        ['backup', 'Резервные копии', 'наличие копий и проверка восстановления'],
        ['integrations', 'Интеграции', 'обмен с 1С, платёжные шлюзы, доставки, Битрикс24'],
        ['load', 'Нагрузка', 'поведение под RPS, Core Web Vitals'],
    ] as [$skipId, $skipLabel, $skipReason]) {
        $status = 'not_checked';
        $value = $skipReason;
        $reason = '';
        if ($server !== null) {
            if ($skipId === 'server') {
                $parts = [];
                $statuses = [];
                foreach ([
                    'ssh' => 'SSH: ',
                    'php-fpm' => 'PHP-FPM: ',
                    'perms' => 'Права: ',
                    'cron' => 'Cron: ',
                ] as $partKey => $prefix) {
                    if (!isset($updates[$partKey])) {
                        continue;
                    }
                    $partWhy = trim((string)($updates[$partKey]['why'] ?? ''));
                    if ($partWhy !== '') {
                        $parts[] = $prefix . $partWhy;
                    }
                    $statuses[] = (string)($updates[$partKey]['status'] ?? '');
                }
                if ($statuses !== []) {
                    if (in_array('warning', $statuses, true) || in_array('critical', $statuses, true)) {
                        $status = in_array('critical', $statuses, true) ? 'critical' : 'warning';
                    } elseif (in_array('pass', $statuses, true)) {
                        $status = 'pass';
                    } elseif (in_array('info', $statuses, true)) {
                        $status = 'info';
                    } else {
                        $status = 'not_applicable';
                    }
                    $value = implode('; ', $parts);
                    $reason = $status === 'not_checked' ? $value : '';
                }
            } elseif ($skipId === 'db' && isset($updates['mysql'])) {
                $status = (string)($updates['mysql']['status'] ?? 'not_checked');
                $why = trim((string)($updates['mysql']['why'] ?? ''));
                if ($why !== '') {
                    $value = $why;
                }
            } elseif ($skipId === 'backup' && isset($updates['backup'])) {
                $status = (string)($updates['backup']['status'] ?? 'not_checked');
                if ($status === 'manual') {
                    $status = 'info';
                }
                $value = trim((string)($updates['backup']['value'] ?? ''));
                if ($value === '') {
                    $value = trim((string)($updates['backup']['why'] ?? ''));
                }
                if ($value === '') {
                    $value = $skipReason;
                }
            }
        }
        $checks[] = [
            'id' => 'not_checked.' . $skipId,
            'group' => 'Не проверялось',
            'label' => $skipLabel,
            'value' => $value,
            'ok' => $status === 'pass',
            'severity' => 'info',
            'status' => $status,
            'reason' => $reason,
        ];
    }

    return $checks;
}
