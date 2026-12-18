<?php

declare(strict_types=1);

/**
 * Гейт проекта: состав документации, синтаксис PHP, дымовой тест, отчёт,
 * сверка зеркала инструментов.
 *
 *   php scripts/gate.php [--no-mirror] [--no-report]
 *
 * Код выхода: 0 — всё прошло, 1 — есть провал, 2 — неверные аргументы.
 * Ничего не пишет в сайт и в зеркало; отчёт собирается во временный каталог.
 */

$root = dirname(__DIR__);
$mirror = getenv('ELV_MIRROR_DIR');
if (!is_string($mirror) || $mirror === '') {
    $mirror = 'D:\\info-main\\00-Общее\\tools\\bitrix';
}

$options = ['mirror' => true, 'report' => true];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--no-mirror') {
        $options['mirror'] = false;
    } elseif ($arg === '--no-report') {
        $options['report'] = false;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo 'php scripts/gate.php [--no-mirror] [--no-report]' . PHP_EOL;
        exit(0);
    } else {
        fwrite(STDERR, 'Неизвестный аргумент: ' . $arg . PHP_EOL);
        exit(2);
    }
}

$failed = 0;
$total = 0;

function gate_check(string $label, bool $ok, string $detail = ''): void
{
    global $failed, $total;
    $total++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'OK   ' : 'FAIL ') . $label
        . (!$ok && $detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

/**
 * Запускает процесс без оболочки, чтобы кириллица в путях не зависела от
 * кодовой страницы cmd.
 *
 * @param list<string> $command
 */
function gate_run(array $command, ?int &$code = null): string
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        $code = 127;
        return 'не удалось запустить: ' . implode(' ', $command);
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    $text = trim((string) $stdout);
    if (trim((string) $stderr) !== '') {
        $text .= ($text !== '' ? PHP_EOL : '') . trim((string) $stderr);
    }
    return $text;
}

/** Удаляет временный каталог. */
function gate_rm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $file->isDir() && !$file->isLink()
            ? @rmdir($file->getPathname())
            : @unlink($file->getPathname());
    }
    @rmdir($dir);
}

function gate_path(string $root, string $relative): string
{
    return $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
}

echo 'Гейт: ' . $root . PHP_EOL . PHP_EOL;

// 1. Состав: обязательные документы и инструменты на месте.
$required = [
    'ЧИТАЙ.md',
    'README.md',
    'AGENTS.md',
    'project-context.md',
    'CHANGELOG.md',
    'prompts.md',
    'Что доделать.txt',
    'Что сделано.txt',
    'docs/README.md',
    'docs/AGENTS-workflow.md',
    'docs/AGENTS-pitfalls.md',
    'docs/Бриф.md',
    'docs/Тест-план.md',
    'templates/verify-checklist.md',
    'tools/bitrix/README.md',
    'tools/bitrix/check-external.php',
    'tools/bitrix/check-lighthouse.php',
    'tools/bitrix/check-server.php',
    'tools/bitrix/make-pdf.php',
    'tools/bitrix/report/providers.php',
    'tools/bitrix/tests/smoke.php',
    'tools/bitrix/tests/baseline.json',
    'scripts/gate.php',
    'scripts/gate.bat',
    'scripts/mirror.php',
    'scripts/pack-web.php',
    '.github/workflows/gate.yml',
];
foreach ($required as $relative) {
    $path = gate_path($root, $relative);
    gate_check(
        'состав: ' . $relative,
        is_file($path) && filesize($path) > 0,
        is_file($path) ? 'файл пуст' : 'файла нет'
    );
}

// 2. Синтаксис PHP: только исходники инструментов и тестов.
$phpFiles = glob($root . '/tools/bitrix/*.php') ?: [];
$testFiles = glob($root . '/tools/bitrix/tests/*.php') ?: [];
$providerFiles = glob($root . '/tools/bitrix/report/*.php') ?: [];
$phpFiles = array_merge($phpFiles, $testFiles, $providerFiles);
sort($phpFiles);
gate_check('синтаксис: найдены PHP-файлы', $phpFiles !== [], 'ни одного файла');
foreach ($phpFiles as $file) {
    $output = gate_run([PHP_BINARY, '-l', $file], $code);
    $short = str_replace($root . DIRECTORY_SEPARATOR, '', $file);
    gate_check('php -l ' . $short, $code === 0, $code === 0 ? '' : $output);
}

