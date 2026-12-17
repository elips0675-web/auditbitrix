<?php

declare(strict_types=1);

/**
 * Скорость: лабораторный замер Lighthouse.
 *
 * Это не проверка конфигурации и не часть оценки: баллы Lighthouse и метрики
 * не входят в `summary.checks`, находки, штрафы и реестр. Провайдер объявлен
 * в реестре, чтобы домен был виден, но проверок не добавляет (возвращает []).
 * Отдельный блок отчёта строится из `data/lighthouse.json` (формат
 * `elv-bitrix-lighthouse/1`), который пишет `check-lighthouse.php` или
 * `make-snapshot.php --lighthouse --url=...`.
 *
 *   elv_report_checks_lighthouse(array $ctx): array
 *   elv_report_lighthouse_load(string $dir): ?array
 *   elv_report_lighthouse_normalize(array $data): array
 *   elv_report_lighthouse_html(array $lighthouse): string
 *   elv_report_lighthouse_css(): string
 */

function elv_report_lighthouse_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Провайдер домена: проверок нет, данные идут отдельным блоком отчёта.
 *
 * @param array<string,mixed> $ctx
 * @return list<array<string,mixed>>
 */
function elv_report_checks_lighthouse(array $ctx): array
{
    return [];
}

/**
 * Читает data/lighthouse.json из каталога снимка. Нет файла — null (блока в
 * отчёте нет). Файл есть, но битый/неполный — ok=false с причиной.
 *
 * @return array<string,mixed>|null
 */
function elv_report_lighthouse_load(string $dir): ?array
{
    $path = rtrim(str_replace('\\', '/', $dir), '/') . '/data/lighthouse.json';
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return ['ok' => false, 'error' => 'data/lighthouse.json не читается'];
    }
    if (trim($raw) === '') {
        return ['ok' => false, 'error' => 'data/lighthouse.json пуст'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'data/lighthouse.json — не JSON: ' . json_last_error_msg()];
    }

    return elv_report_lighthouse_normalize($data);
}

/**
 * Порог LCP: ≤2500 мс — норма, ≤4000 — внимание, больше — плохо.
 *
 * @return array{level:string,label:string}
 */
function elv_report_lighthouse_verdict_lcp(float $ms): array
{
    if ($ms <= 2500.0) {
        return ['level' => 'ok', 'label' => 'норма'];
    }
    if ($ms <= 4000.0) {
        return ['level' => 'warn', 'label' => 'внимание'];
    }

    return ['level' => 'bad', 'label' => 'плохо'];
}

/**
 * Порог CLS: ≤0.1 — норма, ≤0.25 — внимание, больше — плохо.
 *
 * @return array{level:string,label:string}
 */
function elv_report_lighthouse_verdict_cls(float $cls): array
{
    if ($cls <= 0.1) {
        return ['level' => 'ok', 'label' => 'норма'];
    }
    if ($cls <= 0.25) {
        return ['level' => 'warn', 'label' => 'внимание'];
    }

    return ['level' => 'bad', 'label' => 'плохо'];
}

/**
 * Порог TBT: для mobile ≤200 мс — норма, ≤600 — внимание, больше — плохо.
 * Для desktop TBT справочный, без вердикта.
 *
 * @return array{level:string,label:string}
 */
function elv_report_lighthouse_verdict_tbt(float $ms, string $device): array
{
    if ($device === 'desktop') {
        return ['level' => 'na', 'label' => 'справочно'];
    }
    if ($ms <= 200.0) {
        return ['level' => 'ok', 'label' => 'норма'];
    }
    if ($ms <= 600.0) {
        return ['level' => 'warn', 'label' => 'внимание'];
    }

    return ['level' => 'bad', 'label' => 'плохо'];
}

