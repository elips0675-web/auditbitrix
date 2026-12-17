<?php

declare(strict_types=1);

/**
 * Снимок проекта текстом для AI-чата: test/ai-chat.
 *
 *   php scripts/make-test-snapshot.php
 *
 * Пишет тематические .txt с кодом и документацией, общий ALL-IN-ONE.txt и
 * README.md. Данные снимков (snapshot-p0, snapshot-2026-12-15) в текст не
 * разворачиваются: только структура и сводка, иначе снимок весит мегабайты.
 *
 * Код выхода: 0 — снимок собран, 1 — нет файла из состава, 2 — нет git.
 */

$root = dirname(__DIR__);
$outDir = $root . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . 'ai-chat';

/**
 * Запускает команду без оболочки: кириллица в пути не зависит от кодовой
 * страницы консоли.
 *
 * @param list<string> $command
 */
function snapshot_run(array $command, string $cwd): ?string
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        return null;
    }
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        fwrite(STDERR, 'Команда не выполнилась: ' . implode(' ', $command) . PHP_EOL . trim($stderr) . PHP_EOL);
        return null;
    }

    return trim($stdout);
}

$commit = snapshot_run(['git', 'rev-parse', '--short', 'HEAD'], $root);
$date = snapshot_run(['git', 'log', '-1', '--format=%cd', '--date=format:%d.%m.%Y'], $root);
if ($commit === null || $commit === '' || $date === null || $date === '') {
    fwrite(STDERR, 'Нет git или репозиторий пуст: снимок не собран.' . PHP_EOL);
    exit(2);
}

$trackedRaw = snapshot_run(['git', '-c', 'core.quotepath=false', 'ls-files'], $root);
if ($trackedRaw === null) {
    fwrite(STDERR, 'Не удалось прочитать список файлов git.' . PHP_EOL);
    exit(2);
}
$tracked = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $trackedRaw)), static fn (string $line): bool => $line !== ''));

$stamp = 'Срез: ' . $date . '. Коммит: `' . $commit . '`.';

/** Читает файл проекта как UTF-8-текст с переводами строк LF. */
function snapshot_read(string $root, string $relative): string
{
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('Нет файла: ' . $relative);
    }

    return str_replace(["\r\n", "\r"], "\n", $raw);
}

$groups = [
    [
        'file' => '01-context.txt',
        'title' => 'Контекст проекта: что это, как устроено, правила работы',
        'files' => [
            'ЧИТАЙ.md',
            'project-context.md',
            'AGENTS.md',
            'prompts.md',
        ],
    ],
    [
        'file' => '03-report-core.txt',
        'title' => 'Отчёт: сборка, реестр провайдеров и проверки всех доменов',
        'files' => [
            'tools/bitrix/make-report.php',
            'tools/bitrix/report/providers.php',
            'tools/bitrix/report/checks-security.php',
            'tools/bitrix/report/checks-indexing.php',
            'tools/bitrix/report/checks-files.php',
            'tools/bitrix/report/checks-code.php',
            'tools/bitrix/report/checks-settings-php.php',
            'tools/bitrix/report/checks-agents.php',
            'tools/bitrix/report/checks-events.php',
            'tools/bitrix/report/checks-cache.php',
            'tools/bitrix/report/checks-template.php',
            'tools/bitrix/report/checks-db.php',
            'tools/bitrix/report/checks-shop.php',
            'tools/bitrix/report/checks-snapshot.php',
            'tools/bitrix/report/checks-infrastructure.php',
            'tools/bitrix/report/checks-external.php',
            'tools/bitrix/report/checks-server.php',
            'tools/bitrix/report/checks-manual.php',
            'tools/bitrix/report/checks-lighthouse.php',
        ],
    ],
    [
        'file' => '04-collect.txt',
        'title' => 'Сбор снимка: оркестратор, метаданные, настройки и серверный сбор',
        'files' => [
            'tools/bitrix/make-snapshot.php',
            'tools/bitrix/export-meta.php',
            'tools/bitrix/export-runtime.php',
            'tools/bitrix/check-server.php',
        ],
    ],
    [
        'file' => '05-external-web.txt',
        'title' => 'Внешний контур, веб-страница сбора и PDF',
        'files' => [
            'tools/bitrix/check-external.php',
            'tools/bitrix/check-lighthouse.php',
            'tools/bitrix/elv-audit.php',
            'tools/bitrix/snapshot-report.bat',
            'tools/bitrix/make-pdf.php',
        ],
    ],
    [
        'file' => '06-compare-tests.txt',
        'title' => 'Сравнение прогонов и дымовой тест',
        'files' => [
            'tools/bitrix/compare-reports.php',
            'tools/bitrix/tests/smoke.php',
            'tools/bitrix/tests/editor-browser.mjs',
        ],
    ],
    [
        'file' => '07-gate-ci.txt',
        'title' => 'Гейт, зеркало и CI',
        'files' => [
            'scripts/gate.php',
            'scripts/gate.bat',
            'scripts/mirror.php',
            '.github/workflows/gate.yml',
        ],
    ],
    [
        'file' => '08-docs.txt',
        'title' => 'Документация: инструменты, правила, тест-план и чек-лист',
        'files' => [
            'tools/bitrix/README.md',
            'docs/README.md',
            'docs/AGENTS-workflow.md',
            'docs/AGENTS-pitfalls.md',
            'docs/Бриф.md',
            'docs/Тест-план.md',
            'templates/verify-checklist.md',
        ],
    ],
    [
        'file' => '09-plans.txt',
        'title' => 'История и планы: журнал, бэклог, changelog',
        'files' => [
            'CHANGELOG.md',
            'Что доделать.txt',
            'Что сделано.txt',
        ],
    ],
    [
        'file' => '10-reference.txt',
        'title' => 'Эталонный снимок: манифест, находки и реестр работ',
        'files' => [
            'snapshot-2026-12-15/bitrix-snapshot/manifest.json',
            'snapshot-2026-12-15/bitrix-snapshot/data/findings.json',
            'snapshot-2026-12-15/bitrix-snapshot/registry.md',
            'snapshot-2026-12-15/bitrix-snapshot/registry.csv',
            'snapshot-2026-12-15/bitrix-snapshot/file_tree.txt',
        ],
    ],
];

