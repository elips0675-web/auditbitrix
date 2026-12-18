<?php

declare(strict_types=1);

/**
 * compare-reports.php — сравнение двух отчётов «до/после».
 *
 * Читает два `data/findings.json` (или каталога снимка) и показывает, что
 * изменилось: новые, закрытые и оставшиеся находки, смену критичности,
 * изменение оценки и проверок по доменам. Пишет JSON и HTML, ничего не
 * исправляет и к сайту не подключается.
 *
 * Запуск:
 *   php compare-reports.php --before=snapshot-old --after=snapshot-new
 *   php compare-reports.php --before=old/findings.json --after=new/findings.json \
 *       --html=/tmp/compare.html --json=/tmp/compare.json
 *
 * Путь к снимку — каталог с `data/findings.json`; путь к отчёту — сам файл.
 */

const ELV_COMPARE_FORMAT = 'elv-bitrix-comparison/1';

function elv_compare_usage(): void
{
    fwrite(STDOUT, <<<TXT
Сравнение двух отчётов 1С-Битрикс: новые, закрытые и оставшиеся находки.

  php compare-reports.php --before=ПУТЬ --after=ПУТЬ [--html=ФАЙЛ] [--json=ФАЙЛ]

  --before=   каталог снимка (data/findings.json) или путь к findings.json «до»
  --after=    то же для отчёта «после»
  --html=     куда писать HTML (по умолчанию рядом с отчётом «после»)
  --json=     куда писать JSON (по умолчанию data/comparison.json)
  --quiet     не печатать итог

Ничего не меняет: только читает отчёты и пишет два артефакта.

TXT);
}

function elv_compare_fail(string $message, int $code = 1): void
{
    fwrite(STDERR, 'ОШИБКА: ' . $message . "\n");
    exit($code);
}

/**
 * findings.json по пути к снимку или к самому файлу.
 *
 * @return array<string,mixed>
 */
function elv_compare_load(string $path): array
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    if (is_dir($path)) {
        $path .= '/data/findings.json';
    }
    if (!is_file($path)) {
        throw new RuntimeException('Не найден findings.json: ' . $path);
    }
    $raw = file_get_contents($path);
    $data = json_decode((string)$raw, true);
    if (!is_array($data) || !is_array($data['checks'] ?? null) || !is_array($data['findings'] ?? null)) {
        throw new RuntimeException('Это не findings.json: ' . $path);
    }

    return $data;
}

function elv_compare_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function elv_compare_date(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($iso))->format('d.m.Y H:i');
    } catch (Throwable) {
        return $iso;
    }
}

/**
 * Строка находки для сравнения: только то, что печатается в отчёте.
 *
 * @param array<string,mixed> $finding
 * @return array<string,string>
 */
function elv_compare_row(array $finding): array
{
    return [
        'id' => (string)($finding['id'] ?? ''),
        'title' => (string)($finding['title'] ?? ''),
        'severity' => (string)($finding['severity'] ?? ''),
        'object' => (string)($finding['object'] ?? ''),
        'recommendation' => (string)($finding['recommendation'] ?? ''),
        'effort' => (string)($finding['effort'] ?? ''),
    ];
}

/**
 * @param array<string,mixed> $report
 * @return array<string,array<string,mixed>>
 */
