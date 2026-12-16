<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Кеш»: объединение CSS и JS.
 *
 *   elv_report_checks_cache(array $ctx): array
 */

function elv_report_checks_cache(array $ctx): array
{
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    if ($runtime !== null && is_array($runtime['cache'] ?? null)) {
        foreach (['optimize_css_files' => 'CSS', 'optimize_js_files' => 'JS'] as $key => $label) {
            $value = $runtime['cache'][$key] ?? null;
            $checks[] = [
                'id' => 'cache.' . $key,
                'group' => 'Кеш',
                'label' => 'Объединение ' . $label . ' включено',
                'value' => $value === null ? 'не задано' : (string)$value,
                'ok' => $value === 'Y',
                'severity' => 'info',
                'finding' => [
                    'title' => 'Объединение ' . $label . ' выключено',
                    'object' => 'Настройки → Кеш → ' . $key,
                    'evidence' => $key . ' = ' . ($value === null ? 'null' : (string)$value),
                    'recommendation' => 'Включить объединение файлов: меньше запросов, выше скорость.',
                    'recheck' => 'Настройки → Кеш',
                ],
            ];
        }
    }

    return $checks;
}
