<?php

declare(strict_types=1);

/**
 * Провайдер домена «Не проверялось»: ручные направления аудита.
 *
 *   elv_report_checks_manual(array $ctx): array
 *
 * Это не проверка конфигурации, а честная граница отчёта: сервер, тюнинг БД,
 * бэкапы, интеграции и нагрузка остаются ручными. Пять записей со статусом
 * `not_checked`; причина — что именно делает человек.
 */

function elv_report_checks_manual(array $ctx): array
{
    $checks = [];
    foreach ([
        ['server', 'Сервер и ОС', 'SSH, PHP-FPM pool, OPcache, fail2ban, AIDE/SELinux, права на сервере'],
        ['db', 'База данных', 'тюнинг MySQL, медленные запросы, репликация'],
        ['backup', 'Резервные копии', 'наличие копий и проверка восстановления'],
        ['integrations', 'Интеграции', 'обмен с 1С, платёжные шлюзы, доставки, Битрикс24'],
        ['load', 'Нагрузка', 'поведение под RPS, Core Web Vitals'],
    ] as [$skipId, $skipLabel, $skipReason]) {
        $checks[] = [
            'id' => 'not_checked.' . $skipId,
            'group' => 'Не проверялось',
            'label' => $skipLabel,
            'value' => $skipReason,
            'ok' => false,
            'severity' => 'info',
            'status' => 'not_checked',
        ];
    }

    return $checks;
}