function elv_compare_findings_map(array $report): array
{
    $map = [];
    foreach (($report['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $row = elv_compare_row($finding);
        if ($row['id'] !== '') {
            $map[$row['id']] = $row;
        }
    }

    return $map;
}

/**
 * @param array<string,mixed> $report
 * @return array<string,array<string,mixed>>
 */
function elv_compare_checks_map(array $report): array
{
    $map = [];
    foreach (($report['checks'] ?? []) as $check) {
        if (!is_array($check)) {
            continue;
        }
        $id = (string)($check['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $map[$id] = [
            'id' => $id,
            'label' => (string)($check['label'] ?? ''),
            'group' => (string)($check['group'] ?? ''),
            'status' => (string)($check['status'] ?? ''),
            'value' => (string)($check['value'] ?? ''),
        ];
    }

    return $map;
}

/**
 * Сравнение двух разобранных отчётов.
 *
 * @param array<string,mixed> $before
 * @param array<string,mixed> $after
 * @return array<string,mixed>
 */
function elv_compare_reports(array $before, array $after): array
{
    $beforeFindings = elv_compare_findings_map($before);
    $afterFindings = elv_compare_findings_map($after);
    $beforeChecks = elv_compare_checks_map($before);
    $afterChecks = elv_compare_checks_map($after);

    $new = [];
    $closed = [];
    $remaining = [];
    $changed = [];
    foreach ($afterFindings as $id => $row) {
        if (!isset($beforeFindings[$id])) {
            $new[] = $row;
            continue;
        }
        $was = $beforeFindings[$id];
        if ($was['severity'] !== $row['severity']) {
            $changed[] = $row + ['severity_before' => $was['severity']];
            continue;
        }
        $remaining[] = $row;
    }
    foreach ($beforeFindings as $id => $row) {
        if (!isset($afterFindings[$id])) {
            $closed[] = $row;
        }
    }

    $appeared = [];
    $disappeared = [];
    $statusChanged = [];
    foreach ($afterChecks as $id => $row) {
        if (!isset($beforeChecks[$id])) {
            $appeared[] = $row;
            continue;
        }
        if ($beforeChecks[$id]['status'] !== $row['status']) {
            $statusChanged[] = $row + ['status_before' => $beforeChecks[$id]['status']];
        }
    }
    foreach ($beforeChecks as $id => $row) {
        if (!isset($afterChecks[$id])) {
            $disappeared[] = $row;
        }
    }

    // Домены: сколько находок и проверок было/стало. Подпись — русская группа
    // из отчёта, поэтому новые группы не теряются.
    $domains = [];
    foreach ([['before', $before], ['after', $after]] as [$side, $report]) {
        $findingsKey = 'findings_' . $side;
        $checksKey = 'checks_' . $side;
        $passKey = 'pass_' . $side;
        foreach (($report['findings'] ?? []) as $finding) {
            if (!is_array($finding)) {
                continue;
            }
            $group = (string)($finding['group'] ?? '—');
            $domains[$group] ??= ['group' => $group, 'findings_before' => 0, 'findings_after' => 0, 'checks_before' => 0, 'checks_after' => 0, 'pass_before' => 0, 'pass_after' => 0];
            $domains[$group][$findingsKey]++;
        }
        foreach (($report['checks'] ?? []) as $check) {
            if (!is_array($check)) {
                continue;
            }
            $group = (string)($check['group'] ?? '—');
            $domains[$group] ??= ['group' => $group, 'findings_before' => 0, 'findings_after' => 0, 'checks_before' => 0, 'checks_after' => 0, 'pass_before' => 0, 'pass_after' => 0];
            $domains[$group][$checksKey]++;
            if (($check['status'] ?? '') === 'pass') {
                $domains[$group][$passKey]++;
            }
        }
    }
    $domains = array_values($domains);
    usort($domains, static fn(array $a, array $b): int => [$b['findings_after'], $b['group']] <=> [$a['findings_after'], $a['group']]);

    $bSum = is_array($before['summary'] ?? null) ? $before['summary'] : [];
    $aSum = is_array($after['summary'] ?? null) ? $after['summary'] : [];
    $summaryKeys = ['score', 'checks', 'checks_ok', 'critical', 'warning', 'info'];
    $delta = [];
    foreach ($summaryKeys as $key) {
        $delta[$key] = (int)($aSum[$key] ?? 0) - (int)($bSum[$key] ?? 0);
    }

    // Три числа отчёта: оценка, пройдено из применимых, покрытие из всех.
    $three = static function (array $sum, array $checksMap): array {
        $coverage = is_array($sum['coverage'] ?? null) ? $sum['coverage'] : [];
        $total = (int)($sum['checks'] ?? count($checksMap));
        $applicable = isset($sum['applicable'])
            ? (int)$sum['applicable']
            : max(0, $total - (int)($coverage['not_applicable'] ?? 0));
        $passed = isset($sum['passed']) ? (int)$sum['passed'] : (int)($sum['checks_ok'] ?? 0);
        $checked = isset($coverage['checked'])
            ? (int)$coverage['checked']
            : min($total, $passed + (int)($sum['critical'] ?? 0) + (int)($sum['warning'] ?? 0) + (int)($sum['info'] ?? 0));

        return [
            'score' => (int)($sum['score'] ?? 0),
            'passed' => $passed,
            'applicable' => $applicable,
            'coverage_checked' => $checked,
            'coverage_total' => $total,
        ];
    };
    $beforeThree = $three($bSum, $beforeChecks);
    $afterThree = $three($aSum, $afterChecks);
    $toolsBefore = isset($before['tools_version']) ? (string)$before['tools_version'] : '';
    $toolsAfter = isset($after['tools_version']) ? (string)$after['tools_version'] : '';
    $comparable = $appeared === [] && $disappeared === [];
    $comparability = [
        'comparable' => $comparable,
        'label' => $comparable ? 'набор проверок не изменился' : 'набор проверок изменился — дельта не сопоставима',
        'appeared' => count($appeared),
        'disappeared' => count($disappeared),
        'checks_before' => count($beforeChecks),
        'checks_after' => count($afterChecks),
        'tools_version_before' => $toolsBefore,
        'tools_version_after' => $toolsAfter,
    ];

    return [
        'format' => ELV_COMPARE_FORMAT,
        'generated_at' => gmdate('c'),
        'tools_version' => $toolsAfter !== '' ? $toolsAfter : $toolsBefore,
        'before' => [
            'collected_at' => $before['snapshot']['collected_at'] ?? null,
            'docroot' => $before['snapshot']['docroot'] ?? null,
            'tools_version' => $toolsBefore,
            'summary' => $bSum,
            'three' => $beforeThree,
        ],
        'after' => [
            'collected_at' => $after['snapshot']['collected_at'] ?? null,
            'docroot' => $after['snapshot']['docroot'] ?? null,
            'tools_version' => $toolsAfter,
            'summary' => $aSum,
            'three' => $afterThree,
        ],
        'three' => [
            'before' => $beforeThree,
            'after' => $afterThree,
        ],
        'comparability' => $comparability,
        'delta' => $delta,
        'findings' => [
            'new' => $new,
            'closed' => $closed,
            'remaining' => $remaining,
            'severity_changed' => $changed,
        ],
        'checks' => [
            'appeared' => $appeared,
            'disappeared' => $disappeared,
            'status_changed' => $statusChanged,
        ],
        'domains' => $domains,
        'notes' => [
            'Находка сравнивается по id: новый id — «появилась», пропавший — «закрыта», тот же id с другой критичностью — «изменилась».',
            'Изменение оценки берётся из summary отчётов, а не пересчитывается: отчёт остаётся единственным источником оценки.',
            'Новые проверки могут появиться из-за версии инструментов, а не из-за правок сайта: смотрите блок «Проверки».',
        ],
    ];
}

/**
 * @param array<string,mixed> $diff
 */
function elv_compare_render_html(array $diff): string
{
    $h = 'elv_compare_h';
    $b = $diff['before'];
    $a = $diff['after'];
    $d = $diff['delta'];
    $findings = $diff['findings'];
    $checks = $diff['checks'];
    $domains = $diff['domains'];
    $scoreBefore = (int)($b['summary']['score'] ?? 0);
    $scoreAfter = (int)($a['summary']['score'] ?? 0);
    $threeBefore = is_array($b['three'] ?? null) ? $b['three'] : [];
    $threeAfter = is_array($a['three'] ?? null) ? $a['three'] : [];
    $comparability = is_array($diff['comparability'] ?? null) ? $diff['comparability'] : [];
    $comparable = ($comparability['comparable'] ?? true) === true;
    $comparabilityLabel = (string)($comparability['label'] ?? '');

    $severityLabel = ['critical' => 'критично', 'warning' => 'внимание', 'info' => 'к сведению'];
    $statusLabel = ['pass' => 'норма', 'warning' => 'внимание', 'critical' => 'критично', 'info' => 'к сведению', 'not_applicable' => 'не применимо', 'no_data' => 'нет данных', 'not_checked' => 'не проверялось'];

    $rowsNew = '';
    foreach ($findings['new'] as $row) {
        $rowsNew .= '<tr><td>' . $h($row['title']) . '</td><td>' . $h($row['object']) . '</td><td>' . $h($severityLabel[$row['severity']] ?? $row['severity']) . '</td><td>' . $h($row['effort']) . '</td></tr>';
    }
    $rowsClosed = '';
    foreach ($findings['closed'] as $row) {
        $rowsClosed .= '<tr><td>' . $h($row['title']) . '</td><td>' . $h($row['object']) . '</td><td>' . $h($severityLabel[$row['severity']] ?? $row['severity']) . '</td><td>' . $h($row['id']) . '</td></tr>';
    }
    $rowsChanged = '';
    foreach ($findings['severity_changed'] as $row) {
        $rowsChanged .= '<tr><td>' . $h($row['title']) . '</td><td>' . $h($severityLabel[$row['severity_before']] ?? $row['severity_before']) . ' → ' . $h($severityLabel[$row['severity']] ?? $row['severity']) . '</td><td>' . $h($row['id']) . '</td></tr>';
    }
    $rowsRemaining = '';
    foreach ($findings['remaining'] as $row) {
        $rowsRemaining .= '<tr><td>' . $h($row['title']) . '</td><td>' . $h($row['object']) . '</td><td>' . $h($severityLabel[$row['severity']] ?? $row['severity']) . '</td></tr>';
    }
    $rowsChecks = '';
    foreach ($checks['appeared'] as $row) {
        $rowsChecks .= '<tr><td>появилась</td><td>' . $h($row['label']) . '</td><td>' . $h($row['group']) . '</td><td>' . $h($statusLabel[$row['status']] ?? $row['status']) . '</td></tr>';
    }
    foreach ($checks['disappeared'] as $row) {
        $rowsChecks .= '<tr><td>исчезла</td><td>' . $h($row['label']) . '</td><td>' . $h($row['group']) . '</td><td>' . $h($statusLabel[$row['status']] ?? $row['status']) . '</td></tr>';
    }
    foreach ($checks['status_changed'] as $row) {
        $rowsChecks .= '<tr><td>сменила статус</td><td>' . $h($row['label']) . '</td><td>' . $h($row['group']) . '</td><td>' . $h($statusLabel[$row['status_before']] ?? $row['status_before']) . ' → ' . $h($statusLabel[$row['status']] ?? $row['status']) . '</td></tr>';
    }
    $rowsDomains = '';
    foreach ($domains as $row) {
        $rowsDomains .= '<tr><td>' . $h($row['group']) . '</td><td>' . (int)$row['findings_before'] . ' → ' . (int)$row['findings_after'] . '</td><td>' . (int)$row['pass_before'] . ' / ' . (int)$row['checks_before'] . ' → ' . (int)$row['pass_after'] . ' / ' . (int)$row['checks_after'] . '</td></tr>';
    }

    $nothing = $findings['new'] === [] && $findings['closed'] === [] && $findings['severity_changed'] === [] && $checks['appeared'] === [] && $checks['disappeared'] === [] && $checks['status_changed'] === [];
    $sign = static fn(int $n): string => $n > 0 ? '+' . $n : (string)$n;

    $css = <<<'CSS'
:root{--ink:#1c2430;--muted:#5b6776;--line:#dfe5ec;--bg:#f5f7fa;--card:#fff;--accent:#2b6cb0;--crit:#b42318;--warn:#b54708;--ok:#1c7c46}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 "Segoe UI",system-ui,-apple-system,Arial,sans-serif}.wrap{max-width:1060px;margin:0 auto;padding:32px 20px 56px}header{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:26px 28px}h1{margin:0 0 6px;font-size:28px;line-height:1.2}.lede{margin:0;color:var(--muted)}.score{display:flex;gap:22px;align-items:baseline;margin-top:18px}.score b{font-size:44px;line-height:1}.score small{color:var(--muted)}.delta{font-weight:600}.delta.up{color:var(--ok)}.delta.down{color:var(--crit)}section{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:22px 24px;margin:18px 0 0}h2{margin:0 0 12px;font-size:19px}table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;vertical-align:top;padding:8px 10px;border-bottom:1px solid var(--line)}th{color:var(--muted);font-weight:600}code{font-size:13px}.empty{color:var(--muted);margin:0}.note{color:var(--muted);font-size:13px;margin:12px 0 0}.three{color:var(--muted);font-size:14px;margin:10px 0 0}.warn{background:#fff4e5;border:1px solid #f0c36d;border-radius:10px;padding:10px 12px;margin:12px 0 0}@media print{body{background:#fff}.wrap{padding:0}section,header{border-color:#ccc;break-inside:avoid}}
CSS;

    $summaryTable = '<table><thead><tr><th>Показатель</th><th>До</th><th>После</th><th>Δ</th></tr></thead><tbody>'
        . '<tr><td>Оценка</td><td>' . $scoreBefore . '</td><td>' . $scoreAfter . '</td><td class="delta ' . ($d['score'] > 0 ? 'up' : ($d['score'] < 0 ? 'down' : '')) . '">' . $sign((int)$d['score']) . '</td></tr>'
        . '<tr><td>Пройдено из применимых</td><td>' . (int)($threeBefore['passed'] ?? 0) . ' из ' . (int)($threeBefore['applicable'] ?? 0) . '</td><td>' . (int)($threeAfter['passed'] ?? 0) . ' из ' . (int)($threeAfter['applicable'] ?? 0) . '</td><td>' . $sign((int)($threeAfter['passed'] ?? 0) - (int)($threeBefore['passed'] ?? 0)) . '</td></tr>'
        . '<tr><td>Покрытие</td><td>' . (int)($threeBefore['coverage_checked'] ?? 0) . ' из ' . (int)($threeBefore['coverage_total'] ?? 0) . '</td><td>' . (int)($threeAfter['coverage_checked'] ?? 0) . ' из ' . (int)($threeAfter['coverage_total'] ?? 0) . '</td><td>' . $sign((int)($threeAfter['coverage_checked'] ?? 0) - (int)($threeBefore['coverage_checked'] ?? 0)) . '</td></tr>'
        . '<tr><td>Проверок</td><td>' . (int)($b['summary']['checks'] ?? 0) . '</td><td>' . (int)($a['summary']['checks'] ?? 0) . '</td><td>' . $sign((int)$d['checks']) . '</td></tr>'
        . '<tr><td>В норме</td><td>' . (int)($b['summary']['checks_ok'] ?? 0) . '</td><td>' . (int)($a['summary']['checks_ok'] ?? 0) . '</td><td>' . $sign((int)$d['checks_ok']) . '</td></tr>'
        . '<tr><td>Критично</td><td>' . (int)($b['summary']['critical'] ?? 0) . '</td><td>' . (int)($a['summary']['critical'] ?? 0) . '</td><td>' . $sign((int)$d['critical']) . '</td></tr>'
        . '<tr><td>Внимание</td><td>' . (int)($b['summary']['warning'] ?? 0) . '</td><td>' . (int)($a['summary']['warning'] ?? 0) . '</td><td>' . $sign((int)$d['warning']) . '</td></tr>'
        . '<tr><td>К сведению</td><td>' . (int)($b['summary']['info'] ?? 0) . '</td><td>' . (int)($a['summary']['info'] ?? 0) . '</td><td>' . $sign((int)$d['info']) . '</td></tr>'
        . '</tbody></table>';

    $newSection = $findings['new'] === [] ? '<p class="empty">Новых находок нет.</p>' : '<table><thead><tr><th>Проблема</th><th>Место</th><th>Критичность</th><th>Трудозатраты</th></tr></thead><tbody>' . $rowsNew . '</tbody></table>';
    $closedSection = $findings['closed'] === [] ? '<p class="empty">Закрытых находок нет.</p>' : '<table><thead><tr><th>Проблема</th><th>Место</th><th>Была критичность</th><th>id</th></tr></thead><tbody>' . $rowsClosed . '</tbody></table>';
    $changedSection = $findings['severity_changed'] === [] ? '' : '<section><h2>Критичность изменилась</h2><table><thead><tr><th>Проблема</th><th>Было → стало</th><th>id</th></tr></thead><tbody>' . $rowsChanged . '</tbody></table></section>';
    $remainingSection = $findings['remaining'] === [] ? '<p class="empty">Оставшихся находок нет.</p>' : '<table><thead><tr><th>Проблема</th><th>Место</th><th>Критичность</th></tr></thead><tbody>' . $rowsRemaining . '</tbody></table>';
    $checksSection = $rowsChecks === '' ? '<p class="empty">Состав и статусы проверок не изменились.</p>' : '<table><thead><tr><th>Что</th><th>Проверка</th><th>Блок</th><th>Статус</th></tr></thead><tbody>' . $rowsChecks . '</tbody></table>';

    $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Сравнение отчётов — ' . $h((string)($a['docroot'] ?? 'сайт')) . '</title><style>' . $css . '</style></head><body><div class="wrap">';
    $html .= '<header><h1>Сравнение отчётов «до / после»</h1><p class="lede">' . $h((string)($a['docroot'] ?? '—')) . ' · до: ' . $h(elv_compare_date($b['collected_at'] ?? null)) . ' · после: ' . $h(elv_compare_date($a['collected_at'] ?? null)) . '</p>';
    $html .= '<div class="score"><div><b>' . $scoreBefore . '</b> <small>/100 до</small></div><div><b>' . $scoreAfter . '</b> <small>/100 после</small></div><div class="delta ' . ($d['score'] > 0 ? 'up' : ($d['score'] < 0 ? 'down' : '')) . '">' . $sign((int)$d['score']) . ' балла</div></div>';
    $html .= '<p class="three">До: пройдено ' . (int)($threeBefore['passed'] ?? 0) . ' из ' . (int)($threeBefore['applicable'] ?? 0)
        . ' применимых, покрытие ' . (int)($threeBefore['coverage_checked'] ?? 0) . ' из ' . (int)($threeBefore['coverage_total'] ?? 0)
        . ' · После: пройдено ' . (int)($threeAfter['passed'] ?? 0) . ' из ' . (int)($threeAfter['applicable'] ?? 0)
        . ' применимых, покрытие ' . (int)($threeAfter['coverage_checked'] ?? 0) . ' из ' . (int)($threeAfter['coverage_total'] ?? 0)
        . '. Оценка по найденному, не рейтинг сайта.</p>';
    if (!$comparable) {
        $html .= '<p class="warn"><strong>' . $h($comparabilityLabel) . '</strong>: появилось проверок — '
            . (int)($comparability['appeared'] ?? 0) . ', исчезло — ' . (int)($comparability['disappeared'] ?? 0)
            . ' (до ' . (int)($comparability['checks_before'] ?? 0) . ', после ' . (int)($comparability['checks_after'] ?? 0) . ').</p>';
    }
    $html .= '</header>';
    $html .= '<section><h2>Сводка</h2>' . $summaryTable . '<p class="note">Оценка берётся из отчётов; сравнение её не пересчитывает. '
        . ($comparabilityLabel !== '' ? $h($comparabilityLabel) . '.' : '') . '</p></section>';
    $html .= '<section><h2>Новые находки</h2>' . $newSection . '</section>';
    $html .= '<section><h2>Закрытые находки</h2>' . $closedSection . '</section>';
    $html .= $changedSection;
    $html .= '<section><h2>Осталось</h2>' . $remainingSection . '</section>';
    $html .= '<section><h2>Проверки</h2>' . $checksSection . '<p class="note">Новая проверка может означать смену версии инструментов, а не правку сайта.</p></section>';
    $html .= '<section><h2>По доменам</h2><table><thead><tr><th>Блок</th><th>Находки: до → после</th><th>В норме / проверок: до → после</th></tr></thead><tbody>' . $rowsDomains . '</tbody></table></section>';
    if ($nothing) {
        $html .= '<section><h2>Итог</h2><p class="empty">Изменений нет: состав находок, их критичность и статусы проверок совпадают.</p></section>';
    }
    $html .= '</div></body></html>';

    return $html;
}

/**
 * @param array<string,mixed> $diff
 */
function elv_compare_json(array $diff): string
{
    $json = json_encode($diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        throw new RuntimeException('Не удалось закодировать comparison.json: ' . json_last_error_msg());
    }

    return $json . "\n";
}

function elv_compare_main(array $argv): int
{
    $options = ['before' => null, 'after' => null, 'html' => null, 'json' => null, 'quiet' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            elv_compare_usage();
            return 0;
        }
        if ($arg === '--quiet') {
            $options['quiet'] = true;
            continue;
        }
        if (str_starts_with($arg, '--before=')) {
            $options['before'] = substr($arg, strlen('--before='));
            continue;
        }
        if (str_starts_with($arg, '--after=')) {
            $options['after'] = substr($arg, strlen('--after='));
            continue;
        }
        if (str_starts_with($arg, '--html=')) {
            $options['html'] = substr($arg, strlen('--html='));
            continue;
        }
        if (str_starts_with($arg, '--json=')) {
            $options['json'] = substr($arg, strlen('--json='));
            continue;
        }
        elv_compare_fail('Неизвестный аргумент: ' . $arg . ' (см. --help)', 2);
    }
    if ($options['before'] === null || $options['after'] === null) {
        elv_compare_usage();
        return 2;
    }

    try {
        $diff = elv_compare_reports(
            elv_compare_load($options['before']),
            elv_compare_load($options['after'])
        );
    } catch (Throwable $e) {
        elv_compare_fail($e->getMessage(), 3);
        return 3;
    }

    $afterDir = rtrim(str_replace('\\', '/', $options['after']), '/');
    if (!is_dir($afterDir)) {
        $afterDir = dirname($afterDir);
    }
    $jsonPath = $options['json'] ?? ($afterDir . '/data/comparison.json');
    $htmlPath = $options['html'] ?? ($afterDir . '/compare.html');
    foreach ([$jsonPath, $htmlPath] as $path) {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            elv_compare_fail('Не удалось создать каталог: ' . $dir, 4);
            return 4;
        }
    }
    try {
        file_put_contents($jsonPath, elv_compare_json($diff));
        file_put_contents($htmlPath, elv_compare_render_html($diff));
    } catch (Throwable $e) {
        elv_compare_fail($e->getMessage(), 4);
        return 4;
    }

    if (!$options['quiet']) {
        $f = $diff['findings'];
        fwrite(STDOUT, 'Сравнение: новых ' . count($f['new']) . ', закрытых ' . count($f['closed'])
            . ', осталось ' . count($f['remaining']) . ', критичность изменилась ' . count($f['severity_changed'])
            . '; оценка ' . (int)$diff['before']['summary']['score'] . ' → ' . (int)$diff['after']['summary']['score']
            . ' (' . ($diff['delta']['score'] > 0 ? '+' : '') . (int)$diff['delta']['score'] . ")\n");
        fwrite(STDOUT, 'HTML: ' . $htmlPath . "\nJSON: " . $jsonPath . "\n");
    }

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    exit(elv_compare_main($argv ?? []));
}
