<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Снимок»: полнота снимка.
 *
 *   elv_report_checks_snapshot(array $ctx): array
 *
 * Контекст ($ctx) собирает make-report.php: manifest, runtime, ddl, dir,
 * external, counts, runtime_counts. Провайдер ничего не пишет и не читает
 * с диска: только превращает факты контекста в описания проверок
 * (id, group, label, value, ok, severity, finding, status, reason).
 *
 * Новая проверка этого домена добавляется здесь, монолит make-report.php
 * не правится.
 */

function elv_report_checks_snapshot(array $ctx): array
{
    $manifest = is_array($ctx['manifest'] ?? null) ? $ctx['manifest'] : [];
    $runtime = $ctx['runtime'] ?? null;
    $checks = [];

    $files = (int)($manifest['files'] ?? 0);
    $checks[] = [
        'id' => 'snapshot.files',
        'group' => 'Снимок',
        'label' => 'Код проекта собран',
        'value' => $files . ' файлов',
        'ok' => $files > 0,
        'severity' => 'critical',
        'finding' => [
            'title' => 'В снимке нет файлов кода',
            'object' => 'code/',
            'evidence' => 'manifest.files = ' . $files,
            'recommendation' => 'Проверить --docroot и права на чтение local/, bitrix/templates/, корня сайта.',
            'recheck' => 'Открыть file_tree.txt',
        ],
    ];

    $runtimePresent = $runtime !== null;
    $checks[] = [
        'id' => 'snapshot.runtime',
        'group' => 'Снимок',
        'label' => 'Настроечный слой собран',
        'value' => $runtimePresent ? 'да' : 'нет',
        'ok' => $runtimePresent,
        'severity' => 'warning',
        'finding' => [
            'title' => 'Настроечный слой не собран',
            'object' => 'data/runtime.json',
            'evidence' => 'раздел отсутствует',
            'recommendation' => 'Пересобрать без --skip-runtime: без него нет агентов, событий, галок и robots.',
            'recheck' => 'ls data/runtime.json',
        ],
    ];

    foreach (($manifest['warnings'] ?? []) as $warning) {
        if (!is_string($warning) || $warning === '') {
            continue;
        }
        $checks[] = [
            'id' => 'snapshot.warning.' . substr(sha1($warning), 0, 8),
            'group' => 'Снимок',
            'label' => 'Предупреждение сборки',
            'value' => $warning,
            'ok' => false,
            'severity' => 'info',
            'finding' => [
                'title' => 'Предупреждение при сборке',
                'object' => 'manifest.warnings',
                'evidence' => $warning,
                'recommendation' => 'Проверить, не потерялся ли файл или раздел снимка.',
                'recheck' => 'manifest.json → warnings',
            ],
        ];
    }

    return $checks;
}