// 3. Дымовой тест: фикстуры без живого сайта.
$smoke = gate_path($root, 'tools/bitrix/tests/smoke.php');
$smokeOut = gate_run([PHP_BINARY, '-d', 'short_open_tag=1', $smoke], $code);
$smokeChecks = 0;
$smokeSkipped = 0;
if (preg_match('/Все проверки прошли:\s*(\d+)(?:\s*\(пропущено:\s*(\d+)\))?/u', $smokeOut, $m)) {
    $smokeChecks = (int) $m[1];
    $smokeSkipped = isset($m[2]) ? (int) $m[2] : 0;
}
gate_check(
    'smoke: код выхода 0',
    $code === 0,
    $code === 0 ? '' : trim(substr($smokeOut, -600))
);
gate_check(
    'smoke: проверки выполнились — ' . $smokeChecks,
    $smokeChecks > 0,
    'проверок не найдено в выводе'
);

// 3a. Эталон: версия, счётчики smoke/отчёта и метки — один источник для
// документов и гейта. Без эталонного снимка Lighthouse-блок пропускается
// (9 проверок, в выводе «пропущено: 1»), поэтому baseline сверяется с учётом
// пропуска, а проверки отчёта не падают.
$baselineFile = gate_path($root, 'tools/bitrix/tests/baseline.json');
$baseline = json_decode((string) @file_get_contents($baselineFile), true);
$baselineArr = is_array($baseline) ? $baseline : [];
$baselineReport = is_array($baselineArr['report'] ?? null) ? $baselineArr['report'] : [];
$baselineLabels = is_array($baselineArr['labels'] ?? null) ? $baselineArr['labels'] : [];
$baselineSmoke = (int) ($baselineArr['smoke_checks'] ?? 0);
$baselineVersion = is_string($baselineArr['tools_version'] ?? null) ? $baselineArr['tools_version'] : '';
$reportSource = (string) @file_get_contents(gate_path($root, 'tools/bitrix/make-report.php'));
$snapSource = (string) @file_get_contents(gate_path($root, 'tools/bitrix/make-snapshot.php'));
$webSource = (string) @file_get_contents(gate_path($root, 'tools/bitrix/elv-audit.php'));
$changelog = (string) @file_get_contents(gate_path($root, 'CHANGELOG.md'));
$reportVersion = preg_match("/const\s+ELV_TOOLS_VERSION\s*=\s*'([^']+)'/", $reportSource, $vm) === 1
    ? $vm[1]
    : '';
$changelogVersion = preg_match('/^##\s*\[([0-9A-Za-z._-]+)\]/mu', $changelog, $cm) === 1 ? $cm[1] : '';

$baselineStructOk = ($baselineArr['format'] ?? '') === 'elv-bitrix-baseline/1'
    && $baselineVersion !== ''
    && is_int($baselineArr['smoke_checks'] ?? null) && $baselineSmoke > 0
    && is_int($baselineReport['checks'] ?? null) && (int) $baselineReport['checks'] > 0
    && is_int($baselineReport['score'] ?? null) && (int) $baselineReport['score'] >= 0
    && is_int($baselineReport['findings'] ?? null) && (int) $baselineReport['findings'] >= 0
    && is_string($baselineLabels['legend_info'] ?? null) && $baselineLabels['legend_info'] !== ''
    && is_string($baselineLabels['formula'] ?? null) && $baselineLabels['formula'] !== ''
    && is_string($baselineLabels['hero_note'] ?? null) && $baselineLabels['hero_note'] !== ''
    && is_string($baselineLabels['privacy_warning'] ?? null) && $baselineLabels['privacy_warning'] !== '';
gate_check(
    'baseline: структура elv-bitrix-baseline/1',
    $baselineStructOk,
    is_file($baselineFile) ? 'tools/bitrix/tests/baseline.json неполон' : 'файла нет'
);

$versionOk = $baselineVersion !== ''
    && $baselineVersion === $reportVersion
    && $baselineVersion === $changelogVersion;
gate_check(
    'baseline: версия инструментов — ' . $baselineVersion,
    $versionOk,
    'make-report ' . ($reportVersion !== '' ? $reportVersion : '—')
        . ', CHANGELOG ' . ($changelogVersion !== '' ? $changelogVersion : '—')
);

