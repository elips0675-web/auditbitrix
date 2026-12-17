<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Агенты»: включены ли и не падают ли.
 *
 *   elv_report_checks_agents(array $ctx): array
 */

function elv_report_checks_agents(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['agents'] ?? null)) {
        $agents = $runtime['agents'];
        $total = (int)($agents['total'] ?? 0);
        $active = (int)($agents['active'] ?? 0);
        $inactive = max(0, $total - $active);
        $checks[] = [
            'id' => 'agents.inactive',
            'group' => 'Агенты',
            'label' => 'Все агенты включены',
            'value' => $inactive === 0 ? 'да' : ($inactive . ' выключено из ' . $total),
            'ok' => $inactive === 0,
            'severity' => 'info',
            'finding' => [
                'title' => 'Часть агентов выключена',
                'object' => 'b_agent',
                'evidence' => 'активных ' . $active . ' из ' . $total,
                'recommendation' => 'Проверить, что выключенные агенты не нужны: очистка кеша, почта, экспорт.',
                'recheck' => 'Настройки → Агенты',
            ],
        ];
        $retry = 0;
        foreach (($agents['items'] ?? []) as $agent) {
            if ((int)($agent['RETRY_COUNT'] ?? 0) > 0) {
                $retry++;
            }
        }
        $checks[] = [
            'id' => 'agents.retry',
            'group' => 'Агенты',
            'label' => 'Агенты без ошибок выполнения',
            'value' => $retry === 0 ? 'да' : ($retry . ' с RETRY_COUNT > 0'),
            'ok' => $retry === 0,
            'severity' => 'warning',
            'finding' => [
                'title' => 'Агенты падают при выполнении',
                'object' => 'b_agent',
                'evidence' => 'RETRY_COUNT > 0 у ' . $retry . ' агентов',
                'recommendation' => 'Посмотреть журнал и код агента: падение агента тихо ломает рассылки, очистку и экспорт.',
                'recheck' => 'Настройки → Агенты → RETRY_COUNT',
            ],
        ];
        $crontab = $runtime['cache']['agents_use_crontab'] ?? null;
        if ($crontab === null) {
            // null — опции нет в снимке: режим неизвестен, это no_data, а не «агенты на хитах».
            $checks[] = [
                'id' => 'agents.crontab',
                'group' => 'Агенты',
                'label' => 'Агенты выполняются по cron',
                'value' => 'нет данных: agents_use_crontab не задано',
                'ok' => false,
                'severity' => 'info',
                'status' => 'no_data',
                'reason' => 'в снимке нет опции agents_use_crontab (null): обновите export-runtime.php или соберите снимок заново',
            ];
        } else {
            $checks[] = [
                'id' => 'agents.crontab',
                'group' => 'Агенты',
                'label' => 'Агенты выполняются по cron',
                'value' => (string)$crontab,
                'ok' => $crontab === 'Y',
                'severity' => 'info',
                'finding' => [
                    'title' => 'Агенты работают на хитах',
                    'object' => 'Настройки → Агенты → «Выполнять по cron»',
                    'evidence' => 'agents_use_crontab = ' . (string)$crontab,
                    'recommendation' => 'Перевести агентов на cron: иначе часть работы выполняется посетителями и время ответа зависит от зашедшего.',
                    'recheck' => 'Настройки → Агенты',
                ],
            ];
        }
    }

    return $checks;
}