/**
 * Проверяет и нормализует компактный JSON Lighthouse. Битый или неполный
 * файл не валит отчёт: возвращается ok=false и причина для блока.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function elv_report_lighthouse_normalize(array $data): array
{
    $fail = static function (string $message): array {
        return ['ok' => false, 'error' => $message];
    };

    if (($data['format'] ?? null) !== 'elv-bitrix-lighthouse/1') {
        return $fail('неизвестный формат (нужен elv-bitrix-lighthouse/1)');
    }
    $url = $data['url'] ?? null;
    if (!is_string($url) || preg_match('~^https?://\S+$~i', $url) !== 1) {
        return $fail('не указан адрес http(s)://');
    }
    $collectedAt = $data['collected_at'] ?? null;
    if (!is_string($collectedAt) || trim($collectedAt) === '') {
        return $fail('не указана дата замера (collected_at)');
    }
    $device = $data['device'] ?? null;
    if ($device !== 'mobile' && $device !== 'desktop') {
        return $fail('неизвестное устройство (нужно mobile или desktop)');
    }
    $runsOk = $data['runs_ok'] ?? null;
    if ((!is_int($runsOk) && !is_float($runsOk)) || (int)$runsOk < 1) {
        return $fail('нет удачных прогонов (runs_ok)');
    }
    $runsFailed = $data['runs_failed'] ?? null;
    if ((!is_int($runsFailed) && !is_float($runsFailed)) || (int)$runsFailed < 0) {
        return $fail('не указано число неудачных прогонов (runs_failed)');
    }
    $errors = [];
    if (isset($data['errors'])) {
        if (!is_array($data['errors'])) {
            return $fail('поле errors должно быть списком');
        }
        foreach ($data['errors'] as $error) {
            if (is_scalar($error)) {
                $errors[] = (string)$error;
            }
        }
    }
    $median = $data['median'] ?? null;
    if (!is_array($median)) {
        return $fail('нет медианы прогонов (median)');
    }
    $version = $median['version'] ?? null;
    if (!is_string($version) || trim($version) === '') {
        return $fail('не указана версия Lighthouse (median.version)');
    }
    $rawScores = $median['scores'] ?? null;
    if (!is_array($rawScores) || !isset($rawScores['performance'])
        || (!is_int($rawScores['performance']) && !is_float($rawScores['performance']))) {
        return $fail('нет оценки performance (median.scores.performance)');
    }
    $scores = [];
    foreach ($rawScores as $id => $score) {
        $scores[(string)$id] = (is_int($score) || is_float($score))
            ? max(0, min(100, (int)round((float)$score)))
            : null;
    }
    $rawMetrics = $median['metrics'] ?? null;
    if (!is_array($rawMetrics)) {
        return $fail('нет метрик замера (median.metrics)');
    }
    $metrics = [];
    foreach (['fcp_ms', 'lcp_ms', 'tbt_ms', 'cls', 'speed_index_ms'] as $key) {
        if (!array_key_exists($key, $rawMetrics)
            || (!is_int($rawMetrics[$key]) && !is_float($rawMetrics[$key]))) {
            return $fail('нет метрики median.metrics.' . $key);
        }
        $metrics[$key] = (float)$rawMetrics[$key];
    }
    $verdicts = [
        'lcp' => elv_report_lighthouse_verdict_lcp($metrics['lcp_ms']),
        'cls' => elv_report_lighthouse_verdict_cls($metrics['cls']),
        'tbt' => elv_report_lighthouse_verdict_tbt($metrics['tbt_ms'], $device),
    ];

    return [
        'ok' => true,
        'format' => 'elv-bitrix-lighthouse/1',
        'url' => $url,
        'collected_at' => $collectedAt,
        'device' => $device,
        'version' => $version,
        'runs_ok' => (int)$runsOk,
        'runs_failed' => (int)$runsFailed,
        'errors' => $errors,
        'scores' => $scores,
        'metrics' => $metrics,
        'verdicts' => $verdicts,
    ];
}

function elv_report_lighthouse_ms(float $ms): string
{
    return number_format($ms, 0, '.', ' ') . ' мс';
}

function elv_report_lighthouse_cls(float $cls): string
{
    return number_format($cls, 3, '.', '');
}

/**
 * CSS блока скорости. Добавляется в отчёт только при наличии lighthouse:
 * без файла report.html остаётся прежним.
 */