$refSnapshot = gate_path($root, 'snapshot-2026-12-15/bitrix-snapshot');
$hasRefSnapshot = is_dir($refSnapshot);
$expectedSkipped = $hasRefSnapshot ? 0 : 1;
gate_check(
    'smoke: пропуски — ' . $smokeSkipped . ' (ожидается ' . $expectedSkipped . ')',
    $smokeSkipped === $expectedSkipped,
    $hasRefSnapshot
        ? 'эталонный снимок есть — пропусков быть не должно'
        : 'эталонного снимка нет — пропущен Lighthouse-блок (1)'
);
$smokeReconcileOk = $baselineSmoke > 0
    && ($smokeChecks + 9 * $smokeSkipped) === $baselineSmoke;
gate_check(
    'baseline: smoke ' . $smokeChecks . ' + 9×' . $smokeSkipped . ' = ' . $baselineSmoke,
    $smokeReconcileOk,
    'вывод smoke ' . $smokeChecks . ' (пропущено ' . $smokeSkipped . ') не сходится с baseline'
);

$labelsOk = $baselineStructOk
    && str_contains($reportSource, (string) $baselineLabels['legend_info'])
    && str_contains($reportSource, (string) $baselineLabels['formula'])
    && str_contains($reportSource, (string) $baselineLabels['hero_note'])
    && str_contains($snapSource, (string) $baselineLabels['privacy_warning'])
    && str_contains($snapSource, "'ai_transfer_requires_consent' => true")
    && str_contains($webSource, 'Передавать его во внешние ИИ-сервисы можно только с согласия заказчика.');
gate_check(
    'baseline: метки легенды, формулы, итога и приватности',
    $labelsOk,
    'подписи baseline не найдены в make-report.php/make-snapshot.php/elv-audit.php'
);

// 3b. Счётчики в документах: один источник — вывод smoke, отчёт и бэклог.
$docSmoke = $baselineSmoke > 0 ? $baselineSmoke : $smokeChecks;
$docReadme = (string) @file_get_contents(gate_path($root, 'tools/bitrix/README.md'));
$docPlan = (string) @file_get_contents(gate_path($root, 'docs/Тест-план.md'));
$docContext = (string) @file_get_contents(gate_path($root, 'project-context.md'));
$docAi = (string) @file_get_contents(gate_path($root, 'test/ai-chat/01-context.txt'));
$docCompact = (string) @file_get_contents(gate_path($root, 'test/ai-chat/compact/01-context.txt'));
$docTodo = (string) @file_get_contents(gate_path($root, 'Что доделать.txt'));

gate_check(
    'счётчики: README — smoke ' . $docSmoke,
    $docSmoke > 0 && str_contains($docReadme, $docSmoke . ' проверок smoke'),
    'в tools/bitrix/README.md нет «' . $docSmoke . ' проверок smoke»'
);
gate_check(
    'счётчики: тест-план — smoke ' . $docSmoke,
    $docSmoke > 0 && preg_match('/\|\s*' . $docSmoke . '\s+проверок\s*\|/u', $docPlan) === 1,
    'в docs/Тест-план.md нет строки «| ' . $docSmoke . ' проверок |»'
);
gate_check(
    'счётчики: project-context — smoke ' . $docSmoke,
    $docSmoke > 0 && str_contains($docContext, $docSmoke . ' проверок'),
    'в project-context.md нет «' . $docSmoke . ' проверок»'
);

$todoTotal = preg_match_all('/^\d+\.\s+\S/mu', $docTodo);
$todoHeader = [];
preg_match('/Всего\s+(\d+)\s+пунктов:\s*P0\s*—\s*(\d+),\s*P1\s*—\s*(\d+),\s*P2\s*—\s*(\d+)/u', $docTodo, $todoHeader);
$todoPriority = [];
foreach (['P0', 'P1', 'P2'] as $prefix) {
    $todoPriority[$prefix] = 0;
}
$todoSections = preg_split('/^##\s+/mu', $docTodo) ?: [];
foreach ($todoSections as $section) {
    if (preg_match('/^(P[012])\b/u', $section, $pm) === 1) {
        $todoPriority[$pm[1]] += preg_match_all('/^\d+\.\s+\S/mu', $section);
    }
}
$todoHeaderOk = ($todoHeader[0] ?? '') !== ''
    && (int) $todoHeader[1] === $todoTotal
    && (int) $todoHeader[2] === $todoPriority['P0']
    && (int) $todoHeader[3] === $todoPriority['P1']
    && (int) $todoHeader[4] === $todoPriority['P2'];
