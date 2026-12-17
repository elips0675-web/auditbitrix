<?php

declare(strict_types=1);

/**
 * Реестр провайдеров проверок отчёта.
 *
 * Проверка домена живёт в отдельном файле `report/checks-*.php` и возвращает
 * список описаний в одном формате:
 *
 *   id, group, label, value, ok, severity, finding, status, reason
 *
 * Это тот же формат, что у `elv_external_checks()`. Монолит
 * `make-report.php` знает только реестр и функцию применения: чтобы добавить
 * проверку в домен, правится файл провайдера, а не `elv_report_build()`.
 *
 * Новый домен: файл `checks-<домен>.php`, функция
 * `elv_report_checks_<домен>(array $ctx): array` и строка в реестре.
 *
 * Контекст `$ctx` собирает `elv_report_build()`:
 *   manifest, runtime, ddl, dir, external, counts, runtime_counts,
 *   active_template (его же получает сводка `findings.json`).
 */

/**
 * Реестр: ключ → файл и функция провайдера.
 *
 * @return array<string,array{file:string,function:string,title:string}>
 */
function elv_report_providers(): array
{
    return [
        'security' => [
            'file' => __DIR__ . '/checks-security.php',
            'function' => 'elv_report_checks_security',
            'title' => 'Безопасность: галки панели',
        ],
        'indexing' => [
            'file' => __DIR__ . '/checks-indexing.php',
            'function' => 'elv_report_checks_indexing',
            'title' => 'Индексация',
        ],
        'files' => [
            'file' => __DIR__ . '/checks-files.php',
            'function' => 'elv_report_checks_files',
            'title' => 'Файлы и веб-сервер',
        ],
        'code' => [
            'file' => __DIR__ . '/checks-code.php',
            'function' => 'elv_report_checks_code',
            'title' => 'Код проекта',
        ],
        'settings_php' => [
            'file' => __DIR__ . '/checks-settings-php.php',
            'function' => 'elv_report_checks_settings_php',
            'title' => 'Настройки PHP',
        ],
        'agents' => [
            'file' => __DIR__ . '/checks-agents.php',
            'function' => 'elv_report_checks_agents',
            'title' => 'Агенты',
        ],
        'events' => [
            'file' => __DIR__ . '/checks-events.php',
            'function' => 'elv_report_checks_events',
            'title' => 'События',
        ],
        'cache' => [
            'file' => __DIR__ . '/checks-cache.php',
            'function' => 'elv_report_checks_cache',
            'title' => 'Кеш',
        ],
        'template' => [
            'file' => __DIR__ . '/checks-template.php',
            'function' => 'elv_report_checks_template',
            'title' => 'Шаблон',
        ],
        'db' => [
            'file' => __DIR__ . '/checks-db.php',
            'function' => 'elv_report_checks_db',
            'title' => 'База данных',
        ],
        'shop' => [
            'file' => __DIR__ . '/checks-shop.php',
            'function' => 'elv_report_checks_shop',
            'title' => 'Магазин',
        ],
        'security_extra' => [
            'file' => __DIR__ . '/checks-security.php',
            'function' => 'elv_report_checks_security_extra',
            'title' => 'Безопасность: счётчики и политика',
        ],
        'snapshot' => [
            'file' => __DIR__ . '/checks-snapshot.php',
            'function' => 'elv_report_checks_snapshot',
            'title' => 'Полнота снимка',
        ],
        'infrastructure' => [
            'file' => __DIR__ . '/checks-infrastructure.php',
            'function' => 'elv_report_checks_infrastructure',
            'title' => 'Инфраструктура',
        ],
        'external' => [
            'file' => __DIR__ . '/checks-external.php',
            'function' => 'elv_report_checks_external',
            'title' => 'Внешний контур',
        ],
        'server' => [
            'file' => __DIR__ . '/checks-server.php',
            'function' => 'elv_report_checks_server',
            'title' => 'Сервер (opt-in сбор)',
        ],
        'manual' => [
            'file' => __DIR__ . '/checks-manual.php',
            'function' => 'elv_report_checks_manual',
            'title' => 'Не проверялось',
        ],
        'lighthouse' => [
            'file' => __DIR__ . '/checks-lighthouse.php',
            'function' => 'elv_report_checks_lighthouse',
            'title' => 'Скорость (лабораторный замер)',
        ],
    ];
}

/**
 * Проверки одного провайдера: подключить файл, вызвать функцию, проверить
 * формат описаний. Ошибка в провайдере — исключение, а не тихо пустой домен.
 *
 * @return list<array{id:string,group:string,label:string,value:mixed,ok:bool,severity:string,finding:?array,status?:string,reason?:string}>
 */
function elv_report_provider_checks(string $id, array $ctx): array
{
    $providers = elv_report_providers();
    if (!isset($providers[$id])) {
        throw new InvalidArgumentException('Неизвестный провайдер проверок: ' . $id);
    }
    $provider = $providers[$id];
    require_once $provider['file'];

    $function = $provider['function'];
    if (!function_exists($function)) {
        throw new RuntimeException('Провайдер ' . $id . ' не объявил функцию ' . $function);
    }

    $checks = $function($ctx);
    if (!is_array($checks)) {
        throw new RuntimeException('Провайдер ' . $id . ' вернул не массив');
    }

    $seen = [];
    foreach ($checks as $index => $check) {
        if (!is_array($check)) {
            throw new RuntimeException('Провайдер ' . $id . ': описание проверки #' . $index . ' не массив');
        }
        foreach (['id', 'group', 'label'] as $key) {
            if (!isset($check[$key]) || (string)$check[$key] === '') {
                throw new RuntimeException('Провайдер ' . $id . ': у проверки #' . $index . ' нет поля ' . $key);
            }
        }
        $checkId = (string)$check['id'];
        if (isset($seen[$checkId])) {
            throw new RuntimeException('Провайдер ' . $id . ': повторяется id ' . $checkId);
        }
        $seen[$checkId] = true;
        if (!array_key_exists('value', $check)) {
            throw new RuntimeException('Провайдер ' . $id . ': у проверки ' . $checkId . ' нет value');
        }
        if (!array_key_exists('ok', $check)) {
            throw new RuntimeException('Провайдер ' . $id . ': у проверки ' . $checkId . ' нет ok');
        }
        $status = (string)($check['status'] ?? '');
        if ($status !== ''
            && !in_array($status, ['pass', 'fail', 'warn', 'warning', 'critical', 'info', 'not_applicable', 'no_data', 'not_checked'], true)) {
            throw new RuntimeException('Провайдер ' . $id . ': у проверки ' . $checkId . ' неизвестный status');
        }
        if (isset($check['finding']) && !is_array($check['finding'])) {
            throw new RuntimeException('Провайдер ' . $id . ': у проверки ' . $checkId . ' finding не массив');
        }
    }

    return array_values($checks);
}

/**
 * Применяет описания провайдера к сборщику: единственное место, где описания
 * превращаются в проверки и находки.
 */
function elv_report_apply_checks(ElvReportBuilder $builder, array $checks): void
{
    foreach ($checks as $check) {
        $finding = $check['finding'] ?? null;
        $builder->check(
            (string)$check['id'],
            (string)$check['group'],
            (string)$check['label'],
            $check['value'] ?? '',
            (bool)($check['ok'] ?? false),
            (string)($check['severity'] ?? 'info'),
            is_array($finding) ? $finding : null,
            (string)($check['status'] ?? ''),
            (string)($check['reason'] ?? '')
        );
    }
}