function elv_report_lighthouse_css(): string
{
    return <<<'CSS'
.lh-note{margin:0 0 14px;padding:10px 12px;border-left:4px solid var(--warn);border-radius:0 6px 6px 0;background:#fff8ee;font-size:13px;color:var(--ink)}
.lh-error{margin:0;padding:12px 14px;border-left:4px solid var(--crit);border-radius:0 6px 6px 0;background:#fff4f3;font-size:14px}
.lh-num{text-align:right;white-space:nowrap}
.lh-verdict{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;border:1px solid var(--line)}
.lh-verdict.ok{background:#f2faf5;color:var(--ok);border-color:#c7e3d2}
.lh-verdict.warn{background:#fff8ee;color:var(--warn);border-color:#f5d6a8}
.lh-verdict.bad{background:#fff4f3;color:var(--crit);border-color:#f3c2bd}
.lh-verdict.na{background:#f7f9fb;color:var(--muted);border-color:#d7dde5}
.lh-threshold{color:var(--muted);font-size:13px}
@media print{.lh-note,.lh-error,.lh-verdict{background:#fff !important;color:#000 !important;border-color:#888 !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
CSS;
}

/**
 * HTML-блок «Скорость (лабораторный замер)» для отчёта.
 *
 * @param array<string,mixed> $lighthouse результат elv_report_lighthouse_normalize/load
 */
function elv_report_lighthouse_html(array $lighthouse): string
{
    $h = 'elv_report_lighthouse_h';
    $out = [];
    $out[] = '<section id="lighthouse"><h2>Скорость (лабораторный замер)</h2>';
    $out[] = '<p class="lh-note"><b>Лабораторный замер.</b> Lighthouse запускается на одной машине и '
        . 'зависит от её загрузки и сети: это ориентир, а не полевые данные посетителей (CrUX). '
        . 'Баллы и метрики не входят в оценку, проверки, находки и реестр — смотрите блок отдельно.</p>';

    if (empty($lighthouse['ok'])) {
        $out[] = '<p class="lh-error"><b>Замер не разобран:</b> '
            . $h($lighthouse['error'] ?? 'причина неизвестна') . '</p>';
        $out[] = '</section>';

        return implode("\n", $out);
    }

    $device = (string)$lighthouse['device'];
    $deviceLabel = $device === 'desktop' ? 'desktop (компьютер)' : 'mobile (смартфон)';
    $collectedAt = (string)$lighthouse['collected_at'];
    $collectedLabel = function_exists('elv_report_date') ? elv_report_date($collectedAt) : $collectedAt;

    $out[] = '<dl class="meta">';
    $out[] = '<dt>Адрес</dt><dd><code>' . $h($lighthouse['url']) . '</code></dd>';
    $out[] = '<dt>Дата замера</dt><dd>' . $h($collectedLabel) . '</dd>';
    $out[] = '<dt>Устройство</dt><dd>' . $h($deviceLabel) . '</dd>';
    $out[] = '<dt>Версия Lighthouse</dt><dd>' . $h($lighthouse['version']) . '</dd>';
    $out[] = '<dt>Прогоны</dt><dd>удачных: ' . (int)$lighthouse['runs_ok']
        . ', неудачных: ' . (int)$lighthouse['runs_failed'] . '</dd>';
    if (($lighthouse['errors'] ?? []) !== []) {
        $out[] = '<dt>Ошибки прогонов</dt><dd>' . $h(implode('; ', (array)$lighthouse['errors'])) . '</dd>';
    }
    $out[] = '</dl>';

    $categoryLabels = [
        'performance' => 'Производительность',
        'accessibility' => 'Доступность',
        'best-practices' => 'Лучшие практики',
        'seo' => 'SEO',
    ];
    $out[] = '<h3>Оценки категорий</h3>';
    $out[] = '<table class="lh-scores"><thead><tr><th>Категория</th><th>Код</th><th class="lh-num">Оценка</th></tr></thead><tbody>';
    foreach ((array)($lighthouse['scores'] ?? []) as $id => $score) {
        $label = $categoryLabels[(string)$id] ?? (string)$id;
        $out[] = '<tr><td>' . $h($label) . '</td><td><code>' . $h((string)$id) . '</code></td>'
            . '<td class="lh-num">' . ($score === null ? '—' : (int)$score) . '</td></tr>';
    }
    $out[] = '</tbody></table>';

    $metrics = (array)($lighthouse['metrics'] ?? []);
    $verdicts = (array)($lighthouse['verdicts'] ?? []);
    $verdictCell = static function (string $key) use ($verdicts, $h): string {
        $v = $verdicts[$key] ?? ['level' => 'na', 'label' => ''];
        return '<span class="lh-verdict ' . $h($v['level'] ?? 'na') . '">' . $h($v['label'] ?? '') . '</span>';
    };
    $out[] = '<h3>Метрики</h3>';
    $out[] = '<table class="lh-metrics"><thead><tr><th>Метрика</th><th class="lh-num">Значение</th>'
        . '<th>Порог</th><th>Вердикт</th></tr></thead><tbody>';
    $out[] = '<tr><td>FCP</td><td class="lh-num">' . $h(elv_report_lighthouse_ms((float)$metrics['fcp_ms']))
        . '</td><td class="lh-threshold">справочно</td><td>—</td></tr>';
    $out[] = '<tr><td>LCP</td><td class="lh-num">' . $h(elv_report_lighthouse_ms((float)$metrics['lcp_ms']))
        . '</td><td class="lh-threshold">≤ 2 500 мс — норма, ≤ 4 000 мс — внимание</td>'
        . '<td>' . $verdictCell('lcp') . '</td></tr>';
    $tbtThreshold = $device === 'desktop'
        ? 'desktop — справочно, без вердикта'
        : '≤ 200 мс — норма, ≤ 600 мс — внимание';
    $out[] = '<tr><td>TBT</td><td class="lh-num">' . $h(elv_report_lighthouse_ms((float)$metrics['tbt_ms']))
        . '</td><td class="lh-threshold">' . $h($tbtThreshold) . '</td>'
        . '<td>' . $verdictCell('tbt') . '</td></tr>';
    $out[] = '<tr><td>CLS</td><td class="lh-num">' . $h(elv_report_lighthouse_cls((float)$metrics['cls']))
        . '</td><td class="lh-threshold">≤ 0,1 — норма, ≤ 0,25 — внимание</td>'
        . '<td>' . $verdictCell('cls') . '</td></tr>';
    $out[] = '</tbody></table>';
    $out[] = '</section>';

    return implode("\n", $out);
}