gate_check(
    'счётчики: Что доделать — ' . $todoTotal . ' пунктов (P0 ' . $todoPriority['P0']
        . ', P1 ' . $todoPriority['P1'] . ', P2 ' . $todoPriority['P2'] . ')',
    $todoHeaderOk,
    'шапка расходится с пунктами: ' . trim(implode(' ', array_slice($todoHeader, 0, 5)))
);
$aiOpenOk = preg_match('/открыто\s+(\d+)\s+пункт/u', $docAi, $aiOpen) === 1
    && (int) $aiOpen[1] === $todoTotal;
gate_check(
    'счётчики: 01-context — открыто ' . $todoTotal,
    $aiOpenOk,
    'в test/ai-chat/01-context.txt число открытых пунктов не совпадает с бэклогом'
);
$compactOpenOk = preg_match('/##\s+Открытые пункты\s*\((\d+)\)/u', $docCompact, $compactOpen) === 1
    && (int) $compactOpen[1] === $todoTotal;
gate_check(
    'счётчики: compact/01-context — открытые пункты ' . $todoTotal,
    $compactOpenOk,
    'в test/ai-chat/compact/01-context.txt число открытых пунктов не совпадает с бэклогом'
);

// 3b. Установочный набор: копируем минимум и подключаем в чистом процессе.
$pack = rtrim(sys_get_temp_dir(), '/\\') . '/elv-gate-pack-' . bin2hex(random_bytes(4));
$packOut = gate_run([PHP_BINARY, gate_path($root, 'scripts/pack-web.php'), '--out=' . $pack], $code);
gate_check('набор для сайта: pack-web.php', $code === 0, $packOut);
$probeFile = $pack . '/probe.php';
@mkdir($pack, 0777, true);
file_put_contents(
    $probeFile,
    '<?php require_once ' . var_export($pack . '/elv-audit/tools/make-snapshot.php', true) . ';'
    . "\n" . 'require_once ' . var_export($pack . '/elv-audit/tools/make-report.php', true) . ';'
    . "\n" . 'echo function_exists("elv_snapshot_main") && function_exists("elv_report_generate") ? "OK" : "NO";'
);
$probeOut = gate_run([PHP_BINARY, '-d', 'short_open_tag=1', $probeFile], $code);
gate_check(
    'набор для сайта: подключается без остального проекта',
    $code === 0 && str_contains($probeOut, 'OK'),
    trim(substr($probeOut, -400))
);
gate_rm($pack);

