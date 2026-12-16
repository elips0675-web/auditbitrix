<?php

declare(strict_types=1);

/**
 * Провайдер проверок домена «Внешний контур».
 *
 *   elv_report_checks_external(array $ctx): array
 *
 * Проверки считает check-external.php (elv_external_checks), чтобы скрипт и
 * отчёт не расходились; провайдер только передаёт ему факты из контекста
 * снимка. Формат описаний общий для всех провайдеров.
 */

require_once dirname(__DIR__) . '/check-external.php';

function elv_report_checks_external(array $ctx): array
{
    $external = is_array($ctx['external'] ?? null) ? $ctx['external'] : null;

    return elv_external_checks($external);
}