$missing = [];
foreach ($groups as $group) {
    foreach ($group['files'] as $file) {
        if (!is_file($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file))) {
            $missing[] = $file;
        }
    }
}
if ($missing !== []) {
    fwrite(STDERR, 'Нет файлов состава:' . PHP_EOL . '- ' . implode(PHP_EOL . '- ', $missing) . PHP_EOL);
    exit(1);
}

if (!is_dir($outDir) && !@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
    fwrite(STDERR, 'Не удалось создать каталог: ' . $outDir . PHP_EOL);
    exit(1);
}

/**
 * Сводка структуры: без развёрнутых данных снимков (там тысячи файлов).
 */
function snapshot_structure(array $tracked, string $stamp): string
{
    $section = static function (string $title, callable $match, bool $compact = false) use ($tracked): array {
        $files = array_values(array_filter($tracked, $match));
        sort($files);
        $lines = ['', '## ' . $title, ''];
        if ($files === []) {
            $lines[] = '(пусто)';
            return $lines;
        }
        if ($compact) {
            $lines[] = 'Всего файлов: ' . count($files) . '.';
            return $lines;
        }
        foreach ($files as $file) {
            $lines[] = '- `' . $file . '`';
        }
        return $lines;
    };

    $snapshotDirs = static function (string $prefix) use ($tracked): array {
        $notes = [];
        foreach ($tracked as $file) {
            if (!str_starts_with($file, $prefix)) {
                continue;
            }
            $rest = substr($file, strlen($prefix));
            $top = explode('/', $rest)[0];
            $notes[$top] = ($notes[$top] ?? 0) + 1;
        }
        ksort($notes);
        $lines = [];
        foreach ($notes as $top => $count) {
            $lines[] = '- `' . $prefix . $top . '` — ' . $count . ' файл(ов)';
        }
        return $lines;
    };

    $lines = [
        '# Структура репозитория «Аудит сайтов на 1С-Битрикс»',
        '',
        $stamp,
        '',
        'Отслеживаемые файлы (`git ls-files`), всего ' . count($tracked) . '.',
        'Данные снимков `snapshot-p0` и `snapshot-2026-12-15` показаны сводкой:',
        'это тысячи файлов кода и DDL, для анализа они не нужны.',
        '',
    ];

    $lines = array_merge($lines, $section('Корень', static fn (string $f): bool => !str_contains($f, '/')));
    $lines = array_merge($lines, $section('tools/bitrix', static fn (string $f): bool => str_starts_with($f, 'tools/bitrix/')));
    $lines = array_merge($lines, $section('scripts', static fn (string $f): bool => str_starts_with($f, 'scripts/')));
    $lines = array_merge($lines, $section('.github', static fn (string $f): bool => str_starts_with($f, '.github/')));
    $lines = array_merge($lines, $section('docs', static fn (string $f): bool => str_starts_with($f, 'docs/')));
    $lines = array_merge($lines, $section('templates', static fn (string $f): bool => str_starts_with($f, 'templates/')));

    $lines[] = '';
    $lines[] = '## snapshot-2026-12-15 (эталон, сводка)';
    $lines[] = '';
    foreach ($snapshotDirs('snapshot-2026-12-15/') as $note) {
        $lines[] = $note;
    }

    $lines[] = '';
    $lines[] = '## snapshot-p0 (снимки до/после, сводка)';
    $lines[] = '';
    foreach ($snapshotDirs('snapshot-p0/') as $note) {
        $lines[] = $note;
    }

    $lines[] = '';
    $lines[] = '## test/ai-chat';
    $lines[] = '';
    $lines[] = '- `test/ai-chat/` — этот снимок кода для AI-чата (собран `php scripts/make-test-snapshot.php`)';

    return implode("\n", $lines) . "\n";
}