// 4. Отчёт по эталонному снимку во временном каталоге.
$reportChecks = 0;
$reportScore = 0;
if ($options['report']) {
    $snapshot = gate_path($root, 'snapshot-2026-12-15/bitrix-snapshot');
    if (!is_dir($snapshot)) {
        echo 'INFO отчёт: эталонный снимок не найден — проверки отчёта пропущены: '
            . $snapshot . PHP_EOL;
    } else {
        $tmp = rtrim(sys_get_temp_dir(), '/\\') . '/elv-gate-' . bin2hex(random_bytes(4));
        @mkdir($tmp, 0777, true);
        $html = $tmp . '/report.html';
        $json = $tmp . '/findings.json';
        $reportOut = gate_run([
            PHP_BINARY,
            gate_path($root, 'tools/bitrix/make-report.php'),
            '--snapshot=' . $snapshot,
            '--html=' . $html,
            '--json=' . $json,
            '--quiet',
        ], $code);
        gate_check(
            'отчёт: make-report.php',
            $code === 0,
            $code === 0 ? '' : trim(substr($reportOut, -600))
        );
        gate_check('отчёт: report.html', is_file($html) && filesize($html) > 0);
        gate_check('отчёт: findings.json', is_file($json) && filesize($json) > 0);
        if (is_file($json)) {
            $data = json_decode((string) file_get_contents($json), true);
            $checks = is_array($data) ? (int) ($data['summary']['checks'] ?? 0) : 0;
            $reportChecks = $checks;
            $reportScore = is_array($data) ? (int) ($data['summary']['score'] ?? 0) : 0;
            gate_check('отчёт: проверки в summary — ' . $checks, $checks > 0, 'checks=0');
            gate_check(
                'отчёт: ai_summary заполнен',
                is_array($data) && trim((string) ($data['ai_summary'] ?? '')) !== '',
                'в findings.json нет ai_summary'
            );
            $htmlText = is_file($html) ? (string) file_get_contents($html) : '';
            $findingTotal = is_array($data['findings'] ?? null) ? count($data['findings']) : 0;
            gate_check(
                'baseline: отчёт — проверок ' . $reportChecks . ', оценка ' . $reportScore
                    . ', находок ' . $findingTotal,
                is_array($data)
                    && $reportChecks === (int) ($baselineReport['checks'] ?? -1)
                    && $reportScore === (int) ($baselineReport['score'] ?? -1)
                    && $findingTotal === (int) ($baselineReport['findings'] ?? -1),
                'baseline: ' . (int) ($baselineReport['checks'] ?? 0) . '/'
                    . (int) ($baselineReport['score'] ?? 0) . '/'
                    . (int) ($baselineReport['findings'] ?? 0)
            );
            gate_check(
                'отчёт: версия инструментов — ' . $baselineVersion,
                $baselineVersion !== ''
                    && is_array($data)
                    && (string) ($data['tools_version'] ?? '') === $baselineVersion
                    && str_contains($htmlText, 'Версия инструментов: ' . $baselineVersion)
                    && str_contains($htmlText, 'href="#top"'),
                'findings/json или report.html без версии/ссылки «Наверх»'
            );
            gate_check(
                'отчёт: без JS и внешних стилей',
                $htmlText !== ''
                    && preg_match('/<\s*(script|link)\b/i', $htmlText) === 0
                    && !str_contains($htmlText, '@import')
            );
            gate_check(
                'отчёт: легенда из 7 статусов',
                preg_match('/<details class="legend" open>.*?<\/details>/s', $htmlText, $legendM)
                    && substr_count($legendM[0], '<li>') === 7
                    && substr_count($legendM[0], 'class="badge') === 7,
                'строк ' . (isset($legendM[0]) ? substr_count($legendM[0], '<li>') : 0)
            );
            $checksSection = preg_match('/<section id="checks">.*?<\/section>/s', $htmlText, $checksM)
                ? $checksM[0]
                : '';
            gate_check(
                'отчёт: no_data и not_checked — свои классы, не «норма»',
                $checksSection !== ''
                    && str_contains($checksSection, '<td class="st nodata" aria-label="Статус проверки: нет данных">нет данных</td>')
                    && str_contains($checksSection, '<td class="st notchk" aria-label="Статус проверки: не проверялось">не проверялось</td>')
                    && !str_contains($checksSection, 'st skip')
                    && preg_match('/<td class="st ok"[^>]*>(?:нет данных|не проверялось)/u', $checksSection) === 0,
                'nodata ' . substr_count($checksSection, 'class="st nodata"')
                    . ', notchk ' . substr_count($checksSection, 'class="st notchk"')
            );
            $quickCount = preg_match('/<section id="action-plan">.*?Быстрые победы.*?<ul>(.*?)<\/ul>/s', $htmlText, $quickM)
                ? substr_count($quickM[1], '<li>')
                : 0;
            gate_check(
                'отчёт: «Быстрые победы» — ≥3 находки',
                $quickCount >= 3,
                'быстрых ' . $quickCount
            );
            $positivesCount = preg_match('/<section id="positives".*?<\/section>/s', $htmlText, $posM)
                ? substr_count($posM[0], '<li>')
                : 0;
            gate_check(
                'отчёт: «Что уже сделано хорошо» — 5–7 pass',
                $positivesCount >= 5 && $positivesCount <= 7
                    && !str_contains($posM[0] ?? '', 'нет данных'),
                'показано ' . $positivesCount
            );
            gate_check(
                'отчёт: блок риска на каждой находке — ' . $findingTotal,
                $findingTotal > 0
                    && substr_count($htmlText, 'class="risk-callout sev-') === $findingTotal,
                'блоков ' . substr_count($htmlText, 'class="risk-callout')
            );
            $domainRows = is_array($data['domains'] ?? null) ? count($data['domains']) : 0;
            $domainIcons = preg_match_all('/<td><span class="dom-ico">.*?<\/span>/u', $htmlText);
            gate_check(
                'отчёт: иконки и полосы покрытия — ' . $domainRows . ' доменов',
                $domainRows === 15
                    && $domainIcons === 15
                    && substr_count($htmlText, 'class="bar dom-bar"') === 15,
                'иконок ' . $domainIcons . ', полос ' . substr_count($htmlText, 'class="bar dom-bar"')
            );
            gate_check(
                'отчёт: покрытие и топ-3 в сводке',
                str_contains($htmlText, 'class="cov" id="coverage"')
                    && preg_match_all('/class="d-(?:crit|warn|info|ok|nodata|notchk|na)"/', $htmlText) === 7
                    && preg_match('/<div class="top3">(.*?)<\/div>/s', $htmlText, $topM)
                    && substr_count($topM[1], '<li>') === 3,
                'статусов ' . preg_match_all('/class="d-(?:crit|warn|info|ok|nodata|notchk|na)"/', $htmlText)
                    . ', в топе ' . (isset($topM[1]) ? substr_count($topM[1], '<li>') : 0)
            );
            $glossaryCount = preg_match(
                '/<details class="legend glossary" id="glossary" open>.*?<\/details>/s',
                $htmlText,
                $glossaryM
            ) ? substr_count($glossaryM[0], '<dt>') : 0;
            $footerHtml = preg_match('/<footer>.*?<\/footer>/s', $htmlText, $footerM) ? $footerM[0] : '';
            gate_check(
                'отчёт: подвал — команда реестра и глоссарий ≥12 терминов',
                $glossaryCount >= 12
                    && str_contains($footerHtml, '--snapshot=... --registry-csv=tasks.csv --registry-md=tasks.md')
                    && str_contains($footerHtml, 'id="glossary"'),
                'терминов ' . $glossaryCount
            );
        }
        gate_rm($tmp);
    }
}

