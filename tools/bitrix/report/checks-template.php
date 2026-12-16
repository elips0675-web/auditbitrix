<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Шаблон»: активный шаблон сайта есть в снимке.
 *
 *   elv_report_checks_template(array $ctx): array
 *
 * `active_template` считает `elv_report_build()`: то же значение уходит в
 * сводку `findings.json`, поэтому второй раз разбирать `runtime.sites` здесь
 * нельзя — два источника разойдутся.
 */

function elv_report_checks_template(array $ctx): array
{
    $activeTemplate = $ctx['active_template'] ?? null;
    if (!is_string($activeTemplate) || $activeTemplate === '') {
        $activeTemplate = null;
    }
    $dir = (string)($ctx['dir'] ?? '');
    $templateDirs = [
        $dir . '/code/local/templates/' . (string)$activeTemplate,
        $dir . '/code/bitrix/templates/' . (string)$activeTemplate,
    ];
    $templateFound = false;
    foreach ($templateDirs as $templateDir) {
        if (is_dir($templateDir)) {
            $templateFound = true;
        }
    }

    return [[
        'id' => 'template.active',
        'group' => 'Шаблон',
        'label' => 'Активный шаблон найден в снимке',
        'value' => $activeTemplate === null ? 'не определён' : $activeTemplate,
        'ok' => $activeTemplate !== null && ($templateFound || in_array($activeTemplate, ['.default', 'bitrix24', 'landing24'], true)),
        'severity' => 'warning',
        'finding' => [
            'title' => 'Шаблон из БД не найден в коде',
            'object' => 'local/templates/' . (string)$activeTemplate,
            'evidence' => 'active_template = ' . (string)$activeTemplate . '; каталог в снимке отсутствует',
            'recommendation' => 'Проверить, что шаблон не системный и действительно лежит в проекте; иначе сайт отдаёт другой шаблон.',
            'recheck' => 'Настройки → Сайты → Шаблон',
        ],
    ]];
}