/** Пишет файл и печатает размер. */
function snapshot_write(string $path, string $content): void
{
    if (file_put_contents($path, $content) === false) {
        throw new RuntimeException('Не записался файл: ' . $path);
    }
    echo basename($path) . ': ' . number_format(strlen($content) / 1024, 1, ',', ' ') . ' КБ' . PHP_EOL;
}

snapshot_write($outDir . DIRECTORY_SEPARATOR . '02-structure.txt', snapshot_structure($tracked, $stamp));

foreach ($groups as $group) {
    $parts = [];
    foreach ($group['files'] as $file) {
        $parts[] = '===== FILE: ' . $file . ' =====' . "\n\n" . rtrim(snapshot_read($root, $file)) . "\n";
    }
    $content = '# ' . $group['title'] . "\n\n" . $stamp . "\n\n" . implode("\n", $parts);
    snapshot_write($outDir . DIRECTORY_SEPARATOR . $group['file'], $content);
}

$names = ['01-context.txt', '02-structure.txt'];
foreach ($groups as $group) {
    if ($group['file'] !== '01-context.txt') {
        $names[] = $group['file'];
    }
}

$parts = [];
foreach ($names as $name) {
    $content = rtrim((string)file_get_contents($outDir . DIRECTORY_SEPARATOR . $name));
    $parts[] = str_repeat('=', 78) . "\n" . $name . "\n" . str_repeat('=', 78) . "\n\n" . $content;
}

$header = implode("\n", [
    '# Аудит сайтов на 1С-Битрикс — ALL-IN-ONE для AI-анализа',
    '',
    $stamp,
    '',
    'Витрина продаж: https://github.com/elips0675-web/elvstudio',
    'Репозиторий аудита: https://github.com/elips0675-web/auditbitrix',
    '',
    'Внутри: контекст и правила, структура, ядро отчёта с провайдерами,',
    'сбор снимка, внешний контур и веб-страница сбора, сравнение и дымовой тест,',
    'гейт и CI, документация, журнал и бэклог, сводка эталонного снимка.',
    'Данные снимков (DDL, код Битрикса, архивы) не разворачиваются.',
    '',
    'Состав:',
    ...array_map(static fn (string $name): string => '- ' . $name, $names),
]);

snapshot_write($outDir . DIRECTORY_SEPARATOR . 'ALL-IN-ONE.txt', $header . "\n\n" . implode("\n\n", $parts) . "\n");

$total = 0;
foreach (array_merge($names, ['ALL-IN-ONE.txt']) as $name) {
    $total += (int)filesize($outDir . DIRECTORY_SEPARATOR . $name);
}
echo PHP_EOL . 'Готово: ' . count($names) . ' тематических файлов и ALL-IN-ONE.txt, '
    . number_format($total / 1024, 1, ',', ' ') . ' КБ (тематические + ALL-IN-ONE).' . PHP_EOL;
echo 'Каталог: ' . $outDir . PHP_EOL;