// 4b. Счётчики отчёта в документах — из только что собранного findings.json.
if ($options['report'] && $reportChecks > 0) {
    gate_check(
        'счётчики: тест-план — отчёт ' . $reportChecks . ' проверок, ' . $reportScore . '/100',
        str_contains($docPlan, $reportChecks . ' проверок, ' . $reportScore . '/100'),
        'в docs/Тест-план.md нет «' . $reportChecks . ' проверок, ' . $reportScore . '/100»'
    );
    gate_check(
        'счётчики: README — отчёт ' . $reportChecks . ' проверок',
        str_contains($docReadme, 'проверок ' . $reportChecks),
        'в tools/bitrix/README.md нет «проверок ' . $reportChecks . '»'
    );
    gate_check(
        'счётчики: 01-context — отчёт ' . $reportChecks . ' проверок',
        str_contains($docAi, $reportChecks . ' проверок')
            && str_contains($docCompact, $reportChecks . ' проверок'),
        'в 01-context/compact нет «' . $reportChecks . ' проверок»'
    );
}

// 5. Зеркало: SHA-256 совпадает с копией в базе знаний.
if ($options['mirror']) {
    if (!is_dir($mirror)) {
        echo 'INFO зеркало не найдено: ' . $mirror . ' (проверка пропущена)' . PHP_EOL;
    } else {
        $source = gate_path($root, 'tools/bitrix');
        $list = static function (string $base): array {
            $files = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                }
            }
            sort($files);
            return $files;
        };
        $sourceFiles = $list($source);
        $mirrorFiles = $list($mirror);
        $missing = array_diff($sourceFiles, $mirrorFiles);
        $extra = array_diff($mirrorFiles, $sourceFiles);
        $changed = [];
        foreach (array_intersect($sourceFiles, $mirrorFiles) as $file) {
            $a = hash_file('sha256', $source . '/' . $file);
            $b = hash_file('sha256', $mirror . '/' . $file);
            if ($a !== $b) {
                $changed[] = $file;
            }
        }
        gate_check(
            'зеркало: файлы совпадают',
            $missing === [] && $extra === [] && $changed === [],
            implode('; ', array_filter([
                $missing !== [] ? 'нет в зеркале: ' . implode(', ', $missing) : '',
                $extra !== [] ? 'лишние: ' . implode(', ', $extra) : '',
                $changed !== [] ? 'изменены: ' . implode(', ', $changed) : '',
            ]))
        );
        gate_check('зеркало: файлов — ' . count($sourceFiles), count($sourceFiles) > 0, 'файлов нет');
    }
}

echo PHP_EOL . 'Итог: проверок ' . $total . ', провалов ' . $failed . '.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
